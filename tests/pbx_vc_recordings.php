<?php
// Run with a disposable PostgreSQL database and the project's VC migration.
require dirname(__DIR__) . '/resources/classes/pbx_vc_recordings.php';
require dirname(__DIR__) . '/resources/classes/pbx_paths.php';

function uuid(): string {
    return sprintf('%s-%s-4%s-a%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)),
        bin2hex(random_bytes(2))[0].bin2hex(random_bytes(1)), bin2hex(random_bytes(2))[0].bin2hex(random_bytes(1)),
        bin2hex(random_bytes(6)));
}
function is_uuid(string $id): bool {
    return (bool)preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $id);
}
function check(bool $condition, string $description): void {
    if (!$condition) {
        throw new RuntimeException($description);
    }
    echo "$description\n";
}
class config {
    public static function load(): self { return new self(); }
    public function get(string $name, mixed $default = null): mixed {
        return match ($name) {
            'switch.recordings.dir' => getenv('TEST_RECORDINGS_ROOT'),
            'openweb.public_host' => 'pbx.example.test',
            default => $default,
        };
    }
}
class pbx_tenant_domains {
    public static function url(PDO $db, string $domain): string { return 'https://pbx.example.test'; }
    public static function hostname(string $host): string { return strtolower($host); }
    public static function requestDomain(PDO $db): string { return ''; }
}

$db = new PDO('pgsql:dbname=' . getenv('PGDATABASE') . ';host=' . getenv('PGHOST') . ';port=' . getenv('PGPORT'),
    getenv('PGUSER'), '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TEMP TABLE v_domains (domain_uuid uuid PRIMARY KEY, domain_name text, domain_enabled boolean);
    CREATE TEMP TABLE v_pbx_tenants(tenant_uuid uuid PRIMARY KEY, enabled boolean);
    CREATE TEMP TABLE v_pbx_services(domain_uuid uuid, tenant_uuid uuid);
    CREATE TEMP TABLE v_xml_cdr(xml_cdr_uuid uuid PRIMARY KEY, domain_uuid uuid, domain_name text,
         caller_id_number text, destination_number text, end_stamp timestamptz, record_path text,
         record_name text, record_length numeric);
    CREATE TEMP TABLE v_email_queue(email_queue_uuid uuid PRIMARY KEY, domain_uuid uuid,
         hostname text,email_date timestamptz,email_to text,email_subject text,email_body text,
         email_status text, insert_date timestamptz);');
$schema = file_get_contents(dirname(__DIR__) . '/app/pbx_vc_recordings/resources/install.sql');
$schema = str_replace('CREATE TABLE', 'CREATE TEMP TABLE', $schema);
$db->exec($schema);
$db->exec($schema);
check(pbx_vc_recordings::ready($db), 'Migration is ready after replay');
$root = getenv('TEST_RECORDINGS_ROOT');
$dom = [];
foreach (['one', 'two'] as $name) {
    $dom[$name] = uuid();
    $db->prepare('INSERT INTO v_domains VALUES (?, ?, true)')->execute([$dom[$name], "$name.example.test"]);
    mkdir("$root/$name.example.test/vc-recordings", 0700, true);
}
pbx_vc_recordings::saveEmail($db, $dom['one'], 'recordings@example.test');
$db->exec("UPDATE v_pbx_vc_recording_settings SET changed_at=now()-interval '1 hour'");
try {
    pbx_vc_recordings::saveEmail($db, $dom['one'], "bad\r\naddress@example.test");
    check(false, 'Rejected a malformed address');
} catch (InvalidArgumentException) {
    check(true, 'Rejected a malformed address');
}
$add = static function (string $name, string $age, bool $vc = true) use ($dom, $root, $db): array {
    $id = uuid();
    $realm = "$name.example.test";
    $dir = $root . '/' . $realm . ($vc ? '/vc-recordings' : '/archive');
    if (!is_dir($dir)) mkdir($dir, 0700);
    $file = "$dir/$id.wav";
    file_put_contents($file, str_repeat('a', 128));
    $db->prepare("INSERT INTO v_xml_cdr VALUES(?, ?, ?, '100', '200', now()-CAST(? AS interval), ?, ?, 10)")
        ->execute([$id, $dom[$name], $realm, $age, $dir, "$id.wav"]);
    return [$id, $file];
};
[$id, $file] = $add('one', '10 minutes');
[$expiredId, $expiredFile] = $add('one', '168 hours 1 minute');
[, $normal] = $add('one', '8 days', false);
[$other, $otherFile] = $add('two', '5 minutes');
$before = pbx_vc_recordings::listing($db, $dom['one'], 0, 25);
check(count($before) === 1 && $before[0]['recording_uuid'] === $id, 'VC list excludes expired, user and other PBX recordings');
check(pbx_vc_recordings::audio($db, $dom['one'], $id) === $file, 'PBX playback resolves expected audio');
check(pbx_vc_recordings::audio($db, $dom['two'], $id) === null, 'Another PBX cannot retrieve this audio');
check(pbx_vc_recordings::audio($db, $dom['one'], $expiredId) === null, 'Expired call refused before cleanup');
pbx_vc_recordings::maintain($db);
pbx_vc_recordings::maintain($db);
$mails = $db->query('SELECT * FROM v_email_queue')->fetchAll(PDO::FETCH_ASSOC);
check(count($mails) === 1 && $mails[0]['email_to'] === 'recordings@example.test', 'Mail queued once for the configured PBX');
$body = $mails[0]['email_body'];
check(str_contains($body, '<audio controls') && str_contains($body, '>Play recording</a>'), 'Email has a player and browser fallback');
preg_match('/token=([a-f0-9]{64})/', $body, $token);
$_SERVER['HTTP_HOST'] = 'pbx.example.test';
check(pbx_vc_recordings::shared($db, $token[1]) === [$file, $id], 'Emailed link plays without an account');
check(pbx_vc_recordings::shared($db, str_repeat('d', 64)) === null, 'An unknown link is rejected');
$_SERVER['HTTP_HOST'] = 'unrelated.example.test';
check(pbx_vc_recordings::shared($db, $token[1]) === null, 'Media is unavailable on unrelated host');
$_SERVER['HTTP_HOST'] = 'pbx.example.test';
clearstatcache();
check(!file_exists($expiredFile) && is_file($normal) && is_file($otherFile), 'Retention removes expired VC media only');
pbx_vc_recordings::saveEmail($db, $dom['one'], 'recordings@example.test');
check(pbx_vc_recordings::shared($db, $token[1]) !== null, 'Saving the same address retains links');
pbx_vc_recordings::saveEmail($db, $dom['one'], '');
check(pbx_vc_recordings::shared($db, $token[1]) === null, 'Disabling email revokes links immediately');
check(pbx_vc_recordings::audio($db, $dom['one'], $id) === $file, 'Disabling email preserves administrator playback');
