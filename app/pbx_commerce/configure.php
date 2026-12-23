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
    $action=$argv[1]??'';
    $readInput=static function(): array {
        $raw=stream_get_contents(STDIN,16385);
        if ($raw===false||strlen($raw)>16384) throw new InvalidArgumentException('Supply a JSON object over standard input.');
        $input=json_decode($raw,true,12,JSON_THROW_ON_ERROR);
        if (!is_array($input)||array_is_list($input)) throw new InvalidArgumentException('Supply a JSON object over standard input.');
        return $input;
    };
    switch ($action) {
        case 'prepare':
            echo $commerce->defaultTemplate().PHP_EOL;
            break;
        case 'add-inventory':
            echo $commerce->addInventory($readInput()).PHP_EOL;
            break;
        case 'status':
            echo json_encode(['signup_enabled'=>$commerce->accepting(),'plans'=>$commerce->plans(pbx_commerce_payments::configured($db))],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
            break;
        case 'porta-primary-status':
            echo json_encode((new pbx_porta_primary($db))->status(),JSON_THROW_ON_ERROR).PHP_EOL;
            break;
        case 'porta-primary-setup':
            $input=$readInput();
            $path=dirname(config::find()).'/openweb-porta-primary.json';
            if(!is_string($input['domain_uuid']??null)||!is_uuid($input['domain_uuid'])||
                !is_int($input['account_id']??null)||!is_int($input['customer_id']??null)||
                ($input['confirm_zero_fee_087']??null)!==true||file_exists($path)||is_link($path))
                throw new DomainException('Confirm the primary account and zero-fee reserve before first setup.');
            $porta=pbx_porta::configured();
            try{
                $owner=$porta->owner();
                if($owner['i_customer']!==$input['customer_id'])throw new DomainException('Billing customer mismatch.');
                $pool=new pbx_porta_primary($db);
                $gateway=$pool->setup($porta,$input['account_id'],$input['domain_uuid'],$input['operator_uuid']??null);
                $pin=['customer_id'=>$input['customer_id'],'domain_uuid'=>$input['domain_uuid'],
                    'account_id'=>$input['account_id'],'gateway_uuid'=>$gateway,'enabled'=>true];
                umask(0077);
                $file=fopen($path,'xb');
                $bytes=json_encode($pin,JSON_THROW_ON_ERROR);
                if(!$file||fwrite($file,$bytes)!==strlen($bytes)||!fflush($file)||!fsync($file))
                    throw new RuntimeException('Review primary worker settings.');
                fclose($file);
                echo json_encode($pool->status(),JSON_THROW_ON_ERROR).PHP_EOL;
            }finally{$porta->close();}
            break;
        case 'porta-status':
        case 'porta-inventory':
        case 'porta-available-dids':
        case 'porta-assign-did':
        case 'porta-compare':
        case 'porta-approve-destination':
        case 'porta-prepare-stock':
            $porta=pbx_porta::configured();
            try {
                if ($action==='porta-status') {
                    $result=$porta->owner();
                } elseif (in_array($action,['porta-inventory','porta-available-dids'],true)) {
                    $offset=filter_var($argv[2]??'0',FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>10000]]);
                    if ($offset===false) throw new InvalidArgumentException('Use a valid inventory offset.');
                    $result=$action==='porta-inventory'?$porta->inventory(100,$offset):$porta->availableNumbers(30,$offset);
                } else {
                    $input=$readInput();
                    $integer=static function(string $key)use($input):int {
                        if (!is_int($input[$key]??null)||$input[$key]<1) throw new InvalidArgumentException('Supply a positive '.$key.'.');
                        return $input[$key];
                    };
                    if ($action==='porta-assign-did') {
                        if((new pbx_porta_primary($db))->managed())throw new DomainException('Use Porta Primary for inbound inventory.');
                        $result=$porta->assignNumber($input['number']??'');
                    } elseif ($action==='porta-compare') {
                        $result=$porta->compare($integer('account_id'),$input['local']??'',$input['destination']??'');
                    } elseif ($action==='porta-approve-destination') {
                        $result=$commerce->approvePortaDestination($porta,$input['domain_uuid']??'',$integer('account_id'),
                            $input['local']??'',$input['destination']??'');
                    } else {
                        if((new pbx_porta_primary($db))->managed())throw new DomainException('Use dedicated outbound inventory with primary_inbound enabled.');
                        $request=$input['request_uuid']??'';
                        $offer=pbx_commerce_catalog::plan($input['plan']??'');
                        $dids=$input['dids']??null;
                        $proxy=$input['sip_proxy']??'';
                        $transport=$input['transport']??'udp';
                        $uncapped=$input['uncapped']??null;
                        if (!is_string($request)||!is_uuid($request)||!is_array($dids)||!array_is_list($dids)||
                            count($dids)!==$offer['did_numbers']||!is_string($proxy)||
                            !preg_match('/^[A-Za-z0-9.-]{1,253}(?::[0-9]{1,5})?$/D',$proxy)||
                            !in_array($transport,['udp','tcp','tls'],true)||
                            ($offer['unlimited_south_africa_minutes']&&!is_array($uncapped)))
                            throw new InvalidArgumentException('Supply a request ID, dedicated SIP server and exact plan inventory.');
                        foreach ($dids as $number) if (!is_string($number)||!preg_match('/^\+27[1-8][0-9]{8}$/D',$number))
                            throw new InvalidArgumentException('Supply assigned South African numbers in +27 format.');
                        $minutes=$integer('minutes');
                        if ($offer['south_africa_minutes']!==null&&$offer['south_africa_minutes']!==$minutes)
                            throw new InvalidArgumentException('Use the exact included minutes of the selected subscription plan.');
                        $intents=pbx_paths::state().'/porta-stock-intents';
                        if (!is_dir($intents)&&!mkdir($intents,0700)) throw new RuntimeException('The private stock directory is unavailable.');
                        $result=(new pbx_porta_stock($porta,$intents))->provision($request,$dids,
                            $integer('product_id'),$integer('bundle_id'),$minutes,
                            isset($input['addon_product_id'])?$integer('addon_product_id'):null,$input['direct_bundle']??false);
                        $entry=['label'=>'BizVoIP '.$request,'dids'=>$dids,
                            'porta'=>['proxy'=>$proxy,'username'=>$result['account_id'],'password'=>$result['service_password'],'transport'=>$transport],
                            'number_format'=>$input['number_format']??'e164'];
                        if ($uncapped!==null) $entry['uncapped']=$uncapped;
                        $id=$commerce->addInventory($entry,$request,$offer['code']);
                        $result=['bundle_uuid'=>$id,'plan'=>$offer['code'],'minutes_verified'=>$minutes,'dids'=>$dids];
                    }
                }
                echo json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
            } finally { $porta->close(); }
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
            throw new InvalidArgumentException('Use prepare, add-inventory, status, porta-status, porta-inventory, porta-compare, porta-approve-destination, porta-prepare-stock, enable or disable.');
    }
} catch (InvalidArgumentException|DomainException $e) {
    fwrite(STDERR,$e->getMessage().PHP_EOL);
    exit(1);
} catch (Throwable $e) {
    if ($e instanceof RuntimeException&&str_starts_with($e->getMessage(),'Porta rejected ')) fwrite(STDERR,$e->getMessage().PHP_EOL);
    else fwrite(STDERR,'Hosted PBX setup needs operator attention ('.get_class($e).").\n");
    exit(1);
}
