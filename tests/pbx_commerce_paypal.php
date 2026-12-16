<?php

if (PHP_SAPI!=='cli') exit(2);

require_once __DIR__.'/../resources/classes/pbx_tenants.php';
require_once __DIR__.'/../resources/classes/pbx_tenant_api.php';
require_once __DIR__.'/../resources/classes/pbx_commerce_paypal.php';

final class OfflinePayPal extends pbx_commerce_paypal {
    public array $requests=[];
    public array $replies=[];

    protected function exchange(string $method,string $path,array $headers,?string $body): array {
        $this->requests[]=compact('method','path','headers','body');
        if ($path==='/v1/oauth2/token') {
            if ($method!=='POST'||$body!=='grant_type=client_credentials'||!str_starts_with($headers[0],'Authorization: Basic '))
                throw new LogicException('Invalid OAuth request.');
            return ['access_token'=>'synthetic_oauth_token','token_type'=>'Bearer','expires_in'=>3600];
        }
        if (!in_array('Authorization: Bearer synthetic_oauth_token',$headers,true))
            throw new LogicException('Missing trusted OAuth credential.');
        $key=$method.' '.$path;
        if (empty($this->replies[$key])) throw new LogicException('Unexpected provider request '.$key);
        $result=array_shift($this->replies[$key]);
        if ($result instanceof RuntimeException) throw $result;
        return $result;
    }
}

function verify(bool $result,string $why): void {
    if (!$result) throw new LogicException($why);
}

function rejects(callable $action,string $why): void {
    try { $action(); }
    catch (RuntimeException|InvalidArgumentException) { return; }
    throw new LogicException($why);
}

$tenant='12345678-1111-4222-8333-123456789abc';
$reference='12345678-aaaa-4bbb-8ccc-123456789abc';
$orderId='ORDER12345678';
$captureId='CAPTURE123456';
$refundId='REFUND1234567';
$merchant='A2B3C4D5E6F7H';
$vault='paypal-wallet-1';
$customer='paypal-customer-1';
$orders='/v2/checkout/orders';
$orderPath=$orders.'/'.$orderId;
$lookup='GET '.$orderPath.'?fields=payment_source';
$cart='POST '.$orders;
$capturePath='POST '.$orderPath.'/capture';
$tokenLookup='GET /v3/vault/payment-tokens/'.$vault;

$settings=['environment'=>'sandbox','merchant_email'=>'ceo@openweb.co.za','merchant_id'=>$merchant,
    'client_id'=>'synthetic_client_id','client_secret'=>'synthetic_client_secret',
    'webhook_id'=>'syntheticWebhookId','prices_usd_cents'=>['starter'=>1995]];
$verified=['id'=>$orderId,'intent'=>'CAPTURE','status'=>'APPROVED','purchase_units'=>[[
    'reference_id'=>$reference,'custom_id'=>$reference,
    'payee'=>['merchant_id'=>$merchant,'email_address'=>'ceo@openweb.co.za'],
    'amount'=>['currency_code'=>'USD','value'=>'19.95'],
]]];
$paid=$verified;
$paid['status']='COMPLETED';
$paid['purchase_units'][0]['payments']['captures'][]=[
    'id'=>$captureId,'status'=>'COMPLETED','amount'=>['currency_code'=>'USD','value'=>'19.95'],
    'final_capture'=>true,'update_time'=>'2026-12-16T09:00:00.75+02:00',
];
$approvedUrl='https://www.sandbox.paypal.com/checkoutnow?token='.$orderId;
$created=['id'=>$orderId,'status'=>'PAYER_ACTION_REQUIRED','links'=>[['rel'=>'payer-action','href'=>$approvedUrl]]];
$api=new OfflinePayPal($settings);
verify($api->price('starter')===1995&&$api->price('free')===null&&!$api->walletVaultAvailable()&&$api->cardOptions()===null,
    'Only configured payment options are available.');
rejects(fn()=>$api->checkout('starter',1994,$reference),'A different checkout price was accepted.');
rejects(fn()=>$api->checkout('starter',1995,$reference,vaultWallet:true),'Wallet saving without explicit provider configuration was accepted.');
verify($api->requests===[],'Rejected request reached PayPal.');

$api->replies=[$cart=>[$created],$lookup=>[$verified,$paid,$paid],$capturePath=>[['id'=>$orderId]]];
$new=$api->checkout('starter',1995,$reference);
verify($new['id']===$orderId&&$new['url']===$approvedUrl,'The bank approval address was not passed through.');
$creation=json_decode($api->requests[1]['body'],true,16,JSON_THROW_ON_ERROR);
$purchase=$creation['purchase_units'][0];
$experience=$creation['payment_source']['paypal']['experience_context'];
verify($purchase['payee']['email_address']==='ceo@openweb.co.za'&&$purchase['custom_id']===$reference&&
    $purchase['reference_id']===$reference&&$purchase['amount']===['currency_code'=>'USD','value'=>'19.95']&&
    $experience['landing_page']==='GUEST_CHECKOUT'&&$experience['user_action']==='PAY_NOW'&&
    $experience['shipping_preference']==='NO_SHIPPING'&&!isset($creation['payment_source']['paypal']['attributes']),
    'Checkout payload is missing recipient, currency, amount, correlation or hosted guest instructions.');
