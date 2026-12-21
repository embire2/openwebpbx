# Exercise the real Windows copy command on disposable data. No PBX is needed.
$ErrorActionPreference='Stop'
$source=Join-Path (Split-Path $PSScriptRoot -Parent) 'packaging/windows/Upgrade-OpenWebPBX.ps1'
$tokens=$null;$parseErrors=$null
$ast=[Management.Automation.Language.Parser]::ParseFile($source,[ref]$tokens,[ref]$parseErrors)
if($parseErrors.Count){throw $parseErrors[0].Message}
$fn=$ast.Find({param($node) $node -is [Management.Automation.Language.FunctionDefinitionAst] -and $node.Name -ceq 'CopyTree'},$true)
. ([scriptblock]::Create($fn.Extent.Text))
$work=Join-Path ([IO.Path]::GetTempPath()) ('openweb-copy-'+[Guid]::NewGuid().ToString('N'))
$null=New-Item -ItemType Directory -Path $work
try{
 $from=Join-Path $work 'web'
 $to=Join-Path $work 'restored'
 $null=New-Item -ItemType Directory -Path $from
 $file='private-file-'+[Guid]::NewGuid().ToString('N')
 $original=Join-Path $from $file
 $target=Join-Path $to $file
 [IO.File]::WriteAllText($original,'original')
 CopyTree $from $to
 if([IO.File]::ReadAllText($target) -cne 'original'){throw 'The initial copy failed.'}
 $extra=Join-Path $to 'obsolete'
 [IO.File]::WriteAllText($extra,'obsolete')
 [IO.File]::WriteAllText($target,'newer and longer data')
 $handle=[IO.File]::Open($target,'Open','ReadWrite','None')
 $failure=$null
 try{CopyTree $from $to -Mirror}catch{$failure=$_.Exception}finally{$handle.Dispose()}
 if(!$failure -or $failure.Data['command_basename'] -cne 'robocopy.exe' -or $failure.Data['command_exit'] -lt 8 -or
    $failure.Data['win32_code'] -notin 32,33 -or $failure.Data['component'] -cne 'web' -or
    $failure.Message.Contains($work) -or $failure.Message.Contains($file)){
  throw 'A locked file must stop recovery with only safe native details.'
 }
 # Hold the target for longer than the previous one-second retry window.
 Add-Type -TypeDefinition @'
using System;
using System.IO;
using System.Threading;
using System.Threading.Tasks;
public static class OpenWebTestCopyLock {
 public static Task Hold(string path) {
  var stream = File.Open(path, FileMode.Open, FileAccess.ReadWrite, FileShare.None);
  return Task.Run(() => { using (stream) { Thread.Sleep(2600); } });
 }
}
'@
 $releasing=[OpenWebTestCopyLock]::Hold($target)
 try{CopyTree $from $to -Mirror}finally{$releasing.GetAwaiter().GetResult()}
 if([IO.File]::ReadAllText($target) -cne 'original' -or (Test-Path $extra)){
  throw 'The mirror failed to restore the original files after the lock was released.'
 }
 CopyTree $from $to -Mirror
 if($LASTEXITCODE -ne 0){throw 'A repeated copy changed the mirror.'}
 Write-Host 'Verified native copy, permanent lock refusal, private diagnostics, transient lock recovery and successful repeat.'
}finally{Remove-Item -LiteralPath $work -Recurse -Force}

