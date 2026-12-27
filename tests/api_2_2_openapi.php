<?php
/** Version discovery, hosted registration, and feature contracts for the v2 API. */
$spec['x-changelog']=json_decode(file_get_contents(dirname(__DIR__).'/app/pbx_api_docs/changelog.json'),true,32,JSON_THROW_ON_ERROR);
$spec['components']['headers']['ApiVersion']=[
    'description'=>'Version of the API contract used by this response, independent of the server release.',
    'schema'=>['type'=>'string','example'=>pbx_api_version::VERSION],
];
$spec['x-response-headers']=[pbx_api_version::HEADER=>['$ref'=>'#/components/headers/ApiVersion']];
$commercialServers=array_slice($spec['servers'],0,2);
$commerceOperation=function(string $path,string $verb,string $summary,string $description,array $security=[],array $parameters=[])use(&$paths,$add,$commercialServers): void {
    $add($path,$verb,$security?'Registration bearer':'Public',$summary,$parameters);
    $operation=&$paths[$path][strtolower($verb)];
    $operation['description']=$description;
    $operation['security']=$security;
    $operation['servers']=$commercialServers;
    $errors=['405'=>'HTTP method is unavailable for this endpoint.'];
    if ($verb!=='GET') $errors+=['413'=>'Request exceeds the body limit.','415'=>'Send application/json.'];
    foreach ($errors as $status=>$message) $operation['responses'][$status]=[
        'description'=>$message,
        'content'=>['application/json'=>['schema'=>['$ref'=>'#/components/schemas/Error']]],
    ];
};
$resultSchema=function(string $path,string $method,array $data,int $status=200)use(&$paths): void {
    $paths[$path][$method]['responses'][(string)$status]['content']['application/json']['schema']=[
        'type'=>'object','required'=>['data','request_id'],'properties'=>['data'=>$data,'request_id'=>['type'=>'string']],
    ];
};
$localDateTime=['type'=>'string','pattern'=>'^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}$'];
$planCode=['type'=>'string','enum'=>['free','starter','pro','unlimited-10','unlimited-20','unlimited-50','unlimited-100']];
$uuidSchema=['type'=>'string','format'=>'uuid'];
$emailSchema=['type'=>'string','format'=>'email','maxLength'=>254];
$passwordSchema=['type'=>'string','minLength'=>12,'maxLength'=>72,'pattern'=>'^(?=.*[A-Za-z])(?=.*[0-9])[^\u0000-\u001F\u007F]+$',
    'writeOnly'=>true,'description'=>'Use 12 to 72 UTF-8 bytes with a letter and a number.'];
$spec['components']['securitySchemes']['registrationToken']=[
    'type'=>'http','scheme'=>'bearer','bearerFormat'=>'owhs_<secret>',
    'description'=>'A two-hour hosted registration token issued after email verification or sign-in. It grants registration status and checkout access for the verified account.',
];
$add('/version','GET','Public','Read the API and software versions');
$paths['/version']['get']['description']='Discover the current API contract without an API key. The server software version has its own release sequence.';
$paths['/version']['get']['security']=[];
$paths['/version']['get']['responses']['200']['headers'][pbx_api_version::HEADER]=['$ref'=>'#/components/headers/ApiVersion'];
$versionFields=['api_version'=>['type'=>'string'],'software_version'=>['type'=>'string'],'base_path'=>['type'=>'string'],
    'documentation'=>['type'=>'string'],'changelog'=>['type'=>'string']];
$resultSchema('/version','get',['type'=>'object','required'=>array_keys($versionFields),'properties'=>$versionFields]);

$paymentProvider=['type'=>'string','enum'=>['paypal','paymento']];
$paymentMode=['type'=>'string','enum'=>['hosted','card','saved']];
$dateOrNull=['type'=>['string','null'],'format'=>'date-time'];
$amount=['type'=>'integer','minimum'=>1,'maximum'=>100000000];
$paymentMethodFields=['id'=>$paymentProvider,'currency'=>['const'=>'USD'],'amount_cents'=>$amount];
$spec['components']['schemas']['HostedPaymentMethod']=['type'=>'object','required'=>array_keys($paymentMethodFields),
    'properties'=>$paymentMethodFields];
