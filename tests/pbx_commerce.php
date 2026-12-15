<?php
/** Run only against a disposable, empty OpenWeb PBX schema with an isolated configuration. */
if (PHP_SAPI!=='cli'||getenv('OPENWEB_COMMERCE_TEST')!=='isolated') exit(2);
require dirname(__DIR__).'/resources/require.php';
$db=database::new()->db;
if (pbx_paths::host()!=='lab.invalid'||$db->query('select count(*) from v_pbx_tenants')->fetchColumn()!=0)
    throw new RuntimeException('Use an empty isolated schema and the lab.invalid instance.');

$checks=0;
function check(bool $condition,string $title): void {
    global $checks;
    if (!$condition) throw new RuntimeException('Failed: '.$title);
    $checks++;
}
function refused(callable $action,string $expected): void {
    try { $action(); } catch (Throwable $e) {
        check(($e instanceof pbx_tenant_api_error?$e->apiCode:get_class($e))===$expected,'expected '.$expected);
        return;
    }
    throw new RuntimeException('Expected refusal: '.$expected);
}
function sql(string $query,array $args=[]): PDOStatement {
    global $db;
    $statement=$db->prepare($query);
    $statement->execute($args);
    return $statement;
}

final class fixture_whop extends pbx_whop {
    public int $checkoutRequests=0;
    public array $payment=[];
    public int $price=399;
    protected function request(string $path,?array $body=null,?string $requestId=null): array {
        if (str_starts_with($path,'/variants/')) return ['id'=>'plan_fixture','account'=>['id'=>'biz_fixture'],
            'currency'=>'zar','billing_type'=>'renewal','billing_period'=>30,'adaptive_pricing_enabled'=>false,
            'allow_multiple_quantity'=>false,'stock'=>1,
            'initial_price_due'=>['amount'=>(string)$this->price,'currency'=>'zar'],'renewal_price'=>$this->price];
        if (str_starts_with($path,'/payments/')) return $this->payment;
        check($path==='/checkout_configurations'&&$body['metadata']['openweb_checkout']===$requestId,'idempotent Whop metadata');
        $this->checkoutRequests++;
        return ['id'=>'ch_fixture','purchase_url'=>'https://whop.com/checkout/ch_fixture/'];
    }
}

