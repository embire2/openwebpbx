<?php
// Loaded only by the empty, isolated hosted commerce test.
if(!isset($platform)||getenv('OPENWEB_COMMERCE_TEST')!=='isolated'||pbx_paths::host()!=='lab.invalid')exit(2);
final class fixture_primary_porta extends pbx_porta {
    public array $owned=[],$bound=[],$inbound=[];
    public bool $lost=false,$wrongMaster=false;
    public function __construct(){parent::__construct(['login'=>'fixture','token'=>str_repeat('A',32),'customer_id'=>123,'customer_name'=>'OpenWeb QA']);}
    public function rpc(string $method,array $params):array {
        $line=['id'=>'27870009000','i_customer'=>123,'i_account'=>456,'blocked'=>'N','h323_password'=>'SyntheticOnly'];
        $offers=[];
        for($n=1;$n<=23;$n++){
            $price=['activation_fee'=>$n===1?1:0,'periodic_fee'=>0];
            $number=(string)(27870000000+$n);
            $offers[$number]=$price+['number'=>$number,'i_did_number'=>$n,'frozen'=>'N','estimated_cost_list'=>[['i_customer'=>123,'cost'=>$price]],
                'i_customer'=>isset($this->owned[$n])?123:null,'i_account'=>isset($this->bound[$n])?1000+$n:null];
        }
        $num=$params['number']??$params['id']??null;
        $id=$params['i_did_number']??($offers[$num]['i_did_number']??null);
        $bound=isset($this->bound[$id])?['i_master_account'=>456,'i_account'=>1000+$id]:[];
        switch($method){
            case 'Customer/get_customer_info':return ['customer_info'=>['i_customer'=>123,'name'=>'OpenWeb QA','iso_4217'=>'ZAR']];
            case 'Account/get_account_info':return ['account_info'=>$line];
            case 'Account/get_account_list':return ['account_list'=>[$line]];
            case 'DID/get_number_list':return ['number_list'=>$num?[$offers[$num]]:array_values($offers),'total'=>count($offers)];
            case 'DID/get_number_info':return ['number_info'=>$offers[$num]];
            case 'DID/assign_did_to_customer':
                check($id>1&&$params['i_customer']===123&&!isset($this->owned[$id]),'zero fee unique assignment');
                $this->owned[$id]=true;return [];
            case 'DID/get_customer_numbers':
                if($this->wrongMaster)$bound['i_master_account']=987;
                return ['total'=>1,'number_list'=>[$bound+['did_number'=>$num,'i_customer'=>123,'i_did_number'=>$id]]];
            case 'DID/assign_did_to_account':
                check(isset($this->owned[$id])&&!isset($this->bound[$id])&&$params['i_master_account']===456,'bind to the approved master once');
                $this->bound[$id]=true;
                if(!$this->lost){$this->lost=true;throw new RuntimeException('Response lost');}
                return [];
            case 'Account/get_alias_list':
                check($params['i_master_account']===456,'alias lookup pinned to the primary');
                if($id%2===1)unset($bound['i_master_account']);
                return ['alias_list'=>[$bound+['id'=>$num,'i_did_number'=>$id,'blocked'=>isset($this->inbound[$id])||$id%2===0?'Y':'N']]];
            case 'Account/update_alias':
                $a=$params['alias_info'];$n=$a['i_did_number'];
                check($a['blocked']==='Y'&&$a['i_master_account']===456&&$a['i_account']===1000+$n&&
                    $a['id']===(string)(27870000000+$n)&&$params['release_assigned_did']===0&&
                    $n%2===1&&!isset($this->inbound[$n])&&isset($this->bound[$n]),'disable login only on this new alias and retain its DID');
                $this->inbound[$n]=true;return [];
        }
        throw new LogicException('Unexpected fixture request');
    }
}
$gw=uuid();
$line=['number'=>'original','gateway_uuid'=>$gw,'name'=>'Existing','host'=>pbx_porta_primary::HOST,'source_field'=>'ToUserPart','allowed_ips'=>['192.0.2.44'],'enabled'=>true];
$defaultGateway=uuid();
sql("insert into v_gateways(domain_uuid,gateway_uuid,gateway,proxy,enabled,register) values(?,?,'Default','192.0.2.45',true,false)",[$platform,$defaultGateway]);
$defaultTrunk=['number'=>'default','gateway_uuid'=>$defaultGateway,'name'=>'Default','host'=>'192.0.2.45','enabled'=>true];
$fixtureConfig=['realm'=>'lab.invalid','trunks'=>['original'=>$line,'default'=>$defaultTrunk],'inbound_rules'=>[],'users'=>['301'=>['name'=>'Test','enabled'=>true,'voicemail_enabled'=>false,'auth_id'=>'qa']],
    'departments'=>[['number'=>'800','name'=>'Support','members'=>[]]],'outbound_rules'=>[],
    'queues'=>[],'ring_groups'=>[],'receptionists'=>[],'scripts'=>[]];
