<?php
/** Isolated PostgreSQL fixture. No phone, mail transport or customer database is used. */
if (PHP_SAPI!=='cli') exit(2);
$dsn=getenv('OPENWEBPBX_TEST_PG_DSN');
if (!$dsn || !str_starts_with($dsn,'pgsql:')) throw new RuntimeException('Provide a disposable OPENWEBPBX_TEST_PG_DSN.');
$root=dirname(__DIR__);
require $root.'/resources/functions.php';
spl_autoload_register(static function(string $name) use ($root): void {
    $path=$root.'/resources/classes/'.$name.'.php';
    if (is_file($path)) require_once $path;
});
// The real API constructs pbx_admin directly. Keep its cache and engine effects local.
class settings {public static function clear_cache(): void {}}
class cache {public function delete(string $key): void {}}
class event_socket {public static function api(string $command): string {return '+OK isolated';}}
class minute_admin extends pbx_admin {
    protected function changed(?string $trunk=null,?string $queue=null): void {}
    protected function engine(string $command): string {return '+OK';}
}
class minute_staff extends pbx_staff_access {
    public function active(): bool {return true;}
    public function owner(): bool {return false;}
    public function validateEdit(string $type,string $key,array $in,array $c): void {}
}
$database=new stdClass;
$db=new PDO($dsn,getenv('PGUSER')?:null,getenv('PGPASSWORD')?:null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$schema='pbx_minute_test_'.bin2hex(random_bytes(6));
$checks=0;
$check=static function($result,string $label) use (&$checks): void {
    if (!$result) throw new RuntimeException($label);
    $checks++;
};
$reject=static function(callable $action,string $label,string $exception=InvalidArgumentException::class) use ($check): void {
    try { $action(); } catch (Throwable $e) { if ($e instanceof $exception) { $check(true,$label);return; } throw $e; }
    $check(false,$label);
};
$q=static function(string $sql,array $params=[]) use ($db): PDOStatement {
    $s=$db->prepare($sql);$s->execute($params);return $s;
};
try {
    $db->exec("create schema $schema;set search_path to $schema;set time zone 'UTC'");
    $db->exec(<<<'SQL'
        create table v_domains(domain_uuid uuid primary key,domain_enabled boolean default true,domain_name text default 'minutes.invalid');
        create table v_users(user_uuid uuid,domain_uuid uuid,user_enabled boolean);
        create table v_user_groups(user_uuid uuid,group_uuid uuid,domain_uuid uuid);
        create table v_group_permissions(group_uuid uuid,domain_uuid uuid,permission_name text,permission_assigned boolean);
        create table v_pbx_access_keys(key_uuid uuid,parent_key_uuid uuid,owner_user_uuid uuid,domain_uuid uuid,tenant_uuid uuid,
            scopes jsonb,token_hash text,revoked_at timestamptz,expires_at timestamptz default 'infinity',
            last_used_at timestamptz,last_used_ip inet,request_window timestamptz default now(),request_count integer default 0);
        create table v_pbx_reseller_audit(event_uuid uuid,actor_uuid uuid,tenant_uuid uuid,domain_uuid uuid,event_type text,details jsonb);
        create table v_pbx_restore(domain_uuid uuid primary key,config jsonb);
        create table v_pbx_call_history(domain_uuid uuid,source_id text,history_uuid uuid default gen_random_uuid(),
            owner_number text,party_number text,party_name text,call_type text,start_time timestamptz,
            answer_time timestamptz,end_time timestamptz,end_status text);
        create table v_xml_cdr(domain_uuid uuid,xml_cdr_uuid uuid,status text,missed_call boolean,voicemail_message boolean,
            bridge_uuid uuid,hangup_cause text,last_app text,last_arg text,start_epoch bigint,answer_epoch bigint,
            end_epoch bigint,billsec int,hold_accum_seconds int,cc_queue_answered_epoch bigint,json jsonb);
        create table v_pbx_tenants(tenant_uuid uuid,enabled boolean,owner_user_uuid uuid);
        create table v_pbx_services(tenant_uuid uuid,domain_uuid uuid);
        create table v_extensions(extension_uuid uuid,domain_uuid uuid,extension text,number_alias text,password text,
            effective_caller_id_number text,accountcode text,user_context text,dial_domain text,enabled boolean,
            call_timeout integer,max_registrations int,extension_type text,effective_caller_id_name text,
            directory_first_name text,directory_last_name text,outbound_caller_id_number text);
        create table v_voicemails(voicemail_uuid uuid,domain_uuid uuid,voicemail_id text,voicemail_password text,
            voicemail_enabled boolean,voicemail_tutorial boolean,voicemail_recording_options boolean,
            voicemail_recording_instructions boolean,voicemail_mail_to text,voicemail_description text,
            voicemail_file text,voicemail_local_after_email boolean);
        create table v_ring_groups(domain_uuid uuid,ring_group_extension text);
        create table v_call_center_queues(domain_uuid uuid,queue_extension text);
        create table v_ivr_menus(domain_uuid uuid,ivr_menu_extension text);
        create table v_dialplans(dialplan_uuid uuid,domain_uuid uuid,dialplan_name text,dialplan_number text,
            dialplan_context text,dialplan_order int,dialplan_continue boolean,dialplan_enabled boolean,
            dialplan_xml text,dialplan_description text);
        create table v_email_queue(email_queue_uuid uuid primary key,domain_uuid uuid,hostname text,email_date timestamptz,
            email_from text,email_to text,email_subject text,email_body text,email_status text);
        SQL);
    $migration=file_get_contents($root.'/app/pbx_setup/resources/user-minutes.sql');
    $db->exec($migration);$db->exec($migration);
    $own=uuid();$foreign=uuid();$tenant=uuid();
    $config=['realm'=>'minutes.invalid','timezone'=>'Africa/Johannesburg','users'=>[],'departments'=>[],'trunks'=>[],
        'queues'=>[],'ring_groups'=>[],'receptionists'=>[],'scripts'=>[],'specials'=>[]];
    foreach ([$own,$foreign] as $domain) {
        $q('insert into v_domains(domain_uuid) values(?)',[$domain]);
        $q('insert into v_pbx_restore values(?,?::jsonb)',[$domain,json_encode($config)]);
    }
    $q('insert into v_pbx_tenants values(?,true)',[$tenant]);
    $q('insert into v_pbx_services values(?,?)',[$tenant,$own]);
    $_SESSION=['authorized'=>true,'user_uuid'=>uuid(),'domain_uuid'=>$own,'domain_name'=>'minutes.invalid','permissions'=>[]];
    $admin=new minute_admin($db);
    $input=['name'=>'Demo User','enabled'=>'1','voicemail_enabled'=>'1','email'=>'user@minutes.invalid'];
    $read=static fn()=>$admin->extensionSettings('minutes','1000',[],false);
    $save=static fn($in)=>$admin->extensionSettings('minutes','1000',$in,true);
    $check($admin->save('user','new',$input)==='1000','A user with no policy is available');
    $initial=$read();
    $check($initial['national_minutes']===null && $initial['international_minutes']===null,'Unlimited in both pools by default');
    $check($initial['usage']['national']['remaining_seconds']===null,'Unlimited has no balance');
    $admin->save('user','1000',['email'=>'']+$input);
    $check($admin->config()['users']['1000']['email']==='','Unlimited users do not require an email');
    $admin->save('user','1000',$input);
    $check($admin->save('user','new',$input+['national_minutes'=>'30','international_minutes'=>'0'])==='1001','New user with explicit caps');
    $check($admin->extensionSettings('minutes','1001',[],false)['international_minutes']===0,'Zero blocks a pool');
    $reject(fn()=>$admin->save('user','new',['name'=>'No address','national_minutes'=>5]),'A positive limit needs an address');
    $check(count($admin->config()['users'])===2 && (int)$q('select count(*) from v_extensions')->fetchColumn()===2,'Invalid new user rolled back');
    $x=$admin->config()['users']['1000']['extension_uuid'];
    $second=$admin->config()['users']['1001']['extension_uuid'];
    $password=$q('select password from v_extensions where extension_uuid=?',[$x])->fetchColumn();
    $reject(fn()=>$admin->save('user','1000',$input+['national_minutes_mode'=>'limited']),'A limited pool requires a value');
    $reject(fn()=>$admin->save('user','1000',$input+['international_minutes_mode'=>'bogus']),'Unknown mode');
    foreach (['',false,true,1.5,[],'+2','-3','0.5','1e2','1000000'] as $invalid)
        $reject(fn()=>$save(['national_minutes'=>$invalid]),'Reject non-integer or out-of-range allowance');
    $reject(fn()=>$save(['used_seconds'=>0]),'No counter edits');
    $reject(fn()=>$admin->extensionSettings('minutes','2000',[],false),'No foreign user',OutOfBoundsException::class);
    $admin->save('user','1000',$input+['national_minutes_mode'=>'limited','national_minutes'=>'1','international_minutes_mode'=>'unlimited']);
    $check($read()['national_minutes']===1 && $read()['international_minutes']===null,'Owner can limit national only');
    $actor=$_SESSION['user_uuid'];$group=uuid();
    $q('insert into v_users values(?,?,true)',[$actor,$own]);
    $q('insert into v_user_groups values(?,?,?)',[$actor,$group,$own]);
    foreach (['extension_edit','gateway_edit','pbx_api_key_manage'] as $permission)
        $q('insert into v_group_permissions values(?,?,?,true)',[$group,$own,$permission]);
    $createKey=static function(array $scopes) use ($actor,$own,$q): string {
        $token='owpbx_'.bin2hex(random_bytes(16)).'_'.bin2hex(random_bytes(32));
        $q('insert into v_pbx_access_keys(key_uuid,owner_user_uuid,domain_uuid,scopes,token_hash) values(?,?,?,?,?)',
            [uuid(),$actor,$own,json_encode($scopes),hash('sha256',$token)]);
        return 'Bearer '.$token;
    };
    $reader=$createKey(['pbx:read']);$writer=$createKey(['pbx:read','pbx:write']);
    $api=new pbx_reseller_api($db);
    $endpoint='/pbx/'.$own.'/extension-minutes/1000';
    $request=static fn($method,$key,$data=[],$path=null)=>$api->handle($method,$path??$endpoint,$data,$key,'192.0.2.81');
    $check($request('GET',$reader)===$read(),'The scoped API returns the same balances');
    $reject(fn()=>$request('POST',$reader,['national_minutes'=>0]),'A read key cannot write',pbx_api_access_denied::class);
    $reject(fn()=>$request('POST',$writer,['national_minutes'=>1],'/pbx/'.$foreign.'/extension-minutes/1000'),'No writes across tenants',pbx_api_access_denied::class);
    $status=$request('POST',$writer,['international_minutes'=>2]);
    $check($request('GET',$reader,[],'/pbx/'.$own.'/users/1000')['international_minutes']===2,'GET users includes selected minutes');
    $log='/pbx/'.$own.'/extension-call-log/1000';
    $q("insert into v_pbx_call_history(domain_uuid,owner_number,party_number,start_time,answer_time,end_time,end_status)
        select ?, '1000','1001',now()-n*interval '2 minutes',now()-n*interval '2 minutes'+interval '5 seconds',
        now()-n*interval '2 minutes'+interval '65 seconds',case when n=2 then 'Voicemail' else 'Answered' end
        from generate_series(1,101) n",[$own]);
    $q("insert into v_pbx_call_history(domain_uuid,owner_number,party_number,start_time)
        values (?,'1000','foreign',now()),(?,'1002','other',now())",[$foreign,$own]);
    $firstPage=$request('GET',$reader,[],$log);
    $secondPage=$request('GET',$reader,['page'=>'1'],$log);
    $check($firstPage['page']===0 && $firstPage['more'] && count($firstPage['rows'])===100,'Page one of extension history');
    $check($secondPage['page']===1 && !$secondPage['more'] && count($secondPage['rows'])===1,'Page two excludes unrelated calls');
    $check($firstPage['rows'][0]['party_number']==='1001' && $firstPage['rows'][0]['answered'] && $firstPage['rows'][0]['talk_seconds']===60,'Caller and connected seconds');
    $check(!$firstPage['rows'][1]['answered'] && $firstPage['rows'][1]['end_status']==='Voicemail','Greeting excluded from conversation');
    $reject(fn()=>$request('GET',$reader,['page'=>-1],$log),'Negative page refused');
    $reject(fn()=>$request('GET',$reader,['owner_number'=>'1002'],$log),'Only the selected extension');
    $reject(fn()=>$request('GET',$reader,[],substr($log,0,-4).'1002'),'Unknown user unavailable',OutOfBoundsException::class);
    $reject(fn()=>$request('GET',$reader,[],str_replace($own,$foreign,$log)),'No reads across tenants',pbx_api_access_denied::class);
    $writeOnly=$createKey(['pbx:write']);
    $reject(fn()=>$request('GET',$writeOnly,[],$log),'Call log requires read scope',pbx_api_access_denied::class);
    $q('update v_pbx_access_keys set revoked_at=now()');
    $reject(fn()=>$request('GET',$reader),'Revoked key refused',pbx_api_access_denied::class);
    $reject(fn()=>$request('GET',$reader,[],$log),'Revoked key cannot read calls',pbx_api_access_denied::class);
    $check($status['national_minutes']===1 && $status['international_minutes']===2,'Partial API change preserves the other pool');
    $admin->save('user','1000',$input);
    $check($read()===$status,'An older user form preserves both pools');
    $reject(fn()=>$admin->save('user','1000',['email'=>'']+$input),'Cannot remove a required email');
    $staff=new minute_admin($db,new minute_staff($db));
    $reject(fn()=>$staff->save('user','1000',$input+['national_minutes_mode'=>'unlimited']),'Restricted admin cannot submit a hidden control',pbx_staff_denied::class);
    $reject(fn()=>$staff->extensionSettings('minutes','1000',['international_minutes'=>null],true),'Restricted admin cannot lift caps',pbx_staff_denied::class);
    $reject(fn()=>$staff->extensionSettings('minutes','1000',[],false),'Restricted access cannot see balances',pbx_staff_denied::class);
    $check($status===$read() && $q('select password from v_extensions where extension_uuid=?',[$x])->fetchColumn()===$password,'Preserve settings and SIP identity');
    $check($q("select openweb_user_minutes_period('Africa/Johannesburg','2026-12-31 21:59:59+00')")->fetchColumn()==='2026-12-01','Last second in the old month');
    $check($q("select openweb_user_minutes_period('Africa/Johannesburg','2026-12-31 22:00:00+00')")->fetchColumn()==='2027-01-01','Johannesburg month boundary precedes UTC midnight');
    $check($q("select openweb_user_minutes_period('UTC','2026-12-31 22:00:00+00')")->fetchColumn()==='2026-12-01','Independent PBX time zones');
    $reserve=static function(string $pool='national',?string $d=null,?string $id=null,string $n='1000') use ($q,$own,$x): array {
        $params=[$d??$own,$id??$x,$n,$pool,uuid(),uuid()];
        $row=$q('select * from openweb_user_minutes_reserve(?,?,?,?,?,?)',$params)->fetch(PDO::FETCH_ASSOC);
        return [$row['decision'],(int)$row['allowed_seconds'],[$params[0],$params[4],$params[5]]];
    };
    $answer=static fn(array $leg)=>$q('select allowed_seconds from openweb_user_minutes_answer(?,?,?)',$leg)->fetchColumn();
    $finish=static fn(array $leg)=>$q('select openweb_user_minutes_finish(?,?,?)',$leg)->fetchColumn();
    $elapse=static fn(array $leg,float $seconds)=>$q("update v_pbx_user_minutes set answered_at=clock_timestamp()-(?::numeric * interval '1 second') where lease_uuid=?",[$seconds,$leg[1]]);
    $check($reserve('international',$own,$second,'1001')[0]==='exhausted','Zero refuses provider admission');
    $check($reserve('national',$foreign)[0]==='unavailable','No admission across domains');
    $check($reserve('national',$own,$second)[0]==='unavailable','No substituted user identity');
    $check($reserve('premium')[0]==='unavailable','No unknown categories');
    $db->beginTransaction();
    [$decision,$remaining,$first]=$reserve();
    $check($decision==='admitted' && $remaining===60,'One minute reserves sixty seconds');
    $peer=new PDO($dsn,getenv('PGUSER')?:null,getenv('PGPASSWORD')?:null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $peer->exec("set search_path to $schema;set lock_timeout='150ms'");
    $race=$peer->prepare("select decision from openweb_user_minutes_reserve(?,?,?,?,?,?)");
    $raceParams=[$own,$x,'1000','national',uuid(),uuid()];
    try { $race->execute($raceParams);$check(false,'Simultaneous reservation was not serialized'); }
    catch (PDOException $error) { $check($error->getCode()==='55P03','Competing transaction takes the same lock'); }
    $db->commit();
    $race->execute($raceParams);$check($race->fetchColumn()==='busy','Parallel call cannot double-spend');
    [$result,$seconds,$other]=$reserve('international');
    $check($result==='admitted' && $seconds===120,'Different categories remain independent');
    $check($finish($other) && $finish($first) && !$finish($first),'Duplicate completion does not repeat a debit');
    $check($read()['usage']['national']['used_seconds']===0 && pbx_user_minutes::queueAlerts($db)===0,'No ring-time charge or alert');
    [$decision,$remaining,$midnight]=$reserve();
    $q("update v_pbx_user_minutes set period_start=(period_start-interval '1 month')::date,used_seconds=19,reserved_seconds=41 where lease_uuid=?",[$midnight[1]]);
    $check($answer($midnight)===60,'A call ringing over midnight takes its full budget from the answer month');
    $check((int)$q("select used_seconds from v_pbx_user_minutes where pool='national' order by period_start limit 1")->fetchColumn()===19,'The prior month retains its spend');
    $q("update v_pbx_user_minutes set period_start=(period_start+interval '1 month')::date where lease_uuid=?",[$midnight[1]]);
    $finish($midnight);
    $check($read()['usage']['national']['used_seconds']===0,'Answer month accounting does not leak into another period');
    $q("delete from v_pbx_user_minutes where pool='national'");
    foreach ([[47.4,48,80],[8.5,57,95],[2.4,60,100]] as [$elapsed,$spent,$threshold]) {
        [$result,$remaining,$claim]=$reserve();
        $check($result==='admitted' && $read()['usage']['national']['in_use'],'Pending call has a reservation');
        $check(!$answer([$foreign,$claim[1],$claim[2]]) && !$finish([$foreign,$claim[1],$claim[2]]),'Cross-domain events rejected');
        $check($answer($claim)===$remaining && !$answer($claim),'Only the first answer arms the budget');
        $elapse($claim,$elapsed);
        $check($finish($claim) && !$finish($claim),'Exactly one debit for answered call');
        $check($read()['usage']['national']['used_seconds']===$spent,'Charge connected seconds');
        $check(pbx_user_minutes::queueAlerts($db)===1 && pbx_user_minutes::queueAlerts($db)===0,'Only one email per threshold');
        $email=$q('select * from v_email_queue order by email_date desc limit 1')->fetch(PDO::FETCH_ASSOC);
        $check($email['email_to']===$input['email'] && $email['email_from']==='' && $email['email_status']==='waiting'
            && $email['domain_uuid']===$own && $email['hostname']===gethostname() && str_contains($email['email_subject'],$threshold.'%')
            && str_contains($email['email_body'],'National All Network Calling Minutes'),'Use the existing system mail queue and exact extension address');
    }
    $check($reserve()[0]==='exhausted' && $read()['usage']['national']['remaining_seconds']===0,'Refuse another call at the limit');
    [$result,$remaining,$leg]=$reserve('international');
    $check($result==='admitted' && $answer($leg)===120,'International still available');
    $elapse($leg,96.1);
    $check(pbx_user_minutes::queueAlerts($db)===1 && pbx_user_minutes::queueAlerts($db)===0,'Long calls trigger the 80% alert during conversation');
    $elapse($leg,126.0);
    $check($finish($leg) && $read()['usage']['international']['used_seconds']===120,'Timer latency never charges beyond quota');
    $q("alter table v_email_queue add constraint mock_failure check (false) not valid");
    $reject(fn()=>pbx_user_minutes::queueAlerts($db),'Mail row failure is retryable',PDOException::class);
    $q('alter table v_email_queue drop constraint mock_failure');
    $q('update v_pbx_tenants set enabled=false');
    $check(pbx_user_minutes::queueAlerts($db)===0,'Suspended tenant sends no alerts');
    $q('update v_pbx_tenants set enabled=true');
    $check(pbx_user_minutes::queueAlerts($db)===2 && pbx_user_minutes::queueAlerts($db)===0,'Queue all newly crossed levels exactly once');
    $check((int)$q("select count(*) from v_email_queue where email_subject like '%International Calling Minutes%'")->fetchColumn()===3,'Three international alerts');
    $check($save(['national_minutes'=>null])['national_minutes']===null,'Unlimit one pool');
    $check($save(['national_minutes'=>2])['usage']['national']['remaining_seconds']===60,'Editing a cap preserves usage');

    [$result,$remaining,$leg]=$reserve();$answer($leg);$elapse($leg,61);$finish($leg);
    $check(pbx_user_minutes::queueAlerts($db)===0,'Editing a cap never resends the same threshold this month');
    [$result,$remaining,$leg]=$reserve('national',$own,$second,'1001');
    $answer($leg);$elapse($leg,1800);$finish($leg);
    $check(pbx_user_minutes::queueAlerts($db)===3,'One completed call can cross every level');
    $check((int)$q('select count(*) from v_email_queue')->fetchColumn()===9,'Two users and three separate pools');
    $save(['national_minutes'=>10]);
    $q("delete from v_pbx_user_minutes where extension_uuid=? and pool='national'",[$x]);
    [$result,$remaining,$leg]=$reserve();$answer($leg);$elapse($leg,51.4);$finish($leg);
    $save(['national_minutes'=>1]);
    [$result,$remaining,$leg]=$reserve();
    $check($remaining===8 && $finish($leg) && pbx_user_minutes::queueAlerts($db)===0,'An unanswered call never emits a notification after a limit change');
    // A Voice 500 plan has one monthly allowance for all eligible external calls.
    $reader=$createKey(['pbx:read']);$writer=$createKey(['pbx:read','pbx:write']);
    $policy=['combined_minutes'=>500];
    $check($initial['combined_minutes']===null && $initial['usage']['combined']['remaining_seconds']===null,'Legacy users have no combined cap');
    $reject(fn()=>$request('POST',$reader,$policy),'Read-only key cannot select a combined cap',pbx_api_access_denied::class);
    $reject(fn()=>$request('POST',$writer,$policy,'/pbx/'.$foreign.'/extension-minutes/1000'),'Combined allowance does not cross tenant boundaries',pbx_api_access_denied::class);
    $reject(fn()=>$staff->save('user','1000',$input+$policy),'Department staff cannot submit a combined cap',pbx_staff_denied::class);
    $reject(fn()=>$admin->save('user','new',['name'=>'No email']+$policy),'Positive combined minutes require an email address');
    foreach (['500',false,true,1.5,[],1000000,-1] as $invalid)
        $reject(fn()=>$request('POST',$writer,['combined_minutes'=>$invalid]),'Combined JSON limit is a bounded integer');
    foreach (['national','international'] as $pool)
        $reject(fn()=>$request('POST',$writer,$policy+[$pool.'_minutes'=>0]),'Reject conflicting modes even if one cap is zero');
    $before=$read();
    $db->exec('alter table v_pbx_user_minutes rename constraint openweb_user_minutes_pool_v2 to old_pool_check');
    $reject(fn()=>$save($policy),'Reject shared limits before upgrading the carrier ledger',RuntimeException::class);
    $check($before===$read(),'Failed policy change keeps existing limits and balances');
    $db->exec('alter table v_pbx_user_minutes rename constraint old_pool_check to openweb_user_minutes_pool_v2');
    $shared=$request('POST',$writer,$policy);
    $check($shared['combined_minutes']===500 && $shared['national_minutes']===null && $shared['international_minutes']===null,'Combined cap replaces separate limits');
    $check($shared['usage']['combined']===['used_seconds'=>0,'remaining_seconds'=>30000,'in_use'=>false],'Voice 500 starts with 30000 seconds');
    $check($request('GET',$reader,[],'/pbx/'.$own.'/users/1000')['combined_minutes']===500,'User reads include the new policy');
    $admin->save('user','1000',$input);
    $reject(fn()=>$admin->save('user','1000',['email'=>'']+$input),'An active combined limit needs an email');
    $check($request('POST',$writer,['national_minutes'=>null])===$shared,'Omitting the shared cap preserves it');
    $db->beginTransaction();
    [$result,$seconds,$pending]=$reserve('national');
    $raceParams=[$own,$x,'1000','international',uuid(),uuid()];
    try { $race->execute($raceParams);$check(false,'Concurrent national and international reservations both succeeded'); }
    catch (PDOException $error) { $check($error->getCode()==='55P03','Both categories contend for the same row'); }
    $db->commit();
    $race->execute($raceParams);
    $check($race->fetchColumn()==='busy' && $finish($pending),'Cross-category race respects a committed reservation');
    [$result,$seconds,$leg]=$reserve('national');
    $check($seconds===30000 && $reserve('international')[0]==='busy' && $read()['usage']['combined']['in_use'],'Both categories compete for one lease');
    $check($answer($leg)===30000,'One timer owns the combined allowance');
    $elapse($leg,101.4);$finish($leg);
    [$result,$seconds,$leg]=$reserve('international');
    $check($seconds===29898 && $answer($leg)===29898,'International carrier leg sees national usage');
    $elapse($leg,30001);$finish($leg);
    $spent=$request('GET',$reader)['usage']['combined'];
    $check($spent['remaining_seconds']===0 && $spent['used_seconds']===30000 && !$spent['in_use'],'Report the exact shared debit');
    $check($reserve('national')[0]==='exhausted' && $reserve('international')[0]==='exhausted','Exhaustion blocks both categories');
    $check(pbx_user_minutes::queueAlerts($db)===3 && pbx_user_minutes::queueAlerts($db)===0,'Three unique shared threshold alerts');
    $check((int)$q("select count(*) from v_email_queue where email_subject like '%Combined National and International%' and email_body like '%share this allowance%' and email_body not like '%other calling allowance%'")->fetchColumn()===3,'Shared email text');
    $check($save(['combined_minutes'=>501])['usage']['combined']['remaining_seconds']===60,'Shared balance retained on cap change');
    $split=$save(['international_minutes'=>7]);
    $check($split['combined_minutes']===null && $split['national_minutes']===null && $split['usage']['international']['used_seconds']===120,'Separate limits restore their previous usage');
    $check($save(['combined_minutes'=>null])===$split,'Null only clears the named cap');
    $admin->save('user','1000',$input+['combined_minutes_mode'=>'limited','combined_minutes'=>'500']);
    $check($read()['usage']['combined']['remaining_seconds']===0,'Switching back preserves prior shared usage');
    $check($save(['combined_minutes'=>0])['combined_minutes']===0 && $reserve('national')[0]==='exhausted','A shared zero blocks outgoing minutes');
    $check($save(['combined_minutes'=>null])['combined_minutes']===null,'Release a shared cap explicitly');

    $wizard='/pbx/'.$own.'/user-wizard';
    $create=['request_uuid'=>uuid(),'name'=>'Voice plan','email'=>'voice@example.invalid','number'=>'1234']+$policy;
    $reject(fn()=>$request('POST',$reader,$create,$wizard),'Read-only key cannot create a Voice user',pbx_api_access_denied::class);
    $reject(fn()=>$request('POST',$writer,['email'=>'']+$create,$wizard),'Wizard requires email for alerts');
    $created=$request('POST',$writer,$create,$wizard);
    $check(!$created['replayed'] && $created['number']==='1234' && $created['did']===null,'Wizard creates a shared plan atomically');
    $check($request('GET',$reader,[],'/pbx/'.$own.'/extension-minutes/1234')['combined_minutes']===500,'Wizard allowance is available immediately');
    $check($request('POST',$writer,$create,$wizard)['replayed'],'Repeating a setup request returns the same extension');
    $reject(fn()=>$request('POST',$writer,['combined_minutes'=>501]+$create,$wizard),'Changing allowance breaks replay',DomainException::class);
    // Read only synthetic credentials for the newly provisioned extension.
    $credentials='/pbx/'.$own.'/actions/credentials';
    $target=['number'=>$created['number']];
    $credentialReader=$createKey(['credentials:read']);
    $reject(fn()=>$request('POST',$writer,$target,$credentials),'PBX read and write alone cannot read phone credentials',pbx_api_access_denied::class);
    $reject(fn()=>$request('POST',$credentialReader,$target,str_replace($own,$foreign,$credentials)),'Credential scope cannot select another tenant',pbx_api_access_denied::class);
    $reject(fn()=>$request('POST',$credentialReader,$policy),'Credential scope cannot set minutes',pbx_api_access_denied::class);
    $phone=$request('POST',$credentialReader,$target,$credentials);
    $check($phone['extension']==='1234' && $phone['domain']==='minutes.invalid' && $phone['account']==='ow-1234'
        && $phone['password']!=='' && $phone['password']===$q('select password from v_extensions where extension_uuid=?',[$created['extension_uuid']])->fetchColumn(),
        'Scoped credential read returns the matching provisioned phone identity');
    $check(!str_contains(json_encode($request('GET',$reader,[],'/pbx/'.$own.'/users/1234')),$phone['password'])
        && !str_contains(json_encode($q('select details from v_pbx_reseller_audit')->fetchAll(PDO::FETCH_COLUMN)),$phone['password']),
        'Ordinary user reads and audits omit private provisioning credentials');
    $q('update v_pbx_access_keys set revoked_at=now() where scopes=?::jsonb',[json_encode(['credentials:read'])]);
    $reject(fn()=>$request('POST',$credentialReader,$target,$credentials),'Revoked credential scope refused',pbx_api_access_denied::class);
    $old=['request_uuid'=>uuid(),'name'=>'Legacy','number'=>'1235'];
    $legacy=pbx_user_wizard::validated($old);
    $check(!array_key_exists('combined_minutes',$legacy) && $legacy===pbx_user_wizard::validated($old+['combined_minutes'=>null]),'Legacy requests retain their canonical hash');
    $form=(new pbx_user_wizard($admin))->createFromForm($old+['combined_minutes'=>'0','timeout'=>'20']);
    $check($form['number']==='1235' && $admin->config()['users']['1235']['combined_minutes']===0,'Wizard form accepts zero without email');
    $classic=$request('POST',$writer,['number'=>'1236']+$input+$policy,'/pbx/'.$own.'/users');
    $check($classic['id']==='1236' && $admin->config()['users']['1236']['combined_minutes']===500,'User creation API accepts shared allowance');

    $check((int)$q('select count(*) from v_pbx_user_minutes where domain_uuid=?',[$foreign])->fetchColumn()===0,'No rows for other tenants');
    $check($q("select config->'users' from v_pbx_restore where domain_uuid=?",[$foreign])->fetchColumn()==='[]','Foreign PBX unchanged');
    echo "PASS $checks user minute admin, serial admission, scope, rollover, debit and queued email checks.\n";
} finally {
    if ($db->inTransaction()) $db->rollBack();
    $db->exec("drop schema $schema cascade");
}