$commerce=new pbx_commerce($db);
$offers=pbx_commerce_catalog::all();
check(array_column($offers,'monthly_price_cents')===[0,39900,89900,149900,199900,299900,399900],'catalogue prices');
check(array_column($offers,'extensions')===[1,2,5,10,20,50,100],'extension limits');
check(array_column($offers,'outbound_concurrent')===[1,1,1,1,2,3,4],'outbound limits');
check($commerce->installed()&&!$commerce->accepting()&&count(array_filter($commerce->plans(null),fn($v)=>$v['available']))===0,'closed by default');
$platform=uuid();
sql("insert into v_domains(domain_uuid,domain_name,domain_description,domain_enabled) values(?,'lab.invalid','Test instance',true)",[$platform]);
foreach (glob(PROJECT_ROOT.'/app/dialplans/resources/switch/conf/dialplan/*.xml') as $file) {
    $xml=simplexml_load_file($file,SimpleXMLElement::class,LIBXML_NONET);
    if (!$xml||!str_contains((string)$xml['context'],'${domain_name}')||!is_uuid((string)$xml['app_uuid'])) continue;
    sql("insert into v_dialplans(dialplan_uuid,domain_uuid,app_uuid,dialplan_name,dialplan_context,dialplan_enabled)
        values(?,?,?,?,'lab.invalid',true)",[uuid(),$platform,(string)$xml['app_uuid'],(string)$xml['name']]);
    break;
}
sql("insert into v_groups(group_uuid,group_name,group_protected) values(?,'tenant_admin',true)",[uuid()]);
check($commerce->defaultTemplate()===$commerce->defaultTemplate(),'Default PBX is repeatable');
$carrier=['proxy'=>'192.0.2.5','username'=>'porta-free-qa','password'=>'OnlyA-Synthetic-Password','transport'=>'udp'];
$free=['label'=>'Free QA','dids'=>['+27210000001'],'porta'=>$carrier];
$paid=['label'=>'Starter QA','dids'=>['+27210000002','+27210000003'],
    'porta'=>array_replace($carrier,['username'=>'porta-paid-qa'])];
$commerce->addInventory($free);
$commerce->addInventory($paid);
refused(fn()=>$commerce->addInventory(array_replace($free,['label'=>'Repeat carrier','dids'=>['+27210000004']])),'DomainException');
sql('update v_pbx_commerce_channels set signup_enabled=true where singleton');
$signup=new pbx_commerce_signup($db,true);
function signup(pbx_commerce_signup $signup,string $plan,string $slug): array {
    $password='Strong synthetic input 402!';
    $email=$slug.'@example.invalid';
    $input=['tenant_name'=>$slug,'slug'=>$slug,'email'=>$email,'password'=>$password,'accept_terms'=>true,'plan'=>$plan];
    $sent=$signup->start($input,'192.0.2.70');
    check(($sent['status']??null)==='verification_required','standard verification workflow');
    $emailBody=sql('select email_body from v_email_queue where email_to=? order by email_date desc limit 1',[$email])->fetchColumn();
    check(preg_match('/<code>([a-f0-9]{64})<\/code>/',$emailBody,$matches)===1,'verification queued for the selected account');
    $confirmation=['token'=>$matches[1],'password'=>$password];
    $result=$signup->verify($confirmation,'192.0.2.70');
    check(str_starts_with($result['access_token'],'owhs_'),'signup-only session');
    refused(fn()=>$signup->verify($confirmation,'192.0.2.70'),'verification_invalid');
    $account=$signup->authenticate('Bearer '.$result['access_token']);
    $again=$signup->login(['email'=>$email,'password'=>$password],'192.0.2.70');
    check($again['access_token']!==$result['access_token'],'checkout return session');
    refused(fn()=>(new pbx_tenant_api($GLOBALS['db']))->authenticate('Bearer '.$result['access_token']),'invalid_token');
    return $account;
}
$freeAccount=signup($signup,'free','commerce-free-qa');
$paidAccount=signup($signup,'starter','commerce-paid-qa');
$restart=bin2hex(random_bytes(16));
$provider=new fixture_whop(['account_id'=>'biz_fixture','api_key'=>'synthetic','webhook_secret'=>'ws_'.base64_encode($restart),'variants'=>['starter'=>'plan_fixture']]);
$commerce->free($freeAccount['tenant_uuid']);
check($commerce->status($freeAccount)['payment_status']==='ready','free credit requires verification and stock');
$provider->price=400;
refused(fn()=>$commerce->checkout($paidAccount,$provider),'checkout_unavailable');
check($provider->checkoutRequests===0,'incorrect Whop price cannot create checkout');
$provider->price=399;
check($commerce->checkout($paidAccount,$provider)===$commerce->checkout($paidAccount,$provider)&&$provider->checkoutRequests===1,'checkout is replay safe');
check($commerce->status($paidAccount)['payment_status']==='awaiting_payment','checkout redirect cannot grant credit');
$checkout=sql('select checkout_uuid from v_pbx_commerce_subscriptions where tenant_uuid=?',[$paidAccount['tenant_uuid']])->fetchColumn();
$provider->payment=['id'=>'pay_fixture','account_id'=>'biz_fixture','variant_id'=>'plan_fixture','membership_id'=>'mem_fixture',
    'metadata'=>['openweb_checkout'=>$checkout],'checkout_configuration_id'=>'ch_fixture','status'=>'paid',
    'subtotal'=>['amount'=>'399.00','currency'=>'zar'],'paid_at'=>gmdate(DATE_RFC3339)];
$raw=json_encode(['type'=>'payment.succeeded','data'=>['id'=>'pay_fixture']],JSON_THROW_ON_ERROR);
$time=(string)time();$eventId='msg_fixture';
$hmac=base64_encode(hash_hmac('sha256',$eventId.'.'.$time.'.'.$raw,$restart,true));
$headers=['webhook-id'=>$eventId,'webhook-timestamp'=>$time,'webhook-signature'=>'v1,'.$hmac];
refused(fn()=>$provider->event($raw.' ',$headers),'invalid_signature');
refused(fn()=>$provider->event($raw,$headers,(int)$time+301),'invalid_signature');
$event=$provider->event($raw,$headers);
$commerce->settle($event,$provider);
$commerce->settle($event,$provider);
check($commerce->status($paidAccount)['payment_status']==='ready','verified settlement activates provisioning');
check((int)$db->query('select count(*) from v_pbx_commerce_payments')->fetchColumn()===1,'only one payment grant');
$provision=new ReflectionMethod($commerce,'provision');
foreach ([$freeAccount,$paidAccount] as $account) $provision->invoke($commerce,$account['tenant_uuid']);
$freeStatus=$commerce->status($freeAccount);
$paidStatus=$commerce->status($paidAccount);
foreach ([[$freeStatus,1,600,1],[$paidStatus,2,6000,2]] as [$status,$extensions,$seconds,$numbers]) {
    check($status['payment_status']==='active'&&is_uuid($status['domain_uuid']),'PBX provisioned');
    $id=$status['domain_uuid'];
    check((int)sql('select count(*) from v_extensions where domain_uuid=?',[$id])->fetchColumn()===$extensions,'PBX extensions match plan');
    check((int)sql('select count(*) from v_destinations where domain_uuid=?',[$id])->fetchColumn()===$numbers,'inbound DIDs match plan');
    check((int)sql('select seconds_limit from v_pbx_hosted_call_plans where domain_uuid=?',[$id])->fetchColumn()===$seconds,'native seconds match plan');
    check(sql('select requested_label from v_pbx_tenant_domains where domain_uuid=?',[$id])->fetchColumn()!==false,'managed subdomain queued');
}
$commerce->settle(['type'=>'refund.created','id'=>'msg_refund','data'=>['payment_id'=>'pay_fixture']],$provider);
check($commerce->status($paidAccount)['payment_status']==='suspended','refund suspends subscription');
check(sql('select active from v_pbx_hosted_call_plans where domain_uuid=?',[$paidStatus['domain_uuid']])->fetchColumn()===false,'refund disables native outbound');
echo "$checks isolated hosted commerce checks passed.\n";