$paymentMethods=['type'=>'array','items'=>['$ref'=>'#/components/schemas/HostedPaymentMethod']];
$checkoutFields=['checkout_uuid'=>$uuidSchema,'provider'=>$paymentProvider,'mode'=>$paymentMode,'save_payment'=>['type'=>'boolean'],
    'currency'=>['const'=>'USD'],'amount_cents'=>$amount,'checkout_url'=>['type'=>['string','null'],'format'=>'uri'],
    'order_id'=>['type'=>['string','null'],'description'=>'Provider order reference for PayPal. Paymento returns null.'],
    'state'=>['type'=>'string','enum'=>['open','paid','reversed','expired']]];
$spec['components']['schemas']['HostedCheckout']=['type'=>'object','required'=>array_keys($checkoutFields),'properties'=>$checkoutFields];
$checkoutSchema=['$ref'=>'#/components/schemas/HostedCheckout'];
$savedPaymentFields=['kind'=>['type'=>'string','enum'=>['card','paypal']],
    'brand'=>['type'=>['string','null']],'last_digits'=>['type'=>['string','null'],'pattern'=>'^[0-9]{4}$']];
$paypalFields=['client_id'=>['type'=>['string','null'],'description'=>'Public identifier for the PayPal card SDK when available.'],
    'wallet_vault'=>['type'=>'boolean'],'sandbox'=>['type'=>'boolean'],'fraudnet_source'=>['type'=>['string','null']]];
$billingFields=['methods'=>$paymentMethods,'can_pay'=>['type'=>'boolean'],'paid_until'=>$dateOrNull,
    'saved_payment'=>['type'=>['object','null'],'required'=>array_keys($savedPaymentFields),'properties'=>$savedPaymentFields],
    'paypal'=>['type'=>['object','null'],'required'=>array_keys($paypalFields),'properties'=>$paypalFields],
    'pending'=>['anyOf'=>[$checkoutSchema,['type'=>'null']]]];
$spec['components']['schemas']['HostedBilling']=['type'=>'object','required'=>array_keys($billingFields),'properties'=>$billingFields];

$commerceOperation('/commerce/plans','GET','List hosted PBX subscription plans',
    'Get plan prices in South African rand, extension and DID allowances, and outgoing concurrency. Each configured payment method lists its own exact USD price. Registration requires available DID stock.');
$planFields=['code'=>$planCode,'name'=>['type'=>'string'],'currency'=>['const'=>'ZAR'],
    'monthly_price_cents'=>['type'=>'integer','minimum'=>0],'extensions'=>['type'=>'integer','minimum'=>1],
    'did_numbers'=>['type'=>'integer','minimum'=>1],'south_africa_minutes'=>['type'=>['integer','null'],'minimum'=>0],
    'unlimited_south_africa_minutes'=>['type'=>'boolean'],'outbound_concurrent'=>['type'=>'integer','minimum'=>1],
    'billing_period_days'=>['type'=>['integer','null']],'minutes_are_signup_credit'=>['type'=>'boolean'],
    'features'=>['const'=>'all'],'template'=>['const'=>'Default PBX'],'available'=>['type'=>'boolean'],
    'payment_methods'=>$paymentMethods];
$planList=['type'=>'array','items'=>['type'=>'object','required'=>array_keys($planFields),'properties'=>$planFields]];
$resultSchema('/commerce/plans','get',['type'=>'object','required'=>['plans'],'properties'=>['plans'=>$planList]]);
$commerceOperation('/registrations','POST','Start a hosted PBX registration',
    'Accept the terms and request a verification email. A neutral accepted response protects existing accounts and does not confirm that a message was sent or a PBX was created.');
$setRequestBody('/registrations',[
    'tenant_name'=>['type'=>'string','minLength'=>1,'maxLength'=>120],'slug'=>['type'=>'string','pattern'=>'^[A-Za-z0-9][A-Za-z0-9-]{1,38}[A-Za-z0-9]$'],
    'email'=>$emailSchema,'password'=>$passwordSchema,'accept_terms'=>['const'=>true],'plan'=>$planCode,
],['tenant_name','slug','email','password','accept_terms','plan'],[
    'tenant_name'=>'Example Company','slug'=>'example-company','email'=>'admin@example.com','password'=>'example-long-password-1','accept_terms'=>true,'plan'=>'free',
]);
$paths['/registrations']['post']['responses']['200']['description']='Request accepted for email verification.';
$resultSchema('/registrations','post',['type'=>'object','required'=>['status','message'],'properties'=>[
    'status'=>['const'=>'verification_required'],'message'=>['type'=>'string'],
]]);
$commerceOperation('/registrations/confirm','POST','Confirm a hosted PBX registration',
    'Submit the one-time token from the verification email and the original password. The response grants access to the verified registration. Free signup proceeds once an eligible carrier and number are available.');
