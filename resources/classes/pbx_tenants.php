<?php
/** OpenWeb PBX tenant provisioning. All records are copied into a tenant-owned PBX domain. */
class pbx_tenants {
    private PDO $db;
    public function __construct(?PDO $db = null) { $this->db = $db ?? database::new()->db; $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); }
    private function query(string $sql, array $params = []): PDOStatement { $s=$this->db->prepare($sql); foreach($params as $key=>$value)$s->bindValue(':'.$key,$value,$value===null?PDO::PARAM_NULL:(is_bool($value)?PDO::PARAM_BOOL:(is_int($value)?PDO::PARAM_INT:PDO::PARAM_STR)));$s->execute();return $s; }
    public function installed(): bool { return (bool)$this->query("select to_regclass('v_pbx_tenants')")->fetchColumn(); }
    protected function allowed(string $name): bool { return permission_exists($name); }
    public function platform(): bool { return $this->allowed('pbx_tenant_manage'); }
    public function reseller(): bool {if(!$this->query("select 1 from information_schema.columns where table_schema=current_schema() and table_name='v_pbx_tenants' and column_name='reseller_user_uuid'")->fetchColumn())return false;return !empty($_SESSION['authorized'])&&(bool)$this->query("select 1 from v_users u join v_pbx_tenants rt on rt.owner_user_uuid=u.user_uuid and rt.enabled join v_user_groups ug on ug.user_uuid=u.user_uuid join v_group_permissions p on p.group_uuid=ug.group_uuid where u.user_uuid=:user and u.user_enabled='true' and p.permission_name='pbx_reseller_manage' and p.permission_assigned='true' limit 1",['user'=>$_SESSION['user_uuid']??'00000000-0000-0000-0000-000000000000'])->fetchColumn();}
    public function tenant(): ?array {
        return $this->query('select t.* from v_pbx_tenants t join v_users u on u.user_uuid=:user where t.owner_user_uuid=u.user_uuid or t.home_domain_uuid=u.domain_uuid or exists(select 1 from v_pbx_services s where s.tenant_uuid=t.tenant_uuid and s.domain_uuid=u.domain_uuid)', ['user'=>$_SESSION['user_uuid'] ?? '00000000-0000-0000-0000-000000000000'])->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    public function workspaceOnly(): bool { $t=$this->tenant(); return $t && $t['home_domain_uuid'] === ($_SESSION['domain_uuid'] ?? ''); }
    public function canDomain(string $domain): bool {
        if ($this->platform() || $this->allowed('domain_all')) return true;
        if($this->reseller()&&$this->query("select 1 from v_pbx_tenants t left join v_pbx_services s using(tenant_uuid) where t.enabled and (t.owner_user_uuid=:user or t.reseller_user_uuid=:user) and (t.home_domain_uuid=:domain or s.domain_uuid=:domain) limit 1",['user'=>$_SESSION['user_uuid'],'domain'=>$domain])->fetchColumn())return true;
        $t=$this->tenant();
        if (!$t) return $domain === ($_SESSION['user']['domain_uuid'] ?? '');
        if (!$t['enabled']) return false;
        if ($t['owner_user_uuid'] !== ($_SESSION['user_uuid'] ?? '')) return $domain === ($_SESSION['user']['domain_uuid'] ?? '');
        return $domain === $t['home_domain_uuid'] || (bool)$this->query('select 1 from v_pbx_services where tenant_uuid=:tenant and domain_uuid=:domain',['tenant'=>$t['tenant_uuid'],'domain'=>$domain])->fetchColumn();
    }
    public function guard(): void {
        // Authentication can restore the owner's original platform domain.
        // Reapply an already verified tenant host before checking fresh setup.
        if(!empty($_SESSION['authorized'])&&pbx_onboarding::required($this->db))pbx_tenant_domains::guardRequest($this->db);
        if(!empty($_SESSION['authorized'])&&pbx_onboarding::required($this->db)&&!pbx_onboarding::allowsDomain($this->db,(string)($_SESSION['domain_uuid']??''))){
            $path=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);$repair=false;
            foreach(['/app/pbx_onboarding/','/app/pbx_updates/','/app/pbx_backups/','/app/pbx_protection/','/app/pbx_api_keys/','/app/tenant_services/','/core/users/user_profile.php']as $prefix)if(is_string($path)&&str_starts_with($path,$prefix))$repair=true;
            if(!in_array($path,['/login.php','/logout.php','/api-docs','/api-docs/','/api-docs/index.php'],true)&&!$repair){header('Location: /app/pbx_onboarding/',true,303);exit;}
        }
        if (!$this->installed() || empty($_SESSION['authorized']) || $this->allowed('domain_all')) return;
        $t=$this->tenant(); if (!$t) return;
        $enabled=$this->query('select user_enabled from v_users where user_uuid=:user',['user'=>$_SESSION['user_uuid']])->fetchColumn();
        if (!$enabled || !$t['enabled'] || !$this->canDomain($_SESSION['domain_uuid'])) { http_response_code(403); exit('This tenant account or PBX service is unavailable.'); }
        $path=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);
        if ($this->publicSignup($t) && (!is_string($path) || !self::publicApplicationPath($path))) {
            http_response_code(403);exit('Use the OpenWeb PBX Desktop to manage this self-service account. Legacy administration pages are unavailable.');
        }
        if($this->workspaceOnly() && !str_starts_with($path,'/app/tenant_services/') && !str_starts_with($path,'/app/pbx_setup/') && !str_starts_with($path,'/app/pbx_staff/') && !str_starts_with($path,'/app/pbx_updates/') && !str_starts_with($path,'/app/pbx_protection/') && !str_starts_with($path,'/app/pbx_api_keys/') && !str_starts_with($path,'/app/pbx_reseller/') && !str_starts_with($path,'/core/desktop/') && !in_array($path,['/','/index.php','/login.php','/logout.php','/core/users/user_profile.php','/core/dashboard/','/tenantadmin','/tenantadmin/','/tenantadmin/index.php','/api-docs','/api-docs/','/api-docs/index.php'],true)) {
            http_response_code(403);exit('Create or open a PBX service from Tenant Services to use this application.');
        }
    }
    /** Public registrations use the tenant-scoped modern applications only. */
    public static function publicApplicationPath(string $path): bool {
        if ($path==='' || str_contains($path,'%') || str_contains($path,'\\') || str_contains($path,'//')
            || preg_match('~(?:^|/)\.\.?(/|$)|[\x00-\x20\x7f]~',$path)) return false;
        foreach(['/core/desktop/','/app/tenant_services/','/app/pbx_onboarding/','/app/pbx_setup/','/app/pbx_greetings/','/app/pbx_vc_recordings/',
                 '/app/pbx_mobile/','/app/pbx_phone_health/','/app/pbx_hotel_minibar/','/app/pbx_meet/','/app/pbx_protection/','/app/pbx_api_keys/','/app/pbx_reseller/'] as $prefix) {
            if (str_starts_with($path,$prefix)) return true;
        }
        return in_array($path,['/','/index.php','/login.php','/logout.php','/core/dashboard/',
            '/core/dashboard/index.php','/tenantadmin','/tenantadmin/','/tenantadmin/index.php','/api-docs','/api-docs/','/api-docs/index.php'],true);
    }
    public function tenants(): array {
        if ($this->platform()) return $this->query('select t.*, (select count(*) from v_pbx_services s where s.tenant_uuid=t.tenant_uuid) service_count from v_pbx_tenants t order by created_at desc')->fetchAll(PDO::FETCH_ASSOC);
        if($this->reseller())return $this->query('select t.*,(select count(*) from v_pbx_services s where s.tenant_uuid=t.tenant_uuid) service_count from v_pbx_tenants t where owner_user_uuid=:user or reseller_user_uuid=:user order by created_at desc',['user'=>$_SESSION['user_uuid']])->fetchAll(PDO::FETCH_ASSOC);
        $t=$this->tenant();return $t ? [$t] : [];
    }
    public function assertTenant(string $id, bool $owner = false): array {
        $t=$this->query('select * from v_pbx_tenants where tenant_uuid=:id',['id'=>$this->id($id)])->fetch(PDO::FETCH_ASSOC);
        $mine=$this->tenant();
        if (!$t || (!$this->platform() && !($this->reseller()&&($t['reseller_user_uuid']??null)===($_SESSION['user_uuid']??null)) && (!$mine || $mine['tenant_uuid'] !== $id || ($owner && $t['owner_user_uuid'] !== $_SESSION['user_uuid'])))) throw new RuntimeException('Tenant access denied.');
        if (!$t['enabled']) throw new RuntimeException('This tenant is suspended.');
        return $t;
    }
    private function id(string $value): string { if (!is_uuid($value)) throw new InvalidArgumentException('Invalid record identifier.');return $value; }
    private function label(string $value, int $max = 120): string { $value=trim($value);if ($value==='' || mb_strlen($value)>$max || preg_match('/[\x00-\x1f]/',$value)) throw new InvalidArgumentException('Enter a valid name.');return $value; }
    private function slug(string $value): string { $value=strtolower(trim($value));if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?$/D',$value)) throw new InvalidArgumentException('Use a short name with letters, numbers, and hyphens.');return $value; }
    private function key(): string {
        $key=@file_get_contents(pbx_paths::key());
        if ($key===false || strlen($key)!==SODIUM_CRYPTO_SECRETBOX_KEYBYTES) throw new RuntimeException('Template encryption is not configured.');return $key;
    }
    private function seal(array $data): string { $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);return base64_encode($nonce.sodium_crypto_secretbox(json_encode($data,JSON_THROW_ON_ERROR),$nonce,$this->key())); }
    private function unseal(string $data): array {
        $raw=base64_decode($data,true);if (!$raw || strlen($raw)<40) throw new RuntimeException('Template data is unavailable.');
        $plain=sodium_crypto_secretbox_open(substr($raw,24),substr($raw,0,24),$this->key());if ($plain===false) throw new RuntimeException('Template data is unavailable.');return json_decode($plain,true,512,JSON_THROW_ON_ERROR);
    }
    private function insert(string $table,array $row): void {
        // Table and column identifiers are exclusively supplied by this class.
        $columns=array_keys($row);$this->query('insert into '.$table.'('.implode(',',$columns).') values('.implode(',',array_map(fn($v)=>':'.$v,$columns)).')',$row);
    }
    public function invite(array $input): string {
        if (!$this->platform()&&!$this->reseller()) throw new RuntimeException('Tenant management permission is required.');
        $name=$this->label($input['tenant_name'] ?? '');$slug=$this->slug($input['slug'] ?? '');$email=strtolower(trim($input['email'] ?? ''));
        if (!filter_var($email,FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a valid administrator email.');
        if ($this->query('select 1 from v_users where lower(username)=:email or lower(user_email)=:email',['email'=>$email])->fetchColumn()) throw new InvalidArgumentException('This email already has an account.');
        $limit=filter_var($input['service_limit'] ?? 10,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100]]);if (!$limit) throw new InvalidArgumentException('Service limit must be between 1 and 100.');
        $token=bin2hex(random_bytes(32));$domain=uuid();$id=uuid();
        $this->db->beginTransaction();try {
            $this->insert('v_domains',['domain_uuid'=>$domain,'domain_name'=>$slug.'.'.pbx_paths::host(),'domain_description'=>$name.' workspace','domain_enabled'=>'true']);
            $this->insert('v_pbx_tenants',['tenant_uuid'=>$id,'tenant_name'=>$name,'slug'=>$slug,'home_domain_uuid'=>$domain,'invite_email'=>$email,'invite_hash'=>hash('sha256',$token),'invite_expires'=>gmdate('c',time()+604800),'service_limit'=>$limit]);
            if(!$this->platform()){$this->query('update v_pbx_tenants set reseller_user_uuid=:user where tenant_uuid=:id',['user'=>$_SESSION['user_uuid'],'id'=>$id]);}
            $this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
        return '/app/tenant_services/accept.php?invite='.$token;
    }
    public function invitation(string $token): ?array {
        if (!preg_match('/^[a-f0-9]{64}$/D',$token)) return null;
        return $this->query('select * from v_pbx_tenants where invite_hash=:hash and invite_expires>now() and owner_user_uuid is null and enabled=true',['hash'=>hash('sha256',$token)])->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    public function renewInvitation(string $id): string {
        if (!$this->platform()&&!$this->reseller()) throw new RuntimeException('Tenant management permission is required.');
        if(!$this->platform())$this->assertTenant($id);
        $token=bin2hex(random_bytes(32));
        $updated=$this->query('update v_pbx_tenants set invite_hash=:hash,invite_expires=:expires where tenant_uuid=:id and owner_user_uuid is null and enabled=true returning tenant_uuid',['hash'=>hash('sha256',$token),'expires'=>gmdate('c',time()+604800),'id'=>$this->id($id)])->fetchColumn();
        if (!$updated) throw new RuntimeException('Only active, unaccepted invitations can be renewed.');
        return '/app/tenant_services/accept.php?invite='.$token;
    }
    public function accept(string $token,string $password): void {
        if (strlen($password)<10 || strlen($password)>72 || str_contains($password,"\0")) throw new InvalidArgumentException('Choose a password between 10 and 72 bytes.');
        $this->db->beginTransaction();try {
            $t=$this->query('select * from v_pbx_tenants where invite_hash=:hash and invite_expires>now() and owner_user_uuid is null and enabled=true for update',['hash'=>hash('sha256',$token)])->fetch(PDO::FETCH_ASSOC);
            if (!$t) throw new RuntimeException('This invitation has expired or has already been used.');
            if ($this->query('select 1 from v_users where lower(username)=:email or lower(user_email)=:email',['email'=>$t['invite_email']])->fetchColumn()) throw new RuntimeException('This email already has an account.');
            $user=uuid();$group=$this->query("select group_uuid from v_groups where group_name='tenant_admin' and domain_uuid is null")->fetchColumn();
            $this->insert('v_users',['user_uuid'=>$user,'domain_uuid'=>$t['home_domain_uuid'],'username'=>$t['invite_email'],'user_email'=>$t['invite_email'],'password'=>password_hash($password,PASSWORD_DEFAULT),'user_enabled'=>'true','user_type'=>'default']);
            $this->insert('v_user_groups',['user_group_uuid'=>uuid(),'domain_uuid'=>$t['home_domain_uuid'],'user_uuid'=>$user,'group_uuid'=>$group,'group_name'=>'tenant_admin']);
            $this->query('update v_pbx_tenants set owner_user_uuid=:user,invite_hash=null,invite_expires=null where tenant_uuid=:id',['user'=>$user,'id'=>$t['tenant_uuid']]);$this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    public function suspend(string $id,bool $enabled): void {
        if (!$this->platform()&&!$this->reseller()) throw new RuntimeException('Tenant management permission is required.');
        if(!$this->platform()){$t=$this->query('select reseller_user_uuid from v_pbx_tenants where tenant_uuid=:id',['id'=>$this->id($id)])->fetchColumn();if($t!==($_SESSION['user_uuid']??''))throw new RuntimeException('Tenant access denied.');}
        $this->query('update v_pbx_tenants set enabled=:enabled where tenant_uuid=:id',['id'=>$this->id($id),'enabled'=>$enabled?'true':'false']);
    }
    public function templates(bool $manage = false): array {
        $t=$this->tenant();$params=['tenant'=>$t['tenant_uuid'] ?? '00000000-0000-0000-0000-000000000000'];
        $filter=$this->platform() ? ($manage ? 'true' : 'published=true') : ($manage ? 'tenant_uuid=:tenant' : 'published=true and (tenant_uuid is null or tenant_uuid=:tenant)');
        if (!$manage && !$this->platform() && $this->publicSignup($t)) $filter.=' and (tenant_uuid=:tenant or api_enabled=true)';
        if ($this->platform()) $params=[];
        $rows=$this->query('select template_uuid,tenant_uuid,template_name,description,published,version,updated_at from v_pbx_templates where '.$filter.' order by template_name',$params)->fetchAll(PDO::FETCH_ASSOC);
        if (!$manage && !$this->platform() && $this->publicSignup($t)) {
            $rows=array_values(array_filter($rows,function(array $row): bool {
                try {$this->template($row['template_uuid']);return true;} catch (RuntimeException $e) {return false;}
            }));
        }
        return $rows;
    }
    public function template(string $id,bool $manage = false): array {
        $r=$this->query('select * from v_pbx_templates where template_uuid=:id',['id'=>$this->id($id)])->fetch(PDO::FETCH_ASSOC);$t=$this->tenant();
        if (!$r || (!$this->platform() && (($manage && $r['tenant_uuid']!==($t['tenant_uuid']??'')) || (!$manage && (!$r['published'] || ($r['tenant_uuid']!==null && $r['tenant_uuid']!==($t['tenant_uuid']??''))))))) throw new RuntimeException('Template access denied.');
        if (!$manage && !$r['published']) throw new RuntimeException('Choose a published template.');
        // Public signups may also enter the normal portal. Opt-in applies at
        // the shared model, so knowing a template UUID cannot bypass the API.
        if (!$manage && !$this->platform() && $r['tenant_uuid']===null && $this->publicSignup($t) && empty($r['api_enabled'])) throw new RuntimeException('Template access denied.');
        $r['config']=$this->unseal($r['payload_ciphertext']);
        if (!$manage && !$this->platform() && $r['tenant_uuid']===null && $this->publicSignup($t)
            && (!empty($r['config']['trunks']) || !empty($r['config']['rules']) || !empty($r['config']['settings']))) throw new RuntimeException('Choose a provider-free starter template.');
        $r['config']['settings']=array_values(array_filter($r['config']['settings']??[],static fn($s)=>!pbx_voicemail_policy::retiredSetting((string)($s['category']??''),(string)($s['subcategory']??''))));unset($r['payload_ciphertext']);return $r;
    }
    private function publicSignup(?array $tenant): bool {
        if (!$tenant || !$this->query("select to_regclass('v_pbx_api_registrations')")->fetchColumn()) return false;
        return (bool)$this->query('select 1 from v_pbx_api_registrations where tenant_uuid=:tenant and verified_at is not null limit 1',['tenant'=>$tenant['tenant_uuid']])->fetchColumn();
    }
    public static function settingAllowed(string $category,string $subcategory,string $type): bool {
        // Allow domain-level business settings, never authentication, roles, executable paths, or global configuration.
        $categories=['dialplan','voicemail','email','smtp','timezone','limit','recordings','call_recording','ivr','ring_group','ring_groups','call_center','conference','fax','extension','extensions','device','devices','provision','cdr','xml_cdr','contacts','sip','number_translation'];
        if (pbx_voicemail_policy::retiredSetting($category,$subcategory)) return false;
        return in_array($category,$categories,true) && preg_match('/^[a-z][a-z0-9_]{0,79}$/D',$subcategory) && !preg_match('/(path|directory|command|script|url|domain|user_uuid|enabled_languages|security|api_key)/i',$subcategory) && in_array($type,['text','numeric','boolean','array'],true);
    }
    private function config(array $c,array $previous=[]): array {
        $c=array_intersect_key($c,array_flip(['timezone','extension_start','extension_count','extension_limit','concurrent_calls','caller_id_name','caller_id_number','trunks','rules','settings']));
        $c['timezone']=$c['timezone'] ?? 'Africa/Johannesburg';if (!in_array($c['timezone'],DateTimeZone::listIdentifiers(),true)) throw new InvalidArgumentException('Choose a valid timezone.');
        foreach(['extension_start'=>[100,999999999],'extension_count'=>[0,100],'extension_limit'=>[1,10000],'concurrent_calls'=>[1,10000]] as $key=>$range){$c[$key]=filter_var($c[$key]??($key==='extension_start'?100:($key==='extension_limit'?100:($key==='concurrent_calls'?5:0))),FILTER_VALIDATE_INT,['options'=>['min_range'=>$range[0],'max_range'=>$range[1]]]);if($c[$key]===false)throw new InvalidArgumentException('Invalid extension range or limit.');}
        foreach(pbx_service_codes::NUMBERS as $code) if($c['extension_count']>0 && (int)$code >= $c['extension_start'] && (int)$code < $c['extension_start']+$c['extension_count']) throw new InvalidArgumentException('The extension range contains a reserved phone service (121 or 1026). Choose another range.');
        if($c['extension_count']>$c['extension_limit'])throw new InvalidArgumentException('Initial extensions exceed the extension limit.');
        $c['caller_id_name']=trim($c['caller_id_name']??'');$c['caller_id_number']=trim($c['caller_id_number']??'');
        if(strlen($c['caller_id_name'])>80 || preg_match('/[\x00-\x1f]/',$c['caller_id_name']) || !preg_match('/^[+0-9]{0,20}$/D',$c['caller_id_number']))throw new InvalidArgumentException('Invalid caller ID.');
        $c['trunks']=array_values($c['trunks']??[]);$c['rules']=array_values($c['rules']??[]);$c['settings']=array_values($c['settings']??[]);
        if(count($c['trunks'])>10 || count($c['rules'])>30 || count($c['settings'])>100)throw new InvalidArgumentException('This template has too many entries.');
        foreach($c['trunks'] as $i=>&$g){
            $g=array_intersect_key($g,array_flip(['name','proxy','username','password','transport','register','enabled']));$g['name']=$this->label($g['name']??'',60);
            foreach(['proxy','username'] as $key){$g[$key]=trim($g[$key]??'');if(strlen($g[$key])>200 || preg_match('/[\x00-\x20<>"\'\\\\]/',$g[$key]))throw new InvalidArgumentException('Invalid SIP proxy or username.');}
            if($g['proxy']==='' || !preg_match('/^[a-zA-Z0-9.\-\[\]:]+$/D',$g['proxy']))throw new InvalidArgumentException('Enter a SIP proxy hostname or address.');
            if(!in_array($g['transport']??'udp',['udp','tcp','tls'],true))throw new InvalidArgumentException('Invalid SIP transport.');$g['transport']=$g['transport']??'udp';
            if(($g['password']??'')===''){$g['password']='';foreach($previous['trunks']??[] as $old)if($old['name']===$g['name']&&$old['proxy']===$g['proxy']&&$old['username']===$g['username'])$g['password']=$old['password'];}
            if(strlen($g['password'])>256 || preg_match('/[\x00-\x1f]/',$g['password']))throw new InvalidArgumentException('Invalid SIP password.');
            $g['register']=!empty($g['register']);$g['enabled']=!empty($g['enabled']);
        }unset($g);
        foreach($c['rules'] as &$r){$r=array_intersect_key($r,array_flip(['name','pattern','trunk','prefix']));$r['name']=$this->label($r['name']??'',60);$r['pattern']=trim($r['pattern']??'');$r['trunk']=(int)($r['trunk']??-1);$r['prefix']=trim($r['prefix']??'');
            if(strlen($r['pattern'])>180 || !str_starts_with($r['pattern'],'^') || !str_ends_with($r['pattern'],'$') || !preg_match('/\((?!\?)/',$r['pattern']) || preg_match('/[\x00-\x1f~<>]/',$r['pattern']) || @preg_match('~'.$r['pattern'].'~','')===false)throw new InvalidArgumentException('Call rules need a valid anchored pattern with a capture group for the dialled number.');
            if(!isset($c['trunks'][$r['trunk']]) || !preg_match('/^[+0-9]{0,10}$/D',$r['prefix']))throw new InvalidArgumentException('Choose a trunk and a numeric dial prefix.');
        }unset($r);
        foreach($c['settings'] as $i=>&$s){$s=array_intersect_key($s,array_flip(['category','subcategory','type','value']));if(!self::settingAllowed($s['category']??'',$s['subcategory']??'',$s['type']??''))throw new InvalidArgumentException('This domain setting is not permitted in a tenant template.');
            if($s['category']==='limit'&&$s['subcategory']==='extensions')throw new InvalidArgumentException('Set the extension limit in the PBX defaults section.');
            if(preg_match('/password|secret|token/i',$s['subcategory']) && ($s['value']??'')==='')foreach($previous['settings']??[] as $old)if($old['category']===$s['category']&&$old['subcategory']===$s['subcategory']&&$old['type']===$s['type'])$s['value']=$old['value'];
            $s['value']=(string)($s['value']??'');if(strlen($s['value'])>4096 || str_contains($s['value'],"\0"))throw new InvalidArgumentException('Setting value is too long.');
            if($s['type']==='numeric'&&!is_numeric($s['value']))throw new InvalidArgumentException('A numeric setting requires a number.');
            if($s['type']==='boolean'&&!in_array($s['value'],['true','false'],true))throw new InvalidArgumentException('A boolean setting requires true or false.');
        }unset($s);return $c;
    }
    public function saveTemplate(array $input): string {
        if(!$this->allowed('pbx_template_manage'))throw new RuntimeException('Template management permission is required.');
        $id=!empty($input['template_uuid'])?$this->id($input['template_uuid']):uuid();$previous=!empty($input['template_uuid'])?$this->template($id,true):null;
        $c=$this->config($input['config']??[],$previous['config']??[]);$tenant=$previous['tenant_uuid']??($this->platform()?null:($this->tenant()['tenant_uuid']??null));if(!$this->platform()&&!$tenant)throw new RuntimeException('A tenant account is required.');
        $name=$this->label($input['template_name']??'');$description=trim($input['description']??'');if(strlen($description)>2000)throw new InvalidArgumentException('Description is too long.');
        $planSchema=false;$plan=null;
        if($this->query("select 1 from information_schema.columns where table_schema=current_schema() and table_name='v_pbx_templates' and column_name='resource_plan_uuid'")->fetchColumn()) {
            $planSchema=true;$plan=$input['resource_plan_uuid']??($previous['resource_plan_uuid']??null);if($plan==='')$plan=null;
            if($plan!==null){$this->id($plan);$p=$this->query('select * from v_pbx_resource_plans where plan_uuid=:id and enabled',['id'=>$plan])->fetch(PDO::FETCH_ASSOC);if(!$p)throw new InvalidArgumentException('Choose an enabled resource package.');
                if(!$this->platform()){$mine=$this->tenant();$policy=$this->query('select * from v_pbx_reseller_settings where singleton')->fetch(PDO::FETCH_ASSOC);$approved=$mine['resource_plan_uuid']??$policy['default_plan_uuid'];if($policy['hosted']&&$plan!==$approved){if(!$this->reseller()||$p['owner_user_uuid']!==$_SESSION['user_uuid'])throw new RuntimeException('Choose the package assigned to your tenant.');$ceiling=(new pbx_reseller($this->db))->ceiling();if($ceiling&&((int)$p['extension_limit']>$ceiling['extension_limit']||(int)$p['concurrent_calls']>$ceiling['concurrent_calls']))throw new RuntimeException('Choose a package within your operator-approved reseller allowance.');}if(!$policy['hosted']&&$p['owner_user_uuid']!==$_SESSION['user_uuid']&&$plan!==$approved)throw new RuntimeException('This resource package is not assigned to your tenant.');}
            }
        }
        $params=['id'=>$id,'tenant'=>$tenant,'name'=>$name,'description'=>$description,'published'=>!empty($input['published'])?'true':'false','payload'=>$this->seal($c)];
        $apiSchema=(bool)$this->query("select 1 from information_schema.columns where table_schema=current_schema() and table_name='v_pbx_templates' and column_name='api_enabled'")->fetchColumn();
        if(array_key_exists('api_enabled',$input)&&!$this->platform())throw new RuntimeException('Only the platform administrator can publish API starter templates.');
        $apiEnabled=array_key_exists('api_enabled',$input)?in_array($input['api_enabled'],[true,'true','1',1],true):!empty($previous['api_enabled']);
        if($apiEnabled&&(!$apiSchema||!$this->platform()||$tenant!==null||$params['published']!=='true'||$c['trunks']||$c['rules']||$c['settings']))throw new InvalidArgumentException('API starter templates must be shared, published and contain no provider connections, outgoing rules or extra settings.');
        if($apiSchema)$params['api']=$apiEnabled?'true':'false';
        if($planSchema)$params['plan']=$plan;
        if($previous){unset($params['tenant']);$this->query('update v_pbx_templates set template_name=:name,description=:description,published=:published,payload_ciphertext=:payload,'.($apiSchema?'api_enabled=:api,':'').($planSchema?'resource_plan_uuid=:plan,':'').'version=version+1,updated_at=now() where template_uuid=:id',$params);}
        else $this->query('insert into v_pbx_templates(template_uuid,tenant_uuid,template_name,description,published,payload_ciphertext'.($apiSchema?',api_enabled':'').($planSchema?',resource_plan_uuid':'').') values(:id,:tenant,:name,:description,:published,:payload'.($apiSchema?',:api':'').($planSchema?',:plan':'').')',$params);
        return $id;
    }
    public function services(): array {
        if($this->platform())return $this->query('select s.*,d.domain_name,t.tenant_name,t.enabled from v_pbx_services s join v_domains d using(domain_uuid) join v_pbx_tenants t using(tenant_uuid) order by s.created_at desc')->fetchAll(PDO::FETCH_ASSOC);
        if($this->reseller())return $this->query('select s.*,d.domain_name,t.tenant_name,t.enabled from v_pbx_services s join v_domains d using(domain_uuid) join v_pbx_tenants t using(tenant_uuid) where t.owner_user_uuid=:user or t.reseller_user_uuid=:user order by s.created_at desc',['user'=>$_SESSION['user_uuid']])->fetchAll(PDO::FETCH_ASSOC);
        $t=$this->tenant();if(!$t)return [];
        $params=['tenant'=>$t['tenant_uuid']];$filter='';if($t['owner_user_uuid']!==$_SESSION['user_uuid']){$filter=' and s.domain_uuid=:domain';$params['domain']=$_SESSION['user']['domain_uuid'];}
        return $this->query('select s.*,d.domain_name,t.tenant_name,t.enabled from v_pbx_services s join v_domains d using(domain_uuid) join v_pbx_tenants t using(tenant_uuid) where s.tenant_uuid=:tenant'.$filter.' order by s.created_at desc',$params)->fetchAll(PDO::FETCH_ASSOC);
    }
    public function switchService(string $id): void {
        $s=$this->query('select s.*,d.domain_name from v_pbx_services s join v_domains d using(domain_uuid) where service_uuid=:id',['id'=>$this->id($id)])->fetch(PDO::FETCH_ASSOC);
        if(!$s || !$this->canDomain($s['domain_uuid']))throw new RuntimeException('PBX service access denied.');$this->assertTenant($s['tenant_uuid']);
        $previous=$_SESSION['domain_uuid'];$domains=new domains;
        // New setup domains must be visible in ordinary extension forms.
        // Refresh only after authorization, and keep tenant visibility scoped.
        $domains->session();
        if(!$this->platform()&&!$this->allowed('domain_all')) {
            $_SESSION['domains']=array_filter($_SESSION['domains'],fn(array $row):bool=>$this->canDomain($row['domain_uuid']));
        }
        // session() can select HTTP_HOST when no username has been recorded;
        // an explicitly authorized service switch remains the selected PBX.
        $_SESSION['previous_domain_uuid']=$previous;$_SESSION['domain_uuid']=$s['domain_uuid'];$_SESSION['domain_name']=$s['domain_name'];$_SESSION['context']=$s['domain_name'];unset($_SESSION['extension_array'],$_SESSION['menu']);
        (new domains)->set();settings::clear_cache();
    }
    private function defaults(string $domain,string $name): void {
        // Copy only standard application dialplans from the platform, never another tenant's PBX.
        $source=$this->query('select domain_uuid,domain_name from v_domains where domain_name=:host',['host'=>pbx_paths::host()])->fetch(PDO::FETCH_ASSOC);
        if(!$source)throw new RuntimeException('The platform PBX domain is unavailable.');
        $stock=[];
        foreach (glob(PROJECT_ROOT.'/app/dialplans/resources/switch/conf/dialplan/*.xml') as $file) {
            $xml=new DOMDocument();
            if (!$xml->load($file,LIBXML_NONET)) throw new RuntimeException('A standard PBX dialplan template is unavailable.');
            $extension=$xml->documentElement;
            if ($extension->tagName!=='extension' || !str_contains($extension->getAttribute('context'),'${domain_name}')) continue;
            $stock[$extension->getAttribute('app_uuid').'|'.$extension->getAttribute('name')]=str_replace('${domain_name}',$source['domain_name'],$extension->getAttribute('context'));
        }
        $plans=$this->query('select * from v_dialplans where domain_uuid=:id and app_uuid is not null',['id'=>$source['domain_uuid']])->fetchAll(PDO::FETCH_ASSOC);
        $plans=array_filter($plans,fn($row)=>isset($stock[$row['app_uuid'].'|'.$row['dialplan_name']]) && $stock[$row['app_uuid'].'|'.$row['dialplan_name']]===$row['dialplan_context']);
        if(!$plans)throw new RuntimeException('Standard PBX dialplans are unavailable.');
        foreach($plans as $row){$old=$row['dialplan_uuid'];$row['dialplan_uuid']=uuid();$row['domain_uuid']=$domain;$row['dialplan_context']=str_replace($source['domain_name'],$name,$row['dialplan_context']??$name);$row['dialplan_xml']=str_replace([$source['domain_name'],$source['domain_uuid']],[$name,$domain],$row['dialplan_xml']??'');foreach(['insert_date','update_date','insert_user','update_user'] as $key)unset($row[$key]);$this->insert('v_dialplans',$row);
            foreach($this->query('select * from v_dialplan_details where dialplan_uuid=:id',['id'=>$old])->fetchAll(PDO::FETCH_ASSOC) as $detail){$detail['dialplan_detail_uuid']=uuid();$detail['dialplan_uuid']=$row['dialplan_uuid'];$detail['domain_uuid']=$domain;$detail['dialplan_detail_data']=str_replace([$source['domain_name'],$source['domain_uuid']],[$name,$domain],$detail['dialplan_detail_data']??'');foreach(['insert_date','update_date','insert_user','update_user'] as $key)unset($detail[$key]);$this->insert('v_dialplan_details',$detail);}
        }
    }
    private function domainSetting(string $domain,string $category,string $subcategory,string $type,string $value): void {
        $this->insert('v_domain_settings',['domain_setting_uuid'=>uuid(),'domain_uuid'=>$domain,'domain_setting_category'=>$category,'domain_setting_subcategory'=>$subcategory,'domain_setting_name'=>$type,'domain_setting_value'=>$value,'domain_setting_enabled'=>'true','domain_setting_order'=>100]);
    }
    protected function managedHostedProvisioning(): bool { return false; }
    protected function managedHostedNumbers(): array { return []; }

    public function provision(array $input, bool $deferCommit = false): string {
        if ($deferCommit && !$this->db->inTransaction()) throw new LogicException('A caller transaction is required.');
        if (!$deferCommit && $this->db->inTransaction()) throw new LogicException('Service provisioning requires its own transaction.');
        if(!$this->allowed('pbx_service_create'))throw new RuntimeException('Service creation permission is required.');
        $tenant=$this->assertTenant($input['tenant_uuid']??'',true);
        $managed=$this->managedHostedProvisioning();
        if(!$managed&&$this->query("select to_regclass('v_pbx_commerce_subscriptions')")->fetchColumn()
            &&$this->query('select 1 from v_pbx_commerce_subscriptions where tenant_uuid=:id',['id'=>$tenant['tenant_uuid']])->fetchColumn())
            throw new DomainException('Your hosted plan provisions its own PBX service.');
        $template=$this->template($input['template_uuid']??'');
        if($template['tenant_uuid']!==null&&$template['tenant_uuid']!==$tenant['tenant_uuid']&&!($this->reseller()&&($tenant['reseller_user_uuid']??null)===($_SESSION['user_uuid']??null)&&$template['tenant_uuid']===($this->tenant()['tenant_uuid']??null)))throw new RuntimeException('This template belongs to another tenant.');
        $name=$this->label($input['service_name']??'');$slug=$this->slug($input['slug']??'');$request=$this->id($input['request_uuid']??'');$c=$template['config'];
        foreach($c['trunks'] as $i=>&$g){foreach(['username','password'] as $key){$v=$input['credentials'][$i][$key]??'';if($v!=='')$g[$key]=$v;}if($g['register']&&($g['username']===''||$g['password']===''))$g['enabled']=false;}unset($g);$c=$this->config($c);
        $entitlements=(bool)$this->query("select 1 from information_schema.tables where table_schema=current_schema() and table_name='v_pbx_service_entitlements'")->fetchColumn();$package=null;$hosted=false;
        if($managed&&!$entitlements)throw new RuntimeException('PBX capacity settings are unavailable.');
        if($managed){$hosted=true;}
        elseif($entitlements){$policy=$this->query('select * from v_pbx_reseller_settings where singleton')->fetch(PDO::FETCH_ASSOC);$hosted=(bool)$policy['hosted'];$plan=$template['resource_plan_uuid']??($tenant['resource_plan_uuid']??$policy['default_plan_uuid']);
            if($hosted&&!$this->platform()){$approved=$tenant['resource_plan_uuid']??$policy['default_plan_uuid'];if(!$approved||($plan&&$plan!==$approved))throw new RuntimeException('Ask your administrator to assign a resource package before creating this hosted PBX.');$plan=$approved;}
            if($plan){$package=$this->query('select * from v_pbx_resource_plans where plan_uuid=:id and enabled',['id'=>$this->id($plan)])->fetch(PDO::FETCH_ASSOC);if(!$package)throw new RuntimeException('The template resource package is unavailable.');$c['extension_limit']=(int)$package['extension_limit'];$c['concurrent_calls']=(int)$package['concurrent_calls'];if($c['extension_count']>$c['extension_limit'])throw new RuntimeException('Initial extensions exceed this package.');}
            if($hosted&&$this->reseller()&&!$this->platform()){$ceiling=(new pbx_reseller($this->db))->ceiling();if($ceiling&&($c['extension_limit']>$ceiling['extension_limit']||$c['concurrent_calls']>$ceiling['concurrent_calls']))throw new RuntimeException('This PBX exceeds your operator-approved reseller allowance.');}
        }
        $domain=uuid();$service=uuid();$requestedRealm=pbx_sip_domain::validate($input['sip_domain']??'');$realm=$requestedRealm!==''?$requestedRealm:pbx_sip_domain::assigned($slug,$tenant['slug'],pbx_paths::host(),(string)config::load()->get('openweb.sip_domain_suffix',''));
        if (!$deferCommit) $this->db->beginTransaction();try {
            $this->query('select tenant_uuid from v_pbx_tenants where tenant_uuid=:id for update',['id'=>$tenant['tenant_uuid']]);
            if($entitlements&&$this->query('select 1 from v_pbx_service_entitlements e join v_pbx_services s using(domain_uuid) where s.tenant_uuid=:tenant and e.restore_hold limit 1',['tenant'=>$tenant['tenant_uuid']])->fetchColumn())throw new RuntimeException('A tenant restore is in progress. Create the PBX after it finishes.');
            $existing=$this->query('select service_uuid,tenant_uuid from v_pbx_services where request_uuid=:id',['id'=>$request])->fetch(PDO::FETCH_ASSOC);if($existing){if($existing['tenant_uuid']!==$tenant['tenant_uuid'])throw new RuntimeException('Invalid service request.');if (!$deferCommit) $this->db->commit();return $existing['service_uuid'];}
            if(!$this->query('select enabled from v_pbx_tenants where tenant_uuid=:id',['id'=>$tenant['tenant_uuid']])->fetchColumn())throw new RuntimeException('This tenant is suspended.');
            if($this->query('select count(*) from v_pbx_services where tenant_uuid=:id',['id'=>$tenant['tenant_uuid']])->fetchColumn()>=$tenant['service_limit'])throw new RuntimeException('This tenant has reached its PBX service limit.');
            // Lock the normalized name as well as the tenant: concurrent imports cannot share a realm.
            $this->query('select pg_advisory_xact_lock(hashtextextended(:realm,0))',['realm'=>$realm]);
            $aliasTable=$this->query("select to_regclass('v_pbx_sip_domains')")->fetchColumn();
            if($this->query('select 1 from v_domains where lower(domain_name)=:realm limit 1',['realm'=>$realm])->fetchColumn()||($aliasTable&&$this->query('select 1 from v_pbx_sip_domains where sip_domain=:realm limit 1',['realm'=>$realm])->fetchColumn()))throw new InvalidArgumentException('This phone domain is already used by another PBX. Choose a different domain.');
            $this->insert('v_domains',['domain_uuid'=>$domain,'domain_name'=>$realm,'domain_description'=>$tenant['tenant_name'].' / '.$name,'domain_enabled'=>'true']);$this->defaults($domain,$realm);
            $this->domainSetting($domain,'domain','time_zone','text',$c['timezone']);$this->domainSetting($domain,'limit','extensions','numeric',(string)$c['extension_limit']);
            if($entitlements)$this->insert('v_pbx_service_entitlements',['domain_uuid'=>$domain,'plan_uuid'=>$package['plan_uuid']??null,'extension_limit'=>$c['extension_limit'],'concurrent_calls'=>$c['concurrent_calls'],'billable'=>$hosted?'true':'false','updated_by'=>$_SESSION['user_uuid']]);
            foreach($c['settings'] as $s)if(!pbx_voicemail_policy::retiredSetting($s['category'],$s['subcategory']))$this->domainSetting($domain,$s['category'],$s['subcategory'],$s['type'],$s['value']);
            if($entitlements){$pid=uuid();$xml='<extension name="OpenWeb resource allowance" continue="true"><condition><action application="set" data="domain_uuid='.$domain.'"/><action application="lua" data="app.lua pbx_setup capacity"/></condition></extension>';$this->insert('v_dialplans',['dialplan_uuid'=>$pid,'domain_uuid'=>$domain,'dialplan_name'=>'OpenWeb resource allowance','dialplan_number'=>'','dialplan_context'=>$realm,'dialplan_order'=>'001','dialplan_continue'=>'true','dialplan_enabled'=>'true','dialplan_xml'=>$xml,'dialplan_description'=>'Package capacity applies once to each caller.']);}
            $modern=(!$deferCommit||$managed)&&(bool)$this->query("select 1 from information_schema.tables where table_schema=current_schema() and table_name='v_pbx_restore'")->fetchColumn();
            if($managed&&!$modern)throw new RuntimeException('Hosted call policy is unavailable.');
            if(!$modern){
            for($i=0;$i<$c['extension_count'];$i++){$number=(string)($c['extension_start']+$i);pbx_service_codes::assertAvailable($number);$this->insert('v_extensions',['extension_uuid'=>uuid(),'domain_uuid'=>$domain,'extension'=>$number,'password'=>bin2hex(random_bytes(16)),'accountcode'=>$realm,'user_context'=>$realm,'dial_domain'=>$realm,'effective_caller_id_name'=>$c['caller_id_name']?:$tenant['tenant_name'],'effective_caller_id_number'=>$number,'outbound_caller_id_name'=>$c['caller_id_name'],'outbound_caller_id_number'=>$c['caller_id_number'],'enabled'=>'true','directory_visible'=>'true','directory_exten_visible'=>'true','call_timeout'=>'30','max_registrations'=>'1','limit_max'=>'5','limit_destination'=>'!USER_BUSY','extension_type'=>'default','description'=>'Created from '.$template['template_name']]);
                $this->insert('v_voicemails',['voicemail_uuid'=>uuid(),'domain_uuid'=>$domain,'voicemail_id'=>$number,'voicemail_password'=>null,'voicemail_enabled'=>'true','voicemail_tutorial'=>'true','voicemail_file'=>'attach','voicemail_local_after_email'=>'true']);}
            $gateways=[];foreach($c['trunks'] as $g){$gid=uuid();$gateways[]=$gid;$this->insert('v_gateways',['gateway_uuid'=>$gid,'domain_uuid'=>$domain,'gateway'=>$g['name'].'-'.$slug,'proxy'=>$g['proxy'],'username'=>$g['username'],'password'=>$g['password'],'register_transport'=>$g['transport'],'register'=>$g['register']?'true':'false','enabled'=>$g['enabled']?'true':'false','context'=>'public','profile'=>'external','expire_seconds'=>'3600','retry_seconds'=>'30','description'=>'Created from '.$template['template_name']]);}
            foreach($c['rules'] as $i=>$r){$pid=uuid();$bridge='sofia/gateway/'.$gateways[$r['trunk']].'/'.$r['prefix'].'$1';$xml=new DOMDocument('1.0','UTF-8');$extension=$xml->appendChild($xml->createElement('extension'));$extension->setAttribute('name',$r['name']);$extension->setAttribute('continue','false');$condition=$extension->appendChild($xml->createElement('condition'));$condition->setAttribute('field','destination_number');$condition->setAttribute('expression',$r['pattern']);$action=$condition->appendChild($xml->createElement('action'));$action->setAttribute('application','bridge');$action->setAttribute('data',$bridge);
                $this->insert('v_dialplans',['dialplan_uuid'=>$pid,'domain_uuid'=>$domain,'dialplan_name'=>$r['name'],'dialplan_number'=>'','dialplan_context'=>$realm,'dialplan_order'=>(string)(1000+$i*10),'dialplan_continue'=>'false','dialplan_enabled'=>'true','dialplan_xml'=>$xml->saveXML($extension),'dialplan_description'=>'Template outbound rule']);
                foreach([['condition','destination_number',$r['pattern'],10],['action','bridge',$bridge,20]] as $detail)$this->insert('v_dialplan_details',['dialplan_detail_uuid'=>uuid(),'domain_uuid'=>$domain,'dialplan_uuid'=>$pid,'dialplan_detail_tag'=>$detail[0],'dialplan_detail_type'=>$detail[1],'dialplan_detail_data'=>$detail[2],'dialplan_detail_order'=>$detail[3],'dialplan_detail_group'=>0,'dialplan_detail_enabled'=>'true']);}
            }
            $this->insert('v_pbx_services',['service_uuid'=>$service,'tenant_uuid'=>$tenant['tenant_uuid'],'domain_uuid'=>$domain,'template_uuid'=>$template['template_uuid'],'template_name'=>$template['template_name'],'template_version'=>$template['version'],'service_name'=>$name,'request_uuid'=>$request,'created_by'=>$_SESSION['user_uuid']]);
            if($modern){$saved=$_SESSION;try{$_SESSION['domain_uuid']=$domain;$_SESSION['domain_name']=$realm;(new pbx_admin($this->db))->initializeTemplate($realm,$c,$managed?$this->managedHostedNumbers():[]);}finally{$_SESSION=$saved;}}
            if (!$deferCommit) $this->db->commit();
        }catch(Throwable $e){if(!$deferCommit && $this->db->inTransaction())$this->db->rollBack();throw $e;}
        if ($deferCommit) return $service;
        settings::clear_cache();$cache=new cache;$cache->delete(gethostname().':configuration:sofia.conf');
        try{event_socket::api('reloadxml');event_socket::api('sofia profile external rescan');}catch(Throwable $e){error_log('OpenWeb PBX: service provisioned; SIP rescan unavailable');}
        return $service;
    }
}
