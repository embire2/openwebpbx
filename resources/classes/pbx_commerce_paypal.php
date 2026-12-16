<?php

/** PayPal Orders v2 prepaid checkout and authenticated payment reconciliation. */
class pbx_commerce_paypal {
    private const MERCHANT_EMAIL = 'ceo@openweb.co.za';
    private const RETURN_URL = 'https://openwebpbx.com/signup?paypal=returned';
    private const CANCEL_URL = 'https://openwebpbx.com/signup?paypal=cancelled';
    private const ORDER_PATH = '/v2/checkout/orders';
    private const TOKEN_PATH = '/v3/vault/payment-tokens/';
    private ?string $accessToken = null;
    private int $accessTokenUntil = 0;

    public function __construct(private array $config) {}

    public static function configured(): ?self {
        $file=dirname(config::find()).'/openweb-paypal.json';
        if (is_link($file)||!is_file($file)||!is_readable($file)||filesize($file)>16384) return null;
        if (PHP_OS_FAMILY==='Linux'&&(fileowner($file)!==0||(fileperms($file)&0037)!==0)) return null;
        try { $data=json_decode(file_get_contents($file),true,8,JSON_THROW_ON_ERROR); }
        catch (JsonException) { return null; }
        if (!is_array($data)||!in_array($data['environment']??null,['live','sandbox'],true)||
            ($data['environment']==='sandbox'&&pbx_paths::host()==='call.openweb.co.za')||
            ($data['merchant_email']??null)!==self::MERCHANT_EMAIL||
            !self::valid($data['merchant_id']??null,'/^[2-9A-HJ-NP-Z]{13}$/D')||
            !self::valid($data['webhook_id']??null,'/^[A-Za-z0-9]{8,64}$/D')||
            !self::valid($data['client_id']??null,'/^[A-Za-z0-9_-]{16,256}$/D')||
            !self::valid($data['client_secret']??null,'/^[A-Za-z0-9_-]{16,256}$/D')||
            !is_array($data['prices_usd_cents']??null)) return null;
        return new self($data);
    }

    public function price(string $plan): ?int {
        $price=$this->config['prices_usd_cents'][$plan]??null;
        return is_int($price)&&$price>0&&$price<=10000000?$price:null;
    }

    public function cardOptions(): ?array {
        return ($this->config['card_fields_enabled']??false)===true?['client_id'=>$this->config['client_id']]:null;
    }

    public function walletVaultAvailable(): bool {
        return $this->walletOptions()!==null;
    }

    public function walletOptions(): ?array {
        $source=$this->config['fraudnet_source']??null;
        if (($this->config['wallet_vault_enabled']??false)!==true||!self::valid($source,'/^[A-Za-z0-9_-]{1,32}$/D'))
            return null;
        return ['fraudnet_source'=>$source,'sandbox'=>$this->config['environment']==='sandbox'];
    }

    public function publicOptions(): array {
        return ['client_id'=>$this->cardOptions()['client_id']??null,
            'wallet_vault'=>$this->walletVaultAvailable(), 'sandbox'=>$this->config['environment']==='sandbox',
            'fraudnet_source'=>$this->walletOptions()['fraudnet_source']??null];
    }

