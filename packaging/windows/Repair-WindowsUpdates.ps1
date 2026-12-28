#Requires -RunAsAdministrator
# SPDX-License-Identifier: AGPL-3.0-or-later
# OpenWeb PBX by Keoma Wright (OpenWeb.Software)
[CmdletBinding()]
param()
$ErrorActionPreference='Stop'
if($PSVersionTable.PSEdition -ne 'Desktop' -or ![Environment]::Is64BitProcess){throw 'Run the repair in 64-bit Windows PowerShell as administrator.'}
$env:PSModulePath=$PSHOME+'\Modules;'+[Environment]::GetFolderPath('ProgramFiles')+'\WindowsPowerShell\Modules'
$root='C:\OpenWebPBX'
$stateRoot=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'OpenWebPBX'
$publicXml='<RSAKeyValue><Modulus>t4ND9llOyYICD0sL+McQANh5/ixJ6ATyXt9/zxsvqcJICnxKAN1Vd2GxlkHgGSdAmypAWRRmpIp6SETFYGwXQbB1RVRmlTamNQhCk827M2d8WY/Q6oFPjkH6tUppLw6GgbPaCH65FJLVgE4YRvOKv2w+guVT/mDrZwtkiDbrBn6u2Qqqa6OYEEN+OwnWoP68EZh3WdOh5ecAekFciehTMAgr5YQtl/m09ekb7mtbOGzkuc3kmhkQ4aVwulkkhMaivHiLg73oWlStSMV046kfNT59G1r+0iXsDSLoM+7M4xyWKJFNnjWdeuahEVsW8lRA6yRFl2kQSuHWVLZu1yZN4X1YQtV3CtUsy8anB0AwQDBi2bIBpeDruBpw1JvtC+PQsc0RTZktuthTRsuq5aqEYc0obhVCu8kLfAmc50/ob4UIbRcRNhilA8vw4Ct/HSZCwagiDesI3dVSj6aXxcJwLdHTtoABRIslAnXUPruFNBUV8KNuTTHahYV0gr3oeKKz</Modulus><Exponent>AQAB</Exponent></RSAKeyValue>'
function Digest([byte[]]$Bytes){
 $sha=[Security.Cryptography.SHA256]::Create()
 try{return [BitConverter]::ToString($sha.ComputeHash($Bytes)).Replace('-','').ToLowerInvariant()}finally{$sha.Dispose()}
}
function CheckedBytes([string]$Path,[string]$Expected){
 $file=Get-Item -LiteralPath $Path -Force
 if($file.PSIsContainer -or ($file.Attributes -band [IO.FileAttributes]::ReparsePoint) -or $file.Length -gt 16777216){throw 'An unexpected file was found.'}
 $data=[IO.File]::ReadAllBytes($file.FullName)
 if((Digest $data) -cne $Expected){throw "Repair file verification failed for $($file.Name). Download the complete ZIP again."}
 return ,$data
}
function ReadRepair {
 $path=Join-Path $PSScriptRoot 'repair.json'
 if((Get-Item -LiteralPath $path).Length -gt 262144){throw 'Unexpected repair size.'}
 $outer=Get-Content -LiteralPath $path -Raw|ConvertFrom-Json
 $bytes=[Convert]::FromBase64String($outer.payload)
 $signature=[Convert]::FromBase64String($outer.signature)
 $rsa=New-Object Security.Cryptography.RSACryptoServiceProvider
 try{
  $rsa.FromXmlString($publicXml)
  if($outer.key_id -cne 'release-2026-a' -or !$rsa.VerifyData($bytes,'SHA256',$signature)){throw 'The Windows repair signature is invalid.'}
 }finally{$rsa.Dispose()}
 $m=[Text.Encoding]::UTF8.GetString($bytes)|ConvertFrom-Json
 if($m.kind -cne 'windows-updater-repair' -or $m.schema -ne 1 -or $m.product -cne 'openwebpbx' -or $m.repair_id -cne 'windows-requests-35-3' -or [DateTimeOffset]$m.published_at -gt [DateTimeOffset]::UtcNow.AddMinutes(5) -or [DateTimeOffset]$m.expires_at -le [DateTimeOffset]::UtcNow){throw 'Expired or unsupported Windows repair.'}
 $null=CheckedBytes $PSCommandPath $m.script_sha256
 return $m
}
function CheckQueue([switch]$Migrate) {
 $sql="select count(*) from public.v_pbx_update_commands where status in ('running','pending')"
 if($Migrate){$sql="alter table public.v_pbx_update_policies add column if not exists windows_auto_consent boolean not null default false"}
 $oldPassword=$env:PGPASSWORD
 $oldOptions=$env:PGOPTIONS
 try{
  $env:PGPASSWORD=$installation.PostgresPassword
  $env:PGOPTIONS='-c statement_timeout=10000 -c lock_timeout=3000 -c client_min_messages=warning'
  $result=& "$root\pgsql\bin\psql.exe" -X -h 127.0.0.1 -p 5433 -U postgres -d fusionpbx -w -v ON_ERROR_STOP=1 -At -c $sql
  if($LASTEXITCODE){throw 'Review the local PostgreSQL service before retrying.'}
  if(!$Migrate -and $result -cne '0'){throw 'An update is already queued. Let it finish and check Software Updates before retrying.'}
 }finally{$env:PGPASSWORD=$oldPassword;$env:PGOPTIONS=$oldOptions}
}
function RepairSddl([string]$Path,[string]$Destination,$Acl) {
 # Preserve explicit grants, denials and protected files. Only a file with
 # the inherited-only private staging ACL can need its parent policy back.
 if($Destination -notmatch '^(web|desktop|tools)\\' -or $Acl.AreAccessRulesProtected){return $Acl.Sddl}
 $rules=@($Acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier]))
 $sids=@($rules|ForEach-Object {$_.IdentityReference.Value}|Sort-Object)
 if(($sids -join ',') -cne 'S-1-5-18,S-1-5-32-544'){return $Acl.Sddl}
 foreach($r in $rules){
  if(!$r.IsInherited -or $r.AccessControlType -ne 'Allow' -or $r.FileSystemRights -ne [Security.AccessControl.FileSystemRights]::FullControl){return $Acl.Sddl}
 }
 # Ask Windows for the normal file inheritance in this exact directory.
 # Only the empty probe is created there. Payloads stay in private staging.
 $probe=Join-Path ([IO.Path]::GetDirectoryName($Path)) ('.repair-'+[Guid]::NewGuid().ToString('N')+'.config')
 $empty=[IO.File]::Open($probe,'CreateNew','Write','None')
 try{
  $empty.Dispose()
  $null=Assert-OpenWebRecoveryProtected $probe
  $inherited=Get-Acl -LiteralPath $probe
  $readSid=if($Destination -match '^web\\'){([Security.Principal.NTAccount]'IIS AppPool\OpenWebPBX').Translate([Security.Principal.SecurityIdentifier]).Value}else{'S-1-5-32-545'}
  $readable=@($inherited.GetAccessRules($false,$true,[Security.Principal.SecurityIdentifier])|Where-Object {$_.IdentityReference.Value -ceq $readSid -and $_.AccessControlType -eq 'Allow' -and ($_.FileSystemRights -band [Security.AccessControl.FileSystemRights]::ReadData)})
  if(!$readable.Count){throw 'The installed directory does not provide its expected read access. Review its permissions before retrying.'}
  $Acl.SetSecurityDescriptorSddlForm($inherited.Sddl,[Security.AccessControl.AccessControlSections]::Access)
  return $Acl.Sddl
 }finally{Remove-Item -LiteralPath $probe -Force}
}
function ReplaceFile([string]$Path,[byte[]]$Data,[string]$Sddl,[int]$Attributes) {
 $temp=Join-Path $backup ([Guid]::NewGuid().ToString('N')+'.new')
 try{
  $file=[IO.File]::Open($temp,'CreateNew','Write','None')
  try{$file.Write($Data,0,$Data.Length);$file.Flush($true)}finally{$file.Dispose()}
  # Match the installed recovery writer. Carry the target's security
  # descriptor with the file during the same-volume atomic rename.
  Set-OpenWebFileSddl -LiteralPath $temp -Sddl $Sddl
  [IO.File]::SetAttributes($temp,[IO.FileAttributes]$Attributes)
  Initialize-OpenWebUpgradeRecoveryNative
  [OpenWebPbx.UpgradeRecoveryNativeV1]::Commit($temp,$Path)
 }finally{if(Test-Path -LiteralPath $temp){Remove-Item -LiteralPath $temp -Force}}
}
function VerifyFile([string]$Path,[string]$Hash,[string]$Sddl,[int]$Attributes) {
 $null=CheckedBytes $Path $Hash
 if((Get-Acl -LiteralPath $Path).Sddl -cne $Sddl -or [int](Get-Item -LiteralPath $Path -Force).Attributes -ne $Attributes){throw 'The original file permissions or attributes could not be preserved.'}
}
$repair=ReadRepair
if(!$repair.guards.'File-Security.ps1'){throw 'Missing file security guard.'}
# Use only the authenticated, installed service and recovery guards.
foreach($helper in $repair.guards.PSObject.Properties){
 $path=Join-Path "$root\tools" $helper.Name
 $null=CheckedBytes $path $helper.Value
 . $path
}
$null=Assert-OpenWebRecoveryProtected $stateRoot -Directory
$lock=Open-OpenWebUpgradeMaintenance -Path "$stateRoot\upgrade.lock" -WaitMilliseconds 90000
$restart=$false
$written=@()
try{
 Assert-OpenWebUpgradeAllowed -StateRoot $stateRoot
 Assert-OpenWebUpgradeRecoveryIdle -Root $root -StateRoot $stateRoot
 $journal="$stateRoot\updates\install-journal.json"
 if(Test-Path -LiteralPath $journal){
  $last=Get-Content -LiteralPath $journal -Raw|ConvertFrom-Json
  if($last.state -ceq 'completed' -and $last.recovery_entry -and ($last.finalization.phase -cne 'complete' -or $last.finalization.failed -isnot [bool] -or $last.finalization.failed)){throw 'The previous update is still finalizing. Wait until recovery finishes.'}
 }
 $installation=Get-Content -LiteralPath "$stateRoot\installation.json" -Raw|ConvertFrom-Json
 $v=$installation.Version
 if(!$installation.Completed -or $v -isnot [string] -or $v -cnotin '1.0.29','1.0.35'){throw 'This repair supports installed Windows 1.0.29 and 1.0.35 only.'}
 $slot=Get-Content -LiteralPath "$stateRoot\updater-install.json" -Raw|ConvertFrom-Json
 if($slot.Version -cne $v){throw 'The installed and active updater versions differ. Complete recovery first.'}
 $service=Assert-OpenWebInstalledUpdaterService -Root $root -StateRoot $stateRoot
 if(!$service.WasRunning){throw 'Start the existing OpenWebPBXUpdater service first and wait for its recovery check.'}
 $changes=@()
 foreach($item in $repair.versions.$v){
  $path=Join-Path $root $item.destination
  $null=Assert-OpenWebRecoveryOrdinary $path
  $old=[IO.File]::ReadAllBytes($path)
  $oldHash=Digest $old
  $new=CheckedBytes (Join-Path $PSScriptRoot $item.payload) $item.sha256
  if($oldHash -cne $item.sha256 -and $oldHash -cnotin $item.original){throw "The installed $($item.destination) has local changes. Preserve them and review before updating."}
  $acl=Get-Acl -LiteralPath $path
  $beforeSddl=$acl.Sddl
  $sddl=$beforeSddl
  # Only the two exact preview payloads can have inherited staging permissions.
  if($oldHash -ceq $item.sha256 -or $oldHash -ceq $item.preview){
   $sddl=RepairSddl $path $item.destination $acl
  }
  if($oldHash -ceq $item.sha256 -and $beforeSddl -ceq $sddl){continue}
  $attributes=[int](Get-Item -LiteralPath $path -Force).Attributes
  $changes+=@{Path=$path;Old=$old;New=$new;Hash=$item.sha256;Original=$oldHash;BeforeSddl=$beforeSddl;Sddl=$sddl;Attributes=$attributes}
 }
 if(!$changes.Count){CheckQueue -Migrate;Write-Host "OpenWeb PBX $v already has the verified repair.";return}
 if((Get-Process -Name OpenWebPbx.Desktop -ErrorAction SilentlyContinue)){throw 'Close the Windows PBX manager in every session and retry. Leave PBX services running.'}
 if((Get-PSDrive C).Free -lt 128MB){throw 'The drive is too full to repair the updater. Expand storage and preserve all recovery copies.'}
 CheckQueue
 $backup=Join-Path $stateRoot ('updates\before-repair-'+$v+'-'+[Guid]::NewGuid().ToString('N'))
 New-Item -ItemType Directory -Path $backup -ErrorAction Stop|Out-Null
 foreach($change in $changes){
  $name=$change.Path.Substring($root.Length+1).Replace('\','_')
  [IO.File]::WriteAllBytes((Join-Path $backup $name),$change.Old)
  $null=CheckedBytes (Join-Path $backup $name) $change.Original
  [IO.File]::WriteAllText((Join-Path $backup ($name+'.sddl')),$change.BeforeSddl)
 }
 Write-Host "Previous files saved under $backup"
 $restart=$true
 $null=Assert-OpenWebInstalledUpdaterService -Root $root -StateRoot $stateRoot -StopForOperatorRollback
 CheckQueue
 # An additive column defaults to false. Existing policy rows never grant consent.
 CheckQueue -Migrate
 foreach($change in $changes){
  VerifyFile $change.Path $change.Original $change.BeforeSddl $change.Attributes
  ReplaceFile $change.Path $change.New $change.Sddl $change.Attributes
  $written+=$change
  VerifyFile $change.Path $change.Hash $change.Sddl $change.Attributes
 }
 Start-Service -Name OpenWebPBXUpdater
 (Get-Service OpenWebPBXUpdater).WaitForStatus('Running',[TimeSpan]::FromSeconds(45))
 $restart=$false
}catch{
 $failure=$_
 if($written.Count -and (Get-Service OpenWebPBXUpdater).Status -eq 'Stopped'){
  foreach($entry in $written){
   ReplaceFile $entry.Path $entry.Old $entry.BeforeSddl $entry.Attributes
   VerifyFile $entry.Path $entry.Original $entry.BeforeSddl $entry.Attributes
  }
 }
 throw $failure
}finally{
 $lock.Dispose()
 if($restart -and (Get-Service OpenWebPBXUpdater).Status -eq 'Stopped'){Start-Service -Name OpenWebPBXUpdater}
}
Write-Host "Windows update repair installed on $v. Reopen the manager or Admin > Software Updates."
if($v -ceq '1.0.29'){
 Write-Host 'Choose Update now when ready. Allow at least 10 GiB free and check Software Updates for the calculated space requirement.'
 Write-Host 'After the signed 1.0.35 upgrade completes, run this repair again to update the new manager and service.'
}