$setRequestBody('/registrations/confirm',[
    'token'=>['type'=>'string','pattern'=>'^[a-f0-9]{64}$','writeOnly'=>true],'password'=>$passwordSchema,
],['token','password'],['token'=>str_repeat('1',64),'password'=>'example-long-password-1']);
$commerceOperation('/registrations/session','POST','Sign in to an existing hosted registration',
    'Authenticate with the verified registration email and password to get a fresh registration bearer for status or checkout. PBX management uses a separate API key.');
$setRequestBody('/registrations/session',['email'=>$emailSchema,'password'=>$passwordSchema],['email','password'],[
    'email'=>'admin@example.com','password'=>'example-long-password-1',
]);
$tenantFields=['tenant_uuid'=>$uuidSchema,'tenant_name'=>['type'=>'string'],'slug'=>['type'=>'string'],'email'=>$emailSchema,
    'service_limit'=>['type'=>'integer'],'service_count'=>['type'=>'integer']];
$sessionFields=['tenant'=>['type'=>'object','required'=>array_keys($tenantFields),'properties'=>$tenantFields],
    'access_token'=>['type'=>'string','pattern'=>'^owhs_[a-f0-9]{64}$'],'token_type'=>['const'=>'Bearer'],
    'expires_at'=>['type'=>'string','format'=>'date-time'],'token'=>['type'=>'object']];
$registrationSecurity=[['registrationToken'=>[]]];
$commerceOperation('/registrations/{tenant_uuid}','GET','Read the registration and PBX provisioning status',
    'Use the verified registration bearer with its own tenant UUID. The response reports payment and service provisioning progress and provides the admin URL and allocated numbers when ready.',
    $registrationSecurity,[$tenant]);
$statusFields=['tenant_uuid'=>$uuidSchema,'plan'=>$planCode,
    'payment_status'=>['enum'=>['awaiting_inventory','awaiting_payment','ready','active','suspended','expired']],
    'service_uuid'=>['type'=>['string','null'],'format'=>'uuid'],'domain_uuid'=>['type'=>['string','null'],'format'=>'uuid'],
    'admin_url'=>['type'=>['string','null'],'format'=>'uri'],'dids'=>['type'=>'array','items'=>['type'=>'string']],
    'billing'=>['$ref'=>'#/components/schemas/HostedBilling']];
$registrationStatus=['type'=>'object','required'=>array_keys($statusFields),'properties'=>$statusFields];
$usageFields=[
    'remaining_seconds'=>['type'=>['integer','null'],'minimum'=>0],
    'used_seconds'=>['type'=>'integer','minimum'=>0],
    'outbound_in_use'=>['type'=>'integer','minimum'=>0],
    'outbound_concurrent'=>['type'=>'integer','minimum'=>1,'maximum'=>4],
];
$registrationStatus['properties']['usage']=['type'=>'object','required'=>array_keys($usageFields),'properties'=>$usageFields];
$resultSchema('/registrations/{tenant_uuid}','get',$registrationStatus);
$sessionFields['registration']=$registrationStatus;
foreach(['/registrations/confirm','/registrations/session'] as $path){
    $resultSchema($path,'post',['type'=>'object','required'=>array_keys($sessionFields),'properties'=>$sessionFields]);
}
$checkoutPath='/registrations/{tenant_uuid}/checkout';
$commerceOperation($checkoutPath,'POST','Start a hosted plan payment or prepaid top-up',
    'Choose an available PayPal or Paymento offer from billing.methods and display its exact USD price. The default is hosted PayPal. Each verified payment buys one billing period. Use the same request UUID and fields when retrying a checkout. A pending or ambiguous checkout can require provider reconciliation.',
    $registrationSecurity,[$tenant]);