if(!in_array('--new-master',$argv,true))sql("insert into v_gateways(domain_uuid,gateway_uuid,gateway,proxy,username,enabled,register) values(?,?,'Existing',?,'27870009000',true,true)",[$platform,$gw,pbx_porta_primary::HOST]);
sql("insert into v_pbx_restore(domain_uuid,source_version,config) values(?,'test',?)",[$platform,json_encode($fixtureConfig)]);
sql("insert into v_destinations(domain_uuid,destination_uuid,destination_number,destination_enabled) values(?,?,'0870000002',false)",[$platform,uuid()]);
$stock=new pbx_porta_primary($db);
$fake=new fixture_primary_porta();
if(in_array('--new-master',$argv,true)){
    $operator=uuid();$group=uuid();
    sql("insert into v_users(user_uuid,domain_uuid,user_enabled,username) values(?,?,'true','fixture')",[$operator,$platform]);
    sql("insert into v_user_groups(user_group_uuid,domain_uuid,user_uuid,group_uuid) values(?,?,?,?)",[uuid(),$platform,$operator,$group]);
    refused(fn()=>$stock->setup($fake,456,$platform,$operator),'DomainException');
    foreach(['pbx_api_key_manage','extension_edit','gateway_edit']as $permission)
        sql("insert into v_group_permissions(group_permission_uuid,domain_uuid,group_uuid,permission_name,permission_assigned) values(?,?,?,?,'true')",[uuid(),$platform,$group,$permission]);
    unset($fixtureConfig['trunks']['original']);
    sql("update v_pbx_restore set config=? where domain_uuid=?",[json_encode($fixtureConfig),$platform]);
    $gw=$stock->setup($fake,456,$platform,$operator);
    check(is_uuid($gw)&&sql("select count(*) from v_gateways where enabled and register and gateway='Porta Primary' and proxy like 'portasip.bizvoip.co.za%'")->fetchColumn()===1,'fresh master created');
}
check($stock->setup($fake,456,$platform)===$gw&&$stock->setup($fake,456,$platform)===$gw,'adopt existing master exactly once');
refused(fn()=>$stock->sync($fake,456,$platform),'RuntimeException');
check($stock->status()['pending']===1&&count($fake->owned)===1,'lost acknowledgement held for reconciliation');
check($stock->sync($fake,456,$platform,1)['available']===1&&count($fake->owned)===1,'pilot reconcile stops at one');
check($stock->sync($fake,456,$platform)['available']===10&&!$stock->due(),'ten aliases after safe retry');
check(!isset($fake->owned[2])&&!isset($fake->owned[1]),'paid offers and disabled numbers skipped');
refused(fn()=>$stock->status(uuid()),'OutOfBoundsException');
$db->beginTransaction();
$first=$stock->select(1)[0];
$parallel=new PDO('pgsql:host='.config::load()->get('database.0.host').';port='.config::load()->get('database.0.port').';dbname='.config::load()->get('database.0.name'),
    config::load()->get('database.0.username'),config::load()->get('database.0.password'));
