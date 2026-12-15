<?php

/** Standalone MR133 response fixtures. No network transport or live credentials. */
if(PHP_SAPI!=='cli')exit(2);

final class pbx_porta {
    public array $accounts=[];
    public array $dids=[];
    public array $writes=[];
    public string $lose='';
    public bool $quotaReady=true;
    public bool $aliasHasIndependentRegistration=false;
    public bool $paidProduct=false;
    public int $productRole=2;
    public ?int $createdRole=null;
    public bool $omitDidOwner=false;
    public string $bundleType='quotas';
    public bool $omitDirectBundle=false;

    public function __construct() {
        foreach(['27215550101','27215550102','27215550103','27215550104'] as $i=>$number){
            $this->dids[$number]=['i_customer'=>8,'did_number'=>$number,'i_did_number'=>11+$i,'i_account'=>null,'i_master_account'=>null];
        }
    }

    public function owner(): array {return ['i_customer'=>8,'name'=>'Fixture Retail Customer'];}
    public function account(int $id): array {return $this->accounts[$id];}

    public function quota(int $account,int $bundle,int $minutes): array {
        $this->writes[]='quota';
        if(!$this->quotaReady||$account!==100||$bundle!==51||$minutes!==15)throw new DomainException('Fixture quota is unavailable.');
        return ['allocated_minutes'=>15];
    }

    public function rpc(string $method,array $params): array {
        switch($method){
            case 'Product/get_product_info':
                $id=$params['i_product'];
                return ['product_info'=>['i_product'=>$id,'i_account_role'=>$this->productRole,'realm'=>'synthetic','i_vd_plan'=>$id===70?null:51,
                    'i_subscription'=>$this->paidProduct?72:null]];
            case 'DiscountPlan/get_discount_plan_info':
                return ['discount_plan_info'=>['i_vd_plan'=>$params['i_vd_plan'],'vd_bundle_type'=>$this->bundleType]];
            case 'Product/get_allowed_addons':
                return ['product_list'=>[['i_product'=>71]]];
            case 'Account/get_account_list':
                $matches=array_values(array_filter($this->accounts,static fn(array $row): bool=>$row['id']===$params['id']&&$row['i_customer']===$params['i_customer']));
                return ['account_list'=>$matches,'total'=>count($matches)];
            case 'DID/get_customer_numbers':
                if($params['i_customer']!==8)throw new LogicException('Fixture DID list requests must include the verified customer.');
                $row=$this->dids[$params['number']]??null;
                if($row!==null&&$this->omitDidOwner&&$row['i_customer']===$params['i_customer'])unset($row['i_customer']);
                return ['total'=>$row===null?0:1,'number_list'=>$row===null?[]:[$row]];
            case 'Account/validate_account_info':
                return ['account_info'=>$params['account_info']];
            case 'Account/add_account':
                $this->writes[]=$method;
                if($this->lose==='before-create')throw new RuntimeException('Fixture response lost without a resulting account.');
                $row=$params['account_info'];$number=$row['id'];
                if($this->createdRole!==null)$row['i_account_role']=$this->createdRole;
                if($this->omitDirectBundle)unset($row['i_vd_plan']);
                $this->dids[$number]['i_account']=100;
                $this->accounts[100]=$row+['i_account'=>100,'i_did_number'=>$this->dids[$number]['i_did_number'],'realm'=>'synthetic'];
                if($this->lose==='after-create')throw new RuntimeException('Fixture result lost after creation.');
                return ['i_account'=>100];
            case 'DID/assign_did_to_account':
                $this->writes[]=$method;
                foreach($this->dids as &$row){
                    if($row['i_did_number']!==$params['i_did_number'])continue;
                    $row['i_account']=101;
                    $row['i_master_account']=$params['i_master_account'];
                }
                unset($row);
                if($this->lose==='after-alias')throw new RuntimeException('Fixture response lost after assigning alias.');
                return ['success'=>1];
            case 'Account/get_alias_list':
                $row=$this->dids[$params['id']];
                return ['alias_list'=>[['id'=>$row['did_number'],'i_did_number'=>$row['i_did_number'],
                    'i_master_account'=>$row['i_master_account'],'blocked'=>$this->aliasHasIndependentRegistration?'N':'Y']]];
            case 'Account/update_account':
                $this->writes[]=$method;
                $id=$params['account_info']['i_account'];
                if($params['release_assigned_did']!==0||$this->accounts[$id]['blocked']!=='Y')throw new LogicException('Fixture detects a release or unexpected account activation.');
                $this->accounts[$id]['blocked']=$params['account_info']['blocked'];
                return ['i_account'=>$id];
        }
        throw new LogicException('Unexpected Porta method in stock fixture.');
    }
}