$checkoutInput=[
    'provider'=>$paymentProvider+['default'=>'paypal'],
    'mode'=>$paymentMode+['default'=>'hosted','description'=>'Use hosted for a provider payment page, card for PayPal Card Fields, or saved for a one-click PayPal top-up.'],
    'save_payment'=>['type'=>'boolean','default'=>false,'description'=>'Explicit opt-in for an eligible PayPal wallet or card.'],
    'request_uuid'=>$uuidSchema+['description'=>'Unique request UUID. Required with saved mode.'],
    'client_metadata_id'=>['type'=>'string','pattern'=>'^[a-f0-9]{32}$','description'=>'PayPal FraudNet reference for a saved wallet top-up.'],
];
$setRequestBody($checkoutPath,$checkoutInput,[],['provider'=>'paymento','mode'=>'hosted','request_uuid'=>$exampleOrder]);
$checkoutInputSchema=&$paths[$checkoutPath]['post']['requestBody']['content']['application/json']['schema'];
$checkoutInputSchema['additionalProperties']=false;
$checkoutInputSchema['allOf']=[
    ['if'=>['required'=>['provider'],'properties'=>['provider'=>['const'=>'paymento']]],
        'then'=>['properties'=>['mode'=>['const'=>'hosted'],'save_payment'=>['const'=>false]]]],
    ['if'=>['required'=>['mode'],'properties'=>['mode'=>['const'=>'saved']]],
        'then'=>['required'=>['request_uuid'],'properties'=>['save_payment'=>['const'=>false]]]],
    ['if'=>['required'=>['client_metadata_id']],'then'=>['required'=>['mode'],'properties'=>['mode'=>['const'=>'saved']]]],
];
unset($checkoutInputSchema);
$resultSchema($checkoutPath,'post',$checkoutSchema);

$completePath=$checkoutPath.'/complete';
$commerceOperation($completePath,'POST','Complete an approved PayPal checkout or read checkout state',
    'Send the saved checkout UUID after approval or card submission. The server verifies and captures the matching PayPal order. Paymento status changes are applied after the signed callback and server verification. Read the registration to follow billing and service provisioning.',
    $registrationSecurity,[$tenant]);
$setRequestBody($completePath,['checkout_uuid'=>$uuidSchema],['checkout_uuid'],['checkout_uuid'=>$exampleOrder]);
$paths[$completePath]['post']['requestBody']['content']['application/json']['schema']['additionalProperties']=false;
$resultSchema($completePath,'post',$checkoutSchema);

$removePath='/registrations/{tenant_uuid}/payment-method/remove';
$commerceOperation($removePath,'POST','Remove the saved PayPal payment method',
    'Send an empty JSON object. The server removes the verified account’s saved PayPal method. Finish a checkout using this payment method before removing it.',
    $registrationSecurity,[$tenant]);
$paths[$removePath]['post']['requestBody']=['required'=>true,'content'=>['application/json'=>[
    'schema'=>['type'=>'object','maxProperties'=>0],'example'=>new stdClass,
]]];
$resultSchema($removePath,'post',['type'=>'object','required'=>['removed'],'properties'=>['removed'=>['const'=>true]]]);

$webhookResponse=['type'=>'object','required'=>['received'],'properties'=>['received'=>['const'=>true]]];
$providerHeaders=static fn(array $fields):array=>array_map(static fn(string $name):array=>[
    'name'=>$name,'in'=>'header','required'=>true,'schema'=>['type'=>'string'],
],$fields);
$paypalPath='/commerce/paypal/webhook';
$commerceOperation($paypalPath,'POST','Receive signed PayPal events',
    'PayPal calls this endpoint using its configured webhook and transmission signature. An accepted response records the event for reconciliation against the registered checkout.',[],
    $providerHeaders(['PayPal-Auth-Algo','PayPal-Cert-Url','PayPal-Transmission-Id','PayPal-Transmission-Sig','PayPal-Transmission-Time']));
$paths[$paypalPath]['post']['x-required-scope']='Signed PayPal webhook';
$paths[$paypalPath]['post']['responses']['401']['description']='The PayPal webhook signature is invalid.';
$setRequestBody($paypalPath,['id'=>['type'=>'string'],'event_type'=>['type'=>'string'],'resource'=>['type'=>'object']],
    ['id','event_type','resource'],['id'=>'WH-example','event_type'=>'PAYMENT.CAPTURE.COMPLETED','resource'=>new stdClass]);