    public function checkout(string $plan,int $usdCents,string $requestId,bool $card=false,
        bool $saveCard=false,?string $vaultToken=null,?string $vaultCustomer=null,
        ?string $merchantCustomer=null,bool $vaultWallet=false,?string $vaultKind=null,
        ?string $clientMetadataId=null): array {
        $this->requireRequestId($requestId);
        if ($this->price($plan)!==$usdCents||!self::valid($plan,'/^[a-z0-9-]{1,32}$/D'))
            throw new InvalidArgumentException('That PayPal checkout price is unavailable.');
        if ($merchantCustomer!==null) $this->requireRequestId($merchantCustomer);
        if ($card&&$this->cardOptions()===null||$saveCard&&!$card||$vaultWallet&&($card||!$this->walletVaultAvailable()))
            throw new InvalidArgumentException('That PayPal payment option is unavailable.');
        if ($clientMetadataId!==null&&!self::valid($clientMetadataId,'/^[A-Za-z0-9-{}(),]{1,68}$/D'))
            throw new InvalidArgumentException('Invalid PayPal client metadata.');
        if ($vaultToken!==null) {
            $vaultKind=$vaultKind??($card?'card':'paypal');
            if ($saveCard||$vaultWallet||($vaultKind==='card')!==$card||
                ($vaultKind==='paypal'&&!$this->walletVaultAvailable())||!in_array($vaultKind,['card','paypal'],true))
                throw new InvalidArgumentException('That saved payment option is unavailable.');
            if ($vaultKind==='paypal'&&$clientMetadataId===null)
                throw new InvalidArgumentException('PayPal requires device verification for a saved wallet.');
            $saved=$this->vaultToken($vaultToken,$vaultCustomer??'',$merchantCustomer);
            if ($saved['kind']!==$vaultKind) throw new RuntimeException('PayPal returned a different saved payment type.');
        }

        $sourceName=$card?'card':'paypal';
        $experience=['return_url'=>self::RETURN_URL,'cancel_url'=>self::CANCEL_URL];
        if (!$card) {
            $experience+=['shipping_preference'=>'NO_SHIPPING','user_action'=>'PAY_NOW',
                'landing_page'=>$vaultWallet?'LOGIN':'GUEST_CHECKOUT','payment_method_preference'=>'IMMEDIATE_PAYMENT_REQUIRED'];
        }
        $source=['experience_context'=>$experience];
        if ($card) $source['attributes']['verification']=['method'=>'SCA_WHEN_REQUIRED'];
        if ($vaultToken!==null) {
            $source['vault_id']=$vaultToken;
            if ($card) $source['stored_credential']=[
                'payment_initiator'=>'CUSTOMER','payment_type'=>'ONE_TIME','usage'=>'SUBSEQUENT',
            ];
        }
        if ($saveCard||$vaultWallet) {
            $source['attributes']['vault']=['store_in_vault'=>'ON_SUCCESS'];
            if ($vaultWallet) $source['attributes']['vault']+=['usage_type'=>'MERCHANT','customer_type'=>'CONSUMER'];
            if ($merchantCustomer!==null) $source['attributes']['customer']=['merchant_customer_id'=>$merchantCustomer];
        }

        $reply=$this->request('POST',self::ORDER_PATH,[
            'intent'=>'CAPTURE',
            'purchase_units'=>[[
                'reference_id'=>$requestId,
                'custom_id'=>$requestId,
                'description'=>'OpenWebPBX monthly service ('.$plan.')',
                'payee'=>['email_address'=>self::MERCHANT_EMAIL],
                'amount'=>['currency_code'=>'USD','value'=>sprintf('%d.%02d',intdiv($usdCents,100),$usdCents%100)],
            ]],
            'payment_source'=>[$sourceName=>$source],
        ],$this->idempotency('create',$requestId),$clientMetadataId);
        $orderId=$this->requireOrderId($reply['id']??null);
        $status=$reply['status']??null;
        if (!in_array($status,['CREATED','SAVED','PAYER_ACTION_REQUIRED','APPROVED','COMPLETED'],true))
            throw new RuntimeException('PayPal checkout did not start.');
        $url=$this->approvalUrl($reply['links']??[],$orderId);
        if ($url===null&&(!$card||$vaultToken!==null)&&!in_array($status,['APPROVED','COMPLETED'],true))
            throw new RuntimeException('PayPal checkout needs a verified approval address.');
        return ['id'=>$orderId,'url'=>$url,'status'=>$status];
    }

    public function order(string $orderId,int $usdCents,string $requestId): array {
        $this->requireOrderId($orderId);
        $this->requireRequestId($requestId);
        return $this->verifiedOrder($this->request('GET',self::ORDER_PATH.'/'.$orderId.'?fields=payment_source'),
            $orderId,$usdCents,$requestId);
    }

    public function capture(string $orderId,int $usdCents,string $requestId): array {
        $prior=$this->order($orderId,$usdCents,$requestId);
        if ($prior['status']!=='APPROVED'||$prior['capture_id']!==null) return $prior;
        try {
            $this->request('POST',self::ORDER_PATH.'/'.$orderId.'/capture',(object)[],
                $this->idempotency('capture',$requestId));
        } catch (RuntimeException $error) {
            $recovered=$this->order($orderId,$usdCents,$requestId);
            if ($recovered['capture_id']===null) throw $error;
            return $recovered;
        }
        return $this->order($orderId,$usdCents,$requestId);
    }

