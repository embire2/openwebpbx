<?php

/** Paymento hosted invoices and authenticated, exact-order reconciliation. */
class pbx_commerce_paymento {
    private const API = 'https://api.paymento.io/v1/payment/';
    private const HOSTED = 'https://pay.paymento.io/';
    private const RETURN_URL = 'https://openwebpbx.com/signup?checkout=returned';
    private const MAX_CENTS = 100000000;
    private const STATUSES = [
        0=>'payment.pending', 1=>'payment.pending', 2=>'payment.pending', 3=>'payment.pending',
        4=>'payment.expired', 5=>'payment.expired', 7=>'payment.succeeded', 8=>'payment.succeeded',
        9=>'payment.expired', 10=>'payment.refunded',
    ];

    public function __construct(private array $config) {}

    public static function configured(): ?self {
        $file=dirname(config::find()).'/openweb-paymento.json';
        if (is_link($file)||!is_file($file)||!is_readable($file)||filesize($file)>16384) return null;
        if (PHP_OS_FAMILY==='Linux'&&(fileowner($file)!==0||(fileperms($file)&0037)!==0)) return null;
        try { $config=json_decode(file_get_contents($file),true,8,JSON_THROW_ON_ERROR); }
        catch (JsonException) { return null; }
        if (!is_array($config)||!is_string($config['api_key']??null)||
            !preg_match('/^[\x21-\x7e]{16,256}$/D',$config['api_key'])||
            !is_string($config['webhook_secret']??null)||
            !preg_match('/^[\x21-\x7e]{16,512}$/D',$config['webhook_secret'])||
            !is_array($config['usd_cents']??null)) return null;
        return new self($config);
    }

    public function price(string $plan): ?array {
        $cents=$this->config['usd_cents'][$plan]??null;
        if ($plan==='free'||!is_int($cents)||$cents<1||$cents>self::MAX_CENTS) return null;
        return ['currency'=>'USD','amount_cents'=>$cents];
    }

    private static function token(mixed $value): bool {
        return is_string($value)&&preg_match('/^[A-Za-z0-9_-]{16,128}$/D',$value)===1;
    }