$paths[$paypalPath]['post']['requestBody']['content']['application/json']['schema']['additionalProperties']=true;
$resultSchema($paypalPath,'post',$webhookResponse);

$paymentoPath='/commerce/paymento/webhook';
$paymentoInput=['type'=>'object','required'=>['Token','PaymentId','OrderId','OrderStatus'],'properties'=>[
    'Token'=>['type'=>'string','minLength'=>16,'maxLength'=>128],
    'PaymentId'=>['type'=>['string','integer']],
    'OrderId'=>$uuidSchema,
    'OrderStatus'=>['type'=>'integer','enum'=>[0,1,2,3,4,5,7,8,9,10]],
    'AdditionalData'=>['type'=>'array','items'=>['type'=>'object']],
]];
foreach (['POST','PUT'] as $method) {
    $commerceOperation($paymentoPath,$method,'Receive signed Paymento payment notifications',
        'Paymento signs the unmodified request body with HMAC SHA-256. An accepted response stores the notification. The server verifies the exact invoice, price and confirmed settlement before crediting service.',[],
        $providerHeaders(['X-HMAC-SHA256-Signature']));
    $operation=&$paths[$paymentoPath][strtolower($method)];
    $operation['x-required-scope']='Signed Paymento IPN';
    $operation['responses']['401']['description']='The Paymento callback signature is invalid.';
    $operation['requestBody']=['required'=>true,'content'=>['application/json'=>['schema'=>$paymentoInput]]];
    unset($operation);
    $resultSchema($paymentoPath,strtolower($method),$webhookResponse);
}

$scheduledRoute=['type'=>'object','additionalProperties'=>false,'required'=>['start_at','end_at','destination'],'properties'=>[
    'start_at'=>$localDateTime,'end_at'=>$localDateTime,
    'destination'=>['type'=>'string','pattern'=>'^((Extension|VoiceMail|Queue|RingGroup|IVR|RoutePoint):[0-9]{2,10}|External:|None:)$'],
    'external'=>['type'=>'string','pattern'=>'^(\+?[0-9]{1,32})?$'],
],'if'=>['properties'=>['destination'=>['const'=>'External:']]],'then'=>[
    'required'=>['external'],'properties'=>['external'=>['type'=>'string','pattern'=>'^\+?[0-9]{1,32}$']],
]];
$didFields=[
    'revision'=>['type'=>'string','pattern'=>'^[a-f0-9]{64}$','description'=>'Read the current revision from the DID editor before saving.'],
    'trunk_id'=>['type'=>'string','maxLength'=>40],'number'=>['type'=>'string','maxLength'=>60],
    'name'=>['type'=>'string','maxLength'=>100],'number_country'=>['enum'=>['','27','exact']],
    'destination'=>['type'=>'string','maxLength'=>50,'description'=>'A destination from the editor, such as Extension:1000, External:, or a CallMeBack choice for this DID.'],
    'external'=>['type'=>'string'],'hours_mode'=>['enum'=>['always','office']],'office_department'=>['type'=>'string'],
    'outside'=>['type'=>'string'],'outside_external'=>['type'=>'string'],'holiday'=>['type'=>'string'],'holiday_external'=>['type'=>'string'],
    'use_holiday'=>['const'=>'1','description'=>'Include when sending a holiday destination that should be active.'],
    'confirm_callback'=>['const'=>'1','description'=>'Confirm enabling Call Me Back on this number when requested by the editor.'],
    'enabled'=>['const'=>'1','description'=>'Include to accept calls. Omit to keep the incoming number switched off.'],
    'record_all_calls'=>['type'=>'boolean','description'=>'Override extension recording settings for calls to this destination on Debian. Omit to retain the current policy.'],
    'scheduled_routes'=>['type'=>'array','maxItems'=>20,'items'=>$scheduledRoute,
        'description'=>'Non-overlapping windows in the PBX schedule_timezone. Starts are inclusive and ends exclusive. Omit to retain, or send [] to clear. Active Call Me Back takes priority, then the active window, followed by the normal office or holiday route.'],
];
$didExample=['revision'=>str_repeat('a',64),'number'=>'0215550100','trunk_id'=>'provider-a','destination'=>'Extension:1000','enabled'=>'1',
    'record_all_calls'=>true,'scheduled_routes'=>[['start_at'=>'2027-01-05T09:00','end_at'=>'2027-01-05T17:00','destination'=>'External:','external'=>'+27215550110']]];
