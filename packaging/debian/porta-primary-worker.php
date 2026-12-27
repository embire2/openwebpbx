<?php
/** Private CLI only. Install with install-porta-primary.sh from a trusted source tree. */
if(PHP_SAPI!=='cli'||posix_geteuid()!==0)exit(2);
umask(0077);
ini_set('display_errors','0');
require __DIR__.'/pbx_porta.php';
require __DIR__.'/pbx_porta_primary.php';

function primaryConfig(string $file): array {
    if(!is_file($file)||is_link($file)||fileowner($file)!==0||(fileperms($file)&0077)||filesize($file)>16384)
        throw new DomainException('Private settings unavailable.');
    return json_decode(file_get_contents($file),true,12,JSON_THROW_ON_ERROR);
}

function primaryDatabaseDsn(array $config): string {
    $host=$config['database.0.host']??'';
    $port=$config['database.0.port']??'';
    $name=$config['database.0.name']??'';
    if(!ctype_digit($port)||(int)$port<1||(int)$port>65535||!preg_match('/^[a-zA-Z0-9_-]+$/D',$name))
        throw new DomainException('Check database settings.');
    $dsn="pgsql:host=$host;port=$port;dbname=$name";
    if(in_array($host,['127.0.0.1','localhost','::1'],true))return $dsn;

    // The hosted operator database requires both peer and hostname verification.
    $mode=$config['database.0.ssl_mode']??$config['database.0.sslmode']??'';
    $ca=$config['database.0.cert_authority']??'';
    if(!filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)||
        $mode!=='verify-full'||($config['database.0.sslmode']??$mode)!==$mode||
        !preg_match('~^/[a-zA-Z0-9_./-]+$~D',$ca)||realpath($ca)!==$ca||
        !is_file($ca)||!is_readable($ca)||fileowner($ca)!==0||(fileperms($ca)&0022))
        throw new DomainException('Check verified database TLS settings.');
    return $dsn.";sslmode=verify-full;sslrootcert=$ca;gssencmode=disable;connect_timeout=10";
}

// This process may claim zero-fee inventory and attach it to one account.
// It has no command for account creation, price, product or outbound changes.
final class primary_porta_connector extends pbx_porta {
    public function __construct(array $cfg,private int $master,private int $ownerId){
        if($master<1||$ownerId<1||$ownerId!==$cfg['customer_id'])throw new DomainException('Customer mismatch.');
        parent::__construct(array_replace($cfg,['provisioning_enabled'=>true]));
    }
    private function inboundOnly(array $params):bool {
        $a=$params['alias_info']??[];
        return is_array($a)&&($params['release_assigned_did']??null)===0&&count($params)===2&&count($a)===5
            &&($a['blocked']??null)==='Y'&&($a['i_master_account']??null)===$this->master
            &&is_int($a['i_did_number']??null)&&$a['i_did_number']>0&&preg_match('/^2787[0-9]{7}$/D',$a['id']??'')===1
            &&is_int($a['i_account']??null)&&$a['i_account']>0&&$a['i_account']!==$this->master;
    }
    public function rpc(string $method,array $params):array {
        $allowed=match($method){
            'Session/logout'=>true,
            'Account/update_alias'=>$this->inboundOnly($params),
            'Customer/get_customer_info','DID/get_customer_numbers','DID/assign_did_to_customer','Account/get_account_list'=>
                ($params['i_customer']??null)===$this->ownerId,
            'DID/get_number_list'=>($params['available_to_customer']??null)===$this->ownerId,
            'DID/get_number_info'=>preg_match('/^2787[0-9]{7}$/D',$params['number']??'')===1,
            'Account/get_alias_list','DID/assign_did_to_account'=>($params['i_master_account']??null)===$this->master,
            default=>false,
        };
        if(!$allowed)throw new DomainException('Unsupported carrier operation.');
        return parent::rpc($method,$params);
    }
}
try{
    $check=($argv[1]??'')==='--status';
    $path='/etc/fusionpbx/openweb-porta-primary.json';
    if(!$check&&!is_file($path))exit(0);
    $file='/etc/fusionpbx/config.conf';
    if(is_link($file)||fileowner($file)!==0||(fileperms($file)&0022))throw new DomainException('Check database settings.');
    $dbconf=parse_ini_file($file);
    $db=new PDO(primaryDatabaseDsn($dbconf),$dbconf['database.0.username'],$dbconf['database.0.password'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pool=new pbx_porta_primary($db);
    if($check){echo json_encode($pool->status(),JSON_THROW_ON_ERROR).PHP_EOL;exit;}
    $pin=primaryConfig($path);
    if(($pin['enabled']??null)!==true||!$pool->due())exit(0);
    $p=$pool->primary();
    if(!$p||$p['domain_uuid']!==$pin['domain_uuid']||$p['gateway_uuid']!==$pin['gateway_uuid']||
        (int)$p['account_id']!==$pin['account_id']||(int)$p['customer_id']!==$pin['customer_id'])
        throw new DomainException('Check primary registration.');
    $carrier=new primary_porta_connector(primaryConfig('/etc/fusionpbx/openweb-porta.json'),$pin['account_id'],$pin['customer_id']);
    try {
        $status=$pool->sync($carrier,$pin['account_id'],$pin['domain_uuid']);
        if($status['last_error'])throw new DomainException('Review inventory.');
    }finally{$carrier->close();}
}catch(Throwable $e){
    openlog('openwebpbx-porta',LOG_PID,LOG_DAEMON);
    syslog(LOG_WARNING,'087 stock check incomplete. Review Porta Primary ('.get_class($e).').');
    fwrite(STDERR,"Porta Primary needs review (".get_class($e).").\n");exit(1);
}
