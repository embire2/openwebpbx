<?php
$no_session=true;
$_SESSION=[];
ini_set('display_errors','0');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');

function minibar_reply(int $status,array $payload): never {
    http_response_code($status);
    echo json_encode($payload,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (!in_array(PHP_OS_FAMILY,['Linux','Windows'],true)) {
    minibar_reply(404,['error'=>'Minibar is unavailable on this release.']);
}
if (!in_array($_SERVER['HTTPS']??'',['on','1'],true)) {
    minibar_reply(403,['error'=>'Use the secure HTTPS address.']);
}
if (isset($_SERVER['HTTP_ORIGIN'])) {
    minibar_reply(403,['error'=>'Use the minibar connector from your hotel server.']);
}
$method=$_SERVER['REQUEST_METHOD']??'';
if (!in_array($method,['GET','POST'],true)) {
    header('Allow: GET, POST');
    minibar_reply(405,['error'=>'Use GET to receive charges and POST to acknowledge a charge.']);
}
try {
    require_once dirname(__DIR__,2).'/resources/require.php';
    $minibar=new pbx_hotel_minibar;
    $domain=$minibar->connect($_SERVER['HTTP_AUTHORIZATION']??'',$_SERVER['REMOTE_ADDR']??'');
    if ($method==='GET') {
        minibar_reply(200,['schema'=>1,'pending'=>$minibar->pending($domain)]);
    }

    if (!preg_match('/^application\/json(?:\s*;|$)/i',$_SERVER['CONTENT_TYPE']??'')) {
        minibar_reply(415,['error'=>'Send application/json.']);
    }
    $body=file_get_contents('php://input',false,null,0,2049);
    if ($body===false || strlen($body)>2048) {
        minibar_reply(413,['error'=>'Send a single acknowledgement up to 2 KB.']);
    }
    $payload=json_decode($body,true,8,JSON_THROW_ON_ERROR);
    if (!is_array($payload) || count($payload)!==2 ||
        !isset($payload['event_uuid'],$payload['posting_reference'])) {
        minibar_reply(400,['error'=>'Send only event_uuid and posting_reference.']);
    }
    minibar_reply(200,['schema'=>1,'posted'=>$minibar->acknowledge($domain,$payload)]);
} catch (pbx_api_access_denied $error) {
    header('WWW-Authenticate: Bearer realm="OpenWeb PBX Minibar"');
    minibar_reply(401,['error'=>$error->getMessage()]);
} catch (pbx_api_rate_limited $error) {
    header('Retry-After: 60');
    minibar_reply(429,['error'=>$error->getMessage()]);
} catch (InvalidArgumentException|JsonException) {
    minibar_reply(400,['error'=>'Send a valid charge UUID and hotel posting reference.']);
} catch (OutOfBoundsException $error) {
    minibar_reply(404,['error'=>$error->getMessage()]);
} catch (UnexpectedValueException $error) {
    minibar_reply(409,['error'=>$error->getMessage()]);
} catch (Throwable) {
    minibar_reply(503,['error'=>'Minibar delivery is temporarily unavailable. Retry using the same event UUID.']);
}
