<?php
require_once __DIR__.'/../resources/classes/pbx_phone_health.php';
require_once __DIR__.'/../resources/classes/pbx_system_health.php';
require_once __DIR__.'/../resources/classes/pbx_provider_health_evidence.php';

function is_uuid($id) {
    return is_string($id) && preg_match('/^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$/Di',$id)===1;
}
function check(bool $ok,string $case): void {
    if (!$ok) throw new RuntimeException($case);
}
$now=1764000000;
$time=static fn(int $offset)=>gmdate('c',$now+$offset);
foreach ([[-119,true,'success'],[-120,true,'unavailable'],[80,true,'unavailable'],[-10,false,'warning']] as [$offset,$available,$expected]) {
    check(pbx_system_health::observer(['checked_at'=>$time($offset),'available'=>$available],$now)['state']===$expected,'Phone freshness');
}
foreach ([[null,'unavailable'],[['expires_at'=>$now,'trusted'=>true],'danger'],
    [['expires_at'=>$now+30*86400,'trusted'=>false],'danger'],[['expires_at'=>$now+14*86400,'trusted'=>true],'warning'],
    [['expires_at'=>$now+14*86400+1,'trusted'=>true],'success']] as [$cert,$expected]) {
    check(pbx_system_health::certificate($cert,$now)['state']===$expected,'Certificate status');
}
$gib=1073741824;
foreach ([[false,'unavailable'],[0,'danger'],[4*$gib,'warning'],[8*$gib,'success']] as [$free,$expected]) {
    check(pbx_system_health::storage('state-storage','System storage',$free,10*$gib)['state']===$expected,'Disk condition');
}
$backup=['enabled'=>true,'state'=>'ready','updated_at'=>$time(-600),'completed_at'=>$time(-3600),'remote_status'=>'uploaded'];
foreach ([[[],'success'],[['enabled'=>false],'disabled'],[['state'=>'failed'],'danger'],
    [['state'=>'checking','updated_at'=>$time(-599)],'success'],[['state'=>'checking'],'warning'],
    [['completed_at'=>$time(-29*3600)],'warning'],[['remote_status'=>'failed'],'warning']] as [$changes,$expected]) {
    check(pbx_system_health::backupState($changes+$backup,$now)['state']===$expected,'Backup state');
}
check(pbx_system_health::backupState(null,$now)['state']==='unavailable','Missing backup monitor');
check(pbx_system_health::certificateHost('pbx.example.test','portal.example.test','PORTAL.EXAMPLE.TEST:443')==='portal.example.test','Shared portal certificate host');
check(pbx_system_health::certificateHost('pbx.example.test','portal.example.test','another.example.test')==='pbx.example.test','Ignore unrelated host headers');
echo "23 system health checks passed.\n";

$socket=getenv('OWPBX_HEALTH_TEST_SOCKET');
if (!$socket) return;
check(str_starts_with($socket,'/var/tmp/owpbx-132-health-') && !str_contains($socket,';'),'Dedicated local test socket required');
$db=new PDO('pgsql:host='.$socket.';port=55432;dbname=postgres','postgres',null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("create temporary table v_domains(domain_uuid uuid primary key,domain_enabled text);
create temporary table v_extensions(extension_uuid uuid primary key);
create temporary table v_gateways(gateway_uuid uuid primary key,domain_uuid uuid references v_domains,enabled text);
create temporary table v_pbx_services(domain_uuid uuid,tenant_uuid uuid);
create temporary table v_pbx_tenants(tenant_uuid uuid,enabled boolean);");
$db->exec(str_replace('CREATE TABLE IF NOT EXISTS','CREATE TEMPORARY TABLE IF NOT EXISTS',
    file_get_contents(__DIR__.'/../app/pbx_setup/resources/phone_health.sql')));
$gateway='00000000-0000-0000-0000-000000000101';
$other='00000000-0000-0000-0000-000000000102';
$one='00000000-0000-0000-0000-000000000201';
$two='00000000-0000-0000-0000-000000000202';
$db->exec("insert into v_domains values ('$one','true'),('$two','true');
insert into v_gateways values ('$gateway','$one','true'),('$other','$two','false');");
$event=['Event-Subclass'=>'sofia::gateway_state','Gateway'=>$gateway,'State'=>'FAILED','Status'=>'503','Phrase'=>'not retained'];
$accept=static fn(array $change=[])=>pbx_provider_health_evidence::accept($db,$change+$event);
check(!$accept(['State'=>'TRYING','Status'=>'401']),'Challenge');
check(!$accept(['Gateway'=>$other]),'Disabled gateway');
check(!$accept(['Gateway'=>'00000000-0000-0000-0000-000000000103']),'Unknown gateway');
check($accept(),'Provider failure observed');
check($accept(['State'=>'FAIL_WAIT','Status'=>'408']),'Second report');
$first=pbx_provider_health_evidence::forDomain($db,$one)[$gateway];
check((int)$first['response_code']===503 && $first['failure_state']==='FAILED' && $first['resolved_at']===null,'Original cause');
check(pbx_provider_health_evidence::forDomain($db,$two)===[],'Tenant isolation');
check($accept(['State'=>'REGED','Status'=>'200']),'Provider recovery');
$closed=pbx_provider_health_evidence::forDomain($db,$one)[$gateway];
check((int)$closed['response_code']===503 && $closed['first_seen']===$first['first_seen'] && $closed['resolved_at']!==null,'Recovery keeps original cause');
check(!$accept(['State'=>'REGED','Status'=>'200']),'Duplicate recovery');
check($accept(['Status'=>'908']),'Subsequent timeout');
$next=pbx_provider_health_evidence::forDomain($db,$one)[$gateway];
check((int)$next['response_code']===908 && $next['resolved_at']===null,'New episode state');
check(!isset($next['Phrase']) && !isset($next['phrase']),'Provider text excluded');
echo "13 provider evidence checks passed in private PostgreSQL.\n";
