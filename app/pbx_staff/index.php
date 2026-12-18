<?php
require_once dirname(__DIR__,2).'/resources/require.php';require_once PROJECT_ROOT.'/resources/check_auth.php';
header('Cache-Control: no-store');header('Referrer-Policy: no-referrer');header('X-Content-Type-Options: nosniff');
pbx_admin::openPreferred();$access=new pbx_staff_access;
if(!$access->owner()&&!$access->active()){http_response_code(403);exit('Your staff access is unavailable. Ask your PBX administrator.');}
$owner=$access->owner();$admin=new pbx_admin(null,$owner?null:$access);$accounts=new pbx_staff_accounts;
$tab=is_string($_GET['view']??null)?$_GET['view']:'people';$key=is_string($_GET['edit']??null)?$_GET['edit']:'';
$labels=['people'=>'People','personal'=>'My Phone','speed_dials'=>'Speed Dial','hours'=>'Office Hours','queues'=>'Call Queues','ring_groups'=>'Ring Groups','receptionists'=>'Digital Receptionists','voice'=>'SIP Trunks','switchboard'=>'Switchboard','queue_reports'=>'Queue Reports','reports'=>'Call History','recordings'=>'Recordings','voicemails'=>'Voicemail','hotel'=>'Hotel Services','hotel_wakeups'=>'Wake-up Calls','staff'=>'Staff Access'];
$cap=['hours'=>'hours','queues'=>'routing','ring_groups'=>'routing','receptionists'=>'routing','voice'=>'providers','switchboard'=>'live','queue_reports'=>'reports','recordings'=>'recordings','staff'=>'staff'];
if(!isset($labels[$tab])||(isset($cap[$tab])&&!$access->can($cap[$tab])&&!($tab==='hours'&&$access->can('override')))){http_response_code(403);exit('Your role does not allow this page.');}
$hotelTab=in_array($tab,['hotel','hotel_wakeups'],true);
$hotelVisible=$owner||$access->can('hotel_reception')||$access->can('hotel_housekeeping');
if($hotelTab){
    $hotelOperations=new pbx_operations;
    try{
        $hotelScope=$hotelOperations->hotelScope();
        if($tab==='hotel_wakeups'&&!$hotelScope['owner']&&$hotelScope['reception']===[])throw new pbx_staff_denied('Wake-up calls require reception access.');
    }catch(pbx_staff_denied $exception){http_response_code(403);exit($exception->getMessage());}
}
$canEdit=static function($type,$id,$c)use($access){try{$access->validateEdit($type,(string)$id,[],$c);return true;}catch(pbx_staff_denied){return false;}};
$types=['people'=>'user','hours'=>'hours','queues'=>'queue','ring_groups'=>'ring_group','receptionists'=>'receptionist','voice'=>'trunk'];$error='';$notice=$_SESSION['pbx_staff_notice']??'';unset($_SESSION['pbx_staff_notice']);$invitation=null;$credentials=null;
try{
 if($_SERVER['REQUEST_METHOD']==='POST'){
  if(!(new token)->validate('/app/pbx_staff/index.php')){http_response_code(403);throw new pbx_staff_denied('Refresh the page and try again.');}
  $action=$_POST['action']??'';
  if($action==='grant'&&$tab==='staff'){$r=$accounts->grant($_POST);$invitation=$r['invitation_url'];$notice=$r['created']?'Invitation ready. The user chooses their own web password.':'Staff role updated. Their existing web and phone passwords are unchanged.';if($r['email_queued'])$notice.=' Email queued through the global mail server.';}
  elseif($action==='renew'&&$tab==='staff'){$r=$accounts->renew((string)($_POST['role_id']??''),!empty($_POST['email_invitation']));$invitation=$r['invitation_url'];$notice='New invitation ready. The old link is no longer valid.';}
  elseif($action==='revoke'&&$tab==='staff'){$accounts->revoke((string)($_POST['role_id']??''));$notice='Role revoked.';}
  elseif($action==='override'&&$tab==='hours'){$access->overrideHours($_POST);$notice='Office-hour status updated.';}
  elseif($action==='speed_dials'&&$tab==='speed_dials'){(new pbx_cmb_speed_dials)->save((string)($_POST['account_uuid']??''),$_POST);$_SESSION['pbx_staff_notice']='Your nine speed-dial slots were saved.';header('Location: /app/pbx_staff/?view=speed_dials');exit;}
  elseif($action==='hotel_action'&&$tab==='hotel'){
    $hotel=$_POST;$hotel['action']=$_POST['hotel_action']??'';
    $hotelOperations->hotelAction($hotel,true);
    $_SESSION['pbx_staff_notice']='Room updated.';
    header('Location: /app/pbx_staff/?view=hotel',true,303);exit;
  }
  elseif($action==='job_action'&&$tab==='hotel_wakeups'){
    $revision=is_string($_POST['job_revision']??null)?$_POST['job_revision']:'';
    $hotelOperations->jobAction((string)($_POST['job']??''),(string)($_POST['job_action']??''),'wakeup',$revision);
    $_SESSION['pbx_staff_notice']='Wake-up call updated.';
    header('Location: /app/pbx_staff/?view=hotel_wakeups',true,303);exit;
  }
  elseif($action==='personal'&&$tab==='personal'&&!$owner){$admin->savePersonal($_POST);$notice='Your status was saved.';}
  elseif($action==='check_provider'&&$tab==='voice'){$providerCheck=$admin->checkTrunkProvider($key);$notice=$providerCheck['message']??'Provider check complete.';}
  elseif($action==='welcome'&&$tab==='people'){(new pbx_mobile_welcome(database::new()->db))->queue($key);$notice='Welcome message queued. Inbox delivery is not yet confirmed.';}
  elseif($action==='credentials'&&$tab==='people'){$credentials=$admin->credentials($key);}
  elseif($action==='save'&&isset($types[$tab])){$admin->save($types[$tab],$key,$_POST);$_SESSION['pbx_staff_notice']=$admin->saveNotice();header('Location: /app/pbx_staff/?view='.rawurlencode($tab));exit;}
  elseif($action==='delete'&&isset($types[$tab])){if(empty($_POST['confirm_delete']))throw new InvalidArgumentException('Confirm deletion first.');if(!$owner&&$key===$access->ownNumber())throw new pbx_staff_denied('You cannot delete your own staff extension.');$admin->delete($types[$tab],$key);header('Location: /app/pbx_staff/?view='.rawurlencode($tab));exit;}
  else throw new pbx_staff_denied('This action is not available for your role.');
 }
}catch(pbx_staff_denied$ex){http_response_code(403);$error=$ex->getMessage();}catch(Throwable$ex){$error=$ex instanceof PDOException?'The change could not be saved. Check the details and try again.':$ex->getMessage();}
$full=$admin->config();if($key!==''&&isset($types[$tab]))try{$access->validateEdit($types[$tab],$key,$key==='new'?['department'=>$_GET['department']??'']:[],$full);}catch(pbx_staff_denied$ex){http_response_code(403);exit($ex->getMessage());}$c=$access->filtered($full);$e=static fn($s)=>htmlspecialchars(is_scalar($s)?(string)$s:'',ENT_QUOTES,'UTF-8');$token=(new token)->create('/app/pbx_staff/index.php');
$csrf=static function()use($token,$e){echo '<input type="hidden" name="'.$e($token['name']).'" value="'.$e($token['hash']).'">';};
$input=static function($name,$label,$value='',$type='text',$extra='')use($e){echo '<label>'.$e($label).'<input name="'.$e($name).'" type="'.$e($type).'" value="'.$e($value).'" '.$extra.'></label>';};
$check=static function($name,$label,$value=false,$submitted='1')use($e){echo '<label class="setup-check-label"><input type="checkbox" name="'.$e($name).'" value="'.$e($submitted).'" '.($value?'checked':'').'><span>'.$e($label).'</span></label>';};
$select=static function($name,$label,$choices,$value='',$extra='')use($e){echo '<label>'.$e($label).'<select name="'.$e($name).'" '.$extra.'>';foreach($choices as$id=>$name)echo '<option value="'.$e($id).'" '.((string)$id===(string)$value?'selected':'').'>'.$e($name).'</option>';echo '</select></label>';};
$dest=static function($name,$label,$d=[])use($c,$admin,$select,$input){$select($name,$label,$admin->destinations($c),($d['type']??'None').':'.($d['number']??''),'data-destination');echo '<div data-external>';$input($name.'_external','External Number',$d['external']??'','tel');echo '</div>';};
$members=static function($selected)use($c,$access,$full,$check){$numbers=array_map('strval',array_column($selected,'number'));echo '<div class="admin-members">';foreach($c['users']as$n=>$u)if($access->permits('routing',(string)$n,$full,true))$check('members[]',$n.' · '.$u['name'],in_array((string)$n,$numbers,true),(string)$n);echo '</div>';};
$department=static fn($n)=>$n==='new'?['number'=>$_GET['department']??'']:(pbx_schedule::department($c,(string)$n)??['number'=>'']);
$readiness=$tab==='voice'?$admin->trunkReadiness():['trunks'=>[]];$trunkStatus=static fn($state)=>$e($state['status']);
$departmentName=static fn($name)=>in_array($name,['__DEFAULT','__DEFAULT__'],true)?'Default':$name;
$audioChoices=[''=>'None','keep-existing'=>'Keep Current Audio'];$audioIds=[];foreach($admin->media('prompts')as$audio){$audioChoices[$audio['media_uuid']]=$audio['title'];$audioIds[$audio['file_path']]=$audio['media_uuid'];}
$document['title']=$labels[$tab].' · My PBX';require PROJECT_ROOT.'/resources/header.php';
?>
<link rel="stylesheet" href="/app/pbx_setup/setup.css?v=5"><link rel="stylesheet" href="/app/pbx_setup/core.css?v=1"><link rel="stylesheet" href="/app/pbx_staff/staff.css?v=1"><script src="/app/pbx_setup/admin.js?v=5" defer></script>
<main class="pbx-setup pbx-staff"><header class="setup-heading"><div><span class="setup-eyebrow">OPENWEB PBX · MY PBX</span><h1><?= $e($labels[$tab]) ?></h1></div><?php if($owner): ?><a class="setup-button" href="/app/pbx_setup/">PBX Administration</a><?php endif; ?></header>
<nav class="admin-nav" aria-label="My PBX"><?php foreach($labels as$v=>$label)if($v!=='hotel_wakeups'&&($v!=='hotel'||$hotelVisible)&&(!isset($cap[$v])||$access->can($cap[$v])||($v==='hours'&&$access->can('override')))): ?><a href="?view=<?= $e($v) ?>" class="<?= $tab===$v?'active':'' ?>"><?= $e($label) ?></a><?php endif; ?><a href="/app/pbx_api_keys/">API Keys</a><a href="/api-docs">API Documentation</a></nav>
<?php if($error): ?><p class="setup-message error" role="alert"><?= $e($error) ?></p><?php endif; ?><?php if($notice): ?><p class="setup-message" role="status"><?= $e($notice) ?></p><?php endif; ?>
<?php if($invitation): ?><div class="setup-message"><p>Share this one-use invitation privately. It expires in 48 hours.</p><input aria-label="Private staff invitation" type="url" readonly value="<?= $e($invitation) ?>"></div><?php endif; ?>
<?php if($credentials): ?><details open><summary>Private Phone Details</summary><dl><?php foreach($credentials as$k=>$v): ?><dt><?= $e(ucwords($k)) ?></dt><dd><?= $e($v) ?></dd><?php endforeach; ?></dl></details><?php endif; ?>
<?php if($key!==''&&isset($types[$tab])):
 $kind=$types[$tab];$savedStaffTab=$tab;$access->validateEdit($kind,$key,$key==='new'?['department'=>$_GET['department']??'']:[],$full);$view=$tab==='people'?'users':$tab;$row=null;
 if($key==='new'){$row=[];if($kind==='user')$row['number']=$admin->nextExtension();}
 elseif($kind==='user')$row=$c['users'][$key]??null;
 else foreach($c[$tab==='voice'?'trunks':($tab==='hours'?'departments':$tab)]??[]as$item)if((string)$item['number']===$key)$row=$item;
 if($row===null){http_response_code(404);echo '<p>Item unavailable.</p>';}
 else{$suggestedExtension=$kind==='user'&&$key==='new'?$row['number']:'';$row['department']=$row['department']??($_GET['department']??''); ?>
 <form method="post" class="setup-form"><?php $csrf(); ?><input type="hidden" name="action" value="save"><?php require PROJECT_ROOT.'/app/pbx_setup/edit.php';$tab=$savedStaffTab; ?><button data-edit-only class="setup-button primary">Save</button></form><?php if($key!=='new'&&$kind!=='hours'&&$key!==$access->ownNumber()): ?><form method="post" class="setup-form"><?php $csrf(); ?><input type="hidden" name="action" value="delete"><?php $check('confirm_delete','I want to delete this item'); ?><button class="setup-button">Delete</button></form><?php endif; ?>
 <?php } ?>