    private function verifiedOrder(array $data,string $orderId,int $usdCents,string $requestId): array {
        $units=$data['purchase_units']??null;
        $unit=is_array($units)&&array_is_list($units)&&count($units)===1?$units[0]:null;
        if (($data['id']??null)!==$orderId||($data['intent']??null)!=='CAPTURE'||!is_array($unit)||
            ($unit['reference_id']??null)!==$requestId||($unit['custom_id']??null)!==$requestId||
            ($unit['payee']['merchant_id']??null)!==$this->config['merchant_id']||
            ($unit['payee']['email_address']??null)!==self::MERCHANT_EMAIL||
            $usdCents<=0||self::cents($unit['amount']??null)!==$usdCents)
            throw new RuntimeException('PayPal could not verify the order reference, amount or recipient.');
        $status=$data['status']??null;
        if (!in_array($status,['CREATED','SAVED','PAYER_ACTION_REQUIRED','APPROVED','VOIDED','COMPLETED'],true))
            throw new RuntimeException('PayPal returned an unknown order state.');
        $result=['id'=>$orderId,'capture_id'=>null,'status'=>$status,'completed_at'=>null,
            'amount_cents'=>$usdCents,'vault'=>null,'vault_pending'=>false,
            'url'=>$this->approvalUrl($data['links']??[],$orderId)];
        $captures=$unit['payments']['captures']??[];
        if ($captures===[]&&$status!=='COMPLETED') return $result;
        if (!is_array($captures)||!array_is_list($captures)||count($captures)!==1)
            throw new RuntimeException('PayPal did not return a single capture.');
        $capture=$captures[0];
        $captureStatus=$capture['status']??null;
        if (($capture['final_capture']??null)!==true||self::cents($capture['amount']??null)!==$usdCents||
            !in_array($captureStatus,['COMPLETED','PENDING','DECLINED','FAILED','REFUNDED','PARTIALLY_REFUNDED'],true)||
            ($captureStatus==='COMPLETED'&&$status!=='COMPLETED'))
            throw new RuntimeException('PayPal could not verify the captured payment.');
        $result['capture_id']=$this->requireOrderId($capture['id']??null);
        $result['status']=$captureStatus;
        if ($captureStatus==='COMPLETED') {
            $result['completed_at']=self::utc($capture['update_time']??$capture['create_time']??null);
            if ($result['completed_at']===null) throw new RuntimeException('PayPal did not return the capture time.');
            foreach (['card','paypal'] as $kind) {
                $details=$data['payment_source'][$kind]??[];
                $vault=$details['attributes']['vault']??[];
                if (($vault['status']??null)==='VAULTED') {
                    $customer=$vault['customer']['id']??$details['attributes']['customer']['id']??null;
                    try {
                        $token=$this->vaultToken($this->requireVaultId($vault['id']??null),$this->requireVaultId($customer));
                        if ($token['kind']===$kind) $result['vault']=$token;
                    } catch (RuntimeException|InvalidArgumentException) {
                        // A completed capture is independent of payment-token availability.
                        $result['vault_pending']=true;
                    }
                }
                if (($vault['status']??null)==='APPROVED') $result['vault_pending']=true;
            }
        }
        return $result;
    }

    public function vaultToken(string $id,string $customerId,?string $merchantCustomer=null): array {
        $this->requireVaultId($id);
        $this->requireVaultId($customerId);
        if ($merchantCustomer!==null) $this->requireRequestId($merchantCustomer);
        $data=$this->request('GET',self::TOKEN_PATH.rawurlencode($id));
        $source=$data['payment_source']??[];
        $card=is_array($source['card']??null);
        $wallet=is_array($source['paypal']??null);
        $providerCustomer=$data['customer']['merchant_customer_id']??null;
        if (($data['id']??null)!==$id||($data['customer']['id']??null)!==$customerId||$card===$wallet||
            ($merchantCustomer!==null&&$providerCustomer!==$merchantCustomer))
            throw new RuntimeException('PayPal could not match that saved payment method.');
        $brand=$card?($source['card']['brand']??null):null;
        $lastDigits=$card?($source['card']['last_digits']??null):null;
        return ['id'=>$id,'customer_id'=>$customerId,'kind'=>$card?'card':'paypal',
            'merchant_customer_id'=>self::valid($providerCustomer,'/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D')?$providerCustomer:null,
            'brand'=>self::valid($brand,'/^[A-Z0-9 _-]{1,24}$/D')?$brand:null,
            'last_digits'=>self::valid($lastDigits,'/^\d{4}$/D')?$lastDigits:null];
    }

