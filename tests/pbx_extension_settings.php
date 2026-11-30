<?php
/** Run against an isolated PostgreSQL database. Temporary tables hold synthetic PBXs only. */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$dsn=getenv('OPENWEBPBX_TEST_PG_DSN');
if(!$dsn||!str_starts_with($dsn,'pgsql:'))throw new RuntimeException('Set OPENWEBPBX_TEST_PG_DSN to the isolated PostgreSQL connection.');
require dirname(__DIR__).'/resources/functions.php';
spl_autoload_register(static function(string $name): void {
    $file=dirname(__DIR__).'/resources/classes/'.$name.'.php';
    if(is_file($file))require_once $file;
});
$db=new PDO($dsn,getenv('PGUSER')?:null,getenv('PGPASSWORD')?:null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$database=new stdClass;
$db->exec("
    create temp table v_pbx_restore(domain_uuid uuid primary key, config jsonb not null);
    create temp table v_extensions(extension_uuid uuid not null, domain_uuid uuid not null, call_timeout integer, password text);
    create temp table v_voicemails(voicemail_uuid uuid not null, domain_uuid uuid not null, voicemail_enabled boolean,
        greeting_id integer, voicemail_mail_to text, voicemail_file text, voicemail_local_after_email boolean);
    create temp table v_voicemail_greetings(domain_uuid uuid not null, voicemail_id text not null, greeting_id integer, greeting_name text);
");
$q=static function(string $sql,array $parameters=[])use($db): PDOStatement {
    $stmt=$db->prepare($sql);$stmt->execute($parameters);return $stmt;
};
$checks=0;
$ok=static function(bool $result,string $message)use(&$checks): void {
    if(!$result)throw new RuntimeException($message);
    $checks++;
};
$reject=static function(callable $action,string $message)use($ok): void {
    try{$action();}catch(InvalidArgumentException|OutOfBoundsException){$ok(true,$message);return;}
    $ok(false,$message);
};
$own=uuid();$foreign=uuid();$extension=uuid();$mailbox=uuid();
$end=['type'=>'None','number'=>'','external'=>''];
$voicemail=['type'=>'VoiceMail','number'=>'1000','external'=>''];
$namedExtension=['type'=>'Extension','number'=>'1001','external'=>''];
$config=['realm'=>'local.invalid','users'=>[
    '1000'=>[
        'number'=>'1000','name'=>'Local extension','email'=>'example@local.invalid','enabled'=>true,
        'auth_id'=>'fixture-identity','extension_uuid'=>$extension,'voicemail_uuid'=>$mailbox,
        'voicemail_enabled'=>true,'voicemail_email'=>'Attachment','greeting_id'=>'1',
        'record_calls'=>true,'record_external_only'=>false,'profile'=>'Available','auto_status'=>'4',
        'mobile_temporary'=>['target'=>'Available','expires'=>1795980000],
        'profiles'=>[
            'Available'=>['timeout'=>30,'ring_mobile'=>true,'available'=>[
                'NoAnswer'=>['all'=>$voicemail,'internal'=>$namedExtension,'internal_inactive'=>false],
                'Busy'=>['all'=>$voicemail,'internal'=>$end,'internal_inactive'=>true],
            ],'away'=>[]],
            'Away'=>['timeout'=>20,'available'=>[],'away'=>[
                'Internal'=>['all'=>$end,'outside'=>$voicemail,'outside_inactive'=>false],
                'External'=>['all'=>$voicemail,'outside'=>$end,'outside_inactive'=>true],
            ]],
        ],
    ],
    '1001'=>['number'=>'1001','name'=>'Local destination','enabled'=>true,'voicemail_enabled'=>false],
    '1002'=>['number'=>'1002','name'=>'Unassigned extension','enabled'=>true,'voicemail_enabled'=>true],
], 'departments'=>[['number'=>'700','members'=>[['number'=>'1000','primary'=>true]]]],
    'queues'=>[['number'=>'800','name'=>'Service queue']],
    'ring_groups'=>[['number'=>'801','name'=>'Service ring group']],
    'receptionists'=>[['number'=>'802','name'=>'Service menu']],'scripts'=>[]];
$foreignConfig=$config;
$foreignConfig['users']['1000']['name']='Foreign extension';
$foreignConfig['users']['2000']=['number'=>'2000','name'=>'Foreign destination','enabled'=>true,'voicemail_enabled'=>true];
foreach([$own=>$config,$foreign=>$foreignConfig] as $domain=>$data){
    $q('insert into v_pbx_restore values(?,?::jsonb)',[$domain,json_encode($data,JSON_THROW_ON_ERROR)]);
    $q("insert into v_extensions values(?,?,30,'original fixture password')",[$extension,$domain]);
    $q("insert into v_voicemails values(?,?,true,1,'existing@local.invalid','attach',true)",[$mailbox,$domain]);
    $q("insert into v_voicemail_greetings values(?,'1000',1,'Original customer greeting')",[$domain]);
}
$q("insert into v_voicemail_greetings values(?,'1000',2,'Foreign greeting')",[$foreign]);
$q("insert into v_voicemail_greetings values(?,'1001',2,'Other extension greeting')",[$own]);
$_SESSION=['authorized'=>true,'user_uuid'=>uuid(),'domain_uuid'=>$own,'domain_name'=>'local.invalid','permissions'=>[]];
$admin=new class($db) extends pbx_admin {
    public int $refreshes=0;
    protected function changed(?string $trunk=null,?string $queue=null): void {$this->refreshes++;}
};
$read=static fn(string $kind,array $in=[])=>$admin->extensionSettings($kind,'1000',$in,false);
$write=static fn(string $kind,array $in)=>$admin->extensionSettings($kind,'1000',$in,true);
$snapshot=$admin->config();
$foreignBefore=$q('select config from v_pbx_restore where domain_uuid=?',[$foreign])->fetchColumn();
$destinations=$admin->routingDestinations();
$ok(isset($destinations['Queue:800'],$destinations['RingGroup:801'],$destinations['IVR:802'])&&!isset($destinations['Extension:2000'],$destinations['VoiceMail:1001']),'List only local valid targets.');
$ok($read('forwarding')['routes']['NoAnswer']['internal']===$namedExtension,'Read saved internal exception.');
$ok($read('forwarding',['profile'=>'Away'])['route_kind']==='away','Read a selected inactive forwarding profile.');
$ok($admin->config()===$snapshot&&$admin->refreshes===0,'Reads leave the runtime unchanged.');

$changed=$write('forwarding',['timeout'=>45,'internal_after_hours'=>true,'auto_status'=>true,'routes'=>['NoAnswer'=>['all'=>['type'=>'Queue','number'=>'800'],'internal'=>null]]]);
$user=$admin->config()['users']['1000'];
$ok($changed['routes']['NoAnswer']['all']['type']==='Queue'&&$changed['routes']['NoAnswer']['internal']===null,'Save ring timeout and remove only the specified exception.');
$ok($user['profiles']['Available']['available']['NoAnswer']['internal']===$snapshot['users']['1000']['profiles']['Available']['available']['NoAnswer']['internal'],'Keep the old exception available for future use while inactive.');
$ok($user['profiles']['Available']['available']['Busy']===$snapshot['users']['1000']['profiles']['Available']['available']['Busy'],'Keep the omitted busy route.');
$ok($user['auto_status']==='5'&&$user['record_calls']&&$user['voicemail_enabled']&&$user['enabled']&&$user['profiles']['Available']['ring_mobile'],'Keep user flags and preserve unrelated settings.');
$ok($user['mobile_temporary']===$snapshot['users']['1000']['mobile_temporary'],'Keep the active temporary availability setting.');
$ok((int)$q('select call_timeout from v_extensions where domain_uuid=?',[$own])->fetchColumn()===45,'Synchronize active timeout to the native extension.');
$write('forwarding',['profile'=>'Away','routes'=>['External'=>['outside'=>['type'=>'External','external'=>'+27110000000']]]]);
$ok($read('forwarding',['profile'=>'Away'])['routes']['External']['outside']['external']==='+27110000000'&&$read('forwarding')['active_profile']==='Available','Change an inactive profile without activating it.');

$ok($write('office-routing',['enabled'=>true,'in_office'=>null,'out_of_office'=>$voicemail])['department']==='700','Use the primary company group.');
$office=$write('office-routing',['enabled'=>false]);
$ok(!$office['enabled']&&$office['out_of_office']['number']==='1000'&&$office['in_office']===null,'Turning off office routing preserves both choices.');
$reject(fn()=>$admin->extensionSettings('office-routing','1002',['enabled'=>true],true),'Reject office routing for an extension with no company group.');

$ok($write('recording',['mode'=>'external'])['mode']==='external','Select external calls only.');
$ok($admin->config()['users']['1000']['record_external_only']===true,'Set the rule consumed by the calling engine.');
$write('recording',['mode'=>'off']);
$ok($read('recording')['mode']==='off','Turn recording off.');

$mail=$write('voicemail',['email_mode'=>'AttachmentAndDelete']);
$native=$q('select * from v_voicemails where domain_uuid=?',[$own])->fetch(PDO::FETCH_ASSOC);
$ok($mail['email_address']==='existing@local.invalid'&&$mail['greeting_id']==='1','Preserve the current authorized recipient and customer greeting.');
$ok($native['voicemail_file']==='attach'&&$native['voicemail_local_after_email']===false,'Synchronize attachment and post-delivery retention policy.');
$before=$admin->config();
$reject(fn()=>$write('voicemail',['enabled'=>false,'greeting_id'=>'2']),'Reject a greeting from another extension or PBX.');
$ok($q('select voicemail_enabled from v_voicemails where domain_uuid=?',[$own])->fetchColumn()===true&&$admin->config()===$before,'Roll back the earlier native mailbox change when validation fails.');
$write('voicemail',['enabled'=>false]);
$ok($q('select voicemail_enabled from v_voicemails where domain_uuid=?',[$own])->fetchColumn()===false&&$read('voicemail')['greeting_id']==='1','Disabling a mailbox keeps its greeting.');
$write('voicemail',['enabled'=>true,'email_mode'=>'None','greeting_id'=>'']);
$ok($q('select count(*) from v_voicemail_greetings where domain_uuid=?',[$own])->fetchColumn()===2&&$read('voicemail')['email_address']==='','Selecting the default does not delete recordings or retain a mail destination.');

$before=$admin->config();
$reject(fn()=>$write('forwarding',['timeout'=>50,'routes'=>['Busy'=>['all'=>['type'=>'Extension','number'=>'2000']]]]),'Refuse a foreign PBX destination.');
$reject(fn()=>$write('forwarding',['routes'=>['Busy'=>['all'=>['type'=>'Extension','number'=>'1000']]]]),'Refuse a direct forwarding loop.');
$reject(fn()=>$write('voicemail',['enabled'=>'false']),'Require a JSON boolean.');
$reject(fn()=>$write('recording',['mode'=>'all','enabled'=>false]),'Reject unrelated fields.');
$ok($admin->config()===$before&&(int)$q('select call_timeout from v_extensions where domain_uuid=?',[$own])->fetchColumn()===45,'Invalid requests leave both stored settings and native extension state untouched.');
$ok($q('select config from v_pbx_restore where domain_uuid=?',[$foreign])->fetchColumn()===$foreignBefore&&$q('select voicemail_enabled from v_voicemails where domain_uuid=?',[$foreign])->fetchColumn()===true,'Leave the PBX with the same extension and mailbox IDs unchanged.');
$ok($q('select password from v_extensions where domain_uuid=?',[$own])->fetchColumn()==='original fixture password','Keep the original extension password.');
echo 'PASS '.$checks." isolated extension settings checks. No SIP calls originated.\n";
