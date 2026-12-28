<?php
/** Read only the already-authorized gateway. Never send registration traffic or return engine text. */
final class pbx_trunk_diagnostics {
    private const FAILURES = ['FAILED','FAIL_WAIT','REJECTED','TIMEOUT','EXPIRED','UNREGED'];
    private const PENDING = ['TRYING','REGISTER','REGISTERING','UNREGISTER','UNREGISTERING'];
    private const UNKNOWN = ['state'=>'unknown','availability'=>'unknown','retry_seconds'=>null];
    private const CALL_TEST = 'Test an incoming and outgoing call and check for audio in both directions.';

    private static function on(mixed $v): bool {
        return $v === 't' || filter_var($v, FILTER_VALIDATE_BOOLEAN);
    }

    /** Sofia puts the UUID in a name element on some builds and an attribute on others. */
    private static function runtime(callable $engine, string $id): array {
        try {
            $xml = $engine('sofia xmlstatus gateway '.$id);
            if (is_string($xml) && strlen($xml)<=262144 && trim($xml)==='Invalid Gateway!' && strtoupper($id)!==$id) {
                $xml = $engine('sofia xmlstatus gateway '.strtoupper($id));
            }
            if ($xml===false || $xml===null) return ['state'=>'unavailable'] + self::UNKNOWN;
            if (!is_string($xml) || strlen($xml)>262144) return self::UNKNOWN;
            $xml = trim($xml);
            if ($xml==='Invalid Gateway!') return ['state'=>'not_loaded'] + self::UNKNOWN;
            if ($xml==='' || str_starts_with($xml,'-ERR')) return ['state'=>'unavailable'] + self::UNKNOWN;
            if (str_contains($xml,"\0") || stripos($xml,'<!DOCTYPE')!==false) return self::UNKNOWN;
            $doc = new DOMDocument;
            $old = libxml_use_internal_errors(true);
            try {
                if (!$doc->loadXML($xml,LIBXML_NONET) || $doc->doctype) return self::UNKNOWN;
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($old);
            }
            $nodes = $doc->getElementsByTagName('gateway');
            if ($nodes->length!==1) return self::UNKNOWN;
            $gateway = $nodes->item(0);
            if ($gateway->hasAttribute('name') && strtolower($gateway->getAttribute('name'))!==$id) return self::UNKNOWN;
            $fields = [];
            foreach ($gateway->childNodes as $field) {
                if (!in_array($field->nodeName,['name','state','status','retry'],true)) continue;
                if (isset($fields[$field->nodeName]) || $field->childElementCount) return self::UNKNOWN;
                $fields[$field->nodeName] = trim($field->textContent);
            }
            if (!$gateway->hasAttribute('name') && !isset($fields['name'])) return self::UNKNOWN;
            if (isset($fields['name']) && strtolower($fields['name'])!==$id) return self::UNKNOWN;
            $state = strtoupper($fields['state']??'');
            if (!in_array($state,['REGED','NOREG',...self::PENDING,...self::FAILURES],true)) return self::UNKNOWN;
            $up = strtoupper($fields['status']??'');
            $retry = null;
            if (in_array($state,self::FAILURES,true) && preg_match('/^([0-9]{1,5})s?$/D',$fields['retry']??'',$m) && (int)$m[1]<=86400) {
                $retry = (int)$m[1];
            }
            return ['state'=>$state,'availability'=>in_array($up,['UP','DOWN'],true)?$up:'unknown','retry_seconds'=>$retry];
        } catch (Throwable) {
            return ['state'=>'unavailable'] + self::UNKNOWN;
        }
    }

    private static function code(mixed $code): ?int {
        return (is_int($code) || is_string($code)) && preg_match('/^(?:[3-6][0-9]{2}|904|908)$/D',(string)$code) ? (int)$code : null;
    }

    /** A recorded episode can outlive its original failure and must never override a new registration. */
    private static function episodeCode(?array $event, string $id): ?int {
        if (!$event || isset($event['resolved_at']) || !in_array($event['failure_state']??'',self::FAILURES,true)) return null;
        if (isset($event['gateway_uuid']) && (!is_string($event['gateway_uuid']) || strtolower($event['gateway_uuid'])!==$id)) return null;
        if (isset($event['last_seen'])) {
            $value = $event['last_seen'];
            $seen = is_int($value) ? $value : (is_string($value) && strlen($value)<=50 ? strtotime($value) : false);
            // Older observations remain in the incident log, outside this live retry.
            if (!$seen || $seen<time()-900 || $seen>time()+60) return null;
        }
        return self::code($event['latest_code']??null) ?? self::code($event['response_code']??null);
    }

