# Synthetic storage only. Import individual permissions functions, never the repair entry point.
# OpenWeb PBX by Keoma Wright (OpenWeb.Software)
#Requires -RunAsAdministrator
[CmdletBinding()]
param()
$ErrorActionPreference='Stop'
$ProgressPreference='SilentlyContinue'
$stage='runner'
$case='initial'
$expected='61fa4e327d94f069fe4f27799565891807169ff11ca8ea415f2bfb4dee07373c'
if($env:GITHUB_REPOSITORY -cne 'embire2/openwebpbx' -or $env:GITHUB_REF_NAME -cne 'windows-update-queue-qa-20261228' -or $env:RUNNER_ENVIRONMENT -cne 'github-hosted' -or $env:EXPECTED_REPAIR -ine $expected){throw 'Unexpected synthetic permissions dispatch.'}
if($PSVersionTable.PSEdition -ne 'Desktop' -or [Threading.Thread]::CurrentThread.GetApartmentState() -ne 'MTA' -or [IO.Path]::GetDirectoryName($PSScriptRoot) -ine $env:RUNNER_TEMP.TrimEnd('\') -or [IO.Path]::GetFileName($PSScriptRoot) -cnotmatch '^ow-acl-[0-9a-f]{32}$'){throw 'Use the isolated native qualification workflow.'}
$receipt=[ordered]@{case_count=0;temporary_only=$true}
function Require([bool]$Condition,[string]$Tag){if(!$Condition){throw ('fixture_'+$Tag)}}
function Fetch([string]$Url,[string]$File,[string]$Sha){
 & curl.exe --fail --silent --location --retry 3 --output $File $Url
 Require ($LASTEXITCODE -eq 0 -and (Get-FileHash -LiteralPath $File).Hash -ieq $Sha) 'download'
}
function ReadFunction([string]$Script,[string]$Name){
 $errors=$null;$tokens=$null
 $ast=[Management.Automation.Language.Parser]::ParseFile($Script,[ref]$tokens,[ref]$errors)
 Require (!$errors.Count) 'parse'
 $fn=@($ast.FindAll({param($n)$n -is [Management.Automation.Language.FunctionDefinitionAst] -and $n.Name -ceq $Name},$true))
 Require ($fn.Count -eq 1) 'function'
 return [scriptblock]::Create($fn[0].Extent.Text)
}
function MakeFolder([string]$Name,[string[]]$Readers){
 $folder=Join-Path $PSScriptRoot $Name
 New-Item -ItemType Directory -Path $folder|Out-Null
 $acl=[Security.AccessControl.DirectorySecurity]::new()
 $acl.SetAccessRuleProtection($true,$false)
 $acl.SetOwner([Security.Principal.SecurityIdentifier]'S-1-5-32-544')
 foreach($sid in @('S-1-5-18','S-1-5-32-544')+$Readers){
  $right=if($sid -cin 'S-1-5-18','S-1-5-32-544'){'FullControl'}else{'ReadAndExecute'}
  $acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new([Security.Principal.SecurityIdentifier]$sid,$right,'ContainerInherit,ObjectInherit','None','Allow'))
 }
 Set-Acl -LiteralPath $folder -AclObject $acl
 return $folder
}
function ReadersPresent($Acl,[string[]]$ExpectedSids){
 $rules=@($Acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier]))
 foreach($sid in $ExpectedSids){
  if(!@($rules|Where-Object {$_.IdentityReference.Value -ceq $sid -and $_.IsInherited -and $_.AccessControlType -eq 'Allow' -and ($_.FileSystemRights -band [Security.AccessControl.FileSystemRights]::ReadData)}).Count){return $false}
 }
 return $true
}
try{
 $stage='archives'
 foreach($number in 2,3){
  $name="openwebpbx-windows-updater-repair-1.0.35-$number.zip"
  $hash=if($number -eq 3){$expected}else{'c310ab55b1fa7c977a79af24d7c117b712d99875db4c284323a40a2b3f702758'}
  $zip=Join-Path $PSScriptRoot $name
  Fetch "https://github.com/embire2/openwebpbx/releases/download/windows-updater-repair-v1.0.35-$number/$name" $zip $hash
  $dir=Join-Path $PSScriptRoot "preview$number"
  New-Item -ItemType Directory -Path $dir|Out-Null
  & tar.exe -xf $zip -C $dir Repair-WindowsUpdates.ps1 repair.json
  Require ($LASTEXITCODE -eq 0) 'extract'
  $scriptFile=Join-Path $dir 'Repair-WindowsUpdates.ps1'
  $envelope=Get-Content (Join-Path $dir 'repair.json') -Raw|ConvertFrom-Json
  $manifest=[Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($envelope.payload))|ConvertFrom-Json
  Require ($manifest.repair_id -ceq "windows-requests-35-$number" -and (Get-FileHash $scriptFile).Hash -ieq $manifest.script_sha256) 'archive_identity'
  if($number -eq 2){$preview=ReadFunction $scriptFile 'ReplaceFile'}
 }
 $stage='guards'
 foreach($guard in 'File-Security.ps1','UpgradeRecovery.Common.ps1'){
  $path=Join-Path $PSScriptRoot $guard
  Fetch "https://raw.githubusercontent.com/embire2/openwebpbx/435e7316cd2bf9960e20385fd0fa41b4e7284f54/packaging/windows/$guard" $path $manifest.guards.$guard
  . $path
 }
 foreach($functionName in 'Digest','CheckedBytes','RepairSddl','ReplaceFile','VerifyFile'){. (ReadFunction $scriptFile $functionName)}
 $stage='profile'
 $backup=MakeFolder 'private' @()
 $pool=$null
 try{$pool=([Security.Principal.NTAccount]'IIS AppPool\OpenWebPBX').Translate([Security.Principal.SecurityIdentifier]).Value}catch [Security.Principal.IdentityNotMappedException]{}
 $receipt.pool_identity_resolved=[bool]$pool
 $users='S-1-5-32-545'
 $webReader=if($pool){$pool}else{'S-1-5-32-568'}
 $old=[Text.Encoding]::ASCII.GetBytes('synthetic old data')
 $new=[Text.Encoding]::ASCII.GetBytes('synthetic repaired data')
 foreach($case in 'desktop','tools','web'){
  $stage='source'
  $readers=if($case -eq 'web'){@($users,$webReader)}else{@($users)}
  $folder=MakeFolder $case $readers
  $target=Join-Path $folder 'fixture.bin'
  $relative="$case\fixture.bin"
  [IO.File]::WriteAllBytes($target,$old)
  $initial=Get-Acl -LiteralPath $target
  $sddl=$initial.Sddl
  $attributes=[int](Get-Item -LiteralPath $target).Attributes
  Require (ReadersPresent $initial $readers) 'baseline'
  $stage='clean'
  ReplaceFile $target $new $sddl $attributes
  VerifyFile $target (Digest $new) $sddl $attributes
  Require (ReadersPresent (Get-Acl $target) $readers) 'clean_read'
  $stage='repeat'
  Require ((RepairSddl $target $relative (Get-Acl $target)) -ceq $sddl) 'repeat'
  $stage='rollback'
  ReplaceFile $target $old $sddl $attributes
  VerifyFile $target (Digest $old) $sddl $attributes
  $receipt[$case+'_clean_repeat_rollback']=$true
  $stage='old_replace'
  & { . $preview; ReplaceFile $target $new }
  $null=CheckedBytes $target (Digest $new)
  $damaged=Get-Acl $target
  $lost=!(ReadersPresent $damaged $readers)
  $receipt[$case+'_old_lost_read']=$lost
  if(!$lost){
   # Independently exercise the inherited staging descriptor if this OS preserved access.
   $private=Join-Path $backup ($case+'.bin')
   [IO.File]::WriteAllBytes($private,$new)
   Set-OpenWebFileSddl -LiteralPath $target -Sddl (Get-Acl $private).Sddl
   $damaged=Get-Acl $target
  }
  Require (!(ReadersPresent $damaged $readers)) 'staging_acl'
  $stage='preview_correction'
  $before=$damaged.Sddl
  if($case -eq 'web' -and !$pool){
   # A bare runner can lack this PBX-specific account. Never install IIS or create pools.
   $refused=$false
   try{$null=RepairSddl $target $relative $damaged}catch{$refused=$_.Exception.GetBaseException() -is [Security.Principal.IdentityNotMappedException]}
   Require ($refused -and (Get-Acl $target).Sddl -ceq $before) 'absent_pool'
   $receipt.web_missing_pool_refused=$true
   $wanted=$sddl
  }else{
   $wanted=RepairSddl $target $relative $damaged
   Require ($wanted -cne $before) 'correction_detected'
   $receipt[$case+'_preview_correction_detected']=$true
  }
  ReplaceFile $target $new $wanted $attributes
  VerifyFile $target (Digest $new) $wanted $attributes
  $after=Get-Acl $target
  Require (ReadersPresent $after $readers) 'restored_read'
  Require ($after.GetSecurityDescriptorSddlForm('Access') -ceq $initial.GetSecurityDescriptorSddlForm('Access')) 'restored_dacl'
  Require ((RepairSddl $target $relative $after) -ceq $wanted) 'restored_repeat'
  $receipt[$case+'_exact_access_restored']=$true
  $stage='explicit_grant'
  $after.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new([Security.Principal.SecurityIdentifier]'S-1-5-19','Read','Allow'))
  Set-Acl -LiteralPath $target -AclObject $after
  $custom=(Get-Acl $target).Sddl
  Require ($custom -cne $wanted -and (RepairSddl $target $relative (Get-Acl $target)) -ceq $custom) 'custom_detection'
  ReplaceFile $target $old $custom $attributes
  VerifyFile $target (Digest $old) $custom $attributes
  $receipt[$case+'_explicit_grant_preserved']=$true
  $receipt.case_count++
 }
 $receipt.passed=$true
 $receipt|ConvertTo-Json -Compress
 exit 0
}catch{
 $receipt.passed=$false
 $receipt.stage=$stage
 $receipt.case=$case
 $receipt.line=[int]$_.InvocationInfo.ScriptLineNumber
 $receipt.frames=@([regex]::Matches([string]$_.ScriptStackTrace,': line (\d{1,5})')|ForEach-Object {$_.Groups[1].Value}|Select-Object -First 6)
 $receipt.type=$_.Exception.GetBaseException().GetType().Name
 if($_.Exception.Message -cmatch '^fixture_[a-z_]+$'){$receipt.check=$_.Exception.Message}
 $receipt|ConvertTo-Json -Compress
 exit 1
}
