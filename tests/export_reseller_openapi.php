<?php
/** Deterministic documentation export; no database or customer data. */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/resources/classes/pbx_tenants.php';require_once dirname(__DIR__).'/resources/classes/pbx_setup.php';require_once dirname(__DIR__).'/resources/classes/pbx_reseller_api.php';
require_once dirname(__DIR__).'/resources/classes/pbx_staff_access.php';require_once dirname(__DIR__).'/resources/classes/pbx_account_api.php';require_once dirname(__DIR__).'/resources/classes/pbx_access_keys.php';
require_once dirname(__DIR__).'/resources/classes/pbx_api_version.php';
$schemas=['Input'=>['type'=>'object','additionalProperties'=>true],'Result'=>['type'=>'object','required'=>['data','request_id'],'properties'=>['data'=>new stdClass,'request_id'=>['type'=>'string']]],'Error'=>['type'=>'object','required'=>['error','request_id'],'properties'=>['error'=>['type'=>'object','properties'=>['code'=>['type'=>'string'],'message'=>['type'=>'string']]],'request_id'=>['type'=>'string']]]];
$spec=['openapi'=>'3.1.0','info'=>['title'=>'OpenWeb PBX Administration and Reseller API','version'=>pbx_api_version::VERSION,'description'=>'Personal, department, PBX, tenant and instance credentials. Manage hosted subscriptions, tenant services, calling, templates, resources and recovery. Self-hosted installation and managed-domain authorisation remain available through API v1.'],'servers'=>[['url'=>'https://openwebpbx.com/api/v2','description'=>'Hosted public API gateway.'],['url'=>'https://call.openweb.co.za/api/v2','description'=>'Hosted installation; self-hosted users substitute their installation hostname.']],'security'=>[['apiKey'=>[]]],'paths'=>new stdClass,'components'=>['securitySchemes'=>['apiKey'=>['type'=>'http','scheme'=>'bearer','bearerFormat'=>'owpbx_<id>_<secret>','description'=>'Create in API Keys. Never use a phone password or v1 registration token.']],'schemas'=>$schemas]];
$paths=[];$domain=['name'=>'domain_uuid','in'=>'path','required'=>true,'schema'=>['type'=>'string','format'=>'uuid']];$id=['name'=>'id','in'=>'path','required'=>true,'schema'=>['type'=>'string','maxLength'=>200]];
$add=function(string $path,string $verb,string $scope,string $summary,array $params=[],?array $body=null)use(&$paths){$op=['summary'=>$summary,'operationId'=>strtolower($verb).'_'.trim(preg_replace('/[^a-zA-Z0-9]+/','_',$path),'_'),'description'=>'Required key scope: '.$scope.'. Current account ownership, role and tenant availability are checked on every request.','x-required-scope'=>$scope,'responses'=>['200'=>['description'=>'Completed read or accepted command; poll queued jobs for completion.','content'=>['application/json'=>['schema'=>['$ref'=>'#/components/schemas/Result']]]]]];foreach(['400'=>'Invalid input','401'=>'Missing key','403'=>'Scope or account refused','404'=>'Unavailable item','409'=>'Conflict or capacity reached','429'=>'120 requests per minute exceeded','503'=>'Service temporarily unavailable'] as $status=>$description)$op['responses'][$status]=['description'=>$description,'content'=>['application/json'=>['schema'=>['$ref'=>'#/components/schemas/Error']]]];if($params)$op['parameters']=$params;if($verb==='POST'||$verb==='DELETE')$op['requestBody']=['required'=>$verb==='POST','content'=>['application/json'=>['schema'=>$body??['$ref'=>'#/components/schemas/Input']]]];$paths[$path][strtolower($verb)]=$op;};
$add('/','GET','any','Inspect implemented resources, actions and key scope');
foreach(pbx_reseller_api::RESOURCES as $resource=>[$collection,$type]){$base='/pbx/{domain_uuid}/'.$resource;$add($base,'GET','pbx:read','List '.$resource,[$domain]);$add($base.'/{id}','GET','pbx:read','Read '.$resource.' item',[$domain,$id]);if(!in_array($resource,['scripts','office-hours'],true))$add($base,'POST','pbx:write','Create '.$resource,[$domain]);$add($base.'/{id}','POST','pbx:write','Edit '.$resource.' item',[$domain,$id]);if(in_array($resource,['users','queues','ring-groups','receptionists','outgoing-rules'],true))$add($base.'/{id}','DELETE','pbx:write','Delete an unreferenced '.$resource.' item',[$domain,$id],['type'=>'object','required'=>['confirm_delete'],'properties'=>['confirm_delete'=>['const'=>true]]]);}
foreach(pbx_reseller_api::OPERATIONS as $name=>[$method,$scope,$description]){$params=[$domain];if($method==='GET')foreach(['page','category','kind','days'] as $query)$params[]=['name'=>$query,'in'=>'query','required'=>false,'schema'=>['type'=>'string']];$add('/pbx/{domain_uuid}/actions/'.$name,$method,$scope,$description,$params);}
$number=['name'=>'number','in'=>'path','required'=>true,'schema'=>['type'=>'string','pattern'=>'^[0-9]{2,10}$']];
foreach(pbx_reseller_api::EXTENSION_SETTINGS as $resource) {
    $path='/pbx/{domain_uuid}/'.$resource.'/{number}';
    $setting=str_replace('-',' ',substr($resource,10));
    $add($path,'GET','pbx:read','Read extension '.$setting,[$domain,$number]);
    $add($path,'POST','pbx:write','Change selected extension '.$setting.' settings',[$domain,$number]);
    if ($resource!=='extension-minutes') $paths[$path]['post']['description'].=' Omitted settings retain their current values.';
}
foreach(['audio','greeting-audio'] as $r)$add('/pbx/{domain_uuid}/'.$r.'/{id}','GET','pbx:read','Download authorised audio',[$domain,$id]);
foreach([
 ['/services','GET','templates:read','List permitted PBX services'],['/services','POST','templates:write','Create a service from a permitted template'],['/tenants','GET','templates:read','List own tenants and assigned reseller clients'],['/tenants','POST','reseller:manage or system:manage','Invite a customer tenant'],['/templates','GET','templates:read','List permitted templates'],['/templates','POST','templates:write','Save an encrypted PBX template'],['/templates/{id}','GET','templates:read','Read a template without private passwords'],['/plans/ceiling','GET','templates:read','View operator-approved reseller capacity'],['/plans','GET','templates:read','List available packages'],['/plans','POST','reseller:manage','Save an owned resource package'],['/plans/assign','POST','reseller:manage','Assign a package to an authorised PBX'],['/plans/assign-tenant','POST','reseller:manage','Assign the default package for an authorised tenant'],['/resellers','POST','system:manage','Delegate or revoke reseller management'],['/orders/{id}/approve','POST','reseller:manage','Approve a billed resource order once'],['/orders/{id}/cancel','POST','reseller:manage','Cancel a pending resource order'],['/keys','GET','keys:manage','List keys within this key boundary'],['/keys','POST','keys:manage','Create a same-boundary subset-permission key'],['/keys/{id}','DELETE','keys:manage','Revoke a same-boundary key'],['/keys/{id}/rotate','POST','keys:manage','Replace a same-boundary secret'],
] as [$path,$verb,$scope,$summary])$add($path,$verb,$scope,$summary,str_contains($path,'{id}')?[$id]:[]);
$tenant=['name'=>'tenant_uuid','in'=>'path','required'=>true,'schema'=>['type'=>'string','format'=>'uuid']];
foreach(['GET','POST'] as $verb){$add('/tenants/{tenant_uuid}/backups',$verb,$verb==='GET'?'backups:read':'backups:write',$verb==='GET'?'List tenant backups and recovery jobs':'Queue an encrypted full tenant backup',[$tenant]);$add('/tenants/{tenant_uuid}/update-policy',$verb,$verb==='GET'?'pbx:read':'pbx:write','View or save the tenant update policy',[$tenant]);}
foreach(['verify','restore'] as $action)$add('/tenants/{tenant_uuid}/backups/{id}/'.$action,'POST','backups:write','Queue tenant backup '.$action,[$tenant,$id]);$add('/tenants/{tenant_uuid}/backups/{id}/download','GET','backups:read','Download an encrypted tenant archive',[$tenant,$id]);$add('/tenants/{tenant_uuid}/enabled','POST','system:manage or reseller:manage','Suspend or enable an assigned tenant',[$tenant]);$add('/tenants/{tenant_uuid}/invitation','POST','system:manage or reseller:manage','Renew an unaccepted assigned tenant invitation',[$tenant]);
foreach(['options'=>'GET','review'=>'POST','draft'=>'GET','create'=>'POST','import-review'=>'POST','import-preview'=>'GET','import-create'=>'POST'] as $action=>$verb)$add('/setup/'.$action,$verb,$verb==='GET'?'templates:read':'templates:write','Guided setup or reviewed 3CX import: '.$action);
foreach(['updates'=>['GET','POST'],'update-policy'=>['GET','POST'],'android-minimum'=>['POST'],'mail'=>['GET','POST'],'mail-check'=>['POST'],'reseller-policy'=>['GET','POST'],'backups'=>['GET','POST'],'backup-settings'=>['GET','POST'],'protection'=>['GET']] as $name=>$verbs)foreach($verbs as $verb)$add('/instance/'.$name,$verb,'system:manage'.(str_contains($name,'backup')||$name==='protection'?' + backups:'.($verb==='GET'?'read':'write'):''),'Instance administration: '.$name);
foreach(['verify','restore','download'] as $action)$add('/instance/backups/{id}/'.$action,$action==='download'?'GET':'POST','system:manage + backups:'.($action==='download'?'read':'write'),'Instance archive '.$action,[$id]);
foreach(['/tenants/{tenant_uuid}/backups/import','/instance/backups/import'] as $path){$add($path,'POST','backups:write'.(str_contains($path,'/instance')?' + system:manage':''),'Stream an encrypted backup for verified import',str_contains($path,'{tenant_uuid}')?[$tenant]:[]);$op=&$paths[$path]['post'];$op['parameters']=array_merge($op['parameters']??[],[['name'=>'X-Backup-Password','in'=>'header','required'=>true,'description'=>'Base64-encoded 12–256 byte UTF-8 backup password. Never put this in the URL.','schema'=>['type'=>'string']],['name'=>'Content-Length','in'=>'header','required'=>true,'schema'=>['type'=>'integer','minimum'=>52,'maximum'=>2147483648]]]);$op['requestBody']=['required'=>true,'content'=>['application/octet-stream'=>['schema'=>['type'=>'string','format'=>'binary']]]];unset($op);}
foreach(['/pbx/{domain_uuid}/actions/audio-upload','/pbx/{domain_uuid}/actions/migration-inspect','/setup/import-review'] as $path){$paths[$path]['post']['requestBody']=['required'=>true,'content'=>['multipart/form-data'=>['schema'=>['type'=>'object','required'=>['file'],'properties'=>['file'=>['type'=>'string','format'=>'binary']]]]]];}
foreach($paths as $path=>&$methods)foreach($methods as $verb=>&$op){if(str_contains($path,'/download')||str_contains($path,'/audio/')||str_contains($path,'/greeting-audio/')||str_ends_with($path,'/migration-export'))$op['responses']['200']['content']=['application/octet-stream'=>['schema'=>['type'=>'string','format'=>'binary']]];if($verb==='get'&&in_array($path,['/setup/draft','/setup/import-preview'],true))$op['parameters'][]=['name'=>'id','in'=>'query','required'=>true,'schema'=>['type'=>'string','format'=>'uuid']];}unset($op,$methods);
require_once __DIR__.'/reseller_openapi_schemas.php';[$typedSchemas,$contracts]=reseller_openapi_contracts();$spec['components']['schemas']=array_merge($spec['components']['schemas'],$typedSchemas);
foreach($contracts as [$path,$input,$output,$example]){if(!isset($paths[$path]['post']))throw new RuntimeException('Missing implemented POST contract '.$path);$op=&$paths[$path]['post'];$op['requestBody']=['required'=>true,'content'=>['application/json'=>['schema'=>['$ref'=>'#/components/schemas/'.$input],'example'=>$example]]];$op['responses']['200']['content']['application/json']['schema']=['type'=>'object','required'=>['data','request_id'],'properties'=>['data'=>['$ref'=>'#/components/schemas/'.$output],'request_id'=>['type'=>'string']]];unset($op);}
$paths['/plans/assign-tenant']['post']['description'].=' Sets the default package for future services; assign each existing PBX separately with /plans/assign.';
$spec['components']['schemas']['PlanSave']['properties']['team_tier']=[
    'type'=>['string','null'],'enum'=>['standard','premium',null],
    'description'=>'Instance operator only. Marks allocated seats as eligible for the hosted Team Admin add-on. Omit to retain the current tier.',
];
$actions='/pbx/{domain_uuid}/actions/';
$paths[$actions.'team-admin']['get']['description'].=' Shows eligible allocated Standard or Premium Team seats, USD 10 per month plus seats (1000 cents), billing permissions and the latest enrollment state.';
$paths[$actions.'team-admin-request']['post']['description'].=' Requires a hosted PBX with at least two eligible seats and a tenant billing owner. Reuse the same idempotency key for retries. Billing is arranged with the provider.';
$paths[$actions.'team-admin-cancel']['post']['description'].=' The requester can withdraw a pending order. An instance billing operator can cancel an approved order.';
$paths[$actions.'team-admin-decision']['post']['description'].=' The instance billing operator must confirm external billing arrangements before approval.';
$setRequestBody=function(string $path,array $fields,array $required,array $example)use(&$paths){
    $paths[$path]['post']['requestBody']=['required'=>true,'content'=>['application/json'=>[
        'schema'=>['type'=>'object','additionalProperties'=>false,'properties'=>$fields,'required'=>$required],
        'example'=>$example,
    ]]];
};
$requestId=['type'=>'string','format'=>'uuid'];
$exampleOrder='11111111-1111-4111-8111-111111111111';
$setRequestBody($actions.'team-admin-request',['idempotency_key'=>['type'=>'string','pattern'=>'^[A-Za-z0-9_-]{8,100}$']],['idempotency_key'],['idempotency_key'=>'team-admin-request-01']);
$setRequestBody($actions.'team-admin-cancel',['request_uuid'=>$requestId],['request_uuid'],['request_uuid'=>$exampleOrder]);
$setRequestBody($actions.'team-admin-decision',['request_uuid'=>$requestId,'decision'=>['enum'=>['approve','cancel']],'billing_arranged'=>['type'=>'boolean']],['request_uuid','decision'],['request_uuid'=>$exampleOrder,'decision'=>'approve','billing_arranged'=>true]);
$paths[$actions.'history']['get']['parameters'][]=['name'=>'owner_number','in'=>'query','required'=>false,'schema'=>['type'=>'string','pattern'=>'^\\+?[0-9]{1,32}$'],'description'=>'Filter to an extension in the key’s authorized PBX.'];
$extensionPath='/pbx/{domain_uuid}/extension-';
$paths[$extensionPath.'forwarding/{number}']['get']['parameters'][]=['name'=>'profile','in'=>'query','required'=>false,'schema'=>['type'=>'string','maxLength'=>40]];
$route=['type'=>'object','required'=>['type'],'additionalProperties'=>false,'properties'=>[
    'type'=>['type'=>'string'],'number'=>['type'=>'string'],'external'=>['type'=>'string'],
]];
$routeOrDefault=['anyOf'=>[$route,['type'=>'null']]];
$bool=['type'=>'boolean'];
$setRequestBody($extensionPath.'forwarding/{number}',[
    'profile'=>['type'=>'string','maxLength'=>40],'timeout'=>['type'=>'integer','minimum'=>1,'maximum'=>600],
    'ring_mobile'=>$bool,'internal_after_hours'=>$bool,'auto_status'=>$bool,
    'routes'=>['type'=>'object','minProperties'=>1,'additionalProperties'=>['type'=>'object',
        'minProperties'=>1,'additionalProperties'=>false,'properties'=>['all'=>$route,'internal'=>$routeOrDefault,'outside'=>$routeOrDefault]]],
],[],['profile'=>'Available','timeout'=>25]);
$setRequestBody($extensionPath.'voicemail/{number}',[
    'enabled'=>$bool,'email_mode'=>['enum'=>['None','Notification','Attachment','AttachmentAndDelete']],
    'greeting_id'=>['type'=>'string','maxLength'=>10,'description'=>'Choose a greeting from the extension or use an empty string for the system greeting.'],
],[],['enabled'=>true,'email_mode'=>'Attachment']);
$setRequestBody($extensionPath.'recording/{number}',['mode'=>['enum'=>['off','external','all']]],['mode'],['mode'=>'external']);
$minutePath=$extensionPath.'minutes/{number}';
$minuteField=['type'=>['integer','null'],'minimum'=>0,'maximum'=>999999,
    'description'=>'Whole monthly minutes for this category. Zero blocks the category. Null removes this limit.'];
