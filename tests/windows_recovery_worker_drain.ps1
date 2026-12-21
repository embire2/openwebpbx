# Run only on a disposable Windows Server 2025 hosted runner with no PBX.
# One inert scheduled worker receives no triggers and exists only for this test.
$ErrorActionPreference='Stop'
$ProgressPreference='SilentlyContinue'
if($env:GITHUB_ACTIONS -cne 'true' -or $env:RUNNER_ENVIRONMENT -cne 'github-hosted' -or
   $env:GITHUB_REPOSITORY -cne 'embire2/openwebpbx' -or $env:GITHUB_REF_NAME -cne 'windows-1.0.35-worker-test' -or
   (Get-CimInstance Win32_OperatingSystem).Caption -notlike '*Windows Server 2025*'){
 throw 'Use the owned, disposable Windows Server 2025 qualification job.'
}
$base=Join-Path (Split-Path $PSScriptRoot -Parent) 'packaging\windows'
. (Join-Path $base 'UpgradeRecovery.Common.ps1')
$tokens=$null;$errors=$null
$ast=[Management.Automation.Language.Parser]::ParseFile((Join-Path $base 'Upgrade-OpenWebPBX.ps1'),[ref]$tokens,[ref]$errors)
if($errors.Count){throw $errors[0].Message}
foreach($n in 'CopyTree','Wait-OpenWebBackupRuntime'){
 $fn=$ast.Find({param($node)$node -is [Management.Automation.Language.FunctionDefinitionAst] -and $node.Name -ceq $n},$true)
 if(!$fn){throw 'The packaged recovery function is missing.'}
 . ([scriptblock]::Create($fn.Extent.Text))
}
$root='C:\OpenWebPBX'
$name='OpenWebPBX-Protection'
if((Test-Path -LiteralPath $root) -or (Test-Path -LiteralPath 'C:\ProgramData\OpenWebPBX') -or
   (Get-Service 'OpenWebPBX*' -ErrorAction SilentlyContinue) -or (Get-ScheduledTask -TaskName 'OpenWebPBX*' -ErrorAction SilentlyContinue)){
 throw 'Test requires a fresh machine.'
}
$null=New-Item -ItemType Directory -Path $root
$permissions=[Security.AccessControl.DirectorySecurity]::new()
$permissions.SetSecurityDescriptorSddlForm('O:BAG:SYD:P(A;OICI;FA;;;SY)(A;OICI;FA;;;BA)')
Set-Acl -LiteralPath $root -AclObject $permissions
$private=Join-Path $root 'fixture'
$backup=Join-Path $private 'snapshot'
$from=Join-Path $backup 'backup-runtime'
$to=Join-Path $root 'backup-runtime'
$tools=Join-Path $root 'tools'
foreach($d in $private,$backup,$from,$to,$tools){$null=New-Item -ItemType Directory -Path $d}
$guard=Open-OpenWebUpgradeMaintenance -Path "$private\upgrade.lock" -WaitMilliseconds 0
$registered=$false
try{
 '{"schema":1,"Tasks":{"OpenWebPBX-Protection":{"Exists":true,"Enabled":true}}}'|Set-Content "$backup\support-state.json" -Encoding UTF8
 [IO.File]::WriteAllText("$from\example.dat",'original content')
 [IO.File]::WriteAllText("$to\example.dat",'changed')
 @'
$ErrorActionPreference='Stop'
$handle=[IO.File]::Open('C:\OpenWebPBX\backup-runtime\example.dat','Open','Read','None')
try{
 [IO.File]::WriteAllText('C:\OpenWebPBX\fixture\holding','started')
 $deadline=[DateTime]::UtcNow.AddSeconds(70)
 while(!(Test-Path -LiteralPath 'C:\OpenWebPBX\fixture\finish')){
  if([DateTime]::UtcNow -ge $deadline){throw 'The fixture did not signal in time.'}
  Start-Sleep -Milliseconds 100
 }
 Start-Sleep -Seconds 5
}finally{$handle.Dispose()}
[IO.File]::WriteAllText('C:\OpenWebPBX\fixture\finished','normal exit')
'@ | Set-Content "$tools\Protection-Worker.ps1" -Encoding UTF8
 $exe="$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe"
 $arguments='-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "C:\OpenWebPBX\tools\Protection-Worker.ps1"'
 $action=New-ScheduledTaskAction -Execute $exe -Argument $arguments -WorkingDirectory $tools
 $principal=New-ScheduledTaskPrincipal -UserId SYSTEM -LogonType ServiceAccount -RunLevel Highest
 $null=Register-ScheduledTask -TaskName $name -TaskPath '\' -Action $action -Principal $principal
 $registered=$true
 Start-ScheduledTask -TaskName $name -TaskPath '\'
 $deadline=[DateTime]::UtcNow.AddSeconds(30)
 while(!(Test-Path "$private\holding")){
  if([DateTime]::UtcNow -gt $deadline){throw 'The worker did not hold the synthetic file.'}
  Start-Sleep -Milliseconds 100
 }
 $error32=$false
 try{CopyTree $from $to -Mirror}catch{
  $error32=$_.Exception.Data['component'] -ceq 'backup-runtime' -and $_.Exception.Data['win32_code'] -eq 32 -and $_.Exception.Data['command_exit'] -ge 8
 }
 if(!$error32){throw 'The underlying sharing violation was not reproduced.'}
 Write-Host 'Reproduced a sharing violation in backup-runtime after all per-file retries.'
 [IO.File]::WriteAllText("$private\finish",'continue')
 $elapsed=[Diagnostics.Stopwatch]::StartNew()
 Wait-OpenWebBackupRuntime -Backup $backup -MaintenanceLock $guard
 if(!(Test-Path "$private\finished") -or $elapsed.Elapsed.TotalSeconds -lt 4){throw 'Recovery returned before the running worker exited naturally.'}
 if((Get-ScheduledTask -TaskName $name -TaskPath '\').Settings.Enabled){throw 'New starts were not paused.'}
 CopyTree $from $to -Mirror
 if([IO.File]::ReadAllText("$to\example.dat") -cne 'original content'){throw 'Could not restore exact bytes.'}
 # The runner propagates the last native command's status. A mirror with
 # files copied returns 1. A second, identical mirror must return 0.
 if($LASTEXITCODE -ne 1){throw 'The first mirror should have copied a single file.'}
 CopyTree $from $to -Mirror
 if($LASTEXITCODE -ne 0){throw 'The restored runtime changed on a repeated mirror.'}
 Write-Host 'Verified new starts were paused, the live worker exited normally and the original bytes were restored.'
}finally{
 $guard.Dispose()
 if($registered){
  $check=Get-ScheduledTask -TaskPath '\' -TaskName $name
  if($check.Actions[0].Arguments -ceq $arguments -and $check.Actions[0].Execute -ieq $exe -and $check.State -ne 'Running'){
   Unregister-ScheduledTask -TaskName $name -TaskPath '\' -Confirm:$false
  }
 }
}
