<?php
/** Front-desk acceptance against an explicitly named disposable PostgreSQL database. */
if (PHP_SAPI !== 'cli') exit(2);

function is_uuid(mixed $value): bool {
    return is_string($value) && preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D', $value) === 1;
}
function uuid(): string {
    return bin2hex(random_bytes(4)).'-'.bin2hex(random_bytes(2)).'-4'.substr(bin2hex(random_bytes(2)),1).'-a'.substr(bin2hex(random_bytes(2)),1).'-'.bin2hex(random_bytes(6));
}
function permission_exists(string $name): bool { return !empty($_SESSION['permissions'][$name]); }
class settings { public static function clear_cache(): void {} }
class cache { public function delete(string $key): void {} }

$root = dirname(__DIR__);
foreach (['pbx_setup','pbx_tenants','pbx_departments','pbx_staff_access','pbx_staff_accounts','pbx_operations','pbx_hotel_minibar','pbx_access_keys','pbx_account_api','token'] as $class) {
    require $root.'/resources/classes/'.$class.'.php';
}
class pbx_paths { public static function host(): string { return 'test-hotel.invalid'; } }

$socket = $argv[1] ?? '';
if (!preg_match('~^/tmp/openweb-hotel-desk-pg\.[A-Za-z0-9]+/socket$~D', $socket) || !is_dir($socket) || is_link($socket)) {
    throw new RuntimeException('Supply the isolated fixture Unix socket.');
}
$db = new PDO('pgsql:host='.$socket.';port=55587;dbname=openweb_hotel_desk_fixture', 'postgres', null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if ($db->query("select current_database()='openweb_hotel_desk_fixture' and inet_server_addr() is null")->fetchColumn() !== true) {
    throw new RuntimeException('The named local PostgreSQL fixture is required.');
}
$schema = 'hotel_desk_'.bin2hex(random_bytes(6));
$db->exec('create schema '.$schema.';set search_path to '.$schema);
$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) throw new RuntimeException($message);
    $checks++;
};
$query = static function (string $sql, array $params = []) use ($db): PDOStatement {
    $statement = $db->prepare($sql); $statement->execute($params); return $statement;
};
$refuse = static function (callable $action, string $exception, string $message) use ($check, $db): void {
    try { $action(); } catch (Throwable $error) {
        if (!$error instanceof $exception) throw $error;
        $check(!$db->inTransaction(), $message);
        return;
    }
    $check(false, $message);
};
try {
    $db->exec(<<<'SQL'
create table v_domains(domain_uuid uuid primary key,domain_name text,domain_enabled boolean);
create table v_pbx_restore(domain_uuid uuid primary key,config jsonb);
create table v_users(user_uuid uuid primary key,domain_uuid uuid,username text,user_email text,password text,user_enabled boolean,user_type text);
create table v_user_groups(user_group_uuid uuid primary key,group_uuid uuid,domain_uuid uuid,user_uuid uuid,group_name text);
create table v_groups(group_uuid uuid primary key,domain_uuid uuid,group_name text);
create table v_group_permissions(group_uuid uuid,permission_name text,permission_assigned boolean);
create table v_extensions(extension_uuid uuid primary key,domain_uuid uuid,number_alias text,enabled boolean);
create table v_pbx_tenants(tenant_uuid uuid primary key,home_domain_uuid uuid,owner_user_uuid uuid,enabled boolean);
create table v_pbx_services(tenant_uuid uuid,domain_uuid uuid);
create table v_pbx_staff_roles(staff_role_uuid uuid primary key,domain_uuid uuid,user_uuid uuid,extension_uuid uuid,department_id text,
 role text check(role in ('user','receptionist','supervisor','department_admin','manager','owner')),
 enabled boolean default true,updated_at timestamptz default now(),unique(domain_uuid,user_uuid,department_id));
create table v_pbx_staff_invites(invite_uuid uuid primary key,domain_uuid uuid,user_uuid uuid,token_hash text,expires_at timestamptz,consumed_at timestamptz);
create table v_pbx_staff_audit(audit_uuid uuid primary key,domain_uuid uuid,actor_uuid uuid,action text,target text,result text);
create table v_voicemails(voicemail_uuid uuid primary key,domain_uuid uuid,greeting_id integer,voicemail_password text,voicemail_tutorial boolean);
create table v_voicemail_messages(voicemail_message_uuid uuid primary key,domain_uuid uuid,voicemail_uuid uuid);
create table v_pbx_media(media_uuid uuid primary key,domain_uuid uuid,owner_number text,category text);
SQL);
    $db->exec(file_get_contents($root.'/app/pbx_setup/resources/jobs.sql'));
    $a = uuid(); $b = uuid(); $admin = uuid(); $group = uuid();
    $query("insert into v_groups(group_uuid,group_name) values (?,'openweb_staff')",[$group]);
    $users = [];
    foreach ([$a,$b] as $domain) {
        $query('insert into v_domains values (?,?,true)', [$domain,$domain.'.invalid']);
        $tenant = uuid();
        $query('insert into v_pbx_tenants values (?,?,?,true)', [$tenant,$domain,$domain === $a ? $admin : uuid()]);
        $query('insert into v_pbx_services values (?,?)', [$tenant,$domain]);
        $departmentMembers = ['east'=>[],'west'=>[]];
        $config = ['timezone'=>'Africa/Johannesburg','users'=>[],'departments'=>[]];
        foreach (['100'=>['east'],'101'=>['east'],'102'=>['west'],'103'=>['east','west'],
                  '200'=>['east'],'201'=>['east'],'202'=>['east'],'203'=>['east']] as $key=>$departments) {
            $number = (string)$key;
            $extension = uuid(); $mailbox = uuid();
            $query("insert into v_extensions values (?,?,?,true)", [$extension,$domain,$number]);
            $config['users'][$number] = ['number'=>$number,'name'=>'Phone '.$number,'extension_uuid'=>$extension,'enabled'=>true,'voicemail_uuid'=>$mailbox,'greeting_id'=>'previous'];
            $users[$domain][$number] = $config['users'][$number];
            foreach ($departments as $dept) $departmentMembers[$dept][] = ['number'=>$number];
            $query("insert into v_voicemails values (?,?,1,'previous',false)", [$mailbox,$domain]);
        }
        foreach ($departmentMembers as $dept=>$members) $config['departments'][] = ['number'=>$dept,'name'=>ucfirst($dept),'members'=>$members];
        $query('insert into v_pbx_restore values (?,?::jsonb)', [$domain,json_encode($config,JSON_THROW_ON_ERROR)]);
    }
    $query("insert into v_pbx_hotel_rooms(domain_uuid,number,room_name,guest_name,occupied,checked_in_at)
        values (?,'100','East 100','Previous Guest',true,now()-interval '1 day')", [$a]);
    foreach (['101'=>'East 101','102'=>'West 102','103'=>'Shared 103'] as $number=>$name) {
        $query('insert into v_pbx_hotel_rooms(domain_uuid,number,room_name) values (?,?,?)', [$a,$number,$name]);
    }
    $query("insert into v_pbx_hotel_rooms(domain_uuid,number,room_name) values (?,'100','Foreign room')", [$b]);
    $recentJob = uuid(); $oldJob = uuid();
    $query("insert into v_pbx_jobs(job_uuid,domain_uuid,kind,target_number,state,created_at,request_key)
        values (?,?,'wakeup','100','failed',now(),?), (?,?,'wakeup','100','failed',now()-interval '2 days',?)",
        [$recentJob,$a,$recentJob,$oldJob,$a,$oldJob]);
    $sql = file_get_contents($root.'/app/pbx_setup/resources/hotel-front-desk.sql');
    $db->exec($sql);
    $stay = $query("select stay_uuid from v_pbx_hotel_rooms where domain_uuid=? and number='100'",[$a])->fetchColumn();
    $db->exec($sql);
    $check(is_uuid($stay) && $query("select stay_uuid from v_pbx_hotel_rooms where domain_uuid=? and number='100'",[$a])->fetchColumn() === $stay, 'Migration keeps the assigned stay on retry');
    $check($query('select hotel_stay_uuid from v_pbx_jobs where job_uuid=?',[$recentJob])->fetchColumn() === $stay &&
        $query('select hotel_stay_uuid from v_pbx_jobs where job_uuid=?',[$oldJob])->fetchColumn() === null, 'Only current-stay early records are bound');

    $query("insert into v_pbx_hotel_rooms(domain_uuid,number,room_name,stay_uuid) values (?,'109','Vacant fixture',?)",[$b,uuid()]);
    $query("insert into v_pbx_hotel_rooms(domain_uuid,number,room_name,occupied,checked_in_at)
        values (?,'110','Legacy fixture',true,clock_timestamp())",[$b]);
    $legacyStay = $query("select stay_uuid from v_pbx_hotel_rooms where domain_uuid=? and number='110'",[$b])->fetchColumn();
    $check(is_uuid($legacyStay) &&
        $query("select stay_uuid from v_pbx_hotel_rooms where domain_uuid=? and number='109'",[$b])->fetchColumn() === null,
        'An earlier release can insert rooms and the database derives the correct stay state');
    $query("update v_pbx_hotel_rooms set occupied=false,checked_in_at=null where domain_uuid=? and number='110'",[$b]);
    $check($query("select stay_uuid from v_pbx_hotel_rooms where domain_uuid=? and number='110'",[$b])->fetchColumn()===null,
        'Earlier checkout clears the stay recorded by the new release');
    $query("update v_pbx_hotel_rooms set occupied=true,checked_in_at=clock_timestamp() where domain_uuid=? and number='110'",[$b]);
    $recheckedStay = $query("select stay_uuid from v_pbx_hotel_rooms where domain_uuid=? and number='110'",[$b])->fetchColumn();
    $check(is_uuid($recheckedStay)&&$recheckedStay!==$legacyStay,'Earlier check-in after rollback starts a distinct stay');
    $query("update v_pbx_hotel_rooms set checked_in_at=checked_in_at + interval '1 second' where domain_uuid=? and number='110'",[$b]);
    $check($query("select stay_uuid from v_pbx_hotel_rooms where domain_uuid=? and number='110'",[$b])->fetchColumn()!==$recheckedStay,
        'Replacing the check-in timestamp without a replacement identity creates a new stay');

    $query("insert into v_users(user_uuid,domain_uuid,username,user_enabled) values (?,?,'admin@example.invalid',true)", [$admin,$a]);
    $login = static function (string $actor, string $domain, bool $owner = false): void {
        $_SESSION = ['authorized'=>true,'user_uuid'=>$actor,'domain_uuid'=>$domain,'domain_name'=>$domain.'.invalid',
                     'user'=>['domain_uuid'=>$domain], 'permissions'=>$owner?['pbx_service_create'=>true,'pbx_tenant_manage'=>true]:[]];
    };
    $login($admin,$a,true);
    $accounts = new pbx_staff_accounts($db);
    $staff = [];
    foreach (['receptionist'=>'200','housekeeping'=>'201','user'=>'202','supervisor'=>'203'] as $role=>$number) {
        $email = $role.'@example.invalid';
        $result = $accounts->grant(['email'=>$email,'number'=>$number,'department'=>'east','role'=>$role]);
        parse_str(parse_url($result['invitation_url'],PHP_URL_QUERY),$invite);
        $accounts->accept($invite['invite'],'Fictional-fixture-password!');
        $staff[$role] = $query('select user_uuid from v_users where username=?',[$email])->fetchColumn();
    }
    $operation = new pbx_operations($db);
    $check(count($operation->rooms())===4,'Administrator sees all four rooms in the PBX');
    $callback = uuid();
    $query("insert into v_pbx_jobs(job_uuid,domain_uuid,kind,target_number,request_key) values (?,?,'callback','100',?)",[$callback,$a,$callback]);
    $operation->jobAction($callback,'cancel','callback');
    $check($operation->jobs('callback')[0]['state']==='cancelled','Existing administrator callback controls remain functional');
    $renderRoom = static function (pbx_operations $hotelOperations, array $params = []) use ($root): string {
        $_GET = $params;
        $hotelHome = '/app/pbx_staff/?view=hotel';
        $hotelWakeups = '/app/pbx_staff/?view=hotel_wakeups';
        $hotelWakeupPage = false;
        $hotelScope = $hotelOperations->hotelScope();
        $c = ['timezone'=>'Africa/Johannesburg','users'=>[]];
        $e = static fn(mixed $v): string => htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
        $csrf = static fn() => null;
        $input = static fn(string $name,string $label,mixed $value,string $type='text',string $extra='') =>
            print '<label>'.$e($label).'<input name="'.$e($name).'" value="'.$e($value).'" type="'.$e($type).'" '.$extra.'></label>';
        $select = static fn(string $name,string $label,array $choices,mixed $value='',string $extra='') =>
            print '<label>'.$e($label).'<select name="'.$e($name).'" '.$extra.'></select></label>';
        $check = static fn(string $name,string $label,bool $value=false) =>
            print '<label>'.$e($label).'<input name="'.$e($name).'" type="checkbox"></label>';
        ob_start();
        require $root.'/app/pbx_setup/hotel.php';
        return ob_get_clean();
    };
    $query("insert into v_pbx_hotel_events(event_uuid,domain_uuid,room_number,action,detail,user_uuid)
         values (?,?,'100','check_in','A legacy name',?)", [uuid(),$a,$admin]);

    $login($staff['receptionist'],$a);
    $operation = new pbx_operations($db);
    $rooms = static fn()=>array_column($operation->rooms(), null, 'number');
    $act = static function (string $action, string $number, array $fields = []) use ($operation, $rooms): void {
        $operation->hotelAction($fields + ['action'=>$action,'number'=>$number,'room_revision'=>$rooms()[$number]['revision'] ?? ''],true);
    };
    $check(count($rooms())===2 && $operation->rooms('East 101','clean')[0]['number']==='101','Room search stays within complete departmental membership');
    $receptionApiKey=['domain_uuid'=>$a,'owner_user_uuid'=>$staff['receptionist'],'scopes'=>['staff:read','staff:write']];
    $receptionApi = new pbx_account_api($db,$receptionApiKey);
    $readApi = new pbx_account_api($db,array_replace($receptionApiKey,['scopes'=>['staff:read']]));
    $apiRooms = $readApi->handle('GET','/staff/hotel',[]);
    $check(array_column($apiRooms['rooms'],'number')===['100','101'],'Hotel API accounts read only permitted rooms');
    $refuse(fn()=>$readApi->handle('POST','/staff/hotel/room-action',['action'=>'check_out','number'=>'100']),pbx_api_access_denied::class,'Read-only account key cannot mutate a room');
    $refuse(fn()=>$receptionApi->handle('POST','/staff/hotel/room-action',['action'=>'check_out','number'=>'100','room_revision'=>$rooms()['100']['revision']]),InvalidArgumentException::class,'API checkout also requires explicit mailbox clearing confirmation');
    $refuse(fn()=>$receptionApi->handle('POST','/staff/hotel/room-action',['action'=>'check_in','number'=>'102','room_revision'=>'','guest_name'=>'Outside department']),pbx_staff_denied::class,'Hotel account API enforces department membership');
    $check($operation->events()[0]['detail']==='' && $operation->events()[0]['staff_name']==='admin@example.invalid','Legacy guest name hidden from activity and actor traceable');
    $refuse(fn()=>$act('check_in','102',['guest_name'=>'Blocked']),pbx_staff_denied::class,'Foreign department write refused');
    $refuse(fn()=>$act('check_in','103',['guest_name'=>'Blocked']),pbx_staff_denied::class,'Shared room requires access to all its departments');
    $refuse(fn()=>$act('add_room','200',['room_name'=>'Not allowed']),pbx_staff_denied::class,'Reception role has no infrastructure access');
    $refuse(fn()=>$operation->jobAction($oldJob,'retry','wakeup'),InvalidArgumentException::class,'An earlier failed wake-up cannot retry over a new stay');
    $refuse(fn()=>$act('check_out','100'),InvalidArgumentException::class,'Checkout requires an explicit mailbox-clearing confirmation');
    $revision = $rooms()['100']['revision'];
    $act('update_guest','100',['guest_name'=>'Updated <Guest>']);
    $refuse(fn()=>$act('update_guest','100',['guest_name'=>'Replay','room_revision'=>$revision]),InvalidArgumentException::class,'Stale guest changes are rejected');
    $check($rooms()['100']['guest_name']==='Updated <Guest>','The legitimate reception change survived replay');
    $html = $renderRoom($operation,['room_search'=>'East 100']);
    $check(str_contains($html,'Updated &lt;Guest&gt;') && !str_contains($html,'A legacy name') && !str_contains($html,'Foreign room') &&
        str_contains($html,'aria-label="Search hotel rooms"') && !str_contains($html,'Hotel Phone Menus'),
        'Reception uses the shared escaped, searchable room board and lacks admin configuration');
    $refuse(fn()=>$operation->jobAction($callback,'retry','callback'),pbx_staff_denied::class,'Hotel access does not grant callback authority');
    $act('room_settings','100',['room_status'=>'inspected','do_not_disturb'=>'1']);
    $act('wakeup','100',['timezone'=>'UTC','wake_at'=>gmdate('Y-m-d\TH:i',time()+1200)]);
    $waiting = array_values(array_filter($operation->jobs('wakeup'),fn($job)=>$job['state']==='waiting'))[0];
    $refuse(fn()=>$act('move_room','100',['destination_number'=>'102','confirm_move'=>'1']),pbx_staff_denied::class,'Moving a guest cannot cross a department');
    $query("update v_pbx_jobs set state='calling' where job_uuid=?",[$waiting['job_uuid']]);
    $refuse(fn()=>$act('check_out','100',['confirm_checkout'=>'1']),InvalidArgumentException::class,'Checkout waits for an already originated wake-up');
    $query("update v_pbx_jobs set state='waiting' where job_uuid=?",[$waiting['job_uuid']]);
    foreach (['100','101'] as $number) {
        $query('insert into v_voicemail_messages values (?,?,?)',[uuid(),$a,$users[$a][$number]['voicemail_uuid']]);
        $query("insert into v_pbx_media values (?,?,?,'voicemails')",[uuid(),$a,$number]);
    }
    $query("insert into v_pbx_media values (?,?,'100','recordings'), (?,?,'100','voicemails')",[uuid(),$a,uuid(),$b]);
    $act('move_room','100',['destination_number'=>'101','destination_revision'=>$rooms()['101']['revision'],'confirm_move'=>'1']);
    $moved = $rooms();
    $check(!$moved['100']['occupied'] && $moved['100']['stay_uuid']===null && $moved['100']['room_status']==='dirty' &&
        $moved['101']['occupied'] && $moved['101']['stay_uuid']===$stay && $moved['101']['do_not_disturb'],'Move preserves stay and clears the source privacy state');
    $check($query('select target_number from v_pbx_jobs where job_uuid=?',[$waiting['job_uuid']])->fetchColumn()==='101','Pending wake-up follows the moved stay');
    $check($query('select count(*) from v_voicemail_messages')->fetchColumn()===0 &&
        $query('select count(*) from v_pbx_media')->fetchColumn()===2,'Both mailbox indexes clear and other tenant media and recordings remain');
    $refuse(fn()=>$operation->jobAction($waiting['job_uuid'],'cancel','wakeup',$waiting['revision']),InvalidArgumentException::class,'A pre-move request cannot cancel the moved wake-up');
    $wakeups = array_column($operation->jobs('wakeup'),null,'job_uuid');
    $operation->jobAction($waiting['job_uuid'],'cancel','wakeup',$wakeups[$waiting['job_uuid']]['revision']);
    $events = $operation->events();
    $eventTypes = array_column($events,'action');
    $check(in_array('move_from',$eventTypes,true)&&in_array('move_to',$eventTypes,true)&&
        in_array('wakeup_cancel',$eventTypes,true)&&in_array('receptionist@example.invalid',array_column($events,'staff_name'),true),
        'Move, cancel and individual acting identity are traceable');
    $act('check_out','101',['confirm_checkout'=>'1']);
    $act('check_in','101',['guest_name'=>'New Guest']);
    $check($rooms()['101']['stay_uuid']!==$stay, 'A later guest gets a fresh stay identity');

    $login($staff['housekeeping'],$a);
    $housekeeping = new pbx_operations($db);
    $houseRooms = array_column($housekeeping->rooms(),null,'number');
    $check(count($houseRooms)===2 && array_intersect(['guest_name','stay_uuid','do_not_disturb'],array_keys($houseRooms['101']))===[]
        && $housekeeping->events()===[], 'Housekeeping sees only room state');
    $html = $renderRoom($housekeeping);
    $check(str_contains($html,'Save Room Status') && !str_contains($html,'New Guest') && !str_contains($html,'Do Not Disturb') &&
        !str_contains($html,'Wake-up Calls') && !str_contains($html,'Recent Activity'),'Housekeeping markup includes only permitted room controls');
    $roomInput = ['number'=>'101','room_revision'=>$houseRooms['101']['revision'],'room_status'=>'maintenance','do_not_disturb'=>'1'];
    $refuse(fn()=>$housekeeping->hotelAction(['action'=>'room_settings']+$roomInput,true),pbx_staff_denied::class,'Housekeeping cannot edit reception settings');
    $housekeepingApi=new pbx_account_api($db,['domain_uuid'=>$a,'owner_user_uuid'=>$staff['housekeeping'],'scopes'=>['staff:read','staff:write']]);
    $check($housekeepingApi->handle('POST','/staff/hotel/room-action',['action'=>'housekeeping_status']+$roomInput)['saved'],'Housekeeping can save its allowed room status through the API');
    $refuse(fn()=>$housekeeping->hotelAction(['action'=>'housekeeping_status']+$roomInput,true),InvalidArgumentException::class,'A duplicate housekeeping form cannot create repeated entries');
    $desk = $query("select guest_name,do_not_disturb,room_status from v_pbx_hotel_rooms where domain_uuid=? and number='101'",[$a])->fetch(PDO::FETCH_ASSOC);
    $check($desk===['guest_name'=>'New Guest','do_not_disturb'=>false,'room_status'=>'maintenance'],'Housekeeping does not change guest identity or DND');
    $refuse(fn()=>$housekeeping->jobs('wakeup'),pbx_staff_denied::class,'Housekeeping cannot read guest wake-ups');
    $login($staff['supervisor'],$a);
    $access = new pbx_staff_access($db);
    $check($access->can('queues')&&$access->can('reports'),'Existing supervisor queue and report capabilities remain');
    $refuse(fn()=>(new pbx_operations($db))->rooms(),pbx_staff_denied::class,'Supervisor has no implicit guest privileges');
    $login($staff['user'],$a);
    $refuse(fn()=>(new pbx_operations($db))->rooms(),pbx_staff_denied::class,'Ordinary staff cannot list rooms');
    $login($staff['housekeeping'],$b);
    $refuse(fn()=>(new pbx_operations($db))->rooms(),pbx_staff_denied::class,'Same-number room cannot cross a tenant');
    $refuse(fn()=>$receptionApi->handle('GET','/staff/hotel',[]),pbx_api_access_denied::class,'Hotel API account keys cannot switch context');
    $login($staff['housekeeping'],$a);
    $query('update v_pbx_staff_roles set enabled=false where user_uuid=?',[$staff['housekeeping']]);
    $refuse(fn()=>(new pbx_operations($db))->rooms(),pbx_staff_denied::class,'Role revocation applies to the next request');
    $refuse(fn()=>$housekeepingApi->handle('GET','/staff/hotel',[]),pbx_api_access_denied::class,'Hotel API also checks current roles after revocation');

    $formKey = '/app/pbx_staff/index.php';
    $form = new token;
    $csrf = $form->create($formKey);
    $_REQUEST = [];
    $check(!$form->validate($formKey),'Cross-site request without the form token is refused');
    $_REQUEST = [$csrf['name']=>$csrf['hash']];
    $check($form->validate($formKey),'The ordinary staff form token validates');

    echo 'PASS: '.$checks." Hotel Services role, tenant, stay, audit, migration and form controls\n";
} finally {
    if ($db->inTransaction()) $db->rollBack();
    $db->exec('set search_path to public;drop schema '.$schema.' cascade');
}
