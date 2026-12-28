<?php
require_once dirname(__DIR__,2).'/resources/require.php';
require_once PROJECT_ROOT.'/resources/check_auth.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

$respond=static function(int $status,array $body,bool $rotate=false): never {
    if($rotate){
        $token=(new token)->create('/app/pbx_setup/trunk-diagnostics.php');
        $body['token']=['name'=>$token['name'],'hash'=>$token['hash']];
    }
    http_response_code($status);
    echo json_encode($body,JSON_THROW_ON_ERROR);
    exit;
};
if($_SERVER['REQUEST_METHOD']!=='POST'){
    header('Allow: POST');
    $respond(405,['error'=>'Use the saved trunk editor.']);
}
$action=$_POST['action']??null;
$key=$_POST['trunk']??null;
$gateway=$_POST['gateway_uuid']??null;
$domain=$_POST['domain_uuid']??null;
// A background refresh must never switch the session to another PBX.
if(!is_string($domain)||!is_uuid($domain)||$domain!==($_SESSION['domain_uuid']??null))
    $respond(409,['error'=>'Reopen the trunk in the selected PBX.']);
if(!is_string($key)||$key===''||strlen($key)>160||!is_string($gateway)||!is_uuid($gateway)||
    !in_array($action,['check','status'],true))
    $respond(404,['error'=>'Choose a saved trunk.']);
try{
    if(!(new token)->validate('/app/pbx_setup/trunk-diagnostics.php'))$respond(403,['error'=>'Reopen the trunk.']);
}catch(Throwable){
    $respond(403,['error'=>'Reopen the trunk.']);
}
try{
    $access=new pbx_staff_access;
    $admin=new pbx_admin(null,$access->owner()?null:$access);
    $result=$admin->trunkDiagnostics($key,$gateway,$action==='check');
    $respond(200,['domain_uuid'=>$domain,'gateway_uuid'=>$gateway]+$result,true);
}catch(pbx_staff_denied){
    $respond(403,['error'=>'Provider access required.']);
}catch(InvalidArgumentException){
    $respond(404,['error'=>'The saved trunk is unavailable.']);
}catch(OverflowException){
    header('Retry-After: 15');
    $respond(429,['error'=>'Wait before checking again.'],true);
}catch(Throwable){
    $respond(503,['error'=>'Trunk diagnostics are temporarily unavailable.'],true);
}