foreach(['/pbx/{domain_uuid}/dids'=>'DidCreate','/pbx/{domain_uuid}/dids/{id}'=>'DidSave'] as $didPath=>$schema){
    $required=$schema==='DidCreate'?['revision','destination','number','trunk_id']:['revision','destination'];
    $spec['components']['schemas'][$schema]=['type'=>'object','properties'=>$didFields,'required'=>$required];
    $paths[$didPath]['post']['requestBody']['content']['application/json']=[
        'schema'=>['$ref'=>'#/components/schemas/'.$schema],'example'=>$didExample,
    ];
    if($schema==='DidSave')$paths[$didPath]['post']['description'].=' Get the current revision from the DID editor and include the telephone number for an individual DID.';
    $paths[$didPath]['post']['description'].=' If the DID changed since the editor was read, a 409 stale_did response requires a fresh revision.';
    $paths[$didPath]['get']['description'].=' Returns scheduled_routes in editor format alongside schedule_timezone and record_all_calls.';
}
$setRequestBody($actions.'did-editor',[
    'id'=>['type'=>'string','description'=>'Existing DID rule UUID, or new when preparing to add a number.'],
    'trunk'=>['type'=>'string','description'=>'Optional provider ID for a new DID.'],
],[],['id'=>'new']);
$paths[$actions.'did-editor']['post']['description'].=' Returns the current revision, scheduled_routes, schedule_destinations and schedule_timezone. Times use YYYY-MM-DDTHH:MM without a UTC offset.';

$add('/pbx/{domain_uuid}/vc-recording-audio/{id}','GET','pbx:read','Download an authorised VC recording',[$domain,$id]);
$paths['/pbx/{domain_uuid}/vc-recording-audio/{id}']['get']['description'].=' Requires current PBX administrator authority. Use the recording UUID returned by the VC Recordings list.';
$paths['/pbx/{domain_uuid}/vc-recording-audio/{id}']['get']['responses']['200']['content']=['audio/wav'=>['schema'=>['type'=>'string','format'=>'binary']]];
$paths[$actions.'vc-recordings']['get']['description'].=' Returns up to 25 recordings per page. Requires current PBX administrator authority. Page numbering starts at zero.';
$paths[$actions.'vc-recordings']['get']['parameters']=[$domain,['name'=>'page','in'=>'query','required'=>false,'schema'=>['type'=>'integer','minimum'=>0,'maximum'=>10000,'default'=>0]]];
$paths[$actions.'vc-recording-settings']['get']['parameters']=[$domain];
$setRequestBody($actions.'vc-recording-settings-save',['email'=>['anyOf'=>[$emailSchema,['const'=>'']],'description'=>'Set the recipient or pass an empty string to turn off future notifications.']],['email'],['email'=>'recordings@example.com']);
$paths[$actions.'system-health']['get']['parameters']=[$domain];
$paths[$actions.'system-health']['get']['description'].=' Available on Debian. Service-level information is limited to the selected PBX. Host-wide diagnostics require an instance key with system:manage.';

$paths[$actions.'hotel-phone-settings']['get']['parameters']=[$domain];
$hotelCode=['type'=>'string','pattern'=>'^(\*88[0-9]{3})?$','description'=>'Use *88 and three digits, or leave blank to switch this menu off.'];
$setRequestBody($actions.'hotel-phone-settings-save',[
    'wake_code'=>$hotelCode,'housekeeping_code'=>$hotelCode,
    'housekeeping_phones'=>['type'=>'array','maxItems'=>250,'items'=>$uuidSchema,'description'=>'Use authorised phone UUIDs from hotel-phone-settings.'],
],['wake_code','housekeeping_code','housekeeping_phones'],[
    'wake_code'=>'*88123','housekeeping_code'=>'*88124','housekeeping_phones'=>[$exampleOrder],
]);
$paths[$actions.'hotel-minibar']['get']['parameters']=[$domain];
$itemCode=['type'=>'string','pattern'=>'^[A-Z0-9][A-Z0-9_-]{0,31}$'];
$setRequestBody($actions.'hotel-minibar-item',['item_code'=>$itemCode,'item_name'=>['type'=>'string','minLength'=>1,'maxLength'=>80],'enabled'=>$bool],
    ['item_code','item_name','enabled'],['item_code'=>'WATER','item_name'=>'Mineral water','enabled'=>true]);
