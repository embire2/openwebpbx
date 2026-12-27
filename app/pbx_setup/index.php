<?php
require_once dirname(__DIR__,2).'/resources/require.php';
require_once PROJECT_ROOT.'/resources/check_auth.php';
$setup=new pbx_setup;
if(!$setup->canManage()){http_response_code(403);exit('Access denied.');}
header('Cache-Control: no-store');header('Referrer-Policy: no-referrer');
pbx_admin::openPreferred();$admin=new pbx_admin;
$view=is_string($_GET['view']??null)?$_GET['view']:'overview';
if($view==='staff'){header('Location: /app/pbx_staff/?view=staff');exit;}
if(isset($_GET['audio'])){
    try{$file=$admin->mediaFile((string)$_GET['audio']);$size=filesize($file['file_path']);$start=0;$end=$size-1;
        if(isset($_SERVER['HTTP_RANGE'])&&preg_match('/^bytes=(\d+)-(\d*)$/D',$_SERVER['HTTP_RANGE'],$m)){$start=(int)$m[1];$end=$m[2]!==''?min((int)$m[2],$end):$end;if($start>$end||$start>=$size){http_response_code(416);exit;}http_response_code(206);header('Content-Range: bytes '.$start.'-'.$end.'/'.$size);}
        header('Content-Type: audio/wav');header('X-Content-Type-Options: nosniff');header('Accept-Ranges: bytes');header('Content-Length: '.($end-$start+1));session_write_close();$f=fopen($file['file_path'],'rb');fseek($f,$start);$left=$end-$start+1;while($left>0&&!feof($f)){$buf=fread($f,min(1048576,$left));echo $buf;$left-=strlen($buf);}fclose($f);exit;
    }catch(Throwable){http_response_code(404);exit('Audio unavailable.');}
}
if(in_array($view,['wizard','review','import','import_preview'],true)||!$admin->restored()){$openweb_guided=true;require __DIR__.'/guided.php';exit;}
$operations=new pbx_operations;
$key=is_string($_GET['edit']??null)?$_GET['edit']:'';$error='';$credentials=null;$providerCheck=null;$networkChecks=null;$callPlan=null;
$types=['users'=>'user','voice'=>'trunk','departments'=>'department','hours'=>'hours','queues'=>'queue','ring_groups'=>'ring_group','receptionists'=>'receptionist','outbound'=>'outbound','incoming'=>'incoming','scripts'=>'script'];
if($_SERVER['REQUEST_METHOD']==='POST'){
    try{
        if(!(new token)->validate('/app/pbx_setup/index.php')){http_response_code(403);throw new RuntimeException('Your form expired. Refresh the page.');}
        if(($_POST['action']??'')==='phone_inspect'){$checked=(new pbx_phone_migration)->inspectUpload($_FILES['backup']??[]);$issueCount=count($checked['issues']);$_SESSION['pbx_setup_notice']=$checked['matched'].' / '.$checked['source_users'].' original user identities match. No settings or passwords were changed.'.($issueCount?' '.$issueCount.' identities need review: '.implode(', ',array_column($checked['issues'],'number')):'');header('Location: /app/pbx_setup/?view=phones');exit;}
        elseif(($_POST['action']??'')==='phone_prepare'){$configuration=null;$upload=$_FILES['phone_configuration']??[];if(($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){if(($upload['error']??null)!==UPLOAD_ERR_OK||!is_uploaded_file($upload['tmp_name']??'')||($upload['size']??0)>2097152)throw new InvalidArgumentException('Upload a plain phone export up to 2 MB.');$configuration=file_get_contents($upload['tmp_name']);}$move=(new pbx_phone_migration)->prepare($_POST,$configuration);header('Location: /app/pbx_setup/?view=phones&move='.rawurlencode($move));exit;}
        elseif(($_POST['action']??'')==='phone_export'){$file=(new pbx_phone_migration)->export((string)($_POST['move']??''),($_POST['export_kind']??'')==='original');header('Content-Type: application/octet-stream');header('Content-Disposition: attachment; filename="'.$file['filename'].'"');header('X-Content-Type-Options: nosniff');header('Content-Length: '.strlen($file['bytes']));echo $file['bytes'];exit;}
        elseif(($_POST['action']??'')==='phone_check'){(new pbx_phone_migration)->record($_POST);$_SESSION['pbx_setup_notice']='Phone test recorded against this saved configuration.';header('Location: /app/pbx_setup/?view=phones&move='.rawurlencode((string)$_POST['move']));exit;}
        elseif(($_POST['action']??'')==='accept_limitation'){(new pbx_phone_migration)->acceptLimitation($_POST);$_SESSION['pbx_setup_notice']='Source-data limitation recorded. The original Restore Report warning is retained.';header('Location: /app/pbx_setup/?view=phones');exit;}
        elseif(($_POST['action']??'')==='switch'){$setup->switchDomain((string)($_POST['domain']??''));header('Location: /app/pbx_setup/');exit;}
        if(($_POST['action']??'')==='call_me_back'){$_SESSION['pbx_setup_notice']=(new pbx_call_me_back)->action($_POST);header('Location: /app/pbx_setup/?view=call_me_back');exit;}
        elseif(($_POST['action']??'')==='job_action'&&in_array($view,['callbacks','wakeups'],true)){
            $wakeups=$view==='wakeups';
            $revision=is_string($_POST['job_revision']??null)?$_POST['job_revision']:'';
            $operations->jobAction((string)($_POST['job']??''),(string)($_POST['job_action']??''),$wakeups?'wakeup':'callback',$wakeups?$revision:null);
            $_SESSION['pbx_setup_notice']='Call request updated.';
            header('Location: /app/pbx_setup/?view='.$view,true,303);exit;
        }
        elseif(($_POST['action']??'')==='hotel_action'&&$view==='hotel'){
            $hotel=$_POST;
            $hotel['action']=$_POST['hotel_action']??'';
            $operations->hotelAction($hotel,true);
            $_SESSION['pbx_setup_notice']='Room updated.';
            header('Location: /app/pbx_setup/?view=hotel',true,303);exit;
        }
        elseif(($_POST['action']??'')==='assign_primary'&&$view==='voice'){
            if(!$admin->primarySummary($key))throw new DomainException('Select Porta Primary.');
            $saved=$admin->assignPrimary(array_intersect_key($_POST,array_flip(['extension','preferred_did','request_uuid'])));
            $_SESSION['pbx_setup_notice']=$saved['did'].' now rings extension '.$saved['extension'].'.';
            header('Location: /app/pbx_setup/?view=voice&edit='.rawurlencode($key).'#porta-primary',true,303);exit;
        }
        elseif(($_POST['action']??'')==='save_trunk_options'&&$view==='voice'){$_SESSION['pbx_setup_notice']=(new pbx_trunk_options)->save($key,$_POST);header('Location: /app/pbx_setup/?view=voice&edit='.rawurlencode($key).'#trunk-options');exit;}
        elseif(($_POST['action']??'')==='save_did'&&$view==='incoming'){$created=(new pbx_did_routes)->save($key?:'new',$_POST);$continueCallback=($_POST['destination']??'')==='CallMeBack:setup'||($_POST['setup_callback_next']??'')==='1';$_SESSION['pbx_setup_notice']=$continueCallback?'Incoming number saved. Call Me Back setup is next; it is not active yet.':'Incoming number saved. New calls use its selected destination.';if($continueCallback){header('Location: /app/pbx_setup/?view=call_me_back&service=new&incoming='.rawurlencode($created).'#cmb-service');}else header('Location: /app/pbx_setup/?view=incoming&saved='.rawurlencode($created));exit;}
        elseif(in_array($_POST['action']??'',['add_trunk_number','save_trunk_incoming'],true)){throw new InvalidArgumentException('Open DID Numbers to add or edit an incoming number in the new wizard.');}
        elseif(($_POST['action']??'')==='save'&&$view==='incoming'){throw new InvalidArgumentException('Use the DID number wizard to save this route.');}
        elseif(($_POST['action']??'')==='check_provider'&&$view==='voice')$providerCheck=$admin->checkTrunkProvider($key);
        elseif(($_POST['action']??'')==='add_provider'){$created=$admin->addProvider($_POST);$_SESSION['pbx_setup_notice']='Provider, main number and outside-call rule saved. The connection is off until you enable it.';header('Location: /app/pbx_setup/?view=first_calls&trunk='.rawurlencode($created['trunk']));exit;}
        elseif(($_POST['action']??'')==='connect_provider'){$trunk=(string)($_POST['trunk']??'');$count=$admin->connectProvider($trunk,$_POST);$_SESSION['pbx_setup_notice']='Provider and '.$count.' incoming-number routes enabled. Complete the call checks below.';header('Location: /app/pbx_setup/?view=first_calls&trunk='.rawurlencode($trunk));exit;}
        elseif(($_POST['action']??'')==='record_check'){(new pbx_core)->recordCheck($_POST);$_SESSION['pbx_setup_notice']='Phone test result recorded.';header('Location: /app/pbx_setup/?view=first_calls&trunk='.rawurlencode((string)$_POST['trunk']));exit;}
        elseif(($_POST['action']??'')==='network_check')$networkChecks=(new pbx_core)->network();
        elseif(($_POST['action']??'')==='plan_call_test')$callPlan=(new pbx_core)->callPlan($_POST);
        elseif(($_POST['action']??'')==='start_call_test'){$_SESSION['pbx_setup_notice']=(new pbx_core)->startCallTest($_POST);header('Location: /app/pbx_setup/?view=first_calls&trunk='.rawurlencode((string)$_POST['trunk']));exit;}
        elseif(($_POST['action']??'')==='calling_rules'){(new pbx_core)->saveRules($_POST);$_SESSION['pbx_setup_notice']='Call rules saved.';header('Location: /app/pbx_setup/?view=routing');exit;}
        elseif(($_POST['action']??'')==='enable_parking'){$admin->enableCallFeatures();$_SESSION['pbx_setup_notice']='Shared parking enabled for this PBX.';header('Location: /app/pbx_setup/?view=switchboard');exit;}
        elseif(($_POST['action']??'')==='welcome'&&$view==='users'){(new pbx_mobile_welcome(database::new()->db))->queue($key);$_SESSION['pbx_setup_notice']='Welcome message queued. The delivery status appears under Phone Provisioning.';header('Location: /app/pbx_setup/?view=users&edit='.rawurlencode($key));exit;}
        elseif(($_POST['action']??'')==='credentials')$credentials=$admin->credentials($key);
        elseif(($_POST['action']??'')==='phone_domain'){$name=(new pbx_sip_domains)->save($_POST);$_SESSION['pbx_setup_notice']='Phone domain saved: '.$name.'. Existing app accounts are preserved.';header('Location: /app/pbx_setup/?view=phones');exit;}
        elseif(($_POST['action']??'')==='disable_phone_domain'){(new pbx_sip_domains)->disable($_POST);$_SESSION['pbx_setup_notice']='Phone domain disabled.';header('Location: /app/pbx_setup/?view=phones');exit;}
        elseif(($_POST['action']??'')==='upload_audio'){$admin->uploadAudio($_FILES['prompt']??[]);$_SESSION['pbx_setup_notice']='Audio uploaded. Choose it as the prompt in a queue or digital receptionist.';header('Location: /app/pbx_setup/?view=handling');exit;}
        elseif(($_POST['action']??'')==='delete'&&isset($types[$view])){if(empty($_POST['confirm_delete']))throw new InvalidArgumentException('Confirm deletion.');$admin->delete($types[$view],$key);$_SESSION['pbx_setup_notice']='Deleted.';header('Location: /app/pbx_setup/?view='.rawurlencode($view));exit;}
        elseif(($_POST['action']??'')==='create_user'&&$view==='users'&&$key==='new'){
            if(($_POST['wizard_domain']??'')!==$_SESSION['domain_uuid'])throw new DomainException('Your active PBX changed. Open the intended PBX and start again.');
            $wizardPosted=true;
            $created=(new pbx_user_wizard($admin))->createFromForm($_POST);
            $_SESSION['pbx_user_created']=[
                'domain'=>$_SESSION['domain_uuid'],'actor'=>$_SESSION['user_uuid'],'number'=>$created['number'],
                'extension_uuid'=>$created['extension_uuid'],'did'=>$created['did'],'steps'=>$created['provisioning']['steps'],
                'notice'=>$created['notice']
            ];
            header('Location: /app/pbx_setup/?view=users&created='.rawurlencode($created['number']),true,303);exit;
        }
        elseif(($_POST['action']??'')==='save'&&isset($types[$view])){$admin->save($types[$view],$key,$_POST);$_SESSION['pbx_setup_notice']=$admin->saveNotice();header('Location: /app/pbx_setup/?view='.rawurlencode($view));exit;}
        else throw new InvalidArgumentException('Choose an action.');
    }catch(PDOException){$error='The change could not be saved. Check the details and try again.';}catch(Throwable $ex){$error=$ex->getMessage();}
}
$c=$admin->config();$report=$admin->report();$services=$admin->services();$notice=$_SESSION['pbx_setup_notice']??'';unset($_SESSION['pbx_setup_notice']);
$labels=['overview'=>'Dashboard','staff'=>'Staff Access','users'=>'Users','phones'=>'Phones','voice'=>'Voice & Chat','outbound'=>'Outbound Rules','departments'=>'Departments','hours'=>'Office Hours','handling'=>'Call Handling','queues'=>'Call Queues','ring_groups'=>'Ring Groups','receptionists'=>'Digital Receptionists','incoming'=>'DID Numbers','scripts'=>'Call Scripts','contacts'=>'Contacts','reports'=>'Reports','recordings'=>'Recordings','voicemails'=>'Voicemail','settings'=>'System','callbacks'=>'Queue Callbacks','call_me_back'=>'Call Me Back','hotel'=>'Hotel Services','wakeups'=>'Wake-up Calls','provider_setup'=>'Add SIP Trunk','first_calls'=>'First Calls','routing'=>'Call Routing','switchboard'=>'Switchboard','wallboard'=>'Wallboard','queue_reports'=>'Queue Reports'];
if(!isset($labels[$view]))$view='overview';
$readiness=in_array($view,['overview','voice','incoming','first_calls'],true)?$admin->trunkReadiness():null;
$e=static fn($s)=>htmlspecialchars(is_scalar($s)?(string)$s:'',ENT_QUOTES,'UTF-8');
$departmentName=static fn($name)=>in_array($name,['__DEFAULT','__DEFAULT__'],true)?'Default':($name==='__OW_CLIENTS'?'OpenWeb Clients':$name);
$token=(new token)->create('/app/pbx_setup/index.php');$csrf=static function()use($e,$token){echo '<input type="hidden" name="'.$e($token['name']).'" value="'.$e($token['hash']).'">';};
$input=static function(string $name,string $label,mixed $value='',string $type='text',string $extra='')use($e){echo '<label>'.$e($label).'<input type="'.$e($type).'" name="'.$e($name).'" value="'.$e($value).'" '.$extra.'></label>';};
$check=static function(string $name,string $label,bool $value=false,string $submitted='1')use($e){echo '<label class="setup-check-label"><input type="checkbox" name="'.$e($name).'" value="'.$e($submitted).'" '.($value?'checked':'').'><span>'.$e($label).'</span></label>';};
$select=static function(string $name,string $label,array $choices,mixed $value='',string $extra='')use($e){echo '<label>'.$e($label).'<select name="'.$e($name).'" '.$extra.'>';foreach($choices as $id=>$title)echo '<option value="'.$e($id).'" '.((string)$id===(string)$value?'selected':'').'>'.$e($title).'</option>';echo '</select></label>';};
$dest=static function(string $name,string $label,array $d=[])use($admin,$c,$select,$input){$select($name,$label,$admin->destinations($c),($d['type']??'None').':'.($d['number']??''),'data-destination');echo '<div data-external>';$input($name.'_external','External Number',$d['external']??'','tel');echo '</div>';};
$members=static function(array $selected)use($c,$check){$numbers=array_map('strval',array_column($selected,'number'));echo '<div class="admin-members">';foreach($c['users'] as $n=>$u)$check('members[]',$n.' · '.$u['name'],in_array((string)$n,$numbers,true),(string)$n);echo '</div>';};
$audioChoices=[''=>'None','keep-existing'=>'Keep Current Audio'];$audioIds=[];foreach($admin->media('prompts') as $audio){$audioChoices[$audio['media_uuid']]=$audio['title'];$audioIds[$audio['file_path']]=$audio['media_uuid'];}
$find=static function(array $rows,string $id,string $field='number'): ?array{foreach($rows as $r)if((string)($r[$field]??'')===$id)return $r;return null;};
$table=static function(array $headers,array $rows)use($e){echo '<div class="setup-table-wrap"><table class="setup-table"><thead><tr>';foreach($headers as $h)echo '<th>'.$e($h).'</th>';echo '</tr></thead><tbody>';foreach($rows as $row){echo '<tr data-search-row>';foreach($row as $cell)echo '<td>'.$cell.'</td>';echo '</tr>';}if(!$rows)echo '<tr><td colspan="'.count($headers).'">No items.</td></tr>';echo '</tbody></table></div>';};
$editLink=static fn($v,$id,$title)=>'<a href="?view='.$e($v).'&amp;edit='.$e($id).'">'.$e($title).'</a>';
$newLink=static fn($v,$title)=>'<a class="setup-button primary" href="?view='.$e($v).'&amp;edit=new">'.$e($title).'</a>';
$toolbar=static function(string $new=''){echo '<div class="admin-toolbar setup-form"><input type="search" data-search placeholder="Search" aria-label="Search this page">'.$new.'</div>';};
$trunkStatus=static function(array $status)use($e){return '<span class="trunk-status '.$e($status['tone']).'">'.$e($status['status']).'</span>';};
$department=static fn(string $number): array=>pbx_schedule::department($c,$number)??['number'=>'','name'=>''];
$document['title']=$labels[$view].' · Admin';require_once PROJECT_ROOT.'/resources/header.php';
?>
<link rel="stylesheet" href="/app/pbx_setup/setup.css?v=5"><link rel="stylesheet" href="/app/pbx_setup/core.css?v=1"><script src="/app/pbx_setup/admin.js?v=7" defer></script><?php if(in_array(PHP_OS_FAMILY,['Linux','Windows'],true)): ?><script src="/app/pbx_phone_health/admin-alerts.js?v=2" defer></script><?php endif; ?>
<main class="pbx-setup"><header class="setup-heading"><div><span class="setup-eyebrow">OPENWEB PBX · <?= $e(pbx_updates::version().' · Admin '.pbx_trunk_routes::VERSION) ?></span><h1>Admin</h1></div><form method="post" class="setup-form admin-switch"><?php $csrf(); ?><input type="hidden" name="action" value="switch"><select name="domain" aria-label="PBX"><?php foreach($services as $s): ?><option value="<?= $e($s['domain_uuid']) ?>" <?= $s['domain_uuid']===$_SESSION['domain_uuid']?'selected':'' ?>><?= $e($s['tenant_name'].' · '.$s['service_name']) ?></option><?php endforeach; ?></select><button class="setup-button" type="submit">Open</button></form></header>
<div class="setup-shell"><nav class="setup-nav" aria-label="Admin pages">
<?php foreach(['overview'=>'fa-chart-simple','users'=>'fa-users','phones'=>'fa-phone','voice'=>'fa-phone-volume','outbound'=>'fa-arrow-up-right-from-square','departments'=>'fa-building','hours'=>'fa-business-time','handling'=>'fa-diagram-project','call_me_back'=>'fa-phone-flip','switchboard'=>'fa-table-cells','wallboard'=>'fa-chart-simple','routing'=>'fa-route','contacts'=>'fa-address-book','reports'=>'fa-chart-column','recordings'=>'fa-microphone','voicemails'=>'fa-voicemail','import'=>'fa-hard-drive','hotel'=>'fa-hotel','settings'=>'fa-gear'] as $v=>$icon):$active=$view===$v||($v==='handling'&&in_array($view,['queues','ring_groups','receptionists','scripts','callbacks'],true))||($v==='voice'&&in_array($view,['incoming','provider_setup','first_calls'],true)); ?><a class="<?= $active?'selected':'' ?>" href="?view=<?= $v ?>"><i class="fa-solid <?= $icon ?>" aria-hidden="true"></i><?= $e($labels[$v]??'Import 3CX Backup') ?></a><?php endforeach; ?><a href="/app/pbx_greetings/"><i class="fa-solid fa-microphone-lines" aria-hidden="true"></i>Greetings</a><?php if(in_array(PHP_OS_FAMILY,['Linux','Windows'],true)): ?><a href="/app/pbx_phone_health/"><i class="fa-solid fa-heart-pulse" aria-hidden="true"></i>Phone Health</a><?php endif; ?><?php if(in_array(PHP_OS_FAMILY,['Linux','Windows'],true)): ?><a href="/app/pbx_protection/"><i class="fa-solid fa-hard-drive" aria-hidden="true"></i>Backup &amp; Restore</a><a href="/app/pbx_reseller/"><i class="fa-solid fa-box" aria-hidden="true"></i>Packages &amp; Resources</a><?php endif; ?><?php if((new pbx_access_keys)->grant((string)($_SESSION['user_uuid']??''),'pbx_api_key_manage')): ?>
  <a href="/app/pbx_api_keys/?domain=<?= $e(rawurlencode($_SESSION['domain_uuid'])) ?>"><i class="fa-solid fa-key" aria-hidden="true"></i>API Keys</a>
  <a href="/api-docs">API Documentation</a>
<?php endif; ?>
</nav><div class="setup-content" data-health-domain="<?= $e($_SESSION['domain_uuid']) ?>">
<?php if($error): ?><div class="setup-message error" role="alert"><?= $e($error) ?></div><?php endif; ?><?php if($notice): ?><div class="setup-message" role="status"><?= $e($notice) ?></div><?php endif; ?>
<?php if($providerCheck): ?><div class="setup-message <?= $providerCheck['tone']==='warning'?'warning':'' ?>" role="status"><strong>Saved provider check</strong><p><?= $e($providerCheck['message']) ?></p><p>Provider address: <?= $e($providerCheck['dns']) ?> · Connection: <?= $e($providerCheck['connection']) ?></p></div><?php endif; ?>
<section class="setup-card"><div class="admin-card-title"><h2><?= $e($labels[$view]) ?></h2><?php if($key): ?><a class="setup-button" href="?view=<?= $e($view) ?>">Back</a><?php endif; ?></div>
<?php if($view==='overview' && in_array(PHP_OS_FAMILY,['Linux','Windows'],true) && (new pbx_access_keys)->grant((string)($_SESSION['user_uuid']??''),'pbx_api_key_manage')): ?>
<div class="admin-toolbar">
    <a class="setup-button primary" href="/app/pbx_api_keys/?domain=<?= $e(rawurlencode($_SESSION['domain_uuid'])) ?>#create-api-key">Create API token</a>
    <a class="setup-button" href="/api-docs">API documentation</a>
</div>
<?php endif; ?>
<?php if(in_array($view,['provider_setup','first_calls','routing','switchboard','wallboard','queue_reports'],true)):require __DIR__.'/core.php';
elseif($view==='incoming'):require __DIR__.'/did-wizard.php';
elseif($view==='users'&&(($key==='new'&&($_GET['classic']??'')!=='1')||($key===''&&isset($_GET['created'])))):require __DIR__.'/user-wizard.php';
elseif($key&&isset($types[$view])):
    $row=$key==='new'?[]:match($view){'users'=>$c['users'][$key]??null,'voice'=>$c['trunks'][$key]??null,'departments','hours'=>$find($c['departments'],$key),'queues'=>$find($c['queues'],$key),'ring_groups'=>$find($c['ring_groups'],$key),'receptionists'=>$find($c['receptionists'],$key),'scripts'=>$find($c['scripts'],$key),'outbound'=>$find($c['outbound_rules'],$key,'rule_id'),'incoming'=>$find($c['inbound_rules'],$key,'rule_id'),default=>null};
    if($view==='users'&&$key==='new'){
        try{$suggestedExtension=$admin->nextExtension($c);}catch(InvalidArgumentException $ex){$suggestedExtension='';$error=$ex->getMessage();echo '<p role="alert">'.$e($error).'</p>';}
        $row['number']=is_string($_POST['number']??null)?$_POST['number']:$suggestedExtension;
    }
    if($row===null): ?><p>This item is not in your PBX.</p><?php else: ?>
    <?php if($view==='voice'&&$key!=='new')require __DIR__.'/trunk-routes.php'; ?>
    <form method="post" class="setup-form admin-form-tabs"><?php $csrf(); ?><input type="hidden" name="action" value="save">
    <?php require __DIR__.'/edit.php'; ?>
    <div class="setup-actions"><button data-edit-only class="setup-button primary" type="submit">Save</button><a class="setup-button" href="?view=<?= $e($view) ?>">Cancel</a></div></form>
    <?php if($view==='voice'&&$key!=='new')require __DIR__.'/trunk-options.php'; ?>
    <?php if($credentials): ?><div class="setup-message admin-credentials"><strong>Phone Provisioning</strong><dl class="setup-review"><?php foreach(['server'=>'Server','extension'=>'Extension / SIP User','account'=>'Authentication ID','password'=>'Authentication Password','domain'=>'Domain'] as $f=>$label): ?><div><dt><?= $label ?></dt><dd><?= $e($credentials[$f]) ?></dd></div><?php endforeach; ?></dl></div><?php endif; ?>
    <?php endif; ?>
    <?php if($row!==null&&$key!=='new'&&in_array($view,['users','queues','ring_groups','receptionists','outbound'],true)): ?><details><summary>Delete</summary><form method="post" class="setup-form"><?php $csrf(); ?><input type="hidden" name="action" value="delete"><?php $check('confirm_delete','Delete this item permanently'); ?><button type="submit" class="setup-button danger">Delete</button></form></details><?php endif; ?>
<?php elseif($view==='call_me_back'): require __DIR__.'/call_me_back.php';
elseif($view==='callbacks'): require __DIR__.'/operations.php';
elseif(in_array($view,['hotel','wakeups'],true)):
    $hotelOperations=$operations;
    $hotelScope=$hotelOperations->hotelScope($c);
    $hotelHome='/app/pbx_setup/?view=hotel';
    $hotelWakeups='/app/pbx_setup/?view=wakeups';
    $hotelWakeupPage=$view==='wakeups';
    require __DIR__.'/hotel.php';
elseif($view==='users'):
    $phonePresence=(new pbx_user_presence)->snapshot();$phoneStates=(array)$phonePresence['users'];
    echo '<link rel="stylesheet" href="/app/pbx_setup/user-status.css?v=1"><script src="/app/pbx_setup/user-status.js?v=1" defer></script><div data-phone-presence="'.$e($phonePresence['domain_uuid']).'">';
    $toolbar($newLink('users','Add User'));$rows=[];foreach($c['users'] as $n=>$u)$rows[]=[$editLink('users',$n,$u['name']),$e($n),pbx_user_presence::badge((string)$n,$phoneStates[(string)$n]??[]),pbx_user_presence::callStatus((string)$n,$phoneStates[(string)$n]??[]),$e($u['email']),$e($departmentName($department((string)$n)['name'])),$u['enabled']?'Enabled':'Disabled'];$table(['Name','Extension','Phone','Call Status','Email','Department','Enabled'],$rows);echo '</div>';
elseif($view==='voice'):
    $toolbar($newLink('provider_setup','Add SIP Trunk'));$rows=[];foreach($c['trunks'] as $n=>$t){$s=$readiness['trunks'][$n];$rows[]=[$editLink('voice',$n,$t['name']),$e($t['main_number']),$e($t['host']),$trunkStatus($s),'<span class="trunk-next">'.$e($s['next_step']).'</span>'];}$table(['SIP Trunk','Main Trunk Number','Server','Status','Next step'],$rows);
?>
<div class="setup-actions">
    <a class="setup-button" href="?view=incoming">DID Numbers</a>
    <?php if (in_array(PHP_OS_FAMILY,['Linux','Windows'],true)): ?>
        <a class="setup-button" href="<?= PROJECT_PATH ?>/app/pbx_vc_recordings/">VC Recordings</a>
    <?php endif; ?>
    <a class="setup-button primary" href="?view=first_calls">First Call Checklist</a>
</div>
<p class="setup-hint">Registration confirms provider sign-in. Incoming calls, outgoing calls, caller ID and two-way audio must pass before you replace 3CX.</p>
<?php elseif($view==='phones'):
    require __DIR__.'/phone_domain.php';require __DIR__.'/phone_migration.php';
    $toolbar();$rows=[];foreach($c['phones'] as $r)$rows[]=[$e($r['number']),$e($c['users'][$r['number']]['name']),$e(str_contains($r['template'],'fanvil')?'Fanvil':'Generic IP Phone'),$e($r['mac']),$editLink('users',$r['number'],'Phone Provisioning')];$table(['Extension','User','Phone','MAC Address','Configure'],$rows);
elseif(in_array($view,['departments','hours'],true)):
    $toolbar($view==='departments'?$newLink('departments','Add Department'):'');$rows=[];foreach($c['departments'] as $r)$rows[]=[$editLink($view,$r['number'],$departmentName($r['name'])),$e(count($r['members'])),$e(str_replace('_',' ',$r['timezone'])),($r['hours']['type']??'')==='AllHours'?'Always Open':'Office Hours',$editLink('departments',$r['number'],'Manage Company & Office Hours')];$table(['Department','Members','Timezone','Hours','Manage'],$rows);
elseif(in_array($view,['handling','queues','ring_groups','receptionists','scripts'],true)):
    if($view==='handling'): ?><div class="setup-actions"><a class="setup-button primary" href="?view=queues&amp;edit=new">Add Call Queue</a><a class="setup-button" href="?view=ring_groups&amp;edit=new">Add Ring Group</a><a class="setup-button" href="?view=receptionists&amp;edit=new">Add Digital Receptionist</a><a class="setup-button" href="?view=callbacks">Queue Callbacks</a><a class="setup-button" href="?view=call_me_back">Call Me Back</a></div><?php endif;
    $toolbar($view==='queues'?$newLink('queues','Add Call Queue'):($view==='ring_groups'?$newLink('ring_groups','Add Ring Group'):($view==='receptionists'?$newLink('receptionists','Add Digital Receptionist'):'')));$rows=[];foreach(['queues'=>'Call Queue','ring_groups'=>'Ring Group','receptionists'=>'Digital Receptionist','scripts'=>'Call Script'] as $kind=>$title){if($view!=='handling'&&$view!==$kind)continue;foreach($c[$kind] as $r)$rows[]=[$editLink($kind,$r['number'],$r['name']),$e($r['number']),$title,$e($department($r['number'])['name'])];}$table(['Name','Extension','Type','Department'],$rows);
elseif($view==='outbound'):
    $toolbar($newLink('outbound','Add Outbound Rule'));$rows=[];foreach($c['outbound_rules'] as $i=>$r)$rows[]=[$e($i+1),$editLink('outbound',$r['rule_id'],$r['name']),$e($r['prefix']?:'Any'),$e($r['lengths']?:'Any'),$e(implode(', ',array_map(fn($route)=>$c['trunks'][$route['trunk_id']]['name'],$r['routes'])))];$table(['Order','Name','Prefix','Length','Routes'],$rows);
elseif($view==='contacts'):
    $toolbar();$rows=[];foreach($c['contacts'] as $r)$rows[]=[$e(trim($r['first_name'].' '.$r['last_name'])),$e($r['company']),$e($r['phone']),$e($r['owner'])];$table(['Name','Company','Phone','User'],$rows);
elseif($view==='reports'):
    $page=max(0,(int)($_GET['page']??0));$rows=[];foreach($admin->history($page) as $r)$rows[]=[$e($r['start_time']),$e($r['owner_number']),$e($r['party_number']),$e($r['party_name']),$e($r['call_type']),$e($r['end_status'])];$table(['Time','User','Number','Name','Type','Result'],$rows);
?> <div class="setup-actions"><?php if($page>0): ?><a class="setup-button" href="?view=reports&amp;page=<?= $page-1 ?>">Previous</a><?php endif; ?><a class="setup-button" href="?view=reports&amp;page=<?= $page+1 ?>">Next</a><a class="setup-button" href="?view=queue_reports">Queue Reports</a><a class="setup-button" href="/app/xml_cdr/xml_cdr.php">Live Call Reports</a></div>
<?php elseif(in_array($view,['recordings','voicemails'],true)): ?>
<?php if ($view === 'recordings' && in_array(PHP_OS_FAMILY,['Linux','Windows'],true)): ?>
    <div class="setup-actions"><a class="setup-button" href="<?= PROJECT_PATH ?>/app/pbx_vc_recordings/">VC Recordings</a></div>
<?php endif; ?>
<?php if($view==='voicemails'): ?><div class="setup-actions"><a class="setup-button" href="/app/pbx_greetings/?source=text&amp;category=voicemail">Type a voicemail greeting</a></div><?php endif; ?>
<?php
    $page=max(0,(int)($_GET['page']??0));$rows=[];foreach($admin->media($view,$page) as $r)$rows[]=[$e($r['created_at']??''),$e($r['owner_number']??''),$e($r['title']),'<audio class="admin-audio" controls preload="none" src="?audio='.$e($r['media_uuid']).'">Audio</audio>'];$table(['Time','User','File','Play'],$rows);
?> <div class="setup-actions"><?php if($page>0): ?><a class="setup-button" href="?view=<?= $view ?>&amp;page=<?= $page-1 ?>">Previous</a><?php endif; ?><a class="setup-button" href="?view=<?= $view ?>&amp;page=<?= $page+1 ?>">Next</a></div>
<?php elseif($view==='settings'): ?><div class="setup-link-list"><?php if(permission_exists('pbx_update_instance')&&(new pbx_updates)->instanceAdmin()): ?><a class="setup-link" href="/app/pbx_mobile/push.php"><i class="fa-solid fa-mobile-screen"></i><div><strong>Incoming Call Wake-up</strong><span>Android notifications for sleeping phones.</span></div></a><?php endif; ?><?php if(permission_exists('pbx_update_manage')): ?><a class="setup-link" href="/app/pbx_updates/"><i class="fa-solid fa-cloud-arrow-down"></i><div><strong>Updates</strong><span>Server and Android app updates.</span></div></a><?php endif; ?><?php if(permission_exists('smtp_settings_manage')): ?><a class="setup-link" href="/app/smtp_settings/"><i class="fa-solid fa-envelope"></i><div><strong>Email</strong><span>Outgoing mail server and IP Authentication.</span></div></a><?php endif; ?><?php if((new pbx_backups)->canView()): ?><a class="setup-link" href="/app/pbx_backups/"><i class="fa-solid fa-shield-halved"></i><div><strong>Backups</strong><span>Encrypted scheduled backups.</span></div></a><?php endif; ?><a class="setup-link" href="?view=import"><i class="fa-solid fa-hard-drive"></i><div><strong>Backup & Restore</strong></div></a><a class="setup-link" href="/app/tenant_services/"><i class="fa-solid fa-building"></i><div><strong>Tenants & Templates</strong></div></a><a class="setup-link" href="?view=wizard"><i class="fa-solid fa-plus"></i><div><strong>Add PBX</strong></div></a><a class="setup-link" href="/core/users/users.php"><i class="fa-solid fa-user-shield"></i><div><strong>Administrators</strong></div></a></div>
<?php else: ?>
<p><?= ($c['origin']??'')==='OpenWeb PBX'?'Your OpenWeb PBX is ready to configure.':'Restored from your 3CX V20 backup.' ?></p><div class="setup-counts"><?php foreach(['Users'=>count($c['users']),'SIP Trunks'=>count($c['trunks']),'Call Queues'=>count($c['queues']),'Digital Receptionists'=>count($c['receptionists'])] as $label=>$count): ?><div><strong><?= $count ?></strong><span><?= $label ?></span></div><?php endforeach; ?></div>
<div class="setup-message warning"><strong>Before You Replace 3CX</strong><p>Review the provider settings and arrange your provider change before turning on trunks and incoming numbers. Use Phone Provisioning under Users to connect phones.</p></div>
<div class="trunk-readiness"><h3>Calling readiness</h3><ul><li><strong><?= (int)$readiness['counts']['off'] ?> of <?= (int)$readiness['counts']['trunks'] ?> trunks are off.</strong> <a class="admin-link" href="?view=voice">Review Voice &amp; Chat</a></li><li><strong><?= (int)$readiness['counts']['incoming_off'] ?> of <?= (int)$readiness['counts']['incoming_total'] ?> incoming numbers are off.</strong> <a class="admin-link" href="?view=incoming">Review DID Numbers</a></li><li><?= (int)$readiness['counts']['missing_credentials'] ?> trunks need authentication details; <?= (int)$readiness['counts']['missing_provider_ips'] ?> need their provider server address reviewed.</li><?php if($readiness['counts']['missing_audio_support']): ?><li><?= (int)$readiness['counts']['missing_audio_support'] ?> trunks use an audio format that needs extra server support. Open Voice &amp; Chat for details.</li><?php endif; ?><li><strong>Carrier calling is not verified.</strong> Test incoming and outgoing calls, correct caller ID, transfers, emergency routing and two-way audio before completing the change.</li></ul><p class="setup-hint">A registered trunk or a successful connection check does not verify carrier calls.</p></div>
<div class="setup-actions"><a class="setup-button primary" href="?view=first_calls">First Call Setup</a><a class="setup-button" href="?view=routing">Check Call Routing</a><?php if(in_array(PHP_OS_FAMILY,['Linux','Windows'],true)&&((new pbx_access_keys)->grant((string)($_SESSION['user_uuid']??''),'pbx_tenant_backup')||(new pbx_backups)->canView())): ?><a class="setup-button" href="/app/pbx_protection/">Backup &amp; Restore</a><?php elseif((new pbx_backups)->canView()): ?><a class="setup-button" href="/app/pbx_backups/">Backups</a><?php endif; ?></div><h3><?= ($c['origin']??'')==='OpenWeb PBX'?'PBX Overview':'Restore Report' ?></h3>
<?php $rows=[];foreach(['users'=>'Users','trunks'=>'SIP Trunks','departments'=>'Departments','queues'=>'Call Queues','receptionists'=>'Digital Receptionists','ring_groups'=>'Ring Groups','phones'=>'Phones','inbound_rules'=>'DID Numbers','outbound_rules'=>'Outbound Rules','recordings'=>'Recordings','voicemail_messages'=>'Voicemail Messages','voicemail_greetings'=>'Voicemail Greetings','prompts'=>'Audio Files','call_history'=>'Call History','contacts'=>'Contacts'] as $k=>$label)$rows[]=[$label,$e($report[$k]??0)];$table(['Restored','Items'],$rows);if(!empty($report['notes'])): ?><h3>Needs Attention</h3><?php $rows=[];foreach($report['notes'] as $n)$rows[]=[$e($n['category']),$e($n['count']),$e($n['reason'])];$table(['Item','Count','Details'],$rows);endif; ?>
<?php endif; ?>
<?php if($view==='handling'&&$key===''): ?><div class="setup-actions"><a class="setup-button primary" href="/app/pbx_greetings/?source=text&amp;category=announcement">Type a prompt</a><a class="setup-button" href="/app/pbx_greetings/">Manage Greetings</a></div><details><summary>Upload Audio</summary><form method="post" enctype="multipart/form-data" class="setup-form"><?php $csrf(); ?><input type="hidden" name="action" value="upload_audio"><div class="setup-fields"><label>Prompt<input type="file" name="prompt" accept=".wav" required><small>WAV audio, up to 25 MB.</small></label></div><button class="setup-button" type="submit">Upload</button></form></details><?php endif; ?>
</section></div></div></main>
<?php require_once PROJECT_ROOT.'/resources/footer.php'; ?>
