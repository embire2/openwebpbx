<?php
/** A valid workspace is not necessarily a configured calling service. */
class pbx_service_not_configured extends RuntimeException {}
/** Simple administration of restored services. Every read/write stays in the active PBX. */
class pbx_admin {
    private PDO $db;
    private string $domain;
    private ?pbx_staff_access $scope=null;
    private array $appRevocations=[];
    private string $saveNotice='Saved.';
    public function saveNotice(): string {return $this->saveNotice;}
    public function __construct(?PDO $db=null,?pbx_staff_access $scope=null){$this->db=$db??database::new()->db;$this->domain=$_SESSION['domain_uuid'];if($scope){if($scope->domain!==$this->domain||$scope->actor!==($_SESSION['user_uuid']??'')||!$scope->active())throw new pbx_staff_denied('Staff access denied.');$this->scope=$scope;}elseif(!(new pbx_setup($this->db))->canManage()||!(new pbx_tenants($this->db))->canDomain($this->domain))throw new RuntimeException('Administrator access required.');}
    protected function engine(string $command): string {return (string)event_socket::api($command);}
    protected function providerDns(): pbx_provider_dns {return new pbx_provider_dns;}
    private function query(string $sql,array $params=[]): PDOStatement {$s=$this->db->prepare($sql);foreach($params as $k=>$v)$s->bindValue(':'.$k,$v,$v===null?PDO::PARAM_NULL:(is_bool($v)?PDO::PARAM_BOOL:(is_int($v)?PDO::PARAM_INT:PDO::PARAM_STR)));$s->execute();return $s;}
    private function insert(string $table,array $row): void {$keys=array_keys($row);$this->query('insert into '.$table.'('.implode(',',$keys).') values('.implode(',',array_map(fn($k)=>':'.$k,$keys)).')',$row);}
    private function text(array $input,string $key,int $max=120,string $default=''): string {$v=$input[$key]??$default;if(!is_string($v)||mb_strlen($v)>$max||preg_match('/[\x00-\x1f\x7f]/',$v))throw new InvalidArgumentException('Enter a valid '.str_replace('_',' ',$key).'.');return trim($v);}
    private function number(array $in,string $key): string {$v=$this->text($in,$key,32);if(!preg_match('/^\+?[0-9]{1,32}$/D',$v))throw new InvalidArgumentException('Enter a valid number.');return $v;}
    private function integer(array $in,string $key,int $min=1,int $max=86400,int $default=20): int {$v=$in[$key]??$default;if(is_array($v)||is_bool($v)||filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>$min,'max_range'=>$max]])===false)throw new InvalidArgumentException('Enter a valid '.str_replace('_',' ',$key).'.');return (int)$v;}
    public function restored(): bool {return (bool)$this->query('select 1 from v_pbx_restore where domain_uuid=:d',['d'=>$this->domain])->fetchColumn();}
    public function config(bool $lock=false): array {$r=$this->query('select config from v_pbx_restore where domain_uuid=:d'.($lock?' for update':''),['d'=>$this->domain])->fetchColumn();if(!$r)throw new pbx_service_not_configured('Open a configured PBX service, not the platform or tenant workspace.');return json_decode($r,true,512,JSON_THROW_ON_ERROR);}
    public function report(): array {$r=$this->query('select report from v_pbx_restore where domain_uuid=:d',['d'=>$this->domain])->fetchColumn();return $r?json_decode($r,true,512,JSON_THROW_ON_ERROR):[];}
    /** Only safe runtime states and credential presence are exposed in the readiness report. */
    public function trunkReadiness(bool $live=true): array {
        $config=$this->config();if($this->scope)$config=$this->scope->filtered($config);$gateways=[];
        foreach($this->query("select gateway_uuid,enabled,register,coalesce(nullif(auth_username,''),username,'')<>'' has_username,coalesce(password,'')<>'' has_password from v_gateways where domain_uuid=:d",['d'=>$this->domain])->fetchAll(PDO::FETCH_ASSOC) as $gateway)$gateways[$gateway['gateway_uuid']]=$gateway;
        $audioSupport=null;
        if($live){try{$audioSupport=pbx_trunk_readiness::g729Transcoding((string)$this->engine('show codecs as json'));}catch(Throwable){}}
        $trunks=[];$counts=['trunks'=>count($config['trunks']),'off'=>0,'missing_credentials'=>0,'missing_provider_ips'=>0,'missing_audio_support'=>0,'incoming_off'=>0,'incoming_total'=>count($config['inbound_rules']),'registered'=>0,'failed'=>0];
        foreach($config['trunks'] as $key=>$trunk){
            $key=(string)$key;
            $gateway=$gateways[$trunk['gateway_uuid']??'']??null;$runtime=[];
            if($live&&$gateway&&filter_var($gateway['enabled'],FILTER_VALIDATE_BOOLEAN)&&is_uuid($trunk['gateway_uuid'])){
                try{$response=(string)$this->engine('sofia xmlstatus gateway '.$trunk['gateway_uuid']);if(trim($response)==='Invalid Gateway!')$response=(string)$this->engine('sofia xmlstatus gateway '.strtoupper($trunk['gateway_uuid']));$runtime=pbx_trunk_readiness::gatewayState($response,$trunk['gateway_uuid']);}catch(Throwable){$runtime=['state'=>'unknown'];}
            }
            // Native enablement is authoritative if configuration and running records differ.
            $runtime['g729_transcoding']=$audioSupport;
            $trunk['enabled']=$gateway?filter_var($gateway['enabled'],FILTER_VALIDATE_BOOLEAN):false;
            $state=pbx_trunk_readiness::describe($trunk,$gateway,$runtime);$state['incoming_total']=0;$state['incoming_off']=0;$state['outbound_routes']=0;
            foreach($config['inbound_rules'] as $rule)if($rule['trunk_id']===$key){$state['incoming_total']++;if(empty($rule['enabled']))$state['incoming_off']++;}
            foreach($config['outbound_rules'] as $rule)foreach($rule['routes']??[] as $route)if($route['trunk_id']===$key)$state['outbound_routes']++;
            $trunks[$key]=$state;$counts['off']+=(int)!$state['enabled'];$counts['missing_credentials']+=(int)$state['missing_credentials'];$counts['missing_provider_ips']+=(int)$state['missing_provider_ips'];$counts['missing_audio_support']+=(int)$state['missing_audio_support'];$counts['registered']+=(int)($state['status']==='Registered');$counts['failed']+=(int)in_array($state['status'],['Connection failed','Not connected'],true);
        }
        foreach($config['inbound_rules'] as $rule)if(empty($rule['enabled']))$counts['incoming_off']++;
        return ['trunks'=>$trunks,'counts'=>$counts,'calls_verified'=>false];
    }
    /** Retain the existing provider-check API contract. */
    public function checkTrunkProvider(string $key): array {
        if($this->scope?!$this->scope->permits('providers',$key,null,true):!permission_exists('gateway_edit'))throw new RuntimeException('Provider administration permission is required.');
        $config=$this->config();$trunk=$config['trunks'][$key]??null;
        if(!$trunk||!is_uuid($trunk['gateway_uuid']??'')||!$this->query('select 1 from v_gateways where domain_uuid=:d and gateway_uuid=:id',['d'=>$this->domain,'id'=>$trunk['gateway_uuid']])->fetchColumn())throw new InvalidArgumentException('This trunk is not in your PBX.');
        $checkKey=$this->domain.':'.$key;$last=$_SESSION['pbx_provider_checks'][$checkKey]??0;
        if(time()-$last<15)throw new RuntimeException('Wait a few seconds before checking this provider again.');
        $_SESSION['pbx_provider_checks'][$checkKey]=time();
        return (new pbx_trunk_readiness)->checkProvider($trunk);
    }
    /** Authorize the saved trunk and its exact native identity on every read. */
    public function trunkDiagnostics(string $key,string $id,bool $manual=false): array {
        $access=$this->scope??new pbx_staff_access($this->db);
        $config=$access->config();
        if($this->scope)$access->requireNumber('providers',$key,$config,true);
        elseif(!$access->owner()||!permission_exists('gateway_edit'))throw new pbx_staff_denied('Provider access required.');
        $trunk=$config['trunks'][$key]??null;
        if(!is_uuid($id)||($trunk['gateway_uuid']??null)!==$id)throw new InvalidArgumentException('Trunk changed.');
        $gateway=$this->query("select gateway_uuid,enabled,register,coalesce(nullif(auth_username,''),username,'')<>'' has_username,
            coalesce(password,'')<>'' has_password from v_gateways where domain_uuid=:d and gateway_uuid=:id",
            ['d'=>$this->domain,'id'=>$id])->fetch(PDO::FETCH_ASSOC);
        if(!$gateway)throw new InvalidArgumentException('Trunk unavailable.');
        $trunk['enabled']=filter_var($gateway['enabled'],FILTER_VALIDATE_BOOLEAN);
        $now=time();
        $reads=array_filter($_SESSION['pbx_trunk_reads']??[],static fn($t)=>$t>$now-60);
        if(count($reads)>=60)throw new OverflowException();
        $reads[]=$now;
        $_SESSION['pbx_trunk_reads']=$reads;

        // Retain only the last manual network result for this saved endpoint, never the editor fields.
        $slot=$this->domain.':'.$id;
        $cache=array_filter($_SESSION['pbx_trunk_probes']??[],static fn($item)=>$item['at']>$now-90);
        $probe=null;
        if($trunk['enabled']&&empty($trunk['paused'])){
            $signature=hash('sha256',json_encode(array_intersect_key($trunk,array_flip([
                'host','transport','port','provider_port_auto','register_proxy','outbound_proxy'
            ])),JSON_THROW_ON_ERROR));
            if($manual){
                if(($cache[$slot]['at']??0)>$now-15)throw new OverflowException();
                try{$check=(new pbx_trunk_readiness)->checkProvider($trunk);}
                catch(InvalidArgumentException){
                    $check=['dns'=>'Invalid settings','connection'=>'Skipped','tone'=>'warning',
                        'message'=>'Save a valid provider server, port and transport before checking.'];
                }
                $cache[$slot]=['signature'=>$signature,'at'=>time(),'check'=>$check];
            }
            if(($cache[$slot]['signature']??null)===$signature)$probe=$cache[$slot];
        }else unset($cache[$slot]);
        $_SESSION['pbx_trunk_probes']=array_slice($cache,-20,null,true);
        $incident=pbx_provider_health_evidence::forGateway($this->db,$this->domain,$id);
        $deadline=microtime(true)+2;
        $read=fn(string $command)=>PHP_OS_FAMILY==='Windows'
            ?pbx_windows_health_stream::api($command,$deadline):$this->engine($command);
        return pbx_trunk_diagnostics::report($trunk,$gateway,$read,$incident,$probe);
    }
    public function providerAddress(): string {
        $port=$this->query("select x.sip_profile_setting_value from v_sip_profile_settings x join v_sip_profiles p using(sip_profile_uuid) where p.sip_profile_name='external' and p.sip_profile_enabled=true and x.sip_profile_setting_name='sip-port' and x.sip_profile_setting_enabled=true limit 1")->fetchColumn();
        return pbx_paths::address().(filter_var($port,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>65535]])!==false?':'.$port:' (ask your instance administrator for the provider port)');
    }
    public function initialize(string $realm,string $timezone='UTC'): void {
        if($this->scope)throw new pbx_staff_denied('This action is managed by the PBX owner.');
        if(!$this->db->inTransaction())throw new LogicException('Initialization requires a transaction.');
        if($this->query('select domain_name from v_domains where domain_uuid=:d for update',['d'=>$this->domain])->fetchColumn()!==$realm)throw new InvalidArgumentException('Choose the active PBX address.');
        if($this->restored())throw new InvalidArgumentException('This PBX is already configured.');
        if(!preg_match('/^[a-z0-9.-]+$/D',$realm)||!in_array($timezone,DateTimeZone::listIdentifiers(),true))throw new InvalidArgumentException('Choose a valid PBX address and timezone.');
        if($this->query('select 1 from v_extensions where domain_uuid=:d limit 1',['d'=>$this->domain])->fetchColumn())throw new InvalidArgumentException('This PBX already has users.');
        $media=pbx_paths::media().'/'.$this->domain;if(!is_dir($media)&&!mkdir($media,0700,true))throw new RuntimeException('Private media storage is unavailable.');
        $config=['realm'=>$realm,'timezone'=>$timezone,'origin'=>'OpenWeb PBX','users'=>new stdClass,'trunks'=>new stdClass];
        foreach(['queues','ring_groups','receptionists','departments','inbound_rules','outbound_rules','phones','contacts','specials','scripts'] as $key)$config[$key]=[];
        $this->query("insert into v_pbx_restore(domain_uuid,source_version,config,report) values(:d,:version,cast(:c as jsonb),'{}')",['d'=>$this->domain,'version'=>'OpenWeb PBX '.pbx_updates::version(),'c'=>json_encode($config,JSON_THROW_ON_ERROR)]);
        $this->newDialplan('','outbound',$config,'all');
        foreach (['121','*97'] as $code) $this->newDialplan($code,'voicemail_login',$config);
        $this->newDialplan('1026','talking_clock',$config);
    }
    /** New template services use the same validation and calling policy as Admin. */
    public function initializeTemplate(string $realm,array $template,array $managedDids=[]): void {
        if(!$this->db->inTransaction()||$this->scope)throw new LogicException('Template setup requires its new service transaction.');
        $rules=[];
        foreach($template['rules']??[]as$r){
            // The old template editor stores a capture expression. Convert its common
            // digit rules exactly; never turn an unfamiliar expression into an allow-all.
            $pattern=$r['pattern'];$before='';$inside='';$min=0;$max=0;
            if(preg_match('~^\^([+0-9]*)\(([+0-9]*)\[0-9\]\{([0-9]+)(?:,([0-9]+))?\}\)\$$~D',$pattern,$m)){$before=$m[1];$inside=$m[2];$min=(int)$m[3];$max=(int)($m[4]??$m[3]);}
            elseif(preg_match('~^\^([+0-9]*)\(([+0-9]*)\[0-9\]\+\)\$$~D',$pattern,$m)){$before=$m[1];$inside=$m[2];$min=1;$max=32-strlen($before.$inside);}
            else throw new InvalidArgumentException('This older outgoing rule needs a simple digit prefix and number length before creating a new PBX. Existing PBXs are unchanged.');
            $min+=strlen($before.$inside);$max+=strlen($before.$inside);if($min<2||$max>32||$min>$max)throw new InvalidArgumentException('Use phone-number lengths between 2 and 32.');
            $rules[]=['name'=>$r['name'],'prefix'=>$before.$inside,'lengths'=>implode(',',range($min,$max)),'strip'=>strlen($before),'prepend'=>$r['prefix'],'trunk'=>$r['trunk']];
        }
        $this->initialize($realm,$template['timezone']);$c=$this->config(true);
        for($i=0;$i<$template['extension_count'];$i++){$n=(string)($template['extension_start']+$i);$this->saveUser('new',['number'=>$n,'name'=>'Extension '.$n,'enabled'=>'1','voicemail_enabled'=>'1','timeout'=>30,'outbound_caller_id'=>$template['caller_id_number']??''],$c);}
        $trunks=[];
        foreach($template['trunks']as$g){$host=$g['proxy'];$port='';if(preg_match('/^([^:]+):([0-9]{1,5})$/D',$host,$m)){$host=$m[1];$port=$m[2];}elseif(preg_match('/^\[([^]]+)\](?::([0-9]{1,5}))?$/D',$host,$m)){$host=$m[1];$port=$m[2]??'';}$credentials=$g['username']!=='';$trunks[]=$this->saveTrunk('new',['name'=>$g['name'],'host'=>$host,'port'=>$port,'transport'=>$g['transport'],'authentication'=>$credentials?'password':'ip','username'=>$g['username'],'password'=>$g['password'],'register'=>$credentials&&$g['register'],'enabled'=>$g['enabled']?'1':''],$c);}
        if($managedDids){
            if(count($managedDids)>2||!isset($trunks[0],$c['users'][(string)$template['extension_start']]))
                throw new LogicException('A hosted PBX requires a Porta trunk and a destination extension.');
            $c['country_calling_code']='27';
            foreach($managedDids as $did){
                $forms=array_values(array_diff(pbx_did_routes::numberForms($did,$c),[$did]));
                $id=$this->saveIncoming('new',[
                    'trunk_id'=>$trunks[0],'number'=>$did,'office'=>'Extension:'.$template['extension_start'],
                    'enabled'=>true,'use_outside'=>false,
                ],$c,$forms,true);
                [$index]=$this->row($c['inbound_rules'],$id,'rule_id');
                $c['inbound_rules'][$index]['hours']=['type'=>'AllHours','periods'=>[]];
            }
            $c['trunks'][$trunks[0]]['main_number']=$managedDids[0];
            $c['trunks'][$trunks[0]]['dids']=implode(',',$managedDids);
            foreach(['+'=>'8-16','00'=>'9-17'] as $prefix=>$lengths){
                $this->saveOutbound('new',['name'=>'International tariff check '.(string)$prefix,
                    'prefix'=>(string)$prefix,'lengths'=>$lengths,'routes'=>[['trunk_id'=>$trunks[0]]]],$c);
            }
            foreach(['0'=>10,'27'=>11,'+27'=>12,'0027'=>13] as $prefix=>$length){
                $this->saveOutbound('new',['name'=>'South Africa '.(string)$prefix,'prefix'=>(string)$prefix,
                    'lengths'=>(string)$length,'routes'=>[['trunk_id'=>$trunks[0]]]],$c);
            }
        }
        foreach($rules as$r)$this->saveOutbound('new',['name'=>$r['name'],'prefix'=>$r['prefix'],'lengths'=>$r['lengths'],'routes'=>[['trunk_id'=>$trunks[$r['trunk']],'strip'=>$r['strip'],'prepend'=>$r['prepend']]]],$c);
        $this->saveConfig($c);
    }
    public function services(): array {return $this->query('select s.domain_uuid,s.service_name,t.tenant_name from v_pbx_services s join v_pbx_tenants t on t.tenant_uuid=s.tenant_uuid join v_domains sd on sd.domain_uuid=s.domain_uuid where t.owner_user_uuid=:u and t.enabled and sd.domain_enabled order by s.created_at',['u'=>$_SESSION['user_uuid']])->fetchAll(PDO::FETCH_ASSOC);}
    public static function openPreferred(): void {
        $setup=new pbx_setup;if(!$setup->canManage())return;$db=database::new()->db;
        $s=$db->prepare('select domain_name from v_domains where domain_uuid=:d');$s->execute(['d'=>$_SESSION['domain_uuid']]);if($s->fetchColumn()!==pbx_paths::host())return;
        $s=$db->prepare('select s.domain_uuid from v_pbx_services s join v_pbx_tenants t on t.tenant_uuid=s.tenant_uuid join v_pbx_restore r on r.domain_uuid=s.domain_uuid join v_domains sd on sd.domain_uuid=s.domain_uuid where t.owner_user_uuid=:u and t.enabled and sd.domain_enabled order by r.restored_at desc limit 1');$s->execute(['u'=>$_SESSION['user_uuid']]);$d=$s->fetchColumn();if($d)$setup->switchDomain($d);
    }
    private function saveConfig(array $config): void {$this->query('update v_pbx_restore set config=cast(:c as jsonb) where domain_uuid=:d',['c'=>json_encode($config,JSON_THROW_ON_ERROR),'d'=>$this->domain]);}
    protected function changed(?string $trunk=null,?string $queue=null): void {
        settings::clear_cache();$cache=new cache;$realm=$_SESSION['domain_name'];$cache->delete('dialplan:'.$realm);$cache->delete('dialplan:ingress@'.$realm);$cache->delete(gethostname().':configuration:sofia.conf');$cache->delete(gethostname().':configuration:callcenter.conf');$cache->delete('configuration:callcenter.conf');
        $cache->delete('dialplan:openweb-incoming:'.gethostname());
        $refreshTrunk=$trunk&&is_uuid($trunk);if($refreshTrunk){$cache->delete('configuration:acl.conf');$cache->delete(gethostname().':configuration:acl.conf');}
        foreach($this->config()['users'] as $number=>$u){$cache->delete('directory:'.$u['auth_id'].'@'.$realm);$cache->delete('directory:'.$number.'@'.$realm);}
        try{$this->engine('reloadxml');if($refreshTrunk){$this->engine('reloadacl');$this->engine('sofia profile external killgw '.$trunk);$this->engine('sofia profile external rescan');}if($queue&&preg_match('/^[0-9]{2,10}$/D',$queue))$this->engine('callcenter_config queue unload '.$queue.'@'.$realm);}catch(Throwable){error_log('OpenWeb PBX: call settings saved; reload unavailable');}
    }
    private function row(array $rows,string $key,string $field='number'): array {foreach($rows as $i=>$r)if((string)$r[$field]===$key)return [$i,$r];throw new InvalidArgumentException('This item is not in your PBX.');}
    public function destinations(array $config): array {
        $out=['None:'=>'End Call'];foreach($config['users'] as $n=>$u){$out['Extension:'.$n]=$n.' · '.$u['name'];if($u['voicemail_enabled'])$out['VoiceMail:'.$n]=$n.' · '.$u['name'].' · Voicemail';}
        foreach(['queues'=>'Queue','ring_groups'=>'RingGroup','receptionists'=>'IVR','scripts'=>'RoutePoint'] as $key=>$kind)foreach($config[$key] as $r)$out[$kind.':'.$r['number']]=$r['number'].' · '.$r['name'];$out['External:']='External Number';return $out;
    }
    private function destination(array $in,string $key,array $config,array $fallback=['type'=>'None','number'=>'','external'=>'']): array {
        if(!isset($in[$key]))return $fallback;$value=$this->text($in,$key,50);$choices=$this->destinations($config);if(!isset($choices[$value]))throw new InvalidArgumentException('Choose a call destination.');[$type,$number]=explode(':',$value,2);$external='';if($type==='External')$external=$this->number($in,$key.'_external');return ['type'=>$type,'number'=>$number,'external'=>$external];
    }
    public function routingDestinations(): array {
        $config=$this->config();
        return $this->destinations($this->scope?$this->scope->filtered($config):$config);
    }
    /** Update only the requested extension feature, keeping the full user form and its side effects separate. */
    public function extensionSettings(string $section,string $number,array $in,bool $write): array {
        if(!preg_match('/^[0-9]{2,10}$/D',$number))throw new InvalidArgumentException('Choose an extension in this PBX.');
        $fields=match($section){
            'forwarding'=>['profile','timeout','ring_mobile','auto_status','internal_after_hours','routes'],
            'voicemail'=>['enabled','email_mode','greeting_id'],
            'recording'=>['mode'],
            'minutes'=>['national_minutes','international_minutes','combined_minutes'],
            'office-routing'=>['enabled','in_office','out_of_office'],
            default=>throw new InvalidArgumentException('Choose an extension setting.'),
        };
        if ($section==='minutes' && $this->scope && !$this->scope->owner())
            throw new pbx_staff_denied('Only a PBX administrator can manage calling minutes.');
        $allowed=$write?$fields:($section==='forwarding'?['profile']:[]);
        if(array_diff(array_keys($in),$allowed)||($write&&!array_diff(array_keys($in),['profile'])))
            throw new InvalidArgumentException('Choose fields for this extension setting.');
        if($write)$this->db->beginTransaction();
        try{
            $config=$this->config($write);
            if(!isset($config['users'][$number]))throw new OutOfBoundsException('This extension is unavailable.');
            if($write)$this->scope?->validateEdit('user',$number,[],$config);
            elseif($this->scope)$this->scope->requireNumber('users',$number,$config,true);
            $user=&$config['users'][$number];
            $result=match($section){
                'forwarding'=>$this->extensionForwarding($user,$config,$number,$in,$write),
                'voicemail'=>$this->extensionVoicemail($user,$number,$in),
                'recording'=>$this->extensionRecording($user,$in),
                'minutes'=>$this->extensionMinutes($user,$config,$in),
                'office-routing'=>$this->extensionOfficeRouting($user,$config,$number,$in),
            };
            if($write){
                $this->scope?->audit('extension_'.$section,$number);
                $this->saveConfig($config);
                $this->db->commit();
            }
        }catch(Throwable $e){
            if($write&&$this->db->inTransaction())$this->db->rollBack();
            throw $e;
        }
        // Minutes are read on every provider admission. A cap-only change
        // does not need a SIP directory refresh or a dialplan reload.
        if($write && $section!=='minutes')$this->changed();
        return ['number'=>$number]+$result;
    }
    private function extensionBoolean(array $in,string $field): bool {
        if(!is_bool($in[$field]))throw new InvalidArgumentException('Send true or false for '.$field.'.');
        return $in[$field];
    }
    private function extensionDestination(mixed $route,array $config,string $number): array {
        if(!is_array($route)||array_diff(array_keys($route),['type','number','external'])||!isset($route['type']))
            throw new InvalidArgumentException('Choose a call destination.');
        $type=$this->text($route,'type',24);$target=$this->text($route,'number',32);$external=$this->text($route,'external',32);
        if(($type==='Extension'&&$target===$number)||($type!=='External'&&$external!==''))
            throw new InvalidArgumentException('Choose another call destination.');
        if($this->scope&&$target!==''&&!$this->scope->visible($target,$config))
            throw new pbx_staff_denied('Choose a visible call destination.');
        return $this->destination(['route'=>$type.':'.$target,'route_external'=>$external],'route',$config);
    }
    private function extensionForwarding(array &$user,array $config,string $number,array $in,bool $write): array {
        $active=(string)($user['profile']??'Available');
        $profile=$this->text($in,'profile',40,$active);
        if(!isset($user['profiles'][$profile]))throw new InvalidArgumentException('Choose a saved forwarding status.');
        $rules=&$user['profiles'][$profile];
        $away=!empty($rules['away']);
        $kind=$away?'away':'available';
        $reasons=$away?['Internal','External']:['NoAnswer','Busy','NotRegistered'];
        $exception=$away?'outside':'internal';
        if($write){
            if(array_key_exists('timeout',$in)){
                if($away||$in['timeout']===null)throw new InvalidArgumentException('Choose a ring time for a status that rings.');
                $rules['timeout']=$this->integer($in,'timeout',1,600);
                if($profile===$active)$this->query('update v_extensions set call_timeout=:t where domain_uuid=:d and extension_uuid=:id',['t'=>$rules['timeout'],'d'=>$this->domain,'id'=>$user['extension_uuid']]);
            }
            if(array_key_exists('ring_mobile',$in))$rules['ring_mobile']=$this->extensionBoolean($in,'ring_mobile');
            if(array_key_exists('internal_after_hours',$in))$user['internal_after_hours']=$this->extensionBoolean($in,'internal_after_hours');
            if(array_key_exists('auto_status',$in)){
                $auto=$this->extensionBoolean($in,'auto_status');
                $user['auto_status']=(string)(((int)($user['auto_status']??0)&~1)|($auto?1:0));
            }
            if(array_key_exists('routes',$in)){
                if(!is_array($in['routes'])||!$in['routes']||array_diff(array_keys($in['routes']),$reasons))
                    throw new InvalidArgumentException('Choose forwarding reasons for this status.');
                $end=['type'=>'None','number'=>'','external'=>''];
                foreach($in['routes'] as $reason=>$change){
                    if(!is_array($change)||!$change||array_diff(array_keys($change),['all',$exception]))
                        throw new InvalidArgumentException('Choose an all-calls destination or a supported exception.');
                    $rule=$rules[$kind][$reason]??['all'=>$end,$exception=>$end,$exception.'_inactive'=>true];
                    if(array_key_exists('all',$change))$rule['all']=$this->extensionDestination($change['all'],$config,$number);
                    if(array_key_exists($exception,$change)){
                        $rule[$exception.'_inactive']=$change[$exception]===null;
                        if($change[$exception]!==null)$rule[$exception]=$this->extensionDestination($change[$exception],$config,$number);
                    }
                    $rules[$kind][$reason]=$rule;
                }
            }
        }
        $routes=[];
        foreach($reasons as $reason){
            $rule=$rules[$kind][$reason]??[];
            $routes[$reason]=['all'=>$rule['all']??['type'=>'None','number'=>'','external'=>''],
                $exception=>!empty($rule[$exception.'_inactive'])?null:($rule[$exception]??null)];
        }
        return ['active_profile'=>$active,'profile'=>$profile,'profiles'=>array_keys($user['profiles']),
            'route_kind'=>$kind,'routes'=>$routes,'timeout'=>(int)($rules['timeout']??20),'ring_mobile'=>!empty($rules['ring_mobile']),
            'internal_after_hours'=>($user['internal_after_hours']??false)===true,'auto_status'=>((int)($user['auto_status']??0)&1)===1];
    }
    private function extensionVoicemail(array &$user,string $number,array $in): array {
        $where=['d'=>$this->domain,'id'=>$user['voicemail_uuid']??null];
        $mailbox=$this->query('select voicemail_mail_to,greeting_id from v_voicemails where domain_uuid=:d and voicemail_uuid=:id'.($in?' for update':''),$where)->fetch(PDO::FETCH_ASSOC);
        if(!$mailbox)throw new OutOfBoundsException('This extension has no voicemail mailbox.');
        $greetings=$this->query('select greeting_id,greeting_name from v_voicemail_greetings where domain_uuid=:d and voicemail_id=:n order by greeting_id',['d'=>$this->domain,'n'=>$number])->fetchAll(PDO::FETCH_ASSOC);
        $mode=$user['voicemail_email']??'None';$recipient=(string)$mailbox['voicemail_mail_to'];
        $enabled=($user['voicemail_enabled']??false)===true;$greeting=(string)$mailbox['greeting_id'];
        if(array_key_exists('enabled',$in)){
            $enabled=$user['voicemail_enabled']=$this->extensionBoolean($in,'enabled');
            $this->query('update v_voicemails set voicemail_enabled=:on where domain_uuid=:d and voicemail_uuid=:id',['on'=>$enabled]+$where);
        }
        if(array_key_exists('email_mode',$in)){
            $mode=$this->text($in,'email_mode',24);
            if(!in_array($mode,['None','Notification','Attachment','AttachmentAndDelete'],true))
                throw new InvalidArgumentException('Choose a voicemail email option.');
            $recipient=$mode==='None'?'':($recipient?:($user['email']??''));
            if($mode!=='None'&&!filter_var($recipient,FILTER_VALIDATE_EMAIL))
                throw new InvalidArgumentException('Give this extension a valid email address first.');
            $this->query('update v_voicemails set voicemail_mail_to=:mail,voicemail_file=:file,voicemail_local_after_email=:keep where domain_uuid=:d and voicemail_uuid=:id',
                ['mail'=>$recipient,'file'=>in_array($mode,['Attachment','AttachmentAndDelete'],true)?'attach':'link','keep'=>$mode!=='AttachmentAndDelete']+$where);
            $user['voicemail_email']=$mode;
        }
        if(array_key_exists('greeting_id',$in)){
            if(!is_string($in['greeting_id']))throw new InvalidArgumentException('Choose a greeting ID or an empty string for the default.');
            $greeting=$this->text($in,'greeting_id',10);
            if($greeting!==''&&!in_array($greeting,array_map('strval',array_column($greetings,'greeting_id')),true))
                throw new InvalidArgumentException('Choose a greeting for this extension.');
            $this->query('update v_voicemails set greeting_id=:g where domain_uuid=:d and voicemail_uuid=:id',['g'=>$greeting===''?null:$greeting]+$where);
            $user['greeting_id']=$greeting;
        }
        return ['enabled'=>$enabled,'email_mode'=>$mode,'email_address'=>$recipient,'greeting_id'=>$greeting,'greetings'=>$greetings];
    }
    private function extensionMinutes(array &$user,array $config,array $in): array {
        if ($in) pbx_user_minutes::configure($this->db,$user,$in,true);
        return pbx_user_minutes::status($this->db,$this->domain,$user,$config['timezone']??'UTC');
    }
    private function extensionRecording(array &$user,array $in): array {
        if($in){
            $mode=$this->text($in,'mode',12);
            if(!in_array($mode,['off','external','all'],true))throw new InvalidArgumentException('Choose off, external or all for call recording.');
            $user['record_calls']=$mode!=='off';$user['record_external_only']=$mode==='external';
        }
        return ['mode'=>empty($user['record_calls'])?'off':(!empty($user['record_external_only'])?'external':'all')];
    }
    private function extensionOfficeRouting(array &$user,array $config,string $number,array $in): array {
        $department=pbx_schedule::department($config,$number);
        $routing=$user['office_routing']??[];
        if($in){
            if(array_key_exists('enabled',$in))$routing['enabled']=$this->extensionBoolean($in,'enabled');
            if(!empty($routing['enabled'])&&!$department)throw new InvalidArgumentException('Choose the user’s company group before using its hours.');
            foreach(['in_office'=>'office','out_of_office'=>'outside'] as $field=>$slot){
                if(!array_key_exists($field,$in))continue;
                $routing[$slot]=$in[$field]===null?['type'=>'ProceedWithNoExceptions','number'=>'','external'=>'']:$this->extensionDestination($in[$field],$config,$number);
            }
            $user['office_routing']=$routing;
        }
        return ['enabled'=>($routing['enabled']??false)===true,'department'=>$department? (string)$department['number']:null,
            'in_office'=>pbx_schedule::route($routing['office']??null),'out_of_office'=>pbx_schedule::route($routing['outside']??null)];
    }
    private function selectedUsers(array $in,string $key,array $config): array {$rows=$in[$key]??[];if(!is_array($rows)||count($rows)>1000)throw new InvalidArgumentException('Choose users from this PBX.');$out=[];foreach($rows as $n){if(!is_string($n)||!isset($config['users'][$n]))throw new InvalidArgumentException('Choose users from this PBX.');$out[$n]=['number'=>$n,'status'=>'LoggedIn','skill'=>'0'];}return array_values($out);}
    public function primarySummary(?string $trunk=null): ?array {
        if($this->scope||$this->domain!==($_SESSION['domain_uuid']??null))return null;
        $pool=new pbx_porta_primary($this->db);
        $primary=$pool->primary();
        if(!$primary){
            if($trunk!==null||$pool->managed()||!$this->query("select 1 from v_gateways where domain_uuid=:d and enabled and register
                and split_part(lower(proxy),':',1)=:host",['d'=>$this->domain,'host'=>pbx_porta_primary::HOST])->fetchColumn())return null;
            return $pool->status()+['numbers'=>[],'allocated_numbers'=>[]];
        }
        if($this->domain!==$primary['domain_uuid']||($trunk!==null&&$trunk!==$primary['trunk_id']))return null;
        return $pool->status($this->domain)+['numbers'=>$pool->choices(),
            'allocated_numbers'=>$this->query("select did from v_pbx_porta_numbers where state='assigned' and gateway_uuid=:g order by did",
                ['g'=>$primary['gateway_uuid']])->fetchAll(PDO::FETCH_COLUMN)];
    }

    public function assignPrimary(array $in): array {
        if($this->scope||$this->domain!==($_SESSION['domain_uuid']??null))throw new DomainException('PBX administrator access required.');
        if(array_diff(array_keys($in),['extension','preferred_did','request_uuid'])||
            !is_uuid($this->text($in,'request_uuid',36)))throw new InvalidArgumentException('Use a unique request UUID and a destination extension.');
        $this->db->beginTransaction();
        try{
            $config=$this->config(true);
            $result=$this->routePrimary($config,$this->text($in,'extension',10),$in);
            if(!$result['replayed'])$this->saveConfig($config);
            $this->db->commit();
        }catch(Throwable $e){$this->db->rollBack();throw $e;}
        if(!$result['replayed'])$this->changed();
        return $result;
    }

    private function routePrimary(array &$config,string $extension,array $in,bool $replayOnly=false): array {
        $stock=new pbx_porta_primary($this->db);
        $p=$stock->primary();
        if($this->scope||!$p||$this->domain!==$p['domain_uuid']||$this->domain!==($_SESSION['domain_uuid']??null))
            throw new DomainException('Use the PBX that owns Porta Primary.');
        if(!preg_match('/^[0-9]{2,10}$/D',$extension)||empty($config['users'][$extension]['enabled']))
            throw new InvalidArgumentException('Select an active extension on this PBX.');
        $preferred=isset($in['preferred_did'])?pbx_porta_primary::normalize($this->text($in,'preferred_did',20)):null;
        $request=$this->text($in,'request_uuid',36);
        if(!is_uuid($request))throw new InvalidArgumentException('Use a unique request UUID.');
        $this->query("select pg_advisory_xact_lock(hashtext('openweb-incoming-number'))");
        $existing=$this->query('select did,rule_uuid,target_domain from v_pbx_porta_numbers where request_uuid=:r',['r'=>$request])->fetch(PDO::FETCH_ASSOC);
        if($existing){
            foreach($config['inbound_rules'] as $r)
                if($this->domain===$existing['target_domain']&&$r['rule_id']===$existing['rule_uuid']&&$r['enabled']&&
                   (!$preferred||$preferred===$existing['did'])&&$r['office']['type']==='Extension'&&(string)$r['office']['number']===$extension)
                    return ['did'=>$existing['did'],'rule_uuid'=>$r['rule_id'],'extension'=>$extension,'replayed'=>true];
            throw new DomainException('This request has already been used. Review the current destination.');
        }
        if($replayOnly)throw new DomainException('Review the current DID assignment.');
        if(count($config['inbound_rules'])>=500)throw new DomainException('This PBX has reached its incoming-number limit.');
        [$did]=$stock->select(1,$preferred);
        $rule=uuid();
        $this->query("update v_pbx_porta_numbers set request_uuid=:r,state='assigned',target_domain=:d,rule_uuid=:i where did=:n",
            ['r'=>$request,'d'=>$this->domain,'i'=>$rule,'n'=>$did]);
        $key=$p['trunk_id'];
        $this->saveIncoming('new',['trunk_id'=>$key,'number'=>$did,'office'=>'Extension:'.$extension,'enabled'=>true],
            $config,['0'.substr($did,3),'00'.substr($did,1)],false,$rule);
        $t=&$config['trunks'][$key];
        $t['dids']=trim(($t['dids']??'').','.$did,',');
        return ['did'=>$did,'rule_uuid'=>$rule,'extension'=>$extension,'replayed'=>false];
    }

    public function requireWizardAdmin(): void {
        if($this->scope||empty($_SESSION['authorized'])||$this->domain!==($_SESSION['domain_uuid']??null))
            throw new DomainException('PBX administrator access required.');
    }

    /** Serialize retries with all user edits, including automatic number selection. */
    public function createWizardUser(array $in): array {
        $this->requireWizardAdmin();
        $in=pbx_user_wizard::validated($in);
        $request=$in['request_uuid'];
        $fingerprint=hash('sha256',json_encode($in,JSON_THROW_ON_ERROR));
        $this->saveNotice='Saved.';
        $this->db->beginTransaction();
        try{
            $config=$this->config(true);
            foreach($config['users'] as $key=>$user){
                if(($user['setup_request_uuid']??null)!==$request)continue;
                if(($user['setup_request_hash']??null)!==$fingerprint||empty($user['enabled']))
                    throw new DomainException('This request has already been used. Review the existing user.');
                $number=(string)$key;
                $did=$user['setup_did']??null;
                if($did!==null){
                    // Only replay if the original assignment still rings this extension.
                    $existing=$this->routePrimary($config,$number,$in,true);
                    if(!$existing['replayed']||$existing['did']!==$did)
                        throw new DomainException('Review the current DID assignment.');
                }
                $this->db->commit();
                return ['request_uuid'=>$request,'number'=>$number,'extension_uuid'=>$user['extension_uuid'],
                    'did'=>$did,'replayed'=>true,'notice'=>'Already saved. Check Phone Provisioning for delivery status.'];
            }
            $number=$this->saveUser('new',$in+['enabled'=>true],$config);
            $did=null;
            if($in['did_mode']!=='none'){
                $assignment=$this->routePrimary($config,$number,$in);
                if($assignment['replayed'])throw new DomainException('This assignment request has already been used.');
                $did=$assignment['did'];
            }
            $config['users'][$number]+=['setup_request_uuid'=>$request,'setup_request_hash'=>$fingerprint,'setup_did'=>$did];
            $this->saveConfig($config);
            $this->db->commit();
        }catch(Throwable $e){
            if($this->db->inTransaction())$this->db->rollBack();
            throw $e;
        }
        $this->changed();
        $this->afterUserSave($number,$in['send_welcome']);
        return ['request_uuid'=>$request,'number'=>$number,'extension_uuid'=>$config['users'][$number]['extension_uuid'],
            'did'=>$did,'replayed'=>false,'notice'=>$this->saveNotice];
    }

    private function afterUserSave(string $number,bool $welcome): void {
        try{$this->engine('lua app/pbx_setup/mobile_state.lua '.$this->domain.' '.$number);}
        catch(Throwable){error_log('OpenWeb PBX: user saved; queue status refresh will retry.');}
        if(!$welcome)return;
        try{
            (new pbx_mobile_welcome($this->db))->queue($number);
            $this->saveNotice.=' Welcome message queued; inbox delivery is not yet confirmed.';
        }catch(Throwable){
            $this->saveNotice.=' The user was saved, but the welcome message could not be queued. Open Phone Provisioning to retry.';
        }
    }

    public function save(string $type,string $key,array $in): string {
        $this->appRevocations=[];$this->saveNotice='Saved.';$this->db->beginTransaction();try{$c=$this->config(true);$this->scope?->validateEdit($type,$key,$in,$c);$result=match($type){'user'=>$this->saveUser($key,$in,$c),'trunk'=>$this->saveTrunk($key,$in,$c),'department'=>$this->saveDepartment($key,$in,$c),'hours'=>$this->saveHours($key,$in,$c),'queue','ring_group','receptionist'=>$this->saveHandling($type,$key,$in,$c),'outbound'=>$this->saveOutbound($key,$in,$c),'incoming'=>$this->saveIncoming($key,$in,$c),'script'=>$this->saveScript($key,$in,$c),default=>throw new InvalidArgumentException('Choose an admin page.')};if($type==='user'&&(array_key_exists('assign_087',$in)||array_key_exists('preferred_did',$in))){
            if($key!=='new'||($in['assign_087']??null)!==true||empty($_SESSION['authorized']))
                throw new InvalidArgumentException('Request an 087 number when creating an extension.');
            $assignment=$this->routePrimary($c,$result,$in);
            if($assignment['replayed'])throw new DomainException('An extension already used that assignment request.');
            $this->saveNotice=$assignment['did'].' now rings extension '.$result.'.';
        }
        if($this->scope&&$type==='trunk'&&$key==='new')pbx_departments::assign($c,$result,(string)$in['department']);$this->scope?->audit('save_'.$type,$result);$this->saveConfig($c);$this->db->commit();}catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}$this->changed($type==='trunk'?$this->config()['trunks'][$result]['gateway_uuid']:null,$type==='queue'?$result:null);
        if($type==='user')$this->afterUserSave($result,$key==='new'&&!empty($in['send_welcome'])&&($c['users'][$result]['email']??'')!=='');
        if($this->appRevocations&&!(new pbx_mobile($this->db))->revokeFutureConnections($this->appRevocations))$this->saveNotice.=' App password saved; connection cleanup is pending.';
        return $result;
    }
    /** Canonical DID wizard: one transaction for its route, generated native rows and callback choice. */
    public function saveDid(string $key,array $in): string {
        if($this->scope||$this->domain!==($_SESSION['domain_uuid']??null))throw new RuntimeException('PBX owner access is required to change incoming numbers.');
        new pbx_trunk_routes($this->db);
        $revision=$this->text($in,'revision',64);if(!preg_match('/^[a-f0-9]{64}$/D',$revision))throw new InvalidArgumentException('Refresh this number before saving.');
        foreach(['enabled']as$flag)if(isset($in[$flag])&&$in[$flag]!=='1')throw new InvalidArgumentException('Choose a valid incoming-number setting.');
        if(array_key_exists('record_all_calls',$in)&&!in_array($in['record_all_calls'],['0','1',false,true],true))throw new InvalidArgumentException('Choose whether to record calls to this number.');
        if(!in_array(PHP_OS_FAMILY,['Linux','Windows'],true)&&in_array($in['record_all_calls']??false,['1',true],true))throw new InvalidArgumentException('VC Recordings requires a supported PBX server.');
        $this->db->beginTransaction();try {
            $c=$this->config(true);$old=null;$callback=null;
            if($key!=='new'){if(!is_uuid($key))throw new InvalidArgumentException('Choose a number from this PBX.');[, $old]=$this->row($c['inbound_rules'],$key,'rule_id');}
            $callback=$old?($this->query('select service_uuid,incoming_rule_uuid,name,enabled,prompt_state,prompt_version,prompt_sha256,route_owner,updated_at from v_pbx_cmb_services where domain_uuid=:d and incoming_rule_uuid=:r for update',['d'=>$this->domain,'r'=>$key])->fetch(PDO::FETCH_ASSOC)?:null):null;
            if(!hash_equals(pbx_did_routes::revision($c,$old,$callback),$revision))throw new pbx_did_revision_conflict('This number changed while you were editing. Refresh and try again.');
            $country=$this->text($in,'number_country',8);if(!in_array($country,['','27','exact'],true))throw new InvalidArgumentException('Choose a supported number format.');
            if($country==='27')$c['country_calling_code']='27';elseif($country==='exact')unset($c['country_calling_code']);
            $trunk=$this->text($in,'trunk_id',40,$old['trunk_id']??'');if(!isset($c['trunks'][$trunk]))throw new InvalidArgumentException('Choose a provider from this PBX.');
            $gateway=$this->query('select enabled from v_gateways where domain_uuid=:d and gateway_uuid=:g for update',['d'=>$this->domain,'g'=>$c['trunks'][$trunk]['gateway_uuid']??null])->fetch(PDO::FETCH_ASSOC);
            if(!$gateway)throw new InvalidArgumentException('Choose a provider from this PBX.');
            if(isset($in['enabled'])&&!filter_var($gateway['enabled'],FILTER_VALIDATE_BOOLEAN))throw new InvalidArgumentException('Connect this provider before accepting calls, or save the number switched off.');
            $fallback=$old&&($old['condition']??'')==='ForwardAll';
            $number=$fallback?(string)$old['number']:pbx_did_routes::number($this->text($in,'number',60));
            if((!empty($old['porta_primary'])||pbx_commerce::managedDomain($this->db,$this->domain))
                &&(!$old||$fallback||$number!==$old['number']||$trunk!==$old['trunk_id']||$country==='exact'))
                throw new DomainException('Edit the destination of an assigned number. Your hosted plan manages its number and provider.');
            // A disabled number keeps its ownership; it must not silently fall through to a main-number route.
            foreach($c['inbound_rules']as$r)if($r['rule_id']!==$key&&($r['condition']??'')==='BasedOnDID'){
                foreach(pbx_v20_restore::incomingRuleNumbers($r)as$savedNumber)foreach(pbx_did_routes::numberForms($savedNumber,$c)as$pattern)foreach(pbx_did_routes::numberForms($number,$c)as$form){$a=ltrim($form,'+');$b=ltrim($pattern,'*+');
                if(!$fallback&&($a===$b||(str_starts_with($pattern,'*')&&str_ends_with($a,$b))))throw new InvalidArgumentException('This number already has a route. Edit that number instead of adding another.');}
            }
            $name=$this->text($in,'name',100,$old['name']??$number);if($name==='')$name=$number?:'Other provider numbers';
            $target=$this->text($in,'destination',50);$setupCallback=$target==='CallMeBack:setup';
            if($setupCallback&&($callback||$fallback))throw new InvalidArgumentException('Choose the existing Call Me Back service for this individual number.');
            $selectedCallback=!$setupCallback&&str_starts_with($target,'CallMeBack:')?substr($target,11):null;$keepNormal=$selectedCallback!==null||$setupCallback;
            if($selectedCallback!==null&&(!is_uuid($selectedCallback)||!$callback||$selectedCallback!==$callback['service_uuid']||$fallback))throw new InvalidArgumentException('Set up Call Me Back for this number first.');
            $normal=$keepNormal?(($old['office']['type']??'None').':'.($old['office']['number']??'')):$target;
            if(!isset($this->destinations($c)[$normal]))throw new InvalidArgumentException('Choose who receives calls to this number.');
            [$type,$extension]=explode(':',$normal,2);if(!$keepNormal&&in_array($type,['Extension','VoiceMail'],true)&&empty($c['users'][$extension]['enabled']))throw new InvalidArgumentException('Choose an enabled user.');
            $hours=$keepNormal?(!empty($old['use_outside'])?'office':'always'):$this->text($in,'hours_mode',10,'always');if(!in_array($hours,['always','office'],true))throw new InvalidArgumentException('Choose when this route applies.');
            $post=['office'=>$normal,'office_external'=>$keepNormal?($old['office']['external']??''):($in['external']??''),'enabled'=>isset($in['enabled']),'use_outside'=>$hours==='office','office_department'=>$keepNormal?($old['office_department']??''):($in['office_department']??($old['office_department']??''))];
            if($hours==='office'){
                $post['outside']=$keepNormal?(($old['outside']['type']??'None').':'.($old['outside']['number']??'')):($in['outside']??(($old['outside']['type']??'None').':'.($old['outside']['number']??'')));$post['outside_external']=$keepNormal?($old['outside']['external']??''):($in['outside_external']??($old['outside']['external']??''));
            }
            // Holiday routes survive a basic destination edit; only an explicit holiday control can replace them.
            if(!$keepNormal&&array_key_exists('holiday',$in)){$post['holiday']=$in['holiday'];$post['holiday_external']=$in['holiday_external']??'';$post['use_holiday']=($in['use_holiday']??'')==='1';}
            if($key==='new'){
                if(count($c['inbound_rules'])>=500)throw new InvalidArgumentException('This PBX has reached its incoming-number limit.');
                $post['number']=$number;$post['trunk_id']=$trunk;
            }else{
                [$i]=$this->row($c['inbound_rules'],$key,'rule_id');$c['inbound_rules'][$i]['trunk_id']=$trunk;$c['inbound_rules'][$i]['number']=$number;
            }
            $aliases=$fallback?null:array_values(array_unique(array_merge($old['number_aliases']??[],array_values(array_diff(pbx_did_routes::numberForms($number,$c),[$number])))));
            $id=$this->saveIncoming($key,$post,$c,$aliases);[$i]=$this->row($c['inbound_rules'],$id,'rule_id');$r=&$c['inbound_rules'][$i];$r['name']=$name;
            if(array_key_exists('record_all_calls',$in))$r['record_all_calls']=$in['record_all_calls']===true||$in['record_all_calls']==='1';
            if(array_key_exists('scheduled_routes',$in)||($in['scheduled_routes_present']??'')==='1'){
                $submitted=array_key_exists('scheduled_routes',$in)?$in['scheduled_routes']:[];
                $scheduled=pbx_did_schedule::normalize($submitted,$c);
                if($scheduled===[])unset($r['scheduled_routes']);else $r['scheduled_routes']=$scheduled;
            }
            if($keepNormal&&$old)$r['hours']=$old['hours'];
            elseif($hours==='always')$r['hours']=['type'=>'AllHours','periods'=>[]];
            elseif($old&&($old['hours']['type']??'')!=='AllHours'&&$post['office_department']===($old['office_department']??''))$r['hours']=$old['hours'];
            else $r['hours']=['type'=>'OfficeHours','periods'=>[]];
            if(!$fallback){
                // The number list is inventory generated by this editor, never a second destination setting.
                $dids=pbx_v20_restore::incomingNumbers($c['trunks'][$trunk]);$dids[]=$number;$c['trunks'][$trunk]['dids']=implode(',',array_values(array_unique($dids)));
            }
            $this->query('update v_destinations set destination_number=:number,destination_description=:name where domain_uuid=:d and destination_uuid=:id',['number'=>$number?:($c['trunks'][$trunk]['main_number']??''),'name'=>$name,'d'=>$this->domain,'id'=>$id]);
            (new pbx_call_me_back($this->db))->routeIncoming($c,$id,$selectedCallback,true);
            $this->saveConfig($c);(new pbx_staff_access($this->db))->audit('save_did',$id);$this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
        $cache=new cache;foreach(['dialplan:'.$c['realm'],'dialplan:ingress@'.$c['realm'],'dialplan:openweb-incoming:'.gethostname()]as$cacheKey)$cache->delete($cacheKey);
        return $id;
    }
    /** Add one incoming number without touching provider credentials or outgoing rules. */
    public function addTrunkNumber(string $trunk,array $in): string {
        if($this->scope||$this->domain!==($_SESSION['domain_uuid']??null)||!(new pbx_staff_access($this->db))->owner()||!$this->query("select 1 from v_domains d join v_users u on u.user_uuid=:u where d.domain_uuid=:d and d.domain_enabled='true' and u.user_enabled='true'",['u'=>$_SESSION['user_uuid']??'','d'=>$this->domain])->fetchColumn())throw new RuntimeException('PBX owner access is required to add incoming numbers.');
        $number=$this->text($in,'did_number',60);
        if(!preg_match('/^[+0-9 ()-]+$/D',$number))throw new InvalidArgumentException('Enter a telephone number, for example 0329463085 or +27329463085.');
        $number=str_replace([' ','(',')','-'],'',$number);if(str_starts_with($number,'00'))$number='+'.substr($number,2);
        if(!preg_match('/^\+?[0-9]{3,20}$/D',$number))throw new InvalidArgumentException('Enter a telephone number with 3 to 20 digits.');
        $name=$this->text($in,'did_name',100);if($name==='')$name=$number;
        foreach(['did_enabled','continue_callback'] as $flag)if(isset($in[$flag])&&$in[$flag]!=='1')throw new InvalidArgumentException('Choose a valid incoming-number option.');
        $this->db->beginTransaction();try{
            $c=$this->config(true);$t=$c['trunks'][$trunk]??null;
            if(!$t||!is_uuid($t['gateway_uuid']??''))throw new InvalidArgumentException('Choose a trunk from this PBX.');
            $gateway=$this->query('select enabled from v_gateways where domain_uuid=:d and gateway_uuid=:id for update',['d'=>$this->domain,'id'=>$t['gateway_uuid']])->fetch(PDO::FETCH_ASSOC);
            if(!$gateway)throw new InvalidArgumentException('Choose a trunk from this PBX.');
            if(count($c['inbound_rules'])>=500)throw new InvalidArgumentException('This PBX has reached its incoming-number limit.');
            // Keep a single explicit route even while it is switched off. Wildcard routes
            // are intentional imported routing and need review rather than duplication.
            foreach($c['inbound_rules'] as $rule){
                if(($rule['condition']??'')!=='BasedOnDID')continue;
                $other=ltrim((string)($rule['number']??''),'*+');$digits=ltrim($number,'+');
                if($other===$digits||(($rule['trunk_id']??null)===$trunk&&str_starts_with((string)$rule['number'],'*')&&str_ends_with($digits,$other)))throw new InvalidArgumentException('This incoming number already has a route. Open DID Numbers to manage it.');
            }
            $target=$this->text($in,'did_destination',50);
            if($target==='None:'||!isset($this->destinations($c)[$target]))throw new InvalidArgumentException('Choose who receives calls to this number.');
            [$type,$extension]=explode(':',$target,2);
            if(in_array($type,['Extension','VoiceMail'],true)&&empty($c['users'][$extension]['enabled']))throw new InvalidArgumentException('Choose an enabled user.');
            $enabled=isset($in['did_enabled']);
            if($enabled&&!filter_var($gateway['enabled'],FILTER_VALIDATE_BOOLEAN))throw new InvalidArgumentException('Connect this SIP trunk before accepting calls, or save the number switched off.');
            $id=$this->saveIncoming('new',['trunk_id'=>$trunk,'number'=>$number,'office'=>$target,'office_external'=>$in['did_external']??'','enabled'=>$enabled,'use_outside'=>false],$c);
            foreach($c['inbound_rules'] as &$rule)if($rule['rule_id']===$id){$rule['name']=$name;$rule['hours']=['type'=>'AllHours','periods'=>[]];}unset($rule);
            $this->query('update v_destinations set destination_description=:name where domain_uuid=:d and destination_uuid=:id',['name'=>$name,'d'=>$this->domain,'id'=>$id]);
            $this->saveConfig($c);(new pbx_staff_access($this->db))->audit('add_incoming_number',$id);$this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
        // Only new-call dialplan caches are invalidated. Never reload or rescan a provider.
        $cache=new cache;foreach(['dialplan:'.$c['realm'],'dialplan:ingress@'.$c['realm'],'dialplan:openweb-incoming:'.gethostname()] as $key)$cache->delete($key);
        return $id;
    }
    /** Create a reviewed provider, its main number and outgoing rule atomically. */
    public function addProvider(array $in): array {
        if($this->scope)throw new pbx_staff_denied('This action is managed by the PBX owner.');
        if(!permission_exists('gateway_edit'))throw new RuntimeException('Provider administration permission is required.');
        $trunk=$in['trunk']??null;if(!is_array($trunk))throw new InvalidArgumentException('Enter your provider details.');
        // Setup saves a complete connection without moving an existing carrier account.
        $trunk['enabled']=false;
        $this->db->beginTransaction();try{
            $c=$this->config(true);$target=$this->text($in,'destination',50);if(!isset($this->destinations($c)[$target])||str_starts_with($target,'None:'))throw new InvalidArgumentException('Choose who receives your main-number calls.');
            $id=$this->saveTrunk('new',$trunk,$c);$main=$this->number($trunk,'main_number');
            $officeDepartment=$this->text($in,'office_department',40);
            if(!empty($in['create_office_hours'])){$baseName=mb_substr($c['trunks'][$id]['name'],0,90).' Opening Hours';$officeName=$baseName;$existing=array_map('mb_strtolower',array_column($c['departments'],'name'));for($suffix=2;in_array(mb_strtolower($officeName),$existing,true);$suffix++)$officeName=$baseName.' '.$suffix;$officeDepartment=$this->saveDepartment('new',['name'=>$officeName,'members'=>[]],$c);$this->saveHours($officeDepartment,['timezone'=>$c['timezone'],'days'=>$in['company_days']??[]],$c);}
            elseif($officeDepartment!=='')$this->row($c['departments'],$officeDepartment);
            $incoming=$this->saveIncoming('new',['trunk_id'=>$id,'number'=>$main,'office'=>$target,'office_external'=>$in['destination_external']??'','outside'=>$in['outside']??$target,'outside_external'=>$in['outside_external']??'','use_outside'=>!empty($in['use_outside']),'enabled'=>false],$c);
            foreach($c['inbound_rules'] as &$r)if($r['rule_id']===$incoming&&$officeDepartment!=='')$r['office_department']=$officeDepartment;unset($r);
            $routes=[['trunk_id'=>$id,'strip'=>$in['strip']??0,'prepend'=>$in['prepend']??'','caller_id'=>$trunk['caller_id']??'']];$backup=$this->text($in,'backup_provider',40);if($backup!==''){if(!isset($c['trunks'][$backup])||$backup===$id)throw new InvalidArgumentException('Choose another provider in this PBX for the backup route.');$routes[]=array_merge($routes[0],['trunk_id'=>$backup]);}
            $outgoing=$this->saveOutbound('new',['name'=>$c['trunks'][$id]['name'].' outgoing','prefix'=>$in['prefix']??'0','lengths'=>$in['lengths']??'','routes'=>$routes],$c);
            $this->saveConfig($c);$this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
        $this->changed($c['trunks'][$id]['gateway_uuid']);return ['trunk'=>$id,'incoming'=>$incoming,'outgoing'=>$outgoing];
    }
    /** Operator handover: one owned provider and its saved incoming routes together. */
    public function connectProvider(string $key,array $input): int {
        if($this->scope)throw new pbx_staff_denied('This action is managed by the PBX owner.');
        if(!permission_exists('gateway_edit')||empty($input['confirm_handover'])||!is_scalar($input['confirm_handover']))throw new InvalidArgumentException('Confirm that you are ready to move this provider and its incoming numbers.');
        if($this->db->inTransaction())throw new LogicException('Provider handover requires its own transaction.');
        $this->db->beginTransaction();
        try{
            $c=$this->config(true);$trunk=$c['trunks'][$key]??null;if(!$trunk)throw new InvalidArgumentException('This trunk is not in your PBX.');
            $gateway=$this->query('select enabled from v_gateways where domain_uuid=:d and gateway_uuid=:id for update',['d'=>$this->domain,'id'=>$trunk['gateway_uuid']])->fetch(PDO::FETCH_ASSOC);
            if(!$gateway)throw new InvalidArgumentException('This trunk is not in your PBX.');
            // A previously enabled provider can still have restored incoming
            // numbers switched off. The confirmed handover repairs those
            // routes without rewriting credentials or moving its registration.
            $alreadyConnected=filter_var($gateway['enabled'],FILTER_VALIDATE_BOOLEAN);
            if(!$alreadyConnected)$this->saveTrunk($key,['name'=>$trunk['name'],'host'=>$trunk['host'],'enabled'=>'1'],$c);
            elseif(empty($trunk['enabled']))throw new InvalidArgumentException('The saved provider state needs review.');
            $count=0;
            foreach($c['inbound_rules'] as $rule)if($rule['trunk_id']===$key){$this->saveIncoming($rule['rule_id'],['enabled'=>'1','use_outside'=>!empty($rule['use_outside'])?'1':''],$c);$count++;}
            $this->saveConfig($c);$this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
        $this->changed($alreadyConnected?null:$trunk['gateway_uuid']);return $count;
    }
    public function enableCallFeatures(): void {
        if($this->scope)throw new pbx_staff_denied('This action is managed by the PBX owner.');
        $this->db->beginTransaction();try{$c=$this->config(true);foreach(range(1,20) as $slot){$code='*70'.$slot;if($this->query('select 1 from v_dialplans where domain_uuid=:d and dialplan_number=:n',['d'=>$this->domain,'n'=>$code])->fetchColumn())continue;$this->newDialplan($code,'parking',$c,(string)$slot);}$c['parking_enabled']=true;$this->saveConfig($c);$this->db->commit();}catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}$this->changed();
    }
    private function newDialplan(string $number,string $mode,array $c,string $dispatch=''): string {
        $id=uuid();$d=new DOMDocument('1.0','UTF-8');$x=$d->appendChild($d->createElement('extension'));$x->setAttribute('name','OpenWeb '.$mode.' '.$number);$x->setAttribute('uuid',$id);$x->setAttribute('continue','false');$condition=$x->appendChild($d->createElement('condition'));$condition->setAttribute('field','destination_number');$condition->setAttribute('expression',$number===''?'^.+$':'^'.preg_quote($number,'~').'$');
        $service=match($mode){'voicemail_login'=>'voicemail','talking_clock'=>'clock',default=>null};
        foreach([['set','domain_uuid='.$this->domain],['set','domain_name='.$c['realm']],['lua',$service?'app.lua pbx_services '.$service:'app.lua pbx_setup '.$mode.' '.($dispatch?:$number)]] as [$a,$v]){$n=$condition->appendChild($d->createElement('action'));$n->setAttribute('application',$a);$n->setAttribute('data',$v);}
        $this->insert('v_dialplans',['dialplan_uuid'=>$id,'domain_uuid'=>$this->domain,'dialplan_name'=>'OpenWeb '.$mode.' '.$number,'dialplan_number'=>$number,'dialplan_context'=>($mode==='incoming'?'ingress@':'').$c['realm'],'dialplan_order'=>$service?20:($mode==='outbound'?900:80),'dialplan_continue'=>false,'dialplan_enabled'=>$mode!=='incoming','dialplan_xml'=>$d->saveXML($x),'dialplan_description'=>'Manage in Admin']);return $id;
    }
    private function occupiedNumbers(array $config): array {
        $used=array_fill_keys(pbx_service_codes::NUMBERS,true);
        foreach($config['users']??[] as $number=>$user){$used[(string)$number]=true;$used[(string)($user['auth_id']??'')]=true;}
        foreach(['queues','ring_groups','receptionists','scripts','specials'] as $kind)foreach($config[$kind]??[] as $object)$used[(string)$object['number']]=true;
        $sql='select extension n from v_extensions where domain_uuid=:d union all select effective_caller_id_number from v_extensions where domain_uuid=:d union all select number_alias from v_extensions where domain_uuid=:d union all select voicemail_id from v_voicemails where domain_uuid=:d union all select ring_group_extension from v_ring_groups where domain_uuid=:d union all select queue_extension from v_call_center_queues where domain_uuid=:d union all select ivr_menu_extension from v_ivr_menus where domain_uuid=:d union all select dialplan_number from v_dialplans where domain_uuid=:d';
        foreach($this->query($sql,['d'=>$this->domain])->fetchAll(PDO::FETCH_COLUMN) as $number)if(is_string($number)&&$number!=='')$used[$number]=true;
        return $used;
    }
    public function nextExtension(?array $config=null): string {
        $config??=$this->config();$used=$this->occupiedNumbers($config);$widths=[];
        foreach(array_keys($config['users']??[]) as $number)if(preg_match('/^[0-9]{2,10}$/D',(string)$number)){$width=strlen((string)$number);$widths[$width]=($widths[$width]??0)+1;}
        arsort($widths,SORT_NUMERIC);$width=$widths?(int)array_key_first($widths):4;
        $start=10**($width-1);$end=10**$width-1;
        // A free slot must be found within the number of occupied identities plus one.
        for($number=$start;$number<=$end&&$number<=$start+count($used);$number++)if(!isset($used[(string)$number])&&!isset($used['ow-'.$number]))return (string)$number;
        throw new InvalidArgumentException('No free extension is available in the current '.$width.'-digit range. Choose an unused extension with 2 to 10 digits.');
    }
    private function availableNumber(string $number,array $c): void {
        pbx_service_codes::assertAvailable($number);
        if(!preg_match('/^[0-9]{2,10}$/D',$number))throw new InvalidArgumentException('Use an extension with 2 to 10 digits.');
        $used=$this->occupiedNumbers($c);if(isset($used[$number])||isset($used['ow-'.$number]))throw new InvalidArgumentException('That extension is already used. Choose another extension or use automatic assignment.');
    }
    private function saveUser(string $key,array $in,array &$c): string {
        $new=$key==='new';if($new){$entered=$this->text($in,'number',10);$automatic=$entered===''||(!empty($in['auto_extension'])&&$entered===$this->text($in,'suggested_number',10));$key=$automatic?$this->nextExtension($c):$entered;$this->availableNumber($key,$c);$id=uuid();$auth='ow-'.$key;$password=bin2hex(random_bytes(18));$this->insert('v_extensions',['extension_uuid'=>$id,'domain_uuid'=>$this->domain,'extension'=>$auth,'number_alias'=>$key,'password'=>$password,'effective_caller_id_number'=>$key,'accountcode'=>$c['realm'],'user_context'=>$c['realm'],'dial_domain'=>$c['realm'],'enabled'=>true,'call_timeout'=>20,'max_registrations'=>5,'extension_type'=>'default']);$vm=uuid();$this->insert('v_voicemails',['voicemail_uuid'=>$vm,'domain_uuid'=>$this->domain,'voicemail_id'=>$key,'voicemail_password'=>null,'voicemail_enabled'=>true,'voicemail_tutorial'=>true,'voicemail_recording_options'=>true,'voicemail_recording_instructions'=>true]);$vmDest=['type'=>'VoiceMail','number'=>$key,'external'=>''];$profiles=[];foreach(['Available','Away','Out of office','Custom 1','Custom 2'] as $status)$profiles[$status]=['name'=>$status,'timeout'=>20,'disable_ring_groups'=>!in_array($status,['Available','Custom 1'],true),'ring_mobile'=>false,'queue_status'=>'-1','busy_detection'=>'UsePBXStatus','available'=>in_array($status,['Available','Custom 1'],true)?array_fill_keys(['NoAnswer','Busy','NotRegistered'],['internal_inactive'=>true,'all'=>$vmDest,'internal'=>$vmDest]):[],'away'=>in_array($status,['Available','Custom 1'],true)?[]:array_fill_keys(['Internal','External'],['outside_inactive'=>true,'all'=>$vmDest,'outside'=>$vmDest])];$c['users'][$key]=['number'=>$key,'auth_id'=>$auth,'contact_user'=>$key,'extension_uuid'=>$id,'voicemail_uuid'=>$vm,'dialplan_uuid'=>$this->newDialplan($key,'user',$c),'profiles'=>$profiles,'profile'=>'Available','queue_status'=>'LoggedIn','auto_status'=>'0','record_external_only'=>false,'hours'=>['hours'=>['type'=>'OfficeHours','periods'=>[]],'breaks'=>['periods'=>[]],'outside'=>'','break'=>'','holiday'=>'']];}
        if(!isset($c['users'][$key]))throw new InvalidArgumentException('This user is not in your PBX.');$u=&$c['users'][$key];$name=$this->text($in,'name',120);if($name==='')throw new InvalidArgumentException('Enter the user name.');$email=$this->text($in,'email',254,(string)($u['email']??''));if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('Enter a valid email address.');$status=$this->text($in,'profile',40,'Available');if(!isset($u['profiles'][$status]))throw new InvalidArgumentException('Choose a user status.');
        $u['email']=$email;
        if (isset($u['national_minutes']) || isset($u['international_minutes']) || isset($u['combined_minutes'])
            || array_intersect(['national_minutes','international_minutes','combined_minutes',
                'national_minutes_mode','international_minutes_mode','combined_minutes_mode'],array_keys($in))) {
            pbx_user_minutes::configure($this->db,$u,$in,!$this->scope||$this->scope->owner());
        }
        if(array_key_exists('internal_hours_present',$in)){
            if(!in_array($in['internal_hours_present'],['1',1],true)||(array_key_exists('internal_after_hours',$in)&&!in_array($in['internal_after_hours'],['1',1,'0',0],true)))throw new InvalidArgumentException('Choose whether internal calls may ring outside office hours.');
            $u['internal_after_hours']=in_array($in['internal_after_hours']??'0',['1',1],true);
        }
        unset($u['mobile_temporary']);$u['name']=$name;$u['profile']=$status;$u['enabled']=!empty($in['enabled']);$u['voicemail_enabled']=!empty($in['voicemail_enabled']);$u['record_calls']=!empty($in['record_calls']);$u['mobile']=$this->text($in,'mobile',32);if($u['mobile']!==''&&!preg_match('/^\+?[0-9]{1,32}$/D',$u['mobile']))throw new InvalidArgumentException('Enter a mobile number.');$u['outbound_caller_id']=$this->text($in,'outbound_caller_id',32);if($u['outbound_caller_id']!==''&&!preg_match('/^\+?[0-9]{1,32}$/D',$u['outbound_caller_id']))throw new InvalidArgumentException('Enter a caller ID number.');$oldFlags=(int)($u['auto_status']??0);$u['auto_status']=(string)(!empty($in['auto_status'])?($oldFlags|1):($oldFlags&~1));$p=&$u['profiles'][$status];$editProfile=$this->text($in,'editing_profile',40,$status);if($editProfile===$status){$p['timeout']=$this->integer($in,'timeout',1,600);$p['ring_mobile']=!empty($in['ring_mobile']);
        foreach(['NoAnswer'=>'no_answer','Busy'=>'busy','NotRegistered'=>'not_registered'] as $reason=>$field){if(isset($p['available'][$reason]))$p['available'][$reason]['all']=$this->destination($in,$field,$c,$p['available'][$reason]['all']);}
        if(!empty($p['away']))foreach(['Internal','External'] as $origin)$p['away'][$origin]['all']=$this->destination($in,'away',$c,$p['away'][$origin]['all']);}
        if(isset($in['hold_music'])){$current=(string)$this->query('select hold_music from v_extensions where domain_uuid=:d and extension_uuid=:id',['d'=>$this->domain,'id'=>$u['extension_uuid']])->fetchColumn();$u['hold_music']=$this->audio($in,'hold_music',$current);$this->query('update v_extensions set hold_music=:music where domain_uuid=:d and extension_uuid=:id',['music'=>$u['hold_music']?:null,'d'=>$this->domain,'id'=>$u['extension_uuid']]);}
        $parts=explode(' ',$name,2);$this->query('update v_extensions set effective_caller_id_name=:n,directory_first_name=:first,directory_last_name=:last,enabled=:on,call_timeout=:time,outbound_caller_id_number=:cid where domain_uuid=:d and extension_uuid=:id',['n'=>$name,'first'=>$parts[0],'last'=>$parts[1]??'','on'=>$u['enabled'],'time'=>$p['timeout'],'cid'=>$u['outbound_caller_id'],'d'=>$this->domain,'id'=>$u['extension_uuid']]);
        $option=$this->text($in,'voicemail_email',30,$u['voicemail_email']??'None');if(!in_array($option,['None','Notification','Attachment','AttachmentAndDelete'],true))throw new InvalidArgumentException('Choose a voicemail email option.');$u['voicemail_email']=$option;
        if(isset($in['greeting_id'])){$greeting=$this->text($in,'greeting_id',10);if($greeting!==''&&!in_array($greeting,array_column($u['greetings']??[],'id'),true))throw new InvalidArgumentException('Choose a greeting for this user.');$u['greeting_id']=$greeting;$this->query('update v_voicemails set greeting_id=:g where domain_uuid=:d and voicemail_uuid=:id',['g'=>$greeting===''?null:$greeting,'d'=>$this->domain,'id'=>$u['voicemail_uuid']]);}
        $this->query('update v_voicemails set voicemail_mail_to=:mail,voicemail_enabled=:on,voicemail_description=:name,voicemail_file=:file,voicemail_local_after_email=:keep where domain_uuid=:d and voicemail_uuid=:id',['mail'=>$option==='None'?'':$email,'on'=>$u['voicemail_enabled'],'name'=>$name,'file'=>in_array($option,['Attachment','AttachmentAndDelete'],true)?'attach':'link','keep'=>$option!=='AttachmentAndDelete','d'=>$this->domain,'id'=>$u['voicemail_uuid']]);
        if(array_key_exists('department',$in)){if(isset($in['departments_present'])&&!is_array($in['departments']??[]))throw new InvalidArgumentException('Choose departments from this PBX.');pbx_departments::assign($c,$key,$this->text($in,'department',40),isset($in['departments_present'])?($in['departments']??[]):null);}
        $this->saveUserOfficeRouting($key,$in,$c);
        if(array_key_exists('app_password',$in)&&$in['app_password']!==''){if($this->scope&&!$this->scope->permits('phones',$key,$c,true))throw new pbx_staff_denied('App-password administration requires phone setup permission.');$this->appRevocations=(new pbx_mobile_password($this->db))->set($this->domain,$u['extension_uuid'],$in['app_password'],$_SESSION['user_uuid']??null);}
        if($new&&!empty($in['send_welcome'])&&$this->scope&&!$this->scope->permits('phones',$key,$c,true))throw new pbx_staff_denied('Welcome invitations require phone setup permission.');return $key;
    }
    private function saveUserOfficeRouting(string $key,array $in,array &$c): void {
        // Older forms never alter restored routing. This explicit section is opt-in.
        if(!array_key_exists('office_routing_present',$in))return;
        if(!in_array($in['office_routing_present'],['1',1],true)||
            (array_key_exists('office_routing_enabled',$in)&&!in_array($in['office_routing_enabled'],['1',1,'0',0],true)))
            throw new InvalidArgumentException('Choose whether to use company office-hour routing.');
        $enabled=in_array($in['office_routing_enabled']??'0',['1',1],true);
        $routing=$c['users'][$key]['office_routing']??[];
        $routing['enabled']=$enabled;
        if($enabled){
            if(!pbx_schedule::department($c,$key))throw new InvalidArgumentException('Choose the user’s company group before using its office hours.');
            foreach(['office'=>'office_open_route','outside'=>'office_closed_route'] as $slot=>$field){
                if(!isset($in[$field]))throw new InvalidArgumentException('Choose both in-office and out-of-office destinations.');
                $route=$in[$field]==='Continue:'?['type'=>'ProceedWithNoExceptions','number'=>'','external'=>'']:$this->destination($in,$field,$c);
                if($route['type']==='Extension'&&(string)$route['number']===$key)throw new InvalidArgumentException('Choose Keep Existing Call Rules to ring this extension, or choose another destination.');
                $routing[$slot]=$route;
            }
        }
        $c['users'][$key]['office_routing']=$routing;
    }
    private function saveTrunk(string $key,array $in,array &$c): string {
        if(pbx_commerce::managedDomain($this->db,$this->domain))throw new DomainException('Your hosted plan manages its SIP trunks.');
        $new=$key==='new';
        if($new){
            $key='ow-'.substr(str_replace('-','',uuid()),0,12);$id=uuid();
            $c['trunks'][$key]=['number'=>$key,'gateway_uuid'=>$id,'name'=>'','host'=>'','port'=>5060,'transport'=>'udp','auth_mode'=>'ip','register'=>false,'enabled'=>false,'allowed_ips'=>[],'main_number'=>'','caller_id'=>'','limit'=>10,'expires'=>180,'type'=>'Provider','headers'=>[],'source_field'=>'RequestLineURIUser'];
            $this->insert('v_gateways',['gateway_uuid'=>$id,'domain_uuid'=>$this->domain,'gateway'=>'New SIP Trunk','context'=>'ingress@'.$c['realm'],'profile'=>'external','enabled'=>false,'register'=>false,'register_transport'=>'udp','expire_seconds'=>180,'retry_seconds'=>30]);
        }
        if(!isset($c['trunks'][$key]))throw new InvalidArgumentException('This trunk is not in your PBX.');
        $t=&$c['trunks'][$key];
        $priorIps=$t['allowed_ips']??[];
        $native=$this->query('select * from v_gateways where domain_uuid=:d and gateway_uuid=:id for update',['d'=>$this->domain,'id'=>$t['gateway_uuid']])->fetch(PDO::FETCH_ASSOC);
        if(!$native)throw new InvalidArgumentException('This trunk is not in your PBX.');
        // Older restored policies did not include advanced native options. Preserve them
        // before applying submitted fields, so an ordinary edit cannot reset a working line.
        foreach(['realm'=>'realm','auth_username'=>'auth_username','from_user'=>'from_user','from_domain'=>'from_domain','register_proxy'=>'register_proxy','outbound_proxy'=>'outbound_proxy','contact_user'=>'extension'] as $policy=>$field)if(!array_key_exists($policy,$t))$t[$policy]=$native[$field]??'';
        // A blank legacy native value means no explicit override. Let the shared
        // mapper use the restored caller-ID headers, or its standard "none" value.
        if(!isset($t['sip_cid_type'])||$t['sip_cid_type']===''){
            if(($native['sip_cid_type']??'')!=='')$t['sip_cid_type']=$native['sip_cid_type'];
            else unset($t['sip_cid_type']);
        }
        foreach(['extension_in_contact','caller_id_in_from'] as $flag)if(!array_key_exists($flag,$t))$t[$flag]=filter_var($native[$flag]??false,FILTER_VALIDATE_BOOLEAN);
        if(!array_key_exists('codecs',$t))$t['codecs']=array_values(array_filter(explode(',',(string)($native['codec_prefs']??''))));
        if(!array_key_exists('auth_mode',$t))$t['auth_mode']=!empty($native['username'])||!empty($native['auth_username'])?'credentials':'ip';
        $name=$this->text($in,'name',80);$host=strtolower($this->text($in,'host',253));if(filter_var(trim($host,'[]'),FILTER_VALIDATE_IP,FILTER_FLAG_IPV6))$host=trim($host,'[]');
        if($name===''||(!filter_var($host,FILTER_VALIDATE_IP)&&!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D',$host)))throw new InvalidArgumentException('Enter the trunk name and provider server.');
        $auth=$this->text($in,'authentication',12,$t['auth_mode']==='credentials'?'password':'ip');
        if(!in_array($auth,['ip','password'],true))throw new InvalidArgumentException('Choose an authentication method.');
        $user=$this->text($in,'username',128,(string)($native['username']??''));
        if(!preg_match('/^[A-Za-z0-9_.+@-]{0,128}$/D',$user))throw new InvalidArgumentException('Enter a valid username.');
        $password=$in['password']??'';
        if(!is_string($password)||strlen($password)>256||preg_match('/[\x00-\x1f]/',$password)||str_contains($password,'${'))throw new InvalidArgumentException('Enter a valid password.');
        if($password==='')$password=(string)($native['password']??'');
        $ips=preg_split('/[ ,\r\n]+/',$this->text($in,'allowed_ips',1000,pbx_provider_dns::inputAddresses($t)),-1,PREG_SPLIT_NO_EMPTY);
        foreach($ips as $ip)if(pbx_provider_dns::address($ip)===null)throw new InvalidArgumentException('Enter individual incoming IP addresses supplied by your provider.');
        $enabled=!empty($in['enabled']);
        if($enabled&&($t['type']??'')==='BridgeMaster')throw new InvalidArgumentException('This 3CX bridge needs a new connection.');
        if($auth==='password'&&($user===''||($enabled&&$password==='')))throw new InvalidArgumentException('Enter the provider authentication ID and password.');
        $t['name']=$name;$t['host']=$host;
        $t['transport']=$this->text($in,'transport',3,$t['transport']??'udp');
        if(!in_array($t['transport'],['udp','tcp','tls'],true))throw new InvalidArgumentException('Choose a valid transport.');
        $automaticPort=array_key_exists('port',$in)?$in['port']==='':($new||!empty($t['provider_port_auto']));
        if($new||array_key_exists('port',$in)||array_key_exists('provider_port_auto',$t))$t['provider_port_auto']=$automaticPort;
        $t['port']=$automaticPort?($t['transport']==='tls'?5061:5060):$this->integer($in,'port',1,65535,(int)($t['port']??5060));
        $t['auth_mode']=$auth==='password'?'credentials':'ip';$t['enabled']=$enabled;
        if(array_key_exists('register',$in)){
            if(!is_scalar($in['register'])||filter_var($in['register'],FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE)===null)throw new InvalidArgumentException('Choose whether this provider requires registration.');
            $t['register']=filter_var($in['register'],FILTER_VALIDATE_BOOLEAN);
        }
        if($t['register']&&$t['auth_mode']!=='credentials')throw new InvalidArgumentException('Registration requires provider authentication details.');
        foreach(['main_number','caller_id'] as $field){$t[$field]=$this->text($in,$field,32,$t[$field]??'');if($t[$field]!==''&&!preg_match('/^\+?[0-9]{1,32}$/D',$t[$field]))throw new InvalidArgumentException('Enter a valid phone number.');}
        foreach(['realm','auth_username','from_user','from_domain','register_proxy','outbound_proxy','contact_user'] as $field)if(array_key_exists($field,$in))$t[$field]=$this->text($in,$field,253);
        if(isset($in['codecs'])){$codecs=$this->text($in,'codecs',500);if(!preg_match('/^[A-Za-z0-9_, .-]{0,500}$/D',$codecs))throw new InvalidArgumentException('Enter codec names separated by commas.');$t['codecs']=array_values(array_unique(preg_split('/[ ,]+/',$codecs,-1,PREG_SPLIT_NO_EMPTY)));}
        foreach(['expires'=>[1,86400,180],'limit'=>[1,10000,10]] as $field=>[$min,$max,$default])$t[$field]=$this->integer($in,$field,$min,$max,(int)($t[$field]??$default));
        foreach(['extension_in_contact','caller_id_in_from'] as $flag)if(array_key_exists($flag,$in)){$value=$in[$flag];if(!is_scalar($value)||filter_var($value,FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE)===null)throw new InvalidArgumentException('Choose a valid provider option.');$t[$flag]=filter_var($value,FILTER_VALIDATE_BOOLEAN);}
        if(isset($in['sip_cid_type'])){$t['sip_cid_type']=$this->text($in,'sip_cid_type',4);if(!in_array($t['sip_cid_type'],['rpid','pid','none'],true))throw new InvalidArgumentException('Choose a valid caller ID header.');}
        if(isset($in['source_field'])){$t['source_field']=$this->text($in,'source_field',30);if(!in_array($t['source_field'],['ToUserPart','RequestLineURIUser'],true))throw new InvalidArgumentException('Choose where the provider sends the incoming number.');}
        $gatewayPolicy=$t+['username'=>$user,'password'=>$password];$gatewayPolicy['username']=$auth==='ip'?'':$user;$gatewayPolicy['password']=$auth==='ip'?'':$password;
        if($auth==='ip'){$gatewayPolicy['auth_username']='';$t['auth_username']='';}
        $fields=pbx_v20_restore::gatewaySettings($gatewayPolicy);
        // A hostname without a forced port lets Sofia perform transport SRV
        // discovery. Legacy and explicitly selected numeric ports stay exact.
        if($automaticPort)$fields['proxy']=str_contains($host,':')?'['.$host.']':$host;
        $t['allowed_ips_source']=$ips?'manual':'dns';
        $t['allowed_ips']=$ips?array_values(array_unique($ips)):$this->providerDns()->addresses($t);
        if($enabled&&!$t['allowed_ips'])throw new InvalidArgumentException('The provider server could not be resolved to an incoming address. Check its name, or enter the incoming IP addresses supplied by your provider in Advanced settings.');
        $t['sip_cid_type']=$fields['sip_cid_type'];
        if(!$new&&class_exists('pbx_porta_primary')&&($p=(new pbx_porta_primary($this->db))->primary())&&$p['gateway_uuid']===$t['gateway_uuid']&&
            ($name!==pbx_porta_primary::NAME||$host!==pbx_porta_primary::HOST||$user!==$p['username']||!$enabled||!$t['register']||
            $t['allowed_ips']!==$priorIps||$t['source_field']!=='ToUserPart'))
            throw new DomainException('The shared registration is managed by Porta Primary.');
        $fields['gateway']=$name;$fields['context']='ingress@'.$c['realm'];$fields['profile']='external';$fields['enabled']=$enabled;
        $params=['d'=>$this->domain,'id'=>$t['gateway_uuid']];$assignments=[];
        foreach($fields as $field=>$value){$assignments[]=$field.'=:'.$field;$params[$field]=$value;}
        $this->query('update v_gateways set '.implode(',',$assignments).' where domain_uuid=:d and gateway_uuid=:id',$params);
        unset($t['username'],$t['password']);
        // Turning a provider on also activates its saved incoming numbers.
        // Ordinary edits retain individually disabled numbers; turning it off
        // still closes every incoming route before a later confirmed handover.
        $turningOn=$enabled&&!filter_var($native['enabled'],FILTER_VALIDATE_BOOLEAN);
        foreach($c['inbound_rules'] as $rule)if($rule['trunk_id']===$key)$this->saveIncoming($rule['rule_id'],['enabled'=>$enabled&&($turningOn||!empty($rule['enabled']))?'1':'','use_outside'=>!empty($rule['use_outside'])?'1':''],$c);
        if(array_key_exists('department',$in))pbx_departments::assign($c,$key,$this->text($in,'department',40));
        return $key;
    }
    private function saveDepartment(string $key,array $in,array &$c): string {
        $new=$key==='new';if($new){$key='GRP'.substr(str_replace('-','',uuid()),0,12);$i=count($c['departments']);$c['departments'][]=['number'=>$key,'name'=>'','members'=>[],'timezone'=>$c['timezone'],'hours'=>['type'=>'AllHours','periods'=>[]],'breaks'=>['type'=>'SpecificHours','periods'=>[]],'holidays'=>[]];}else [$i]=$this->row($c['departments'],$key);
        $name=$this->text($in,'name');if($name==='')throw new InvalidArgumentException('Enter a department name.');
        $oldName=$c['departments'][$i]['name'];
        if($new||$name!==$oldName)foreach($c['departments'] as $j=>$department)if($j!==$i&&mb_strtolower($department['name'])===mb_strtolower($name))throw new InvalidArgumentException('That department name is already used.');
        // Imported outbound restrictions use names; preserve them when a department is renamed.
        if($oldName!==''&&$oldName!==$name)foreach($c['outbound_rules'] as &$rule)foreach($rule['departments']??[] as $j=>$restricted)if($restricted===$oldName)$rule['departments'][$j]=$name;unset($rule);
        $c['departments'][$i]['name']=$name;
        if(isset($in['department_options_present']))$c['departments'][$i]['publish_information']=!empty($in['publish_information']);
        $selected=$in['members']??[];$objects=pbx_departments::objects($c);
        if(!is_array($selected)||count($selected)>2000)throw new InvalidArgumentException('Choose members from this PBX.');
        foreach($selected as $number)if(!is_string($number)||!isset($objects[$number]))throw new InvalidArgumentException('Choose members from this PBX.');
        $selected=array_values(array_unique($selected));
        foreach($objects as $number=>$object){
            $number=(string)$number;$ids=pbx_departments::memberships($c,$number);$was=in_array($key,$ids,true);$keep=in_array($number,$selected,true);
            if($was===$keep)continue;
            $primary=(string)(pbx_schedule::department($c,$number)['number']??'');
            $ids=array_values(array_filter($ids,static fn($id)=>$id!==$key));if($keep)$ids[]=$key;
            if($primary===$key&&!$keep)$primary=$ids[0]??'';
            if($primary===''&&$keep)$primary=$key;
            pbx_departments::assign($c,$number,$primary,$ids);
        }
        $hoursAction=$this->text($in,'group_hours_action',16,'keep');
        if(!in_array($hoursAction,['keep','save','delete'],true))throw new InvalidArgumentException('Choose whether to keep, edit or delete company office hours.');
        if($hoursAction!=='keep')$this->saveHours($key,array_replace($in,['hours_action'=>$hoursAction]),$c);
        return $key;
    }
    private function saveHours(string $key,array $in,array &$c): string {
        [$i,$d]=$this->row($c['departments'],$key);
        $action=$this->text($in,'hours_action',16,'save');
        if(!in_array($action,['save','delete'],true))throw new InvalidArgumentException('Choose whether to save or delete company office hours.');
        if($action==='delete'){
            $c['departments'][$i]['hours']=['type'=>'AllHours','periods'=>[]];
            $c['departments'][$i]['breaks']=['type'=>'SpecificHours','periods'=>[]];
            $c['departments'][$i]['holidays']=[];unset($c['departments'][$i]['office_override']);return $key;
        }
        $zone=$this->text($in,'timezone',80);if(!in_array($zone,DateTimeZone::listIdentifiers(),true))throw new InvalidArgumentException('Choose a timezone.');
        $rows=$in['periods']??null;if($rows===null){$rows=[];if(!is_array($in['days']??[]))throw new InvalidArgumentException('Choose office hours.');foreach($in['days']??[] as $day=>$row){if(!is_array($row))throw new InvalidArgumentException('Choose office hours.');$rows[]=array_merge($row,['day'=>$day]);}}
        $periods=pbx_schedule::periods($rows);$hours=!empty($in['always_open'])?['type'=>'AllHours','periods'=>[]]:['type'=>'SpecificHoursExcludingHolidays','periods'=>$periods,'ignore_holidays'=>false];
        $c['departments'][$i]['timezone']=$zone;$c['departments'][$i]['hours']=$hours;
        if(isset($in['break_periods']))$c['departments'][$i]['breaks']=['type'=>'SpecificHours','periods'=>pbx_schedule::periods($in['break_periods'])];
        if(isset($in['holidays']))$c['departments'][$i]['holidays']=pbx_schedule::holidays($in['holidays']);
        if(!empty($in['apply_override'])&&isset($in['office_override'])){$state=$this->text($in,'office_override',16);if(!in_array($state,['automatic','open','closed'],true))throw new InvalidArgumentException('Choose Automatic, Open or Closed.');unset($c['departments'][$i]['office_override']);if($state!=='automatic')$c['departments'][$i]['office_override']=['state'=>$state,'expires'=>time()+$this->integer($in,'override_minutes',1,1440,60)*60];}
        return $key;
    }
    private function saveHandling(string $type,string $key,array $in,array &$c): string {
        $kind=['queue'=>'queues','ring_group'=>'ring_groups','receptionist'=>'receptionists'][$type];$mode=['queue'=>'queue','ring_group'=>'group','receptionist'=>'ivr'][$type];$new=$key==='new';
        if($new){$key=$this->number($in,'number');$this->availableNumber($key,$c);$i=count($c[$kind]);$c[$kind][]=['number'=>$key,'name'=>'','uuid'=>uuid(),'dialplan_uuid'=>$this->newDialplan($key,$mode,$c),'hours'=>['hours'=>['type'=>'AllHours','periods'=>[]],'breaks'=>['periods'=>[]],'outside'=>'','break'=>'','holiday'=>'']];}else [$i]=$this->row($c[$kind],$key);
        $r=&$c[$kind][$i];$name=$this->text($in,'name');if($name==='')throw new InvalidArgumentException('Enter a name.');$r['name']=$name;$r['timeout']=$this->integer($in,'timeout',1,86400,30);
        if($type!=='receptionist'){$members=$this->selectedUsers($in,'members',$c);if(!$members)throw new InvalidArgumentException('Choose at least one user.');$oldMembers=$r['members']??[];$ringOrder=$this->text($in,'ring_order',12000,implode(',',array_column($oldMembers,'number')));$ordered=[];foreach(explode(',',$ringOrder) as $number){$number=trim($number);if($number==='')continue;if(!isset($c['users'][$number])||isset($ordered[$number]))throw new InvalidArgumentException('Enter each ringing-order extension once, separated by commas.');$ordered[$number]=count($ordered);}usort($members,static fn($a,$b)=>($ordered[$a['number']]??PHP_INT_MAX)<=>($ordered[$b['number']]??PHP_INT_MAX));foreach($members as &$m)foreach($oldMembers as $old)if($old['number']===$m['number'])$m=array_merge($m,$old);unset($m);$r['members']=$members;$r['destination']=$this->destination($in,'destination',$c,$r['destination']??['type'=>'None','number'=>'','external'=>'']);}
        if($type==='ring_group'){$sourceStrategy=$this->text($in,'strategy',40,$r['strategy']??'RingAll');$r['native_strategy']=pbx_ringing::group($sourceStrategy);$r['strategy']=$sourceStrategy;if($new)$this->insert('v_ring_groups',['ring_group_uuid'=>$r['uuid'],'domain_uuid'=>$this->domain,'dialplan_uuid'=>$r['dialplan_uuid'],'ring_group_extension'=>$key,'ring_group_context'=>$c['realm'],'ring_group_enabled'=>true]);$this->query('update v_ring_groups set ring_group_name=:n,ring_group_call_timeout=:t,ring_group_strategy=:strategy,ring_group_timeout_app=\'lua\',ring_group_timeout_data=:data where domain_uuid=:d and ring_group_uuid=:id',['n'=>$name,'t'=>$r['timeout'],'strategy'=>$r['native_strategy'],'data'=>'app.lua pbx_setup group_timeout '.$key,'d'=>$this->domain,'id'=>$r['uuid']]);$this->query('delete from v_ring_group_destinations where domain_uuid=:d and ring_group_uuid=:id',['d'=>$this->domain,'id'=>$r['uuid']]);foreach($members as $m)$this->insert('v_ring_group_destinations',['ring_group_destination_uuid'=>uuid(),'domain_uuid'=>$this->domain,'ring_group_uuid'=>$r['uuid'],'destination_number'=>$m['number'],'destination_timeout'=>$r['timeout'],'destination_enabled'=>true]);}
        elseif($type==='queue'){$sourceStrategy=$this->text($in,'strategy',40,$r['strategy']??($r['native_strategy']??'RingAll'));$ringing=pbx_ringing::queue($sourceStrategy);$r['strategy']=$sourceStrategy;$r['native_strategy']=$ringing['native_strategy'];$r['polling_mode']=$ringing['polling_mode'];$r['capacity']=$this->integer($in,'capacity',0,1000,(int)($r['capacity']??0));$r['use_priorities']=isset($in['queue_options_present'])?!empty($in['use_priorities']):($r['use_priorities']??false);$r['service_target']=$this->integer($in,'service_target',15,3600,(int)($r['service_target']??60));$r['tier_wait']=$this->integer($in,'tier_wait',1,600,(int)($r['tier_wait']??30));$r['callback_order']=$this->text($in,'callback_order',24,$r['callback_order']??'live_first');if(!in_array($r['callback_order'],['live_first','original_position'],true))throw new InvalidArgumentException('Choose callback ordering.');foreach($r['members'] as &$m)if(isset($in['agent_priorities'][$m['number']]))$m['skill']=(string)($this->integer($in['agent_priorities'],(string)$m['number'],1,10,1)-1);unset($m);$r['ring_timeout']=$this->integer($in,'ring_timeout',1,600,30);$r['wrap_up']=$this->integer($in,'wrap_up',0,600,2);$r['intro']=$this->audio($in,'intro',$r['intro']??'');$r['moh']=$this->audio($in,'moh',$r['moh']??($new?'local_stream://openweb':''));$r['announce_sound']=$this->audio($in,'announce_sound',$r['announce_sound']??'');$r['announce_position']=isset($in['queue_options_present'])?!empty($in['announce_position']):($r['announce_position']??false);$r['announce_interval']=$this->integer($in,'announce_interval',15,300,(int)($r['announce_interval']??30));$r['announce_wait']=isset($in['queue_options_present'])?!empty($in['announce_wait']):($r['announce_wait']??false);$r['callback']=$r['callback']??'-1';
            if(isset($in['callback_mode'])){$mode=$this->text($in,'callback_mode',16);if(!in_array($mode,['disabled','request','offer','automatic'],true))throw new InvalidArgumentException('Choose a callback option.');$r['callback_mode']=$mode;$r['callback_after']=$this->integer($in,'callback_after',1,86400,600);if(in_array($mode,['offer','automatic'],true)&&$r['callback_after']>$r['timeout'])throw new InvalidArgumentException('Offer callbacks before the maximum queue wait ends.');$r['callback_attempts']=$this->integer($in,'callback_attempts',1,5,3);$prefix=$this->text($in,'callback_prefix',10);if(!preg_match('/^[0-9]{0,10}$/D',$prefix))throw new InvalidArgumentException('Enter a valid callback prefix.');$r['callback_prefix']=$prefix;$r['callback']=$mode==='disabled'?'-1':($mode==='request'?'0':(string)$r['callback_after']);}
            $queueWait=in_array($r['callback_mode']??'disabled',['offer','automatic'],true)?min($r['timeout'],$r['callback_after']):$r['timeout'];
            if($new)$this->insert('v_call_center_queues',['call_center_queue_uuid'=>$r['uuid'],'domain_uuid'=>$this->domain,'dialplan_uuid'=>$r['dialplan_uuid'],'queue_extension'=>$key,'queue_context'=>$c['realm'],'queue_time_base_score'=>'system']);$this->query('update v_call_center_queues set queue_name=:n,queue_strategy=:strategy,queue_limit=:capacity,queue_tier_rules_apply=:tiers,queue_tier_rule_wait_second=:tier_wait,queue_tier_rule_no_agent_no_wait=true,queue_max_wait_time=:t,queue_max_wait_time_with_no_agent=:t,queue_moh_sound=:moh,queue_greeting=:intro,queue_announce_position=:announce where domain_uuid=:d and call_center_queue_uuid=:id',['n'=>$name,'strategy'=>$r['native_strategy'],'capacity'=>$r['capacity'],'tiers'=>$r['use_priorities'],'tier_wait'=>$r['tier_wait'],'t'=>$queueWait,'moh'=>$r['moh']?:'local_stream://openweb','intro'=>$r['intro'],'announce'=>$r['announce_position'],'d'=>$this->domain,'id'=>$r['uuid']]);$this->query('delete from v_call_center_tiers where domain_uuid=:d and call_center_queue_uuid=:id',['d'=>$this->domain,'id'=>$r['uuid']]);
            foreach($r['members'] as $pos=>&$m){$u=$c['users'][$m['number']];$a=$m['agent_uuid']??uuid();if(empty($m['agent_uuid']))$this->insert('v_call_center_agents',['call_center_agent_uuid'=>$a,'domain_uuid'=>$this->domain,'agent_name'=>$u['name'].' '.$key,'agent_id'=>$m['number'],'agent_type'=>'callback','agent_status'=>'Available']);$m['agent_uuid']=$a;$this->query('update v_call_center_agents set agent_call_timeout=:t,agent_wrap_up_time=:w,agent_contact=:contact where domain_uuid=:d and call_center_agent_uuid=:id',['t'=>$r['ring_timeout'],'w'=>$r['wrap_up'],'contact'=>'[leg_timeout='.$r['ring_timeout'].']user/'.$u['auth_id'].'@'.$c['realm'],'d'=>$this->domain,'id'=>$a]);$this->insert('v_call_center_tiers',['call_center_tier_uuid'=>uuid(),'domain_uuid'=>$this->domain,'call_center_queue_uuid'=>$r['uuid'],'call_center_agent_uuid'=>$a,'queue_name'=>$key.'@'.$c['realm'],'agent_name'=>$a,'tier_level'=>max(1,(int)($m['skill']??0)+1),'tier_position'=>$pos+1]);}unset($m);
        }else{$r['prompt']=$this->audio($in,'prompt',$r['prompt']??'');$r['timeout_destination']=$this->destination($in,'destination',$c,$r['timeout_destination']??['type'=>'None','number'=>'','external'=>'']);$options=$in['options']??[];if(!is_array($options)||count($options)>12)throw new InvalidArgumentException('Choose receptionist options.');$r['options']=[];foreach($options as $digit=>$row){if(!preg_match('/^[0-9*#]$/D',(string)$digit)||!is_array($row))throw new InvalidArgumentException('Choose a receptionist key.');if(empty($row['destination']))continue;$r['options'][]=['digit'=>(string)$digit,'destination'=>$this->destination($row,'destination',$c)];}
            if($new)$this->insert('v_ivr_menus',['ivr_menu_uuid'=>$r['uuid'],'domain_uuid'=>$this->domain,'dialplan_uuid'=>$r['dialplan_uuid'],'ivr_menu_extension'=>$key,'ivr_menu_context'=>$c['realm'],'ivr_menu_enabled'=>true]);$this->query('update v_ivr_menus set ivr_menu_name=:n,ivr_menu_greet_long=:prompt,ivr_menu_greet_short=:prompt,ivr_menu_timeout=:t where domain_uuid=:d and ivr_menu_uuid=:id',['n'=>$name,'prompt'=>$r['prompt'],'t'=>$r['timeout']*1000,'d'=>$this->domain,'id'=>$r['uuid']]);$this->query('delete from v_ivr_menu_options where domain_uuid=:d and ivr_menu_uuid=:id',['d'=>$this->domain,'id'=>$r['uuid']]);foreach($r['options'] as $j=>$o)$this->insert('v_ivr_menu_options',['ivr_menu_option_uuid'=>uuid(),'domain_uuid'=>$this->domain,'ivr_menu_uuid'=>$r['uuid'],'ivr_menu_option_digits'=>$o['digit'],'ivr_menu_option_action'=>'menu-exec-app','ivr_menu_option_param'=>'lua app.lua pbx_setup ivr_key '.$key.':'.$o['digit'],'ivr_menu_option_order'=>$j+1,'ivr_menu_option_enabled'=>true]);}
        if(array_key_exists('department',$in))pbx_departments::assign($c,$key,$this->text($in,'department',40));
        if(isset($in['schedule_mode'])){
            $schedule=$this->text($in,'schedule_mode',24);
            if(!in_array($schedule,['automatic','department','always','keep'],true))throw new InvalidArgumentException('Choose office hours.');
            if($schedule==='automatic')$schedule=pbx_schedule::department($c,$key)?'department':'always';
            if($schedule==='department'&&!pbx_schedule::department($c,$key))throw new InvalidArgumentException('Choose a department before using its office hours.');
            if($schedule!=='keep'){$r['hours']['hours']=['type'=>$schedule==='department'?'OfficeHours':'AllHours','periods'=>[]];$r['hours']['follow_department']=$schedule==='department';if($schedule==='always')$r['hours']['breaks']=['periods'=>[]];}
            foreach(['outside'=>'office_closed','break'=>'office_break','holiday'=>'office_holiday'] as $field=>$input)
                if(array_key_exists($input,$in))$r['hours'][$field]=$in[$input]==='Continue:'?['type'=>'ProceedWithNoExceptions','number'=>'','external'=>'']:$this->destination($in,$input,$c);
        }
        return $key;
    }
    private function audio(array $in,string $field,string $existing): string {if(!isset($in[$field]))return $existing;$id=$this->text($in,$field,36);if($id==='keep-existing')return $existing;if($id==='openweb-music'&&in_array($field,['moh','hold_music'],true))return 'local_stream://openweb';if($id==='')return '';if(!is_uuid($id))throw new InvalidArgumentException('Choose an audio file.');$media=$this->query("select file_path,owner_number from v_pbx_media where domain_uuid=:d and media_uuid=:id and category='prompts'",['d'=>$this->domain,'id'=>$id])->fetch(PDO::FETCH_ASSOC);if(!$media)throw new InvalidArgumentException('Choose an audio file from this PBX.');if($this->scope&&!(($media['owner_number']??'')===''&&($this->scope->can('routing')||$this->scope->can('users')))&&!$this->scope->permits('personal',(string)$media['owner_number']))$this->scope->requireNumber('routing',(string)$media['owner_number']);return $media['file_path'];}
    private function saveOutbound(string $key,array $in,array &$c): string {
        if($key==='new'){$key=uuid();$i=count($c['outbound_rules']);$c['outbound_rules'][]=['rule_id'=>$key,'priority'=>$i,'ranges'=>[],'departments'=>[]];}else [$i]=$this->row($c['outbound_rules'],$key,'rule_id');$r=&$c['outbound_rules'][$i];$r['name']=$this->text($in,'name');$r['prefix']=$this->text($in,'prefix',120);$r['lengths']=$this->text($in,'lengths',120);if($r['name']==='')throw new InvalidArgumentException('Enter a rule name.');foreach(explode(',',$r['prefix']) as $p)if(!preg_match('/^\+?[0-9]{0,20}$/D',trim($p)))throw new InvalidArgumentException('Enter prefixes separated by commas.');if(!preg_match('/^[0-9,\- ]{0,120}$/D',$r['lengths']))throw new InvalidArgumentException('Enter number lengths separated by commas.');$rows=$in['routes']??[];if(!is_array($rows)||count($rows)>5)throw new InvalidArgumentException('Choose up to five routes.');$r['routes']=[];foreach($rows as $route){if(!is_array($route)||empty($route['trunk_id']))continue;$trunk=$this->text($route,'trunk_id',40);if(!isset($c['trunks'][$trunk]))throw new InvalidArgumentException('Choose a trunk from this PBX.');$prepend=$this->text($route,'prepend',20);$callerID=$this->text($route,'caller_id',32);if(!preg_match('/^\+?[0-9]{0,20}$/D',$prepend)||!preg_match('/^\+?[0-9]{0,32}$/D',$callerID))throw new InvalidArgumentException('Enter valid numbers.');$r['routes'][]=['trunk_id'=>$trunk,'strip'=>$this->integer($route,'strip',0,20,0),'prepend'=>$prepend,'caller_id'=>$callerID];}if(!$r['routes'])throw new InvalidArgumentException('Choose at least one route.');
        if(isset($in['caller_restrictions_present'])){
            $ids=$in['department_ids']??[];if(!is_array($ids)||count($ids)>1000)throw new InvalidArgumentException('Choose departments from this PBX.');
            foreach($ids as $id){if(!is_string($id))throw new InvalidArgumentException('Choose departments from this PBX.');pbx_departments::find($c,$id);}
            $knownNames=array_column($c['departments'],'name');$missing=array_values(array_diff($r['departments']??[],$knownNames));
            if($missing&&empty($in['remove_missing_departments']))throw new InvalidArgumentException('This rule contains unavailable departments. Confirm their removal before changing who can use this rule.');
            $ranges=[];$text=$this->text($in,'caller_ranges',12000);
            foreach(explode(',',$text) as $range){$range=trim($range);if($range==='')continue;if(!preg_match('/^([0-9]{2,10})(?:\s*-\s*([0-9]{2,10}))?$/D',$range,$m))throw new InvalidArgumentException('Enter extensions or ranges separated by commas, such as 1000, 1010-1020.');$from=$m[1];$to=$m[2]??$from;if((int)$from>(int)$to)throw new InvalidArgumentException('An extension range must start with the lower number.');$ranges[]=['from'=>$from,'to'=>$to];}
            if(count($ranges)>1000)throw new InvalidArgumentException('Use up to 1000 extension ranges.');
            $r['department_ids']=array_values(array_unique($ids));$r['departments']=[];$r['ranges']=$ranges;
        }
        return $key;
    }
    private function saveIncoming(string $key,array $in,array &$c,?array $numberAliases=null,bool $hosted=false,?string $primaryRule=null): string {
        if($key==='new'&&pbx_commerce::managedDomain($this->db,$this->domain))
            throw new DomainException('Your hosted plan supplies incoming numbers. Edit one of the assigned numbers.');
        if($key==='new'){$key=$primaryRule??uuid();$trunk=$this->text($in,'trunk_id',40);if(!isset($c['trunks'][$trunk]))throw new InvalidArgumentException('Choose a SIP trunk.');$number=$this->number($in,'number');$i=count($c['inbound_rules']);$empty=['type'=>'None','number'=>'','external'=>''];$dp=$this->newDialplan($number,'incoming',$c,$key);$c['inbound_rules'][]=['rule_id'=>$key,'trunk_id'=>$trunk,'number'=>$number,'name'=>$number,'order'=>$i,'condition'=>'BasedOnDID','hours'=>['type'=>'OfficeHours','periods'=>[]],'office'=>$empty,'outside'=>$empty,'holiday'=>$empty,'use_outside'=>false,'use_holiday'=>false,'enabled'=>false,'dialplan_uuid'=>$dp];$this->insert('v_destinations',['destination_uuid'=>$key,'domain_uuid'=>$this->domain,'dialplan_uuid'=>$dp,'destination_type'=>'inbound','destination_number'=>$number,'destination_context'=>'ingress@'.$c['realm'],'destination_app'=>'lua','destination_data'=>'app.lua pbx_setup incoming '.$key,'destination_enabled'=>false,'destination_type_voice'=>1,'destination_description'=>$number]);}
        [$i]=$this->row($c['inbound_rules'],$key,'rule_id');$r=&$c['inbound_rules'][$i];if($primaryRule||($hosted&&(new pbx_porta_primary($this->db))->bindHosted($r['number'],$this->domain,$key))){
            if($hosted)$numberAliases[]='00'.substr($r['number'],1);
            $r['porta_primary']=true;
            $r['hours']=['type'=>'AllHours','periods'=>[]];
        }
        if($numberAliases!==null){$r['number_aliases']=$numberAliases;pbx_v20_restore::incomingRuleNumbers($r);}if(array_key_exists('office_department',$in)){$department=$this->text($in,'office_department',40);if($department!==''){pbx_departments::find($c,$department);$r['office_department']=$department;$r['hours']=['type'=>'OfficeHours','periods'=>[]];}else unset($r['office_department']);}$r['office']=$this->destination($in,'office',$c,$r['office']);$r['outside']=$this->destination($in,'outside',$c,$r['outside']);$r['use_outside']=!empty($in['use_outside']);if(array_key_exists('use_holiday',$in)||array_key_exists('holiday',$in)){$r['use_holiday']=!empty($in['use_holiday']);$r['holiday']=$this->destination($in,'holiday',$c,$r['holiday']??['type'=>'None','number'=>'','external'=>'']);}$enabled=!empty($in['enabled']);$t=!empty($r['porta_primary'])?(new pbx_porta_primary($this->db))->source():$c['trunks'][$r['trunk_id']];if($enabled&&(!$t['enabled']||!$t['allowed_ips']))throw new InvalidArgumentException('Connect the SIP trunk first.');if($enabled)$this->checkIncomingBinding($r,$t,$c);
        elseif(class_exists('pbx_porta_primary')){
            $this->query("select pg_advisory_xact_lock(hashtext('openweb-incoming-number'))");
            (new pbx_porta_primary($this->db))->guard($r,$t,$this->domain);
        }
        $r['enabled']=$enabled;$order=pbx_v20_restore::incomingOrder($r,$i);
        // Both public and gateway ingress must check the source IP before any routing.
        $s=$this->query('select dialplan_xml from v_dialplans where domain_uuid=:d and dialplan_uuid=:id',['d'=>$this->domain,'id'=>$r['dialplan_uuid']])->fetchColumn();$doc=new DOMDocument();
        if(!is_string($s)||preg_match('/<!\s*(?:DOCTYPE|ENTITY)/i',$s)||!$doc->loadXML($s,LIBXML_NONET))throw new InvalidArgumentException('The saved incoming rule needs review.');
        $root=$doc->documentElement;[$sipField,$sipExpression]=pbx_v20_restore::incomingCondition($r,$t);[$gatewayField,$gatewayExpression]=pbx_v20_restore::incomingGatewayCondition($t);
        foreach($root->getElementsByTagName('condition') as $node)if(in_array($node->getAttribute('field'),['destination_number','${sip_to_user}','${sip_req_user}'],true)){$node->setAttribute('field',$sipField);$node->setAttribute('expression',$sipExpression);}
        foreach(iterator_to_array($root->childNodes) as $node)if($node instanceof DOMElement&&in_array($node->getAttribute('field'),['${sip_network_ip}',$gatewayField],true))$root->removeChild($node);
        $condition=$doc->createElement('condition');$condition->setAttribute('field','${sip_network_ip}');$condition->setAttribute('expression','^(?:'.implode('|',array_map(fn($ip)=>preg_quote($ip,'~'),$t['allowed_ips'])).')$');$root->insertBefore($condition,$root->firstChild);
        $binding=$doc->createElement('condition');$binding->setAttribute('field',$gatewayField);$binding->setAttribute('expression',$gatewayExpression);$root->insertBefore($binding,$root->firstChild);
        $nativeNumber=$r['number']?:($t['main_number']??'');$nativeName='OpenWeb incoming '.$nativeNumber;$root->setAttribute('name',$nativeName);
        $this->query('update v_dialplans set dialplan_xml=:xml,dialplan_enabled=:on,dialplan_order=:position,dialplan_number=:number,dialplan_name=:name where domain_uuid=:d and dialplan_uuid=:id',['xml'=>$doc->saveXML($root),'on'=>$enabled,'position'=>$order,'number'=>$nativeNumber,'name'=>$nativeName,'d'=>$this->domain,'id'=>$r['dialplan_uuid']]);
        $this->query("update v_dialplan_details set dialplan_detail_type=:field,dialplan_detail_data=:expression where domain_uuid=:d and dialplan_uuid=:id and dialplan_detail_tag='condition' and dialplan_detail_type in ('destination_number','\${sip_to_user}','\${sip_req_user}')",['field'=>$sipField,'expression'=>$sipExpression,'d'=>$this->domain,'id'=>$r['dialplan_uuid']]);
        $bindings=$this->query("select dialplan_detail_uuid from v_dialplan_details where domain_uuid=:d and dialplan_uuid=:id and dialplan_detail_tag='condition' and dialplan_detail_type='\${sip_gateway}' for update",['d'=>$this->domain,'id'=>$r['dialplan_uuid']])->fetchAll(PDO::FETCH_COLUMN);
        if(count($bindings)>1)throw new InvalidArgumentException('The saved incoming provider binding needs review.');
        if($bindings)$this->query('update v_dialplan_details set dialplan_detail_data=:expression,dialplan_detail_order=0 where domain_uuid=:d and dialplan_detail_uuid=:id',['expression'=>$gatewayExpression,'d'=>$this->domain,'id'=>$bindings[0]]);
        else $this->insert('v_dialplan_details',['dialplan_detail_uuid'=>uuid(),'domain_uuid'=>$this->domain,'dialplan_uuid'=>$r['dialplan_uuid'],'dialplan_detail_tag'=>'condition','dialplan_detail_type'=>$gatewayField,'dialplan_detail_data'=>$gatewayExpression,'dialplan_detail_order'=>0,'dialplan_detail_group'=>0,'dialplan_detail_enabled'=>true]);
        $this->query('update v_destinations set destination_enabled=:on,destination_order=:position where domain_uuid=:d and destination_uuid=:id',['on'=>$enabled,'position'=>$order,'d'=>$this->domain,'id'=>$r['rule_id']]);return $key;
    }
    private function checkIncomingBinding(array $rule,array $trunk,array $own): void {
        // Serialize changes to public number ownership across independent PBXs.
        $this->query("select pg_advisory_xact_lock(hashtext('openweb-incoming-number'))");
        if(class_exists('pbx_porta_primary'))(new pbx_porta_primary($this->db))->guard($rule,$trunk,$this->domain);
        $configs=[$own];foreach($this->query('select config from v_pbx_restore where domain_uuid<>:d',['d'=>$this->domain]) as $row)$configs[]=json_decode($row['config'],true,512,JSON_THROW_ON_ERROR);
        foreach($configs as $index=>$config)foreach($config['inbound_rules'] as $other){
            if(empty($other['enabled'])||($index===0&&$other['rule_id']===$rule['rule_id']))continue;
            $otherTrunk=$config['trunks'][$other['trunk_id']]??[];if(empty($otherTrunk['enabled'])||!array_intersect($trunk['allowed_ips'],$otherTrunk['allowed_ips']??[]))continue;
            // A trunk's fallback follows its specific numbers within the same PBX.
            // Across PBXs, it owns only the numbers declared on that provider.
            if($index===0&&($trunk['gateway_uuid']??null)===($otherTrunk['gateway_uuid']??null)
                &&($rule['condition']??'')!==($other['condition']??'')
                &&in_array('ForwardAll',[$rule['condition']??'',$other['condition']??''],true))continue;
            $numbers=($rule['condition']??'')==='ForwardAll'?pbx_v20_restore::incomingNumbers($trunk):pbx_v20_restore::incomingRuleNumbers($rule);
            $otherNumbers=($other['condition']??'')==='ForwardAll'?pbx_v20_restore::incomingNumbers($otherTrunk):pbx_v20_restore::incomingRuleNumbers($other);
            foreach($numbers as $patternA)foreach($otherNumbers as $patternB){
                $suffixA=str_starts_with($patternA,'*');$suffixB=str_starts_with($patternB,'*');$a=ltrim($patternA,'*+');$b=ltrim($patternB,'*+');
                if($a===$b||($suffixA&&str_ends_with($b,$a))||($suffixB&&str_ends_with($a,$b)))throw new InvalidArgumentException('This number already has an active route from that provider. Keep one active destination per number.');
            }
        }
    }
    private function saveScript(string $key,array $in,array &$c): string {[$i]=$this->row($c['scripts'],$key);$map=$c['scripts'][$i]['pin_map'];$rows=$in['pin_routes']??[];if(!is_array($rows)||count($rows)>100)throw new InvalidArgumentException('Choose PIN menu users.');$pins=array_keys($map);foreach($rows as $index=>$r){if(!ctype_digit((string)$index)||!isset($pins[(int)$index])||!is_array($r))throw new InvalidArgumentException('Choose PIN menu users.');$n=$this->number($r,'number');if(!isset($c['users'][$n]))throw new InvalidArgumentException('Choose a user from this PBX.');$map[$pins[(int)$index]]=$n;}$c['scripts'][$i]['pin_map']=$map;return $key;}
    public function credentials(string $key): array {$c=$this->config();if($this->scope&&!$this->scope->permits('personal',$key,$c))$this->scope->requireNumber('phones',$key,$c,true);$u=$c['users'][$key]??null;if(!$u)throw new InvalidArgumentException('This user is not in your PBX.');$r=$this->query('select extension,password from v_extensions where domain_uuid=:d and extension_uuid=:id',['d'=>$this->domain,'id'=>$u['extension_uuid']])->fetch(PDO::FETCH_ASSOC);$address=$c['phone_domain']??$c['realm'];if($this->scope){if($address!==$c['realm']&&!$this->query('select 1 from v_pbx_sip_domains where sip_domain=:name and domain_uuid=:d and enabled=true',['name'=>$address,'d'=>$this->domain])->fetchColumn())$address=$c['realm'];}else $address=(new pbx_sip_domains($this->db))->primary();return ['server'=>$address,'extension'=>$key,'account'=>$r['extension'],'password'=>$r['password'],'domain'=>$address];}
    public function media(string $category,int $page=0): array {if(!in_array($category,['recordings','voicemails','prompts'],true))throw new InvalidArgumentException('Choose audio files.');$page=max(0,min($page,10000));$scope=$this->scopeClause($category==='prompts'?'routing':'recordings');return $this->query('select media_uuid,title,owner_number,created_at,duration,file_path from v_pbx_media where domain_uuid=:d and category=:c'.$scope['sql'].' order by created_at desc nulls last,media_uuid limit 100 offset '.($page*100),['d'=>$this->domain,'c'=>$category]+$scope['params'])->fetchAll(PDO::FETCH_ASSOC);}
    public function mediaFile(string $id,?string $category=null): array {
        if(!is_uuid($id))throw new InvalidArgumentException('Audio unavailable.');
        $r=$this->query('select file_path,title,owner_number,category from v_pbx_media where domain_uuid=:d and media_uuid=:id',['d'=>$this->domain,'id'=>$id])->fetch(PDO::FETCH_ASSOC);
        if($category!==null&&(!$r||$r['category']!==$category))throw new OutOfBoundsException('Audio unavailable.');
        if($r&&$this->scope
            &&!($r['category']==='prompts'&&($r['owner_number']??'')===''&&($this->scope->can('routing')||$this->scope->can('users')))
            &&!$this->scope->permits('personal',(string)$r['owner_number']))$this->scope->requireNumber($r['category']==='prompts'?'routing':'recordings',(string)$r['owner_number']);
        if(!$r||!is_file($r['file_path'])||!(pbx_paths::contains(pbx_paths::media().'/'.$this->domain,$r['file_path'])||($r['category']==='prompts'&&pbx_paths::greetingContains($this->domain,$r['file_path']))))throw new InvalidArgumentException('Audio unavailable.');
        return $r;
    }
    public function history(int $page=0,string $owner=''): array {
        return $this->historyRows($page,$owner,false);
    }
    public function extensionCallLog(string $owner,int $page=0): array {
        if($owner==='')throw new InvalidArgumentException('Choose an extension number.');
        $rows=$this->historyRows($page,$owner,true);
        return ['rows'=>array_slice($rows,0,100),'more'=>count($rows)>100];
    }
    private function historyRows(int $page,string $owner,bool $details): array {
        if($owner!==''&&!preg_match('/^\+?[0-9]{1,32}$/D',$owner))throw new InvalidArgumentException('Choose an extension number.');
        $scope=$this->scopeClause('reports');$page=max(0,min($page,10000));
        $parameters=['d'=>$this->domain]+$scope['params'];
        if($owner!=='')$parameters['history_owner']=$owner;
        // Page the authorized rows first. A source ID alone never grants CDR access.
        $selected='select domain_uuid,source_id,history_uuid,owner_number,party_number,party_name,call_type,start_time,answer_time,end_time,end_status
            from v_pbx_call_history where domain_uuid=:d'.$scope['sql'].($owner!==''?' and owner_number=:history_owner':'').
            ' order by start_time desc nulls last,history_uuid limit '.($details?101:100).' offset '.($page*100);
        $query="select h.history_uuid,h.owner_number,h.party_number,h.party_name,h.call_type,h.start_time,h.answer_time,h.end_time,h.end_status,
            c.xml_cdr_uuid,c.status,c.missed_call,c.voicemail_message,c.bridge_uuid,c.hangup_cause,c.last_app,c.last_arg,
            c.start_epoch,c.answer_epoch,c.end_epoch,c.billsec,c.hold_accum_seconds,c.cc_queue_answered_epoch,
            c.json->'variables'->>'bridge_epoch' as bridge_epoch,c.json->'variables'->>'voicemail_action' as voicemail_action
            from ($selected) h left join v_xml_cdr c on c.domain_uuid=h.domain_uuid and c.xml_cdr_uuid=
            case when h.source_id ~ '^native/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/'
                and split_part(h.source_id,'/',3)=h.owner_number then split_part(h.source_id,'/',2)::uuid end
            order by h.start_time desc nulls last,h.history_uuid";
        $rows=[];
        foreach($this->query($query,$parameters)->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $row=array_intersect_key($r,array_flip(['history_uuid','owner_number','party_number','party_name','call_type','start_time','answer_time','end_time','end_status']));
            if($r['xml_cdr_uuid']!==null) {
                $outcome=pbx_call_outcome::native($r);
                $row['end_status']=$outcome['status'];
                $row['answer_time']=$outcome['connected_epoch']?date('c',$outcome['connected_epoch']):null;
            } elseif($details) {
                $outcome=pbx_call_outcome::historical($row);
            }
            if($details) {
                $row['end_status']=$outcome['status'];
                $row['answered']=$outcome['answered'];
                $row['talk_seconds']=$outcome['talk_seconds'];
            }
            $rows[]=$row;
        }
        return $rows;
    }
    public function uploadAudio(array $upload): string {
        if($this->scope)throw new pbx_staff_denied('This action is managed by the PBX owner.');
        if(($upload['error']??1)!==UPLOAD_ERR_OK||!is_string($upload['tmp_name']??null)||!is_uploaded_file($upload['tmp_name'])||($upload['size']??0)>25*1024*1024)throw new InvalidArgumentException('Choose a WAV file smaller than 25 MB.');
        $f=fopen($upload['tmp_name'],'rb');$head=fread($f,12);fclose($f);if(substr($head,0,4)!=='RIFF'||substr($head,8,4)!=='WAVE')throw new InvalidArgumentException('Choose a WAV audio file.');
        $id=uuid();$root=pbx_paths::media().'/'.$this->domain;if(!is_dir($root)&&!mkdir($root,0700,true))throw new RuntimeException('Audio storage is unavailable.');$path=$root.'/'.$id.'.wav';$title=basename(str_replace('\\','/',(string)($upload['name']??'prompt.wav')));if(mb_strlen($title)>120||preg_match('/[\x00-\x1f]/',$title))$title='prompt.wav';
        if(!move_uploaded_file($upload['tmp_name'],$path))throw new RuntimeException('The audio file could not be saved.');chmod($path,0600);
        try{$this->db->beginTransaction();$this->insert('v_pbx_media',['media_uuid'=>$id,'domain_uuid'=>$this->domain,'category'=>'prompts','source_path'=>'uploaded/'.$id.'.wav','file_path'=>$path,'title'=>$title]);$this->insert('v_recordings',['recording_uuid'=>uuid(),'domain_uuid'=>$this->domain,'recording_filename'=>$path,'recording_name'=>$title]);$this->db->commit();}catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();unlink($path);throw $e;}return $id;
    }
    private function scopeClause(string $cap): array {
        if(!$this->scope)return ['sql'=>'','params'=>[]];$c=$this->config();$numbers=[];
        foreach(pbx_departments::objects($c) as$n=>$object)if($this->scope->permits('personal',(string)$n,$c)||$this->scope->permits($cap,(string)$n,$c))$numbers[]=(string)$n;
        $shared=$cap==='routing'&&($this->scope->can('routing',$c)||$this->scope->can('users',$c));if(!$numbers)return ['sql'=>$shared?" and (owner_number is null or owner_number='')":' and false','params'=>[]];$p=[];$keys=[];foreach($numbers as$i=>$n){$p['scope'.$i]=$n;$keys[]=':scope'.$i;}
        return ['sql'=>' and (owner_number in ('.implode(',',$keys).')'.($shared?" or owner_number is null or owner_number=''":'').')','params'=>$p];
    }
    public function savePersonal(array $in): void {
        if(!$this->scope)throw new pbx_staff_denied('Use the normal user editor.');$this->db->beginTransaction();try{$c=$this->config(true);$number=$this->scope->ownNumber($c);$this->scope->requireNumber('personal',$number,$c);$status=$this->text($in,'profile',40);if(!isset($c['users'][$number]['profiles'][$status]))throw new InvalidArgumentException('Choose your status.');$c['users'][$number]['profile']=$status;unset($c['users'][$number]['mobile_temporary']);$this->saveConfig($c);$this->scope->audit('personal_status',$number);$this->db->commit();}catch(Throwable$e){if($this->db->inTransaction())$this->db->rollBack();throw$e;}$this->changed();try{$this->engine('lua app/pbx_setup/mobile_state.lua '.$this->domain.' '.$number);}catch(Throwable){}
    }
    public function delete(string $type,string $key): void {
        $this->db->beginTransaction();try{$c=$this->config(true);$this->scope?->validateEdit($type,$key,[],$c);if($this->scope&&$type==='user'&&$key===$this->scope->ownNumber($c))throw new pbx_staff_denied('You cannot delete your own staff extension.');$kind=['user'=>'users','queue'=>'queues','ring_group'=>'ring_groups','receptionist'=>'receptionists','outbound'=>'outbound_rules'][$type]??null;if(!$kind)throw new InvalidArgumentException('This item cannot be deleted from this page.');
            if($type==='user'){$r=$c['users'][$key]??null;$index=$key;}else [$index,$r]=$this->row($c[$kind],$key,$type==='outbound'?'rule_id':'number');if(!$r)throw new InvalidArgumentException('This item is not in your PBX.');$check=$c;if($kind==='users')unset($check[$kind][$key]);else unset($check[$kind][$index]);
            if($type==='user'&&$this->query('select 1 from v_pbx_hotel_rooms where domain_uuid=:d and number=:n',['d'=>$this->domain,'n'=>$key])->fetchColumn())throw new InvalidArgumentException('Remove this phone from Hotel Services first.');
            if(in_array($type,['user','queue'],true)&&$this->query("select 1 from v_pbx_jobs where domain_uuid=:d and ".($type==='queue'?'queue_number':'target_number')."=:n and state in ('waiting','starting','calling')",['d'=>$this->domain,'n'=>$key])->fetchColumn())throw new InvalidArgumentException('Finish or cancel pending calls for this item first.');
            $referenced=function($node)use(&$referenced,$key,$type): bool{if(!is_array($node))return false;if(isset($node['type'],$node['number'])&&(string)$node['number']===$key&&!in_array($node['type'],['None','EndCall','External'],true))return true;if($type==='user'&&isset($node['members']))foreach($node['members'] as $m)if((string)$m['number']===$key&&isset($node['timeout']))return true;foreach($node as $value)if(is_array($value)&&$referenced($value))return true;return false;};
            $pinReference=false;if($type==='user')foreach($c['scripts'] as $script)foreach($script['pin_map']??[] as $target)if((string)$target===$key)$pinReference=true;
            if($type!=='outbound'&&($referenced($check)||$pinReference))throw new InvalidArgumentException('This item is used by a call route or group. Change those destinations first.');
            if($type==='user'){$this->query('delete from v_voicemail_greetings where domain_uuid=:d and voicemail_id=:n',['d'=>$this->domain,'n'=>$key]);$this->query('delete from v_voicemail_messages where domain_uuid=:d and voicemail_uuid=:id',['d'=>$this->domain,'id'=>$r['voicemail_uuid']]);$this->query('delete from v_voicemails where domain_uuid=:d and voicemail_uuid=:id',['d'=>$this->domain,'id'=>$r['voicemail_uuid']]);$this->query('delete from v_extensions where domain_uuid=:d and extension_uuid=:id',['d'=>$this->domain,'id'=>$r['extension_uuid']]);unset($c['users'][$key]);}
            else{if($type==='queue'){$this->query('delete from v_call_center_tiers where domain_uuid=:d and call_center_queue_uuid=:id',['d'=>$this->domain,'id'=>$r['uuid']]);$this->query('delete from v_call_center_queues where domain_uuid=:d and call_center_queue_uuid=:id',['d'=>$this->domain,'id'=>$r['uuid']]);}elseif($type==='ring_group'){$this->query('delete from v_ring_group_destinations where domain_uuid=:d and ring_group_uuid=:id',['d'=>$this->domain,'id'=>$r['uuid']]);$this->query('delete from v_ring_groups where domain_uuid=:d and ring_group_uuid=:id',['d'=>$this->domain,'id'=>$r['uuid']]);}elseif($type==='receptionist'){$this->query('delete from v_ivr_menu_options where domain_uuid=:d and ivr_menu_uuid=:id',['d'=>$this->domain,'id'=>$r['uuid']]);$this->query('delete from v_ivr_menus where domain_uuid=:d and ivr_menu_uuid=:id',['d'=>$this->domain,'id'=>$r['uuid']]);}unset($c[$kind][$index]);$c[$kind]=array_values($c[$kind]);}
            if(!empty($r['dialplan_uuid'])){$this->query('delete from v_dialplan_details where domain_uuid=:d and dialplan_uuid=:id',['d'=>$this->domain,'id'=>$r['dialplan_uuid']]);$this->query('delete from v_dialplans where domain_uuid=:d and dialplan_uuid=:id',['d'=>$this->domain,'id'=>$r['dialplan_uuid']]);}
            if($type!=='outbound')foreach($c['departments'] as &$department)$department['members']=array_values(array_filter($department['members'],fn($m)=>(string)$m['number']!==$key));unset($department);$this->saveConfig($c);$this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
        if($type==='user'){(new cache)->delete('directory:'.$r['auth_id'].'@'.$c['realm']);(new cache)->delete('directory:'.$key.'@'.$c['realm']);}
        $this->changed(null,$type==='queue'?$key:null);
    }
}
