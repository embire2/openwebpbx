[CmdletBinding()]
param([Parameter(Mandatory)][string]$Archive,[Parameter(Mandatory)][string]$Evidence,[Parameter(Mandatory)][string]$ArchiveHash)
$ErrorActionPreference='Stop'
$ProgressPreference='SilentlyContinue'
$version='1.0.39'
if($env:GITHUB_ACTIONS -cne 'true' -or $env:GITHUB_REPOSITORY -cne 'embire2/openwebpbx' -or $env:GITHUB_REF -cne 'refs/heads/windows-qa-1.0.39' -or $env:RUNNER_ENVIRONMENT -cne 'github-hosted'){throw 'Use the disposable GitHub runner only.'}
$realm='openwebpbx-qa139.invalid'
$port=18443
$started=[DateTimeOffset]::UtcNow
$installerLog=Join-Path $Evidence 'install.private.log'
$final=Join-Path $Evidence 'fresh-install.safe.json'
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
if((Get-FileHash -LiteralPath $Archive -Algorithm SHA256).Hash.ToLowerInvariant() -cne $ArchiveHash){throw 'Installer bytes differ from the frozen package.'}
$receipt=[ordered]@{version=$version;release_source=$env:RELEASE_SOURCE;release_asset=$env:RELEASE_ASSET;phase='baseline';windows=$os.Caption;build=$os.BuildNumber;installation_type=$edition;system_drive_bytes_free=$free;windows_iis_preinstalled=[bool]$iisWasInstalled;vc_runtime_before=([string]$vc.Version);earlier_pbx_absent=$true;earlier_pbx_services_absent=$true;database_port_clear=$true;archive_sha256=$ArchiveHash;scope='clean GitHub Windows Server 2025 runner; isolated local-certificate fresh setup without managed registration'}
function Save-Receipt {
 $receipt | ConvertTo-Json -Depth 5 | Set-Content -LiteralPath $final -Encoding UTF8
 Write-Host ('Windows standalone qualification: '+$receipt.phase)
}
Save-Receipt
$payload='C:\OW39QA'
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
if($package.version -cne $version -or $package.package_type -cne 'full' -or $package.previous_installation_required -isnot [bool] -or $package.previous_installation_required){throw 'The standalone archive contract is invalid.'}
$installer=Join-Path $payload 'Install-OpenWebPBX.ps1'
$helperAcl=Get-Acl -LiteralPath "$payload\windows-log.php"
$helperRules=@($helperAcl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier]))
$helperOwner=$helperAcl.GetOwner([Security.Principal.SecurityIdentifier]).Value
$sourceGuardWriters=@($helperRules | Where-Object {$_.AccessControlType -eq 'Allow' -and $_.IdentityReference.Value -notin 'S-1-5-18','S-1-5-32-544'})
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
 $webChecks=@('app/pbx_api_docs/reference.json','app/pbx_setup/user-wizard.php','app/pbx_setup/resources/user-minutes.sql',
  'app/pbx_setup/resources/phone_health.sql','resources/classes/pbx_user_wizard.php','resources/classes/pbx_user_minutes.php',
  'resources/classes/pbx_trunk_diagnostics.php','resources/classes/pbx_windows_health_stream.php',
  'resources/classes/pbx_windows_event_guard.php','resources/classes/pbx_provider_health_evidence.php',
  'resources/classes/pbx_did_schedule.php','resources/classes/pbx_did_routes.php')
 foreach($item in $webChecks){
  if((Get-FileHash -LiteralPath "$payload\web\$item").Hash -cne (Get-FileHash -LiteralPath "C:\OpenWebPBX\web\$item").Hash){throw 'Installed 1.0.39 feature files differ from package.'}
 }
 $receipt.installed_feature_files=$webChecks.Count
 $observer=Get-ScheduledTask -TaskName 'OpenWebPBX-PhoneHealth'
 if(!$observer.Settings.Enabled){throw 'The scheduled registration observer is disabled.'}
 $receipt.phone_health_task_enabled=$true
 $voices=& "$payload\backup-runtime\python.exe" -I -B (Join-Path $PSScriptRoot 'windows-voices.py') $payload
 if($LASTEXITCODE -or $voices -cne '4915'){throw 'Installed voice pack verification failed.'}
 $receipt.installed_voice_hashes=[int]$voices
 $receipt.installed_voice_marker=$true
 $receipt.phase='native ready';$receipt.services=$serviceNames;$receipt.core_state=$health.state;$receipt.local_postgresql=$pgVersion;$receipt.trusted_local_https_login_page=$true;$receipt.private_disk_php_upload=$true;$receipt.native_sip_rtp_readiness=$true;Save-Receipt
 & "$payload\backup-runtime\python.exe" -I -B (Join-Path $PSScriptRoot 'windows-local-login.py') "https://${realm}:$port" $qaFile
 $webPassed=($LASTEXITCODE -eq 0)
 if($env:GITHUB_ACTIONS -ne 'true' -or $env:GITHUB_REF_NAME -cne 'windows-qa-1.0.39' -or !$receipt.earlier_pbx_absent -or !$receipt.fresh_setup_without_restore_mode -or $installation.DomainName -cne $realm){throw 'Disposable runner required.'}
 if($webPassed){$receipt.ordinary_authenticated_updates=$true;$receipt.tenant_api_version='2.8.0';$receipt.unknown_recording_refused=$true}
 $receipt.phase='isolated feature tests'
 Save-Receipt
 $php='C:\OpenWebPBX\php\php.exe'
 $utf8=New-Object System.Text.UTF8Encoding($false)
 $env:PGHOST='127.0.0.1'
 $env:PGPORT='5433'
 $env:PGUSER='postgres'
 $env:PGDATABASE='postgres'
 $env:OPENWEB_TEST_DSN='pgsql:host=127.0.0.1;port=5433;dbname=postgres'
 $env:OPENWEBPBX_TEST_PG_DSN=$env:OPENWEB_TEST_DSN
 $env:TEST_RECORDINGS_ROOT='C:/ProgramData/OpenWebPBX/voice-chat'
 Push-Location 'C:\OpenWebPBX\web'
 try {
  $expected=[ordered]@{
   pbx_call_records='PASS: \d+ native call-record'
   pbx_trunk_numbers='"actual_isolated_postgresql": true'
   pbx_vc_recordings='Disabling email preserves administrator playback'
   pbx_user_minutes='PASS \d+ user minute admin, serial admission, scope, rollover, debit and queued email checks'
   pbx_trunk_diagnostics='Passed \d+ SIP diagnostics checks'
   windows_health_subscription='"state":"passed".*"actual_loopback_tcp":true.*"actual_windows_native":true'
   windows_gateway_events='"state":"passed".*"storage_double":true.*"firewall_double":true'
   windows_installed_events='PASS local FreeSWITCH subscription and isolated PostgreSQL registration events'
  }
  foreach($fixture in $expected.Keys){
   $test=Join-Path $Evidence ($fixture+'.php')
   $fixturePath=Join-Path $env:GITHUB_WORKSPACE "tests\$fixture.php"
   if($fixture -eq 'windows_installed_events'){$fixturePath=Join-Path $PSScriptRoot 'windows-installed-events.php'}
   $src=[IO.File]::ReadAllText($fixturePath)
   $src=$src.Replace('dirname(__DIR__)',"'C:/OpenWebPBX/web'")
   $src=$src.Replace("getenv('PGUSER'), '',", "getenv('PGUSER'), getenv('PGPASSWORD'),").Replace("'postgres',null,[PDO::","'postgres',getenv('PGPASSWORD'),[PDO::")
   [IO.File]::WriteAllText($test,$src,$utf8)
   $log=Join-Path $Evidence ($fixture+'.private.log')
   if($fixture -in 'pbx_trunk_numbers','pbx_vc_recordings','pbx_user_minutes'){$env:PGPASSWORD=$installation.PostgresPassword}
   $testRun=Start-Process -FilePath $php -ArgumentList @('-d','display_errors=1','-d','log_errors=0',$test) -Wait -PassThru -NoNewWindow -RedirectStandardOutput $log -RedirectStandardError ($log+'.stderr')
   $exit=$testRun.ExitCode
   Remove-Item Env:\PGPASSWORD -ErrorAction SilentlyContinue
   $output=[string](Get-Content $log -Raw)+[string](Get-Content ($log+'.stderr') -Raw)
   $receipt[$fixture]=($exit -eq 0 -and $output -match $expected[$fixture])
   if($receipt[$fixture] -and $output -match '(?:PASS: |PASS |Passed |"checks":|"controls": )(\d+)'){
    $receipt[($fixture+'_checks')]=[int]$Matches[1]
   }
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
 foreach($fixture in $expected.Keys){if(!$receipt[$fixture]){throw 'Inspect the isolated Windows feature receipt.'}}
 if(@(Get-Service -Name $serviceNames | Where-Object Status -ne 'Running').Count){throw 'A service stopped before the final check.'}
 $receipt.final_services_running=$true
 $receipt.phase='passed';$receipt.ordinary_authenticated_updates=$true;$receipt.completed=[DateTimeOffset]::UtcNow.ToString('o');$receipt.duration_seconds=[math]::Round(([DateTimeOffset]::UtcNow-$started).TotalSeconds,3);Save-Receipt
} catch {
 $receipt.failure_type=$_.Exception.GetType().FullName
 $receipt.failure_script=Split-Path -Leaf $_.InvocationInfo.ScriptName
 $receipt.failure_line=$_.InvocationInfo.ScriptLineNumber
 foreach($key in 'command_basename','command_exit','caller_basename','caller_line'){
  if($_.Exception.Data.Contains($key)){$receipt[$key]=$_.Exception.Data[$key]}
 }
 Save-Receipt
 throw 'Clean setup or its assertions failed. Refer to the sanitized receipt.'
} finally {
 Remove-Item -LiteralPath $qaFile -Force -ErrorAction SilentlyContinue
}