$receipt=$api->capture($orderId,1995,$reference);
verify($receipt['status']==='COMPLETED'&&$receipt['capture_id']===$captureId&&$receipt['amount_cents']===1995&&
    $receipt['completed_at']==='2026-12-16T07:00:00Z','The completed capture was not verified.');
$api->capture($orderId,1995,$reference);
$posts=array_values(array_filter($api->requests,fn($request)=>$request['method']==='POST'));
verify(count($posts)===3&&$posts[2]['body']==='{}','A completed payment was captured twice.');
$getId=static fn(array $request): string=>implode('',array_filter($request['headers'],
    fn($header)=>str_starts_with($header,'PayPal-Request-Id: ')));
verify($getId($posts[1])!==''&&$getId($posts[1])!==$getId($posts[2]),'Idempotency keys are missing or reused across phases.');

$bad=$verified;
$bad['purchase_units'][0]['payee']['merchant_id']='B2B3C4D5E6F7H';
$wrongAmount=$verified;
$wrongAmount['purchase_units'][0]['amount']['value']='19.94';
$wrongReference=$verified;
$wrongReference['purchase_units'][0]['custom_id']=$tenant;
$api->replies=[$lookup=>[$bad,$wrongAmount,$wrongReference]];
$before=count($api->requests);
foreach (['merchant','amount','tenant correlation'] as $test) {
    rejects(fn()=>$api->capture($orderId,1995,$reference),'Accepted mismatched '.$test);
}
verify(count($api->requests)===$before+3,'An untrusted order reached capture.');
$pending=$paid;
$pending['purchase_units'][0]['payments']['captures'][0]['status']='PENDING';
$api->replies=[$lookup=>[$pending,$verified,$paid],$capturePath=>[new RuntimeException('Lost response')]];
verify($api->capture($orderId,1995,$reference)['status']==='PENDING','Pending payment was mistaken for paid.');
verify($api->capture($orderId,1995,$reference)['status']==='COMPLETED','Lost capture response did not recover.');
$redirect=$created;
$redirect['links'][0]['href']='https://www.sandbox.paypal.com.invalid/checkoutnow?token='.$orderId;
$api->replies=[$cart=>[$redirect]];
rejects(fn()=>$api->checkout('starter',1995,$reference),'An unverified approval site was accepted.');

$wallet=new OfflinePayPal($settings+['wallet_vault_enabled'=>true,'card_fields_enabled'=>true,'fraudnet_source'=>'OpenWebFixture']);
verify($wallet->walletOptions()===['fraudnet_source'=>'OpenWebFixture','sandbox'=>true]&&
    !(new OfflinePayPal($settings+['wallet_vault_enabled'=>true]))->walletVaultAvailable(),
    'The wallet option requires a configured FraudNet source.');
$walletToken=['id'=>$vault,'customer'=>['id'=>$customer,'merchant_customer_id'=>$tenant],
    'payment_source'=>['paypal'=>['email_address'=>'payer@example.test']]];
$wallet->replies=[$cart=>[$created,$created],$tokenLookup=>[$walletToken,$walletToken,$walletToken]];
$wallet->checkout('starter',1995,$reference,merchantCustomer:$tenant,vaultWallet:true);
$source=json_decode($wallet->requests[1]['body'],true,16,JSON_THROW_ON_ERROR)['payment_source']['paypal'];
verify($source['attributes']['customer']['merchant_customer_id']===$tenant&&
    $source['attributes']['vault']===['store_in_vault'=>'ON_SUCCESS','usage_type'=>'MERCHANT','customer_type'=>'CONSUMER']&&
    $source['experience_context']['landing_page']==='LOGIN','Saving a wallet did not bind the tenant and ask for sign-in.');
rejects(fn()=>$wallet->checkout('starter',1995,$reference,vaultToken:$vault,
    vaultCustomer:$customer,vaultKind:'paypal'),'Saved wallet checkout accepted no RDA data.');
rejects(fn()=>$wallet->checkout('starter',1995,$reference,vaultToken:$vault,
    vaultCustomer:$customer,merchantCustomer:$reference,vaultKind:'paypal',clientMetadataId:'valid-fixture-metadata'),
    'A wallet belonging to another tenant could be charged.');
$wallet->checkout('starter',1995,$reference,vaultToken:$vault,vaultCustomer:$customer,
    merchantCustomer:$tenant,vaultKind:'paypal',clientMetadataId:'valid-fixture-metadata');
