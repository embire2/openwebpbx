<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$primary='/pbx/{domain_uuid}/porta-primary';
$did087=['type'=>'string','pattern'=>'^\\+2787[0-9]{7}$','description'=>'An available South African 087 number in +27 format.'];
$ext087=['type'=>'string','pattern'=>'^[0-9]{2,10}$'];
$choices087=['type'=>'array','maxItems'=>10,'uniqueItems'=>true,'items'=>$did087];
$req087=['type'=>'string','format'=>'uuid','description'=>'Keep this UUID for retries of the same assignment.'];
$add($primary,'GET','pbx:read','Check the Porta Primary reserve and available 087 numbers',[$domain]);
$add($primary,'POST','pbx:write','Assign a reserved 087 number to an active extension',[$domain]);
foreach(['get','post'] as $verb){
    $paths[$primary][$verb]['description'].=' Only on the PBX that owns Porta Primary. Carrier setup and ordering are private operator actions.';
}
$paths[$primary]['post']['description'].=' Omit preferred_did for automatic selection. The request assigns one number and creates one exact route. Retry using the same request_uuid and extension.';
$setRequestBody($primary,['preferred_did'=>$did087,'extension'=>$ext087,'request_uuid'=>$req087],['extension','request_uuid'],
    ['request_uuid'=>'10000000-0000-4000-8000-000000000087','extension'=>'200']);
$count087=['type'=>'integer','minimum'=>0];
$resultSchema($primary,'get',$object(['provider'=>['const'=>'Porta Primary'],'sip_host'=>['const'=>'portasip.bizvoip.co.za'],
    'enabled'=>['type'=>'boolean'],'reserve_target'=>['const'=>10],'available'=>$count087,'assigned'=>$count087,
    'pending'=>$count087,'review'=>$count087,'checked_at'=>['type'=>['string','null']],'last_error'=>['type'=>['string','null']],'allocated_numbers'=>['type'=>'array','items'=>$did087],'numbers'=>$choices087]));
$resultSchema($primary,'post',$object(['did'=>$did087,'extension'=>$ext087,'rule_uuid'=>['type'=>'string','format'=>'uuid'],'replayed'=>['type'=>'boolean']]));
$paths['/commerce/plans']['get']['responses']['200']['content']['application/json']['schema']['properties']['data']['properties']['available_087']=$choices087;
$paths['/registrations']['post']['requestBody']['content']['application/json']['schema']['properties']['preferred_did']=$did087;
$paths['/registrations']['post']['description'].=' Choose preferred_did from data.available_087 on GET /commerce/plans or omit it for automatic selection. Verification alone does not reserve stock. The assigned number rings the first extension.';
$spec['components']['schemas']['UserSave']['properties']+=['assign_087'=>['const'=>true,'description'=>'Only when creating a new extension on the primary PBX. Requires request_uuid.'],'preferred_did'=>$did087,'request_uuid'=>$req087];
$replacement='/registrations/{tenant_uuid}/number';
$commerceOperation($replacement,'POST','Replace an unavailable 087 preference',
    'While awaiting inventory, choose another number from choose_another_087 or send null for automatic selection. A held or active number cannot be changed here.',
    $registrationSecurity,[$tenant]);
$setRequestBody($replacement,['preferred_did'=>['oneOf'=>[$did087,['type'=>'null']]]],['preferred_did'],['preferred_did'=>null]);
$resultSchema($replacement,'post',$object(['saved'=>['const'=>true]]));
foreach(['/registrations/confirm','/registrations/session'] as $route087)
    $paths[$route087]['post']['responses']['200']['content']['application/json']['schema']['properties']['data']['properties']['registration']['properties']['choose_another_087']=$choices087;
$paths['/registrations/{tenant_uuid}']['get']['responses']['200']['content']['application/json']['schema']['properties']['data']['properties']['choose_another_087']=$choices087;
