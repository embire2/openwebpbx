<?php
/** The shared inbound registration and its ten verified 087 aliases. */
final class pbx_porta_primary {
    public const HOST='portasip.bizvoip.co.za';
    public const NAME='Porta Primary';
    public const TARGET=10;
    // Only attach() promotes a carrier-confirmed, inbound-only alias to available.
    private const VERIFIED="provider_id>0 and verified_at is not null
        and verified_at>now()-interval '24 hours' and verified_at<=now()";
    public function __construct(private PDO $db) {}

    private function q(string $sql,array $params=[]): PDOStatement {
        $stmt=$this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public static function normalize(string $did): string {
        if(!preg_match('/^(?:0|(?:\+|00)?27)(87[0-9]{7})$/D',$did,$m))
            throw new InvalidArgumentException('Choose a South African 087 number.');
        return '+27'.$m[1];
    }

    public function primary(): ?array {
        if(!$this->q("select to_regclass('v_pbx_porta_primary')")->fetchColumn())return null;
        $row=$this->q("select p.*,g.username from v_pbx_porta_primary p
            join v_gateways g using(domain_uuid,gateway_uuid) join v_domains d using(domain_uuid)
            join v_pbx_restore r using(domain_uuid)
            where p.enabled and d.domain_enabled and g.enabled and g.register and g.gateway=?
              and split_part(lower(g.proxy),':',1)=? and r.config->'trunks'->p.trunk_id->>'gateway_uuid'=p.gateway_uuid::text
              and r.config->'trunks'->p.trunk_id->>'enabled'='true'
              and not exists(select 1 from v_pbx_services s join v_pbx_tenants t using(tenant_uuid)
                  where s.domain_uuid=p.domain_uuid and not t.enabled)",[self::NAME,self::HOST])->fetch(PDO::FETCH_ASSOC);
        return $row?:null;
    }

    public function status(?string $domain=null): array {
        $p=$this->primary();
        if($domain!==null&&(!$p||$p['domain_uuid']!==$domain))
            throw new OutOfBoundsException('Porta Primary is unavailable on this PBX.');
        $counts=['available'=>0,'assigned'=>0,'pending'=>0,'review'=>0];
        if($p)foreach($this->q("select case when state='available' and not (".self::VERIFIED.") then 'linking' else state end state,
            count(*) total from v_pbx_porta_numbers where gateway_uuid=? group by 1",
            [$p['gateway_uuid']]) as $row){
            $key=in_array($row['state'],['claiming','linking'],true)?'pending':$row['state'];
            $counts[$key]+=(int)$row['total'];
        }
        return ['provider'=>self::NAME,'sip_host'=>self::HOST,'enabled'=>(bool)$p,'reserve_target'=>self::TARGET,
            'checked_at'=>$p['checked_at']??null,'last_error'=>$p['last_error']??null]+$counts;
    }

    public function choices(int $limit=10): array {
        $p=$this->primary();
        if(!$p)return [];
        return $this->q("select did from v_pbx_porta_numbers where gateway_uuid=? and state='available' and ".self::VERIFIED."
            order by created_at,did limit ".max(1,min($limit,self::TARGET)),[$p['gateway_uuid']])->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Must run inside the same transaction as the PBX rule or paid inventory hold. */
    public function select(int $count,?string $preferred=null): array {
        if(!$this->db->inTransaction()||!in_array($count,[1,2],true))throw new LogicException('Reserve numbers inside a provisioning transaction.');
        $p=$this->primary();
        if(!$p)throw new DomainException('Porta Primary is unavailable.');
        if($preferred!==null)$preferred=self::normalize($preferred);
        $rows=$this->q("select did from v_pbx_porta_numbers where gateway_uuid=? and state='available' and ".self::VERIFIED."
             order by case when did=? then 0 else 1 end,created_at,did limit $count for update skip locked",
             [$p['gateway_uuid'],$preferred])->fetchAll(PDO::FETCH_COLUMN);
        if(count($rows)!==$count||($preferred!==null&&$rows[0]!==$preferred))
            throw new pbx_tenant_api_error(409,'number_inventory_unavailable','The selected number is no longer available. Choose another number.');
        return $rows;
    }

    /** Only expose fields needed to check the origin of a call. */
    public function source(): array {
        $p=$this->primary();
        if(!$p)throw new DomainException('Porta Primary is unavailable.');
        $s=$this->q("select config->'trunks'->cast(? as text) from v_pbx_restore where domain_uuid=?",
            [$p['trunk_id'],$p['domain_uuid']])->fetchColumn();
        return array_intersect_key(json_decode($s,true,64,JSON_THROW_ON_ERROR),
            array_flip(['allowed_ips','gateway_uuid','source_field','enabled','host','name']));
    }

    public function managed(): bool {
        return (bool)$this->q("select to_regclass('v_pbx_porta_primary')")->fetchColumn()&&
            (bool)$this->q("select 1 from v_pbx_porta_primary")->fetchColumn();
    }

    /** The service creation transaction must own both the paid bundle and new domain. */
    public function bindHosted(string $did,string $domain,string $rule): bool {
        if(!$this->managed())return false;
        $row=$this->q("select n.*,s.tenant_uuid,s.state subscription_state from v_pbx_porta_numbers n
            left join v_pbx_commerce_subscriptions s on s.bundle_uuid=n.bundle_uuid where n.did=? for update of n",[$did])->fetch(PDO::FETCH_ASSOC);
        if(!$row)return false;
        if(!$this->db->inTransaction()||$row['state']!=='assigned'||$row['target_domain']||
            $row['subscription_state']!=='ready'||!$row['tenant_uuid']||!$this->primary()||
            !$this->q('select 1 from v_pbx_services where domain_uuid=? and tenant_uuid=?',[$domain,$row['tenant_uuid']])->fetchColumn())
            throw new DomainException('The number is not reserved for this service.');
        $this->q("update v_pbx_porta_numbers set target_domain=?,rule_uuid=? where did=?",[$domain,$rule,$did]);
        return true;
    }

    public function guard(array $rule,array $trunk,string $domain): void {
        if(!$this->managed())return;
        $patterns=($rule['condition']??'')==='ForwardAll'?pbx_v20_restore::incomingNumbers($trunk):pbx_v20_restore::incomingRuleNumbers($rule);
        foreach($patterns as $pattern){
            $pattern=str_replace('+','',$pattern);
            if(!preg_match('/^\*?[0-9]+$/D',$pattern))throw new DomainException('Invalid inbound number.');
            $value=str_starts_with($pattern,'*')?'%'.substr($pattern,1):$pattern;
            $match=$this->q("select 1 from v_pbx_porta_numbers where
                (substr(did,2) like ? or '0'||substr(did,4) like ? or '00'||substr(did,2) like ? or substr(did,4) like ?)
                and (rule_uuid is distinct from ? or target_domain is distinct from ?) limit 1",
                [$value,$value,$value,$value,$rule['rule_id'],$domain])->fetchColumn();
            if($match)throw new DomainException('This number is managed by Porta Primary. Edit its assigned route.');
        }
    }

    public function holdBundle(string $bundle,int $count,?string $preferred): void {
        foreach($this->select($count,$preferred) as $i=>$did){
            $this->q("update v_pbx_porta_numbers set state='assigned',bundle_uuid=?,request_uuid=? where did=? and state='available'",
                [$bundle,uuid(),$did]);
            $this->q('insert into v_pbx_commerce_numbers(did,bundle_uuid,ordinal) values(?,?,?)',[$did,$bundle,$i+1]);
        }
    }

    /** Refuse collisions even with a disabled route, alternate formatting or wildcard. */
    private function free(string $did): bool {
        $digits=substr($did,1);
        $forms=[$digits,'0'.substr($digits,2),'00'.$digits,substr($digits,2)];
        if($this->q("select 1 from v_pbx_commerce_numbers where did=? union all
             select 1 from v_destinations where regexp_replace(destination_number,'[^0-9]','','g') in (?,?,?,?) limit 1",
             [$did,...$forms])->fetchColumn())return false;
        foreach($this->q("select config->'inbound_rules' rules,config->'trunks' trunks from v_pbx_restore") as $row){
            $rules=json_decode($row['rules']??'[]',true,64,JSON_THROW_ON_ERROR);
            $trunks=json_decode($row['trunks']??'[]',true,64,JSON_THROW_ON_ERROR);
            $patterns=[];
            foreach($rules as $r)array_push($patterns,$r['number']??'',...($r['number_aliases']??[]));
            foreach($trunks as $t){
                $stock=$t['dids']??'';
                array_push($patterns,$t['main_number']??'',...(is_array($stock)?$stock:preg_split('/[,;\r\n]+/',$stock)));
            }
            foreach($patterns as $value){
                $value=preg_replace('/[^0-9*+]/','',(string)$value);
                if($value==='')continue;
                $raw=ltrim($value,'*+');
                foreach($forms as $form)if($form===$raw||(str_starts_with($value,'*')&&str_ends_with($form,$raw)))return false;
            }
        }
        return true;
    }

    private function intent(string $did,int $providerId,string $gateway): bool {
        $this->db->beginTransaction();
        try {
            $this->q("select pg_advisory_xact_lock(hashtext('openweb-incoming-number'))");
            $ok=$this->free($did) && $this->q("insert into v_pbx_porta_numbers(did,provider_id,gateway_uuid,state)
                values(?,?,?,'claiming') on conflict do nothing",[$did,$providerId,$gateway])->rowCount()===1;
            $this->db->commit();
            return $ok;
        } catch(Throwable $e){$this->db->rollBack();throw $e;}
    }

    private function attach(pbx_porta $provider,array $primary,array $row): void {
        $did=$row['did'];$digits=substr($did,1);$id=(int)$row['provider_id'];
        $account=(int)$primary['account_id'];$customer=(int)$primary['customer_id'];
        $info=$provider->rpc('DID/get_number_info',['number'=>$digits,'check_usage'=>1])['number_info']??[];
        if(($info['number']??'')!==$digits||(int)($info['i_did_number']??0)!==$id||
           !in_array((int)($info['i_customer']??0),[0,$customer],true)||!empty($info['external'])||!in_array($info['frozen']??null,['N',0,false],true))
            throw new DomainException('Number identity or ownership mismatch.');
        if(empty($info['i_customer'])&&empty($info['i_account'])&&empty($info['i_master_account'])){
            if($row['state']!=='claiming')throw new DomainException('Previously held number is no longer assigned.');
            $provider->assignNumber($did);
        }
        $lookup=function() use ($provider,$customer,$digits,$id) {
            $res=$provider->rpc('DID/get_customer_numbers',['i_customer'=>$customer,'number'=>$digits,
                'limit'=>3,'offset'=>0,'get_total'=>1]);
            $item=$res['number_list'][0]??[];
            if(count($res['number_list']??[])!==1||(int)($res['total']??0)!==1||
                ltrim((string)($item['did_number']??''),'+')!==$digits||(int)($item['i_customer']??$customer)!==$customer||
                (int)($item['i_did_number']??0)!==$id||!empty($item['extension_id'])||!empty($item['extension_name']))
                throw new DomainException('Customer inventory did not confirm the exact number.');
            return $item;
        };
        $item=$lookup();
        if(empty($item['i_account'])&&empty($item['i_master_account'])&&empty($item['master_account_id'])){
            if($row['state']!=='claiming')throw new DomainException('Previous alias assignment remains unconfirmed.');
            $this->q("update v_pbx_porta_numbers set state='linking' where did=?",[$did]);
            $provider->rpc('DID/assign_did_to_account',['i_did_number'=>$id,'i_master_account'=>$account]);
            $item=$lookup();
        }
        // BizVoIP sometimes omits i_master_account from a scoped alias response.
        // Always require the independently returned DID owner, master and exact alias ID.
        $readAlias=function(array $item) use ($provider,$account,$digits,$id) {
            $aliases=$provider->rpc('Account/get_alias_list',['i_master_account'=>$account,'id'=>$digits,
                'check_did'=>1,'limit'=>3,'offset'=>0])['alias_list']??[];
            $a=$aliases[0]??[];
            if(count($aliases)!==1||($a['id']??null)!==$digits||(int)($a['i_did_number']??0)!==$id||
                (array_key_exists('i_master_account',$a)&&(int)$a['i_master_account']!==$account)||
                (int)($item['i_master_account']??0)!==$account||(int)($a['i_account']??0)<1||
                (int)$a['i_account']===$account||(int)($item['i_account']??0)!==(int)$a['i_account'])
                throw new DomainException('The inbound alias is not confirmed on Porta Primary.');
            return $a;
        };
        $alias=$readAlias($item);
        if(($alias['blocked']??null)==='N'&&$this->q("select 1 from v_pbx_porta_numbers
                where state='linking' and did=? and provider_id=? and gateway_uuid=?",
                [$did,$id,$primary['gateway_uuid']])->fetchColumn()){
            // Only a newly linked alias can be changed. Keep its DID assigned and
            // disable its separate SIP login so inbound calls use the master.
            $provider->rpc('Account/update_alias',['alias_info'=>['i_account'=>(int)$alias['i_account'],
                'i_master_account'=>$account,'id'=>$digits,'i_did_number'=>$id,'blocked'=>'Y'],'release_assigned_did'=>0]);
            $confirmed=$readAlias($lookup());
            if((int)$alias['i_account']!==(int)$confirmed['i_account'])throw new DomainException('Alias identity changed.');
            $alias=$confirmed;
        }
        if(($alias['blocked']??null)!=='Y')throw new DomainException('Master-only inbound delivery is unconfirmed.');
        $this->db->beginTransaction();
        try{
            $this->q("select pg_advisory_xact_lock(hashtext('openweb-incoming-number'))");
            $this->q('select did from v_pbx_porta_numbers where did=? for update',[$did]);
            if(!$this->free($did))throw new DomainException('The number overlaps another PBX.');
            $this->q("update v_pbx_porta_numbers set state='available',verified_at=now() where did=? and state in ('linking','claiming','available')",[$did]);
            $this->db->commit();
        }catch(Throwable $e){$this->db->rollBack();throw $e;}
    }

    /** Only the separately installed worker receives the pin and the provider session. */
    public function sync(pbx_porta $provider,int $pinnedAccount,string $pinnedDomain,int $maximum=10): array {
        if(PHP_SAPI!=='cli'||$this->db->inTransaction()||$maximum<1||$maximum>10)
            throw new LogicException('Run the private carrier worker.');
        if(!$this->q('select pg_try_advisory_lock(20934,87)')->fetchColumn())
            throw new RuntimeException('A number refresh is running.');
        try {
            $p=$this->primary();
            if(!$p||$p['domain_uuid']!==$pinnedDomain||(int)$p['account_id']!==$pinnedAccount)
                throw new DomainException('Verify the primary SIP registration.');
            $owner=$provider->owner();
            if($owner['currency']!=='ZAR'||(int)$p['customer_id']!==$owner['i_customer'])
                throw new DomainException('The approved Porta customer does not match.');
            $list=$provider->rpc('Account/get_account_list',['i_customer'=>$owner['i_customer'],'id'=>$p['username'],
                'limit'=>3,'offset'=>0,'get_total'=>1])['account_list']??[];
            if(count($list)!==1||(int)($list[0]['i_customer']??0)!==$owner['i_customer']||
               (int)($list[0]['i_account']??0)!==$pinnedAccount||($list[0]['blocked']??null)!=='N'||($list[0]['id']??'')!==$p['username'])
                throw new DomainException('The registered line is unavailable.');
            foreach($this->q("select * from v_pbx_porta_numbers where gateway_uuid=? and (state in ('claiming','linking')
                    or (state='available' and (verified_at is null or verified_at>now() or verified_at<now()-interval '12 hours')))
                    order by created_at",[$p['gateway_uuid']])->fetchAll(PDO::FETCH_ASSOC) as $row){
                // Recovered orders count toward a restricted first batch.
                if($row['state']!=='available')$maximum=max(0,$maximum-1);
                try{$this->attach($provider,$p,$row);}
                catch(DomainException $e){
                    $this->q("update v_pbx_porta_numbers set state='review' where did=? and state<>'assigned'",[$row['did']]);
                    throw $e;
                }
            }
            $counts=$this->status();
            if($counts['review']||$counts['pending'])throw new DomainException('A previous number needs review before placing another request.');
            $needed=min($maximum,max(0,self::TARGET-$counts['available']));
            for($offset=0;$needed>0&&$offset<1000;$offset+=100){
                $list=$provider->availableNumbers(100,$offset);
                foreach($list['zero_fee_offers'] as $item){
                    $did=$item['number'];
                    if(!preg_match('/^\+2787[0-9]{7}$/D',$did)||$item['i_did_number']<1)continue;
                    if(!$this->intent($did,$item['i_did_number'],$p['gateway_uuid']))continue;
                    $this->attach($provider,$p,['did'=>$did,'provider_id'=>$item['i_did_number'],'state'=>'claiming']);
                    if(--$needed===0)break;
                }
                if($offset+100>=$list['provider_total'])break;
            }
            $this->q("update v_pbx_porta_primary set checked_at=now(),last_error=? where singleton",[$needed?'stock_shortage':null]);
            return $this->status();
        }catch(Throwable $e){
            $this->q("update v_pbx_porta_primary set last_error='carrier_review',checked_at=now() where singleton");
            throw $e;
        }finally{
            $this->q('select pg_advisory_unlock(20934,87)');
        }
    }
    public function due(): bool {
        return (bool)$this->q("select 1 from v_pbx_porta_primary p where enabled and
            (checked_at is null or checked_at<now()-interval '1 hour' or
             (last_error is null and (select count(*) from v_pbx_porta_numbers where gateway_uuid=p.gateway_uuid
                and state='available' and ".self::VERIFIED.")<?) or
             (last_error is not null and checked_at<now()-interval '15 minutes'))",[self::TARGET])->fetchColumn();
    }

    /** Enable the operator-selected SIP identity, never copy it into a customer PBX. */
    public function setup(pbx_porta $provider,int $id,string $domain,?string $operator=null): string {
        if(PHP_SAPI!=='cli'||posix_geteuid()!==0||!is_uuid($domain)||$id<1)
            throw new LogicException('Run setup from the private carrier console.');
        $owner=$provider->owner();$account=$provider->account($id);
        $login=$account['id']??'';
        if(!preg_match('/^2787[0-9]{7}$/D',$login)||($account['blocked']??'')!=='N'||$owner['currency']!=='ZAR')
            throw new DomainException('Select an enabled 087 registration under the approved billing customer.');
        $realm=$this->q("select d.domain_name from v_domains d join v_pbx_restore r using(domain_uuid)
            where d.domain_uuid=? and d.domain_enabled",[$domain])->fetchColumn();
        if(!$realm||pbx_commerce::managedDomain($this->db,$domain))throw new DomainException('Select the operator PBX.');
        $prev=$this->q('select * from v_pbx_porta_primary')->fetch(PDO::FETCH_ASSOC);
        if($prev&&($prev['domain_uuid']!==$domain||(int)$prev['account_id']!==$id||(int)$prev['customer_id']!==$owner['i_customer']))
            throw new DomainException('A different primary is already assigned.');
        $g=$this->q("select domain_uuid,gateway_uuid,proxy,enabled,register,username from v_gateways
            where username=? or auth_username=? or gateway=?",[$login,$login,self::NAME])->fetchAll(PDO::FETCH_ASSOC);
        if(!$g&&!$prev){
            $access=new pbx_access_keys($this->db);
            if(!$operator||!$access->domainAdmin($operator,$domain))
                throw new DomainException('Choose an active administrator of the operator PBX to create the new registration.');
            if(empty($account['h323_password']))throw new DomainException('The provider did not return the selected SIP credential.');
            $saved=$_SESSION??[];
            try{
                $_SESSION=['domain_uuid'=>$domain,'domain_name'=>$realm,'user_uuid'=>$operator];
                $admin=new pbx_admin($this->db);
                $admin->save('trunk','new',['name'=>self::NAME,'host'=>self::HOST,'transport'=>'udp',
                    'source_field'=>'ToUserPart','authentication'=>'password','username'=>$login,'password'=>$account['h323_password'],
                    'enabled'=>'1','register'=>'1','main_number'=>'0'.substr($login,2)]);
            }finally{$_SESSION=$saved;}
            if(!$this->q('select 1 from v_gateways where username=? and domain_uuid=?',[$login,$domain])->fetchColumn())throw new DomainException('Primary trunk creation failed.');
            return $this->setup($provider,$id,$domain,$operator);
        }
        $gateway=$g[0]??[];
        if(count($g)!==1||$gateway['domain_uuid']!==$domain||!$gateway['enabled']||!$gateway['register']||
            $gateway['username']!==$login||explode(':',$gateway['proxy'])[0]!==self::HOST||
            ($prev&&$prev['gateway_uuid']!==$gateway['gateway_uuid']))
            throw new DomainException('Review the existing SIP account before setup.');
        $gid=$gateway['gateway_uuid'];
        $this->db->beginTransaction();
        try{
            $c=json_decode($this->q('select config from v_pbx_restore where domain_uuid=? for update',[$domain])->fetchColumn(),true,128,JSON_THROW_ON_ERROR);
            $matches=array_filter($c['trunks'],fn($v)=>$v['gateway_uuid']===$gid);
            $key=(string)array_key_first($matches);
            $trunk=$matches[$key]??[];
            if(count($matches)!==1||!$trunk['enabled']||$trunk['host']!==self::HOST||empty($trunk['allowed_ips'])||
                !in_array($trunk['source_field']??'',['','ToUserPart'],true))
                throw new DomainException('Confirm the incoming SIP source and number field.');
            $this->q("update v_pbx_restore set config=jsonb_set(config,array['trunks',cast(? as text),'name'],to_jsonb(cast(? as text)))
                where domain_uuid=?",[$key,self::NAME,$domain]);
            $this->q('update v_gateways set gateway=? where domain_uuid=? and gateway_uuid=?',[self::NAME,$domain,$gid]);
            $this->q('insert into v_pbx_porta_primary(domain_uuid,gateway_uuid,trunk_id,customer_id,account_id,enabled)
                values(?,?,?,?,?,true) on conflict(singleton) do update set enabled=true where v_pbx_porta_primary.gateway_uuid=excluded.gateway_uuid',
                [$domain,$gid,$key,$owner['i_customer'],$id]);
            if(!$this->primary())throw new DomainException('The registration needs review.');
            $this->db->commit();
            return $gid;
        }catch(Throwable $e){$this->db->rollBack();throw $e;}
    }
}