$folioFields=['room_number'=>['type'=>'string','pattern'=>'^[0-9]{1,10}$'],'stay_uuid'=>$uuidSchema,
    'folio_reference'=>['type'=>'string','pattern'=>'^[A-Za-z0-9][A-Za-z0-9._:-]{0,95}$']];
$folioExample=['room_number'=>'701','stay_uuid'=>$exampleOrder,'folio_reference'=>'HOTEL:2027-01-05'];
$setRequestBody($actions.'hotel-minibar-folio',$folioFields,array_keys($folioFields),$folioExample);
$chargeFields=$folioFields+['event_uuid'=>$uuidSchema,'item_code'=>$itemCode,'quantity'=>['type'=>'integer','minimum'=>1,'maximum'=>99]];
$setRequestBody($actions.'hotel-minibar-charge',$chargeFields,array_keys($chargeFields),$folioExample+[
    'event_uuid'=>'22222222-2222-4222-8222-222222222222','item_code'=>'WATER','quantity'=>1,
]);
$paths[$actions.'hotel-minibar-charge']['post']['description'].=' Keep event_uuid and the same request fields when retrying an existing charge.';
$hotelActions=['add_room','remove_room','check_in','check_out','update_guest','move_room','room_settings','housekeeping_status','wakeup'];
$hotelRoomNumber=['type'=>'string','pattern'=>'^[0-9]{1,10}$'];
$hotelRevision=['type'=>'string','pattern'=>'^[a-f0-9]{64}$'];
$hotelFields=[
    'action'=>['enum'=>$hotelActions],'number'=>$hotelRoomNumber,'room_revision'=>$hotelRevision,
    'room_name'=>['type'=>'string'],'guest_name'=>['type'=>'string'],'destination_number'=>$hotelRoomNumber,
    'destination_revision'=>$hotelRevision,'room_status'=>['enum'=>['clean','dirty','inspected','maintenance']],
    'do_not_disturb'=>$bool,'wake_at'=>$localDateTime,'timezone'=>['type'=>'string','example'=>'Africa/Johannesburg'],
];
$hotelExample=['action'=>'housekeeping_status','number'=>'701','room_revision'=>str_repeat('a',64),'room_status'=>'clean'];
$setRequestBody($actions.'hotel-action',$hotelFields,['action','number'],$hotelExample);
$staffHotelFields=$hotelFields+['confirm_checkout'=>$bool,'confirm_move'=>$bool];
$staffHotelFields['action']['enum']=array_values(array_diff($hotelActions,['add_room','remove_room']));
$setRequestBody('/staff/hotel/room-action',$staffHotelFields,['action','number','room_revision'],$hotelExample);
$paths['/staff/hotel/room-action']['post']['description'].=' Requires the current room revision. Set confirm_checkout:true or confirm_move:true to confirm the corresponding action and clear the previous room voicemail. Moving also requires the destination number and its current revision.';
$setRequestBody('/staff/hotel/wakeup-action',['id'=>$uuidSchema,'action'=>['enum'=>['cancel','retry']],'revision'=>$hotelRevision],
    ['id','action','revision'],['id'=>$exampleOrder,'action'=>'cancel','revision'=>str_repeat('b',64)]);
$setRequestBody('/staff/hotel/minibar/folio',$folioFields,array_keys($folioFields),$folioExample);
$setRequestBody('/staff/hotel/minibar/charge',$chargeFields,array_keys($chargeFields),$folioExample+[
    'event_uuid'=>'22222222-2222-4222-8222-222222222222','item_code'=>'WATER','quantity'=>1,
]);
$paths['/staff/hotel/minibar/charge']['post']['description'].=' Keep event_uuid and the same request fields when retrying an existing charge.';
$setRequestBody($actions.'job-action',[
    'id'=>$uuidSchema,'action'=>['enum'=>['cancel','retry']],'kind'=>['enum'=>['callback','wakeup']],
    'revision'=>['type'=>'string','description'=>'Optional current revision returned by the jobs list to reject a stale command.'],
],['id','action'],['id'=>$exampleOrder,'kind'=>'wakeup','action'=>'cancel']);

