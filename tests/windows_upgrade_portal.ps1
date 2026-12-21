# Test only the configuration migration in a temporary directory. Do not load
# the top-level upgrade program or access a real installation.
$ErrorActionPreference='Stop'
$root=Split-Path $PSScriptRoot -Parent
$source=Join-Path $root 'packaging/windows'
. (Join-Path $source 'Write-PrivateState.ps1')
$tokens=$null;$parseErrors=$null
$ast=[Management.Automation.Language.Parser]::ParseFile((Join-Path $source 'Upgrade-OpenWebPBX.ps1'),[ref]$tokens,[ref]$parseErrors)
if($parseErrors.Count){throw $parseErrors[0].Message}
$fn=$ast.Find({param($node) $node -is [Management.Automation.Language.FunctionDefinitionAst] -and $node.Name -ceq 'Add-OpenWebDocumentationRule'},$true)
. ([scriptblock]::Create($fn.Extent.Text))
$work=Join-Path ([IO.Path]::GetTempPath()) ('openweb-portal-'+[Guid]::NewGuid().ToString('N'))
$null=New-Item -ItemType Directory -Path $work
try{
 $installed=Join-Path $work 'web.config'
 $template=Join-Path $source 'web.config'
 $ledger=Join-Path $work 'meet-proxy.json'
 function Fingerprint([string]$p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash}
 function Own {
  Write-OpenWebPrivateState -Path $ledger -Value @{Schema=1;Complete=$true;Thumbprint='fixture';WebConfigHash=(Fingerprint $installed)}
 }
 function ExpectRefusal {
  $first=Fingerprint $installed;$second=Fingerprint $ledger;$refused=$false
  try{Add-OpenWebDocumentationRule $installed $template $ledger}catch{$refused=$true}
  if(!$refused -or $first -cne (Fingerprint $installed) -or $second -cne (Fingerprint $ledger)){throw 'Expected a refusal without changes.'}
 }
 $xml='<configuration><system.webServer><rewrite><rules><rule name="Existing meeting"><match url="^meet/(.*)$"/><action type="Rewrite" url="http://127.0.0.1:9090/{R:1}"/></rule></rules></rewrite><handlers><add name="LocalHandler"/></handlers></system.webServer></configuration>'
 [IO.File]::WriteAllText($installed,$xml);Own
 Add-OpenWebDocumentationRule $installed $template $ledger
 $first=Fingerprint $installed;$second=Fingerprint $ledger
 $state=Get-Content -LiteralPath $ledger -Raw|ConvertFrom-Json
 if($first -cne $state.WebConfigHash -or $state.Thumbprint -cne 'fixture'){throw 'The proxy ledger no longer matches.'}
 $doc=[xml][IO.File]::ReadAllText($installed)
 $rules=$doc.SelectNodes('/configuration/system.webServer/rewrite/rules/rule')
 if($rules.Count -ne 2 -or $rules[0].action.url -cne 'app/pbx_api_docs/index.php' -or $rules[1].name -cne 'Existing meeting' -or !$doc.SelectSingleNode('//handlers/add[@name="LocalHandler"]')){throw 'The previous meeting or handler rule changed.'}
 Add-OpenWebDocumentationRule $installed $template $ledger
 if($first -cne (Fingerprint $installed) -or $second -cne (Fingerprint $ledger)){throw 'Repeat installation changed the configuration.'}
 [IO.File]::WriteAllText($installed,$xml);ExpectRefusal
 [IO.File]::WriteAllText($installed,$xml.Replace('Existing meeting','OpenWebPBX API Documentation'));Own;ExpectRefusal
 [IO.File]::WriteAllText($installed,$xml.Replace('^meet/(.*)$','^api-docs/?$'));Own;ExpectRefusal
 Write-Host 'Portal upgrade preserves owned rules, is repeatable and rejects configuration conflicts.'
}finally{Remove-Item -LiteralPath $work -Recurse -Force}
