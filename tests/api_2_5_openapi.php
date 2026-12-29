<?php
/** Per-extension settings and reports. All examples use fictitious data. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$schemas=&$spec['components']['schemas'];
$schemas['UserSave']['properties']=array_replace($schemas['UserSave']['properties'],$minuteFields);
$schemas['UserSave']+=$minuteModes;
$object=static fn(array $fields):array=>['type'=>'object','required'=>array_keys($fields),'properties'=>$fields];
$ref=static fn(string $name):array=>['$ref'=>'#/components/schemas/'.$name];
$success=static function(string $name,array $example) use ($object,$ref):array {
    return ['schema'=>$object(['data'=>$ref($name),'request_id'=>['type'=>'string']]),
        'example'=>['data'=>$example,'request_id'=>'example-request']];
};
$date=['type'=>'string','format'=>'date'];
$seconds=['type'=>'integer','minimum'=>0];
$optionalSeconds=['type'=>['integer','null'],'minimum'=>0];
$schemas['CallingMinuteBalance']=$object([
    'used_seconds'=>$seconds,
    'remaining_seconds'=>$optionalSeconds+['description'=>'Null when this allowance is unlimited or inactive. A separate numeric combined_minutes still limits both destinations.'],
    'in_use'=>['type'=>'boolean','description'=>'Whether the PBX currently has a reservation against this allowance.'],
]);
$schemas['ExtensionMinutes']=$object([
    'number'=>$number['schema'],'timezone'=>['type'=>'string'],'period_start'=>$date,'resets_on'=>$date,
]+$minuteFields+[
    'usage'=>$object(['national'=>$ref('CallingMinuteBalance'),'international'=>$ref('CallingMinuteBalance'),'combined'=>$ref('CallingMinuteBalance')]),
])+$minuteModes;
$sampleMinutes=['number'=>'1000','timezone'=>'Africa/Johannesburg','period_start'=>'2026-12-01','resets_on'=>'2027-01-01',
    'national_minutes'=>null,'international_minutes'=>null,'combined_minutes'=>500,'usage'=>[
        'national'=>['used_seconds'=>0,'remaining_seconds'=>null,'in_use'=>false],
        'international'=>['used_seconds'=>0,'remaining_seconds'=>null,'in_use'=>false],
        'combined'=>['used_seconds'=>7500,'remaining_seconds'=>22500,'in_use'=>false],
    ]];
foreach (['get','post'] as $method) {
    $paths[$minutePath][$method]['summary']=$method==='get'?'Read calling minutes and usage':'Change monthly calling minutes';
    $paths[$minutePath][$method]['responses']['200']['content']['application/json']=$success('ExtensionMinutes',$sampleMinutes);
}

$logPath=$extensionPath.'call-log/{number}';
$page=['type'=>'integer','minimum'=>0,'maximum'=>10000,'default'=>0];
$add($logPath,'GET','pbx:read','Read an extension’s Call Log',[$domain,$number,
    ['name'=>'page','in'=>'query','required'=>false,'schema'=>$page,'description'=>'Start at 0. Request the next page while more is true.']]);
$paths[$logPath]['get']['description'].=' Newest first, up to 100 entries. Includes caller ID, outcome, answer status and talk time. Unknown historical values can be null. A voicemail greeting does not count as a conversation.';
$optionalString=['type'=>['string','null']];
$schemas['ExtensionCall']=$object([
    'history_uuid'=>['type'=>'string','format'=>'uuid'],'owner_number'=>['type'=>'string'],
    'party_number'=>$optionalString,'party_name'=>$optionalString,'call_type'=>$optionalString,
    'start_time'=>$optionalString,'answer_time'=>$optionalString,'end_time'=>$optionalString,
    'end_status'=>['type'=>'string'],'answered'=>['type'=>['boolean','null']],
    'talk_seconds'=>$optionalSeconds+['description'=>'Conversation time in seconds, or null if unknown.'],
]);
$schemas['ExtensionCallLog']=$object(['number'=>$number['schema'],'page'=>$page,'more'=>['type'=>'boolean'],
    'rows'=>['type'=>'array','maxItems'=>100,'items'=>$ref('ExtensionCall')]]);
$paths[$logPath]['get']['responses']['200']['content']['application/json']=$success('ExtensionCallLog',[
    'number'=>'1000','page'=>0,'more'=>false,'rows'=>[[
        'history_uuid'=>'381eab30-ad00-41cd-83e5-630cbaa2b002','owner_number'=>'1000',
        'party_number'=>'1001','party_name'=>'Reception','call_type'=>'inbound',
        'start_time'=>'2026-12-02 09:00:00+02','answer_time'=>'2026-12-02T09:00:05+02:00','end_time'=>'2026-12-02 09:01:05+02',
        'end_status'=>'Answered','answered'=>true,'talk_seconds'=>60,
    ]],
]);
unset($schemas);
