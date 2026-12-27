<?php
/** User Setup Wizard. The receipt points to a separate, credential-scoped action. */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}

$wizard='/pbx/{domain_uuid}/user-wizard';
$add($wizard,'GET','pbx:read','Prepare the User Setup Wizard',[$domain]);
$add($wizard,'POST','pbx:write','Create a user with voicemail and an optional incoming DID',[$domain]);
$paths[$wizard]['get']['description'].=' Requires PBX administrator access. Read a suggested extension, department numbers, available verified 087 numbers and a fresh request_uuid. Reading choices does not reserve them. DID assignment is limited to the PBX that owns Porta Primary.';
$paths[$wizard]['post']['description'].=' Requires PBX administrator access. The selected or automatically allocated 087 number rings this extension through the shared inbound Porta Primary SIP trunk. Outgoing calls use the default outbound rules. Repeat the same request_uuid and inputs to recover the receipt while the original user is enabled and any assigned DID still points to that extension. Changed inputs with the same UUID are refused. The receipt contains no credentials. To obtain private phone setup, use credentials:read to POST the returned number to provisioning.qr_path, relative to /api/v2.';

$sampleWizardId='10000000-0000-4000-8000-000000000027';
$sampleWizardDid='+27870000001';
$setRequestBody($wizard,[
    'request_uuid'=>$uuidSchema+['description'=>'Use the UUID from GET for this creation and all retries.'],
    'name'=>['type'=>'string','minLength'=>1,'maxLength'=>120,'pattern'=>'\S'],
    'number'=>['type'=>'string','pattern'=>'^(?:[0-9]{2,10})?$','description'=>'Omit or leave blank for automatic extension allocation.'],
    'email'=>['type'=>'string','anyOf'=>[['const'=>''],$emailSchema],'description'=>'Required for voicemail email or a welcome email.'],
    'mobile'=>['type'=>'string','maxLength'=>32,'pattern'=>'^(?:\+?[0-9]{1,32})?$'],
    'department'=>['type'=>'string','description'=>'Use the department number returned by GET.'],
    'timeout'=>['type'=>'integer','minimum'=>1,'maximum'=>600,'default'=>20,'description'=>'Seconds to ring the extension. Defaults to 20.'],
    'voicemail_enabled'=>['type'=>'boolean','default'=>true,'description'=>'Voicemail is enabled by default.'],
    'voicemail_email'=>['type'=>'string','enum'=>['None','Notification','Attachment','AttachmentAndDelete'],'default'=>'None',
        'description'=>'Defaults to None. Other modes require voicemail and an email address. AttachmentAndDelete removes the PBX copy.'],
    'send_welcome'=>['type'=>'boolean','default'=>false,'description'=>'Send a welcome email. Off by default.'],
    'did_mode'=>['type'=>'string','enum'=>['none','auto','select'],'default'=>'none',
        'description'=>'Defaults to none. Use auto for the next available 087 number or select for a specific number.'],
    'preferred_did'=>['type'=>'string','pattern'=>'^(?:0|(?:\+|00)?27)87[0-9]{7}$',
        'description'=>'Supply a number from available_087 only when did_mode is select.'],
],['name','request_uuid'],[
    'name'=>'Sam Example','request_uuid'=>$sampleWizardId,'department'=>'GRP0000','email'=>'sam@example.com',
    'voicemail_email'=>'Notification','did_mode'=>'select','preferred_did'=>$sampleWizardDid,
]);
$paths[$wizard]['post']['requestBody']['content']['application/json']['schema']['allOf']=[
    ['if'=>['required'=>['did_mode'],'properties'=>['did_mode'=>['const'=>'select']]],
        'then'=>['required'=>['preferred_did']],'else'=>['not'=>['required'=>['preferred_did']]]],
    ['if'=>['required'=>['voicemail_email'],'properties'=>['voicemail_email'=>['not'=>['const'=>'None']]]],
        'then'=>['required'=>['email'],'properties'=>['email'=>$emailSchema,'voicemail_enabled'=>['const'=>true]]]],
    ['if'=>['required'=>['send_welcome'],'properties'=>['send_welcome'=>['const'=>true]]],
        'then'=>['required'=>['email'],'properties'=>['email'=>$emailSchema]]],
];

$resultSchema($wizard,'get',$object([
    'suggested_number'=>['type'=>'string'],
    'departments'=>['type'=>'array','items'=>$object(['number'=>['type'=>'string'],'name'=>['type'=>'string']])],
    'available_087'=>$choices087,'porta_available'=>['type'=>'boolean'],'request_uuid'=>$uuidSchema,
]));
$resultSchema($wizard,'post',$object([
    'number'=>$ext087,'extension_uuid'=>$uuidSchema,'did'=>['type'=>['string','null'],'pattern'=>$did087['pattern']],
    'request_uuid'=>$uuidSchema,'replayed'=>['type'=>'boolean'],
    'provisioning'=>$object([
        'steps'=>['type'=>'array','items'=>['type'=>'string']],
        'qr_path'=>['type'=>'string','description'=>'Relative API path for the separate POST phone-qr action. Requires credentials:read and the extension number.'],
    ])+['additionalProperties'=>false],
    'notice'=>['type'=>'string'],
])+['additionalProperties'=>false]);
$paths[$wizard]['get']['responses']['200']['content']['application/json']['example']=[
    'request_id'=>'example-wizard-options','data'=>[
        'suggested_number'=>'1000','departments'=>[['number'=>'GRP0000','name'=>'Sales']],
        'available_087'=>[$sampleWizardDid],'porta_available'=>true,'request_uuid'=>$sampleWizardId,
    ],
];
$paths[$wizard]['post']['responses']['200']['content']['application/json']['example']=[
    'request_id'=>'example-wizard-create','data'=>[
        'number'=>'1000','extension_uuid'=>'20000000-0000-4000-8000-000000000027','did'=>$sampleWizardDid,
        'request_uuid'=>$sampleWizardId,'replayed'=>false,'notice'=>'Saved.',
        'provisioning'=>[
            'steps'=>[
                'Install OpenWebPBX Free Phone on the user’s phone.',
                'In Admin, open Phone Provisioning for extension 1000, choose Connect Android App and select Show QR code.',
                'Choose Scan QR code in Free Phone, scan the private code and tap Connect. The server address is included.',
                'Check that the phone connects as 1000 and make a test call to the extension.',
            ],
            'qr_path'=>'/pbx/30000000-0000-4000-8000-000000000027/actions/phone-qr',
        ],
    ],
];
