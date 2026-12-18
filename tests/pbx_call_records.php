<?php
if(PHP_SAPI!=='cli')exit(2);require dirname(__DIR__).'/resources/require.php';
class call_records115 extends pbx_call_records {public string $folder;protected function directory():string{return $this->folder;}}
$db=$database->db;$schema='records115_'.bin2hex(random_bytes(6));$folder=sys_get_temp_dir().'/records115-'.bin2hex(random_bytes(6));mkdir($folder,0700);$n=0;$q=static function($sql,$p=[])use($db){$s=$db->prepare($sql);$s->execute($p);return$s;};$ok=static function($v,$m)use(&$n){if(!$v)throw new RuntimeException($m);$n++;};$xml=static function($id,$d,$realm,$origin='1000',$target='1001'){return '<cdr><variables><uuid>'.$id.'</uuid><domain_uuid>'.$d.'</domain_uuid><domain_name>'.$realm.'</domain_name><openweb_scope_origin>'.$origin.'</openweb_scope_origin><openweb_scope_target>'.$target.'</openweb_scope_target></variables></cdr>';};
try{$db->exec('create schema '.$schema);$db->exec('set search_path to '.$schema.',public');foreach(['v_domains','v_xml_cdr','v_pbx_restore','v_pbx_call_history','v_pbx_provider_attempts']as$t)$db->exec('create table '.$t.'(like public.'.$t.' including all)');$d=uuid();$other=uuid();$q("insert into v_domains(domain_uuid,domain_name,domain_enabled)values(?,'cdr115.invalid',true),(?,'other115.invalid',true)",[$d,$other]);$ext=uuid();$q("insert into v_pbx_restore(domain_uuid,source_version,config)values(?,'fictional',?::jsonb)",[$d,json_encode(['users'=>['1000'=>['extension_uuid'=>$ext,'name'=>'Fictional caller'],'1001'=>['extension_uuid'=>uuid(),'name'=>'Fictional recipient']]])]);$worker=new call_records115($db);$worker->folder=$folder;
$put=static function($id,$bytes)use($folder){$p=$folder.'/a_'.$id.'.cdr.xml';file_put_contents($p,$bytes);touch($p,time()-10);return$p;};$call=uuid();$q("insert into v_xml_cdr(xml_cdr_uuid,domain_uuid,direction,billsec,start_epoch,answer_epoch,end_epoch,caller_id_number,destination_number)values(?,?,'local',10,100,101,111,'1000','1001')",[$call,$d]);$bytes=$xml($call,$d,'cdr115.invalid');$p=$put($call,$bytes);$r=$worker->tick();$ok($r['imported']===1&&!file_exists($p),'Successful durable record not removed');$ok((int)$q('select count(*) from v_pbx_call_history')->fetchColumn()===2,'Both real participants not recorded');$ok(json_decode($q('select json from v_xml_cdr where xml_cdr_uuid=?',[$call])->fetchColumn(),true)['variables']['openweb_scope_origin']==='1000','Trusted scope missing');$put($call,$bytes);$worker->tick();$ok((int)$q('select count(*) from v_pbx_call_history')->fetchColumn()===2,'Retry duplicated history');
$call2=uuid();$q("insert into v_xml_cdr(xml_cdr_uuid,domain_uuid,direction,billsec,start_epoch,answer_epoch,end_epoch)values(?,?,'local',10,200,201,211)",[$call2,$d]);$p2=$put($call2,$xml($call2,$d,'cdr115.invalid'));$db->exec("create function fail115() returns trigger language plpgsql as 'begin raise exception ''fictional retry'';end'; create trigger fail115 before insert on v_pbx_call_history for each row execute function fail115()");$r=$worker->tick();$ok($r['retained']===1&&is_file($p2),'Database failure lost durable spool');$ok($q('select json from v_xml_cdr where xml_cdr_uuid=?',[$call2])->fetchColumn()===null,'Partial enrichment committed');$db->exec('drop trigger fail115 on v_pbx_call_history');$r=$worker->tick();$ok($r['imported']===1&&!file_exists($p2),'Failed import did not recover');$ok((int)$q('select count(*) from v_pbx_call_history')->fetchColumn()===4,'Recovered history missing or duplicated');
$_SESSION=['authorized'=>true,'user_uuid'=>uuid(),'domain_uuid'=>$d,'domain_name'=>'cdr115.invalid'];
$admin=new pbx_admin($db);
$q("update v_xml_cdr set status='missed', missed_call=true, last_app='playback',last_arg='silence_stream://200',billsec=27 where xml_cdr_uuid=?",[$call]);
$q("update v_pbx_call_history set end_status='Answered',answer_time=start_time where domain_uuid=?",[$d]);
$q("update v_xml_cdr set status='answered',bridge_uuid=?,hold_accum_seconds=2 where xml_cdr_uuid=?",[uuid(),$call2]);
$put($call2,str_replace('</variables>','<bridge_epoch>204</bridge_epoch></variables>',$xml($call2,$d,'cdr115.invalid')));
$worker->tick();
foreach(['1001','1000'] as $owner){
    $log=$admin->extensionCallLog($owner);
    $ok(!$log['more'] && count($log['rows'])===2,'Wrong extension log length');
    [$connected,$greeting]=$log['rows'];
    $ok($connected['answered']===true && $connected['talk_seconds']===5,'IVR or hold counted as conversation');
    $ok($greeting['end_status']==='Voicemail' && $greeting['answered']===false && $greeting['talk_seconds']===0 && $greeting['answer_time']===null,'Legacy voicemail marked answered');
    $ok($admin->history(0,$owner)[1]['end_status']==='Voicemail','Reports disagree with Call Log');
    $ok(!array_intersect(['xml_cdr_uuid','bridge_uuid','last_arg','json','source_id'],array_keys($connected)),'Raw switch metadata disclosed');
}
$save=uuid();
$q("insert into v_xml_cdr(xml_cdr_uuid,domain_uuid,direction,billsec,start_epoch,answer_epoch,end_epoch,status,caller_id_number,destination_number)values(?,?,'local',27,300,300,327,'answered','1000','1001')",[$save,$d]);
$put($save,str_replace('</variables>','<voicemail_action>save</voicemail_action></variables>',$xml($save,$d,'cdr115.invalid')));
$worker->tick();
$ok((int)$q("select count(*) from v_pbx_call_history where end_status='Voicemail' and answer_time is null")->fetchColumn()===2,'New voicemail stored with a false answer');
$ok($admin->extensionCallLog('1001')['rows'][0]['party_number']==='1000','Incoming CLI lost');
$ok($admin->extensionCallLog('1000')['rows'][0]['party_number']==='1001','Outgoing destination lost');
$ok(pbx_call_outcome::native(['status'=>'failed','bridge_uuid'=>uuid(),'billsec'=>7])['answered']===false,'Failed outbound attempt counted');
$ok(pbx_call_outcome::native(['status'=>'answered','billsec'=>7])['answered']===null,'Media-only answer counted');
$ok(pbx_call_outcome::native(['status'=>'busy','bridge_uuid'=>uuid()])['status']==='Busy','Busy status lost');
$ok(pbx_call_outcome::native(['status'=>'answered','bridge_epoch'=>8,'start_epoch'=>7,'end_epoch'=>8])['answered']===true,'Sub-second answer lost');
$ok(pbx_call_outcome::native(['status'=>'answered','voicemail_action'=>'check'])['status']==='Mailbox access','Mailbox retrieval counted as a caller');
$q("insert into v_pbx_call_history(history_uuid,domain_uuid,owner_number,call_type,start_time,answer_time,end_time,end_status,source_id)
    select gen_random_uuid(),?,'1001','2',to_timestamp(i),to_timestamp(i+1),to_timestamp(i+75),'0',i::text from generate_series(401,501) i",[$d]);
$log=$admin->extensionCallLog('1001');
$ok($log['more'] && count($log['rows'])===100 && $log['rows'][0]['talk_seconds']===74,'Restored call duration or first page incorrect');
$ok(count($admin->extensionCallLog('1001',1)['rows'])===4 && !$admin->extensionCallLog('1001',1)['more'],'Pagination lost calls');
$ok(count($admin->extensionCallLog('1000')['rows'])===3,'Other extension history visible');
$_SESSION['domain_uuid']=$other;
$ok((new pbx_admin($db))->extensionCallLog('1001')['rows']===[],'Extension history crossed PBXs');
$foreign=uuid();$q('insert into v_xml_cdr(xml_cdr_uuid,domain_uuid)values(?,?)',[$foreign,$other]);$foreignPath=$put($foreign,$xml($foreign,$d,'cdr115.invalid'));$r=$worker->tick();$ok($r['quarantined']===1&&!is_file($foreignPath),'Cross-domain CDR UUID was accepted');$ok($q('select domain_uuid from v_xml_cdr where xml_cdr_uuid=?',[$foreign])->fetchColumn()===$other,'Foreign call changed');
$bad=uuid();$put($bad,'<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><cdr/>');$r=$worker->tick();$ok($r['quarantined']===1,'Unsafe XML was read');$locked=uuid();$pl=$put($locked,$xml($locked,$d,'cdr115.invalid'));$l=fopen($folder.'/.openweb-import.lock','c');flock($l,LOCK_EX|LOCK_NB);$ok(array_sum($worker->tick())===0&&is_file($pl),'Concurrent importer ignored spool lock');flock($l,LOCK_UN);fclose($l);unlink($pl);echo "PASS: $n native call-record durability, idempotence, privacy and isolation controls\n";
}finally{if($db->inTransaction())$db->rollBack();$db->exec('set search_path to public');$db->exec('drop schema if exists '.$schema.' cascade');$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as$f){if($f->isDir()&&!$f->isLink())rmdir($f->getPathname());else unlink($f->getPathname());}rmdir($folder);}