require dirname(__DIR__).'/resources/classes/pbx_porta_stock.php';

$checks=0;
$suites=[];
$make=static function()use(&$suites): array {
    $path=sys_get_temp_dir().'/openweb-porta-stock-test-'.bin2hex(random_bytes(8));
    if(!mkdir($path,0700))throw new RuntimeException('Could not start private fixture.');
    $suites[]=$path;
    $carrier=new pbx_porta;
    return [$carrier,new pbx_porta_stock($carrier,$path),$path];
};
$ok=static function(bool $condition,string $message)use(&$checks): void {
    if(!$condition)throw new RuntimeException($message);
    $checks++;
};
$refuse=static function(callable $run,string $fragment)use($ok): void {
    try{$run();}catch(InvalidArgumentException|DomainException|RuntimeException $error){
        $ok(str_contains($error->getMessage(),$fragment),'Unexpected refusal in stock fixture.');return;
    }
    throw new RuntimeException('Expected a Porta stock refusal.');
};
$operation='12345678-aaaa-4bbb-8ccc-eeeeeeeeeeee';
$next='22345678-aaaa-4bbb-8ccc-eeeeeeeeeeee';
$first=['+27215550101','27215550102'];
try{
    [$carrier,$stock,$dir]=$make();
    $complete=$stock->provision($operation,$first,69,51,15);
    $ok($complete['verified']&&$complete['i_account']===100&&$complete['account_id']==='27215550101'&&$complete['dids']===['27215550101','27215550102'],'Expected two exact DIDs on the dedicated account.');
    $ok($carrier->writes===['Account/add_account','DID/assign_did_to_account','quota','Account/update_account'],'The dedicated account must stay blocked until DID and quota verification.');
    $receipt=json_decode(file_get_contents($dir.'/'.$operation.'.json'),true,32,JSON_THROW_ON_ERROR);
    $ok((fileperms($dir.'/'.$operation.'.json')&0777)===0600&&hash_equals($receipt['service_password'],$complete['service_password']),'The secret must survive retries in a private receipt.');
    $same=$stock->provision($operation,$first,69,51,15);
    $ok($same===$complete&&count(array_filter($carrier->writes,static fn($item)=>$item!=='quota'))===3,'Repeating a completed operation rewrote the carrier state.');
    $refuse(fn()=>$stock->provision($operation,$first,69,51,16),'different parameters');
    $refuse(fn()=>$stock->provision($next,['27215550103','27215550102'],69,51,15),'already claims');

    [$carrier,$stock]=$make();
    $carrier->productRole=1;
    $carrier->omitDidOwner=true;
    $universal=$stock->provision($operation,$first,69,51,15);
    $ok($universal['verified']&&$universal['i_account_role']===1&&$carrier->accounts[100]['i_account_role']===1,
        'An approved Universal product must support a dedicated account and a customer-scoped DID response.');
    $carrier->accounts[100]['i_account_role']=2;
    $refuse(fn()=>$stock->provision($operation,$first,69,51,15),'does not match');

    [$carrier,$stock]=$make();
    $carrier->productRole=1;
    $carrier->createdRole=2;
    $refuse(fn()=>$stock->provision($operation,$first,69,51,15),'does not match');
    $ok($carrier->accounts[100]['blocked']==='Y'&&$carrier->writes===['Account/add_account'],
        'An account with a mismatching role cannot receive additional DIDs or be activated.');

    [$carrier,$stock]=$make();
    $carrier->productRole=7;
    $refuse(fn()=>$stock->provision($operation,$first,69,51,15),'Universal or Phone line');
    $ok($carrier->writes===[],'An unsupported product role caused a provider mutation.');

    [$carrier,$stock]=$make();
    $carrier->productRole=1;
    $refuse(fn()=>$stock->provision($operation,$first,70,51,15),'main product does not carry');
    $refuse(fn()=>$stock->provision($operation,$first,70,51,15,71,true),'only one bundle assignment');
    $refuse(fn()=>$stock->provision($operation,$first,70,51,15,null,'false'),'boolean direct bundle option');
    $ok($carrier->writes===[],'Direct assignment would mutate stock without an explicit boolean approval.');
    $direct=$stock->provision($operation,$first,70,51,15,directBundle:true);
    $ok($direct['verified']&&$carrier->accounts[100]['i_vd_plan']===51&&$carrier->accounts[100]['i_product']===70
        &&$carrier->writes===['Account/add_account','DID/assign_did_to_account','quota','Account/update_account'],
        'An explicit calendar bundle belongs to the new account and is verified before activation.');

    [$carrier,$stock]=$make();
    $carrier->bundleType='volume discount';
    $ok($stock->provision($operation,[$first[0]],70,51,15,directBundle:true)['verified'],'Porta can attach an individual one-off allowance to a dedicated account.');

    [$carrier,$stock]=$make();
    $carrier->omitDirectBundle=true;
    $refuse(fn()=>$stock->provision($operation,$first,70,51,15,directBundle:true),'did not confirm the direct bundle');
    $ok($carrier->accounts[100]['blocked']==='Y'&&$carrier->writes===['Account/add_account'],
        'A dedicated account cannot become active if the selected direct bundle is absent.');

    [$carrier,$stock]=$make();
    $carrier->bundleType='poolable quotas';
    $refuse(fn()=>$stock->provision($operation,$first,70,51,15,directBundle:true),'calendar or one-off');
    $ok($carrier->writes===[],'A shared quota caused a dedicated stock mutation.');

    [$carrier,$stock]=$make();
    $carrier->dids['27215550102']['i_customer']=9;
    $refuse(fn()=>$stock->provision($operation,$first,69,51,15),'unavailable to this Porta owner');
    $ok($carrier->writes===[],'A foreign DID caused a provider write.');
    $carrier->dids['27215550102']['i_customer']=8;
    $carrier->dids['27215550102']['i_account']=88;
    $refuse(fn()=>$stock->provision($operation,$first,69,51,15),'already in use');
    $ok($carrier->writes===[],'An in-use DID caused a provider write.');

    [$carrier,$stock]=$make();
    $carrier->accounts[9]=['id'=>'27215550101','i_customer'=>8,'i_account'=>9];
    $refuse(fn()=>$stock->provision($operation,$first,69,51,15),'already has a SIP account');
    $ok($carrier->writes===[],'An existing carrier SIP identity was modified.');

    [$carrier,$stock]=$make();
    $carrier->paidProduct=true;
    $refuse(fn()=>$stock->provision($operation,$first,69,51,15),'can activate a subscription');
    $ok($carrier->writes===[],'A paid product caused a provider mutation.');

    [$carrier,$stock]=$make();
    $carrier->lose='after-create';
    $refuse(fn()=>$stock->provision($operation,$first,70,51,15,71),'lost after creation');
    $carrier->lose='after-alias';
    $refuse(fn()=>$stock->provision($operation,$first,70,51,15,71),'lost after assigning');
    $carrier->lose='';
    $ok($stock->provision($operation,$first,70,51,15,71)['verified'],'The receipt must recover the same confirmed remote mutations.');
    $ok($carrier->writes===['Account/add_account','DID/assign_did_to_account','quota','Account/update_account'],'Carrier recovery duplicated a prior mutation.');

    [$carrier,$stock]=$make();
    $carrier->lose='before-create';
    $refuse(fn()=>$stock->provision($operation,$first,69,51,15),'without a resulting account');
    $refuse(fn()=>$stock->provision($operation,$first,69,51,15),'no confirmed result');
    $ok($carrier->writes===['Account/add_account'],'An unresolved create was attempted twice.');
    $refuse(fn()=>$stock->provision($next,$first,69,51,15),'already claims');

    [$carrier,$stock]=$make();
    $carrier->quotaReady=false;
    $refuse(fn()=>$stock->provision($operation,[$first[0]],69,51,15),'quota is unavailable');
    $ok($carrier->accounts[100]['blocked']==='Y','An account was activated without the qualified minutes.');
    $carrier->accounts[100]['note']='Foreign operator change';
    $carrier->quotaReady=true;
    $refuse(fn()=>$stock->provision($operation,[$first[0]],69,51,15),'does not match');
    $ok($carrier->accounts[100]['blocked']==='Y','An unrelated account was activated during recovery.');

    [$carrier,$stock]=$make();
    $carrier->aliasHasIndependentRegistration=true;
    $refuse(fn()=>$stock->provision($operation,$first,69,51,15),'without independent SIP registration');
    $ok($carrier->accounts[100]['blocked']==='Y','An unsafe DID alias still allowed activation.');
    echo 'PASS '.$checks." Porta stock ownership, recovery, addon, quota and activation controls\n";
}finally{
    foreach($suites as $path){
        foreach(new DirectoryIterator($path) as $file){if(!$file->isDot())unlink($file->getPathname());}
        rmdir($path);
    }
}
