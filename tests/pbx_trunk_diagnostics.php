<?php
/** Synthetic, single-gateway fixtures. No network access or customer data. */
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once dirname(__DIR__).'/resources/classes/pbx_trunk_diagnostics.php';
require_once dirname(__DIR__).'/resources/classes/pbx_trunk_readiness.php';
$checks=0;
$assert=static function(bool $pass, string $message) use (&$checks): void {
    if (!$pass) throw new RuntimeException($message);
    $checks++;
};
$id='fe3000ab-1de4-4567-890a-1b2c3d4e5f60';
$other='fe3000ab-1de4-4567-890a-1b2c3d4e5f61';
$trunk=['gateway_uuid'=>$id,'host'=>'secret.invalid','name'=>'secret','password'=>'secret','transport'=>'udp','provider_port_auto'=>true,'enabled'=>true,'auth_mode'=>'credentials','register'=>true];
$gateway=['gateway_uuid'=>$id,'enabled'=>'true','register'=>'true','has_username'=>true,'has_password'=>true];
$event=['failure_state'=>'FAILED','gateway_uuid'=>$id,'response_code'=>'503','first_seen'=>gmdate('c',time()-5000),'last_seen'=>gmdate('c'),'resolved_at'=>null,'phrase'=>'secret'];
$xml=static fn(string $state='FAIL_WAIT',string $availability='DOWN',string $retry='24s')=>
    "<gateway><name>$id</name><state>$state</state><status>$availability</status><retry>$retry</retry><username>secret</username><passwd>secret</passwd></gateway>";