<?php elseif($tab==='staff'): ?>
<p>Roles apply only to the selected department. Staff use their own web login. Their SIP passwords stay unchanged.</p>
<form method="post" class="setup-form"><?php $csrf(); ?><input type="hidden" name="action" value="grant"><div class="setup-fields"><?php $select('number','User',array_column($c['users'],'name','number'));$select('department','Department',array_column(array_filter($c['departments'],fn($d)=>in_array((string)$d['number'],$access->departments('staff',$full),true)),'name','number'));$roles=pbx_staff_access::roles();if(!$owner)unset($roles['owner']);$select('role','Role',$roles);$input('email','Web Login Email','','email','required');$check('email_invitation','Email the invitation through the global mail server'); ?></div><button class="setup-button primary">Save Staff Access</button></form>
<div class="setup-table-wrap"><table class="setup-table"><thead><tr><th>Web Login</th><th>Department</th><th>Role</th><th>Status</th><th></th></tr></thead><tbody><?php foreach($access->staff()as$r): ?><tr><td><?= $e($r['username']) ?></td><td><?= $e(array_column($c['departments'],'name','number')[$r['department_id']]??'Unavailable') ?></td><td><?= $e(pbx_staff_access::roles()[$r['role']]) ?></td><td><?= !$r['enabled']?'Revoked':(filter_var($r['user_enabled'],FILTER_VALIDATE_BOOLEAN)?'Enabled':'Invitation Pending') ?></td><td><?php if($r['enabled']): ?><form method="post"><?php $csrf(); ?><input type="hidden" name="action" value="revoke"><input type="hidden" name="role_id" value="<?= $e($r['staff_role_uuid']) ?>"><button class="setup-button">Revoke</button></form><?php if(!filter_var($r['user_enabled'],FILTER_VALIDATE_BOOLEAN)): ?><form method="post"><?php $csrf(); ?><input type="hidden" name="action" value="renew"><input type="hidden" name="role_id" value="<?= $e($r['staff_role_uuid']) ?>"><?php $check('email_invitation','Email new invitation'); ?><button class="setup-button">Renew Invitation</button></form><?php endif; ?><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div>
<?php elseif($hotelTab):
    $hotelHome='/app/pbx_staff/?view=hotel';
    $hotelWakeups='/app/pbx_staff/?view=hotel_wakeups';
    $hotelWakeupPage=$tab==='hotel_wakeups';
    require PROJECT_ROOT.'/app/pbx_setup/hotel.php';
