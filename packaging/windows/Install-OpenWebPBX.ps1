[CmdletBinding()]
param(
 [string]$DomainName='localhost',
 [string]$PublicAddress='',
 [int]$HttpsPort=8443,
 [string]$CertificateThumbprint='',
 [string]$AdminEmail,
 [SecureString]$AdminPassword,
 [switch]$LocalCertificate,
 [switch]$EnablePublicAccess,
 [switch]$RestoreServer,
 [switch]$BootstrapRegistration,
 [switch]$Check,
 [switch]$Help
)
$ErrorActionPreference='Stop'
$ProgressPreference='SilentlyContinue'
if($Help){
 Write-Host 'OpenWeb PBX full standalone Windows Server 2025 installer.'
 Write-Host 'No earlier OpenWeb PBX installation is required. The installer sets up the local database and all services.'
 Write-Host 'Extract the complete ZIP, then open Start-OpenWebPBX.cmd for guided setup.'
 Write-Host 'Read-only package check: powershell.exe -NoProfile -File .\Install-OpenWebPBX.ps1 -Check'
 Write-Host 'Existing servers use their signed automatic updater. This fresh installer never overwrites a completed PBX.'
 return
}
if($Check -and @($PSBoundParameters.Keys|Where-Object {$_ -ne 'Check'}).Count){throw 'Use -Check on its own; it never installs or changes the PBX.'}
& (Join-Path $PSScriptRoot 'Check-Installation.ps1') -PackageRoot $PSScriptRoot
if($Check){return}
if(![Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)){throw 'Open Windows PowerShell as administrator for installation, or use -Check for a read-only package check.'}
if($PSVersionTable.PSEdition -eq 'Core'){throw 'Open Windows PowerShell (powershell.exe) as administrator to install this server. It provides native IIS management.'}
$env:PSModulePath=$PSHOME+'\Modules;'+[Environment]::GetFolderPath('ProgramFiles')+'\WindowsPowerShell\Modules'
$root='C:\OpenWebPBX'; $private=Join-Path $env:ProgramData 'OpenWebPBX'; $configRoot=Join-Path $env:ProgramData 'fusionpbx'
if(!$PSBoundParameters.ContainsKey('DomainName') -and !$PSBoundParameters.ContainsKey('BootstrapRegistration') -and !$CertificateThumbprint -and !$LocalCertificate -and !$EnablePublicAccess){$BootstrapRegistration=$true}
if($BootstrapRegistration){
 if($PSBoundParameters.ContainsKey('DomainName') -or $CertificateThumbprint -or $EnablePublicAccess){throw 'Bootstrap registration chooses its own managed address and initial setup certificate. Do not combine it with a hostname, certificate or public-access setup.'}
 $DomainName='node-'+[Guid]::NewGuid().ToString('N')+'.openwebpbx.com';$LocalCertificate=$true
}
$os=Get-CimInstance Win32_OperatingSystem
$windowsEdition=Get-ItemProperty -LiteralPath 'HKLM:\SOFTWARE\Microsoft\Windows NT\CurrentVersion' -Name InstallationType
if($os.ProductType -eq 1 -or $os.Caption -notmatch 'Windows Server 2025' -or [Environment]::OSVersion.Version.Build -lt 26100 -or $windowsEdition.InstallationType -cne 'Server'){throw 'This full server release requires Windows Server 2025 x64 with Desktop Experience.'}
if((Test-Path 'C:\Program Files\FreeSWITCH\FreeSwitch.dll') -and !(Test-Path "$private\installation.json")){throw 'An existing call engine is present outside this installation. Preserve it and choose an empty Windows server.'}
if ($DomainName -notmatch '^[a-zA-Z0-9.-]+$' -or $HttpsPort -lt 1 -or $HttpsPort -gt 65535) { throw 'Enter a valid server name and HTTPS port.' }
$DomainName=$DomainName.ToLowerInvariant()
if($DomainName.EndsWith('.openwebpbx.com',[StringComparison]::OrdinalIgnoreCase)){
 if($PSBoundParameters.ContainsKey('HttpsPort')){
  if($HttpsPort -ne 443){throw 'Setup for a managed tenant address requires HTTPS port 443.'}
 }else{$HttpsPort=443}
}
if (!$CertificateThumbprint -and !$LocalCertificate -and !$EnablePublicAccess) { throw 'Supply -CertificateThumbprint for a trusted certificate, or -LocalCertificate for a local test installation.' }
if ($CertificateThumbprint) {
 $selectedCertificate=Get-Item -LiteralPath "Cert:\LocalMachine\My\$CertificateThumbprint"
 if (!$selectedCertificate.HasPrivateKey -or $selectedCertificate.NotAfter -le (Get-Date) -or $selectedCertificate.NotBefore -gt (Get-Date)) { throw 'Choose a current certificate with its private key installed on this server.' }
}
if (!(Test-Path "$PSScriptRoot\web\resources\require.php") -or !(Test-Path "$PSScriptRoot\server\OpenWebPbx.Server.exe")) { throw 'Extract the complete Windows release package before running the installer.' }
. "$PSScriptRoot\Restore-Gates.ps1"
. "$PSScriptRoot\Web-Readiness.ps1"
. "$PSScriptRoot\CallRecords.Common.ps1"
. "$PSScriptRoot\Support-Recovery.ps1"
Assert-OpenWebUpgradeAllowed -StateRoot $private
foreach($target in $root,$private,$configRoot){
 $ancestor=[IO.Path]::GetFullPath($target)
 while($ancestor){
  if(Test-Path -LiteralPath $ancestor){
   $item=Get-Item -LiteralPath $ancestor -Force -ErrorAction Stop
   if(!$item.PSIsContainer -or ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'The installation target contains a link, junction or unexpected file. Preserve the existing server and review its setup path.'}
  }
  $parent=[IO.Path]::GetDirectoryName($ancestor)
  if(!$parent -or $parent -eq $ancestor){break};$ancestor=$parent
 }
}
if(Test-Path "$private\installation.json"){
 $installationItem=Get-Item -LiteralPath "$private\installation.json" -Force
 if($installationItem.PSIsContainer -or ($installationItem.Attributes -band [IO.FileAttributes]::ReparsePoint) -or $installationItem.Length -gt 1048576){throw 'The existing private installation state needs administrator review.'}
 $existingInstallation=Get-Content "$private\installation.json" -Raw | ConvertFrom-Json
 if($existingInstallation.Completed){throw 'OpenWeb PBX is already installed. Use Admin or the signed upgrade installer.'}
 if($existingInstallation.Version -isnot [string] -or $existingInstallation.Version -cne (Get-Content -LiteralPath "$PSScriptRoot\VERSION" -Raw).Trim() -or ($existingInstallation.PSObject.Properties['Completed'] -and $existingInstallation.Completed -isnot [bool])){throw 'An incomplete installation from another release is present. Resume its original installer or recover that server before installing a new release.'}
}else{
 foreach($marker in "$root\web\resources\require.php","$root\server\OpenWebPbx.Server.exe","$root\desktop\OpenWebPbx.Desktop.exe","$private\database\PG_VERSION"){
  if(Test-Path -LiteralPath $marker){throw 'Existing PBX files or a database are present without their installation state. This fresh installer will not overwrite them.'}
 }
 foreach($name in 'OpenWebPBX','OpenWebPBX-Database','OpenWebPBXUpdater'){
  if(Get-Service -Name $name -ErrorAction SilentlyContinue){throw 'An existing PBX service is present without its installation state. Preserve it and use its documented recovery procedure.'}
 }
}
if ((Test-Path "$configRoot\config.conf") -and !(Test-Path "$private\installation.json")) { throw 'An existing PBX configuration is present. This installer will not overwrite it.' }
& "$PSScriptRoot\Ensure-Runtime.ps1"
if ($LASTEXITCODE -and $LASTEXITCODE -ne 0) { throw 'The required Microsoft runtime could not be prepared automatically.' }
function Run([string]$Exe,[string[]]$Arguments) {
 $prior=$ErrorActionPreference
 try {$ErrorActionPreference='Continue'; & $Exe @Arguments; $code=$LASTEXITCODE}
 finally {$ErrorActionPreference=$prior}
 if ($code -ne 0) {
  $failure=[InvalidOperationException]::new('A required installation command failed. Review the private installation log.')
  $failure.Data['command_basename']=[IO.Path]::GetFileName($Exe);$failure.Data['command_exit']=[int]$code
  $caller=@(Get-PSCallStack)[1]
  if($caller){$failure.Data['caller_basename']=[IO.Path]::GetFileName($caller.ScriptName);$failure.Data['caller_line']=[int]$caller.ScriptLineNumber}
  throw $failure
 }
}
function Secret { $b=New-Object byte[] 32; $rng=[Security.Cryptography.RandomNumberGenerator]::Create();try{$rng.GetBytes($b)}finally{$rng.Dispose()};return ([BitConverter]::ToString($b)).Replace('-','').ToLowerInvariant() }
function Download([string]$Url,[string]$Path,[string]$Hash) {
 if (!(Test-Path $Path)) { Run curl.exe @('-fL','--retry','3',$Url,'-o',$Path) }
 if ((Get-FileHash $Path -Algorithm SHA256).Hash.ToLowerInvariant() -ne $Hash) { throw "Download verification failed: $(Split-Path $Path -Leaf)" }
}
function WriteUtf8([string]$Path,[string]$Text) { [IO.File]::WriteAllText($Path,$Text,(New-Object Text.UTF8Encoding($false))) }
function Install-OpenWebOnboardingRequirement {
 # Outside the PBX backup/restore roots: restoring an old runtime or database
 # cannot turn a newly installed server into a registration-free installation.
 $directory=Join-Path $env:ProgramData 'OpenWebPBX-Installation'
 foreach($path in @($directory,(Split-Path $directory -Parent))){if(Test-Path -LiteralPath $path){$item=Get-Item -LiteralPath $path -Force;if(!$item.PSIsContainer -or $item.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'The registration-policy directory needs administrator review.'}}}
 if(!(Test-Path -LiteralPath $directory)){
  New-Item -ItemType Directory -Path $directory|Out-Null
  $acl=[Security.AccessControl.DirectorySecurity]::new();$acl.SetAccessRuleProtection($true,$false)
  $acl.SetOwner([Security.Principal.SecurityIdentifier]::new('S-1-5-32-544'))
  foreach($sid in 'S-1-5-18','S-1-5-32-544'){$acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new([Security.Principal.SecurityIdentifier]::new($sid),'FullControl','ContainerInherit,ObjectInherit','None','Allow'))}
  foreach($sid in 'S-1-5-19','S-1-5-20','S-1-5-32-545','S-1-5-32-568'){$acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new([Security.Principal.SecurityIdentifier]::new($sid),'ReadAndExecute','ContainerInherit,ObjectInherit','None','Allow'))}
  Set-Acl -LiteralPath $directory -AclObject $acl
 }
 $acl=Get-Acl -LiteralPath $directory
 if(!$acl.AreAccessRulesProtected -or $acl.GetOwner([Security.Principal.SecurityIdentifier]).Value -notin 'S-1-5-18','S-1-5-32-544'){throw 'The registration-policy directory must remain administrator-controlled.'}
 $write=[int64]([Security.AccessControl.FileSystemRights]::Write -bor [Security.AccessControl.FileSystemRights]::Delete -bor [Security.AccessControl.FileSystemRights]::DeleteSubdirectoriesAndFiles -bor [Security.AccessControl.FileSystemRights]::ChangePermissions -bor [Security.AccessControl.FileSystemRights]::TakeOwnership)
 foreach($rule in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
  if($rule.AccessControlType -eq 'Allow' -and ([int64]$rule.FileSystemRights -band $write) -ne 0 -and $rule.IdentityReference.Value -notin 'S-1-5-18','S-1-5-32-544'){throw 'The registration-policy directory grants untrusted write access.'}
 }
 $marker=Join-Path $directory 'onboarding-required';$bytes=[Text.UTF8Encoding]::new($false).GetBytes("openwebpbx-onboarding-required-v1`n")
 if(Test-Path -LiteralPath $marker){
  $null=Assert-OpenWebCallRecordOrdinary $marker
  if([Convert]::ToBase64String([IO.File]::ReadAllBytes($marker)) -cne [Convert]::ToBase64String($bytes)){throw 'The registration-policy marker needs administrator review.'}
 }else{
  $stream=[IO.FileStream]::new($marker,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None,4096,[IO.FileOptions]::WriteThrough)
  try{$stream.Write($bytes,0,$bytes.Length);$stream.Flush($true)}finally{$stream.Dispose()}
 }
 $fileAcl=[Security.AccessControl.FileSecurity]::new();$fileAcl.SetAccessRuleProtection($true,$false);$fileAcl.SetOwner([Security.Principal.SecurityIdentifier]::new('S-1-5-32-544'))
 foreach($sid in 'S-1-5-18','S-1-5-32-544'){$fileAcl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new([Security.Principal.SecurityIdentifier]::new($sid),'FullControl','Allow'))}
 foreach($sid in 'S-1-5-19','S-1-5-20','S-1-5-32-545','S-1-5-32-568'){$fileAcl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new([Security.Principal.SecurityIdentifier]::new($sid),'ReadAndExecute','Allow'))}
 Set-Acl -LiteralPath $marker -AclObject $fileAcl
 $actual=Get-Acl -LiteralPath $marker
 if(!$actual.AreAccessRulesProtected -or $actual.GetOwner([Security.Principal.SecurityIdentifier]).Value -ne 'S-1-5-32-544' -or $actual.Access.Count -ne $fileAcl.Access.Count){throw 'The registration-policy marker permissions could not be verified.'}
}
function ConfigurePhpPool([string]$Name) {
 # Create and configure the same pool in one IIS configuration transaction.
 # A fresh reader verifies persisted state without an IIS provider item lookup.
 Add-Type -Path "$env:windir\System32\inetsrv\Microsoft.Web.Administration.dll"
 $poolManager=New-Object Microsoft.Web.Administration.ServerManager
 try {
  $pool=$poolManager.ApplicationPools[$Name]
  if($null -eq $pool){$pool=$poolManager.ApplicationPools.Add($Name)}
  $pool.ManagedRuntimeVersion=''
  $poolManager.CommitChanges()
 }finally{$poolManager.Dispose()}
 $poolReader=New-Object Microsoft.Web.Administration.ServerManager
 try {
  $pool=$poolReader.ApplicationPools[$Name]
  if($null -eq $pool -or $pool.ManagedRuntimeVersion -ne ''){throw 'The PHP application pool configuration was not persisted.'}
 }finally{$poolReader.Dispose()}
}
New-Item -ItemType Directory -Force $root,$private,$configRoot,"$root\packages" | Out-Null
icacls $root /inheritance:r /grant:r '*S-1-5-32-544:(OI)(CI)F' '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-545:(OI)(CI)RX' | Out-Null
if($LASTEXITCODE){throw 'The installed program folder could not be protected.'}
icacls $private /inheritance:r /grant '*S-1-5-32-544:(OI)(CI)F' /grant '*S-1-5-18:(OI)(CI)F' | Out-Null
$setupIdentity=[Security.Principal.WindowsIdentity]::GetCurrent().Name
# initdb deliberately drops its elevated administrator token. Grant the named
# installing account access to its private bootstrap files as well.
icacls $private /grant "${setupIdentity}:(OI)(CI)F" | Out-Null
icacls $configRoot /inheritance:r /grant '*S-1-5-32-544:(OI)(CI)F' /grant '*S-1-5-18:(OI)(CI)F' | Out-Null
$installationLock=[IO.File]::Open("$private\upgrade.lock",'OpenOrCreate','ReadWrite','None')
$greetingAccess=$null;$greetingAccessCommitted=$false
try {
if (Test-Path "$private\installation.json") {
 $priorState=Get-Content "$private\installation.json" -Raw|ConvertFrom-Json
 if($priorState.Completed){throw 'OpenWeb PBX is already installed. Use Admin to manage this server.'}
}
if (!(Test-Path "$private\installation.json")) {
 if (!$AdminEmail) {$AdminEmail=Read-Host 'Administrator email'}
 if (!$AdminPassword) {$AdminPassword=Read-Host 'Administrator password (at least 8 characters)' -AsSecureString}
 $ptr=[Runtime.InteropServices.Marshal]::SecureStringToBSTR($AdminPassword)
 try {$plain=[Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr)} finally {[Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr)}
 if ($AdminEmail -notmatch '^[^@\s]+@[^@\s]+\.[^@\s]+$' -or $plain.Length -lt 8) { throw 'Use a valid email and a password of at least eight characters.' }
 WriteUtf8 "$private\setup-secrets.json" (@{AdminEmail=$AdminEmail;AdminPassword=$plain}|ConvertTo-Json);$plain=$null
 $state=@{Version=(Get-Content "$PSScriptRoot\VERSION" -Raw).Trim();DomainName=$DomainName;AdminEmail=$AdminEmail;RestoreServer=[bool]$RestoreServer;PublicAddress=$PublicAddress;HttpsPort=$HttpsPort;DatabasePassword=(Secret);PostgresPassword=(Secret);SwitchPassword=(Secret)}
 WriteUtf8 "$private\installation.json" ($state|ConvertTo-Json)
} else { $state=Get-Content "$private\installation.json" -Raw | ConvertFrom-Json; $DomainName=$state.DomainName;$HttpsPort=$state.HttpsPort;$PublicAddress=$state.PublicAddress;if($state.AdminEmail){$AdminEmail=$state.AdminEmail};$RestoreServer=[bool]$state.RestoreServer }
Install-OpenWebOnboardingRequirement
if(($state -is [Collections.IDictionary] -and !$state.Contains('CallRecordHold')) -or ($state -isnot [Collections.IDictionary] -and !$state.PSObject.Properties['CallRecordHold'])){
 $installHold=@{schema=1;owner='install';transaction=[Guid]::NewGuid().ToString('N')}
 if($state -is [Collections.IDictionary]){$state['CallRecordHold']=$installHold}else{$state|Add-Member -NotePropertyName CallRecordHold -NotePropertyValue $installHold -Force}
 Write-OpenWebPrivateState -Path "$private\installation.json" -Value $state
}
Set-OpenWebCallRecordHold -StateRoot $private -Hold $state.CallRecordHold -MaintenanceLock $installationLock
Write-Host 'Installing the Windows web server and PBX components...'
$feature=Install-WindowsFeature Web-Server,Web-CGI,Web-Mgmt-Tools
if (!$feature.Success -or $feature.RestartNeeded -eq 'Yes') { throw 'Windows needs a restart to finish installing its web server. Restart and run this installer again.' }
. (Join-Path $PSScriptRoot 'PhpRuntime.Common.ps1')
$phpSource=Get-OpenWebPhpRuntimeSource
Download $phpSource.Url "$root\packages\php.zip" $phpSource.Sha256
Download 'https://get.enterprisedb.com/postgresql/postgresql-18.6-5-windows-x64-binaries.zip' "$root\packages\postgresql.zip" 'e2246ba91d22345bc3d017586c09ede52d9df180b1eeb480f050445f1cad84e2'
Download 'https://github.com/signalwire/freeswitch/releases/download/v1.11.3/FreeSWITCH-1.11.3-Release-x64.msi' "$root\packages\freeswitch.msi" 'f5649e33ad46be2ebdb1d98019bd149c86519f0dca9f47fb881207045203a34d'
if (!(Test-Path "$root\php\php.exe")) {New-Item -ItemType Directory -Force "$root\php"|Out-Null;Run tar.exe @('-xf',"$root\packages\php.zip",'-C',"$root\php")}
if (!(Test-Path "$root\pgsql\bin\initdb.exe")) {Run tar.exe @('-xf',"$root\packages\postgresql.zip",'-C',$root)}
$switch='C:\Program Files\FreeSWITCH'
if (!(Test-Path "$switch\FreeSwitchConsole.exe")) {
 $p=Start-Process msiexec.exe -ArgumentList @('/i',"$root\packages\freeswitch.msi",'/qn','/norestart') -PassThru -Wait
 if ($p.ExitCode -notin 0,3010) {throw 'The call engine installer did not complete.'}
}
foreach($service in 'OpenWebPBX','FreeSWITCH'){Stop-Service $service -ErrorAction SilentlyContinue}
Set-Service FreeSWITCH -StartupType Manual
if(Get-Service OpenWebPBX -ErrorAction SilentlyContinue){Set-Service OpenWebPBX -StartupType Manual}
Import-Module WebAdministration
if($BootstrapRegistration){
 $bootstrapProof=& "$PSScriptRoot\Install-BootstrapProof.ps1" -PublicAddress $PublicAddress
 $PublicAddress=[string]$bootstrapProof.PublicAddress
 if($state -is [Collections.IDictionary]){$state['PublicAddress']=$PublicAddress}else{$state.PublicAddress=$PublicAddress}
 Write-OpenWebPrivateState -Path "$private\installation.json" -Value $state
}
if(Test-Path IIS:\Sites\OpenWebPBX){Stop-Website OpenWebPBX}
New-Item -ItemType Directory -Force "$root\web","$root\server","$root\desktop","$private\cache","$private\sessions","$private\uploads","$private\temp","$private\storage","$private\logs" | Out-Null
foreach($component in 'web','server','desktop','acme'){
 if(Test-Path "$PSScriptRoot\$component"){
  & robocopy.exe "$PSScriptRoot\$component" "$root\$component" /E /COPY:DAT /DCOPY:T /R:1 /W:1 /NFL /NDL /NJH /NJS /NP | Out-Null
  if($LASTEXITCODE -ge 8){throw "Could not copy $component files."}
 }
}
Copy-Item "$PSScriptRoot\web.config" "$root\web\web.config" -Force
$php=@"
extension_dir="$root\php\ext"
extension=pdo_pgsql
extension=pgsql
extension=pdo_sqlite
extension=sqlite3
extension=mbstring
extension=openssl
extension=curl
extension=zip
extension=gd
extension=sodium
extension=fileinfo
extension=exif
memory_limit=512M
upload_max_filesize=2048M
post_max_size=2060M
max_execution_time=600
max_input_time=600
cgi.force_redirect=0
fastcgi.impersonate=0
session.save_path="$private\sessions"
upload_tmp_dir="$private\temp"
date.timezone=UTC
log_errors=On
error_log="$private\logs\php.log"
display_errors=Off
expose_php=Off
"@
WriteUtf8 "$root\php\php.ini" $php
Write-Host 'Setting up the built-in database on this server for all tenants...'
if (!(Test-Path "$private\database\PG_VERSION")) {
 WriteUtf8 "$private\postgres-password.tmp" $state.PostgresPassword
 try {Run "$root\pgsql\bin\initdb.exe" @('-D',"$private\database",'-U','postgres','--auth=scram-sha-256',"--pwfile=$private\postgres-password.tmp",'--encoding=UTF8','--locale=C')}
 finally {Remove-Item "$private\postgres-password.tmp" -ErrorAction SilentlyContinue}
 Add-Content "$private\database\postgresql.conf" "`nlisten_addresses='127.0.0.1'`nport=5433"
}
icacls "$private\database" /grant '*S-1-5-20:(OI)(CI)M' | Out-Null
icacls $private /grant '*S-1-5-20:RX' | Out-Null
if (!(Get-Service OpenWebPBX-Database -ErrorAction SilentlyContinue)) {Run "$root\pgsql\bin\pg_ctl.exe" @('register','-N','OpenWebPBX-Database','-D',"$private\database",'-U','NT AUTHORITY\NetworkService','-S','auto')}
Start-Service OpenWebPBX-Database
$databaseReady=$false
for($attempt=0;$attempt -lt 30;$attempt++){
 & "$root\pgsql\bin\pg_isready.exe" -h 127.0.0.1 -p 5433 -t 2 2>&1 | Out-Null
 if($LASTEXITCODE -eq 0){$databaseReady=$true;break}
 Start-Sleep -Seconds 2
}
if(!$databaseReady){throw 'The built-in database did not become ready. Check the OpenWebPBX-Database service before running setup again.'}
$priorPgPassword=$env:PGPASSWORD
$env:PGPASSWORD=$state.PostgresPassword
try {
 $role=& "$root\pgsql\bin\psql.exe" -h 127.0.0.1 -p 5433 -U postgres -d postgres -X -w -v ON_ERROR_STOP=1 -Atc "select 1 from pg_roles where rolname='fusionpbx'"
 if($LASTEXITCODE -ne 0){throw 'Setup could not check the built-in database account.'}
 if ($role -ne '1') {"CREATE ROLE fusionpbx LOGIN PASSWORD '$($state.DatabasePassword)';" | & "$root\pgsql\bin\psql.exe" -h 127.0.0.1 -p 5433 -U postgres -d postgres -X -w -v ON_ERROR_STOP=1 | Out-Null;if($LASTEXITCODE){throw 'Database user creation failed.'}}
 $database=& "$root\pgsql\bin\psql.exe" -h 127.0.0.1 -p 5433 -U postgres -d postgres -X -w -v ON_ERROR_STOP=1 -Atc "select 1 from pg_database where datname='fusionpbx'"
 if($LASTEXITCODE -ne 0){throw 'Setup could not check the built-in database.'}
 if($database -ne '1'){Run "$root\pgsql\bin\createdb.exe" @('-h','127.0.0.1','-p','5433','-U','postgres','-O','fusionpbx','fusionpbx')}
 $env:PGPASSWORD=$state.DatabasePassword
 $applicationDatabase=& "$root\pgsql\bin\psql.exe" -h 127.0.0.1 -p 5433 -U fusionpbx -d fusionpbx -X -w -v ON_ERROR_STOP=1 -Atc 'select current_database()'
 if($LASTEXITCODE -ne 0 -or $applicationDatabase -ne 'fusionpbx'){throw 'The application could not connect to its built-in database. Setup has not completed.'}
} finally {
 if($null -eq $priorPgPassword){Remove-Item Env:\PGPASSWORD -ErrorAction SilentlyContinue}
 else{$env:PGPASSWORD=$priorPgPassword}
 $priorPgPassword=$null
}
$sf=$switch.Replace('\','/');$rf=$root.Replace('\','/');$pf=$private.Replace('\','/')
$config=@"
database.0.type = pgsql
database.0.host = 127.0.0.1
database.0.port = 5433
database.0.name = fusionpbx
database.0.username = fusionpbx
database.0.password = $($state.DatabasePassword)
database.1.type = sqlite
database.1.name = core.db
database.1.path = $sf/db
document.root = $rf/web
project.path =
temp.dir = $pf/temp
php.dir = $rf/php
php.bin = php.exe
cache.method = file
cache.location = $pf/cache
cache.settings = true
session.cookie_secure = true
session.cookie_httponly = true
session.cookie_samesite = Lax
switch.conf.dir = $sf/conf
switch.log.dir = $sf/log
switch.sounds.dir = $sf/sounds
switch.database.dir = $sf/db
switch.storage.dir = $pf/storage
switch.voicemail.dir = $pf/storage/voicemail
switch.recordings.dir = $pf/storage/recordings
switch.scripts.dir = $sf/scripts
switch.event_socket.host = 127.0.0.1
switch.event_socket.port = 8021
switch.event_socket.password = $($state.SwitchPassword)
xml_handler.fs_path = false
xml_handler.reg_as_number_alias = false
xml_handler.number_as_presence_id = true
openweb.public_host = $DomainName
openweb.public_url = https://${DomainName}:$HttpsPort
openweb.public_ip = $PublicAddress
openweb.onboarding_required = true
"@
WriteUtf8 "$configRoot\config.conf" $config
if(!(Test-Path "$configRoot\openweb-template.key")){$key=New-Object byte[] 32;$rng=[Security.Cryptography.RandomNumberGenerator]::Create();$rng.GetBytes($key);$rng.Dispose();[IO.File]::WriteAllBytes("$configRoot\openweb-template.key",$key)}
New-Item -ItemType Directory -Force "$switch\scripts","$switch\conf\languages" | Out-Null
# Use the shipped PBX configuration, not the call engine's demonstration users.
if(!(Test-Path "$private\original-switch-conf")){Copy-Item "$switch\conf" "$private\original-switch-conf" -Recurse -Force}
foreach($section in 'directory','dialplan','sip_profiles'){
 $path=Join-Path "$switch\conf" $section
 if(Test-Path -LiteralPath $path){
  foreach($item in @(Get-Item -LiteralPath $path -Force)+@(Get-ChildItem -LiteralPath $path -Recurse -Force)){if($item.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'The first-install call configuration contains a link or junction.'}}
  Remove-Item -LiteralPath $path -Recurse -Force -ErrorAction Stop
 }
 New-Item -ItemType Directory -Path $path|Out-Null
}
Copy-Item "$root\web\app\switch\resources\conf\*" "$switch\conf" -Recurse -Force
foreach($section in 'directory','dialplan','sip_profiles'){
 $expected=@(Get-ChildItem "$root\web\app\switch\resources\conf\$section" -File|ForEach-Object Name)
 $actual=@(Get-ChildItem "$switch\conf\$section" -Recurse -File|ForEach-Object Name)
 if(@(Compare-Object $expected $actual).Count){throw 'First-install call configuration still contains stock demonstration files.'}
}
Copy-Item "$root\web\app\switch\resources\scripts\*" "$switch\scripts" -Recurse -Force
New-Item -ItemType Directory -Force "$switch\scripts\app\pbx_setup","$switch\scripts\app\pbx_greetings","$switch\scripts\app\pbx_onboarding","$switch\sounds\openwebpbx" | Out-Null
Copy-Item "$root\web\app\pbx_setup\resources\switch\scripts\app\pbx_setup\*" "$switch\scripts\app\pbx_setup" -Force
Copy-Item "$root\web\app\pbx_setup\resources\switch\scripts\app\pbx_greetings\*" "$switch\scripts\app\pbx_greetings" -Force
Copy-Item "$root\web\app\pbx_setup\resources\switch\scripts\app\pbx_onboarding\gate.lua" "$switch\scripts\app\pbx_onboarding\gate.lua" -Force
Copy-Item "$root\web\app\pbx_setup\resources\prompts\*.wav" "$switch\sounds\openwebpbx" -Force
Copy-Item "$root\web\app\pbx_setup\resources\prompts\openweb.xml" "$switch\conf\languages\en\ivr\openweb.xml" -Force
& "$PSScriptRoot\Install-Voices.ps1" -PackageRoot $PSScriptRoot
[xml]$modules=Get-Content "$switch\conf\autoload_configs\modules.conf.xml"
if(!$modules.configuration.modules.load.Where({$_.module -eq 'mod_pgsql'})){$pg=$modules.CreateElement('load');$pg.SetAttribute('module','mod_pgsql');$modules.configuration.modules.PrependChild($pg)|Out-Null;$modules.Save("$switch\conf\autoload_configs\modules.conf.xml")}
WriteUtf8 "$switch\conf\autoload_configs\event_socket.conf.xml" ('<configuration name="event_socket.conf"><settings><param name="listen-ip" value="127.0.0.1"/><param name="listen-port" value="8021"/><param name="password" value="'+$state.SwitchPassword+'"/></settings></configuration>')

& "$PSScriptRoot\Install-NativeEngine.ps1" -PackageRoot $PSScriptRoot
& "$PSScriptRoot\Install-LocalCodec.ps1" -PackageRoot $PSScriptRoot
ConfigurePhpPool 'OpenWebPBX'
$fastcgi="$root\php\php-cgi.exe"
if(!(Get-WebConfiguration 'system.webServer/fastCgi/application' | Where-Object fullPath -eq $fastcgi)){Add-WebConfiguration 'system.webServer/fastCgi' -Value @{fullPath=$fastcgi;instanceMaxRequests=10000;maxInstances=4;activityTimeout=900;requestTimeout=900}}
& "$PSScriptRoot\Configure-PHP.ps1" -PackageRoot $PSScriptRoot
$env:OPENWEB_SETUP_SECRETS="$private\setup-secrets.json"
$env:OPENWEB_RESTORE_SERVER=if($RestoreServer){'true'}else{'false'}
$env:OPENWEB_FRESH_ONBOARDING_REQUIRED='true'
Push-Location "$root\web"
try {
 Run "$root\php\php.exe" @('core\upgrade\upgrade_schema.php')
 Run "$root\php\php.exe" @("$PSScriptRoot\bootstrap.php","$root\web",'domain')
 foreach($step in '--defaults','--group','--menu'){Run "$root\php\php.exe" @('core\upgrade\upgrade.php',$step)}
 Run "$root\php\php.exe" @("$PSScriptRoot\bootstrap.php","$root\web",'migrate')
 if(Test-Path $env:OPENWEB_SETUP_SECRETS){Run "$root\php\php.exe" @("$PSScriptRoot\bootstrap.php","$root\web",'admin')}
}finally{Pop-Location;Remove-Item Env:\OPENWEB_SETUP_SECRETS;Remove-Item Env:\OPENWEB_RESTORE_SERVER;Remove-Item Env:\OPENWEB_FRESH_ONBOARDING_REQUIRED}
Run "$root\php\php.exe" @("$PSScriptRoot\configure-codec.php","$root\web")
Run "$root\php\php.exe" @("$PSScriptRoot\configure-music.php","$PSScriptRoot\music","$root\web")
Push-Location "$root\web"
try {Run "$root\php\php.exe" @("$PSScriptRoot\bootstrap.php","$root\web",'xml')}finally{Pop-Location}
$runtime=@{ConnectionStrings=@{Pbx="Host=127.0.0.1;Port=5433;Database=fusionpbx;Username=fusionpbx;Password=$($state.DatabasePassword)"};Switch=@{Host='127.0.0.1';Port=8021;Password=$state.SwitchPassword};Onboarding=@{Required=$true;WebRoot="$root\web";StateRoot=$private}}
WriteUtf8 "$private\runtime.json" ($runtime|ConvertTo-Json -Depth 4)
if(!(Test-Path IIS:\Sites\OpenWebPBX)){New-Website -Name OpenWebPBX -PhysicalPath "$root\web" -ApplicationPool OpenWebPBX -Port $HttpsPort -HostHeader $DomainName -Ssl | Out-Null}
Add-Type -Path "$env:windir\System32\inetsrv\Microsoft.Web.Administration.dll"
$manager=New-Object Microsoft.Web.Administration.ServerManager
try {
 $application=$manager.GetApplicationHostConfiguration()
 $section=$application.GetSection('system.webServer/handlers','OpenWebPBX')
 $section.OverrideMode=[Microsoft.Web.Administration.OverrideMode]::Allow
 # Never put bearer links in IIS access logs. Keep normal logging on other requests.
 $share=$application.GetSection('system.webServer/httpLogging','OpenWebPBX/app/pbx_vc_recordings/share.php')
 $share.SetAttributeValue('dontLog',$true)
 $manager.CommitChanges()}
finally {$manager.Dispose()}
if(!$CertificateThumbprint){$cert=New-SelfSignedCertificate -DnsName $DomainName -CertStoreLocation Cert:\LocalMachine\My -FriendlyName 'OpenWeb PBX local test';$CertificateThumbprint=$cert.Thumbprint;Export-Certificate -Cert $cert -FilePath "$private\local-test.cer"|Out-Null;Import-Certificate -FilePath "$private\local-test.cer" -CertStoreLocation Cert:\LocalMachine\Root|Out-Null}
(Get-WebBinding -Name OpenWebPBX -Protocol https).AddSslCertificate($CertificateThumbprint,'My')
& "$PSScriptRoot\Install-Meet.ps1" -PackageRoot $PSScriptRoot -MaintenanceLock $installationLock
& "$PSScriptRoot\Install-Dtls.ps1" -PackageRoot $PSScriptRoot -MaintenanceLock $installationLock
icacls "$root\web" /grant 'IIS AppPool\OpenWebPBX:(OI)(CI)RX' | Out-Null
# A fresh MSI install may never have started FreeSWITCH, which creates this directory on demand.
$engineDatabase=Join-Path $switch 'db'
$null=Assert-OpenWebCallRecordOrdinary $switch -Directory
if(!(Test-Path -LiteralPath $engineDatabase)){New-Item -ItemType Directory -Path $engineDatabase | Out-Null}
$null=Assert-OpenWebCallRecordOrdinary $engineDatabase -Directory
Run icacls.exe @($engineDatabase,'/grant','IIS AppPool\OpenWebPBX:(OI)(CI)M')
# FreeSWITCH and maintenance run under LocalSystem. IIS only needs read access.
$voiceChat=Join-Path $private 'voice-chat'
if(!(Test-Path -LiteralPath $voiceChat)){New-Item -ItemType Directory -Path $voiceChat|Out-Null}
$null=Assert-OpenWebCallRecordOrdinary $voiceChat -Directory
Run icacls.exe @($voiceChat,'/inheritance:r','/grant:r','*S-1-5-18:(OI)(CI)F','*S-1-5-32-544:(OI)(CI)F','IIS AppPool\OpenWebPBX:(OI)(CI)RX')
icacls $private /grant 'IIS AppPool\OpenWebPBX:RX' /grant '*S-1-5-19:RX' /grant '*S-1-5-20:RX' | Out-Null
icacls "$private\runtime.json" /grant '*S-1-5-19:R' | Out-Null
icacls $configRoot /grant 'IIS AppPool\OpenWebPBX:(OI)(CI)R' | Out-Null
foreach($dir in 'cache','sessions','uploads','temp','storage','logs'){icacls "$private\$dir" /grant 'IIS AppPool\OpenWebPBX:(OI)(CI)M'|Out-Null}
if(!(Get-Service OpenWebPBX -ErrorAction SilentlyContinue)){Run sc.exe @('create','OpenWebPBX','binPath=',"$root\server\OpenWebPbx.Server.exe",'start=','demand','obj=','NT AUTHORITY\LocalService','DisplayName=','OpenWeb PBX')}
Run sc.exe @('failure','OpenWebPBX','reset=','86400','actions=','restart/60000/restart/60000/restart/60000')
& "$PSScriptRoot\configure-notifications.ps1" -StateRoot $private
& "$PSScriptRoot\Install-Backups.ps1" -PackageRoot $PSScriptRoot -DeferRestart -UpgradeLockHeld
& "$PSScriptRoot\Install-Reseller.ps1" -PackageRoot $PSScriptRoot -DeferRestart -UpgradeLockHeld
& "$PSScriptRoot\Install-MailQueue.ps1" -PackageRoot $PSScriptRoot -DeferStart -MaintenanceLock $installationLock
& "$PSScriptRoot\Install-TenantDomains.ps1" -PackageRoot $PSScriptRoot -DeferStart -MaintenanceLock $installationLock
& "$PSScriptRoot\Install-Onboarding.ps1" -PackageRoot $PSScriptRoot -DeferStart -MaintenanceLock $installationLock
& "$PSScriptRoot\Install-PhoneHealth.ps1" -PackageRoot $PSScriptRoot -DeferStart -MaintenanceLock $installationLock
Install-OpenWebCallRecordAccess -PackageRoot $PSScriptRoot -Root $root -StateRoot $private -EngineRoot $switch -MaintenanceLock $installationLock
# Retain the exact original security across an interrupted fresh setup retry.
if(($state -is [Collections.IDictionary] -and $state.Contains('GreetingAccess')) -or ($state -isnot [Collections.IDictionary] -and $state.PSObject.Properties['GreetingAccess'])){
 $greetingAccess=$state.GreetingAccess
}else{
 $greetingAccess=Get-OpenWebGreetingAccessSnapshot -StateRoot $private -MaintenanceLock $installationLock
 if($state -is [Collections.IDictionary]){$state['GreetingAccess']=$greetingAccess}else{$state|Add-Member -NotePropertyName GreetingAccess -NotePropertyValue $greetingAccess}
 Write-OpenWebPrivateState -Path "$private\installation.json" -Value $state
}
Install-OpenWebGreetingAccess -Snapshot $greetingAccess -StateRoot $private -MaintenanceLock $installationLock
Start-Service FreeSWITCH
Start-Service OpenWebPBX
if ((Get-WebAppPoolState OpenWebPBX).Value -ne 'Started') { Start-WebAppPool OpenWebPBX }
Start-Website OpenWebPBX
$ready=$false
for($attempt=0;$attempt -lt 30;$attempt++){
 try{
  $health=Invoke-RestMethod 'http://127.0.0.1:8087/health' -TimeoutSec 3
  $ready=$health.state -cin @('Running','Registration required') -and $health.version -ceq $state.Version
  if($ready){& "$root\php\php.exe" "$PSScriptRoot\check-call-engine.php" "$root\web";$ready=$LASTEXITCODE -eq 0}
  if($ready){$ready=Test-OpenWebTrustedLogin $DomainName $HttpsPort}
 }catch{$ready=$false}
 if($ready){break};Start-Sleep -Seconds 2
}
if(!$ready){throw 'The phone listener, background call service or trusted web sign-in page is not ready. Check the private server logs before continuing.'}
if(!$LocalCertificate -and !$EnablePublicAccess -and $DomainName -ne 'localhost') {
 try { & "$PSScriptRoot\Enable-PhoneTLS.ps1" -CertificateThumbprint $CertificateThumbprint -MaintenanceLock $installationLock }
 catch { Write-Warning 'The PBX is installed, but secure phone setup is incomplete. Use Enable-PhoneTLS.ps1 with an exportable trusted certificate before connecting Android phones.' }
}
$cleanup=New-ScheduledTaskAction -Execute "$root\php\php.exe" -Argument "`"$root\web\app\pbx_setup\cleanup.php`"" -WorkingDirectory "$root\web"
$trigger=New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(10) -RepetitionInterval (New-TimeSpan -Hours 1)
Register-ScheduledTask -TaskName 'OpenWebPBX-Cleanup' -Action $cleanup -Trigger $trigger -User 'SYSTEM' -RunLevel Highest -Force | Out-Null
WriteUtf8 "$root\desktop\server.json" (@{Address="https://${DomainName}:$HttpsPort"}|ConvertTo-Json)
if(Test-Path "$root\desktop\OpenWebPbx.Desktop.exe"){
 $shell=New-Object -ComObject WScript.Shell
 $shortcut=$shell.CreateShortcut("$env:ProgramData\Microsoft\Windows\Start Menu\Programs\OpenWeb PBX.lnk")
 $shortcut.TargetPath="$root\desktop\OpenWebPbx.Desktop.exe";$shortcut.WorkingDirectory="$root\desktop";$shortcut.Save()
}
try { & "$PSScriptRoot\Install-Updater.ps1" -PackageRoot $PSScriptRoot -DeferRestart }
catch {
 try { & "$PSScriptRoot\Remove-Updater.ps1" } catch { Write-Warning 'Review the private updater startup settings before rebooting.' }
 throw 'The PBX is installed, but its update service could not be enabled. Run Install-Updater.ps1 from this release after correcting the Windows error.'
}

if ($state -is [System.Collections.IDictionary]) { $state['Completed']=$true }
else { $state|Add-Member -NotePropertyName Completed -NotePropertyValue $true -Force }
Write-OpenWebPrivateState -Path "$private\installation.json" -Value $state
$greetingAccessCommitted=$true
Remove-OpenWebCallRecordHold -StateRoot $private -Hold $state.CallRecordHold -MaintenanceLock $installationLock
Remove-Item "$private\setup-secrets.json" -ErrorAction SilentlyContinue
Write-Host "OpenWeb PBX $($state.Version) is installed on this Windows server."
Write-Host 'All tenants share this installation''s built-in database. No separate database server is required.'
if(!$BootstrapRegistration){Write-Host "Finish registration at https://${DomainName}:$HttpsPort/app/pbx_onboarding/"}
Write-Host 'Registration and the secure managed tenant address are required before phones and calling can be used. Updates, backups and repair remain available.'


} catch {
 $installationFailure=$_
 if($greetingAccess -and !$greetingAccessCommitted){
  try{
   Restore-OpenWebGreetingAccess -Snapshot $greetingAccess -StateRoot $private -MaintenanceLock $installationLock
   if($state -is [Collections.IDictionary]){$state.Remove('GreetingAccess')}else{$state.PSObject.Properties.Remove('GreetingAccess')}
   Write-OpenWebPrivateState -Path "$private\installation.json" -Value $state
  }
  catch{$installationFailure.Exception.Data['greeting_permissions_recovery_failed']=$true;Write-Warning 'Greeting storage permissions need private recovery review.'}
 }
 throw $installationFailure
} finally {$installationLock.Dispose()}
Enable-ScheduledTask -TaskName OpenWebPBX-Backups | Out-Null
Enable-ScheduledTask -TaskName OpenWebPBX-Protection | Out-Null
Start-ScheduledTask -TaskName OpenWebPBX-Protection
Enable-ScheduledTask -TaskName 'OpenWebPBX Outgoing Mail' | Out-Null
Enable-ScheduledTask -TaskName 'OpenWebPBX-TenantDomains' | Out-Null
Enable-ScheduledTask -TaskName 'OpenWebPBX-Onboarding' | Out-Null
Start-ScheduledTask -TaskName 'OpenWebPBX-Onboarding'
if($BootstrapRegistration){
 Write-Host 'Continue in the public setup wizard to sign in or create an account, enter company details, verify your email and choose your tenant address.'
 $setupReady=$false;$setupPath=Join-Path $private 'tenant-domains\setup.json'
 for($attempt=0;$attempt -lt 30;$attempt++){
  try{
   $null=Assert-OpenWebCallRecordOrdinary $setupPath
   if((Get-Item -LiteralPath $setupPath).Length -gt 8192){throw 'Bounded setup state required.'}
   $notice=Get-Content -LiteralPath $setupPath -Raw|ConvertFrom-Json;$until=[DateTimeOffset]::MinValue
   if($notice.user_code -cmatch '^[A-F0-9]{5}-[A-F0-9]{5}$' -and $notice.verification_uri_complete -ceq ('https://openwebpbx.com/wizard#code='+$notice.user_code) -and [DateTimeOffset]::TryParse($notice.expires_at,[ref]$until) -and $until -gt [DateTimeOffset]::UtcNow){
    Write-Host ('Finish setup: '+$notice.verification_uri_complete);Write-Host ('Your setup code: '+$notice.user_code);$setupReady=$true;break
   }
  }catch{}
  Start-Sleep -Seconds 1
 }
 if(!$setupReady){Write-Host 'Your setup code is still being prepared. Open the installed OpenWeb PBX manager and choose Finish registration.'}
}
Enable-ScheduledTask -TaskName 'OpenWebPBX-PhoneHealth' | Out-Null
Start-ScheduledTask -TaskName 'OpenWebPBX-PhoneHealth'
Start-Service OpenWebPBXUpdater
if($EnablePublicAccess){& "$PSScriptRoot\Enable-PublicAccess.ps1" -DomainName $DomainName -Email $AdminEmail -PublicAddress $PublicAddress}
