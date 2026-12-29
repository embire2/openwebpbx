<?php
/** Combined calling minutes and explicit PBX credential reads. */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}

$paths[$wizard]['post']['description'].=' Add combined_minutes for a shared monthly allowance. Voice 500 uses 500. Include an email for a positive limit. Read the balance from extension-minutes/{number} after creation.';
$wizardBody=&$paths[$wizard]['post']['requestBody']['content']['application/json'];
$wizardBody['schema']['properties']['combined_minutes']=$combinedField;
$wizardBody['schema']['properties']['email']['description']='Required for a positive allowance, voicemail email or a welcome email.';
$wizardBody['schema']['allOf'][]=[
    'if'=>['required'=>['combined_minutes'],'properties'=>['combined_minutes'=>['type'=>'integer','minimum'=>1]]],
    'then'=>['required'=>['email'],'properties'=>['email'=>$emailSchema]],
];
$wizardBody['example']['combined_minutes']=500;
unset($wizardBody);

// Staff editing access never grants the PBX administrator's allowance controls.
$staffUser=$spec['components']['schemas']['UserSave'];
unset($staffUser['if'],$staffUser['then']);
foreach($minuteFields as $name=>$definition) {
    unset($staffUser['properties'][$name]);
    $staffUser['allOf'][]=['not'=>['required'=>[$name]]];
}
$spec['components']['schemas']['StaffUserSave']=$staffUser;
foreach(['/staff/users','/staff/users/{id}'] as $path)
    $paths[$path]['post']['requestBody']['content']['application/json']['schema']=$ref('StaffUserSave');

$paths['/capabilities']['get']['description'].=' Inspect data.scopes for pbx:read, pbx:write and credentials:read and confirm data.boundary.domain_uuid before provisioning. A key can act only within its owner’s current access.';
$credentialPath='/pbx/{domain_uuid}/actions/credentials';
$paths[$credentialPath]['post']['description'].=' Use the extension number from the selected PBX. The SIP account can differ from the extension. Deliver this response privately and exclude it from logs. Use actions/phone-qr for app setup.';
$setRequestBody($credentialPath,['number'=>$number['schema']],['number'],['number'=>'1000']);
$resultSchema($credentialPath,'post',$object([
    'server'=>['type'=>'string'],'extension'=>['type'=>'string'],'domain'=>['type'=>'string'],
    'account'=>['type'=>'string','description'=>'SIP authentication ID.'],
    'password'=>['type'=>'string','format'=>'password','description'=>'Private SIP credential. Never log this response.'],
]));