    /** Static explanations are shared by the live result and the timestamped event log. */
    public static function failure(?int $code, string $state): array {
        $code = self::code($code);
        if ($state==='REGED') return ['tone'=>'ok','message'=>'Registration succeeded.','next_step'=>self::CALL_TEST];
        if (in_array($code,[401,407],true)) {
            $pending = !in_array($state,self::FAILURES,true);
            return [
                'tone'=>$pending?'neutral':'error',
                'message'=>"SIP $code is an authentication challenge. ".($pending
                    ? 'This can be a normal step before registration succeeds.'
                    : 'Registration did not complete. A challenge alone does not establish a wrong password.'),
                'next_step'=>$pending ? 'Wait for the authenticated request to finish.' : 'Check the authentication ID, password and realm supplied by your provider.'
            ];
        }
        [$message,$next] = match ($code) {
            400 => ['SIP 400 indicates an invalid registration request.', 'Confirm the account format, From domain and Contact user with your provider.'],
            403 => ['SIP 403 indicates that registration was refused.', 'Ask your provider to check account status, authentication ID, realm and permitted source IPs.'],
            404 => ['SIP 404 indicates that the account or registration address was not found.', 'Check the registrar, account ID and domain against the provider settings.'],
            904 => ['PBX 904 means the call engine could not match the authentication challenge. Registration did not complete.', 'Confirm the authentication ID, realm and SIP domain with your provider. Ask them to trace the authenticated REGISTER and check the account and source IP.'],
            408,504,908 => [($code===908?'PBX timeout 908':"SIP $code").' indicates that registration timed out. A timeout can occur without a reply reaching the PBX.', 'Confirm the registrar and proxy. Ask your provider to trace REGISTER traffic from the PBX public IP and check the firewall return path.'],
            423 => ['SIP 423 indicates that the registration interval is too short.', 'Set the registration expiry to at least the minimum specified by the provider.'],
            480 => ['SIP 480 indicates temporary unavailability.', 'Let the next retry run and check whether the account is available.'],
            500,502,503 => ["The call engine reported SIP $code during registration. The registrar or the route to it may be unavailable.", 'Check the registrar, proxy and transport. Ask your provider to trace REGISTER traffic from the PBX public IP at the logged time.'],
            default => match (true) {
                $code!==null => ["The call engine reported SIP $code during registration.", 'Give your provider the code and time and ask them to trace the registration.'],
                $state==='TIMEOUT' => ['Registration timed out before the PBX could confirm success.', 'Check the registrar, firewall return path and allowed source IP with the provider.'],
                $state==='REJECTED' => ['Registration was rejected. No response code was recorded.', 'Confirm the account, credentials, realm and source IP restrictions with your provider.'],
                $state==='EXPIRED' => ['The registration expired before it could be renewed.', 'Check the registration expiry, network reachability and the provider renewal interval.'],
                $state==='UNREGED' => ['The trunk is currently unregistered. No response code was recorded.', 'Watch for a retry. If it stays unregistered, check the registrar and authentication settings.'],
                default => ['Registration failed. No recent response code was recorded.', 'Verify the registrar, proxy and allowed source IP. Ask the provider to trace REGISTER requests at the logged time.']
            }
        };
        return ['tone'=>'error','message'=>$message,'next_step'=>$next];
    }

