<?php

/** Registration, carrier inventory and payment settlement for hosted plans. */
final class pbx_commerce {
    public function __construct(private PDO $db) {
        $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    }

    private function q(string $sql,array $args=[]): PDOStatement {
        $query=$this->db->prepare($sql);
        foreach (array_values($args) as $i=>$arg) $query->bindValue($i+1,$arg,
            $arg===null?PDO::PARAM_NULL:(is_bool($arg)?PDO::PARAM_BOOL:(is_int($arg)?PDO::PARAM_INT:PDO::PARAM_STR)));
        $query->execute();
        return $query;
    }

    private function transaction(callable $work): mixed {
        $this->db->beginTransaction();
        try {
            $value=$work();
            $this->db->commit();
            return $value;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    public function installed(): bool {
        return PHP_OS_FAMILY==='Linux'&&(bool)$this->q("select to_regclass('v_pbx_hosted_call_plans') is not null and to_regclass('v_pbx_commerce_subscriptions') is not null")->fetchColumn();
    }

    public static function managedDomain(PDO $db,string $domain): bool {
        if (PHP_OS_FAMILY!=='Linux'||!is_uuid($domain)
            ||!$db->query("select to_regclass('v_pbx_commerce_subscriptions')")->fetchColumn()) return false;
        $query=$db->prepare('select 1 from v_pbx_commerce_subscriptions where domain_uuid=?');
        $query->execute([$domain]);
        return (bool)$query->fetchColumn();
    }

    public function accepting(): bool {
        return $this->installed()&&(bool)$this->q('select signup_enabled and not billing_review_required from v_pbx_commerce_channels where singleton')->fetchColumn();
    }

    public function plans(?pbx_whop $whop): array {
        $enabled=$this->accepting();
        return array_map(function(array $plan)use($enabled,$whop):array {
            $available=$enabled&&($plan['monthly_price_cents']===0||$whop?->variant($plan['code'])!==null);
            $plan['available']=$available&&$this->findBundle($plan,false)!==null;
            return $plan;
        },pbx_commerce_catalog::all());
    }

    private function findBundle(array $plan,bool $lock): ?string {
        $unlimited=$plan['unlimited_south_africa_minutes'];
        $sql="select b.bundle_uuid from v_pbx_commerce_bundles b where b.enabled
            and (b.uncapped_identity is not null)=? and (b.plan_code is null or b.plan_code=?)
            and (select count(*) from v_pbx_commerce_numbers n where n.bundle_uuid=b.bundle_uuid)=?
            and not exists(select 1 from v_pbx_commerce_subscriptions s where s.bundle_uuid=b.bundle_uuid)
            order by b.added_at,b.bundle_uuid limit 1";
        $id=$this->q($sql.($lock?' for update of b skip locked':''),[$unlimited,$plan['code'],$plan['did_numbers']])->fetchColumn();
        return $id?:null;
    }

    private function subscription(string $tenant,bool $lock=false): array {
        $row=$this->q('select * from v_pbx_commerce_subscriptions where tenant_uuid=?'.($lock?' for update':''),[$tenant])->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new OutOfBoundsException('Hosted registration unavailable.');
        return $row;
    }

    public function status(array $account): array {
        $row=$this->subscription($account['tenant_uuid']);
        $result=['tenant_uuid'=>$row['tenant_uuid'],'plan'=>$row['plan_code'],'payment_status'=>$row['state'],
            'service_uuid'=>$row['service_uuid'],'domain_uuid'=>$row['domain_uuid'],'admin_url'=>null,'dids'=>[]];
        if ($row['state']!=='active'||!$row['runtime_ready']||!$row['service_uuid']) return $result;
        if ($row['paid_until']&&strtotime($row['paid_until'])<=time()) $result['payment_status']='expired';
        $result['admin_url']=(new pbx_tenant_api_domains($this->db))->status($account,$row['service_uuid'])['admin_url'];
        $result['dids']=$this->q('select did from v_pbx_commerce_numbers where bundle_uuid=? order by ordinal',[$row['bundle_uuid']])->fetchAll(PDO::FETCH_COLUMN);
        $usage=$this->q('select remaining_seconds,used_seconds,outbound_in_use,outbound_concurrent
            from openweb_hosted_outbound_usage(cast(? as uuid))',[$row['domain_uuid']])->fetch(PDO::FETCH_ASSOC);
        if ($usage) $result['usage']=array_map(static fn($value)=>$value===null?null:(int)$value,$usage);
        return $result;
    }

    private function reserve(array $row,array $plan): array {
        if ($row['bundle_uuid']) return $row;
        $bundle=$this->findBundle($plan,true);
        if (!$bundle) throw new pbx_tenant_api_error(409,'number_inventory_unavailable','Numbers for this plan are temporarily unavailable. No payment was taken.');
        $row['bundle_uuid']=$bundle;
        $row['state']=$plan['monthly_price_cents']===0?'ready':'awaiting_payment';
        $this->q('update v_pbx_commerce_subscriptions set bundle_uuid=?,state=? where tenant_uuid=?',[$bundle,$row['state'],$row['tenant_uuid']]);
        return $row;
    }

    public function checkout(array $account,pbx_whop $whop): array {
        $row=$this->transaction(function()use($account,$whop):array {
            $row=$this->subscription($account['tenant_uuid'],true);
            if (!in_array($row['state'],['awaiting_inventory','awaiting_payment'],true))
                throw new DomainException('This subscription has already been processed.');
            $plan=pbx_commerce_catalog::plan($row['plan_code']);
            if ($plan['monthly_price_cents']===0) throw new DomainException('Free PBX registration does not require payment.');
            if (!$whop->variant($row['plan_code'])) throw new pbx_tenant_api_error(503,'checkout_unavailable','Checkout for this plan is not configured.');
            return $this->reserve($row,$plan);
        });
        if ($row['checkout_url']) return ['checkout_url'=>pbx_whop::checkoutUrl($row['checkout_url'])];
        $plan=pbx_commerce_catalog::plan($row['plan_code']);
        $variant=$whop->variant($row['plan_code']);
        $whop->verifyVariant($variant,$plan);
        $checkout=$whop->checkout($variant,$row['checkout_uuid']);
        $this->q('update v_pbx_commerce_subscriptions set checkout_id=?,checkout_url=? where tenant_uuid=? and checkout_id is null',
            [$checkout['id'],$checkout['url'],$row['tenant_uuid']]);
        $current=$this->subscription($row['tenant_uuid']);
        return ['checkout_url'=>pbx_whop::checkoutUrl($current['checkout_url'])];
    }

    public function free(string $tenant): void {
        try {
            $this->transaction(function()use($tenant):void {
                $row=$this->subscription($tenant,true);
                if ($row['plan_code']==='free'&&$row['state']==='awaiting_inventory') {
                    $this->reserve($row,pbx_commerce_catalog::plan('free'));
                    $this->q('update v_pbx_commerce_subscriptions set paid_from=now() where tenant_uuid=?',[$tenant]);
                }
            });
        } catch (pbx_tenant_api_error $e) {
            if ($e->apiCode!=='number_inventory_unavailable') throw $e;
        }
    }

    private function secret(?string $cipher,array $carriers=[]): string|array {
        $key=@file_get_contents(pbx_paths::key());
        if (!is_string($key)||strlen($key)!==SODIUM_CRYPTO_SECRETBOX_KEYBYTES)
            throw new RuntimeException('Private carrier storage is unavailable.');
        try {
            if ($cipher===null) {
                $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
                return base64_encode($nonce.sodium_crypto_secretbox(json_encode($carriers,JSON_THROW_ON_ERROR),$nonce,$key));
            }
            $bytes=base64_decode($cipher,true);
            if (!$bytes||strlen($bytes)<40) throw new RuntimeException('Carrier inventory is invalid.');
            $clear=sodium_crypto_secretbox_open(substr($bytes,24),substr($bytes,0,24),$key);
            if ($clear===false) throw new RuntimeException('Carrier inventory could not be opened.');
            return json_decode($clear,true,16,JSON_THROW_ON_ERROR);
        } finally {
            sodium_memzero($key);
        }
    }

    /** Only called by the root operator's inventory command. Never clone a live registration. */
    public function addInventory(array $input,?string $request=null,?string $planCode=null): string {
        if ($request!==null&&!is_uuid($request)) throw new InvalidArgumentException('Invalid carrier stock request.');
        if ($planCode!==null) pbx_commerce_catalog::plan($planCode);
        $label=$input['label']??'';
        $numbers=$input['dids']??[];
        $format=$input['number_format']??'e164';
        if (!is_string($label)||!preg_match('/^[a-zA-Z0-9 _.-]{3,100}$/D',$label)||
            !is_array($numbers)||!array_is_list($numbers)||count($numbers)<1||count($numbers)>2||
            count(array_unique($numbers,SORT_REGULAR))!==count($numbers)||
            !in_array($format,['e164','international','national'],true)) throw new InvalidArgumentException('Invalid carrier bundle details.');
        foreach ($numbers as $number) if (!is_string($number)||!preg_match('/^\+27[1-8][0-9]{8}$/D',$number))
            throw new InvalidArgumentException('Enter allocated South African DIDs in +27 format.');
        $carriers=[];$identities=[];
        foreach (['porta'=>'OpenWeb Porta','uncapped'=>'OpenWeb Uncapped Trunk'] as $kind=>$labelName) {
            if ($kind==='uncapped'&&!isset($input[$kind])) continue;
            $link=$input[$kind]??null;
            if (!is_array($link)) throw new InvalidArgumentException('Supply a carrier account.');
            $proxy=$link['proxy']??'';$user=$link['username']??'';$password=$link['password']??'';
            if (!is_string($proxy)||!preg_match('/^[A-Za-z0-9.-]{1,253}(?::[0-9]{1,5})?$/D',$proxy)||
                !is_string($user)||!preg_match('/^[A-Za-z0-9_.+@-]{1,128}$/D',$user)||
                !is_string($password)||strlen($password)<1||strlen($password)>256||preg_match('/[\x00-\x1f]|\$\{/', $password)||
                !in_array($link['transport']??'udp',['udp','tcp','tls'],true))
                throw new InvalidArgumentException('Supply a dedicated carrier username, password and proxy.');
            $carriers[]=['name'=>$labelName,'proxy'=>strtolower($proxy),'username'=>$user,'password'=>$password,
                'transport'=>$link['transport']??'udp','register'=>true,'enabled'=>true];
            // Conservative across proxy aliases to stop re-use of a carrier credential.
            $identities[$kind]=hash('sha256',strtolower($user));
        }
        if (count(array_unique($identities))!==count($identities)) throw new DomainException('Use distinct carrier accounts.');
        return $this->transaction(function()use($label,$numbers,$format,$carriers,$identities,$request,$planCode):string {
            $this->q("select pg_advisory_xact_lock(hashtext('openweb-commerce-inventory'))");
            if ($request!==null) {
                $stock=$this->q('select * from v_pbx_commerce_bundles where bundle_uuid=?',[$request])->fetch(PDO::FETCH_ASSOC);
                if ($stock) {
                    $dids=$this->q('select did from v_pbx_commerce_numbers where bundle_uuid=? order by ordinal',[$request])->fetchAll(PDO::FETCH_COLUMN);
                    if ($dids!==$numbers||$stock['plan_code']!==$planCode||$stock['porta_identity']!==$identities['porta']||
                        $stock['uncapped_identity']!==($identities['uncapped']??null))
                        throw new DomainException('The carrier request is already recorded with different details.');
                    return $request;
                }
            }
            $this->q("select pg_advisory_xact_lock(hashtext('openweb-incoming-number'))");
            foreach ($carriers as $link) {
                if ($this->q('select 1 from v_gateways where lower(username)=lower(?) or lower(auth_username)=lower(?) limit 1',
                    [$link['username'],$link['username']])->fetchColumn())
                    throw new DomainException('A carrier username already belongs to a PBX.');
            }
            foreach ($identities as $digest) if ($this->q('select 1 from v_pbx_commerce_bundles where porta_identity=? or uncapped_identity=? limit 1',[$digest,$digest])->fetchColumn())
                throw new DomainException('A carrier account is already in inventory.');
            foreach ($numbers as $did) {
                $digits=substr($did,1);
                if ($this->q("select 1 from v_destinations where regexp_replace(destination_number,'[^0-9]','','g') in (?,?,?,?) limit 1",
                    [$digits,'0'.substr($digits,2),'00'.$digits,substr($digits,2)])->fetchColumn())
                    throw new DomainException('A DID already has a PBX destination.');
            }
            foreach ($this->q('select config from v_pbx_restore') as $row) {
                $config=json_decode($row['config'],true,128,JSON_THROW_ON_ERROR);
                foreach ($config['inbound_rules']??[] as $rule) {
                    $saved=($rule['condition']??'')==='ForwardAll'
                        ?pbx_v20_restore::incomingNumbers($config['trunks'][$rule['trunk_id']]??[])
                        :pbx_v20_restore::incomingRuleNumbers($rule);
                    foreach ($saved as $existing) foreach ($numbers as $did) {
                        $canonical=pbx_did_routes::numberForms($did,['country_calling_code'=>'27']);
                        foreach ($canonical as $form)
                            if (ltrim($existing,'+')===ltrim($form,'+')||
                                (str_starts_with($existing,'*')&&str_ends_with(ltrim($form,'+'),ltrim($existing,'*+'))))
                                throw new DomainException('A DID already matches a saved PBX route or alias.');
                    }
                }
            }
            $id=$request??uuid();
            $this->q('insert into v_pbx_commerce_bundles(bundle_uuid,label,sealed_carriers,porta_identity,uncapped_identity,number_format,plan_code) values(?,?,?,?,?,?,?)',
                [$id,$label,$this->secret(null,$carriers),$identities['porta'],$identities['uncapped']??null,$format,$planCode]);
            foreach($numbers as $index=>$did) $this->q('insert into v_pbx_commerce_numbers values(?,?,?)',[$did,$id,$index+1]);
            return $id;
        });
    }

    /** Only the operator can approve an exact, recently quoted destination. */
    public function approvePortaDestination(pbx_porta $provider,string $domain,int $account,string $local,string $destination): array {
        if (!is_uuid($domain)) throw new InvalidArgumentException('Choose a hosted PBX identifier.');
        $remote=$provider->account($account);
        $gateway=$this->q("select coalesce(nullif(g.auth_username,''),g.username)
            from v_pbx_hosted_call_plans p join v_gateways g on g.gateway_uuid=p.porta_gateway_uuid
            where p.domain_uuid=? and p.active and p.seconds_limit is not null and g.domain_uuid=p.domain_uuid and g.enabled='true'",
            [$domain])->fetchColumn();
        if (!is_string($gateway)||!is_string($remote['id']??null)||!hash_equals($gateway,$remote['id']))
            throw new DomainException('The Porta account is not the dedicated provider for this metered hosted PBX.');
        $price=$provider->compare($account,$local,$destination);
        if (!$price['eligible']) {
            $this->q('delete from v_pbx_hosted_porta_destinations where domain_uuid=? and number=?',[$domain,$destination]);
            return $price+['expires_at'=>null];
        }
        $expires=$this->q("insert into v_pbx_hosted_porta_destinations(domain_uuid,number,expires_at)
            values(?,?,now()+interval '30 minutes') on conflict(domain_uuid,number) do update
            set expires_at=excluded.expires_at returning expires_at",[$domain,$destination])->fetchColumn();
        return $price+['expires_at'=>$expires];
    }

    public function defaultTemplate(): string {
        return $this->transaction(function():string {
            $row=$this->q('select template_uuid from v_pbx_commerce_channels where singleton for update')->fetch(PDO::FETCH_ASSOC);
            if ($row['template_uuid']) return $row['template_uuid'];
            $template=new pbx_commerce_template($this->db);
            $id=$template->saveTemplate(['template_name'=>'Default PBX',
                'description'=>'Hosted subscription template. Dedicated Porta and optional Uncapped credentials come from the assigned carrier inventory.',
                'published'=>false,'config'=>['timezone'=>'Africa/Johannesburg','extension_start'=>200,'extension_limit'=>100,
                    'extension_count'=>1,'concurrent_calls'=>10,'trunks'=>[],'rules'=>[],'settings'=>[]]]);
            $this->q('update v_pbx_commerce_channels set template_uuid=? where singleton',[$id]);
            return $id;
        });
    }

    private function provision(string $tenant): void {
        $this->transaction(function()use($tenant):void {
            $row=$this->subscription($tenant,true);
            if ($row['state']!=='ready'||!$row['bundle_uuid']||$row['service_uuid']) return;
            $plan=pbx_commerce_catalog::plan($row['plan_code']);
            if ($plan['monthly_price_cents']>0&&(!$row['paid_until']||strtotime($row['paid_until'])<=time())) return;
            $template=$this->q('select template_uuid from v_pbx_commerce_channels where singleton')->fetchColumn();
            if (!$template) throw new RuntimeException('The operator must install the hosted PBX template.');
            $account=$this->q("select t.tenant_uuid,t.slug,t.owner_user_uuid user_uuid,t.home_domain_uuid
                from v_pbx_tenants t join v_users u on u.user_uuid=t.owner_user_uuid where t.tenant_uuid=?
                and t.enabled and u.user_enabled='true'",[$tenant])->fetch(PDO::FETCH_ASSOC);
            if (!$account) return;
            $bundle=$this->q('select * from v_pbx_commerce_bundles where bundle_uuid=? and enabled for share',[$row['bundle_uuid']])->fetch(PDO::FETCH_ASSOC);
            if (!$bundle) return;
            $numbers=$this->q('select did from v_pbx_commerce_numbers where bundle_uuid=? order by ordinal',[$row['bundle_uuid']])->fetchAll(PDO::FETCH_COLUMN);
            $trunks=$this->secret($bundle['sealed_carriers']);
            if (count($numbers)!==$plan['did_numbers']||count($trunks)!==($plan['unlimited_south_africa_minutes']?2:1))
                throw new RuntimeException('Carrier inventory does not match the plan.');
            foreach ($trunks as $link) if ($this->q('select 1 from v_gateways where lower(username)=lower(?) or lower(auth_username)=lower(?) limit 1',
                [$link['username'],$link['username']])->fetchColumn()) throw new DomainException('Reserved carrier is already in use.');
            $saved=$_SESSION??[];
            $_SESSION=['authorized'=>true,'user_uuid'=>$account['user_uuid'],'domain_uuid'=>$account['home_domain_uuid'],
                'user'=>['domain_uuid'=>$account['home_domain_uuid']]];
            permissions::reset();
            try {
                $manager=new pbx_commerce_provisioner($this->db,$template,$plan,$trunks,$numbers);
                $service=$manager->provision(['tenant_uuid'=>$tenant,'template_uuid'=>$template,'service_name'=>'Default PBX',
                    'slug'=>'main','request_uuid'=>$row['checkout_uuid']],true);
                $domain=$this->q('select domain_uuid from v_pbx_services where service_uuid=? and tenant_uuid=?',[$service,$tenant])->fetchColumn();
                if (!$domain) throw new RuntimeException('PBX provisioning did not finish.');
                $config=json_decode($this->q('select config from v_pbx_restore where domain_uuid=?',[$domain])->fetchColumn(),true,32,JSON_THROW_ON_ERROR);
                $gateways=array_column($config['trunks'],'gateway_uuid','name');
                $this->q('insert into v_pbx_hosted_call_plans(domain_uuid,active,period_start,period_end,seconds_limit,outbound_concurrent,
                    porta_gateway_uuid,uncapped_gateway_uuid,caller_id_number,number_format) values(?,true,?,?,?,?,?,?,?,?)',
                    [$domain,$row['paid_from'],$row['paid_until'],$plan['south_africa_minutes']===null?null:$plan['south_africa_minutes']*60,
                        $plan['outbound_concurrent'],$gateways['OpenWeb Porta'],$gateways['OpenWeb Uncapped Trunk']??null,$numbers[0],$bundle['number_format']]);
                (new pbx_tenant_api_domains($this->db))->request($account,$service,$account['slug']);
                $this->q("update v_pbx_commerce_subscriptions set service_uuid=?,domain_uuid=?,state='active' where tenant_uuid=?",
                    [$service,$domain,$tenant]);
            } finally {
                $_SESSION=$saved;
                permissions::reset();
            }
        });
    }

    public function worker(): void {
        if (!$this->installed()||(bool)$this->q('select billing_review_required from v_pbx_commerce_channels where singleton')->fetchColumn()) return;
        $locked=$this->q('select pg_try_advisory_lock(20934,10)')->fetchColumn();
        if (!$locked) return;
        try {
            $waiting=$this->q("select tenant_uuid from v_pbx_commerce_subscriptions where plan_code='free' and state='awaiting_inventory' order by created_at limit 5")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($waiting as $id) $this->free($id);
            $ready=$this->q("select tenant_uuid from v_pbx_commerce_subscriptions where state='ready' order by created_at limit 10")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ready as $id) {
                try { $this->provision($id); }
                catch(Throwable $e) { error_log('OpenWeb PBX hosted provisioning needs attention for subscription '.$id.' ('.get_class($e).')'); }
            }
            $pending=$this->q("select tenant_uuid from v_pbx_commerce_subscriptions where state='active' and not runtime_ready limit 25")->fetchAll(PDO::FETCH_COLUMN);
            if ($pending) {
                settings::clear_cache();
                $cache=new cache;
                $cache->delete(gethostname().':configuration:sofia.conf');
                $cache->delete('dialplan:openweb-incoming:'.gethostname());
                foreach (['reloadxml','sofia profile external rescan'] as $command) {
                    $reply=(string)event_socket::api($command);
                    if (!str_starts_with(trim($reply),'+OK')) return;
                }
                foreach ($pending as $id) $this->q("update v_pbx_commerce_subscriptions set runtime_ready=true where tenant_uuid=? and state='active'",[$id]);
            }
        } finally {
            $this->q('select pg_advisory_unlock(20934,10)');
        }
    }

    public function settle(array $event,pbx_whop $whop): void {
        if ($this->q('select billing_review_required from v_pbx_commerce_channels where singleton')->fetchColumn())
            throw new pbx_tenant_api_error(503,'billing_review_required','The operator is reconciling the restored billing state.');
        $type=$event['type'];
        if (!in_array($type,['payment.succeeded','refund.created','dispute.created'],true)) return;
        $incoming=$event['data'];
        $ref=$type==='payment.succeeded'?($incoming['id']??null):($incoming['payment_id']??$incoming['payment']['id']??null);
        if (!is_string($ref)) throw new InvalidArgumentException('Missing payment reference.');
        $payment=$whop->payment($ref);
        if (($payment['id']??null)!==$ref||($payment['account_id']??null)!==$whop->account()) throw new DomainException('The payment account does not match.');
        $checkout=$payment['metadata']['openweb_checkout']??null;
        $membership=$payment['membership_id']??null;
        $checkout=is_string($checkout)&&is_uuid($checkout)?$checkout:null;
        $membership=is_string($membership)&&preg_match('/^mem_[A-Za-z0-9]{5,64}$/D',$membership)?$membership:null;
        if (!$checkout&&!$membership) return;
        $this->transaction(function()use($checkout,$membership,$payment,$ref,$event,$type,$whop):void {
            // Renewal receipts may lack checkout metadata. Only a membership
            // bound by the exact first checkout can authorise a renewal.
            $column=$checkout?'checkout_uuid':'membership_id';
            $tenant=$this->q('select tenant_uuid from v_pbx_commerce_subscriptions where '.$column.'=?',[$checkout??$membership])->fetchColumn();
            if (!$tenant) return;
            $row=$this->subscription($tenant,true);
            if (!$this->q('insert into v_pbx_commerce_events(event_id) values(?) on conflict do nothing returning event_id',[$event['id']])->fetchColumn()) return;
            $plan=pbx_commerce_catalog::plan($row['plan_code']);
            $amount=pbx_whop::cents($payment['subtotal']??null);
            $variant=$payment['variant_id']??null;
            $status=$payment['status']??null;
            if (!$row['bundle_uuid']||!$plan['monthly_price_cents']||$variant!==$whop->variant($row['plan_code'])||
                $amount!==$plan['monthly_price_cents']||($type==='payment.succeeded'&&$status!=='paid')||
                !$membership||(!$row['membership_id']&&(!$row['checkout_id']||($payment['checkout_configuration_id']??null)!==$row['checkout_id']))||
                ($row['membership_id']&&$membership!==$row['membership_id']))
                throw new DomainException('The verified payment does not match this PBX plan.');
            if (!is_string($payment['paid_at']??null)||!preg_match('/^\d{4}-\d\d-\d\dT/', $payment['paid_at']))
                throw new DomainException('The payment does not have a settlement date.');
            $paid=new DateTimeImmutable($payment['paid_at']);
            if ($paid->getTimestamp()>time()+300) throw new DomainException('The payment date is in the future.');
            $end=$paid->modify('+'.$plan['billing_period_days'].' days');
            $from=$paid->format(DATE_RFC3339);$until=$end->format(DATE_RFC3339);
            if ($type!=='payment.succeeded'||!empty($payment['refunded_at'])||!empty($payment['dispute_created_at'])) {
                $this->q("insert into v_pbx_commerce_payments values(?,?,now(),?,?,'reversed')
                    on conflict(payment_id) do update set status='reversed' where v_pbx_commerce_payments.tenant_uuid=excluded.tenant_uuid",
                    [$ref,$tenant,$from,$until]);
                $this->q("update v_pbx_commerce_subscriptions set state='suspended' where tenant_uuid=?",[$tenant]);
                if ($row['domain_uuid']) $this->q('update v_pbx_hosted_call_plans set active=false where domain_uuid=?',[$row['domain_uuid']]);
                return;
            }
            if (!$this->q("insert into v_pbx_commerce_payments values(?,?,now(),?,?,'paid') on conflict do nothing returning payment_id",
                [$ref,$tenant,$from,$until])->fetchColumn()) return;
            if ($row['state']==='suspended'||($row['paid_from']&&strtotime($row['paid_from'])>=$paid->getTimestamp())) return;
            $this->q('update v_pbx_commerce_subscriptions set membership_id=?,paid_from=?,paid_until=?,state=? where tenant_uuid=?',
                [$membership,$from,$until,$row['domain_uuid']?'active':'ready',$tenant]);
            if ($row['domain_uuid']) $this->q('update v_pbx_hosted_call_plans set active=true,period_start=?,period_end=? where domain_uuid=?',
                [$from,$until,$row['domain_uuid']]);
        });
    }
}
