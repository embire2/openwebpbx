[CmdletBinding()]
param([Parameter(Mandatory)][string]$Archive,[Parameter(Mandatory)][string]$Evidence,[Parameter(Mandatory)][string]$SHA256)
$ErrorActionPreference='Stop'
$ProgressPreference='SilentlyContinue'
$version='1.0.29'
$realm='openwebpbx-qa135.invalid'
$port=18443
$started=[DateTimeOffset]::UtcNow
$installerLog=Join-Path $Evidence 'install.private.log'
$final=Join-Path $Evidence 'upgrade.safe.json'
if($PSVersionTable.PSEdition -ne 'Desktop' -or [Threading.Thread]::CurrentThread.GetApartmentState() -ne 'MTA') {throw 'Use native Windows PowerShell in the documented MTA mode.'}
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
$receipt=[ordered]@{version=$version;phase='baseline';windows=$os.Caption;build=$os.BuildNumber;installation_type=$edition;system_drive_bytes_free=$free;windows_iis_preinstalled=[bool]$iisWasInstalled;vc_runtime_before=([string]$vc.Version);earlier_pbx_absent=$true;earlier_pbx_services_absent=$true;database_port_clear=$true;archive_sha256=$SHA256;scope='clean GitHub Windows Server 2025 runner; signed 1.0.29 to 1.0.35 installed helper and operator rollback on local certificates with synthetic data'}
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
try {
 & $installer -DomainName $realm -HttpsPort $port -LocalCertificate -AdminEmail $admin -AdminPassword $password *> $installerLog
 $receipt.ordinary_initializer_returned=$true
 $engineDb=Get-Item -LiteralPath 'C:\Program Files\FreeSWITCH\db' -Force
 if(!$engineDb.PSIsContainer -or ($engineDb.Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'The installer did not provision an ordinary FreeSWITCH database directory.'}
 $receipt.engine_database_directory_created=$true
 $installation=Get-Content -LiteralPath 'C:\ProgramData\OpenWebPBX\installation.json' -Raw | ConvertFrom-Json
 if($installation.Version -cne $version -or !$installation.Completed){throw 'The native installer did not commit its expected release.'}
 if($env:GITHUB_ACTIONS -cne 'true' -or $env:GITHUB_REF_NAME -cne 'windows-signed-qa-1.0.35' -or $installation.DomainName -cne $realm -or $installation.RestoreServer -or $installation.Version -cne '1.0.29'){throw 'Use only the disposable, newly installed 1.0.29 test system.'}
 $state='C:\ProgramData\OpenWebPBX'
 $root='C:\OpenWebPBX'
 $tools=Join-Path $root 'tools'
 $helper=Join-Path $tools 'Upgrade-OpenWebPBX.ps1'
 $journal=Join-Path $state 'updates\install-journal.json'
 $releaseDir=Join-Path $state 'updates\qa135'
 $null=New-Item -ItemType Directory -Path $releaseDir
 Set-Acl -LiteralPath $releaseDir -AclObject $workAcl
 $update=Join-Path $releaseDir 'openwebpbx-1.0.35-windows-x64.zip'
 $signed=Join-Path $releaseDir 'windows-update-manifest.json'
 $ordered=Join-Path $releaseDir 'windows-upgrade-path.json'
 foreach($file in $update,$signed,$ordered){
  $original=Join-Path (Split-Path $Archive -Parent) (Split-Path $file -Leaf)
  [IO.File]::Copy($original,$file)
 }
 if((Get-FileHash $update).Hash.ToLowerInvariant() -cne $env:RELEASE_SHA256){throw 'The update bytes changed while staging.'}
 $receipt.upgrade_sha256=$env:RELEASE_SHA256
 function Query([string]$Sql){
  $env:PGPASSWORD=$installation.PostgresPassword
  try{
   $data=& "$root\pgsql\bin\psql.exe" -X -h 127.0.0.1 -p 5433 -U postgres -d fusionpbx -w -v ON_ERROR_STOP=1 -At -c $Sql 2>> (Join-Path $Evidence 'database.private.log')
   if($LASTEXITCODE){throw 'Protected database comparison query failed.'}
   return ($data -join '|')
  }finally{Remove-Item Env:\PGPASSWORD -ErrorAction SilentlyContinue}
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
  $receipt[$Step+'_media']=((Get-FileHash -LiteralPath $marker).Hash -ceq $mediaHash)
  $installedState=Get-Content -LiteralPath "$state\installation.json" -Raw|ConvertFrom-Json
  foreach($field in 'PostgresPassword','DatabasePassword','SwitchPassword','AdminEmail','DomainName'){
   if(!$installation.$field -or $installation.$field -cne $installedState.$field){throw 'A protected installation field changed.'}
  }
  $receipt[$Step+'_protected_install_fields']=5
  if($verified.Count -ne 6 -or !$receipt[$Step+'_media']){throw 'Protected data did not survive the operation.'}
 }
 $receipt.phase='baseline live';Save-Receipt
 if(@(Get-Service -Name $serviceNames|Where-Object Status -ne 'Running').Count -or (Invoke-RestMethod 'http://127.0.0.1:8087/health' -TimeoutSec 10).version -cne '1.0.29'){throw 'The old server must be running first.'}
 function Get-WorkerFlags {
  foreach($jobName in 'OpenWebPBX-Backups','OpenWebPBX-Protection','OpenWebPBX-TenantDomains','OpenWebPBX-Onboarding'){
   $job=Get-ScheduledTask -TaskName $jobName -TaskPath '\' -ErrorAction Stop
   if(@($job).Count -ne 1 -or $job.Settings.Enabled -isnot [bool]){throw 'A PBX worker schedule is unavailable.'}
   "$jobName=$($job.Settings.Enabled)"
  }
 }
 if($env:OWPBX_QA_DISABLED_WORKER -ceq 'true'){
  if($env:GITHUB_ACTIONS -cne 'true' -or $env:RUNNER_ENVIRONMENT -cne 'github-hosted' -or !$receipt.earlier_pbx_absent){throw 'Only a clean disposable runner can exercise disabled worker preservation.'}
  Disable-ScheduledTask -TaskName OpenWebPBX-TenantDomains -TaskPath '\' -ErrorAction Stop|Out-Null
  $receipt.fixture_disabled_tenant_domains=$true
 }else{$receipt.fixture_disabled_tenant_domains=$false}
 $workerFlags=@(Get-WorkerFlags)
 if($receipt.fixture_disabled_tenant_domains -and 'OpenWebPBX-TenantDomains=False' -cnotin $workerFlags){throw 'The synthetic disabled job state was not applied.'}
 if($workerFlags.Count -ne 4){throw 'Missing an original worker schedule.'}
 $receipt.original_worker_schedules=4
 $before=@(Fingerprint)
 if($before.Count -ne 6 -or $before[0] -like '0|*' -or $before[1] -like '0|*'){throw 'Baseline data incomplete.'}
 $marker=Join-Path $state 'storage\synthetic-upgrade-media.wav'
 $tone=Get-ChildItem -LiteralPath "$root\web\app\pbx_setup\resources\prompts" -File -Filter '*.wav'|Select-Object -First 1
 [IO.File]::Copy($tone.FullName,$marker)
 $mediaHash=(Get-FileHash -LiteralPath $marker).Hash
 $originalWeb=(Get-FileHash -LiteralPath "$root\web\web.config").Hash
 $originalMeet=(Get-FileHash -LiteralPath "$state\meet-proxy.json").Hash
 $originalHelper=(Get-FileHash -LiteralPath $helper).Hash
 $loader=(Get-Content -LiteralPath "$state\updater-install.json" -Raw|ConvertFrom-Json).Executable
 $receipt.phase='verifying signed plan';Save-Receipt
 $plan=& $loader --verify-windows-upgrade-path --latest-feed-envelope $signed --upgrade-catalogue $ordered
 if($LASTEXITCODE){throw 'The released updater rejected the signed plan.'}
 $plan=$plan|ConvertFrom-Json
 if($plan.installed_version -cne '1.0.29' -or $plan.latest_version -cne '1.0.35' -or $plan.steps.Count -ne 1 -or $plan.steps[0].asset.sha256 -cne $env:RELEASE_SHA256 -or $plan.steps[0].minimum_version -cne '1.0.29'){throw 'Unexpected upgrade decision.'}
 $receipt.signed_plan_sequence=$plan.catalogue_trust.sequence
 $receipt.signed_path_accepted=$true
 function Apply-Step([string]$Name,[string[]]$Options,[string]$Target=$helper){
  $receipt.phase=$Name
  $receipt[$Name+'_free_gib']=[Math]::Round((Get-PSDrive C).Free / 1GB,1)
  Save-Receipt
  $log=Join-Path $Evidence ($Name+'.private.log')
  $argsList=@('-NoProfile','-NonInteractive','-Mta','-ExecutionPolicy','Bypass','-File',$Target)+$Options
  $proc=Start-Process -FilePath "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe" -ArgumentList $argsList -Wait -PassThru -NoNewWindow -WorkingDirectory $tools -RedirectStandardOutput $log -RedirectStandardError ($log+'.stderr')
  $receipt[$Name+'_exit']=$proc.ExitCode
  $trace=[string](Get-Content $log -Raw)+[string](Get-Content ($log+'.stderr') -Raw)
  $receipt[$Name+'_delegated']=($trace -like '*Using the verified release installer*')
  if(Test-Path -LiteralPath $journal){$receipt[$Name+'_journal']=(Get-Content $journal -Raw|ConvertFrom-Json).state}
  if($proc.ExitCode){
   if($Name -eq 'rollback' -and (Test-Path -LiteralPath $operatorFailure)){
    $brief=Get-Content $operatorFailure -Raw|ConvertFrom-Json
    $receipt.restore_lines=$brief.restore_lines
    $receipt.copy_failure=$brief.copy_failure
    $receipt.rollback_error=@($brief.source_basename,$brief.source_line,$brief.win32_code)
   }
   $receipt.private_log_markers=@('complete update transaction','Verifying','passed preflight','Saving a private backup','Backup complete','Restoring the previous','recovery needs attention','previous installation','updated phone listener','meeting proxy','API documentation','web configuration','local codec','could not be verified','Use Update Now','SQL','restore','failed','recovered','meeting','timed out','missing','Waiting','cannot find','Access is denied'|Where-Object {$trace.Contains($_)})
   $receipt.fault_locations=@([regex]::Matches($trace,'([a-zA-Z0-9_.-]+\.(?:ps1|php))(?::| on line )(\d{1,5})')|ForEach-Object {$_.Value}|Select-Object -Unique -First 12)
   $receipt.stack_frames=@([regex]::Matches($trace,'([a-zA-Z0-9_.-]+\.ps1): line (\d{1,5})')|ForEach-Object {$_.Value}|Select-Object -Unique -First 10)
   $receipt.last_failure_type=if($trace -match 'CategoryInfo\s+:\s+(\w+)'){$Matches[1]}else{'unclassified'}
   Save-Receipt;throw 'An installed upgrade or recovery step failed.'
  }
  Save-Receipt
 }
 $argsUpdate=@('-Archive',$update,'-FeedEnvelope',$signed,'-TargetVersion','1.0.35')
 $env:OPENWEBPBX_UPGRADE_CATALOGUE=$ordered
 $env:OPENWEBPBX_UPGRADE_LATEST=$signed
 try{
  Apply-Step 'preflight' ($argsUpdate+@('-Check'))
  if(!$receipt.preflight_delegated -or (Get-Content "$state\installation.json" -Raw|ConvertFrom-Json).Version -cne '1.0.29' -or (Get-FileHash $helper).Hash -cne $originalHelper){throw 'Unexpected change before installation.'}
  Apply-Step 'upgrade' $argsUpdate
 }finally{Remove-Item Env:\OPENWEBPBX_UPGRADE_CATALOGUE,Env:\OPENWEBPBX_UPGRADE_LATEST -ErrorAction SilentlyContinue}
 $txn=Get-Content $journal -Raw|ConvertFrom-Json
 if(!$receipt.upgrade_delegated -or $txn.state -cne 'completed' -or $txn.previous_version -cne '1.0.29' -or $txn.version -cne '1.0.35' -or !(Test-Path (Join-Path $txn.backup_path 'complete.json'))){throw 'A durable backup and successful journal are required.'}
 $receipt.completed_sealed_backup=$true
 $receipt.phase='new updater restart';Save-Receipt
 $priorProcess=(Get-CimInstance Win32_Service -Filter "Name='OpenWebPBXUpdater'").ProcessId
 Start-ScheduledTask -TaskName OpenWebPBX-Updater-Restart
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
 & "$payload\backup-runtime\python.exe" -I -B (Join-Path $PSScriptRoot 'windows-local-login.py') "https://${realm}:$port" $qaFile
 $webPassed=($LASTEXITCODE -eq 0)
 if($env:GITHUB_ACTIONS -ne 'true' -or $env:GITHUB_REF_NAME -cne 'windows-signed-qa-1.0.35' -or !$receipt.earlier_pbx_absent -or !$receipt.fresh_setup_without_restore_mode -or $installation.DomainName -cne $realm){throw 'Disposable runner required.'}
 if($webPassed){$receipt.ordinary_authenticated_updates=$true;$receipt.tenant_api_version='2.3.1';$receipt.unknown_recording_refused=$true}
 $receipt.phase='isolated feature tests'
 Save-Receipt
 $php='C:\OpenWebPBX\php\php.exe'
 $utf8=New-Object System.Text.UTF8Encoding($false)
 $env:PGHOST='127.0.0.1'
 $env:PGPORT='5433'
 $env:PGUSER='postgres'
 $env:PGDATABASE='postgres'
 $env:OPENWEB_TEST_DSN='pgsql:host=127.0.0.1;port=5433;dbname=postgres'
 $env:TEST_RECORDINGS_ROOT='C:/ProgramData/OpenWebPBX/voice-chat'
 Push-Location 'C:\OpenWebPBX\web'
 try {
  foreach($fixture in 'pbx_call_records','pbx_trunk_numbers','pbx_vc_recordings'){
   $test=Join-Path $Evidence ($fixture+'.php')
   $src=[IO.File]::ReadAllText((Join-Path $env:GITHUB_WORKSPACE "tests\$fixture.php"))
   $src=$src.Replace('dirname(__DIR__)',"'C:/OpenWebPBX/web'")
   $src=$src.Replace("getenv('PGUSER'), '',", "getenv('PGUSER'), getenv('PGPASSWORD'),").Replace("'postgres',null,[PDO::","'postgres',getenv('PGPASSWORD'),[PDO::")
   [IO.File]::WriteAllText($test,$src,$utf8)
   $log=Join-Path $Evidence ($fixture+'.private.log')
   if($fixture -ne 'pbx_call_records'){$env:PGPASSWORD=$installation.PostgresPassword}
   $testRun=Start-Process -FilePath $php -ArgumentList @('-d','display_errors=1','-d','log_errors=0',$test) -Wait -PassThru -NoNewWindow -RedirectStandardOutput $log -RedirectStandardError ($log+'.stderr')
   $exit=$testRun.ExitCode
   Remove-Item Env:\PGPASSWORD -ErrorAction SilentlyContinue
   $output=[string](Get-Content $log -Raw)+[string](Get-Content ($log+'.stderr') -Raw)
   $expected=@{pbx_call_records='PASS: \d+ native call-record';pbx_trunk_numbers='"actual_isolated_postgresql": true';pbx_vc_recordings='Disabling email preserves administrator playback'}
   $receipt[$fixture]=($exit -eq 0 -and $output -match $expected[$fixture])
   if(!$receipt[$fixture]){
    $receipt[($fixture+'_exit')]=$exit
    if($output -match '(?i)([A-Za-z0-9_-]+\.php)(?: on line |:)(\d+)'){
     $receipt[($fixture+'_source')]=$Matches[1]
     $receipt[($fixture+'_line')]=[int]$Matches[2]
    }
    if($output -match 'SQLSTATE\[(\w{5})\]'){$receipt[($fixture+'_sqlstate')]=$Matches[1]}
   }
   Save-Receipt
  }
 } finally {Remove-Item Env:\PGPASSWORD -ErrorAction SilentlyContinue;Pop-Location}
 if(!$webPassed){throw 'Administrator or API HTTPS checks failed.'}
 if(!$receipt.pbx_call_records -or !$receipt.pbx_trunk_numbers -or !$receipt.pbx_vc_recordings){throw 'Inspect the isolated Windows feature receipt.'}
 $receipt.phase='independent operator'
 Save-Receipt
 $work=Join-Path $env:RUNNER_TEMP ('openwebpbx-updater-'+[Guid]::NewGuid().ToString('N'))
 New-Item -ItemType Directory -Path $work|Out-Null
 & icacls.exe $work /inheritance:r /grant:r '*S-1-5-32-544:(OI)(CI)F' '*S-1-5-18:(OI)(CI)F'|Out-Null
 if($LASTEXITCODE){throw 'Could not secure the operator check.'}
 $testRoot=Split-Path $PSScriptRoot -Parent
 $operatorTask=Join-Path $testRoot 'windows-operator-restore-task.ps1'
 $operatorWrapper=Join-Path $testRoot 'windows-operator-restore-diagnostic.ps1'
 $operatorContext=Join-Path $work 'operator-restore-context.private.json'
 $operatorFailure=Join-Path $work 'operator-restore-error.safe.json'
 function OperatorHash($Path){(Get-FileHash -LiteralPath $Path -Algorithm SHA256).Hash.ToLowerInvariant()}
 $operatorIssued=[DateTimeOffset]::UtcNow
 $request=@{schema=1;actor_mode='operator';operation_uuid=[guid]::NewGuid().ToString('D')
  run_id=$env:GITHUB_RUN_ID;source_commit=$env:GITHUB_SHA;computer_name=$env:COMPUTERNAME
  boot_utc=$os.LastBootUpTime.ToUniversalTime().ToString('o');runner_temp=$env:RUNNER_TEMP
  operator_started_utc=$operatorIssued.ToString('o');operator_deadline_utc=$operatorIssued.AddSeconds(1200).ToString('o')
  helper_path=$helper;helper_sha256=(OperatorHash $helper);wrapper_path=$operatorWrapper;wrapper_sha256=(OperatorHash $operatorWrapper)
  task_launcher_sha256=(OperatorHash $operatorTask);backup_path=$txn.backup_path;failure_output=$operatorFailure}
 [IO.File]::WriteAllText($operatorContext,($request|ConvertTo-Json -Compress),[Text.UTF8Encoding]::new($false))
 Apply-Step 'rollback' @('-Context',$operatorContext) $operatorTask
 $receipt.operator_actor='independent operator, installed helper, original ancestry protection'
 $until=(Get-Date).AddSeconds(120)
 do{
  Start-Sleep -Seconds 2
  $recovered=Get-CimInstance Win32_Service -Filter "Name='OpenWebPBXUpdater'"
  if((Get-Date) -gt $until){throw 'The original updater has not recovered.'}
 }until($recovered.State -ceq 'Running' -and $recovered.PathName.Trim('"') -ieq $loader -and $recovered.ProcessId -ne $currentProcess.ProcessId)
 $receipt.recovered_baseline_worker=$true
 Save-Receipt
 Verify-Kept 'rollback'
 $restored=Get-Content -LiteralPath "$state\installation.json" -Raw|ConvertFrom-Json
 if($receipt.rollback_journal -cne 'rolled_back' -or $restored.Version -cne '1.0.29' -or (Get-FileHash "$root\web\web.config").Hash -cne $originalWeb -or (Get-FileHash "$state\meet-proxy.json").Hash -cne $originalMeet -or (Get-FileHash $helper).Hash -cne $originalHelper){throw 'The rollback did not restore the original installation.'}
 if(@(Get-Service -Name $serviceNames|Where-Object Status -ne 'Running').Count -or (Invoke-RestMethod 'http://127.0.0.1:8087/health' -TimeoutSec 10).version -cne '1.0.29' -or !(Test-OpenWebTrustedLogin $realm $port)){throw 'The original system was not ready after rollback.'}
 $receipt.operator_rollback_verified=$true
 $receipt.phase='passed';$receipt.ordinary_authenticated_updates=$true;$receipt.completed=[DateTimeOffset]::UtcNow.ToString('o');$receipt.duration_seconds=[math]::Round(([DateTimeOffset]::UtcNow-$started).TotalSeconds,3);Save-Receipt
} catch {
 $receipt.failure_type=$_.Exception.GetType().FullName
 $receipt.failure_script=Split-Path -Leaf $_.InvocationInfo.ScriptName
 $receipt.failure_line=$_.InvocationInfo.ScriptLineNumber
 foreach($key in 'command_basename','command_exit','caller_basename','caller_line'){
  if($_.Exception.Data.Contains($key)){$receipt[$key]=$_.Exception.Data[$key]}
 }
 Save-Receipt
 throw "Private qualification failed at $($receipt.phase). Review the safe receipt."
} finally {
 Remove-Item -LiteralPath $qaFile -Force -ErrorAction SilentlyContinue
}
