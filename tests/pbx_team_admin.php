<?php
/** CLI fixture. Use a disposable PostgreSQL database; all rows are fictional. */
if (PHP_SAPI !== 'cli' || !getenv('OPENWEB_TEAM_ADMIN_TEST_DSN')) exit(2);

function uuid(): string {
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));
}

function is_uuid($value): bool {
    return is_string($value) && (bool)preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $value);
}

require_once __DIR__.'/../resources/classes/pbx_access_keys.php';
require_once __DIR__.'/../resources/classes/pbx_reseller.php';
require_once __DIR__.'/../resources/classes/pbx_team_admin.php';
define('PROJECT_ROOT', dirname(__DIR__));

$db = new PDO(getenv('OPENWEB_TEAM_ADMIN_TEST_DSN'), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'team_admin_test_'.bin2hex(random_bytes(5));
$db->exec('create schema '.$schema);
$db->exec('set search_path to '.$schema.',pg_catalog');
$query = static function (string $sql, array $args = []) use ($db): PDOStatement {
    $statement = $db->prepare($sql);
    $statement->execute($args);
    return $statement;
};
$checks = 0;
$check = static function (bool $result, string $description) use (&$checks): void {
    if (!$result) throw new RuntimeException($description);
    $checks++;
};
$refused = static function (callable $call, string $exception, string $description) use ($check): void {
    try {
        $call();
    } catch (Throwable $error) {
        $check($error instanceof $exception, $description.' yielded '.get_class($error).': '.$error->getMessage());
        return;
    }
    $check(false, $description.' was allowed');
};
$login = static function (string $user): void {
    $_SESSION = ['user_uuid' => $user, 'authorized' => true];
};

try {
    $db->exec(<<<'SQL'
        create table v_domains(domain_uuid uuid primary key,domain_enabled boolean not null default true);
        create table v_users(user_uuid uuid primary key,domain_uuid uuid not null,user_enabled boolean not null default true);
        create table v_groups(group_uuid uuid primary key,domain_uuid uuid,group_name text);
        create table v_permissions(permission_uuid uuid,permission_name text,application_name text,application_uuid uuid,permission_description text);
        create table v_group_permissions(group_permission_uuid uuid,group_uuid uuid,group_name text,domain_uuid uuid,permission_name text,permission_assigned boolean);
        create table v_user_groups(domain_uuid uuid,user_uuid uuid,group_uuid uuid);
        create table v_pbx_tenants(tenant_uuid uuid primary key,owner_user_uuid uuid,enabled boolean not null default true,created_at timestamptz default now());
        create table v_pbx_services(domain_uuid uuid primary key,tenant_uuid uuid not null);
        create table v_pbx_templates(template_uuid uuid primary key);
        create table v_extensions(domain_uuid uuid);
        SQL);
    foreach (['superadmin', 'tenant_admin', 'admin', 'unprivileged', 'reseller'] as $name) {
        $query('insert into v_groups values(?,null,?)', [uuid(), $name]);
    }
    $db->exec(file_get_contents(__DIR__.'/../app/pbx_reseller/resources/install.sql'));
    $migration = file_get_contents(__DIR__.'/../app/pbx_reseller/resources/team_admin.sql');
    $db->exec($migration);
    $db->exec($migration);
    foreach ([
        'superadmin'=>['pbx_service_view','pbx_tenant_manage'],
        'tenant_admin'=>['pbx_service_view'],
        'admin'=>['extension_edit','gateway_edit'],
        'reseller'=>['pbx_service_view','pbx_reseller_manage'],
    ] as $role=>$grants) {
        foreach ($grants as $permission) {
            $query('insert into v_group_permissions(group_uuid,group_name,permission_name,permission_assigned) select group_uuid,group_name,?,true from v_groups where group_name=?', [$permission,$role]);
        }
    }
    $domain = uuid();
    $otherDomain = uuid();
    foreach ([$domain,$otherDomain] as $id) $query('insert into v_domains(domain_uuid) values(?)', [$id]);
    $createUser = static function (string $role, string $domain) use ($query): string {
        $user = uuid();
        $query('insert into v_users(user_uuid,domain_uuid) values(?,?)', [$user,$domain]);
        $query('insert into v_user_groups(domain_uuid,user_uuid,group_uuid) select ?,?,group_uuid from v_groups where group_name=?', [$domain,$user,$role]);
        return $user;
    };
    $operator = $createUser('superadmin',$otherDomain);
    $owner = $createUser('tenant_admin',$domain);
    $outsider = $createUser('tenant_admin',$otherDomain);
    $administrator = $createUser('admin',$domain);
    $unprivileged = $createUser('unprivileged',$domain);
    $reseller = $createUser('reseller',$otherDomain);
    foreach ([$domain=>$owner,$otherDomain=>$outsider] as $id=>$tenantOwner) {
        $tenant = uuid();
        $query('insert into v_pbx_tenants(tenant_uuid,owner_user_uuid) values(?,?)', [$tenant,$tenantOwner]);
        $query('insert into v_pbx_services values(?,?)', [$id,$tenant]);
    }
    $query('insert into v_pbx_tenants(tenant_uuid,owner_user_uuid) values(?,?)', [uuid(),$reseller]);
    $login($operator);
    $team = new pbx_team_admin($db);
    $packages = new pbx_reseller($db);
    $plan = $packages->savePlan(['plan_name'=>'Standard Team','extension_limit'=>2,'team_tier'=>null]);
    $packages->policy(['hosted'=>true,'default_plan_uuid'=>$plan]);
    $query('insert into v_pbx_service_entitlements(domain_uuid,plan_uuid,extension_limit,concurrent_calls,billable) values(?,?,1,1,true)', [$domain,$plan]);
    $request = ['idempotency_key'=>'team-fixture-001','monthly_amount_cents'=>1,'currency'=>'ZAR'];
    $renderPanel = static function () use ($domain, $team, $packages): string {
        $services = [['enabled'=>true,'domain_uuid'=>$domain,'service_name'=>'Fixture <office>', 'tenant_name'=>'Fixture Tenant','domain_name'=>'fixture.invalid']];
        $teamAdmin = $team;
        $policy = $packages->policy();
        $csrf = static function (): void { echo '<input type="hidden" name="fixture_csrf" value="test">'; };
        $escape = static fn($value): string => htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');
        ob_start();
        require PROJECT_ROOT.'/app/pbx_reseller/team_admin_panel.php';
        return ob_get_clean();
    };

    $login($owner);
    $check(!$team->status($domain)['eligible'], 'Display name cannot classify a package');
    $refused(fn()=>$team->request($domain,$request), DomainException::class, 'Unclassified package request');
    $login($reseller);
    $refused(fn()=>$packages->savePlan(['plan_name'=>'Unapproved reseller package','team_tier'=>'standard']), DomainException::class, 'Reseller cannot classify package');
    $login($operator);
    $refused(fn()=>$packages->savePlan(['plan_name'=>'Unknown tier','team_tier'=>'custom']), InvalidArgumentException::class, 'Unknown Team tier');
    $packages->savePlan(['plan_uuid'=>$plan,'plan_name'=>'Standard Team','team_tier'=>'standard']);
    $packages->savePlan(['plan_uuid'=>$plan,'plan_name'=>'Updated Standard Team']);
    $login($owner);
    $status = $team->status($domain);
    $check($status['team_tier']==='standard' && $status['eligible_seats']===1 && !$status['eligible'], 'One allocated seat stays ineligible and omitted tier stays unchanged');
    $refused(fn()=>$team->request($domain,$request), DomainException::class, 'One-seat request');
    $query('update v_pbx_service_entitlements set extra_extensions=1,billable=false where domain_uuid=?', [$domain]);
    $check($team->status($domain)['eligible_seats']===0, 'Nonbillable allowance provides no paid seats');
    $query('update v_pbx_service_entitlements set billable=true,restore_hold=true where domain_uuid=?', [$domain]);
    $refused(fn()=>$team->request($domain,$request), DomainException::class, 'Request during restore');
    $query('update v_pbx_service_entitlements set restore_hold=false where domain_uuid=?', [$domain]);
    $entitlement = $query('select to_jsonb(e) from v_pbx_service_entitlements e where domain_uuid=?', [$domain])->fetchColumn();

    $login($administrator);
    $check($team->status($domain)['eligible'] && !$team->status($domain)['can_request'], 'PBX administrator sees availability and cannot order without billing rights');
    $refused(fn()=>$team->request($domain,$request), pbx_api_access_denied::class, 'PBX admin cannot request for the owner');
    $login($unprivileged);
    $refused(fn()=>$team->status($domain), pbx_api_access_denied::class, 'End user cannot see billing');
    $login($outsider);
    $refused(fn()=>$team->status($domain), pbx_api_access_denied::class, 'Other tenant cannot see billing');
    $refused(fn()=>$team->request($domain,$request), pbx_api_access_denied::class, 'Other tenant cannot request');
    $login($owner);
    $panel = $renderPanel();
    $check(str_contains($panel, 'value="team_admin_request"') && str_contains($panel, 'Fixture &lt;office&gt;') && !str_contains($panel, 'value="team_admin_approve"'), 'Owner UI shows escaped labels and only the request action');
    $pending = $team->request($domain,$request);
    $check($pending['monthly_amount_cents']===1000 && $pending['currency']==='USD' && $pending['eligible_seats']===2 && $pending['status']==='pending', 'Server fixes price, currency, and seat count');
    $check($team->request($domain,$request)['request_uuid']===$pending['request_uuid'], 'Request is idempotent');
    $check(!$team->status($domain)['can_request'] && !$team->status($domain)['active'], 'Pending add-on is inactive');
    $refused(fn()=>$team->request($domain,['idempotency_key'=>'duplicate-fixture']), DomainException::class, 'Duplicate live request');
    $decision = ['request_uuid'=>$pending['request_uuid'],'decision'=>'approve'];
    $refused(fn()=>$team->decide($domain,$decision+['billing_arranged'=>true]), pbx_api_access_denied::class, 'Owner cannot approve paid add-on');

    $login($operator);
    $panel = $renderPanel();
    $check(str_contains($panel, 'value="team_admin_approve"') && str_contains($panel, 'name="billing_arranged"'), 'Operator UI offers explicit billing confirmation for a pending request');
    $refused(fn()=>$team->decide($domain,$decision), InvalidArgumentException::class, 'Approve without arranged billing');
    $decision['billing_arranged'] = true;
    $refused(fn()=>$team->decide($otherDomain,$decision), OutOfBoundsException::class, 'Decision cannot act across PBX');
    $refused(fn()=>$team->request($domain,$request), DomainException::class, 'Reference cannot be claimed by another requester');
    $query('update v_pbx_service_entitlements set extra_extensions=0 where domain_uuid=?', [$domain]);
    $refused(fn()=>$team->decide($domain,$decision), DomainException::class, 'Approval rechecks minimum seats');
    $query('update v_pbx_service_entitlements set extra_extensions=1 where domain_uuid=?', [$domain]);
    $check($team->decide($domain,$decision)['status']==='approved' && $team->status($domain)['active'], 'Operator approval activates the add-on');
    $check($team->decide($domain,$decision)['status']==='approved', 'Operator approval can be retried');
    $check($query('select to_jsonb(e) from v_pbx_service_entitlements e where domain_uuid=?', [$domain])->fetchColumn()===$entitlement, 'Billing orders leave exact seat allowance and existing entitlements unchanged');
    $packages->policy(['hosted'=>false,'default_plan_uuid'=>$plan]);
    $check(!$team->status($domain)['active'], 'Self-hosting does not apply a hosted add-on');
    $packages->policy(['hosted'=>true,'default_plan_uuid'=>$plan]);
    $login($owner);
    $refused(fn()=>$team->cancel($domain,$decision), DomainException::class, 'Owner cannot cancel approved billing without provider');
    $login($operator);
    $decision['decision'] = 'cancel';
    $check($team->decide($domain,$decision)['status']==='cancelled' && $team->status($domain)['can_request'], 'Operator can end an approved add-on and allow a new request');
    $packages->savePlan(['plan_uuid'=>$plan,'plan_name'=>'Premium Team','team_tier'=>'premium']);
    $login($owner);
    $new = $team->request($domain,['idempotency_key'=>'team-fixture-002']);
    $check($new['team_tier']==='premium' && $team->cancel($domain,$new)['status']==='cancelled', 'Premium Team qualifies and owner can cancel a pending request');
    $check((int)$query("select count(*) from v_pbx_reseller_audit where event_type like 'team_admin_%'")->fetchColumn()===5, 'Audit records each committed transition exactly once');
    $check(count($team->status($domain)['features'])===10, 'All requested Admin features are listed');
    echo "Team Admin PostgreSQL fixture passed {$checks} checks.\n";
} finally {
    $db->exec('drop schema '.$schema.' cascade');
}
