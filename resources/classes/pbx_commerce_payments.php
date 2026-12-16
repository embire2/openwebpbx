<?php

/** Prepaid hosted service. Each captured invoice buys one billing period. */
final class pbx_commerce_payments {
    public function __construct(private PDO $db, private ?pbx_commerce_paypal $paypal=null,
        private ?pbx_commerce_paymento $paymento=null) {}

    public static function configured(PDO $db): self {
        return new self($db,pbx_commerce_paypal::configured(),pbx_commerce_paymento::configured());
    }

    private function query(string $sql,array $args=[]): PDOStatement {
        $query=$this->db->prepare($sql);
        foreach (array_values($args) as $i=>$value)
            $query->bindValue($i+1,$value,$value===null?PDO::PARAM_NULL:
                (is_bool($value)?PDO::PARAM_BOOL:(is_int($value)?PDO::PARAM_INT:PDO::PARAM_STR)));
        $query->execute();
        return $query;
    }

    private function transaction(callable $work): mixed {
        $this->db->beginTransaction();
        try {
            $value=$work();
            $this->db->commit();
            return $value;
        } catch(Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    public function installed(): bool {
        return (bool)$this->query("select to_regclass('v_pbx_commerce_checkouts') is not null")->fetchColumn();
    }

    private function requiresReview(): bool {
        return (bool)$this->query('select billing_review_required from v_pbx_commerce_channels where singleton')->fetchColumn();
    }

    public function methods(string $code): array {
        if ($code==='free'||!$this->installed()) return [];
        $offers=[];
        $paypal=$this->paypal?->price($code);
        if (is_int($paypal)) $offers[]=['id'=>'paypal','currency'=>'USD','amount_cents'=>$paypal];
        $paymento=$this->paymento?->price($code);
        if ($paymento) $offers[]=['id'=>'paymento']+$paymento;
        return $offers;
    }

    private function subscription(string $tenant,bool $lock=false): array {
        $data=$this->query('select * from v_pbx_commerce_subscriptions where tenant_uuid=?'.($lock?' for update':''),[$tenant])->fetch(PDO::FETCH_ASSOC);
        if (!$data) throw new OutOfBoundsException('Hosted account unavailable.');
        return $data;
    }

    private function view(array $row): array {
        return ['checkout_uuid'=>$row['checkout_uuid'],'provider'=>$row['provider'],'mode'=>$row['mode'],
            'save_payment'=>$row['save_payment'],'currency'=>$row['currency'],'amount_cents'=>(int)$row['amount_cents'],
            'checkout_url'=>$row['checkout_url'],
            'order_id'=>$row['provider']==='paypal'?$row['provider_order_id']:null,'state'=>$row['state']];
    }

    private function openOrder(string $tenant): ?array {
        return $this->query("select * from v_pbx_commerce_checkouts where tenant_uuid=? and state='open'",[$tenant])->fetch(PDO::FETCH_ASSOC)?:null;
    }

    private function saved(string $tenant): ?array {
        return $this->query('select * from v_pbx_commerce_vault where tenant_uuid=?',[$tenant])->fetch(PDO::FETCH_ASSOC)?:null;
    }

    public function status(string $tenant,pbx_commerce $commerce): array {
        $subscription=$this->subscription($tenant);
        $enabled=$this->installed();
        $pending=$enabled?$this->openOrder($tenant):null;
        $saved=$enabled?$this->saved($tenant):null;
        $methods=$this->methods($subscription['plan_code']);
        return ['methods'=>$methods,'can_pay'=>$methods!==[]&&!$this->requiresReview()&&
                ($subscription['state']==='active'||($commerce->accepting()&&
                 in_array($subscription['state'],['awaiting_inventory','awaiting_payment'],true))),
            'paid_until'=>$subscription['paid_until'],
            'saved_payment'=>$saved?array_intersect_key($saved,array_flip(['kind','brand','last_digits'])):null,
            'paypal'=>$this->paypal?->publicOptions(),
            'pending'=>$pending?$this->view($pending):null];
    }

    private function vaultKey(): string {
        $key=@file_get_contents(pbx_paths::key());
        if (!is_string($key)||strlen($key)!==SODIUM_CRYPTO_GENERICHASH_KEYBYTES)
            throw new RuntimeException('The hosted payment vault key is unavailable.');
        return sodium_crypto_generichash('OpenWeb PBX PayPal payment tokens', $key, SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }

    private function sealSecret(array $data): string {
        $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher=sodium_crypto_secretbox(json_encode($data,JSON_THROW_ON_ERROR),$nonce,$this->vaultKey());
        return base64_encode($nonce.$cipher);
    }

    private function openSecret(string $sealed): array {
        $bytes=base64_decode($sealed,true);
        $nonceLength=SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if (!is_string($bytes)||strlen($bytes)<$nonceLength+SODIUM_CRYPTO_SECRETBOX_MACBYTES)
            throw new RuntimeException('The PayPal token is unavailable.');
        $clear=sodium_crypto_secretbox_open(substr($bytes,$nonceLength),substr($bytes,0,$nonceLength),$this->vaultKey());
        if ($clear===false) throw new RuntimeException('The PayPal token is unavailable.');
        return json_decode($clear,true,8,JSON_THROW_ON_ERROR);
    }

    private function vaultData(string $tenant): array {
        $row=$this->saved($tenant);
        if (!$row) throw new DomainException('Save a PayPal payment method before using one-click top-ups.');
        return $this->openSecret($row['encrypted_token'])+['kind'=>$row['kind']];
    }

    private function saveVault(string $tenant,array $data): void {
        $kind=$data['kind']??null;
        $id=$data['id']??null;
        $customer=$data['customer_id']??null;
        if (!in_array($kind,['card','paypal'],true)||!is_string($id)||!is_string($customer)||
            !preg_match('/^[a-zA-Z0-9._-]{3,128}$/D',$id)||!preg_match('/^[a-zA-Z0-9._-]{2,128}$/D',$customer)) return;
        $brand=$data['brand']??null;
        $last=$data['last_digits']??null;
        $brand=is_string($brand)&&preg_match('/^[a-zA-Z0-9 -]{2,30}$/D',$brand)?$brand:null;
        $last=is_string($last)&&preg_match('/^\d{4}$/D',$last)?$last:null;
        $sealed=$this->sealSecret(['id'=>$id,'customer_id'=>$customer]);
        $this->query('insert into v_pbx_commerce_vault(tenant_uuid,encrypted_token,kind,brand,last_digits) values(?,?,?,?,?)
            on conflict(tenant_uuid) do nothing',[$tenant,$sealed,$kind,$brand,$last]);
    }

    public function remove(string $tenant): array {
        if (!$this->paypal) throw new DomainException('PayPal is temporarily unavailable.');
        return $this->transaction(function()use($tenant):array {
            $this->subscription($tenant,true);
            $pending=$this->openOrder($tenant);
            if ($pending&&($pending['mode']==='saved'||$pending['save_payment']))
                throw new DomainException('Finish the current PayPal checkout before removing its saved method.');
            if ($this->saved($tenant)) {
                $method=$this->vaultData($tenant);
                $this->paypal->deleteVault($method['id'],$method['customer_id'],$tenant);
                $this->query('delete from v_pbx_commerce_vault where tenant_uuid=?',[$tenant]);
            }
            $this->query('update v_pbx_commerce_checkouts set save_payment=false where tenant_uuid=? and save_payment',[$tenant]);
            return ['removed'=>true];
        });
    }

    public function create(string $tenant,pbx_commerce $commerce,array $input): array {
        if ($this->requiresReview()) throw new DomainException('Billing is paused for recovery review.');
        if (array_diff(array_keys($input),['provider','mode','save_payment','request_uuid','client_metadata_id']))
            throw new InvalidArgumentException('Use the supported payment options.');
        $provider=$input['provider']??'paypal';
        $mode=$input['mode']??'hosted';
        $save=$input['save_payment']??false;
        $request=$input['request_uuid']??null;
        $metadata=$input['client_metadata_id']??null;
        if (!in_array($provider,['paypal','paymento'],true)||!in_array($mode,['hosted','card','saved'],true)||
            !is_bool($save)||($provider==='paymento'&&($mode!=='hosted'||$save))||($mode==='saved'&&($save||$request===null))
            ||($request!==null&&(!is_string($request)||!is_uuid($request)))
            ||($metadata!==null&&($mode!=='saved'||!is_string($metadata)||!preg_match('/^[a-f0-9]{32}$/D',$metadata))))
            throw new InvalidArgumentException('Choose a supported payment method.');
        $order=$this->transaction(function()use($tenant,$commerce,$provider,$mode,$save,$request,$metadata):array {
            $subscription=$this->subscription($tenant,true);
            if ($subscription['plan_code']==='free') throw new DomainException('The Free plan does not require a payment.');
            if ($request!==null) {
                $existing=$this->query('select * from v_pbx_commerce_checkouts where checkout_uuid=?',[$request])->fetch(PDO::FETCH_ASSOC);
                if ($existing) {
                    if ($existing['tenant_uuid']!==$tenant||$existing['provider']!==$provider||
                        $existing['mode']!==$mode||$existing['save_payment']!==$save)
                        throw new OutOfBoundsException('Payment checkout unavailable.');
                    return $existing;
                }
            }
            $pending=$this->openOrder($tenant);
            if ($pending) {
                if ($pending['provider']!==$provider||$pending['mode']!==$mode||$pending['save_payment']!==$save)
                    throw new DomainException('Finish your current checkout before starting another.');
                return $pending;
            }
            $options=$this->paypal?->cardOptions()??[];
            if (($mode==='card'&&empty($options['client_id']))||($save&&$mode==='hosted'&&!$this->paypal?->walletVaultAvailable()))
                throw new DomainException('This PayPal checkout option is unavailable.');
            if ($mode==='saved') {
                $saved=$this->vaultData($tenant);
                if (($saved['kind']==='paypal'&&(!$this->paypal?->walletVaultAvailable()||$metadata===null))||
                    ($saved['kind']==='card'&&empty($options['client_id'])))
                    throw new DomainException('One-click PayPal checkout is unavailable for this payment method.');
            }
            if ($save&&$this->saved($tenant)) throw new DomainException('Remove your old PayPal method before saving a replacement.');
            $offer=null;
            foreach ($this->methods($subscription['plan_code']) as $method)
                if ($method['id']===$provider) $offer=$method;
            if (!$offer) throw new pbx_tenant_api_error(503,'checkout_unavailable','This payment method is not configured for your plan.');
            $commerce->reservePaid($tenant);
            return $this->query('insert into v_pbx_commerce_checkouts
                (checkout_uuid,tenant_uuid,provider,mode,save_payment,currency,amount_cents,client_metadata_id)
                values(?,?,?,?,?,?,?,?) returning *',[$request??uuid(),$tenant,$provider,$mode,$save,
                    $offer['currency'],$offer['amount_cents'],$metadata])->fetch(PDO::FETCH_ASSOC);
        });
        if ($order['state']!=='open') return $this->view($order);
        if (!$order['provider_order_id']) $order=$this->setup($order);
        return $mode==='saved'?$this->complete($tenant,$order['checkout_uuid']):$this->view($order);
    }

    private function setup(array $order): array {
        $uuid=$order['checkout_uuid'];
        // A failed remote request must keep its dedicated UUID. Paymento's
        // short deduplication interval cannot justify a later blind retry.
        $started=$this->query("update v_pbx_commerce_checkouts set request_started_at=now() where checkout_uuid=?
            and request_started_at is null and provider_order_id is null returning checkout_uuid",[$uuid])->fetchColumn();
        if (!$started&&(!$order['request_started_at']||$order['provider']==='paymento'||
            time()-strtotime($order['request_started_at'])>18000))
            throw new DomainException('Checkout preparation is awaiting provider reconciliation.');
        $subscription=$this->subscription($order['tenant_uuid']);
        $price=(int)$order['amount_cents'];
        if ($order['provider']==='paypal'&&$this->paypal) {
            $saved=$order['mode']==='saved'?$this->vaultData($order['tenant_uuid']):null;
            $remote=$this->paypal->checkout($subscription['plan_code'],$price,$uuid,$order['mode']==='card'||($saved['kind']??null)==='card',
                $order['mode']==='card'&&$order['save_payment'],$saved['id']??null,$saved['customer_id']??null,
                $order['tenant_uuid'],$order['mode']==='hosted'&&$order['save_payment'],$saved['kind']??null,$order['client_metadata_id']);
        } elseif ($order['provider']==='paymento'&&$this->paymento) {
            $remote=$this->paymento->checkout($subscription['plan_code'],$price,$uuid);
        } else {
            throw new DomainException('This payment method is temporarily unavailable.');
        }
        $this->query('update v_pbx_commerce_checkouts set provider_order_id=?,checkout_url=?
            where checkout_uuid=? and provider_order_id is null',[$remote['id'],$remote['url'],$uuid]);
        $saved=$this->readOrder($uuid);
        if ($saved['provider_order_id']!==$remote['id']) throw new DomainException('The provider order could not be bound.');
        return $saved;
    }

    private function readOrder(string $uuid,bool $lock=false): array {
        $row=$this->query('select * from v_pbx_commerce_checkouts where checkout_uuid=?'.($lock?' for update':''),[$uuid])->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new OutOfBoundsException('Payment checkout unavailable.');
        return $row;
    }

    public function complete(string $tenant,string $uuid): array {
        if (!is_uuid($uuid)) throw new InvalidArgumentException('Choose the current checkout.');
        if ($this->requiresReview()) throw new DomainException('Billing is paused for recovery review.');
        $order=$this->readOrder($uuid);
        if ($order['tenant_uuid']!==$tenant) throw new OutOfBoundsException('Payment checkout unavailable.');
        if ($order['state']!=='open'||!$order['provider_order_id']) return $this->view($order);
        if ($order['provider']==='paypal'&&$this->paypal) {
            $receipt=$this->paypal->order($order['provider_order_id'],(int)$order['amount_cents'],$uuid);
            if (($receipt['status']??null)==='APPROVED')
                $receipt=$this->paypal->capture($order['provider_order_id'],(int)$order['amount_cents'],$uuid);
            if (($receipt['status']??null)==='COMPLETED'&&!empty($receipt['capture_id'])) {
                $this->settle($order,'paypal_'.$receipt['capture_id'],$receipt['completed_at'],$receipt['vault']??null);
            } elseif (($receipt['status']??null)==='VOIDED') {
                $this->expire($order);
            } elseif (isset($receipt['url'])) {
                $this->query("update v_pbx_commerce_checkouts set checkout_url=? where checkout_uuid=? and state='open'",[$receipt['url'],$uuid]);
            }
        }
        // Paymento Verify acknowledges settlement and therefore only the
        // durable webhook processor calls it.
        return $this->view($this->readOrder($uuid));
    }

    private function settle(array $order,string $paymentId,string $paidAt,?array $vault=null): void {
        $date=new DateTimeImmutable($paidAt);
        if ($date->getTimestamp()>time()+300) throw new DomainException('The provider payment date is in the future.');
        $this->transaction(function()use($order,$paymentId,$date,$vault):void {
            $subscription=$this->subscription($order['tenant_uuid'],true);
            $current=$this->readOrder($order['checkout_uuid'],true);
            if ($current['state']==='paid'&&$current['payment_id']===$paymentId) return;
            if (!in_array($current['state'],['open','expired'],true)||$current['provider_order_id']!==$order['provider_order_id']||!$subscription['bundle_uuid'])
                throw new DomainException('The payment cannot be applied to this account.');
            if ($subscription['state']==='suspended') throw new DomainException('This account is awaiting billing review.');
            $now=new DateTimeImmutable('now');
            $previous=$subscription['paid_until']?new DateTimeImmutable($subscription['paid_until']):null;
            $start=$previous&&$previous>$now?$previous:max($date,$now);
            $days=pbx_commerce_catalog::plan($subscription['plan_code'])['billing_period_days'];
            if (!$days) throw new DomainException('The selected plan does not have a paid period.');
            $from=$start->format(DATE_RFC3339);
            $until=$start->add(new DateInterval('P'.$days.'D'))->format(DATE_RFC3339);
            $this->query("insert into v_pbx_commerce_payments(payment_id,tenant_uuid,period_start,period_end,status)
                values(?,?,?,?,'paid')",[$paymentId,$order['tenant_uuid'],$from,$until]);
            $this->query("update v_pbx_commerce_checkouts set state='paid',payment_id=? where checkout_uuid=?",
                [$paymentId,$order['checkout_uuid']]);
            $this->query('update v_pbx_commerce_subscriptions set paid_from=coalesce(paid_from,?),paid_until=?,state=? where tenant_uuid=?',
                [$from,$until,$subscription['domain_uuid']?'active':'ready',$order['tenant_uuid']]);
            if ($current['save_payment']&&$vault&&($vault['merchant_customer_id']??null)===$order['tenant_uuid'])
                $this->saveVault($order['tenant_uuid'],$vault);
            $this->activatePeriods($order['tenant_uuid']);
        });
    }

    private function expire(array $order): void {
        $this->query("update v_pbx_commerce_checkouts set state='expired' where checkout_uuid=? and state='open'",[$order['checkout_uuid']]);
    }

    private function reverse(array $order): void {
        $this->transaction(function()use($order):void {
            $subscription=$this->subscription($order['tenant_uuid'],true);
            $current=$this->readOrder($order['checkout_uuid'],true);
            $this->query("update v_pbx_commerce_checkouts set state='reversed' where checkout_uuid=?",[$order['checkout_uuid']]);
            if (!$current['payment_id']) return;
            $this->query("update v_pbx_commerce_payments set status='reversed' where payment_id=?",[$current['payment_id']]);
            $this->query("update v_pbx_commerce_subscriptions set state='suspended' where tenant_uuid=?",[$order['tenant_uuid']]);
            if ($subscription['domain_uuid'])
                $this->query('update v_pbx_hosted_call_plans set active=false where domain_uuid=?',[$subscription['domain_uuid']]);
        });
    }

    private function activatePeriods(?string $tenant=null): void {
        // Only the current paid interval gives call minutes. Early top-ups
        // append service to the ledger without clearing the active period.
        $this->query("update v_pbx_hosted_call_plans h
            set period_start=p.period_start,period_end=p.period_end,active=true
            from v_pbx_commerce_subscriptions s join v_pbx_commerce_payments p using(tenant_uuid)
            where s.state='active' and s.domain_uuid=h.domain_uuid and p.status='paid'
              and p.period_start<=now() and now()<p.period_end and (?::uuid is null or s.tenant_uuid=?::uuid)
              and (h.period_start,h.period_end,h.active) is distinct from (p.period_start,p.period_end,true)",
              [$tenant,$tenant]);
    }

    public function receive(string $provider,string $body,array $headers): array {
        $adapter=$provider==='paypal'?$this->paypal:$this->paymento;
        if (!$adapter) throw new pbx_tenant_api_error(503,'checkout_unavailable','This payment method is temporarily unavailable.');
        $event=$adapter->event($body,$headers);
        if (!is_string($event['id']??null)||strlen($event['id'])>250) throw new InvalidArgumentException('Missing webhook event reference.');
        if (!empty($event['vault_id'])) {
            $keys=array_flip(['vault_id','vault_customer_id','vault_merchant_customer_id']);
            $event['sealed_vault']=$this->sealSecret(array_intersect_key($event,$keys));
            $event=array_diff_key($event,$keys);
        }
        $this->query('insert into v_pbx_commerce_payment_inbox(provider,event_id,event)
            values(?,?,?::jsonb) on conflict(provider,event_id) do nothing',[$provider,$event['id'],json_encode($event,JSON_THROW_ON_ERROR)]);
        return ['received'=>true];
    }

    private function reconcileVault(array $event): void {
        $vault=$this->openSecret($event['sealed_vault']);
        $reference=$event['order_id']??null;
        $tenant=$vault['vault_merchant_customer_id']??null;
        if ($reference) {
            $tenant=$this->query("select tenant_uuid from v_pbx_commerce_checkouts
                where provider='paypal' and provider_order_id=?",[$reference])->fetchColumn();
        }
        if (!$reference&&!$tenant&&$event['type']==='VAULT.PAYMENT-TOKEN.CREATED') {
            $bound=$this->paypal->vaultToken($vault['vault_id'],$vault['vault_customer_id']);
            $tenant=$bound['merchant_customer_id'];
        }
        if (!is_string($tenant)||!is_uuid($tenant)) return;
        if (!$this->query('select 1 from v_pbx_commerce_subscriptions where tenant_uuid=?',[$tenant])->fetchColumn()) return;
        if ($event['type']==='VAULT.PAYMENT-TOKEN.DELETED') {
            $this->transaction(function()use($tenant,$vault):void {
                $this->subscription($tenant,true);
                if (!$this->saved($tenant)) return;
                $saved=$this->vaultData($tenant);
                if ($saved['id']===$vault['vault_id']&&$saved['customer_id']===$vault['vault_customer_id']) {
                    $this->query('delete from v_pbx_commerce_vault where tenant_uuid=?',[$tenant]);
                    $this->query('update v_pbx_commerce_checkouts set save_payment=false where tenant_uuid=? and save_payment',[$tenant]);
                }
            });
            return;
        }
        $this->transaction(function()use($tenant,$vault,$reference):void {
            $this->subscription($tenant,true);
            if ($this->saved($tenant)) return;
            $orders=$this->query("select * from v_pbx_commerce_checkouts where provider='paypal'
                and save_payment and tenant_uuid=? and state in ('open','paid') and provider_order_id is not null
                and (?::text is null or provider_order_id=?) and created_at>=now()-interval '24 hours'",
                [$tenant,$reference,$reference])->fetchAll(PDO::FETCH_ASSOC);
            if (count($orders)!==1) return;
            $order=$orders[0];
            if ($order['state']==='open') throw new DomainException('The PayPal payment is still pending.');
            $receipt=$this->paypal->order($order['provider_order_id'],(int)$order['amount_cents'],$order['checkout_uuid']);
            $id=$vault['vault_id'];
            $reported=$receipt['vault']['id']??null;
            if ($reported!==$id&&($reported!==null||!$receipt['vault_pending'])) return;
            $token=$this->paypal->vaultToken($id,$vault['vault_customer_id'],$tenant);
            $this->saveVault($tenant,$token);
        });
    }

    private function process(string $provider,array $event): void {
        if ($provider==='paymento') {
            $uuid=$event['order_id']??'';
            if (!is_string($uuid)||!is_uuid($uuid)) return;
            try { $order=$this->readOrder($uuid); } catch(OutOfBoundsException) { return; }
            if ($order['provider']!=='paymento') return;
            if (!$this->paymento) throw new DomainException('Paymento reconciliation is temporarily unavailable.');
            $token=$event['token'];
            if (!$order['provider_order_id']&&$order['request_started_at']&&$order['state']==='open') {
                // Recover a provider request whose authenticated response
                // did not reach us. Its signed callback binds its exact UUID.
                $url=pbx_commerce_paymento::checkoutUrl('https://pay.paymento.io/'.$token);
                $this->query("update v_pbx_commerce_checkouts set provider_order_id=?,checkout_url=?
                    where checkout_uuid=? and provider_order_id is null",[$token,$url,$uuid]);
                $order=$this->readOrder($uuid);
            }
            if ($order['provider_order_id']!==$token) throw new DomainException('The invoice token does not match.');
            if ($event['type']==='payment.expired') {
                $this->expire($order);
            } elseif ($event['type']==='payment.succeeded'&&in_array($order['state'],['open','expired'],true)) {
                $receipt=$this->paymento->verify($token,(int)$order['amount_cents'],$uuid);
                if (!$receipt) throw new DomainException('The Paymento invoice awaits final confirmation.');
                $this->settle($order,$receipt['id'],$receipt['paid_at']);
            } elseif ($event['type']==='payment.refunded') {
                if (!$this->paymento->verifyRefund($token,(int)$order['amount_cents'],$uuid))
                    throw new DomainException('The Paymento refund awaits final confirmation.');
                $this->reverse($order);
            }
            return;
        }

        if (!$this->paypal) throw new DomainException('PayPal reconciliation is temporarily unavailable.');
        $type=$event['type']??'';
        if (in_array($type,['VAULT.PAYMENT-TOKEN.CREATED','VAULT.PAYMENT-TOKEN.DELETED'],true)&&isset($event['sealed_vault'])) {
            $this->reconcileVault($event);
            return;
        }
        $reference=$event['order_id']??null;
        $capture=$event['capture_id']??null;
        $row=$reference?$this->query("select * from v_pbx_commerce_checkouts where provider='paypal' and provider_order_id=?",[$reference])->fetch(PDO::FETCH_ASSOC):null;
        if (!$row&&$capture) $row=$this->query("select * from v_pbx_commerce_checkouts where provider='paypal' and payment_id=?",['paypal_'.$capture])->fetch(PDO::FETCH_ASSOC);
        if (!$row) return;
        if (in_array($type,['CHECKOUT.ORDER.APPROVED','PAYMENT.CAPTURE.COMPLETED'],true)) {
            $this->complete($row['tenant_uuid'],$row['checkout_uuid']);
        } elseif (in_array($type,['PAYMENT.CAPTURE.REFUNDED','PAYMENT.CAPTURE.REVERSED'],true)&&is_string($capture)) {
            $adjustment=$this->paypal->adjustment($event,$row['provider_order_id'],$capture,(int)$row['amount_cents'],$row['checkout_uuid']);
            if ($adjustment['status']==='PENDING') throw new DomainException('The PayPal refund awaits final confirmation.');
            if ($adjustment['full']&&in_array($adjustment['status'],['COMPLETED','REVERSED'],true)) $this->reverse($row);
        }
    }

    public function run(): void {
        if (!$this->installed()||$this->requiresReview()||
            !$this->query('select pg_try_advisory_lock(20934,11)')->fetchColumn()) return;
        try {
            $this->activatePeriods();
            $events=$this->query('select provider,event_id,event from v_pbx_commerce_payment_inbox
                where handled_at is null and next_attempt<=now() order by received_at limit 20')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($events as $item) {
                try {
                    $this->process($item['provider'],json_decode($item['event'],true,20,JSON_THROW_ON_ERROR));
                    $this->query('update v_pbx_commerce_payment_inbox set handled_at=now() where provider=? and event_id=?',[$item['provider'],$item['event_id']]);
                } catch(Throwable $error) {
                    $this->query("update v_pbx_commerce_payment_inbox set attempts=attempts+1,
                        next_attempt=now()+make_interval(secs=>least(3600,60*(attempts+1)))
                        where provider=? and event_id=?",[$item['provider'],$item['event_id']]);
                    error_log('OpenWeb PBX payment reconciliation is pending for '.$item['provider'].' ('.get_class($error).').');
                }
            }
        } finally {
            $this->query('select pg_advisory_unlock(20934,11)');
        }
    }
}
