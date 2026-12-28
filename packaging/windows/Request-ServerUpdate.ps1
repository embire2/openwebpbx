#Requires -RunAsAdministrator
[CmdletBinding()]
param()
$ErrorActionPreference='Stop'
$env:PSModulePath=$PSHOME+'\Modules;'+[Environment]::GetFolderPath('ProgramFiles')+'\WindowsPowerShell\Modules'
# No archive, executable, URL or command supplied by the desktop user.
# Exit codes are read by the manager. Never return a database diagnostic.
try {
 $path=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'OpenWebPBX\updater-install.json'
 $file=Get-Item -LiteralPath $path -Force
 if($file.PSIsContainer -or ($file.Attributes -band [IO.FileAttributes]::ReparsePoint) -or $file.Length -gt 65536){throw 'Invalid metadata.'}
 $state=[IO.File]::ReadAllText($path)|ConvertFrom-Json
 if($state.Version -isnot [string] -or $state.Version -cnotmatch '\A(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\z'){throw 'Invalid version.'}
 $expected='C:\OpenWebPBX\updater\slots\'+$state.Version+'\OpenWebPbx.Updater.exe'
 if($state.Executable -isnot [string] -or $state.Executable -cne $expected){throw 'Invalid slot.'}
 $slot=Get-Item -LiteralPath $expected -Force
 if($slot.PSIsContainer -or ($slot.Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'Invalid executable.'}
 if((Get-Service -Name OpenWebPBXUpdater).Status -ne 'Running'){exit 11}
 # Older CLI builds read appsettings.json from their startup directory.
 Push-Location -LiteralPath $slot.DirectoryName
 try {
  & $expected --request-install
  $result=$LASTEXITCODE
 } finally {Pop-Location}
} catch {exit 10}
if($result -in 0,10,11,12,13,14){exit $result}
exit 1
