<?php
/** CLI-only, idempotent first installation. Secrets are read from a private file. */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$web=$argv[1]??'';$stage=$argv[2]??'';
require $web.'/resources/require.php';
$db=$database->db;$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
if(PHP_OS_FAMILY==='Windows'&&in_array($stage,['migrate','admin'],true)){
 require_once __DIR__.'/windows-log.php';
 $log=openweb_windows_log::initialize($db,(string)config::load()->get('switch.conf.dir',''),config::load()->get('switch.log.dir',null));
 settings::clear_cache();
 echo json_encode(['windows_log'=>$log],JSON_THROW_ON_ERROR)."\n";
}
function sql(string $q,array $p=[]): PDOStatement {global $db;$s=$db->prepare($q);$s->execute($p);return $s;}
function openweb_install_onboarding_policy(): void {
 // Only the fresh installer sets this process-scoped flag. Ordinary upgrades
 // must preserve every existing installation's registration choice and state.
 if(getenv('OPENWEB_FRESH_ONBOARDING_REQUIRED')!=='true')return;
 if(!filter_var(config::load()->get('openweb.onboarding_required','false'),FILTER_VALIDATE_BOOLEAN))throw new RuntimeException('Fresh registration policy is missing.');
 sql('update v_pbx_onboarding_policy set required=true,canonical_host=? where singleton=true',[pbx_paths::host()]);
}
if($stage==='domain'){
 if(!sql('select domain_uuid from v_domains where domain_name=?',[pbx_paths::host()])->fetchColumn())sql('insert into v_domains(domain_uuid,domain_name,domain_description,domain_enabled) values(?,?,?,true)',[uuid(),pbx_paths::host(),'OpenWeb PBX platform']);
 echo "Platform domain initialized.\n";exit;
}
if($stage==='xml'){
 save_var_xml();
 echo "Call-engine variables saved.\n";exit;
}
if($stage==='upgrade_defaults'){
 if(PHP_OS_FAMILY!=='Windows')throw new RuntimeException('The Windows upgrade initializer requires Windows.');
 $previous=$argv[3]??'';
 $initializer=new pbx_upgrade_defaults($db,$web,$previous);
 $counts=$initializer->apply();
 $phrases=$initializer->voicemailFiles((string)config::load()->get('switch.conf.dir'));
 echo json_encode(['additive_upgrade_defaults'=>$counts,'phrase_compatibility'=>$phrases],JSON_THROW_ON_ERROR)."\n";exit;
}
if($stage==='migrate'){
 // The currently installed updater runs this candidate migration after backing
 // up private configuration and stopping the call engine, including 1.0.4 hosts.
 if(PHP_OS_FAMILY==='Linux'){
  require_once __DIR__.'/normalize-codec-modules.php';
  $codecXmlChanged=openweb_normalize_codec_modules();
  // The following --defaults step regenerates this file from v_modules. Keep
  // that source consistent even when an operator already repaired the XML.
  $codecSettingsChanged=openweb_normalize_codec_module_settings($db);
  if($codecXmlChanged||$codecSettingsChanged)echo "Conflicting passthrough audio module disabled.\n";
 }
 foreach(['tenant_services/resources/install.sql','pbx_tenant_domains/resources/install.sql','tenant_api/resources/install.sql','pbx_onboarding/resources/install.sql','smtp_settings/resources/install.sql','pbx_setup/resources/install.sql','pbx_setup/resources/restore.sql','pbx_setup/resources/jobs.sql','pbx_setup/resources/call_me_back.sql','pbx_greetings/resources/install.sql','pbx_mobile/resources/install.sql', 'pbx_updates/resources/install.sql','pbx_backups/resources/install.sql','voicemails/resources/voicemail_without_pins.sql'] as $file)$db->exec(file_get_contents($web.'/app/'.$file));
 if(in_array(PHP_OS_FAMILY,['Linux','Windows'],true))foreach(['pbx_reseller/resources/install.sql','pbx_reseller/resources/team_admin.sql','pbx_protection/resources/install.sql','pbx_vc_recordings/resources/install.sql','pbx_hosted/resources/call-policy.sql','pbx_commerce/resources/install.sql'] as $file)$db->exec(file_get_contents($web.'/app/'.$file));
openweb_install_onboarding_policy();
$db->exec(file_get_contents($web.'/app/pbx_setup/resources/phone_health.sql'));
$db->exec(file_get_contents($web.'/app/pbx_setup/resources/user-minutes.sql'));
foreach(['pbx_setup/resources/hotel-front-desk.sql','pbx_setup/resources/hotel-phone.sql','pbx_hotel_minibar/resources/install.sql'] as $file){
 $db->exec(file_get_contents($web.'/app/'.$file));
}
 if(PHP_OS_FAMILY==='Linux'&&is_file(__DIR__.'/install-support.py')){
  $command='python3 '.escapeshellarg(__DIR__.'/install-support.py');passthru($command,$result);
  if($result!==0)throw new RuntimeException('The instance backup worker could not be installed.');
 }
 foreach(['cache.location'=>['cache','location','text'],'cache.method'=>['cache','method','text'],'switch.voicemail.dir'=>['switch','voicemail','dir'],'switch.recordings.dir'=>['switch','recordings','dir'],'switch.storage.dir'=>['switch','storage','dir'],'switch.sounds.dir'=>['switch','sounds','dir'],'switch.scripts.dir'=>['switch','scripts','dir']] as $key=>$parts){
  $value=config::load()->get($key);if($value==='')continue;
  $s=sql('update v_default_settings set default_setting_value=?,default_setting_enabled=true where default_setting_category=? and default_setting_subcategory=? and default_setting_name=?',[$value,...$parts]);
  if(!$s->rowCount())sql('insert into v_default_settings(default_setting_uuid,default_setting_category,default_setting_subcategory,default_setting_name,default_setting_value,default_setting_enabled) values(?,?,?,?,?,true)',[uuid(),...$parts,$value]);
 }
 if(PHP_OS_FAMILY==='Linux')pbx_music::install($db);
 pbx_phone_auth::configure($db);$cache=new cache;$cache->delete(gethostname().':configuration:sofia.conf');$cache->delete('configuration:sofia.conf');
 pbx_meet_install::apply($db);
 pbx_meet_install::tls();
 if(PHP_OS_FAMILY==='Linux'&&is_file(__DIR__.'/install-meet.py')){passthru('python3 '.escapeshellarg(__DIR__.'/install-meet.py'),$result);if($result!==0)throw new RuntimeException('The meeting web connection could not be installed.');}
 settings::clear_cache();
 echo "PBX schema is ready.\n";exit;
}
if($stage!=='admin')throw new RuntimeException('Choose the installation stage.');
$private=getenv('OPENWEB_SETUP_SECRETS');if(!$private||!is_file($private))throw new RuntimeException('Private setup settings are missing.');
$input=json_decode(file_get_contents($private),true,512,JSON_THROW_ON_ERROR);
$email=$input['AdminEmail'];$password=$input['AdminPassword'];
if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($password)<8)throw new InvalidArgumentException('Use a valid administrator email and a password of at least eight characters.');
$domain=sql('select domain_uuid from v_domains where domain_name=?',[pbx_paths::host()])->fetchColumn();
$user=sql('select user_uuid from v_users where lower(username)=lower(?)',[$email])->fetchColumn();
if(!$user){
 $db->beginTransaction();try{
  $group=sql("select group_uuid from v_groups where group_name='superadmin' and domain_uuid is null")->fetchColumn();if(!$group)throw new RuntimeException('Default administrator permissions are unavailable.');
  $user=uuid();sql("insert into v_users(user_uuid,domain_uuid,username,user_email,password,user_enabled,user_type) values(?,?,?,?,?,true,'default')",[$user,$domain,$email,$email,password_hash($password,PASSWORD_DEFAULT)]);
  sql("insert into v_user_groups(user_group_uuid,domain_uuid,user_uuid,group_uuid,group_name) values(?,?,?,?,'superadmin')",[uuid(),$domain,$user,$group]);$db->commit();
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
unset($input,$password);
foreach(['tenant_services/resources/install.sql','pbx_tenant_domains/resources/install.sql','tenant_api/resources/install.sql','pbx_onboarding/resources/install.sql','smtp_settings/resources/install.sql','pbx_setup/resources/install.sql','pbx_setup/resources/restore.sql','pbx_setup/resources/jobs.sql','pbx_setup/resources/call_me_back.sql','pbx_greetings/resources/install.sql','pbx_mobile/resources/install.sql', 'pbx_updates/resources/install.sql','pbx_backups/resources/install.sql','voicemails/resources/voicemail_without_pins.sql'] as $file)$db->exec(file_get_contents($web.'/app/'.$file));
if(in_array(PHP_OS_FAMILY,['Linux','Windows'],true))foreach(['pbx_reseller/resources/install.sql','pbx_reseller/resources/team_admin.sql','pbx_protection/resources/install.sql','pbx_vc_recordings/resources/install.sql','pbx_hosted/resources/call-policy.sql','pbx_commerce/resources/install.sql'] as $file)$db->exec(file_get_contents($web.'/app/'.$file));
openweb_install_onboarding_policy();
$db->exec(file_get_contents($web.'/app/pbx_setup/resources/phone_health.sql'));
$db->exec(file_get_contents($web.'/app/pbx_setup/resources/user-minutes.sql'));
foreach(['pbx_setup/resources/hotel-front-desk.sql','pbx_setup/resources/hotel-phone.sql','pbx_hotel_minibar/resources/install.sql'] as $file){
 $db->exec(file_get_contents($web.'/app/'.$file));
}
pbx_meet_install::apply($db);
pbx_meet_install::tls();
if(getenv('OPENWEB_RESTORE_SERVER')==='true'){settings::clear_cache();echo "Administrator ready. This replacement server is empty and ready for backup restore.\n";exit;}
$_SESSION=['user_uuid'=>$user,'domain_uuid'=>$domain,'domain_name'=>pbx_paths::host(),'user'=>['domain_uuid'=>$domain]];
$tenant=sql('select tenant_uuid from v_pbx_tenants where owner_user_uuid=?',[$user])->fetchColumn();
if(!$tenant){$tenant=uuid();$home=uuid();$slug='company-'.substr(str_replace('-','',$tenant),0,12);sql('insert into v_domains(domain_uuid,domain_name,domain_description,domain_enabled) values(?,?,?,true)',[$home,$slug.'.'.pbx_paths::host(),'My company']);sql('insert into v_pbx_tenants(tenant_uuid,tenant_name,slug,home_domain_uuid,owner_user_uuid,invite_email) values(?,?,?,?,?,?)',[$tenant,'My company',$slug,$home,$user,$email]);}
$service=sql('select domain_uuid from v_pbx_services where tenant_uuid=? limit 1',[$tenant])->fetchColumn();
if(!$service){
 $manager=new pbx_tenants($db);$template=$manager->saveTemplate(['template_name'=>'Business PBX','published'=>'1','description'=>'An empty PBX, ready for users and a provider.','config'=>['timezone'=>'Africa/Johannesburg','extension_start'=>100,'extension_count'=>0,'extension_limit'=>100,'trunks'=>[],'rules'=>[],'settings'=>[]]]);
 $id=$manager->provision(['tenant_uuid'=>$tenant,'template_uuid'=>$template,'service_name'=>'Main PBX','slug'=>'main','request_uuid'=>uuid()]);$service=sql('select domain_uuid from v_pbx_services where service_uuid=?',[$id])->fetchColumn();
}
$realm=sql('select domain_name from v_domains where domain_uuid=?',[$service])->fetchColumn();
$_SESSION['domain_uuid']=$service;$_SESSION['domain_name']=$realm;$admin=new pbx_admin($db);
if(!$admin->restored()){$db->beginTransaction();try{$admin->initialize($realm,'Africa/Johannesburg');$db->commit();}catch(Throwable $e){$db->rollBack();throw $e;}}
if(!$admin->config()['users'])foreach(['100'=>'Reception','101'=>'Office'] as $number=>$name)$admin->save('user','new',['number'=>(string)$number,'name'=>$name,'profile'=>'Available','timeout'=>'20','enabled'=>'1','voicemail_enabled'=>'1','voicemail_email'=>'None']);
if(PHP_OS_FAMILY==='Linux')pbx_music::install($db);
settings::clear_cache();
echo "Administrator and Main PBX are ready.\n";