    private static function order(mixed $value): bool {
        return is_string($value)&&preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$value)===1;
    }

    public static function checkoutUrl(mixed $url): string {
        if (!is_string($url)||!str_starts_with($url,self::HOSTED)||!self::token(substr($url,strlen(self::HOSTED))))
            throw new RuntimeException('Paymento did not return a valid checkout address.');
        return $url;
    }

    protected function request(string $action,array $body): array {
        $curl=curl_init(self::API.$action);
        if (!$curl) throw new RuntimeException('Paymento connection is unavailable.');
        $reply='';
        curl_setopt_array($curl,[
            CURLOPT_HTTPHEADER=>['Api-Key: '.$this->config['api_key'],'Accept: application/json','Content-Type: application/json'],
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_CONNECTTIMEOUT=>4, CURLOPT_TIMEOUT=>12, CURLOPT_POST=>true,
            CURLOPT_POSTFIELDS=>json_encode($body,JSON_THROW_ON_ERROR),
            CURLOPT_WRITEFUNCTION=>static function($handle,string $part)use(&$reply):int {
                if (strlen($reply)+strlen($part)>1048576) return 0;
                $reply.=$part;
                return strlen($part);
            },
        ]);
        try {
            $ok=curl_exec($curl);
            $status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        } finally { curl_close($curl); }
        if (!$ok||$status<200||$status>=300) throw new RuntimeException('Paymento could not complete this request.');
        $response=json_decode($reply,true,24,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);
        if (!is_array($response)||!is_bool($response['success']??null)||!array_key_exists('body',$response))
            throw new RuntimeException('Paymento returned an invalid response.');
        return $response;
    }

    public function checkout(string $plan,int $usdCents,string $requestId): array {
        if (!self::order($requestId)||($this->price($plan)['amount_cents']??null)!==$usdCents)
            throw new InvalidArgumentException('Choose an approved USD checkout price for this plan.');
        $amount=intdiv($usdCents,100).'.'.str_pad((string)($usdCents%100),2,'0',STR_PAD_LEFT);
        $response=$this->request('request',[
            'fiatAmount'=>$amount,
            'fiatCurrency'=>'USD',
            'returnUrl'=>self::RETURN_URL,
            'orderId'=>$requestId,
            'riskSpeed'=>1,
            'additionalData'=>[
                ['key'=>'openweb-currency','value'=>'USD'],
                ['key'=>'openweb-amount-cents','value'=>(string)$usdCents],
            ],
        ]);
        $token=$response['body']??null;
        if (($response['success']??null)!==true||!self::token($token))
            throw new RuntimeException('Paymento could not create an invoice for this checkout.');
        return ['id'=>$token,'url'=>self::HOSTED.$token];
    }

    public function event(string $raw,array $headers): array {
        $signature=array_change_key_case($headers,CASE_LOWER)['x-hmac-sha256-signature']??null;
        if (!is_string($signature)||!preg_match('/^[A-F0-9]{64}$/D',$signature)||strlen($raw)>131072||
            !hash_equals(strtoupper(hash_hmac('sha256',$raw,$this->config['webhook_secret'])),$signature))
            throw new pbx_tenant_api_error(401,'invalid_signature','The Paymento callback signature is invalid.');
        $event=json_decode($raw,true,16,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);
        if (!is_array($event)) throw new InvalidArgumentException('Invalid Paymento callback.');
        $token=$event['Token']??null;
        $order=$event['OrderId']??null;
        $status=$event['OrderStatus']??null;
        $paymentId=$event['PaymentId']??null;
        if (!self::token($token)||!self::order($order)||!is_int($status)||!isset(self::STATUSES[$status])||
            (!is_string($paymentId)&&!is_int($paymentId))||!preg_match('/^[1-9][0-9]{0,19}$/D',(string)$paymentId))
            throw new InvalidArgumentException('Invalid Paymento callback.');
        return ['id'=>'paymento_'.hash('sha256',$token."\n".$paymentId."\n".$status),
            'type'=>self::STATUSES[$status],'order_id'=>$order,'token'=>$token];
    }

    private function verifiedOrder(string $token,int $usdCents,string $requestId): array {
        if (!self::token($token)||!self::order($requestId)||$usdCents<1||$usdCents>self::MAX_CENTS)
            throw new InvalidArgumentException('Invalid saved Paymento invoice.');
        $response=$this->request('verify',['token'=>$token]);
        $body=$response['body']??null;
        if (!is_array($body)||($body['token']??null)!==$token||($body['orderId']??null)!==$requestId||
            !is_int($body['orderStatus']??null)||!isset(self::STATUSES[$body['orderStatus']]))
            throw new RuntimeException('Paymento did not verify this invoice identity.');
        // Verify echoes the metadata created by this server. The settlement
        // schema provides the requested fiat amount independently of it.
        $metadata=$body['additionalData']??null;
        if (!is_array($metadata)||!array_is_list($metadata)) throw new RuntimeException('Paymento did not verify this invoice price.');
        $price=[];
        foreach ($metadata as $pair) {
            $key=is_array($pair)?($pair['key']??null):null;
            if (!in_array($key,['openweb-currency','openweb-amount-cents'],true)) continue;
            if (array_key_exists($key,$price)) throw new RuntimeException('Paymento did not verify this invoice price.');
            $price[$key]=$pair['value']??null;
        }
        if (($price['openweb-currency']??null)!=='USD'||($price['openweb-amount-cents']??null)!==(string)$usdCents)
            throw new RuntimeException('Paymento did not verify this invoice price.');
        return $response;
    }

    private static function verifyFiat(mixed $settlement,int $usdCents): void {
        $amount=is_array($settlement)?($settlement['requestedFiatAmount']??null):null;
        if ((!is_int($amount)&&!is_float($amount))||(float)$amount!==(float)($usdCents/100))
            throw new RuntimeException('Paymento did not verify this invoice amount.');
    }

    public function verify(string $providerToken,int $usdCents,string $requestId): ?array {
        $response=$this->verifiedOrder($providerToken,$usdCents,$requestId);
        if ($response['body']['orderStatus']!==8||($response['success']??null)!==true) return null;
        $settlement=$response['body']['settlement']??null;
        self::verifyFiat($settlement,$usdCents);
        $expected=$settlement['expectedCryptoAmount']??null;
        $transactions=$settlement['transactions']??null;
        if ((!is_int($expected)&&!is_float($expected))||!is_finite((float)$expected)||$expected<=0||
            !is_array($transactions)||!array_is_list($transactions))
            throw new RuntimeException('Paymento did not return confirmed funds for this invoice.');
        $confirmed=0.0;
        $completed=0;
        $paidAt=null;
        foreach ($transactions as $transaction) {
            if (!is_array($transaction)||($transaction['status']??null)!==3) continue;
            $amount=$transaction['amount']??null;
            if ((!is_int($amount)&&!is_float($amount))||!is_finite((float)$amount)||$amount<=0) continue;
            $actual=$transaction['confirmations']??null;
            $required=$transaction['requiredConfirmations']??null;
            if (is_int($actual)&&is_int($required)&&$actual<$required) continue;
            $confirmed+=(float)$amount;
            $completed++;
            $stamp=$transaction['confirmedAt']??null;
            if (!is_string($stamp)||!preg_match('/^[0-9T:.+Z-]{20,40}$/D',$stamp)) continue;
            $parsed=strtotime($stamp);
            if ($parsed!==false&&$parsed<=time()+60&&($paidAt===null||$parsed>$paidAt)) $paidAt=$parsed;
        }
        // Paymento serializes crypto quantities as doubles. Allow only the
        // rounding from summing posted values, never its merchant tolerance.
        $roundoff=PHP_FLOAT_EPSILON*max($confirmed,$expected)*$completed;
        if (!$completed||!is_finite($confirmed)||$confirmed+$roundoff<$expected)
            throw new RuntimeException('Paymento did not return the full confirmed funds for this invoice.');
        return ['id'=>'paymento_'.$providerToken,'paid_at'=>gmdate(DATE_ATOM,$paidAt??time())];
    }

    public function verifyRefund(string $providerToken,int $usdCents,string $requestId): bool {
        $response=$this->verifiedOrder($providerToken,$usdCents,$requestId);
        if ($response['body']['orderStatus']!==10) return false;
        self::verifyFiat($response['body']['settlement']??null,$usdCents);
        return true;
    }
}
