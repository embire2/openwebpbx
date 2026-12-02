<?php
/** Run against a new, empty PostgreSQL database on an isolated Unix socket. */
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
$socket=getenv('OPENWEB_MINIBAR_TEST_SOCKET');
if (!is_string($socket) || !preg_match('~^/var/tmp/owpbx-minibar-test-[a-zA-Z0-9]+$~D',$socket)) {
    throw new RuntimeException('Set an isolated minibar test socket path.');
}
$db=new PDO('pgsql:host='.$socket.';dbname=openweb_minibar_fixture','postgres',null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if ((int)$db->query("select count(*) from pg_tables where schemaname='public'")->fetchColumn()!==0) {
    throw new RuntimeException('Use an empty minibar test database.');
}
$root=dirname(__DIR__);
function permission_exists($name): bool {return false;}
require_once $root.'/resources/functions.php';
foreach (['config','pbx_paths','pbx_tenant_domains','pbx_onboarding','pbx_tenants','pbx_setup','pbx_departments',
          'pbx_staff_access','pbx_access_keys','pbx_hotel_minibar'] as $component) {
    require_once $root.'/resources/classes/'.$component.'.php';
}
config::load($socket.'/fixture.conf');
$_SERVER=['HTTP_HOST'=>'hotel-fixture.invalid'];
$checks=0;
$check=static function(bool $ok,string $description) use (&$checks): void {
    if (!$ok) {throw new RuntimeException($description);}
    $checks++;
};
$refuse=static function(string $type,callable $operation,string $description) use ($check): void {
    try {$operation();}
    catch (Throwable $error) {
        if (!$error instanceof $type) {throw $error;}
        $check(true,$description);
        return;
    }
    $check(false,$description);
};
$write=static function(string $sql,array $arguments) use ($db): void {
    $statement=$db->prepare($sql);
    $statement->execute($arguments);
};

$db->exec(<<<'SQL'
 CREATE TABLE v_domains(domain_uuid uuid PRIMARY KEY,domain_name text,domain_enabled boolean NOT NULL);
 CREATE TABLE v_users(user_uuid uuid PRIMARY KEY,domain_uuid uuid,user_enabled boolean DEFAULT true);
 CREATE TABLE v_pbx_tenants(tenant_uuid uuid PRIMARY KEY,home_domain_uuid uuid,owner_user_uuid uuid,enabled boolean DEFAULT true);
 CREATE TABLE v_pbx_services(service_uuid uuid PRIMARY KEY,tenant_uuid uuid,domain_uuid uuid);
 CREATE TABLE v_pbx_templates(template_uuid uuid PRIMARY KEY);
 CREATE TABLE v_pbx_restore(domain_uuid uuid PRIMARY KEY,config jsonb);
 CREATE TABLE v_user_groups(user_uuid uuid,group_uuid uuid,domain_uuid uuid);
 CREATE TABLE v_groups(group_uuid uuid,group_name text,domain_uuid uuid);
 CREATE TABLE v_group_permissions(group_permission_uuid uuid,group_uuid uuid,group_name text,permission_name text,permission_assigned boolean,domain_uuid uuid);
 CREATE TABLE v_permissions(permission_uuid uuid,permission_name text,application_name text,application_uuid uuid,permission_description text);
 CREATE TABLE v_extensions(extension_uuid uuid PRIMARY KEY,domain_uuid uuid,number_alias text,enabled boolean,extension text);
 CREATE TABLE v_pbx_staff_roles(staff_role_uuid uuid PRIMARY KEY,domain_uuid uuid,user_uuid uuid,department_id text,role text,enabled boolean,extension_uuid uuid);
 SQL);
foreach (['pbx_setup/resources/jobs.sql','pbx_setup/resources/hotel-front-desk.sql',
          'pbx_setup/resources/hotel-phone.sql','pbx_hotel_minibar/resources/install.sql','pbx_reseller/resources/install.sql'] as $migration) {
    $db->exec(file_get_contents($root.'/app/'.$migration));
}
// An independent execution models an upgrade running the same additive migration again.
$db->exec(file_get_contents($root.'/app/pbx_hotel_minibar/resources/install.sql'));
$domains=[uuid(),uuid()];
$owners=[uuid(),uuid()];
$tenants=[uuid(),uuid()];
$reception=uuid();
$cleaner=uuid();
$stay=uuid();
$outsideStay=uuid();
$staffPhones=[];
$staffNumbers=['901'=>[$reception,'receptionist'],'902'=>[$cleaner,'housekeeping']];
foreach ($domains as $i=>$domain) {
    $write('insert into v_domains values(?,?,true)',[$domain,'hotel-'.$i.'.invalid']);
    $write('insert into v_users(user_uuid,domain_uuid) values(?,?)',[$owners[$i],$domain]);
    $write('insert into v_pbx_tenants(tenant_uuid,home_domain_uuid,owner_user_uuid) values(?,?,?)',[$tenants[$i],$domain,$owners[$i]]);
    $write('insert into v_pbx_services values(?,?,?)',[uuid(),$tenants[$i],$domain]);
    $group=uuid();
    $write('insert into v_user_groups values(?,?,?)',[$owners[$i],$group,$domain]);
    foreach (['pbx_api_key_manage','extension_edit','gateway_edit'] as $permission) {
        $write('insert into v_group_permissions(group_uuid,permission_name,permission_assigned,domain_uuid) values(?,?,true,?)',
            [$group,$permission,$domain]);
    }
    $users=[];
    foreach ($i===0?$staffNumbers:[] as $number=>[$actor,$role]) {
        $extension=uuid();
        $staffPhones[$actor]=$extension;
        $authID='fixture-phone-'.$number;
        $users[(string)$number]=['extension_uuid'=>$extension,'auth_id'=>$authID,'enabled'=>true];
        $write('insert into v_users(user_uuid,domain_uuid) values(?,?)',[$actor,$domain]);
        $write('insert into v_extensions values(?,?,?,true,?)',[$extension,$domain,$number,$authID]);
        $write('insert into v_pbx_staff_roles values(?,?,?,?,?,true,?)',[uuid(),$domain,$actor,'front',$role,$extension]);
    }
    $configuration=['users'=>$users,'departments'=>[
        ['number'=>'front','members'=>array_map(static fn(string|int $number)=>['number'=>(string)$number],['101','102',...array_keys($users)])],
        ['number'=>'restricted','members'=>[['number'=>'199']]],
    ]];
    $write('insert into v_pbx_restore values(?,?::jsonb)',[$domain,json_encode($configuration,JSON_THROW_ON_ERROR)]);
    $write("insert into v_pbx_hotel_rooms(domain_uuid,number,room_name,occupied,checked_in_at,stay_uuid)
            values(?,'101','Room 101',true,now(),?)",[$domain,$i===0?$stay:uuid()]);
}
$write("insert into v_pbx_hotel_rooms(domain_uuid,number,room_name,occupied,checked_in_at,stay_uuid)
        values(?,'199','Restricted room',true,now(),?)",[$domains[0],$outsideStay]);
$write("insert into v_pbx_hotel_rooms(domain_uuid,number,room_name) values(?,'102','Room 102')",[$domains[0]]);

$staffNumber='902';
$staffAuth='fixture-phone-'.$staffNumber;
$lookup=$db->prepare('insert into v_pbx_hotel_phone_settings(domain_uuid,housekeeping_code,housekeeping_phones) values(?,?,?::uuid[])');
$lookup->execute([$domains[0],'*88002','{'.$staffPhones[$cleaner].'}']);

$as=static function(string $member,string $domain) use ($db): pbx_staff_access {
    $_SESSION=['authorized'=>true,'domain_uuid'=>$domain,'user_uuid'=>$member,'user'=>['domain_uuid'=>$domain]];
    return new pbx_staff_access($db);
};
$minibar=new pbx_hotel_minibar($db);
$owner=$as($owners[0],$domains[0]);
$cola=['item_code'=>'COLA','item_name'=>'Cola','enabled'=>'1'];
$minibar->saveItem($owner,$cola);
$check(count($minibar->dashboard($owner)['items'])===1,'Administrator creates a catalog item');
$keys=new pbx_access_keys($db);
$scope=pbx_access_keys::HOTEL_MINIBAR_SCOPE;
$config=['name'=>'Hotel connector','domain_uuid'=>$domains[0],'scopes'=>[$scope]];
$refuse(pbx_api_access_denied::class,fn()=>$keys->create(array_replace($config,['domain_uuid'=>''])),
    'Instance-wide connector keys are refused');
$refuse(pbx_api_access_denied::class,fn()=>$keys->create(array_replace($config,['scopes'=>[$scope,'pbx:read']])),
    'A minibar connector cannot carry unrelated rights');
$key=$keys->create($config);
$auth='Bearer '.$key['token'];
$check($minibar->connect($auth,'127.0.0.1')===$domains[0],'The connector is bound to one PBX');
$general=$keys->create(array_replace($config,['scopes'=>['pbx:read']]));
$refuse(pbx_api_access_denied::class,fn()=>$minibar->connect('Bearer '.$general['token'],'127.0.0.1'),
    'A normal PBX key cannot read minibar charges');

$access=$as($reception,$domains[0]);
$data=$minibar->dashboard($access);
$check(!$data['owner']&&array_column($data['rooms'],'number')===['101','102'],'Reception sees only assigned rooms');
$refuse(pbx_staff_denied::class,fn()=>$minibar->saveItem($access,$cola),'Reception cannot change the administrator catalog');
$event=uuid();
$item=['room_number'=>'101','stay_uuid'=>$stay,'event_uuid'=>$event,'folio_reference'=>'FOLIO-101','item_code'=>'COLA','quantity'=>'2'];
$refuse(pbx_staff_denied::class,fn()=>$minibar->submit($access,array_replace($item,['room_number'=>'199','stay_uuid'=>$outsideStay])),
    'Reception cannot charge a room owned by a different department');
$refuse(InvalidArgumentException::class,fn()=>$minibar->submit($access,array_replace($item,['quantity'=>'0'])),
    'Zero quantity is refused');
$check($minibar->submit($access,$item)===$event&&$minibar->submit($access,$item)===$event,'The same intake event is safe to retry');
$refuse(UnexpectedValueException::class,fn()=>$minibar->submit($access,array_replace($item,['quantity'=>'3'])),
    'Replaying the entry UUID with altered details is refused');
$refuse(UnexpectedValueException::class,fn()=>$minibar->submit($access,array_replace($item,['event_uuid'=>uuid(),'folio_reference'=>'OTHER'])),
    'The stay cannot be rebound to another folio');

$other=$as($owners[1],$domains[1]);
$check($minibar->dashboard($other)['activity']===[],'A different PBX cannot read the original activity');
$refuse(UnexpectedValueException::class,fn()=>$minibar->submit($other,$item),'The same number in another PBX does not match the stay');
$refuse(OutOfBoundsException::class,fn()=>$minibar->acknowledge($domains[1],['event_uuid'=>$event,'posting_reference'=>'POST-1']),
    'A different PBX cannot acknowledge this event');
$cleaning=$as($cleaner,$domains[0]);
$refuse(pbx_staff_denied::class,fn()=>$minibar->submit($cleaning,$item),'Housekeeping cannot record a charge');

$pending=$minibar->pending($domains[0]);
$check(count($pending)===1&&$pending[0]['event_uuid']===$event&&$pending[0]['quantity']===2,'One immutable event is available to the connector');
$check($minibar->pending($domains[0])===$pending,'A connection interruption before acknowledgement returns the exact same event');
$owner=$as($owners[0],$domains[0]);
$minibar->saveItem($owner,array_replace($cola,['item_name'=>'Sparkling cola','enabled'=>'0']));
$check($minibar->pending($domains[0])[0]['item_name']==='Cola','A catalog edit cannot rename an existing posting');
$access=$as($reception,$domains[0]);
$refuse(InvalidArgumentException::class,fn()=>$minibar->submit($access,array_replace($item,['event_uuid'=>uuid()])),
    'Disabled products cannot be entered for a new charge');
$minibar->saveItem($as($owners[0],$domains[0]),$cola);

$checkedInAt=$db->query("select checked_in_at from v_pbx_hotel_rooms where stay_uuid='".$stay."'")->fetchColumn();
$db->beginTransaction();
$write("update v_pbx_hotel_rooms set occupied=false,stay_uuid=null,checked_in_at=null where domain_uuid=? and number='101'",[$domains[0]]);
$write("update v_pbx_hotel_rooms set occupied=true,stay_uuid=?,checked_in_at=? where domain_uuid=? and number='102'",
    [$stay,$checkedInAt,$domains[0]]);
$db->commit();
$access=$as($reception,$domains[0]);
$check($minibar->submit($access,$item)===$event,'A retry of a saved charge after a room move returns the existing event');
$refuse(UnexpectedValueException::class,fn()=>$minibar->submit($access,array_replace($item,['event_uuid'=>uuid()])),
    'A stale unsubmitted form cannot record against the previous room after a move');
$newEvent=uuid();
$minibar->submit($access,array_replace($item,['room_number'=>'102','event_uuid'=>$newEvent]));
$rows=$minibar->pending($domains[0]);
$check(count($rows)===2&&array_column($rows,'room_number')===['101','102']&&array_unique(array_column($rows,'stay_uuid'))===[$stay],
    'Room moves retain the same folio and preserve the posting history');

$ack=['event_uuid'=>$event,'posting_reference'=>'POST-1'];
$first=$minibar->acknowledge($domains[0],$ack);
$check($first===$minibar->acknowledge($domains[0],$ack),'Acknowledging again after an interrupted response is safe');
$refuse(UnexpectedValueException::class,fn()=>$minibar->acknowledge($domains[0],array_replace($ack,['posting_reference'=>'POST-2'])),
    'An acknowledged event cannot acquire a different external posting reference');
$check(array_column($minibar->pending($domains[0]),'event_uuid')===[$newEvent],'Acknowledged entries leave the queue');

$as($owners[0],$domains[0]);
$minibar->saveItem($as($owners[0],$domains[0]),['item_code'=>'1020','item_name'=>'Snack','enabled'=>'1']);
$phoneArgs=[$domains[0],'*88002',$staffPhones[$cleaner],$staffNumber,$staffAuth,'102',$stay];
$phoneAvail=static function(array $args) use ($db): string {
    $s=$db->prepare('select openweb_hotel_minibar_phone_available(?,?,?,?,?,?,?)');
    $s->execute($args);
    return $s->fetchColumn();
};
$phoneSave=static function(array $args, string $code, int $quantity, string $receipt, string $call) use ($db): string {
    $s=$db->prepare('select openweb_hotel_minibar_phone_record(?,?,?,?,?,?,?,?,?,?,?)');
    $s->execute([...$args,$code,$quantity,$receipt,$call]);
    return $s->fetchColumn();
};
$check($phoneAvail($phoneArgs)==='yes','An approved phone with a linked folio can record numeric items');
$wrongAuth=array_replace($phoneArgs,[4=>'guessed-auth']);
$check($phoneAvail($wrongAuth)==='no'&&$phoneSave($wrongAuth,'1020',1,'1000',uuid())==='denied','An unapproved SIP identity cannot bill a room');
$check($phoneSave(array_replace($phoneArgs,[0=>$domains[1]]),'1020',1,'1000',uuid())==='denied','Phone entries cannot target another PBX');
$call=uuid();
$check($phoneSave($phoneArgs,'1020',3,'1000',$call)==='saved','The native phone mutation queues the requested item and quantity');
$check($phoneSave($phoneArgs,'1020',3,'1000',uuid())==='saved','The same receipt can be retried on another call after losing confirmation');
$check($phoneSave($phoneArgs,'1020',4,'1000',uuid())==='changed','A phone receipt cannot be reused with a different quantity');
$check($phoneSave($phoneArgs,'1020',3,'1001',$call)==='changed','A single call cannot queue a second entry');
$check(count($minibar->pending($domains[0]))===2,'Phone confirmation retry leaves exactly one additional queued event');
$remaining=$minibar->pending($domains[0]);
$check($remaining[0]['event_uuid']===$newEvent&&$remaining[1]['item_code']==='1020'&&$remaining[1]['quantity']===3,
    'Queue order remains stable across receipt retries');

// A consumer performs a durable, idempotent posting first. Its first acknowledgement is deliberately lost.
$db->exec('create table fixture_pms_postings(event_uuid uuid primary key, folio_reference text, quantity integer, posting_reference text)');
$write('insert into fixture_pms_postings values(?,?,?,?)',[
    $remaining[1]['event_uuid'],$remaining[1]['folio_reference'],$remaining[1]['quantity'],'PMS-101'
]);
$check($minibar->pending($domains[0])===$remaining,'A lost acknowledgement redelivers unchanged data in the original order');
$write('insert into fixture_pms_postings values(?,?,?,?) on conflict(event_uuid) do nothing',[
    $remaining[1]['event_uuid'],$remaining[1]['folio_reference'],$remaining[1]['quantity'],'PMS-102'
]);
$postedRecord=$db->query('select count(*) as count,min(posting_reference) as original from fixture_pms_postings')->fetch(PDO::FETCH_ASSOC);
$check((int)$postedRecord['count']===1&&$postedRecord['original']==='PMS-101','The idempotent PMS ledger returns its first posting only');
$minibar->acknowledge($domains[0],['event_uuid'=>$remaining[1]['event_uuid'],'posting_reference'=>$postedRecord['original']]);
$check(array_column($minibar->pending($domains[0]),'event_uuid')===[$newEvent],'Only the acknowledged phone event is cleared');

$write("update v_pbx_hotel_rooms set occupied=false,checked_in_at=null,stay_uuid=null where domain_uuid=? and number='102'",[$domains[0]]);
$check($phoneAvail($phoneArgs)==='no'&&$phoneSave($phoneArgs,'1020',1,'1002',uuid())==='changed','A checked-out room cannot receive a minibar entry');
$replacementStay=uuid();
$write("update v_pbx_hotel_rooms set occupied=true,checked_in_at=now(),stay_uuid=? where domain_uuid=? and number='102'",[$replacementStay,$domains[0]]);
$replacementArgs=array_replace($phoneArgs,[6=>$replacementStay]);
$check($phoneAvail($replacementArgs)==='no','A new stay does not inherit the former guest folio');
$access=$as($reception,$domains[0]);
$minibar->linkFolio($access,['room_number'=>'102','stay_uuid'=>$replacementStay,'folio_reference'=>'NEW-FOLIO']);
$check($phoneAvail($replacementArgs)==='yes','Reception can link the new guest folio without submitting a charge');

$as($owners[0],$domains[0]);
$rotated=$keys->rotate($key['key_uuid']);
$refuse(pbx_api_access_denied::class,fn()=>$minibar->connect($auth,'127.0.0.1'),'The old connector cannot read after rotation');
$replacement='Bearer '.$rotated['token'];
$check($minibar->connect($replacement,'127.0.0.1')===$domains[0],'The new key can recover pending charges');
$write('update v_pbx_tenants set enabled=false where tenant_uuid=?',[$tenants[0]]);
$refuse(pbx_api_access_denied::class,fn()=>$minibar->connect($replacement,'127.0.0.1'),'Suspending a tenant revokes effective connector access');
$refuse(pbx_staff_denied::class,fn()=>$minibar->dashboard($as($reception,$domains[0])),'Suspended tenant staff lose access');

if (getenv('OPENWEB_MINIBAR_HTTP_FIXTURE')==='yes') {
    // Provide only synthetic state to the separate loopback HTTPS harness.
    $write('update v_pbx_tenants set enabled=true where tenant_uuid=?',[$tenants[0]]);
    $check($phoneSave($replacementArgs,'1020',2,'1000',uuid())==='saved','A receipt number can be reused for a different guest stay');
    $as($owners[1],$domains[1]);
    $anotherKey=$keys->create(array_replace($config,['domain_uuid'=>$domains[1]]));
    $db->exec('create table v_default_settings(default_setting_category text,default_setting_subcategory text,
        default_setting_name text,default_setting_value text,default_setting_enabled boolean,default_setting_order integer)');
    $db->exec('create table v_domain_settings(domain_uuid uuid,domain_setting_category text,
        domain_setting_subcategory text,domain_setting_name text,domain_setting_value text,domain_setting_enabled boolean)');
    $artifact=$socket.'/http-fixture.private.json';
    $mode=umask(0077);
    try {
        $stream=fopen($artifact,'x');
        if (!$stream) {throw new RuntimeException('The fixture already has an HTTP artifact.');}
        fwrite($stream,json_encode(['connector'=>$replacement,'foreign'=>'Bearer '.$anotherKey['token'],
            'retired'=>$auth,'general'=>'Bearer '.$general['token'],'expected'=>array_column($minibar->pending($domains[0]),'event_uuid')],
            JSON_THROW_ON_ERROR));
        fclose($stream);
    } finally {umask($mode);}
}

echo "PASS: $checks minibar intake, replay, role, stay and delivery checks\n";
