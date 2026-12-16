<?php

require __DIR__.'/../resources/classes/pbx_tenants.php';
require __DIR__.'/../resources/classes/pbx_tenant_api.php';
require __DIR__.'/../resources/classes/pbx_commerce_paymento.php';

final class fixture_paymento extends pbx_commerce_paymento {
    public array $reply=[];
    public array $calls=[];
    protected function request(string $action,array $body): array {
        $this->calls[]=[$action,$body];
        return $this->reply;
    }
}

function ensure(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

function rejected(callable $action,string $message,string $type=RuntimeException::class): void {
    try { $action(); }
    catch (Throwable $error) {
        ensure($error instanceof $type,$message.' (wrong exception)');
        return;
    }
    throw new RuntimeException($message);
}

$secret='fictional-paymento-test-secret';
$token='7764123456abcdef1234567890abcdef';
$order='02000000-0000-4000-8000-000000000000';
$paymento=new fixture_paymento([
    'webhook_secret'=>$secret,
    'usd_cents'=>['free'=>1,'starter'=>2350,'pro'=>'4999'],
]);

ensure($paymento->price('starter')===['currency'=>'USD','amount_cents'=>2350],'configured USD price');
ensure($paymento->price('free')===null&&$paymento->price('pro')===null&&$paymento->price('unlimited-10')===null,'unapproved prices');
$paymento->reply=['success'=>true,'message'=>'','body'=>$token];
$invoice=$paymento->checkout('starter',2350,$order);
ensure($invoice===['id'=>$token,'url'=>'https://pay.paymento.io/'.$token],'hosted checkout identity');
[$action,$request]=$paymento->calls[0];
ensure($action==='request'&&$request['fiatCurrency']==='USD'&&$request['fiatAmount']==='23.50'&&
    $request['orderId']===$order&&$request['riskSpeed']===1,'documented request schema and exact amount');
ensure(!isset($request['tokenExpiryDate']),'a repeat request must keep the same invoice body');
ensure($paymento->checkout('starter',2350,$order)===$invoice&&$paymento->calls[0]===$paymento->calls[1],'stable request payload');
rejected(fn()=>$paymento->checkout('starter',2351,$order),'checkout accepted unapproved price',InvalidArgumentException::class);
$paymento->reply=['success'=>false,'message'=>'Mock HTTP 200 rejection','body'=>$token];
rejected(fn()=>$paymento->checkout('starter',2350,$order),'HTTP success requires successful provider response');
rejected(fn()=>pbx_commerce_paymento::checkoutUrl('https://pay.paymento.io.example/'.$token),'untrusted checkout URL');

$payload=['Token'=>$token,'PaymentId'=>'29270','OrderId'=>$order,'OrderStatus'=>7,'AdditionalData'=>[]];
$signed=static fn(string $body): array=>['X-HMAC-SHA256-Signature'=>strtoupper(hash_hmac('sha256',$body,$secret))];
$raw=json_encode($payload,JSON_THROW_ON_ERROR);
$event=$paymento->event($raw,$signed($raw));
ensure($event['type']==='payment.succeeded'&&$event['order_id']===$order&&$event['token']===$token,'signed local invoice binding');
$reencoded=json_encode($payload,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT);
ensure($paymento->event($reencoded,$signed($reencoded))['id']===$event['id'],'semantic retries share one event identifier');
rejected(fn()=>$paymento->event($reencoded,$signed($raw)),'signature must cover the original bytes',pbx_tenant_api_error::class);
rejected(fn()=>$paymento->event($raw,[]),'callback without signature',pbx_tenant_api_error::class);
foreach ([3=>'payment.pending',4=>'payment.expired',10=>'payment.refunded'] as $status=>$type) {
    $payload['OrderStatus']=$status;
    $raw=json_encode($payload,JSON_THROW_ON_ERROR);
    $notice=$paymento->event($raw,$signed($raw));
    ensure($notice['type']===$type&&$notice['id']!==$event['id'],'other signed statuses remain separate');
}

$approved=['success'=>true,'body'=>[
    'token'=>$token,'orderId'=>$order,'orderStatus'=>8,'additionalData'=>$request['additionalData'],
    'settlement'=>['requestedFiatAmount'=>23.50,'expectedCryptoAmount'=>0.80,'receivedCryptoAmount'=>0.80,'transactions'=>[
        ['status'=>3,'amount'=>0.10,'confirmations'=>4,'requiredConfirmations'=>4,'confirmedAt'=>'2026-12-01T10:00:00Z'],
        ['status'=>3,'amount'=>0.70,'confirmations'=>5,'requiredConfirmations'=>4,'confirmedAt'=>'2026-12-01T10:00:12Z'],
    ]],
]];
$paymento->reply=$approved;
$receipt=$paymento->verify($token,2350,$order);
ensure($receipt===['id'=>'paymento_'.$token,'paid_at'=>'2026-12-01T10:00:12+00:00'],'paid receipt is bound and anchored to confirmations');
ensure(end($paymento->calls)===['verify',['token'=>$token]],'verification is merchant API with the saved token');

$paymento->reply=$approved;
$paymento->reply['body']['settlement']['transactions'][1]['status']=2;
rejected(fn()=>$paymento->verify($token,2350,$order),'unconfirmed crypto cannot cover a shortfall');
$paymento->reply=$approved;
$paymento->reply['body']['settlement']['transactions'][1]['requiredConfirmations']=6;
rejected(fn()=>$paymento->verify($token,2350,$order),'insufficient confirmations');
$paymento->reply=$approved;
$paymento->reply['body']['settlement']['transactions'][1]['amount']=0.69;
rejected(fn()=>$paymento->verify($token,2350,$order),'shortfall despite approved order');
$paymento->reply=$approved;
$paymento->reply['body']['settlement']['requestedFiatAmount']=23.49;
rejected(fn()=>$paymento->verify($token,2350,$order),'wrong fiat amount');
$paymento->reply=$approved;
$paymento->reply['body']['additionalData'][0]['value']='EUR';
rejected(fn()=>$paymento->verify($token,2350,$order),'wrong fiat currency');
$paymento->reply=$approved;
$paymento->reply['body']['token']=str_repeat('a',32);
rejected(fn()=>$paymento->verify($token,2350,$order),'verified different token');
$paymento->reply=$approved;
$paymento->reply['body']['orderId']='01000000-0000-4000-8000-000000000000';
rejected(fn()=>$paymento->verify($token,2350,$order),'verified different registration');
$paymento->reply=$approved;
$paymento->reply['body']['orderStatus']=3;
ensure($paymento->verify($token,2350,$order)===null,'non-final provider status');
$paymento->reply['body']['orderStatus']=7;
ensure($paymento->verify($token,2350,$order)===null,'await Approve from Verify');
$paymento->reply['body']['orderStatus']=10;
$paymento->reply['success']=false;
ensure($paymento->verify($token,2350,$order)===null&&$paymento->verifyRefund($token,2350,$order),'authenticated full refund');
$paymento->reply['body']['orderStatus']=5;
ensure(!$paymento->verifyRefund($token,2350,$order),'cancellation is not a refund');

echo "PASS Paymento checkout, signed raw callbacks, exact USD/order verification, confirmed funds and full refunds\n";
