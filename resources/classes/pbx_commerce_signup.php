<?php

/** Hosted signups reuse the tenant API's verified account and rate controls. */
final class pbx_commerce_signup extends pbx_tenant_api {
    private string $plan = 'free';

    public function __construct(PDO $db, bool $enabled) {
        parent::__construct($db, [
            'enabled'=>true, 'registration_enabled'=>$enabled, 'service_limit'=>1,
            'max_public_tenants'=>(int)config::load()->get('openweb.tenant_api_max_public_tenants','25'),
        ]);
    }

    protected function registrationFlow(): string { return 'hosted'; }

    public function start(array $input, string $ip): array {
        $this->plan = pbx_commerce_catalog::plan(is_string($input['plan'] ?? null) ? $input['plan'] : '')['code'];
        unset($input['plan']);
        return $this->register($input, $ip);
    }

    protected function queueVerification(array $registration, string $token): void {
        $this->q('insert into v_pbx_commerce_signups values(?,?)', [$registration['registration_uuid'],$this->plan]);
        $platform = $this->q('select domain_uuid from v_domains where domain_name=?', [pbx_paths::host()])->fetchColumn();
        if (!$platform) throw new RuntimeException('The instance mail queue is unavailable.');
        $safe = htmlspecialchars($token, ENT_QUOTES, 'UTF-8');
        $body = '<h1>Verify your OpenWeb PBX account</h1><p>Your verification code is</p><p><code>'.$safe.'</code></p>'
            .'<p>Use it within 30 minutes on <a href="https://openwebpbx.com/signup">the signup page</a> or in '
            .'<code>POST /api/v2/registrations/confirm</code> with your chosen password.</p>';
        $this->q("insert into v_email_queue(email_queue_uuid,domain_uuid,hostname,email_date,email_to,email_subject,email_body,email_status)
            values(?,?,?,now(),?,'Verify your OpenWeb PBX signup',?,'waiting')",[uuid(),$platform,gethostname(),$registration['email'],$body]);
    }

    protected function verifiedRegistration(array $registration, array $account): void {
        $plan = $this->q('select plan_code from v_pbx_commerce_signups where registration_uuid=?',[$registration['registration_uuid']])->fetchColumn();
        if (!is_string($plan)) throw new RuntimeException('The hosted signup is incomplete.');
        $this->q("insert into v_pbx_commerce_subscriptions(tenant_uuid,plan_code,state,checkout_uuid)
            values(?,?,'awaiting_inventory',?)",[$account['tenant_uuid'],$plan,uuid()]);
    }

    protected function authorizeLogin(array $account): void {
        if (!$this->q('select 1 from v_pbx_commerce_subscriptions where tenant_uuid=?',[$account['tenant_uuid']])->fetchColumn()) {
            throw new pbx_tenant_api_error(401,'invalid_credentials','The email or password is incorrect.');
        }
    }
    protected function issueToken(array $account,string $name,int $days): array {
        $user=$account['user_uuid'];$tenant=$account['tenant_uuid'];
        $this->q('select tenant_uuid from v_pbx_tenants where tenant_uuid=? for update',[$tenant]);
        $this->q('delete from v_pbx_commerce_sessions where tenant_uuid=? and expires_at<=now()',[$tenant]);
        if ((int)$this->q('select count(*) from v_pbx_commerce_sessions where tenant_uuid=?',[$tenant])->fetchColumn()>=10)
            $this->q('delete from v_pbx_commerce_sessions where session_uuid=(select session_uuid from v_pbx_commerce_sessions
                where tenant_uuid=? order by created_at,session_uuid limit 1)',[$tenant]);
        $token='owhs_'.bin2hex(random_bytes(32));
        $id=uuid();
        $expiry=$this->q("insert into v_pbx_commerce_sessions(session_uuid,tenant_uuid,user_uuid,token_hash,expires_at)
            values(?,?,?,?,now()+interval '2 hours') returning expires_at",[$id,$tenant,$user,hash('sha256',$token)])->fetchColumn();
        $expires=(new DateTimeImmutable($expiry))->format(DATE_RFC3339);
        return ['access_token'=>$token,'token_type'=>'Bearer','expires_at'=>$expires,
            'token'=>['token_uuid'=>$id,'name'=>'Hosted signup session','expires_at'=>$expires]];
    }

    public function authenticate(string $authorization): array {
        if (!preg_match('/^Bearer (owhs_[a-f0-9]{64})$/D',$authorization,$match))
            throw new pbx_tenant_api_error(401,'invalid_token','Send a hosted signup session token.');
        $session=$this->q('select tenant_uuid,user_uuid from v_pbx_commerce_sessions where token_hash=? and expires_at>now()',
            [hash('sha256',$match[1])])->fetch(PDO::FETCH_ASSOC);
        if (!$session) throw new pbx_tenant_api_error(401,'invalid_token','Sign in to continue your hosted signup.');
        $account=$this->owner($session['tenant_uuid'],$session['user_uuid']);
        $this->authorizeLogin($account);
        return $account;
    }
}