$commands=[];
$check=static function(mixed $answer, array $settings=[], array $native=[], ?array $history=null, ?array $probe=null) use ($trunk,$gateway,$id,&$commands,$assert): array {
    $commands=[];
    $engine=static function($command) use (&$commands,$answer) {
        $commands[]=$command;
        if ($answer instanceof Throwable) throw $answer;
        return is_array($answer) ? $answer[count($commands)-1] : $answer;
    };
    $r=pbx_trunk_diagnostics::inspect($settings+$trunk,$native+$gateway,$engine,$history,$probe);
    $data=json_encode($r,JSON_THROW_ON_ERROR);
    $assert(!str_contains($data,'secret') && !str_contains($data,$id) && !str_contains($data,'<gateway') && $r['calls_verified']===false,'Unsafe diagnostic output');
    return $r;
};
$sample="<gateway><name>$id</name><state>FAIL_WAIT</state><status>DOWN</status><retry>24s</retry></gateway>";
$assert(pbx_trunk_readiness::gatewayState($sample,$id)===['state'=>'FAIL_WAIT','availability'=>'DOWN'],'Readiness parser on named gateway');
$r=$check($sample,history:$event);
$assert($r['state']==='FAIL_WAIT' && $r['tone']==='error' && $r['availability']==='DOWN' && $r['retry_seconds']===24 && $r['response_code']===503,'Live PBX retry');
$assert(str_contains($r['message'],'503') && str_contains($r['next_step'],'UDP') && str_contains($r['next_step'],'SRV'),'Automatic provider guidance');
$assert($commands===['sofia xmlstatus gateway '.$id],'Expected only the selected local gateway');
$r=$check(['Invalid Gateway!',str_replace($id,strtoupper($id),$xml('REGED','UP'))],history:$event);
$assert($commands===['sofia xmlstatus gateway '.$id,'sofia xmlstatus gateway '.strtoupper($id)],'Targeted uppercase compatibility');
$assert($r['tone']==='ok' && $r['response_code']===null && $r['retry_seconds']===null && str_contains($r['next_step'],'audio'),'Registration never verifies a call');
$r=$check(['Invalid Gateway!','Invalid Gateway!']);
$assert($r['state']==='not_loaded','Explicit unloaded gateway');
foreach (['-ERR secret',new RuntimeException('secret'),false,''] as $response) {
    $r=$check($response,history:$event);
    $assert($r['state']==='unavailable' && $r['response_code']===null && count($commands)===1,'No engine or provider attribution on read failure');
}
foreach (['invalid','<gateway><state>REGED</state></gateway>','<gateway><name>'.$id.'</name><state>REGED</state><state>FAILED</state></gateway>',str_repeat('x',262145),
    '<gateway name="'.$other.'"><state>REGED</state></gateway>',str_replace($id,$other,$xml()),
    '<gateways>'.$xml().$xml('REGED','UP').'</gateways>',str_replace('<gateway>','<gateway name="'.$other.'">',$xml()),
    '<!DOCTYPE gateway [<!ENTITY injected SYSTEM "file:///not-a-valid-path">]><gateway><state>&injected;</state></gateway>',
    '<gateway><name>'.$id.'</name><state>secret</state></gateway>','<gateway><name>'.$id.'</name><state><nested>REGED</nested></state></gateway>'] as $response) {
    $r=$check($response,history:$event);
    $assert($r['state']==='unknown' && $r['response_code']===null && $r['availability']==='unknown','Reject malformed or mismatched engine output');
}
$r=$check('<gateway name="'.$id.'"><state>REGED</state><status>UP</status></gateway>');
$assert($r['tone']==='ok','Name attribute variant');
$r=$check('<gateway><name>'.$id.'</name><state>TRYING</state><status>secret</status></gateway>',history:$event);
$assert($r['availability']==='unknown' && $r['tone']==='neutral' && $r['response_code']===null,'Named gateway, registration in progress');
foreach (['secret','-4s','999999s','24s extra'] as $retry) {
    $assert($check($xml(retry:$retry))['retry_seconds']===null,'Unexpected retry text');
}
foreach ([$id."\nstatus",$other,'',str_replace('-',' ',$id)] as $bad) {
    $r=$check($xml(),['gateway_uuid'=>$bad]);
    $assert($r['state']==='missing' && !$commands,'No engine access for a mismatched or invalid gateway');
}
$bad=str_replace('-',' ',$id);
$r=$check($xml(),['gateway_uuid'=>$bad],['gateway_uuid'=>$bad]);
$assert($r['state']==='missing' && !$commands,'Strict command input');
foreach ([['enabled'=>'f'],['paused'=>true]] as $disabled) {
    $r=$check($xml(),native:$disabled,history:$event);
    $assert(!$commands && $r['tone']==='neutral' && $r['response_code']===null,'Disabled and paused gateway states');
}
$r=$check($xml(),['enabled'=>false],history:$event);
$assert(!$commands && $r['state']==='disabled','Disabled saved trunk');
$r=$check($xml('NOREG','UP'),['auth_mode'=>'ip'],['register'=>'false','has_username'=>false,'has_password'=>false],$event);
$assert(!$r['registration_required'] && $r['tone']==='neutral' && str_contains($r['message'],'IP authentication') && $r['response_code']===null,'IP authentication');
$r=$check($xml('NOREG'),['auth_mode'=>'ip'],['register'=>false]);
$assert($r['tone']==='error' && str_contains($r['status'],'down'),'Non-registering gateway reported down');
$r=$check($xml('NOREG','UP'),native:['register'=>false,'has_password'=>false]);
$assert($r['status']==='Credentials missing','Digest authentication without registration');
$r=$check($xml('NOREG','UP'));
$assert($r['status']==='Registration inactive','Saved registration mode and gateway disagree');
$r=$check($xml('REGED','DOWN'));
$assert($r['tone']==='warning' && str_contains($r['status'],'Registered'),'Registered gateway reported down');
$r=$check($xml(),['register_proxy'=>'secret.invalid:5060'],history:['latest_code'=>'408']+$event);
$assert($r['response_code']===408 && str_contains($r['message'],'timed out') && str_contains($r['next_step'],'proxy'),'Latest timeout and proxy guidance');
foreach ([['resolved_at'=>gmdate('c')],['gateway_uuid'=>$other],['last_seen'=>gmdate('c',time()-3600)],['failure_state'=>'REGED'],['response_code'=>'408 secret'],['response_code'=>200]] as $bad) {
    $r=$check($xml(),history:$bad+$event);
    $assert($r['response_code']===null && !str_contains($r['message'],'503'),'Historical, malformed and wrong-gateway evidence excluded');
}
$r=$check($xml('TIMEOUT'),['provider_port_auto'=>false,'port'=>5060],history:['response_code'=>908]+$event);
$assert(str_contains($r['message'],'PBX timeout 908') && !str_contains($r['message'],'SIP 908') && str_contains($r['next_step'],'5060'),'Internal timeout distinct from SIP code');
foreach ([401,407] as $code) {
    $challenge=pbx_trunk_diagnostics::failure($code,'TRYING');
    $rejected=pbx_trunk_diagnostics::failure($code,'FAILED');
    $assert($challenge['tone']==='neutral' && str_contains($challenge['message'],'challenge') && $rejected['tone']==='error','Authentication challenge and failed attempt');
}
foreach ([400,403,404,408,423,429,480,500,502,503,504,603] as $code) {
    $failure=pbx_trunk_diagnostics::failure($code,'FAILED');
    $assert($failure['tone']==='error' && str_contains($failure['message'],(string)$code) && !empty($failure['next_step']),'Numeric registration guidance');
}
$r=$check($xml('REGED','UP'),probe:['dns'=>'Failed','message'=>'secret']);
$assert($r['state']==='REGED' && $r['status']==='DNS lookup failed' && str_contains($r['message'],'active'),'DNS distinct from active registration');
$r=$check($xml('FAIL_WAIT'),probe:['dns'=>'Failed','failed_target'=>'Registration proxy']);
$assert(str_contains($r['message'],'registration proxy'),'Independent proxy failure guidance');
$r=$check($xml('FAIL_WAIT'),probe:['dns'=>'Failed','failed_target'=>'secret']);
$assert(str_contains($r['message'],'provider server'),'No untrusted target names');
foreach (['tcp','tls'] as $type) {
    $r=$check($xml(),['transport'=>$type],probe:['connection'=>'Failed','message'=>'secret']);
    $assert($r['status']===strtoupper($type).' check failed','Saved transport check');
}
$r=$check($xml(),history:$event,probe:['dns'=>'Found','connection'=>'TCP connected','message'=>'secret']);
$assert($r['response_code']===503 && $r['tone']==='error','Connected transport does not override registration failure');
$at=time();
$incident=['events'=>[['at'=>$at,'state'=>'FAILED','code'=>401,'text'=>'secret']], 'last_seen'=>gmdate('c',$at)]+$event;
$report=static fn($history,$state='FAIL_WAIT',$probe=null)=>pbx_trunk_diagnostics::report(
    $trunk,$gateway,fn()=>$xml($state,$state==='REGED'?'UP':'DOWN'),$history,$probe);