# Check the installed task selection without changing any machine task.
& {
 $node=$ast.Find({param($n) $n -is [Management.Automation.Language.FunctionDefinitionAst] -and $n.Name -ceq 'Wait-OpenWebBackupRuntime'},$true)
 if(!$node -or $node.Extent.Text -match 'Stop-(Process|ScheduledTask)'){throw 'The worker drain must not terminate running jobs.'}
 . ([scriptblock]::Create($node.Extent.Text))
 $private=Join-Path ([IO.Path]::GetTempPath()) ('openweb-runtime-'+[Guid]::NewGuid().ToString('N'))
 $null=New-Item -ItemType Directory -Path $private
 $root='C:\OpenWebPBX'
 $lock=[IO.File]::Open((Join-Path $private 'upgrade.lock'),'CreateNew','ReadWrite','None')
 try{
  $name='OpenWebPBX-Backups'
  $job=[pscustomobject]@{TaskName=$name;TaskPath='\';Principal=@{UserId='SYSTEM'};Settings=@{Enabled=$true};
   Actions=@([pscustomobject]@{Execute="$root\backup-runtime\python.exe";Arguments='-I "C:\OpenWebPBX\tools\backups.py" worker';WorkingDirectory="$root\tools"})}
  $state=@{disabled=0;polls=0;checked=0}
  $running=[pscustomobject]@{Enabled=$false}
  $running|Add-Member ScriptMethod GetInstances {param($flags) $state.polls++;return [pscustomobject]@{Count=[int]($state.polls -eq 1)}}
  $folder=[pscustomobject]@{}
  $folder|Add-Member ScriptMethod GetTask {param($taskName)if($taskName -cne 'OpenWebPBX-Backups'){throw 'Unexpected task.'};return $running}
  $service=[pscustomobject]@{}
  $service|Add-Member ScriptMethod Connect {}
  $service|Add-Member ScriptMethod GetFolder {param($path)if($path -cne '\'){throw 'Unexpected task folder.'};return $folder}
  function Assert-OpenWebRecoveryLock($MaintenanceLock,$StateRoot){
   if(![object]::ReferenceEquals($MaintenanceLock,$lock) -or $StateRoot -cne $private){throw 'Missing test lock.'}
   $state.checked++
  }
  function Get-ScheduledTask($TaskPath,$ErrorAction) {
   if($TaskPath -cne '\'){throw 'Wrong task path.'}
   [pscustomobject]@{TaskName='Another application'}
   $job
  }
  function Disable-ScheduledTask($InputObject,$ErrorAction){
   if(![object]::ReferenceEquals($InputObject,$job)){throw 'Foreign task selected.'}
   $state.disabled++
  }
  function New-Object($ComObject){if($ComObject -cne 'Schedule.Service'){throw 'Unexpected object.'};return $service}
  function Get-CimInstance($ClassName,$Filter,$OperationTimeoutSec,$ErrorAction){
   if($ClassName -ne 'Win32_Process' -or $Filter -ne "Name='python.exe'"){throw 'Unexpected process query.'}
   [pscustomobject]@{ExecutablePath=if($state.polls -eq 2){"$root\backup-runtime\python.exe"}else{'C:\Other\python.exe'}}
  }
  '{"schema":1,"Tasks":{"OpenWebPBX-Backups":{"Exists":true,"Enabled":true}}}'|Set-Content (Join-Path $private 'support-state.json') -Encoding UTF8
  Wait-OpenWebBackupRuntime -Backup $private -MaintenanceLock $lock
  if($state.disabled -ne 1 -or $state.polls -ne 3 -or $state.checked -ne 1){throw 'The scheduled worker or its mapped Python process was not drained.'}
  $job.Settings.Enabled=$false
  Wait-OpenWebBackupRuntime -Backup $private -MaintenanceLock $lock
  if($state.disabled -ne 1){throw 'An already disabled worker was changed.'}
  $job.Settings.Enabled=$true
  $job.Actions[0].Execute='C:\Other\python.exe'
  $denied=$false
  try{Wait-OpenWebBackupRuntime -Backup $private -MaintenanceLock $lock}catch{$denied=$_.Exception.Message -like '*unexpected owner or action*'}
  if(!$denied -or $state.disabled -ne 1){throw 'An unowned runtime task was accepted.'}
  Write-Host 'Verified scoped worker pause, active worker and child drain, disabled settings and foreign task refusal.'
 }finally{$lock.Dispose();Remove-Item -LiteralPath $private -Recurse -Force}
}
