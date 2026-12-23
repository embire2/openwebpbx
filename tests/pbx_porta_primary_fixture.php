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
$line=['gateway_uuid'=>$gw,'name'=>'Existing','host'=>pbx_porta_primary::HOST,'source_field'=>'ToUserPart','allowed_ips'=>['192.0.2.44'],'enabled'=>true];
$fixtureConfig=['realm'=>'lab.invalid','trunks'=>['original'=>$line],'inbound_rules'=>[],'users'=>['301'=>['name'=>'Test','enabled'=>true,'voicemail_enabled'=>false,'auth_id'=>'qa']],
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
    $fixtureConfig['trunks']=[];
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
$admin=new class($db) extends pbx_admin {protected function changed(?string $trunk=null,?string $queue=null):void{}};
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
$_SESSION=[];
foreach(['free','paid'] as $kind){$data=&$$kind;$data['primary_inbound']=true;$data['dids']=[];unset($data);}