$r=$report($incident);
$assert($r['response_code']===401&&str_contains($r['message'],'401'),'Most recent attempt before first cause');
$assert(count($r['events'])===2&&str_contains($r['events'][1]['message'],'503'),'Preserve earlier incident');
$assert(!str_contains(json_encode($r),'secret'),'No raw log values');
$assert($report($event)['response_code']===null,'Earlier code cannot describe a later retry');
$assert($report($incident,'REGED')['status']==='Registered','Recovery overrides previous failures');
$assert($report(['gateway_uuid'=>$other]+$incident)['events']===[],'No events from another gateway');
$assert($report(['last_seen'=>gmdate('c',$at-960)]+$incident)['response_code']===null,'No stale events as new failures');
$probe=['at'=>$at,'check'=>['dns'=>'Failed','tone'=>'warning','message'=>'DNS failed','connection'=>'Blocked by DNS']];
$assert($report($incident,'FAIL_WAIT',$probe)['status']==='DNS lookup failed','Manual result');
$probe['at']-=20;
$assert($report($incident,'REGED',$probe)['status']==='Registered','Earlier manual error cannot mask recovery');
$assert(count($report(['events'=>array_fill(0,30,$incident['events'][0])]+$incident,'REGED',$probe)['events'])===30,'Bounded log including probes');
$pair=[['at'=>$at,'state'=>'FAIL_WAIT','code'=>null],['at'=>$at-1,'state'=>'FAILED','code'=>904]];
$r=$report(['events'=>$pair]+$incident);
$assert($r['response_code']===904&&str_contains($r['message'],'PBX 904')&&!str_contains($r['message'],'SIP 904'),'Separate engine challenge error from carrier SIP codes');
$assert(count($r['events'])===2&&str_contains($r['events'][0]['message'],'challenge'),'One failure per retry');
$pair[1]['at']=$at-15;
$assert($report(['events'=>$pair]+$incident)['response_code']===null,'Unrelated failure cannot override a later retry');
echo "Passed $checks SIP diagnostics checks.\n";
