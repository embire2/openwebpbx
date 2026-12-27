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

final class fixture_commerce_paypal extends pbx_commerce_paypal {
    public int $checkoutRequests=0;
    public int $captureRequests=0;
    public array $orders=[];
    public array $tokens=[];
    public array $refund=[];
    public const MERCHANT='A2B3C4D5E6F7H';

    protected function exchange(string $method,string $path,array $headers,?string $body): array {
        if ($path==='/v1/oauth2/token') return ['access_token'=>'fixture_oauth_token','token_type'=>'Bearer','expires_in'=>1800];
        if ($path==='/v1/notifications/verify-webhook-signature') {
            $data=json_decode($body,true,16,JSON_THROW_ON_ERROR);
            return ['verification_status'=>$data['transmission_sig']==='synthetic-verified'?'SUCCESS':'FAILURE'];
        }
        if ($path==='/v2/checkout/orders'&&$method==='POST') {
            $data=json_decode($body,true,16,JSON_THROW_ON_ERROR);
            $unit=$data['purchase_units'][0];
            $reference=$unit['reference_id'];
            check(is_uuid($reference)&&$unit['custom_id']===$reference,'PayPal request and purchase correlation');
            check($unit['amount']===['currency_code'=>'USD','value'=>'24.95'],'PayPal receives the approved USD amount');
            $unit['payee']['merchant_id']=self::MERCHANT;
            $identity='ORDER'.strtoupper(substr(hash('sha256',$reference),0,17));
            $wallet=$data['payment_source']['paypal'];
            $saved=$wallet['vault_id']??null;
            $this->checkoutRequests++;
            if ($saved) check(in_array('PayPal-Client-Metadata-Id: '.str_repeat('b',32),$headers,true),
                'One-click request includes the verified risk context');
            $this->orders[$identity]=['id'=>$identity,'intent'=>'CAPTURE','status'=>$saved?'APPROVED':'PAYER_ACTION_REQUIRED',
                'purchase_units'=>[$unit],'payment_source'=>['paypal'=>$wallet],
                'links'=>[['rel'=>'payer-action','href'=>'https://www.sandbox.paypal.com/checkoutnow?token='.$identity]]];
            return $this->orders[$identity];
        }
        if (preg_match('~^/v2/checkout/orders/([A-Z0-9]+)(?:/capture|[?]fields=payment_source)$~D',$path,$parts)) {
            $order=&$this->orders[$parts[1]];
            if ($method==='GET') return $order;
            check($method==='POST'&&$body==='{}'&&$order['status']==='APPROVED','Capture is sent only for the approved order');
            $this->captureRequests++;
            $order['status']='COMPLETED';
            $order['purchase_units'][0]['payments']['captures']=[[
                'id'=>'CAP'.substr($parts[1],5),'status'=>'COMPLETED','final_capture'=>true,
                'amount'=>$order['purchase_units'][0]['amount'],'update_time'=>gmdate(DATE_RFC3339),
            ]];
            $wallet=&$order['payment_source']['paypal'];
            if (($wallet['attributes']['vault']['store_in_vault']??null)==='ON_SUCCESS') {
                $token='fixture-wallet-token';
                $customer='fixture-payer';
                $tenant=$wallet['attributes']['customer']['merchant_customer_id'];
                $this->tokens[$token]=['id'=>$token,'customer'=>['id'=>$customer,'merchant_customer_id'=>$tenant],
                    'payment_source'=>['paypal'=>['email_address'=>'private-payer@example.invalid']]];
                $wallet['attributes']['vault']=['id'=>$token,'status'=>'VAULTED','customer'=>['id'=>$customer]];
            }
            return $order;
        }
        if (str_starts_with($path,'/v3/vault/payment-tokens/')) {
            $token=basename($path);
            if ($method==='GET') return $this->tokens[$token];
            if ($method==='DELETE') { unset($this->tokens[$token]); return []; }
        }
        if ($path==='/v2/payments/refunds/REFUND00001') return $this->refund;
        throw new LogicException('Unexpected isolated PayPal request.');
    }
}

$commerce=new pbx_commerce($db);
$provider=new fixture_commerce_paypal(['environment'=>'sandbox','client_id'=>'synthetic_api_client',
    'client_secret'=>'synthetic_api_secret','merchant_id'=>fixture_commerce_paypal::MERCHANT,'webhook_id'=>'FIXTUREWEBHOOK',
    'prices_usd_cents'=>['starter'=>2495],'wallet_vault_enabled'=>true,'fraudnet_source'=>'Fixture']);
