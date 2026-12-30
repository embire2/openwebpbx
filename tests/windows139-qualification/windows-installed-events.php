<?php
/** Use a fresh runner's installed connection. Only synthetic rows in session-local tables. */
if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY !== 'Windows' ||
    getenv('GITHUB_ACTIONS') !== 'true' || getenv('GITHUB_REF_NAME') !== 'windows-qa-1.0.39') exit(2);
require 'C:/OpenWebPBX/web/resources/require.php';
require_once 'C:/OpenWebPBX/web/app/event_guard/resources/interfaces/event_guard_interface.php';

$check = static function(bool $passed, string $failure): void {
    if (!$passed) throw new RuntimeException($failure);
};
$check(pbx_did_routes::VERSION === '1.0.24' && pbx_trunk_routes::VERSION === '1.0.24', 'Admin version mismatch.');
$db = $database->db;
$check($db->query('select current_database()')->fetchColumn() === 'fusionpbx', 'Expected the installed database.');
$stream = new pbx_windows_health_stream();
try {
    // Verify the live local subscription handshake. No messages are injected into the service.
    $stream->connect();
} finally {
    $stream->close();
}
$firewall = new class implements event_guard_interface {
    public int $calls = 0;
    public function block_add(string $ip_address,string $filter): bool { $this->calls++; return false; }
    public function block_delete(string $ip_address,string $filter): bool { $this->calls++; return false; }
    public function block_exists(string $ip_address,string $filter): bool { $this->calls++; return false; }
};
$guard = new pbx_windows_event_guard($db, $firewall);
$db->beginTransaction();
try {
    $check((bool)$db->query("select exists(select 1 from pg_constraint where conrelid='public.v_pbx_user_minutes'::regclass
         and conname='openweb_user_minutes_pool_v2' and convalidated)")->fetchColumn(), 'Shared allowance constraint missing.');
    $db->exec("create temporary table v_domains(domain_uuid uuid primary key,domain_enabled text);
      create temporary table v_gateways(gateway_uuid uuid primary key,domain_uuid uuid,enabled text);
      create temporary table v_pbx_services(domain_uuid uuid,tenant_uuid uuid);
      create temporary table v_pbx_tenants(tenant_uuid uuid,enabled boolean);
      create temporary table v_pbx_phone_health_provider_failures (like public.v_pbx_phone_health_provider_failures including all);
      set local search_path to pg_temp,pg_catalog");
    $domain=uuid(); $gateway=uuid(); $foreign=uuid();
    $db->prepare("insert into v_domains values(?,'true')")->execute([$domain]);
    $db->prepare("insert into v_gateways values(?,?,'true')")->execute([$gateway,$domain]);
    $event=['Event-Subclass'=>'sofia::gateway_state','Gateway'=>$gateway,'State'=>'FAIL_WAIT','Status'=>'904',
        'Phrase'=>'private-fixture','Authorization'=>'private-fixture'];
    $consume=static fn(array $changes=[])=>$guard->consume($changes+$event);
    $lookup=static fn()=>pbx_provider_health_evidence::forGateway($db,$domain,$gateway);
    $check($consume(['State'=>'TRYING'])===['status'=>'ignored'] && $lookup()===null, 'Unexpected challenge incident.');
    $check($consume()===['status'=>'observed'], 'Missing PBX 904.');
    $first=$lookup();
    $check($first['response_code']===null && $first['events'][0]['code']===904, 'PBX code recorded as SIP.');
    $check($consume(['State'=>'FAILED','Status'=>'403'])===['status'=>'observed'], 'Missing provider failure.');
    $check($consume(['State'=>'REGED','Status'=>'200'])===['status'=>'observed'], 'Missing recovery.');
    $closed=$lookup();
    $check($closed['resolved_at']!==null && (int)$closed['response_code']===403 &&
        array_column($closed['events'],'state')===['REGED','FAILED','FAIL_WAIT'], 'Unexpected event history.');
    $check(pbx_provider_health_evidence::forGateway($db,$foreign,$gateway)===null, 'Foreign evidence exposed.');
    $check(!str_contains(json_encode($closed,JSON_THROW_ON_ERROR),'private-fixture') && $firewall->calls===0, 'Sensitive fields or firewall action.');
} finally {
    if ($db->inTransaction()) $db->rollBack();
}
echo "PASS local FreeSWITCH subscription and isolated PostgreSQL registration events\n";