$request=end($wallet->requests);
$source=json_decode($request['body'],true,16,JSON_THROW_ON_ERROR)['payment_source']['paypal'];
verify($source['vault_id']===$vault&&in_array('PayPal-Client-Metadata-Id: valid-fixture-metadata',$request['headers'],true),
    'The saved wallet or required RDA ID was missing from the request.');
$method=$wallet->vaultToken($vault,$customer,$tenant);
verify($method['kind']==='paypal'&&$method['last_digits']===null&&$method['brand']===null&&
    $method['merchant_customer_id']===$tenant&&!str_contains(json_encode($method),'@example.test'),
    'Wallet metadata exposed private payer details or lost tenant binding.');

$wallet->replies=[$cart=>[['id'=>$orderId,'status'=>'CREATED']]];
verify($wallet->checkout('starter',1995,$reference,card:true,saveCard:true,merchantCustomer:$tenant)['url']===null,
    'An SDK-backed card checkout required an unnecessary PayPal redirect.');
$request=end($wallet->requests);
$source=json_decode($request['body'],true,16,JSON_THROW_ON_ERROR)['payment_source']['card'];
verify($source['attributes']['verification']['method']==='SCA_WHEN_REQUIRED'&&
    $source['attributes']['vault']['store_in_vault']==='ON_SUCCESS','CardFields omitted 3DS or opt-in vault policy.');

$verification='POST /v1/notifications/verify-webhook-signature';
$headers=['PayPal-Auth-Algo'=>'SHA256withRSA','PayPal-Transmission-Id'=>'synthetic-message',
    'PayPal-Cert-Url'=>'https://api.paypal.com.invalid/v1/notifications/certs/CERT-fixture',
    'PayPal-Transmission-Sig'=>'eGVhbXBsZS1zaWduYXR1cmU=','PayPal-Transmission-Time'=>'2026-12-16T09:00:00Z'];
$raw='{"id":"WH-fixture-first","event_type":"PAYMENT.CAPTURE.REFUNDED","resource":{"id":"'.$refundId.'", "amount":'.
    '{"currency_code":"USD","value":"1.95"},"links":[{"rel":"up","href":'.
    '"https://api-m.sandbox.paypal.com/v2/payments/captures/'.$captureId.'"}]}}';
$before=count($api->requests);
rejects(fn()=>$api->event($raw,$headers),'An unverified certificate URL was accepted.');
verify(count($api->requests)===$before,'An unverified certificate URL reached webhook verification.');
$headers['PayPal-Cert-Url']='https://api.sandbox.paypal.com/v1/notifications/certs/CERT-fixture';
$api->replies=[$verification=>[['verification_status'=>'FAILURE'],['verification_status'=>'SUCCESS']]];
rejects(fn()=>$api->event($raw,$headers),'An invalid PayPal signature was accepted.');
$event=$api->event($raw,$headers);
$request=end($api->requests);
verify(str_ends_with($request['body'],'"webhook_event":'.$raw.'}')&&$event['capture_id']===$captureId&&
    $event['refund_id']===$refundId,'Webhook verification changed the signed JSON or lost correlation.');
$refund=['id'=>$refundId,'status'=>'COMPLETED','amount'=>['currency_code'=>'USD','value'=>'1.95'],
    'links'=>[['rel'=>'up','href'=>'https://api-m.sandbox.paypal.com/v2/payments/captures/'.$captureId]]];
$api->replies=[$lookup=>[$paid,$paid,$paid],'GET /v2/payments/refunds/'.$refundId=>[$refund,
    array_replace($refund,['status'=>'PENDING'])]];
$adjustment=$api->adjustment($event,$orderId,$captureId,1995,$reference);
verify($adjustment['status']==='COMPLETED'&&$adjustment['amount_cents']===195&&$adjustment['full']===false,
    'The partial refund was not reconciled.');
verify($api->adjustment($event,$orderId,$captureId,1995,$reference)['status']==='PENDING',
    'A pending refund was accepted as completed.');
$reversal=['type'=>'PAYMENT.CAPTURE.REVERSED','capture_id'=>$captureId,'amount_cents'=>1995];
verify($api->adjustment($reversal,$orderId,$captureId,1995,$reference)['status']==='REVERSED',
    'The signed reversal could not be reconciled.');
rejects(fn()=>$api->adjustment(array_replace($reversal,['capture_id'=>'UNKNOWN0000']),$orderId,$captureId,1995,$reference),
    'A reversal for a different capture was accepted.');

$wallet->replies=[$tokenLookup=>[$walletToken],'DELETE /v3/vault/payment-tokens/'.$vault=>[[]]];
$wallet->deleteVault($vault,$customer,$tenant);
$deletion=end($wallet->requests);
verify($deletion['method']==='DELETE'&&$deletion['path']==='/v3/vault/payment-tokens/'.$vault,
    'The verified token was not deleted through PayPal.');
echo "PayPal offline OAuth, checkout, capture, wallet, signature, refund, reversal and deletion verified.\n";