$billing=new pbx_commerce_payments($db,$provider);
$offers=pbx_commerce_catalog::all();
check(array_column($offers,'monthly_price_cents')===[0,39900,89900,149900,199900,299900,399900],'catalogue prices');
check(array_column($offers,'extensions')===[1,2,5,10,20,50,100],'extension limits');
check(array_column($offers,'outbound_concurrent')===[1,1,1,1,2,3,4],'outbound limits');
check($commerce->installed()&&!$commerce->accepting()&&count(array_filter($commerce->plans($billing),fn($v)=>$v['available']))===0,'closed by default');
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
if(in_array('--primary',$argv,true))require __DIR__.'/pbx_porta_primary_fixture.php';
$commerce->addInventory($free);
$commerce->addInventory($paid);
refused(fn()=>$commerce->addInventory(array_replace($free,['label'=>'Repeat carrier','dids'=>['+27210000004']])),'DomainException');
sql('update v_pbx_commerce_channels set signup_enabled=true where singleton');
$signup=new pbx_commerce_signup($db,true);
function signup(pbx_commerce_signup $signup,string $plan,string $slug): array {
    $password='Strong synthetic input 402!';
    $email=$slug.'@example.invalid';
    $input=['tenant_name'=>$slug,'slug'=>$slug,'email'=>$email,'password'=>$password,'accept_terms'=>true,'plan'=>$plan];
    if(isset($GLOBALS["fake"])&&$plan==="free")$input["preferred_did"]="0870000006";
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
$otherAccount=signup($signup,'starter','commerce-other-qa');
$paidTenant=$paidAccount['tenant_uuid'];
$otherTenant=$otherAccount['tenant_uuid'];
$commerce->free($freeAccount['tenant_uuid']);
check($commerce->status($freeAccount)['payment_status']==='ready','free credit requires verification and stock');
refused(fn()=>(new pbx_commerce_payments($db))->create($paidTenant,$commerce,[]),'checkout_unavailable');
check($provider->checkoutRequests===0,'unconfigured checkout cannot create a charge');
$request=uuid();
$input=['mode'=>'hosted','save_payment'=>true,'request_uuid'=>$request];
$created=$billing->create($paidTenant,$commerce,$input);
check($billing->create($paidTenant,$commerce,$input)===$created&&$provider->checkoutRequests===1,'checkout is replay safe');
check($created['mode']==='hosted'&&$created['amount_cents']===2495&&$created['currency']==='USD','checkout exposes the exact approved charge');
check($commerce->status($paidAccount)['payment_status']==='awaiting_payment','checkout redirect cannot grant credit');
refused(fn()=>$billing->create($otherTenant,$commerce,$input),'OutOfBoundsException');
refused(fn()=>$billing->complete($otherTenant,$request),'OutOfBoundsException');
check($billing->status($otherTenant,$commerce)['pending']===null,'another tenant sees no pending invoice');
check($billing->complete($paidTenant,$request)['state']==='open'&&$provider->captureRequests===0,'unapproved order cannot collect payment');
$order=$created['order_id'];
$provider->orders[$order]['status']='APPROVED';
$headers=['paypal-auth-algo'=>'SHA256withRSA','paypal-cert-url'=>'https://api-m.sandbox.paypal.com/v1/notifications/certs/CERT-fixture',
    'paypal-transmission-id'=>'fixture-transmission','paypal-transmission-sig'=>'synthetic-verified',
    'paypal-transmission-time'=>gmdate(DATE_RFC3339)];
$event=json_encode(['id'=>'WH-fixture-approval','event_type'=>'CHECKOUT.ORDER.APPROVED','resource'=>['id'=>$order]],JSON_THROW_ON_ERROR);
refused(fn()=>$billing->receive('paypal',$event,array_replace($headers,['paypal-transmission-sig'=>'rejected'])),'invalid_signature');
check((int)sql('select count(*) from v_pbx_commerce_payment_inbox')->fetchColumn()===0,'invalid signatures never enter the reconcile queue');
$billing->receive('paypal',$event,$headers);
$billing->receive('paypal',$event,$headers);
$billing->run();
$billing->run();
check($commerce->status($paidAccount)['payment_status']==='ready','verified settlement activates provisioning');
check($provider->captureRequests===1&&(int)sql('select count(*) from v_pbx_commerce_payments')->fetchColumn()===1,'only one capture and payment grant');
$saved=$billing->status($paidTenant,$commerce)['saved_payment'];
check($saved===['kind'=>'paypal','brand'=>null,'last_digits'=>null],'only safe payment method metadata is exposed');
check(!str_contains((string)sql('select encrypted_token from v_pbx_commerce_vault where tenant_uuid=?',[$paidTenant])->fetchColumn(),
    'fixture-wallet-token'),'payment token is encrypted at rest');
check($billing->status($otherTenant,$commerce)['saved_payment']===null,'another tenant cannot view the saved method');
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
if(isset($fake)){
    $engine=file_get_contents(dirname(__DIR__).'/app/pbx_setup/resources/switch/scripts/app/pbx_setup/index.lua');
    $dialplan=file_get_contents(dirname(__DIR__).'/app/switch/resources/scripts/app/xml_handler/resources/scripts/dialplan/dialplan.lua');
    check(preg_match('/\[\[(select p.domain_uuid, r.config.+?)\]\]/s',$engine,$sourceQuery)===1,'native source query');
    check(preg_match('/\[\[\s*(select plan.domain_uuid,plan.dialplan_xml\s+from v_pbx_porta_primary.+?)\]\]/s',$dialplan,$fragmentQuery)===1,'native ingress query');
    check(count(sql($fragmentQuery[1],['hostname'=>'lab','context'=>'ingress@lab.invalid'])->fetchAll())===3,'gateway context has three customer aliases');
    check(!sql($fragmentQuery[1],['hostname'=>'lab','context'=>'ingress@unrelated.invalid'])->fetchColumn(),'aliases excluded from other PBXs');
    $assigned=sql("select n.did,n.rule_uuid,n.target_domain,d.dialplan_xml from v_pbx_porta_numbers n join v_destinations t on t.destination_uuid=n.rule_uuid and t.domain_uuid=n.target_domain join v_dialplans d using(dialplan_uuid) where bundle_uuid is not null")->fetchAll(PDO::FETCH_ASSOC);
    check(count($assigned)===3&&$stock->status()['available']===7,'free and paid DIDs charged once');
    foreach($assigned as $row){
        $params=['domain'=>$row['target_domain'],'rule'=>$row['rule_uuid'],'did'=>$row['did']];
        check(!sql($sourceQuery[1],$params)->fetchColumn(),'pending activation refuses the call');
        sql('update v_pbx_commerce_subscriptions set runtime_ready=true where domain_uuid=?',[$row['target_domain']]);
        check(sql($sourceQuery[1],$params)->fetchColumn()===$platform,'active route uses the real master');
        check(!sql($sourceQuery[1],array_replace($params,['domain'=>$platform]))->fetchColumn(),'wrong domain cannot select an alias');
        sql('update v_pbx_commerce_subscriptions set runtime_ready=false where domain_uuid=?',[$row['target_domain']]);
        check(str_contains($row['dialplan_xml'],preg_quote($gw,'~'))&&str_contains($row['dialplan_xml'],'domain_uuid='.$row['target_domain']),'master ingress routes to client PBX');
        $r=json_decode(sql('select config from v_pbx_restore where domain_uuid=?',[$row['target_domain']])->fetchColumn(),true);
        $rule=current(array_filter($r['inbound_rules'],fn($v)=>$v['number']===$row['did']));
        check(!empty($rule['porta_primary'])&&$rule['office']['number']==='200','destination first extension');
    }
    check(sql('select target_domain from v_pbx_porta_numbers where did=?',['+27870000006'])->fetchColumn()===$freeStatus['domain_uuid'],'client choice retained');
    refused(fn()=>$commerce->chooseNumber($freeAccount['tenant_uuid'],null),'DomainException');
    sql("update v_pbx_commerce_subscriptions set preferred_did='+27870000006' where tenant_uuid=?",[$otherTenant]);
    check(isset($commerce->status($otherAccount)['choose_another_087']),'preference no longer available');
    $commerce->chooseNumber($otherTenant,null);
    check(!isset($commerce->status($otherAccount)['choose_another_087']),'choose next available');
    check($stock->sync($fake,456,$platform)['available']===10&&count($fake->bound)===17,'refill to ten and keep seven assignments');
}
$current=sql('select period_start,period_end from v_pbx_hosted_call_plans where domain_uuid=?',
    [$paidStatus['domain_uuid']])->fetch(PDO::FETCH_ASSOC);
$renewal=['mode'=>'saved','request_uuid'=>uuid(),'client_metadata_id'=>str_repeat('b',32)];
refused(fn()=>$billing->create($otherTenant,$commerce,$renewal),'DomainException');
$early=$billing->create($paidTenant,$commerce,$renewal);
check($early['state']==='paid'&&$early['amount_cents']===2495,'one-click top-up captures the selected plan');
check($early===$billing->create($paidTenant,$commerce,$renewal)&&$provider->checkoutRequests===2&&$provider->captureRequests===2,
    'early top-up retry cannot create or capture again');
$ledger=sql('select period_start,period_end from v_pbx_commerce_payments where tenant_uuid=? order by period_start',
    [$paidTenant])->fetchAll(PDO::FETCH_ASSOC);
check(count($ledger)===2&&$ledger[0]['period_end']===$ledger[1]['period_start']&&
    strtotime($ledger[1]['period_end'])-strtotime($ledger[1]['period_start'])===30*86400,
    'early top-up appends one uninterrupted 30-day period');
check($current===sql('select period_start,period_end from v_pbx_hosted_call_plans where domain_uuid=?',
    [$paidStatus['domain_uuid']])->fetch(PDO::FETCH_ASSOC),'early top-up never refreshes the currently available calling minutes');
check((int)sql('select count(*) from v_pbx_commerce_payments where tenant_uuid=?',[$otherTenant])->fetchColumn()===0,
    'other tenant received no billing benefit');
check($billing->remove($paidTenant)===['removed'=>true]&&$provider->tokens===[]&&
    $billing->status($paidTenant,$commerce)['saved_payment']===null,'forgetting the payment method removes the tenant token');
refused(fn()=>$billing->create($paidTenant,$commerce,array_replace($renewal,['request_uuid'=>uuid()])),'DomainException');

$fullOrder=$early['order_id'];
$capture=$provider->orders[$fullOrder]['purchase_units'][0]['payments']['captures'][0]['id'];
$link=['rel'=>'up','href'=>'https://api-m.sandbox.paypal.com/v2/payments/captures/'.$capture];
$refund=['id'=>'REFUND00001','amount'=>['currency_code'=>'USD','value'=>'24.95'],'links'=>[$link]];
$event=json_encode(['id'=>'WH-fixture-refund','event_type'=>'PAYMENT.CAPTURE.REFUNDED','resource'=>$refund],JSON_THROW_ON_ERROR);
$provider->refund=$refund+['status'=>'PENDING'];
$billing->receive('paypal',$event,$headers);
$billing->run();
check($commerce->status($paidAccount)['payment_status']==='active','pending refund does not suspend calling');
$provider->refund['status']='COMPLETED';
sql("update v_pbx_commerce_payment_inbox set next_attempt=now() where event_id='WH-fixture-refund'");
$billing->run();
check($commerce->status($paidAccount)['payment_status']==='suspended','verified full refund suspends the affected subscription');
check(sql('select active from v_pbx_hosted_call_plans where domain_uuid=?',[$paidStatus['domain_uuid']])->fetchColumn()===false,
    'refund disables native outbound');
check($commerce->status($freeAccount)['payment_status']==='active'&&$commerce->status($otherAccount)['payment_status']==='awaiting_inventory',
    'refund leaves unrelated accounts unchanged');
if(isset($fake)){
    $fake->wrongMaster=true;
    $candidate=$stock->choices()[0];
    $aliases=$fake->inbound;
    sql("update v_pbx_porta_numbers set verified_at=now()-interval '13 hours' where did=?",[$candidate]);
    refused(fn()=>$stock->sync($fake,456,$platform),'DomainException');
    check($stock->status()['review']===1&&!in_array($candidate,$stock->choices(),true)&&$aliases===$fake->inbound,
        'mismatched carrier master withheld without changing any alias');
    refused(fn()=>$stock->sync($fake,456,$platform),'DomainException');
    check(count($fake->owned)===17,'review stops further orders');
}
echo "$checks isolated hosted commerce checks passed.\n";
