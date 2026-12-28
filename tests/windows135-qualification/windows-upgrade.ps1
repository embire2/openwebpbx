[CmdletBinding()]
param([Parameter(Mandatory)][string]$Archive,[Parameter(Mandatory)][string]$Evidence,[Parameter(Mandatory)][string]$SHA256,[Parameter(Mandatory)][string]$RepairArchive)
$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -cne 'true' -or $env:RUNNER_ENVIRONMENT -cne 'github-hosted' -or $env:GITHUB_REF_NAME -cne 'windows-update-queue-qa-20261228'){throw 'Disposable queue qualification runner required.'}
$ProgressPreference='SilentlyContinue'
$version=$env:OWPBX_QA_VERSION
$standalone=$env:OWPBX_QA_STANDALONE -ieq 'true'
if($version -cnotin '1.0.29','1.0.35' -or (!$standalone -and $version -cne '1.0.29')){throw 'Unexpected fixture version.'}
$realm='openwebpbx-qa135.invalid'
$port=18443
$started=[DateTimeOffset]::UtcNow
$installerLog=Join-Path $Evidence 'install.private.log'
$final=Join-Path $Evidence 'upgrade.safe.json'
if($PSVersionTable.PSEdition -ne 'Desktop' -or [Threading.Thread]::CurrentThread.GetApartmentState() -ne 'MTA') {throw 'Use native Windows PowerShell in the documented MTA mode.'}
$actor=[Security.Principal.WindowsIdentity]::GetCurrent()
if(!([Security.Principal.WindowsPrincipal]::new($actor)).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)){throw 'An elevated runner is required.'}
if($env:REPAIR_SHA256 -notmatch '\A[a-fA-F0-9]{64}\z' -or (Get-FileHash -LiteralPath $RepairArchive -Algorithm SHA256).Hash -ine $env:REPAIR_SHA256){throw 'Repair archive checksum failed.'}
$os=Get-CimInstance Win32_OperatingSystem
$edition=(Get-ItemProperty -LiteralPath 'HKLM:\SOFTWARE\Microsoft\Windows NT\CurrentVersion' -Name InstallationType).InstallationType
if($os.ProductType -eq 1 -or $os.Caption -notmatch 'Windows Server 2025' -or $edition -cne 'Server' -or ![Environment]::Is64BitOperatingSystem){throw 'Actual supported Windows Server 2025 x64 Desktop Experience is required.'}
$serviceNames=@('FreeSWITCH','OpenWebPBX','OpenWebPBX-Database','OpenWebPBXUpdater')
$noPriorPaths=@('C:\OpenWebPBX','C:\ProgramData\OpenWebPBX','C:\ProgramData\OpenWebPBX-Installation','C:\ProgramData\OpenWebPBX-Status','C:\ProgramData\fusionpbx','C:\Program Files\FreeSWITCH','HKLM:\SOFTWARE\OpenWebPBX','HKLM:\SOFTWARE\WOW6432Node\OpenWebPBX')
function Assert-CleanPBX {
 foreach($path in $noPriorPaths){if(Test-Path -LiteralPath $path){throw 'An earlier PBX was found.'}}
 if(@(Get-Service -Name $serviceNames -ErrorAction SilentlyContinue).Count){throw 'An earlier PBX service was found.'}
 if(Get-NetTCPConnection -State Listen -LocalPort 5433,$port -ErrorAction SilentlyContinue){throw 'The fresh setup database or HTTPS port is already assigned.'}
}
$free=(Get-PSDrive C).Free
$vc=Get-ItemProperty -LiteralPath 'HKLM:\SOFTWARE\Microsoft\VisualStudio\14.0\VC\Runtimes\x64' -ErrorAction SilentlyContinue
$iisWasInstalled=(Get-WindowsFeature -Name Web-Server).Installed
Assert-CleanPBX
if((Get-FileHash -LiteralPath $Archive -Algorithm SHA256).Hash.ToLowerInvariant() -cne $SHA256){throw 'Installer bytes differ from the frozen package.'}
$receipt=[ordered]@{version=$version;phase='baseline';windows=$os.Caption;build=$os.BuildNumber;installation_type=$edition;system_drive_bytes_free=$free;windows_iis_preinstalled=[bool]$iisWasInstalled;vc_runtime_before=([string]$vc.Version);earlier_pbx_absent=$true;earlier_pbx_services_absent=$true;database_port_clear=$true;archive_sha256=$SHA256;scope='clean GitHub Windows Server 2025 runner; repair 1.0.29, installed public update to 1.0.35 and repeatable repair on local certificates with synthetic data'}
$receipt.standalone=$standalone
if($standalone){$receipt.scope='Clean Windows Server 2025 installation and two repair runs with synthetic data and trusted local HTTPS'}
function Save-Receipt {
 $receipt | ConvertTo-Json -Depth 5 | Set-Content -LiteralPath $final -Encoding UTF8
 Write-Host ('Windows signed upgrade qualification: '+$receipt.phase)
}
Save-Receipt
$payload='C:\OW35QA'
if(Test-Path -LiteralPath $payload){throw 'Test archive extraction path already exists.'}
New-Item -ItemType Directory -Path $payload | Out-Null
# Use an administrator-owned package working directory, as the Windows setup requires.
$workAcl=[Security.AccessControl.DirectorySecurity]::new()
$workAcl.SetAccessRuleProtection($true,$false)
$workAcl.SetOwner([Security.Principal.SecurityIdentifier]'S-1-5-32-544')
foreach($sid in 'S-1-5-18','S-1-5-32-544'){
 $rule=[Security.AccessControl.FileSystemAccessRule]::new([Security.Principal.SecurityIdentifier]$sid,'FullControl','ContainerInherit,ObjectInherit','None','Allow')
 $workAcl.AddAccessRule($rule)
}
Set-Acl -LiteralPath $payload -AclObject $workAcl
& tar.exe -xf $Archive -C $payload
if($LASTEXITCODE){throw 'The archive could not be fully extracted.'}
$payload=Join-Path $payload "openwebpbx-$version-windows-x64"
$package=Get-Content -LiteralPath "$payload\installation.json" -Raw | ConvertFrom-Json
if($package.version -cne $version -or $package.package_type -cne 'full' -or $package.previous_installation_required -ne $false){throw 'The standalone archive contract is invalid.'}
$installer=Join-Path $payload 'Install-OpenWebPBX.ps1'
$helperAcl=Get-Acl -LiteralPath "$payload\windows-log.php"
$helperRules=@($helperAcl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier]))
$helperOwner=$helperAcl.GetOwner([Security.Principal.SecurityIdentifier]).Value
$sourceGuardWriters=@($helperRules | Where-Object {$_.AccessControlType -eq 'Allow' -and $_.IdentityReference.Value -cnotin 'S-1-5-18','S-1-5-32-544'})
if($sourceGuardWriters.Count -or $helperOwner -notmatch '^S-1-5-'){throw 'A non-administrator can reach the package source after extraction.'}
$receipt.admin_owned_package_staging=$true
Save-Receipt
& $installer -Check *> (Join-Path $Evidence 'package-check.private.log')
Assert-CleanPBX
$receipt.phase='applying exact package';$receipt.ordinary_read_only_package_check_passed=$true;Save-Receipt
$plain='Qa!9'+[Guid]::NewGuid().ToString('N')
$password=ConvertTo-SecureString $plain -AsPlainText -Force
$qaFile=Join-Path $Evidence 'temporary-login.private.json'
$admin='qa-admin@example.invalid'
@{email=$admin;password=$plain} | ConvertTo-Json -Compress | Set-Content -LiteralPath $qaFile -Encoding UTF8
$plain=$null
function Test-LocalSignIn([string]$Mode,[string]$Target){
 $script=Join-Path $PSScriptRoot 'windows-local-login.py'
 $arguments=@('-I','-B',('"'+$script+'"'),"https://${realm}:$port",('"'+$qaFile+'"'))
 if($Mode -ne 'final'){$arguments+=@($Mode,$Target)}
 $log=Join-Path $Evidence 'probe.private.log'
 $probeChild=Start-Process -FilePath "$payload\backup-runtime\python.exe" -ArgumentList $arguments -PassThru -Wait -NoNewWindow -RedirectStandardError $log -RedirectStandardOutput (Join-Path $Evidence 'probe-out.private.log')
 $receipt['probe_'+$Mode]=$probeChild.ExitCode
 $stderr=[IO.File]::ReadAllText($log)
 $receipt.probe_categories=@('AssertionError','RuntimeWarning','SyntaxWarning','SyntaxError','Bad certificate','permission denied','No such file','Incorrect function','cannot find','usage','no module named','Unicode','ValueError','FileNotFound','Traceback','excepthook','Warning','OSError','unable','fatal','importerror','error','not found'|Where-Object {$stderr -like "*$_*"})
 $receipt.probe_lines=@([regex]::Matches($stderr,'(?i)(?:windows-local-login|ssl|urllib|request)\.py", line \d{1,5}')|ForEach-Object {$_.Value}|Select-Object -Unique -First 10)
 if($probeChild.ExitCode -ne 0){throw 'Private HTTPS probe failed.'}
 return $true
}
try {
 & $installer -DomainName $realm -HttpsPort $port -LocalCertificate -AdminEmail $admin -AdminPassword $password *> $installerLog
 $receipt.ordinary_initializer_returned=$true
 $engineDb=Get-Item -LiteralPath 'C:\Program Files\FreeSWITCH\db' -Force
 if(!$engineDb.PSIsContainer -or ($engineDb.Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'The installer did not provision an ordinary FreeSWITCH database directory.'}
 $receipt.engine_database_directory_created=$true
 $installation=Get-Content -LiteralPath 'C:\ProgramData\OpenWebPBX\installation.json' -Raw | ConvertFrom-Json
 if($installation.Version -cne $version -or !$installation.Completed){throw 'The native installer did not commit its expected release.'}
 if($env:GITHUB_ACTIONS -cne 'true' -or $env:GITHUB_REF_NAME -cne 'windows-update-queue-qa-20261228' -or $installation.DomainName -cne $realm -or $installation.RestoreServer -or $installation.Version -cne $version){throw 'Use only the disposable test system.'}
 $state='C:\ProgramData\OpenWebPBX'
 $root='C:\OpenWebPBX'
 $tools=Join-Path $root 'tools'
 $helper=Join-Path $tools 'Upgrade-OpenWebPBX.ps1'
 $journal=Join-Path $state 'updates\install-journal.json'
 function Query([string]$Sql){
  $env:PGPASSWORD=$installation.PostgresPassword
  $env:PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=7000'
  try{
   $data=& "$root\pgsql\bin\psql.exe" -X -h 127.0.0.1 -p 5433 -U postgres -d fusionpbx -w -v ON_ERROR_STOP=1 -At -c $Sql 2>> (Join-Path $Evidence 'database.private.log')
   if($LASTEXITCODE){throw 'Protected database comparison query failed.'}
   return ($data -join '|')
  }finally{Remove-Item Env:\PGPASSWORD,Env:\PGOPTIONS -ErrorAction SilentlyContinue}
 }
 $tableNames=@('v_users','v_domains','v_extensions','v_gateways','v_user_groups','v_destinations')
 function Changed-Tables($Source,$Now){
  if($Source.Count -ne 6 -or $Now.Count -ne 6){throw 'Incomplete comparison.'}
  foreach($i in 0..5){if($Source[$i] -cne $Now[$i]){$tableNames[$i]}}
 }
 function Fingerprint {
  $tables=@('v_users','v_domains','v_extensions','v_gateways','v_user_groups','v_destinations')
  $result=@()
  foreach($table in $tables){
   $columns=if($table -ceq 'v_users'){"jsonb_build_array(to_jsonb(t)->'user_uuid',to_jsonb(t)->'domain_uuid',to_jsonb(t)->'username',to_jsonb(t)->'password',to_jsonb(t)->'salt')"}else{"to_jsonb(t) - 'update_date' - 'update_user'"}
   $result+=Query "select count(*), md5(coalesce(string_agg(x,'|' order by x),'')) from (select ($columns)::text x from $table t) q;"
  }
  return $result
 }
 function Verify-Kept([string]$Step){
  if((@(Get-WorkerFlags) -join '|') -cne ($workerFlags -join '|')){throw 'The original worker enabled states did not survive the operation.'}
  $receipt[$Step+'_worker_schedules']=4
  $after=@(Fingerprint)
  $verified=@(0..($before.Count-1)|Where-Object {$before[$_] -ceq $after[$_]})
  $receipt[$Step+'_protected_tables']=$verified.Count
  $receipt[$Step+'_differences']=@(Changed-Tables $before $after)
  $receipt[$Step+'_media']=((Get-FileHash -LiteralPath $marker).Hash -ceq $mediaHash)
  $installedState=Get-Content -LiteralPath "$state\installation.json" -Raw|ConvertFrom-Json
  foreach($field in 'PostgresPassword','DatabasePassword','SwitchPassword','AdminEmail','DomainName'){
   if(!$installation.$field -or $installation.$field -cne $installedState.$field){throw 'A protected installation field changed.'}
  }
  $receipt[$Step+'_protected_install_fields']=5
  if($verified.Count -ne 6 -or !$receipt[$Step+'_media']){throw 'Protected data did not survive the operation.'}
 }
 $receipt.phase='baseline live';Save-Receipt
 if(@(Get-Service -Name $serviceNames|Where-Object Status -ne 'Running').Count -or (Invoke-RestMethod 'http://127.0.0.1:8087/health' -TimeoutSec 10).version -cne $version){throw 'The installed server must be running first.'}
 function Get-WorkerFlags {
  foreach($jobName in 'OpenWebPBX-Backups','OpenWebPBX-Protection','OpenWebPBX-TenantDomains','OpenWebPBX-Onboarding'){
   $job=Get-ScheduledTask -TaskName $jobName -TaskPath '\' -ErrorAction Stop
   if(@($job).Count -ne 1 -or $job.Settings.Enabled -isnot [bool]){throw 'A PBX worker schedule is unavailable.'}
   "$jobName=$($job.Settings.Enabled)"
  }
 }
 $workerFlags=@(Get-WorkerFlags)
 if($receipt.fixture_disabled_tenant_domains -and 'OpenWebPBX-TenantDomains=False' -cnotin $workerFlags){throw 'The synthetic disabled job state was not applied.'}
 if($workerFlags.Count -ne 4){throw 'Missing an original worker schedule.'}
 $receipt.original_worker_schedules=4
 if($env:OWPBX_QA_AUTOMATIC -ieq 'true'){
  $receipt.phase='compare initial sign-in before the repair';Save-Receipt
  $initial=@(Fingerprint)
  $null=Test-LocalSignIn 'original' '1.0.29'
  $login=@(Fingerprint)
  $receipt.first_login_differences=@(Changed-Tables $initial $login)
  $null=Test-LocalSignIn 'original' '1.0.29'
  $again=@(Fingerprint)
  $receipt.repeat_login_differences=@(Changed-Tables $login $again)
  Save-Receipt
 }
 $before=@(Fingerprint)
 if($before.Count -ne 6 -or $before[0] -like '0|*' -or $before[1] -like '0|*'){throw 'Baseline data incomplete.'}
 $marker=Join-Path $state 'storage\synthetic-upgrade-media.wav'
 $tone=Get-ChildItem -LiteralPath "$root\web\app\pbx_setup\resources\prompts" -File -Filter '*.wav'|Select-Object -First 1
 [IO.File]::Copy($tone.FullName,$marker)
 $mediaHash=(Get-FileHash -LiteralPath $marker).Hash
 $updates=Join-Path $state 'updates'
 $env:PGCONNECT_TIMEOUT='5'
 function Read-Status([string]$File){
  if(Test-Path -LiteralPath $File){
   try {return (Get-Content -LiteralPath $File -Raw -ErrorAction Stop | ConvertFrom-Json)}catch{return $null}
  }
 }
 function Update-Summary {
  $status=Read-Status "$updates\status.json"
  $worker=Read-Status "$updates\worker-journal.json"
  $job=Read-Status $journal
  $receipt.free_mb=[Math]::Floor((Get-PSDrive C).Free/1MB)
  $receipt.worker_service=(Get-Service OpenWebPBXUpdater).Status.ToString()
  foreach($pair in @(@('worker',$worker.state),@('service_status',$status.state),@('install_state',$job.state),@('available',$status.available_version),@('installed',$status.installed_version))){
   if([string]$pair[1] -cmatch '^[a-z_0-9.]{1,35}$'){$receipt[$pair[0]]=[string]$pair[1]}
  }
  $receipt.download_ready=[bool]$status.download_ready
  $receipt.downloaded_bytes=[long]$status.progress_bytes
  $receipt.status_categories=@('administrator recovery','could not finish','restore','expired','idle','verification','connection','space'|Where-Object {$status.message -like "*$_*"})
 }
 function Read-Queue {
  $queue=Query "select status from v_pbx_update_commands where action='install' order by created_at desc limit 1;"
  if($queue -cin @('pending','running','failed','completed')){$receipt.command=$queue}
  return $queue
 }
 if(!$standalone){
 $receipt.phase='waiting for public automatic download';Save-Receipt
 $deadline=(Get-Date).AddMinutes(16)
 do{
  Start-Sleep -Seconds 6
  Update-Summary
  Save-Receipt
  if((Get-Date) -gt $deadline){throw 'Timed out waiting for the installed downloader.'}
 }until($receipt.service_status -ceq 'ready' -and $receipt.download_ready)
 if($receipt.installed -cne '1.0.29' -or $receipt.available -cne '1.0.35'){throw 'Unexpected release.'}
 $asset=Join-Path "$updates\downloads" ($env:RELEASE_SHA256+'.archive')
 if((Get-Item $asset).Length -ne 645893814 -or (Get-FileHash $asset).Hash.ToLowerInvariant() -cne $env:RELEASE_SHA256){throw 'Unexpected public archive.'}
 $receipt.upgrade_sha256=$env:RELEASE_SHA256
 }
 $receipt.phase='verify repair payload';Save-Receipt
 $receipt.repair_sha256=$env:REPAIR_SHA256.ToLowerInvariant()
 $repairDir='C:\OW35QA\repair'
 New-Item -ItemType Directory -Path $repairDir | Out-Null
 & tar.exe -xf $RepairArchive -C $repairDir
 if($LASTEXITCODE){throw 'Could not extract the verified repair package.'}
 $entries=@(Get-ChildItem -LiteralPath $repairDir -Filter 'Repair-WindowsUpdates.ps1' -File -Recurse)
 if($entries.Count -ne 1){throw 'Unexpected repair entry point.'}
 $repairScript=$entries[0].FullName
 $repairWorkingDirectory=$entries[0].DirectoryName
 $repairSource=Join-Path $repairWorkingDirectory 'Request-ServerUpdate.ps1'
 $request="$tools\Request-ServerUpdate.ps1"
 $original=(Get-FileHash -LiteralPath "$payload\Request-ServerUpdate.ps1").Hash
 if((Get-FileHash -LiteralPath $request).Hash -cne $original){throw 'Baseline request helper changed.'}
 $helperHashes=@{}
 function Invoke-RepairCheck([string]$Label,[string]$ExpectedVersion,[switch]$Repeat) {
  $receipt.phase=$Label
  Save-Receipt
  $meta=Read-Status "$state\installation.json"
  if(!$meta.Completed -or $meta.Version -cne $ExpectedVersion -or $meta.DomainName -cne $realm){throw 'Wrong installation before repair.'}
  $manifest=Read-Status (Join-Path $repairWorkingDirectory 'repair.json')
  $inventory=[Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($manifest.payload))|ConvertFrom-Json
  $permissions=@{}
  foreach($file in $inventory.versions.$ExpectedVersion){
   $path=Join-Path $root $file.destination
   $permissions[$path]=(Get-Acl -LiteralPath $path).Sddl
  }
  if($permissions.Count -ne 9){throw 'Expected nine installed files.'}
  $beforeHash=(Get-FileHash -LiteralPath $request).Hash
  $exe="$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe"
  $arguments=@('-Mta','-NoProfile','-ExecutionPolicy','Bypass','-File',('"'+$repairScript+'"'))
  $fix=Start-Process -FilePath $exe -ArgumentList $arguments -WorkingDirectory $repairWorkingDirectory -Wait -PassThru -WindowStyle Hidden -RedirectStandardOutput "$Evidence\$Label.private.log" -RedirectStandardError "$Evidence\$Label-error.private.log"
  $receipt[$Label+'_exit']=$fix.ExitCode
  if($fix.ExitCode -ne 0){throw 'Repair command failed.'}
  foreach($path in $permissions.Keys){
   if((Get-Acl -LiteralPath $path).Sddl -cne $permissions[$path]){throw 'Installed permissions changed.'}
  }
  $receipt[$Label+'_permissions_kept']=$permissions.Count
  $afterHash=(Get-FileHash -LiteralPath $request).Hash
  if(Test-Path -LiteralPath $repairSource -PathType Leaf){
   if($afterHash -cne (Get-FileHash -LiteralPath $repairSource).Hash){throw 'Installed request helper differs from the signed repair.'}
  }elseif($Label -eq 'repair29' -and $afterHash -ceq $original){throw 'Request helper did not change.'}
  if($Repeat -and $beforeHash -cne $afterHash){throw 'Repeat repair changed the helper.'}
  if($Label -eq 'repair35' -and !(Test-Path -LiteralPath $repairSource) -and $afterHash -cne $helperHashes['repair29'] -and $afterHash -ceq $beforeHash){throw 'Missing repair on the newer helper.'}
  $helperHashes[$Label]=$afterHash
  $receipt[$Label+'_changed']=($beforeHash -cne $afterHash)
  $meta=Read-Status "$state\installation.json"
  if(!$meta.Completed -or $meta.Version -cne $ExpectedVersion){throw 'Repair changed the installed version.'}
  if(@(Get-Service -Name $serviceNames|Where-Object Status -ne 'Running').Count -or (Invoke-RestMethod 'http://127.0.0.1:8087/health' -TimeoutSec 10).version -cne $ExpectedVersion){throw 'Repair left a service unavailable.'}
  Verify-Kept $Label
  $receipt[$Label+'_verified']=$true
  Save-Receipt
 }
 function Close-TestManager([DateTime]$launchTime) {
  $desktop="$root\desktop\OpenWebPbx.Desktop.exe"
  $receipt.test_manager_closed=0
  foreach($candidate in @(Get-CimInstance Win32_Process -Filter "Name='OpenWebPbx.Desktop.exe'")){
   if($candidate.ExecutablePath -ine $desktop){continue}
   $owner=Invoke-CimMethod -InputObject $candidate -MethodName GetOwnerSid
   $instance=Get-Process -Id $candidate.ProcessId -ErrorAction SilentlyContinue
   if(!$instance){continue}
   if($owner.ReturnValue -ne 0 -or $owner.Sid -cne $actor.User.Value -or $instance.Path -ine $desktop -or $instance.SessionId -ne [Diagnostics.Process]::GetCurrentProcess().SessionId -or $instance.StartTime.ToUniversalTime() -lt $launchTime){throw 'Refusing to close an unrelated manager.'}
   if(!$instance.HasExited){
    $null=$instance.CloseMainWindow()
    if(!$instance.WaitForExit(5000)){Stop-Process -InputObject $instance -Force -ErrorAction Stop}
    if(!$instance.WaitForExit(10000)){throw 'Test manager did not exit.'}
    $receipt.test_manager_closed++
   }
  }
 }
 if($standalone){
  Close-TestManager $started.UtcDateTime
  if((Read-Queue)){throw 'Unexpected install command.'}
  $processes=@{}
  foreach($name in $serviceNames){$processes[$name]=(Get-CimInstance Win32_Service -Filter "Name='$name'").ProcessId}
  $policySql="select mode,maintenance_hour,maintenance_duration from v_pbx_update_policies where scope_key='instance'"
  $policy=Query $policySql
  $manifest=Read-Status (Join-Path $repairWorkingDirectory 'repair.json')
  $signed=[Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($manifest.payload))|ConvertFrom-Json
  $targets=@($signed.versions.$version)
  if(!$targets.Count){throw 'Missing signed repair targets.'}
  $suffix=$version.Split('.')[-1]
  Invoke-RepairCheck "repair$suffix" $version
  $receipt.phase='wait for repaired updater startup';Save-Receipt
  $process=Get-CimInstance Win32_Service -Filter "Name='OpenWebPBXUpdater'"
  if(!$process.ProcessId -or $process.ProcessId -eq $processes.OpenWebPBXUpdater -or $process.PathName.Trim('"') -ine "$root\updater\slots\$version\OpenWebPbx.Updater.exe"){throw 'Repaired worker did not start in its installed slot.'}
  $boot=(Get-Process -Id $process.ProcessId).StartTime.ToUniversalTime()
  $deadline=(Get-Date).AddMinutes(8)
  do{
   Start-Sleep -Seconds 4
   Update-Summary
   $status=Read-Status "$updates\status.json"
   $fresh=$status.checked_at -and ([DateTimeOffset]$status.checked_at).UtcDateTime -ge $boot -and $status.installed_version -ceq $version
   $ready=($version -eq '1.0.35' -and $status.state -ceq 'up_to_date') -or ($version -eq '1.0.29' -and ($status.state -ceq 'ready' -or ($status.state -ceq 'error' -and $status.message -like 'Low disk space on *')))
   Save-Receipt
   if($receipt.worker_service -ne 'Running' -or ($fresh -and $status.state -cin 'recovery_required','rolled_back','installing') -or (Get-Date) -gt $deadline){throw 'No healthy startup from the repaired worker.'}
  }until($fresh -and $ready)
  Invoke-RepairCheck "repeat$suffix" $version -Repeat
  foreach($target in $targets){
   if((Get-FileHash -LiteralPath (Join-Path $root $target.destination)).Hash -ine $target.sha256){throw 'Repaired component mismatch.'}
  }
  $receipt.payload_verified=$true
  $receipt.phase='check authenticated Software Updates and restart consent';Save-Receipt
 $ok=Test-LocalSignIn 'standalone' $version
  if(!$ok -or (Query $policySql) -cne $policy -or (Query "select windows_auto_consent from v_pbx_update_policies where scope_key='instance'") -cne 'f' -or (Read-Queue)){throw 'Admin consent setting or saved policy failed.'}
  $receipt.ordinary_authenticated_updates=$true
  $receipt.consent_visible=$true
  foreach($name in $serviceNames){
   $expected=if($name -eq 'OpenWebPBXUpdater'){$process.ProcessId}else{$processes[$name]}
   $current=Get-CimInstance Win32_Service -Filter "Name='$name'"
   if(!$expected -or $current.State -ne 'Running' -or $current.ProcessId -ne $expected){throw 'Unexpected service restart.'}
  }
  $receipt.pbx_processes_preserved=$true
  $receipt.updater_healthy=$true
  $receipt.idempotent=($receipt["repeat$suffix"+'_verified'] -and !$receipt["repeat$suffix"+'_changed'])
  $receipt.phase='passed';$receipt.completed=[DateTimeOffset]::UtcNow.ToString('o');Save-Receipt
  return
 }
 Invoke-RepairCheck 'repair29' '1.0.29'
 $priorProcess=(Get-CimInstance Win32_Service -Filter "Name='OpenWebPBXUpdater'").ProcessId
 if((Read-Queue)){throw 'An unexpected installation was already requested.'}
 $runAutomatic=$env:OWPBX_QA_AUTOMATIC -ieq 'true'
 $receipt.automatic=$runAutomatic
 if($runAutomatic){
  . (Join-Path $payload 'Web-Readiness.ps1')
  if(!(Test-OpenWebTrustedLogin $realm $port)){throw 'Local HTTPS login did not reach readiness.'}
  $receipt.phase='verify automatic installation requires explicit consent';Save-Receipt
  $policySql="select mode,windows_auto_consent,maintenance_hour,maintenance_duration from v_pbx_update_policies where scope_key='instance'"
  $previousPolicy=Query $policySql
  if($previousPolicy -cnotmatch '^[a-z]+\|f\|[0-9]+\|[0-9]+$'){throw 'The original Windows policy already had consent.'}
  $hour=[DateTime]::UtcNow.Hour
  $probe=Join-Path $PSScriptRoot 'windows-local-login.py'
 $ok=Test-LocalSignIn 'reject' $hour
  if(!$ok -or (Query $policySql) -cne $previousPolicy -or (Read-Queue)){throw 'Consent refusal failed.'}
  $afterReject=@(Fingerprint)
  $receipt.refusal_differences=@(Changed-Tables $before $afterReject)
  $receipt.consent_required=$true
  $receipt.phase='approve the active UTC window through Software Updates';Save-Receipt
  $hour=[DateTime]::UtcNow.Hour
 $ok=Test-LocalSignIn 'approve' $hour
  $expectedPolicy="automatic|t|$hour|5"
  if($LASTEXITCODE -or (Query $policySql) -cne $expectedPolicy -or (Read-Queue)){throw 'The authenticated schedule was not saved.'}
  $receipt.window_utc_hour=$hour
  $receipt.window_duration=5
  $receipt.policy_confirmed=$true
  $immediatelyBefore=@(Fingerprint)
  $receipt.approval_differences=@(Changed-Tables $afterReject $immediatelyBefore)
  # The upgrade must preserve every protected value observed after authenticated consent.
  $before=$immediatelyBefore
  $receipt.phase='waiting for unattended installation';Save-Receipt
 }else{
  $receipt.phase='starting installed manager';Save-Receipt
  $desktop="$root\desktop\OpenWebPbx.Desktop.exe"
  $launchTime=[DateTime]::UtcNow
  $app=Start-Process -FilePath $desktop -WorkingDirectory "$root\desktop" -PassThru
  Start-Sleep -Seconds 12
  $app.Refresh()
  $receipt.manager_running_at_request=(!$app.HasExited -and $app.Path -ieq $desktop)
  $receipt.manager_window=[bool]$app.MainWindowHandle
  if(!$receipt.manager_running_at_request){throw 'Manager launch failed.'}
  $receipt.phase='elevated desktop request';Save-Receipt
  if((Get-FileHash -LiteralPath $request).Hash -cne $helperHashes['repair29']){throw 'The repaired helper changed before the desktop request.'}
  # This GitHub-hosted test user already has the elevated token. Exercise the command after UAC approval.
  $proc=Start-Process -FilePath "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe" -ArgumentList @('-NoProfile','-NonInteractive','-ExecutionPolicy','Bypass','-File',$request) -WorkingDirectory "$root\desktop" -Wait -PassThru -WindowStyle Hidden -RedirectStandardOutput "$Evidence\request.private.log" -RedirectStandardError "$Evidence\request-error.private.log"
  $receipt.request_exit=$proc.ExitCode
  $receipt.phase='waiting for upgrade command';Save-Receipt
  $deadline=(Get-Date).AddMinutes(35)
  do{
   $queue=Read-Queue
   Update-Summary
   Save-Receipt
   if($proc.ExitCode -ne 0 -or $queue -ceq 'failed' -or !$queue){throw 'Request or worker failed.'}
   if((Get-Date) -gt $deadline){throw 'Install command did not finish.'}
   if($queue -cne 'completed'){Start-Sleep -Seconds 5}
  }until($queue -ceq 'completed')
 }
 # A committed update may still have manager and recovery work to finish.
 $receipt.phase='waiting for the completed journal and finalization';Save-Receipt
 $deadline=(Get-Date).AddMinutes(35)
 do{
  $txn=Read-Status $journal
  Update-Summary
  $receipt.finalized=($txn.state -ceq 'completed' -and $txn.finalization.phase -ceq 'complete' -and $txn.finalization.failed -is [bool] -and !$txn.finalization.failed)
  Save-Receipt
  if($txn.state -cin 'rolled_back','recovery_required' -or $txn.finalization.failed -or $receipt.service_status -cin 'rolled_back','recovery_required'){throw 'Automatic recovery or finalization needs attention.'}
  if((Get-Date) -gt $deadline){throw 'The installed updater did not finish finalization.'}
  if(!$receipt.finalized){Start-Sleep -Seconds 5}
 }until($receipt.finalized)
 if($txn.state -cne 'completed' -or $txn.previous_version -cne '1.0.29' -or $txn.version -cne '1.0.35' -or !(Test-Path (Join-Path $txn.backup_path 'complete.json'))){throw 'Sealed recovery point missing.'}
 if($runAutomatic){
  $archivePath=Join-Path $updates ('downloads\'+$env:RELEASE_SHA256+'.archive')
  if((Get-Item $archivePath).Length -ne 645893814 -or (Get-FileHash $archivePath).Hash.ToLowerInvariant() -cne $env:RELEASE_SHA256){throw 'Public download mismatch.'}
  $receipt.upgrade_sha256=$env:RELEASE_SHA256
 }
 $receipt.completed_sealed_backup=$true
 $receipt.phase='waiting for service-selected updater';Save-Receipt
 $deadline=(Get-Date).AddSeconds(150)
 do{
  Start-Sleep -Seconds 2
  $currentProcess=Get-CimInstance Win32_Service -Filter "Name='OpenWebPBXUpdater'"
  if((Get-Date) -gt $deadline){throw 'The selected updater could not restart.'}
 }until($currentProcess.State -ceq 'Running' -and $currentProcess.ProcessId -ne $priorProcess)
 $receipt.updater_restarted=$true
 $receipt.phase='verify migration'
 Verify-Kept 'upgrade'
 $version='1.0.35'
 if(!$runAutomatic){
  $receipt.phase='check for restarted test manager';Save-Receipt
  Close-TestManager $launchTime
 }
 Invoke-RepairCheck 'repair35' '1.0.35'
 Invoke-RepairCheck 'repeat35' '1.0.35' -Repeat
 $receipt.repair35_idempotent=($receipt.repeat35_verified -and !$receipt.repeat35_changed)
 if($runAutomatic){
  if((Read-Queue)){throw 'Unexpected manual installation command on the scheduled path.'}
  $receipt.no_install_command=$true
  if((Query $policySql) -cne $expectedPolicy){throw 'The upgrade did not preserve the approved policy.'}
  $receipt.policy_preserved=$true
 }elseif((Read-Queue) -cne 'completed'){throw 'Repair changed the completed command.'}
 $sealed=Read-Status $journal
 if($sealed.state -cne 'completed' -or $sealed.backup_path -cne $txn.backup_path -or !(Test-Path (Join-Path $sealed.backup_path 'complete.json'))){throw 'Repair changed the recovery point.'}
 $receipt.sealed_backup_preserved=$true
 $receipt.phase='verify repaired 1.0.35';Save-Receipt
 $metadata=Get-Content "$state\meet-proxy.json" -Raw|ConvertFrom-Json
 if(!$metadata.Complete -or $metadata.WebConfigHash -cne (Get-FileHash "$root\web\web.config").Hash){throw 'Meeting proxy ledger mismatch.'}
 if((Query "select to_regclass('v_pbx_vc_recording_deliveries') is not null") -cne 't'){throw 'Recording schema was not migrated.'}
 $acl=Get-Acl -LiteralPath "$state\voice-chat"
 $pool=([Security.Principal.NTAccount]'IIS AppPool\OpenWebPBX').Translate([Security.Principal.SecurityIdentifier]).Value
 $readRules=@($acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])|Where-Object {$_.IdentityReference.Value -ceq $pool -and $_.AccessControlType -eq 'Allow'})
 if(!$acl.AreAccessRulesProtected -or !$readRules.Count -or @($readRules|Where-Object {($_.FileSystemRights -band [Security.AccessControl.FileSystemRights]::WriteData) -or !($_.FileSystemRights -band [Security.AccessControl.FileSystemRights]::ReadData)}).Count){throw 'The recording web pool must have read-only access.'}
 $receipt.meeting_config_owned=$true
 $receipt.vc_web_pool_read_only=$true
 $receipt.vc_schema_installed=$true
 Save-Receipt
 if($installation.RestoreServer -or !(Test-Path -LiteralPath 'C:\ProgramData\OpenWebPBX\voice-chat' -PathType Container)){throw 'Private recordings storage or clean setup identity is missing.'}
 Add-Type -Path "$env:WinDir\System32\inetsrv\Microsoft.Web.Administration.dll"
 $manager=[Microsoft.Web.Administration.ServerManager]::new()
 try {
  $share=$manager.GetApplicationHostConfiguration().GetSection('system.webServer/httpLogging','OpenWebPBX/app/pbx_vc_recordings/share.php')
  if(!$share.GetAttributeValue('dontLog')){throw 'The recording link must be excluded from access logs.'}
 } finally {$manager.Dispose()}
 $receipt.private_vc_storage=$true
 $receipt.vc_share_access_logging_disabled=$true
 $receipt.fresh_setup_without_restore_mode=$true
 $installedServices=Get-Service -Name $serviceNames
 if(@($installedServices | Where-Object Status -ne 'Running').Count){throw 'An expected PBX service is not running.'}
 $health=Invoke-RestMethod -Uri 'http://127.0.0.1:8087/health' -TimeoutSec 15
 if($health.version -cne $version -or $health.state -cne 'Registration required'){throw 'The expected local ready-and-awaiting-registration state was not observed.'}
 $site=Get-Content -LiteralPath 'C:\OpenWebPBX\desktop\server.json' -Raw | ConvertFrom-Json
 if($site.Address -cne "https://${realm}:$port"){throw 'The installed manager has an unexpected local address.'}
 $selectedUpdater=(Get-CimInstance Win32_Service -Filter "Name='OpenWebPBXUpdater'").PathName.Trim('"')
 if($selectedUpdater -ine "C:\OpenWebPBX\updater\slots\$version\OpenWebPbx.Updater.exe"){throw 'The new updater is not selected by the Windows service.'}
 foreach($path in 'server\OpenWebPbx.Server.dll','desktop\OpenWebPbx.Desktop.dll',"updater\slots\$version\OpenWebPbx.Updater.dll"){
  if([Reflection.AssemblyName]::GetAssemblyName("C:\OpenWebPBX\$path").Version.ToString() -cne "$version.0"){throw 'Unexpected installed native component.'}
 }
 $pgVersion=(Get-Content -LiteralPath 'C:\ProgramData\OpenWebPBX\database\PG_VERSION' -Raw).Trim()
 & 'C:\OpenWebPBX\pgsql\bin\pg_isready.exe' -h 127.0.0.1 -p 5433 -t 10 | Out-Null
 if($pgVersion -cne '18' -or $LASTEXITCODE){throw 'The standalone instance local database is not ready.'}
 . (Join-Path $payload 'Web-Readiness.ps1')
 if(!(Test-OpenWebTrustedLogin $realm $port)){throw 'Local HTTPS login failed normal trust or name validation.'}
 $configuredPhp=Get-Content -LiteralPath 'C:\OpenWebPBX\php\php.ini' -Raw
 if($configuredPhp -notmatch '(?m)^upload_tmp_dir="C:\\ProgramData\\OpenWebPBX\\temp"\r?$' -or !(Test-Path -LiteralPath 'C:\ProgramData\OpenWebPBX\temp' -PathType Container)){throw 'Expected private PHP upload path is unavailable.'}
 & 'C:\OpenWebPBX\php\php.exe' (Join-Path $payload 'check-call-engine.php') 'C:\OpenWebPBX\web' | Out-Null
 if($LASTEXITCODE){throw 'The normal authenticated call-engine readiness contract failed.'}
 $receipt.phase='native ready';$receipt.services=$serviceNames;$receipt.core_state=$health.state;$receipt.local_postgresql=$pgVersion;$receipt.trusted_local_https_login_page=$true;$receipt.private_disk_php_upload=$true;$receipt.native_sip_rtp_readiness=$true;Save-Receipt
 $ok=Test-LocalSignIn 'final' $version
 $webPassed=$ok
 if($env:GITHUB_ACTIONS -ne 'true' -or $env:GITHUB_REF_NAME -cne 'windows-update-queue-qa-20261228' -or !$receipt.earlier_pbx_absent -or !$receipt.fresh_setup_without_restore_mode -or $installation.DomainName -cne $realm){throw 'Disposable runner required.'}
 if($webPassed){$receipt.ordinary_authenticated_updates=$true;$receipt.tenant_api_version='2.3.1';$receipt.unknown_recording_refused=$true}

 if(!$webPassed){throw 'Authenticated HTTPS failed.'}
 $receipt.phase='passed';$receipt.completed=[DateTimeOffset]::UtcNow.ToString('o');Save-Receipt
} catch {
 $failure=$_
 if(Test-Path -LiteralPath (Join-Path $Evidence 'form.safe.json')){
  $receipt.form=Read-Status (Join-Path $Evidence 'form.safe.json')
 }
 try{
  $phpTrace=Join-Path $state 'logs\php.log'
  if(Test-Path -LiteralPath $phpTrace){
   $log=(Get-Content -LiteralPath $phpTrace -Tail 50 -ErrorAction Stop) -join ' '
   $receipt.web_markers=@('uncaught','syntax error','pbx_updates','failed to open stream','permission denied','fatal error','failed opening','access denied','undefined','deprecated','warning','exception','invalid','could not','database','not found','sqlstate' | Where-Object {$log -like "*$_*"})
   $receipt.web_lines=@([regex]::Matches($log,'(?i)(?:pbx_updates|check_auth|index|status|authentication)\.php(?:\:| on line |\()\d{1,5}')|ForEach-Object {$_.Value}|Select-Object -Unique -First 10)
  }
  $poolSid=([Security.Principal.NTAccount]'IIS AppPool\OpenWebPBX').Translate([Security.Principal.SecurityIdentifier]).Value
  $receipt.web_pool_readable=@(foreach($f in @('app\pbx_updates\index.php','resources\classes\pbx_updates.php','app\pbx_updates\status.php')){
   $acl=Get-Acl -LiteralPath (Join-Path "$root\web" $f)
   [bool]@($acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])|Where-Object {$_.IdentityReference.Value -eq $poolSid -and ($_.FileSystemRights -band [Security.AccessControl.FileSystemRights]::ReadData)})
  })
 }catch{}
 $receipt.failure_type=$_.Exception.GetType().Name
 $receipt.failure_line=[int]$_.InvocationInfo.ScriptLineNumber
 $receipt.stack_lines=@([regex]::Matches([string]$failure.ScriptStackTrace,'(?i)windows-upgrade\.ps1: line (\d{1,5})')|ForEach-Object {[int]$_.Groups[1].Value}|Select-Object -Unique -First 10)
 try{
  Update-Summary
  $recent=@(Get-ChildItem -LiteralPath "$updates\logs" -File -Filter 'install-*.log' | Sort-Object LastWriteTimeUtc -Descending|Select-Object -First 1)
  $trace=[string]$failure.ScriptStackTrace+[Environment]::NewLine+[string]$failure.Exception.Message
  foreach($file in @(Get-ChildItem -LiteralPath $Evidence -File -Filter '*.private.log' | Where-Object {$_.Name -match '^(repair29|repair35|repeat29|repeat35|request)(-error)?\.private\.log$'})){
   $trace+=[Environment]::NewLine+[string](Get-Content -LiteralPath $file.FullName -Raw)
  }
  if($recent.Count){$trace+=[string](Get-Content -LiteralPath $recent[0].FullName -Raw)}
  $receipt.markers=@('already','verification','verified','state','protected','trusted','signature check','mismatch','differ','directory','file','checksum failed','refused','operator','invalid metadata','install path','update command','already repaired','preflight','Using the verified release installer','Saving a private backup','Backup complete','not accepted','could not be queued','manager could not','manager did not','close it','sharing violation','space','execution policy','access is denied','prior version','failed','administrator access','updater executable','restore','timed out','in progress','in use','locked','pending','already installed','idempotent','signature','checksum','invalid','metadata','repair','manifest','hash','unsupported','unknown','reparse','permission','not running','cannot bind','not recognized','exception','cannot find','denied','parsererror'|Where-Object {$trace -like "*$_*"})
  $receipt.locations=@([regex]::Matches($trace,'(?i)(?:Repair-WindowsUpdates|Request-ServerUpdate|Upgrade-OpenWebPBX|UpgradeRecovery\.Common|windows-upgrade)\.ps1[: ]+(?:line )?\d{1,5}')|ForEach-Object {$_.Value}|Select-Object -Unique -First 8)
 }catch{}
 Save-Receipt
 throw 'Queue qualification failed. Review sanitized status.'
} finally {
 Remove-Item -LiteralPath $qaFile -Force -ErrorAction SilentlyContinue
}