elseif($tab==='speed_dials'):require __DIR__.'/speed_dials.php'; ?>
<?php elseif($tab==='personal'):$own=$access->ownNumber($full);$me=$full['users'][$own]??null; ?>
<?php if($me): ?><p><?= $e($me['name'].' · '.$own) ?></p><a class="setup-button" href="/app/pbx_mobile/?extension=<?= $e($own) ?>">Connect OpenWebPBX Free Phone</a><form method="post" class="setup-form"><?php $csrf(); ?><input type="hidden" name="action" value="personal"><div class="setup-fields"><?php $select('profile','My Status',array_combine(array_keys($me['profiles']),array_keys($me['profiles'])),$me['profile']); ?></div><button class="setup-button primary">Save My Status</button></form><?php else: ?><p>Your administrator account is not linked to a personal extension.</p><?php endif; ?>
<?php elseif($tab==='people'): ?>
<?php $phonePresence=(new pbx_user_presence)->snapshot();$phoneStates=(array)$phonePresence['users']; ?>
<link rel="stylesheet" href="/app/pbx_setup/user-status.css?v=1"><script src="/app/pbx_setup/user-status.js?v=1" defer></script>
<div class="setup-table-wrap" data-phone-presence="<?= $e($phonePresence['domain_uuid']) ?>"><table class="setup-table"><thead><tr><th>Extension</th><th>Name</th><th>Phone</th><th>Call Status</th><th></th></tr></thead><tbody><?php foreach($c['users']as$n=>$u): ?><tr><td><?= $e($n) ?></td><td><?= $e($u['name']) ?></td><td><?= pbx_user_presence::badge((string)$n,$phoneStates[(string)$n]??[]) ?></td><td><?= pbx_user_presence::callStatus((string)$n,$phoneStates[(string)$n]??[]) ?></td><td><?php if($canEdit('user',$n,$full)): ?><a href="?view=people&amp;edit=<?= $e($n) ?>">Edit</a><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div>
<?php if($access->can('users')): ?><div class="setup-actions"><?php foreach($c['departments']as$d)if(in_array((string)$d['number'],$access->departments('users',$full),true)): ?><a class="setup-button primary" href="?view=people&amp;edit=new&amp;department=<?= $e($d['number']) ?>">Add User · <?= $e($d['name']) ?></a><?php endif; ?></div><?php endif; ?>
<?php elseif($tab==='hours'): ?>
<?php foreach($c['departments']as$d):if(!in_array((string)$d['number'],array_merge($access->departments('hours',$full),$access->departments('override',$full)),true))continue; ?><section><h2><?= $e($departmentName($d['name'])) ?></h2><?php if(in_array((string)$d['number'],$access->departments('hours',$full),true)): ?><a class="setup-button" href="?view=hours&amp;edit=<?= $e($d['number']) ?>">Edit Office Hours</a><?php endif; ?><?php if(in_array((string)$d['number'],$access->departments('override',$full),true)): ?><form method="post" class="setup-form"><?php $csrf(); ?><input type="hidden" name="action" value="override"><input type="hidden" name="department" value="<?= $e($d['number']) ?>"><div class="setup-fields"><?php $select('state','Temporary Status',['automatic'=>'Follow Office Hours','open'=>'Open','closed'=>'Closed']);$input('minutes','For These Minutes','60','number','min="1" max="1440"'); ?></div><button class="setup-button">Apply Status</button></form><?php endif; ?></section><?php endforeach; ?>
<?php elseif(in_array($tab,['queues','ring_groups','receptionists','voice'],true)): ?>
<div class="setup-table-wrap"><table class="setup-table"><thead><tr><th>Number</th><th>Name</th><th></th></tr></thead><tbody><?php foreach($c[$tab==='voice'?'trunks':$tab]as$r): ?><tr><td><?= $e($r['number']) ?></td><td><?= $e($r['name']) ?></td><td><?php if($access->permits($cap[$tab],(string)$r['number'],$full,true)): ?><a href="?view=<?= $e($tab) ?>&amp;edit=<?= $e($r['number']) ?>">Edit</a><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div>
<?php foreach($c['departments']as$d)if(in_array((string)$d['number'],$access->departments($cap[$tab],$full),true)): ?><a class="setup-button" href="?view=<?= $e($tab) ?>&amp;edit=new&amp;department=<?= $e($d['number']) ?>">Add <?= $e($labels[$tab]) ?> · <?= $e($d['name']) ?></a><?php endif; ?>
<?php elseif($tab==='switchboard'): ?><div data-core-board="switchboard" data-parking="<?= !empty($full['parking_enabled'])?'true':'false' ?>"><p class="core-live-status" role="status">Connecting to live calls…</p><div class="core-live-calls"></div><h2>People</h2><input class="core-people-search" type="search" placeholder="Search people" aria-label="Search people"><div class="core-live-people"></div><div class="core-live-queues"></div></div><script src="/app/pbx_setup/core.js?v=2" defer></script>
<?php elseif($tab==='queue_reports'):$r=(new pbx_core)->queueReport(); ?><div class="setup-table-wrap"><table class="setup-table"><thead><tr><th>Queue</th><th>Answered</th><th>Abandoned</th><th>Callbacks Connected</th></tr></thead><tbody><?php foreach($r['queues']as$q): ?><tr><td><?= $e($q['name']) ?></td><td><?= $e($q['calls']['answered']) ?></td><td><?= $e($q['calls']['abandoned']) ?></td><td><?= $e($q['callbacks']['completed']) ?></td></tr><?php endforeach; ?></tbody></table></div>
<?php elseif($tab==='reports'): ?><div class="setup-table-wrap"><table class="setup-table"><thead><tr><th>Time</th><th>User</th><th>Number</th><th>Result</th></tr></thead><tbody><?php foreach($admin->history()as$r): ?><tr><td><?= $e($r['start_time']) ?></td><td><?= $e($r['owner_number']) ?></td><td><?= $e($r['party_number']) ?></td><td><?= $e($r['end_status']) ?></td></tr><?php endforeach; ?></tbody></table></div>
<?php elseif(in_array($tab,['recordings','voicemails'],true)): ?><ul><?php foreach($admin->media($tab)as$r): ?><li><?= $e($r['title']) ?> <audio controls preload="none" src="/app/pbx_staff/audio.php?id=<?= $e($r['media_uuid']) ?>"></audio></li><?php endforeach; ?></ul><?php endif; ?>
</main><?php require PROJECT_ROOT.'/resources/footer.php'; ?>