$parallel->beginTransaction();
refused(fn()=>(new pbx_porta_primary($parallel))->select(1,$first),'number_inventory_unavailable');
$parallel->rollBack();$db->rollBack();
$_SESSION=['user_uuid'=>uuid(),'domain_uuid'=>$platform,'domain_name'=>'lab.invalid','authorized'=>true];
$admin=new class($db) extends pbx_admin {
    protected function changed(?string $trunk=null,?string $queue=null):void{}
    protected function engine(string $command):string{return '';}
};
$admin->save('outbound','new',['name'=>'Default','routes'=>[['trunk_id'=>'default','caller_id'=>'+27210000009']]]);
$intent=['request_uuid'=>uuid(),'preferred_did'=>'0870000003','extension'=>'301'];
$saved=$admin->assignPrimary($intent);
check($saved['did']==='+27870000003'&&$admin->assignPrimary($intent)['replayed'],'allocation replay');
refused(fn()=>$admin->assignPrimary(array_replace($intent,['request_uuid'=>uuid()])),'number_inventory_unavailable');
check($stock->due()&&$stock->sync($fake,456,$platform)['available']===10,'refill after local assignment');
$summary=$admin->primarySummary();
check($summary['available']===10&&count($summary['allocated_numbers'])===1,'owned summary lists verified numbers');
$extension=['number'=>'302','name'=>'Test 302','enabled'=>true,'assign_087'=>true,'request_uuid'=>uuid(),'preferred_did'=>'0870000003'];
refused(fn()=>$admin->save('user','new',$extension),'number_inventory_unavailable');
check(!isset($admin->config()['users']['302']),'unavailable choice rolls back the extension');
$extension['preferred_did']='0870000005';
check($admin->save('user','new',$extension)==='302'&&str_contains($admin->saveNotice(),'+27870000005'),'new extension and its number committed together');
check($stock->sync($fake,456,$platform)['available']===10,'restore ten after extension creation');

$wizard=new pbx_user_wizard($admin);
$options=$wizard->options();
$beforeWizard=$admin->config();
check($options['porta_available']&&$options['available_087']===$stock->choices()&&is_uuid($options['request_uuid'])&&
    $options['suggested_number']===$admin->nextExtension()&&!empty($options['departments']),'wizard offers verified stock and an available extension');
$input=['name'=>'Test 303','number'=>'303','email'=>'wizard@example.invalid','department'=>'800','timeout'=>35,
    'voicemail_enabled'=>true,'voicemail_email'=>'Attachment','did_mode'=>'select','preferred_did'=>'+27870000007','request_uuid'=>$options['request_uuid']];
foreach(['outbound_caller_id'=>'+27870000007','assign_087'=>true,'trunk_id'=>'default','voicemail_enabled'=>'false'] as $field=>$value)
    refused(fn()=>$wizard->create(array_replace($input,[$field=>$value])),'InvalidArgumentException');
refused(fn()=>$wizard->create(array_replace($input,['preferred_did'=>'+27870000005'])),'number_inventory_unavailable');
check($admin->config()===$beforeWizard&&$stock->choices()===$options['available_087']&&
    !sql("select 1 from v_extensions where domain_uuid=? and number_alias='303' union all select 1 from v_voicemails where domain_uuid=? and voicemail_id='303'",[$platform,$platform])->fetchColumn(),
    'rejected requests leave no extension, mailbox, route or reservation');
$stale=$input['preferred_did'];
foreach(["now()-interval '25 hours'","now()+interval '2 hours'",'null'] as $stamp){
    sql("update v_pbx_porta_numbers set verified_at=$stamp where did=?",[$stale]);
    check(!in_array($stale,$wizard->options()['available_087'],true),'unverified number hidden');
    refused(fn()=>$wizard->create($input),'number_inventory_unavailable');
}
sql('update v_pbx_porta_numbers set verified_at=now() where did=?',[$stale]);
foreach([['timeout'=>0],['timeout'=>601],['send_welcome'=>true,'email'=>''],['voicemail_enabled'=>false],['email'=>''],['did_mode'=>'auto']] as $invalid)
    refused(fn()=>$wizard->create(array_replace($input,$invalid)),'InvalidArgumentException');
$selected=$wizard->create($input);
check($selected['number']==='303'&&$selected['did']===$input['preferred_did']&&!$selected['replayed']&&
    $selected['request_uuid']===$input['request_uuid']&&!empty($selected['provisioning']['steps']),'selected DID and provisioning instructions returned');
