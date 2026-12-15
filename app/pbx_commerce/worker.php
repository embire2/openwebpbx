<?php
if (PHP_SAPI!=='cli') {
    http_response_code(404);
    exit;
}

try {
    require dirname(__DIR__,2).'/resources/require.php';
    (new pbx_commerce(database::new()->db))->worker();
} catch (Throwable $e) {
    fwrite(STDERR,'Hosted PBX provisioning needs attention ('.get_class($e).").\n");
    exit(1);
}
