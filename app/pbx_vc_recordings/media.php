<?php
require_once dirname(__DIR__, 2).'/resources/require.php';
require_once PROJECT_ROOT.'/resources/check_auth.php';

header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');

if (!in_array(PHP_OS_FAMILY,['Linux','Windows'],true) || !(new pbx_staff_access)->owner()) {
    http_response_code(403);
    exit('PBX administrator access required.');
}

$id = $_GET['id'] ?? '';
if (!is_string($id) || !is_uuid($id)) {
    http_response_code(404);
    exit('Recording unavailable.');
}

try {
    $path = pbx_vc_recordings::audio(database::new()->db, $_SESSION['domain_uuid'], $id);
    if ($path === null) {
        http_response_code(404);
        exit('Recording unavailable.');
    }
    session_write_close();
    pbx_vc_recordings::stream($path, $id);
} catch (Throwable) {
    if (!headers_sent()) {
        http_response_code(404);
        echo 'Recording unavailable.';
    }
}
