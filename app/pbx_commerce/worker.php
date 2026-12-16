<?php
if (PHP_SAPI!=='cli') {
    http_response_code(404);
    exit;
}

try {
    require dirname(__DIR__,2).'/resources/require.php';
    $db=database::new()->db;
    $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    pbx_commerce_payments::configured($db)->run();
    (new pbx_commerce($db))->worker();
} catch (Throwable $e) {
    fwrite(STDERR,'Hosted PBX provisioning needs attention ('.get_class($e).").\n");
    exit(1);
}
