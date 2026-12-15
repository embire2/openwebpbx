<?php
if (PHP_SAPI!=='cli'||!function_exists('posix_geteuid')||posix_geteuid()!==0) {
    http_response_code(404);
    exit(1);
}

try {
    require dirname(__DIR__,2).'/resources/require.php';
    $db=database::new()->db;
    $commerce=new pbx_commerce($db);
    if (!$commerce->installed()) throw new DomainException('Install the hosted PBX database schema first.');
    switch ($argv[1]??'') {
        case 'prepare':
            echo $commerce->defaultTemplate().PHP_EOL;
            break;
        case 'add-inventory':
            $raw=stream_get_contents(STDIN,16385);
            if ($raw===false||strlen($raw)>16384) throw new InvalidArgumentException('Supply a carrier bundle as a JSON object over standard input.');
            $input=json_decode($raw,true,12,JSON_THROW_ON_ERROR);
            if (!is_array($input)||array_is_list($input)) throw new InvalidArgumentException('Supply a carrier bundle as a JSON object over standard input.');
            echo $commerce->addInventory($input).PHP_EOL;
            break;
        case 'status':
            echo json_encode(['signup_enabled'=>$commerce->accepting(),'plans'=>$commerce->plans(pbx_whop::configured())],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
            break;
        case 'enable':
            if (!$db->query('select template_uuid from v_pbx_commerce_channels where singleton')->fetchColumn()||
                !$db->query('select 1 from v_pbx_commerce_bundles where enabled limit 1')->fetchColumn())
                throw new DomainException('Prepare the template and import cleared carrier inventory before enabling signup.');
            $db->exec('update v_pbx_commerce_channels set signup_enabled=true where singleton');
            break;
        case 'disable':
            $db->exec('update v_pbx_commerce_channels set signup_enabled=false where singleton');
            break;
        default:
            throw new InvalidArgumentException('Use prepare, add-inventory, status, enable or disable.');
    }
} catch (InvalidArgumentException|DomainException $e) {
    fwrite(STDERR,$e->getMessage().PHP_EOL);
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR,'Hosted PBX setup needs operator attention ('.get_class($e).").\n");
    exit(1);
}
