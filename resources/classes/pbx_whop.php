<?php

/** Whop v1 hosted checkout and authenticated payment retrieval. */
class pbx_whop {
    private const BASE = 'https://api.whop.com/api/v1';
    private const VERSION = '2026-12-14';

    public function __construct(private array $config) {}

    public static function configured(): ?self {
        $file=dirname(config::find()).'/openweb-whop.json';
        if (is_link($file) || !is_readable($file) || !is_file($file) || filesize($file)>16384) return null;
        if (PHP_OS_FAMILY==='Linux'&&(fileowner($file)!==0||(fileperms($file)&0037)!==0)) return null;
        try { $data=json_decode(file_get_contents($file),true,8,JSON_THROW_ON_ERROR); }
        catch (JsonException) { return null; }
        if (!is_array($data) || !is_string($data['api_key']??null) ||
            !preg_match('/^[A-Za-z0-9_-]{20,256}$/D',$data['api_key']) ||
            !is_string($data['account_id']??null) || !preg_match('/^biz_[A-Za-z0-9]{5,40}$/D',$data['account_id']) ||
            !is_string($data['webhook_secret']??null) || strlen($data['webhook_secret'])<24 || strlen($data['webhook_secret'])>256) return null;
        return new self($data);
    }

    public function account(): string { return $this->config['account_id']; }

    public function variant(string $plan): ?string {
        $value=$this->config['variants'][$plan]??null;
        return is_string($value)&&preg_match('/^plan_[A-Za-z0-9]{5,40}$/D',$value)?$value:null;
    }

    public static function checkoutUrl(mixed $url): string {
        if (!is_string($url)||!preg_match('~^https://whop\.com/checkout/ch_[A-Za-z0-9]{5,60}/?$~D',$url))
            throw new RuntimeException('Whop did not return an approved checkout address.');
        return $url;
    }

    protected function request(string $path, ?array $body=null, ?string $requestId=null): array {
        $headers=['Authorization: Bearer '.$this->config['api_key'], 'Accept: application/json',
            'Api-Version-Date: '.self::VERSION];
        if ($body!==null) $headers[]='Content-Type: application/json';
        if ($requestId!==null) $headers[]='Idempotency-Key: '.$requestId;
        $curl=curl_init(self::BASE.$path);
        if (!$curl) throw new RuntimeException('Whop connection is unavailable.');
        $reply='';
        curl_setopt_array($curl,[
            CURLOPT_HTTPHEADER=>$headers, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION=>false, CURLOPT_CONNECTTIMEOUT=>4, CURLOPT_TIMEOUT=>14,
            CURLOPT_WRITEFUNCTION=>static function($h,string $part)use(&$reply):int {
                if (strlen($reply)+strlen($part)>1048576) return 0;
                $reply.=$part;
                return strlen($part);
            },
        ]);
        if ($body!==null) {
            curl_setopt($curl,CURLOPT_POST,true);
            curl_setopt($curl,CURLOPT_POSTFIELDS,json_encode($body,JSON_THROW_ON_ERROR));
        }
        try {
            $ok=curl_exec($curl);
            $status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        } finally {
            curl_close($curl);
        }
        if (!$ok || $status<200 || $status>=300) throw new RuntimeException('Whop could not verify this request. Try again shortly.');
        $result=json_decode($reply,true,24,JSON_THROW_ON_ERROR);
        if (!is_array($result)) throw new RuntimeException('Whop returned an invalid reply.');
        return $result;
    }

    public function verifyVariant(string $variant,array $offer): void {
        $remote=$this->request('/variants/'.$variant.'?account_id='.$this->account());
        $cents=static fn(mixed $value):?int=>is_numeric($value)&&$value>=0&&$value<=1000000
            ?self::cents(['currency'=>'zar','amount'=>(string)$value]):null;
        if (($remote['id']??null)!==$variant||($remote['account']['id']??null)!==$this->account()||
            ($remote['currency']??null)!=='zar'||($remote['billing_type']??null)!=='renewal'||
            ($remote['billing_period']??null)!==$offer['billing_period_days']||
            ($remote['adaptive_pricing_enabled']??null)!==false||
            (!($remote['unlimited_stock']??false)&&(int)($remote['stock']??0)<1)||
            ($remote['allow_multiple_quantity']??null)!==false||(int)($remote['trial_period_days']??0)!==0||
            self::cents($remote['initial_price_due']??null)!==$offer['monthly_price_cents']||
            $cents($remote['renewal_price']??null)!==$offer['monthly_price_cents'])
            throw new pbx_tenant_api_error(503,'checkout_unavailable','The configured Whop price does not match this plan.');
    }

    public function checkout(string $variant, string $requestId): array {
        $reply=$this->request('/checkout_configurations',[
            'account_id'=>$this->account(),'variant_id'=>$variant,'mode'=>'payment',
            'metadata'=>['openweb_checkout'=>$requestId],
            'redirect_url'=>'https://openwebpbx.com/signup?checkout=returned',
        ],$requestId);
        $id=$reply['id']??'';
        if (!is_string($id)||!preg_match('/^ch_[A-Za-z0-9]{5,60}$/D',$id)) throw new RuntimeException('Whop checkout could not be identified.');
        return ['id'=>$id,'url'=>self::checkoutUrl($reply['purchase_url']??null)];
    }

    public function payment(string $id): array {
        if (!preg_match('/^pay_[A-Za-z0-9]{5,60}$/D',$id)) throw new InvalidArgumentException('Invalid payment reference.');
        return $this->request('/payments/'.$id.'?account_id='.$this->account());
    }

    public function event(string $body, array $headers, ?int $now=null): array {
        $id=$headers['webhook-id']??'';$stamp=$headers['webhook-timestamp']??'';$signature=$headers['webhook-signature']??'';
        if (!is_string($id)||!preg_match('/^[A-Za-z0-9_-]{4,160}$/D',$id)||
            !is_string($stamp)||!preg_match('/^\d{9,12}$/D',$stamp)||abs(($now??time())-(int)$stamp)>300||
            !is_string($signature)||strlen($signature)>1024)
            throw new pbx_tenant_api_error(401,'invalid_signature','The webhook signature is invalid.');
        $encoded=preg_replace('/^(?:ws_|whsec_)/','',$this->config['webhook_secret'],1);
        $secret=base64_decode($encoded,true);
        if ($secret===false||strlen($secret)<16) throw new RuntimeException('Whop webhook verification needs configuration.');
        $expected=base64_encode(hash_hmac('sha256',$id.'.'.$stamp.'.'.$body,$secret,true));
        foreach (explode(' ',$signature) as $entry) {
            if (!str_starts_with($entry,'v1,')||!hash_equals($expected,substr($entry,3))) continue;
            $data=json_decode($body,true,24,JSON_THROW_ON_ERROR);
            if (!is_array($data)||!is_string($data['type']??null)||!is_array($data['data']??null))
                throw new InvalidArgumentException('Invalid Whop event.');
            return ['id'=>$id]+$data;
        }
        throw new pbx_tenant_api_error(401,'invalid_signature','The webhook signature is invalid.');
    }

    public static function cents(mixed $money): ?int {
        if (!is_array($money)||($money['currency']??null)!=='zar'||!is_string($money['amount']??null)||
            !preg_match('/^(\d{1,7})(?:\.(\d{1,2}))?$/D',$money['amount'],$parts)) return null;
        return ((int)$parts[1])*100+(int)str_pad($parts[2]??'',2,'0');
    }
}
