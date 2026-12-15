<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

try {
    require dirname(__DIR__, 2) . '/resources/require.php';
    $database->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    pbx_vc_recordings::maintain($database->db);
} catch (Throwable) {
    fwrite(STDERR, "VC Recordings maintenance did not finish. Check database and recording storage access.\n");
    exit(1);
}