$combinedField=array_replace($minuteField,['description'=>'One monthly allowance for national and international calls. Set 500 for Voice 500. Zero blocks both categories. Null removes this limit.']);
$minuteFields=['national_minutes'=>$minuteField,'international_minutes'=>$minuteField,'combined_minutes'=>$combinedField];
// Zero is a finite cap. Explicit nulls are valid when replacing the current policy.
$minuteModes=[
    'if'=>['required'=>['combined_minutes'],'properties'=>['combined_minutes'=>['type'=>'integer']]],
    'then'=>['properties'=>['national_minutes'=>['type'=>'null'],'international_minutes'=>['type'=>'null']]],
];
$setRequestBody($minutePath,$minuteFields,[],['combined_minutes'=>500]);
$paths[$minutePath]['post']['requestBody']['content']['application/json']['schema']+=['minProperties'=>1]+$minuteModes;
$minuteRules=' Set combined_minutes to a whole number for one shared allowance, or set national_minutes and international_minutes separately. A numeric limit replaces the other mode. Never send numeric limits from both modes together, even zero. Null clears only the named limit. Omitted limits in the same mode stay unchanged. Positive limits require the user’s email address.';
$paths[$minutePath]['post']['description'].=$minuteRules.' Changes apply to new calls. Each allowance retains its own monthly usage when switching modes. The PBX emails the user once at 80%, 95% and 100% of each allowance per month.';
$paths[$minutePath]['get']['description'].=' Read combined_minutes, national_minutes, international_minutes, timezone, period_start and resets_on. For Voice 500 use usage.combined for used_seconds, remaining_seconds and in_use. When combined_minutes is numeric both categories draw from that balance. Otherwise use usage.national and usage.international. Both +27 and 0027 are national. Other + and 00 prefixes are international. Remaining outside calls are national. The answer month is measured in the PBX time zone.';
foreach (['/pbx/{domain_uuid}/users','/pbx/{domain_uuid}/users/{id}'] as $userPath)
    $paths[$userPath]['post']['description'].=$minuteRules.' For a targeted change use extension-minutes/{number}.';