check(pbx_departments::memberships($admin->config(),'303')===['800']&&
    sql("select 1 from v_voicemails where domain_uuid=? and voicemail_id='303' and voicemail_enabled::boolean and voicemail_mail_to=? and voicemail_file='attach' and voicemail_local_after_email::boolean",[$platform,$input['email']])->fetchColumn(),
    'wizard applies department and retains emailed voicemail');
$auto=['name'=>'Auto user','did_mode'=>'auto','request_uuid'=>uuid(),'voicemail_enabled'=>false];
$autoDid=$stock->choices()[0];
$automatic=$wizard->create($auto);
$afterWizard=$admin->config();
check($automatic['number']===$options['suggested_number']&&$automatic['did']===$autoDid&&
    !$afterWizard['users'][$automatic['number']]['voicemail_enabled']&&
    sql("select 1 from v_voicemails where domain_uuid=? and voicemail_id=? and not voicemail_enabled::boolean",[$platform,$automatic['number']])->fetchColumn(),
    'automatic extension and DID with voicemail off');
foreach([[$input,$selected],[$auto,$automatic]] as [$request,$result]){
    $retry=$wizard->create($request);
    check($retry['replayed']&&$retry['number']===$result['number']&&$retry['did']===$result['did']&&$admin->config()===$afterWizard,
        'retries preserve the exact extension, mailbox and DID');
    $rules=array_values(array_filter($afterWizard['inbound_rules'],fn($r)=>$r['number']===$result['did']));
    check(count($rules)===1&&$rules[0]['enabled']&&$rules[0]['porta_primary']&&$rules[0]['trunk_id']===$stock->primary()['trunk_id']&&
        $rules[0]['office']['type']==='Extension'&&$rules[0]['office']['number']===$result['number']&&
        sql("select 1 from v_pbx_porta_numbers n join v_destinations d on d.domain_uuid=n.target_domain and d.destination_uuid=n.rule_uuid
            where n.request_uuid=? and n.target_domain=? and n.rule_uuid=? and n.did=? and n.state='assigned'
            and n.bundle_uuid is null and d.destination_enabled and d.destination_number=n.did",
            [$request['request_uuid'],$platform,$rules[0]['rule_id'],$result['did']])->fetchColumn(),'one incoming route through the approved Porta registration');
    $user=$afterWizard['users'][$result['number']];
    check($user['enabled']&&$user['outbound_caller_id']===''&&$user['profiles']['Available']['timeout']===($request['timeout']??20)&&
        sql("select 1 from v_extensions where domain_uuid=? and extension_uuid=? and coalesce(outbound_caller_id_number,'')=''",[$platform,$user['extension_uuid']])->fetchColumn(),
        'wizard users retain the PBX outbound caller ID policy');
}
refused(fn()=>$wizard->create(array_replace($auto,['name'=>'Different user'])),'DomainException');
$internal=['name'=>'Internal user','request_uuid'=>uuid(),'did_mode'=>'none','timeout'=>'42','preferred_did'=>'',
    'action'=>'create_user','outbound_caller_id'=>'+27870000007'];
$without=$wizard->createFromForm($internal);
$local=$admin->config()['users'][$without['number']];
check($local['profiles']['Available']['timeout']===42&&!$local['voicemail_enabled']&&$local['outbound_caller_id']===''&&
    $wizard->createFromForm($internal)['replayed'],'form values converted safely and repeated submit creates only one user');
check($without['did']===null&&$stock->status()['available']===8&&$admin->config()['inbound_rules']===$afterWizard['inbound_rules'],'internal user consumes no DID');
check($admin->config()['outbound_rules']===$beforeWizard['outbound_rules']&&$admin->config()['trunks']['default']===$beforeWizard['trunks']['default']&&
    array_keys($admin->config()['trunks'])===array_keys($beforeWizard['trunks'])&&$stock->primary()['gateway_uuid']===$gw,
    'wizard preserves the default outbound routing, provider and shared SIP identity');
check($stock->sync($fake,456,$platform)['available']===10,'restore ten after wizard assignment');
$_SESSION=[];
foreach(['free','paid'] as $kind){$data=&$$kind;$data['primary_inbound']=true;$data['dids']=[];unset($data);}
