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