    private static function transport(array $trunk): string {
        $type = match ($trunk['transport']??'udp') {'udp'=>'UDP','tcp'=>'TCP','tls'=>'TLS',default=>null};
        if (!$type) return '';
        if (!empty($trunk['register_proxy']) || !empty($trunk['outbound_proxy'])) {
            return self::on($trunk['provider_port_auto']??false)
                ? " Check the $type proxy and automatic port selection, including DNS SRV records."
                : " Verify the $type proxy address and port.";
        }
        if (self::on($trunk['provider_port_auto']??false)) {
            return " The saved $type port is automatic. Check the provider’s DNS SRV records and fallback port.";
        }
        $port = filter_var($trunk['port']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>65535]]);
        return $port ? " Saved transport is $type on port $port." : " Saved transport is $type.";
    }

    public static function inspect(array $trunk, ?array $gateway, callable $engine, ?array $evidence=null, ?array $providerCheck=null): array {
        $id = $trunk['gateway_uuid']??null;
        $register = self::on($gateway['register']??$trunk['register']??false);
        $result = self::UNKNOWN + ['registration_required'=>$register,'response_code'=>null,'calls_verified'=>false];
        $report = static fn(string $status,string $tone,string $message,string $next) =>
            ['status'=>$status,'tone'=>$tone,'message'=>$message,'next_step'=>$next];
        if (!is_string($id) || !preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD',$id)
            || !is_string($gateway['gateway_uuid']??null) || strcasecmp($id,$gateway['gateway_uuid'])!==0) {
            return ['state'=>'missing'] + $result + $report('Gateway missing','error','No matching provider connection was found in this PBX.','Review and save the trunk in this PBX.');
        }
        if (self::on($gateway['paused']??false) || self::on($trunk['paused']??false)) {
            return ['state'=>'paused'] + $result + $report('Paused','neutral','Trunk checks are paused.','Resume checking when the provider connection is ready.');
        }
        if (!self::on($gateway['enabled']??false) || !self::on($trunk['enabled']??true)) {
            return ['state'=>'disabled'] + $result + $report('Disabled','neutral','This trunk is switched off.','Enable it only when you are ready for the provider handover.');
        }
        $runtime = self::runtime($engine,strtolower($id));
        $result = $runtime + $result;
        $state = $runtime['state'];
        $down = $runtime['availability']==='DOWN';
        $transport = self::transport($trunk);
        if ($state==='unavailable' || $state==='unknown') {
            return $result + $report('Status unavailable','warning','The PBX could not read this gateway’s live status.','Ask the instance administrator to check the call engine and its local event connection.');
        }
        if ($state==='not_loaded') {
            return $result + $report('Gateway not loaded','error','The enabled trunk was not found in the running call engine.','Ask the instance administrator to check the external SIP profile and gateway configuration.');
        }
        if (in_array($state,self::FAILURES,true) && $register) $result['response_code'] = self::episodeCode($evidence,strtolower($id));
        if (($providerCheck['dns']??null)==='Failed') {
            $target = match ($providerCheck['failed_target']??null) {
                'Registration proxy'=>'registration proxy','Outbound proxy'=>'outbound proxy',default=>'provider server'
            };
            return $result + $report('DNS lookup failed','error',"The saved $target could not be resolved.".($state==='REGED'?' The current registration is still active.':''),'Check the saved name and PBX DNS resolver.'.$transport);
        }
        if (($providerCheck['connection']??null)==='Failed') {
            $tls = ($trunk['transport']??'')==='tls';
            return $result + $report($tls?'TLS check failed':'TCP check failed','error','The separate connection test failed.'.($state==='REGED'?' The current registration is still active.':''),($tls?'Verify the certificate name, chain and TLS port.':'Verify the TCP port and firewall rules.').$transport);
        }
        if ($state==='REGED') {
            return $result + ($down
                ? $report('Registered, gateway down','warning','Registration succeeded but the call engine reports the gateway down.','Check provider availability and SIP keepalive settings.')
                : $report('Registered','ok','The call engine confirms an active registration.',self::CALL_TEST));
        }
        if (empty($trunk['host'])) {
            return $result + $report('Registrar missing','error','The saved trunk has no provider server.','Enter the registrar address supplied by your provider.');
        }
        if (($register || ($trunk['auth_mode']??'')==='credentials') && (!self::on($gateway['has_username']??false) || !self::on($gateway['has_password']??false))) {
            return $result + $report('Credentials missing','error','The saved connection is missing an authentication ID or password.','Enter the credentials issued for this trunk and save it.');
        }
        if (!$register) {
            if ($down) return $result + $report('Gateway down','error','Registration is off and the call engine reports the gateway down.','Check the provider’s source IP rules and gateway reachability.'.$transport);
            $ip = ($trunk['auth_mode']??'ip')==='ip';
            return $result + $report('Registration off','neutral',$ip?'This trunk uses IP authentication. No registration is expected.':'The account is configured to authenticate without registration.',($ip?'Confirm that the provider allows the PBX public IP. ':'').self::CALL_TEST);
        }
        if ($state==='NOREG') {
            return $result + $report('Registration inactive','warning','The saved trunk requires registration but the running gateway has it switched off.','Review the registration setting and ask the administrator to check the loaded configuration.');
        }
        if (in_array($state,self::PENDING,true)) {
            $stopping = str_starts_with($state,'UNREGISTER');
            return $result + $report($stopping?'Unregistering':'Registering','neutral',$stopping?'The gateway is ending a registration.':'The PBX is waiting for registration to finish.','Watch for the next result before changing credentials.');
        }
        $failure = self::failure($result['response_code'],$state);
        $failure['next_step'] .= $transport;
        return $result + ['status'=>$state==='FAIL_WAIT'?'Waiting to retry':'Registration failed'] + $failure;
    }
    /** Convert the bounded event stream to static, safe messages. A legacy incident only
     * knows the first cause, so never label it as a response to the latest retry. */
    private static function log(?array $incident): array {
        $events=[];
        $add=static function(int $time,string $state,?int $code,string $prefix='')use(&$events): void {
            if($time<=0||$time>time()+60||!in_array($state,['REGED',...self::FAILURES],true))return;
            $text=self::failure($code,$state);
            $events[]=['at'=>gmdate('c',$time),'tone'=>$text['tone'],'message'=>$prefix.$text['message']];
        };
        if(!$incident)return [];
        foreach(array_slice($incident['events']??[],0,30) as $index=>$row){
            if(!is_int($row['at']??null)||!is_string($row['state']??null))continue;
            // Sofia often emits FAILED followed immediately by a code-less FAIL_WAIT.
            // Show one actionable failure, with the retry countdown in the live details.
            if(self::sameAttempt($row,$incident['events'][$index+1]??null))continue;
            $add($row['at'],$row['state'],self::code($row['code']??null));
        }
        if(count($events)<30){
            $first=strtotime($incident['first_seen']??'')?:0;
            $resolved=strtotime($incident['resolved_at']??'')?:0;
            $times=array_column($events,'at');
            if($resolved&&!in_array(gmdate('c',$resolved),$times,true))$add($resolved,'REGED',null);
            if($first&&!in_array(gmdate('c',$first),$times,true)){
                $add($first,$incident['failure_state']??'',self::code($incident['response_code']??null),'First failure. ');
            }
        }
        return $events;
    }

    private static function sameAttempt(array $wait,mixed $failure):bool {
        return ($wait['state']??null)==='FAIL_WAIT' && ($failure['state']??null)==='FAILED'
            && is_int($wait['at']??null) && is_int($failure['at']??null)
            && $wait['at']>=$failure['at'] && $wait['at']-$failure['at']<=2
            && (!isset($wait['code'])||$wait['code']===($failure['code']??null));
    }

    public static function report(array $trunk,array $gateway,callable $engine,?array $incident,?array $probe): array {
        if(($incident['gateway_uuid']??null)!==$gateway['gateway_uuid'])$incident=null;
        $events=self::log($incident);
        $recent=$incident['events'][0]??null;
        if($incident){
            // System Health intentionally retains the first code, even after the cause changes.
            $latest=strtotime($incident['last_seen']??'');
            if($recent && ($recent['at']??null)===$latest && in_array($recent['state']??'',self::FAILURES,true)){
                if(self::sameAttempt($recent,$incident['events'][1]??null))$recent=$incident['events'][1];
                $incident['latest_code']=self::code($recent['code']??null);
                $incident['response_code']=null;
            }elseif(($incident['last_seen']??null)!==($incident['first_seen']??null)){
                $incident['response_code']=null;
            }
        }
        $check=$probe['check']??null;
        // Keep past tests in the log without letting an old result hide a new registration.
        $result=self::inspect($trunk,$gateway,$engine,$incident,($probe['at']??0)>=time()-4?$check:null);
        $transport=match($trunk['transport']??'udp'){'udp'=>'UDP','tcp'=>'TCP','tls'=>'TLS',default=>'Unknown'};
        $port=filter_var($trunk['port']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>65535]]);
        $details=[
            'Saved transport'=>$transport.' · '.(self::on($trunk['provider_port_auto']??false)?'Automatic port':($port?'Port '.$port:'Invalid port')),
            'Registration'=>$result['registration_required']?'Required':'Off',
            'Gateway'=>str_replace('_',' ',strtoupper($result['state'])).($result['availability']==='unknown'?'':' · '.$result['availability'])
        ];
        if($result['retry_seconds']!==null)$details['Retry in']=$result['retry_seconds'].' s';
        if($result['response_code']!==null)$details['Latest code']=(string)$result['response_code'];
        if($check){
            $details['Last DNS check']=$check['dns'].(isset($check['target_count'])?' · '.$check['resolved_count'].' of '.$check['target_count']:'');
            $details['Connection test']=$check['connection'].' · '.gmdate('H:i:s',$probe['at']).' UTC';
            $tone=match($check['tone']){'success'=>'ok','warning'=>'warning',default=>'neutral'};
            $events[]=['at'=>gmdate('c',$probe['at']),'tone'=>$tone,'message'=>$check['message']];
        }
        usort($events,static fn($a,$b)=>strcmp($b['at'],$a['at']));
        $result['events']=array_slice($events,0,30);
        $result['details']=[];
        foreach($details as $label=>$value)$result['details'][]=compact('label','value');
        $result['checked_at']=gmdate('c');
        return $result;
    }
}