$setRequestBody($extensionPath.'office-routing/{number}',[
    'enabled'=>$bool,'in_office'=>$routeOrDefault,'out_of_office'=>$routeOrDefault,
],[],['enabled'=>true,'out_of_office'=>['type'=>'VoiceMail','number'=>'1000']]);
$paths['/orders/{id}/approve']['post']['description'].=' Approve only after completing your billing process. Repeating approval is idempotent; this does not collect payment.';
$paths['/templates']['post']['description'].=' Default provider credentials are encrypted. Keep api_enabled omitted/false for provider-bearing templates; v1 public starter templates remain provider-free.';
$paths['/services']['post']['description'].=' request_uuid is the idempotency key. Retrieve /services after creation; managed domain registration/readiness remains in onboarding API v1. A trunk without required credentials stays disabled.';
$paths['/keys']['get']['description'].=' Each key record has an expires_at timestamp when a deadline applies, or null for a key without a time limit.';
$paths['/keys']['post']['description'].=' Tenant, PBX and lifetime are inherited from the calling key. Scopes must be a subset. Omit days for the parent’s lifetime, including unlimited lifetime. Parent revocation or rotation withdraws delegated descendants. The API can list, rotate or revoke the calling key and its descendants.';
$paths['/keys/{id}/rotate']['post']['description'].=' The replacement retains the previous key’s lifetime. The old secret and its delegated descendants are revoked immediately.';
foreach(['/tenants/{tenant_uuid}/backups/{id}/restore','/instance/backups/{id}/restore'] as $path)$paths[$path]['post']['description'].=' Requires successful verification within 30 minutes for the same archive and scope. HTTP acceptance is not completed restoration. Instance recovery revokes all machine API keys; recreate them after recovery.';
require __DIR__.'/account_openapi_schemas.php';
$spec['info']['description'].=' PBX routes require the configured service domain UUID, not the platform login or tenant workspace domain. A valid key for an empty workspace receives HTTP 409 pbx_not_configured; this is not a provider outage.';
$spec['components']['schemas']['PhoneQrInput']=['type'=>'object','required'=>['number'],'properties'=>['number'=>['type'=>'string','pattern'=>'^[0-9]{2,10}$','description'=>'The extension number/alias returned as id when creating the user, not its extension_uuid.']]];
$spec['components']['schemas']['PrivatePhoneSetup']=['type'=>'object','required'=>['payload','expires_at','enrollment_uuid'],'properties'=>['payload'=>['type'=>'string','description'=>'Private OpenWeb PBX setup JSON. Encode this exact string in the personal QR image. Never publish or log it.'],'expires_at'=>['type'=>['string','null'],'description'=>'Stable QR enrollment normally has no expiry.'],'enrollment_uuid'=>['type'=>'string','format'=>'uuid']]];
$qr=&$paths['/pbx/{domain_uuid}/actions/phone-qr']['post'];
$qr['description'].=' Send {"number":"1000"}. The response data.payload is the exact private JSON string to encode in a QR image; data.enrollment_uuid identifies the enrollment. Reading this action does not reset existing enrollment. Treat the response as credentials.';
$qr['requestBody']=['required'=>true,'content'=>['application/json'=>['schema'=>['$ref'=>'#/components/schemas/PhoneQrInput'],'example'=>['number'=>'1000']]]];
$qr['responses']['200']['content']['application/json']['schema']=['type'=>'object','required'=>['data','request_id'],'properties'=>['data'=>['$ref'=>'#/components/schemas/PrivatePhoneSetup'],'request_id'=>['type'=>'string']]];
unset($qr);
$paths['/pbx/{domain_uuid}/users']['post']['description'].=' Returns data.id as the extension number/alias, not an extension UUID. Re-read /users/{id} to verify extension_uuid and ownership. department and departments contain the stable department number from GET /departments (for example GRP0000), not its display name, array index or a UUID. Group membership is stored in each department members list. Set send_welcome:false when your integration delivers its own private welcome.';
$paths['/pbx/{domain_uuid}/users/{id}']['get']['description'].=' id is the extension number/alias returned by user creation, not extension_uuid.';
$paths['/pbx/{domain_uuid}/departments']['get']['description'].=' Returns an array of departments. Select the required display name, then use its stable number field for user assignment. Verify membership using members[].number. Array indexes and display names are not department identifiers.';
require __DIR__.'/api_2_2_openapi.php';
require __DIR__.'/api_2_5_openapi.php';
require __DIR__.'/api_2_6_openapi.php';
require __DIR__.'/api_2_7_openapi.php';
require __DIR__.'/api_2_8_openapi.php';
foreach($paths as $path=>&$methods)if(str_starts_with($path,'/pbx/'))foreach($methods as &$op)$op['responses']['409']['description']='Conflict, capacity reached, or pbx_not_configured: select a configured PBX service rather than an empty workspace.';
unset($methods,$op);
$spec['paths']=$paths;$json=json_encode($spec,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";$target=dirname(__DIR__).'/website/public/api-openapi-v2.json';file_put_contents($target,$json);echo 'Exported '.count($paths).' paths, '.count(pbx_reseller_api::OPERATIONS)." named operations.\n";