    public function deleteVault(string $id,string $customerId,?string $merchantCustomer=null): void {
        $this->vaultToken($id,$customerId,$merchantCustomer);
        $this->request('DELETE',self::TOKEN_PATH.rawurlencode($id));
    }

    public function event(string $raw,array $headers): array {
        $headers=array_change_key_case($headers,CASE_LOWER);
        $verification=[];
        foreach (['auth_algo','cert_url','transmission_id','transmission_sig','transmission_time'] as $key) {
            $value=$headers['paypal-'.str_replace('_','-',$key)]??null;
            if (!self::valid($value,'/^[\x21-\x7e]{1,2048}$/D')) $this->invalidSignature();
            $verification[$key]=$value;
        }
        if (strlen($raw)>131072||!$this->providerApiLink($verification['cert_url'],'/v1/notifications/certs/CERT-[A-Za-z0-9-]+')||
            !self::valid($verification['auth_algo'],'/^[A-Za-z0-9-]{4,32}$/D')||
            self::utc($verification['transmission_time'])===null) $this->invalidSignature();
        $body=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if (!is_array($body)||!self::valid($body['id']??null,'/^[A-Za-z0-9-]{8,96}$/D')||
            !self::valid($body['event_type']??null,'/^[A-Z0-9.-]{4,96}$/D')||!is_array($body['resource']??null))
            throw new InvalidArgumentException('Invalid PayPal event.');
        $verification['webhook_id']=$this->config['webhook_id'];
        $prefix=json_encode($verification,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        $verified=$this->request('POST','/v1/notifications/verify-webhook-signature',
            substr($prefix,0,-1).',"webhook_event":'.$raw.'}');
        if (($verified['verification_status']??null)!=='SUCCESS') $this->invalidSignature();

        $type=$body['event_type'];
        $resource=$body['resource'];
        $related=$resource['supplementary_data']['related_ids']??[];
        $orderId=$related['order_id']??$this->linkedId($resource,'up',self::ORDER_PATH);
        $captureId=$related['capture_id']??$this->linkedId($resource,'up','/v2/payments/captures');
        $refundId=null;
        $vaultId=null;
        $vaultCustomer=null;
        $vaultMerchantCustomer=null;
        if (str_starts_with($type,'CHECKOUT.ORDER.')) $orderId=$resource['id']??null;
        if (str_starts_with($type,'PAYMENT.CAPTURE.')) {
            if ($type==='PAYMENT.CAPTURE.REFUNDED') $refundId=$resource['id']??null;
            else $captureId=$resource['id']??null;
        }
        if (in_array($type,['VAULT.PAYMENT-TOKEN.CREATED','VAULT.PAYMENT-TOKEN.DELETED'],true)) {
            $vaultId=$this->requireVaultId($resource['id']??null);
            $vaultCustomer=$this->requireVaultId($resource['customer']['id']??null);
            $candidate=$resource['customer']['merchant_customer_id']??null;
            if (self::valid($candidate,'/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D'))
                $vaultMerchantCustomer=$candidate;
        }
        return ['id'=>$body['id'],'type'=>$type,
            'order_id'=>$orderId===null?null:$this->requireOrderId($orderId),
            'capture_id'=>$captureId===null?null:$this->requireOrderId($captureId),
            'refund_id'=>$refundId===null?null:$this->requireOrderId($refundId),
            'vault_id'=>$vaultId,'vault_customer_id'=>$vaultCustomer,'vault_merchant_customer_id'=>$vaultMerchantCustomer,
            'amount_cents'=>self::cents($resource['amount']??null)];
    }

    public function adjustment(array $verifiedEvent,string $orderId,string $captureId,int $usdCents,string $requestId): array {
        $this->requireOrderId($captureId);
        $type=$verifiedEvent['type']??null;
        if (!in_array($type,['PAYMENT.CAPTURE.REFUNDED','PAYMENT.CAPTURE.REVERSED'],true)||
            ($verifiedEvent['capture_id']??null)!==$captureId||
            (isset($verifiedEvent['order_id'])&&$verifiedEvent['order_id']!==$orderId))
            throw new InvalidArgumentException('The event does not match that captured order.');
        $order=$this->order($orderId,$usdCents,$requestId);
        if ($order['capture_id']!==$captureId||!in_array($order['status'],['COMPLETED','REFUNDED','PARTIALLY_REFUNDED'],true))
            throw new RuntimeException('PayPal could not match the original captured payment.');
        $result=['type'=>$type,'order_id'=>$orderId,'capture_id'=>$captureId,'refund_id'=>null];
        if ($type==='PAYMENT.CAPTURE.REVERSED') {
            if (isset($verifiedEvent['amount_cents'])&&$verifiedEvent['amount_cents']!==$usdCents)
                throw new RuntimeException('PayPal returned a different reversal amount.');
            return $result+['status'=>'REVERSED','amount_cents'=>$usdCents,'full'=>true];
        }
        $refundId=$this->requireOrderId($verifiedEvent['refund_id']??null);
        $refund=$this->request('GET','/v2/payments/refunds/'.$refundId);
        $amount=self::cents($refund['amount']??null);
        $status=$refund['status']??null;
        if (($refund['id']??null)!==$refundId||$this->linkedId($refund,'up','/v2/payments/captures')!==$captureId||
            $amount===null||$amount<=0||$amount>$usdCents||
            (isset($verifiedEvent['amount_cents'])&&$verifiedEvent['amount_cents']!==$amount)||
            !in_array($status,['COMPLETED','PENDING','CANCELLED','FAILED'],true))
            throw new RuntimeException('PayPal could not verify the refund.');
        $result['refund_id']=$refundId;
        return $result+['status'=>$status,'amount_cents'=>$amount,
            'full'=>$status==='COMPLETED'&&($amount===$usdCents||$order['status']==='REFUNDED')];
    }

    private function approvalUrl(mixed $links,string $orderId): ?string {
        if (!is_array($links)) return null;
        $approvalHost=$this->config['environment']==='sandbox'?'www.sandbox.paypal.com':'www.paypal.com';
        foreach (['payer-action','approve'] as $relation) {
            foreach ($links as $link) {
                if (($link['rel']??null)!==$relation) continue;
                $url=$link['href']??null;
                if (!self::valid($url,'~^https://[A-Za-z0-9./?&=_%-]{1,1024}$~D')) continue;
                $parts=parse_url($url);
                if (($parts['host']??null)!==$approvalHost||
                    !in_array($parts['path']??null,['/checkoutnow','/webapps/helios'],true)) continue;
                parse_str($parts['query']??'',$query);
                if (($query['token']??null)===$orderId) return $url;
                if ($relation==='payer-action'&&($query['cart_id']??null)===$orderId&&
                    ($query['action']??null)==='verify'&&($query['flow']??null)==='3ds') {
                    $query['redirect_uri']=self::RETURN_URL;
                    return 'https://'.$approvalHost.$parts['path'].'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);
                }
            }
        }
        return null;
    }

    private function linkedId(array $document,string $relation,string $path): ?string {
        $links=$document['links']??null;
        if (!is_array($links)) return null;
        foreach ($links as $link) {
            $url=$link['href']??null;
            if (($link['rel']??null)===$relation&&$this->providerApiLink($url,preg_quote($path,'~').'/[A-Za-z0-9]{8,64}'))
                return basename($url);
        }
        return null;
    }

    private function providerApiLink(mixed $url,string $pathPattern): bool {
        $suffix=$this->config['environment']==='sandbox'?'\.sandbox':'';
        return self::valid($url,'~^https://api(?:-m)?'.$suffix.'\.paypal\.com'.$pathPattern.'$~D');
    }

    private function requireRequestId(string $id): void {
        if (!self::valid($id,'/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D'))
            throw new InvalidArgumentException('Invalid monthly order reference.');
    }

    private function idempotency(string $phase,string $id): string {
        return substr(hash('sha256','openwebpbx.paypal.'.$phase.'.'.$id),0,32);
    }

    private function requireOrderId(mixed $id): string {
        if (!self::valid($id,'/^[A-Za-z0-9]{8,64}$/D')) throw new InvalidArgumentException('Invalid PayPal payment reference.');
        return $id;
    }

    private function requireVaultId(mixed $id): string {
        if (!self::valid($id,'/^[A-Za-z0-9_-]{1,255}$/D')) throw new InvalidArgumentException('Invalid PayPal saved payment reference.');
        return $id;
    }

    private static function valid(mixed $value,string $pattern): bool {
        return is_string($value)&&preg_match($pattern,$value)===1;
    }

    private static function cents(mixed $money): ?int {
        if (!is_array($money)||($money['currency_code']??null)!=='USD'||!is_string($money['value']??null)||
            !preg_match('/^(\d{1,7})(?:\.(\d{1,2}))?$/D',$money['value'],$parts)) return null;
        return (int)$parts[1]*100+(int)str_pad($parts[2]??'',2,'0');
    }

    private static function utc(mixed $value): ?string {
        if (!self::valid($value,'/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,9})?(?:Z|[+-]\d\d:\d\d)$/D')) return null;
        try { $date=new DateTimeImmutable($value); }
        catch (Exception) { return null; }
        $errors=DateTimeImmutable::getLastErrors();
        if ($errors!==false&&($errors['warning_count']>0||$errors['error_count']>0)) return null;
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    private function invalidSignature(): never {
        throw new pbx_tenant_api_error(401,'invalid_signature','The PayPal webhook signature is invalid.');
    }

    private function bearer(): string {
        if ($this->accessToken!==null&&$this->accessTokenUntil>time()) return $this->accessToken;
        $encoded=base64_encode($this->config['client_id'].':'.$this->config['client_secret']);
        $token=$this->exchange('POST','/v1/oauth2/token',['Authorization: Basic '.$encoded,
            'Content-Type: application/x-www-form-urlencoded','Accept: application/json'],'grant_type=client_credentials');
        if (!self::valid($token['access_token']??null,'/^[A-Za-z0-9._~-]{16,2048}$/D')||
            !self::valid($token['token_type']??null,'/^Bearer$/Di')||
            !is_int($token['expires_in']??null)||$token['expires_in']<=0)
            throw new RuntimeException('PayPal authentication is unavailable.');
        $this->accessTokenUntil=time()+min(600,max(0,$token['expires_in']-15));
        return $this->accessToken=$token['access_token'];
    }

    private function request(string $method,string $path,array|object|string|null $body=null,?string $requestId=null,
        ?string $clientMetadataId=null): array {
        $headers=['Authorization: Bearer '.$this->bearer(),'Accept: application/json'];
        if ($body!==null) $headers[]='Content-Type: application/json';
        if ($requestId!==null) {
            $headers[]='PayPal-Request-Id: '.$requestId;
            $headers[]='Prefer: return=representation';
        }
        if ($clientMetadataId!==null) $headers[]='PayPal-Client-Metadata-Id: '.$clientMetadataId;
        return $this->exchange($method,$path,$headers,is_string($body)||$body===null?$body:json_encode($body,JSON_THROW_ON_ERROR));
    }

    protected function exchange(string $method,string $path,array $headers,?string $body): array {
        $host=$this->config['environment']==='sandbox'?'https://api-m.sandbox.paypal.com':'https://api-m.paypal.com';
        $curl=curl_init($host.$path);
        if (!$curl) throw new RuntimeException('PayPal connection is unavailable.');
        $reply='';
        curl_setopt_array($curl,[
            CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>14,
            CURLOPT_WRITEFUNCTION=>static function($handle,string $part) use (&$reply): int {
                if (strlen($reply)+strlen($part)>1048576) return 0;
                $reply.=$part;
                return strlen($part);
            },
        ]);
        if ($body!==null) curl_setopt($curl,CURLOPT_POSTFIELDS,$body);
        try {
            $ok=curl_exec($curl);
            $status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        } finally {
            curl_close($curl);
        }
        if (!$ok||$status<200||$status>=300) throw new RuntimeException('PayPal could not verify this request. Try again shortly.');
        if ($status===204) return [];
        $result=json_decode($reply,true,32,JSON_THROW_ON_ERROR);
        if (!is_array($result)) throw new RuntimeException('PayPal returned an invalid reply.');
        return $result;
    }
}
