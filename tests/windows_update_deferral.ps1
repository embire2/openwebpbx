# Exercise the exact upgrade function against in-memory guard and journal substitutes.
[CmdletBinding()]
param([string]$SourceRoot=(Split-Path $PSScriptRoot -Parent))
$ErrorActionPreference='Stop'
$tokens=$null;$errors=$null
$source=Join-Path $SourceRoot 'packaging/windows/Upgrade-OpenWebPBX.ps1'
$tree=[Management.Automation.Language.Parser]::ParseFile($source,[ref]$tokens,[ref]$errors)
if($errors.Count){throw 'The upgrade helper failed to parse.'}
$functions=@($tree.FindAll({param($n)$n -is [Management.Automation.Language.FunctionDefinitionAst] -and $n.Name -ceq 'Enter-OpenWebUpgradePause'},$true))
if($functions.Count -ne 1){throw 'Expected exactly one pause guard.'}
$body=$functions[0].Body
foreach($item in $body.FindAll({param($n)$n -is [Management.Automation.Language.CommandAst]},$true)){
 if($item.GetCommandName() -cnotin 'PrepareManagers','CheckWindow','PauseEngine','SaveJournal','Write-Warning'){throw 'The test must isolate every external action.'}
}
$guard=$body.GetScriptBlock()
function PrepareManagers {
 $script:events+='manager'
 if($case -eq 'manager'){throw 'Manager task refused.'}
}
function CheckWindow {
 $script:events+='window'
 if($case -eq 'closed'){$script:deferred=$true;throw 'Window closed.'}
}
function SaveJournal([string]$state){$script:events+=$state}
function PauseEngine {
 $script:events+='pause'
 if($case -eq 'calls'){$script:deferred=$true;throw 'Deferred without an engine pause.'}
 if($case -eq 'uncertain'){throw 'Resume unconfirmed.'}
 $script:enginePaused=$true
}
function Verify([string]$case,[string]$expected,[bool]$failure,[bool]$deferred) {
 $script:events=@();$script:enginePaused=$false;$script:deferred=$false
 $Automatic=$case -ne 'manual';$failed=$false
 try{& $guard 3>$null}catch{$failed=$true}
 if(($script:events -join ',') -cne $expected -or $failed -ne $failure -or $script:deferred -ne $deferred){throw "Unexpected update sequence in $case."}
}
Verify manager 'manager' $true $false
Verify closed 'manager,window' $true $true
Verify calls 'manager,window,prepared,pause,rolled_back' $true $true
Verify uncertain 'manager,window,prepared,pause' $true $false
Verify automatic 'manager,window,prepared,pause,quiescing' $false $false
Verify manual 'manager,prepared,pause,quiescing' $false $false
Write-Host 'Six Windows manager, approval, pause and journal controls passed.'
