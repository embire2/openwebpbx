<?php
/** Exercise the protected Windows event dispatcher and shared evidence writer
 * with in-memory SQL and firewall doubles. No PBX configuration is loaded. */
if(PHP_SAPI!=='cli')exit(2);
$web=$argv[1]??dirname(__DIR__);
require $web.'/resources/functions.php';
require $web.'/app/event_guard/resources/interfaces/event_guard_interface.php';
require $web.'/resources/classes/pbx_provider_health_evidence.php';
require $web.'/resources/classes/pbx_windows_event_guard.php';

final class GatewayEventDatabase extends PDO {
    public array $writes=[];
    public bool $available=true;
    public bool $owned=true;
    public function __construct(){}
    public function query(string $query,?int $fetchMode=null,mixed ...$args):PDOStatement|false {
        if(!$this->available)throw new PDOException('Private database detail');
        return new class extends PDOStatement {
            public function fetchColumn(int $column=0):mixed {return true;}
        };
    }
    public function prepare(string $query,array $options=[]):PDOStatement|false {
        return new class($this) extends PDOStatement {
            public function __construct(private GatewayEventDatabase $db){}
            public function execute(?array $params=null):bool {
                $this->db->writes[]=$params;
                return true;
            }
            public function rowCount():int {return (int)$this->db->owned;}
        };
    }
}
$firewall=new class implements event_guard_interface {
    public int $calls=0;
    public function block_add(string $ip_address,string $filter):bool {$this->calls++;return false;}
    public function block_delete(string $ip_address,string $filter):bool {$this->calls++;return false;}
    public function block_exists(string $ip_address,string $filter):bool {$this->calls++;return false;}
};
$checks=0;
$check=static function(bool $ok,string $message)use(&$checks):void {
    if(!$ok)throw new RuntimeException($message);
    $checks++;
};
$db=new GatewayEventDatabase();
$guard=new pbx_windows_event_guard($db,$firewall);
$gateway='ab000000-0000-0000-0000-000000000100';
$event=['Event-Subclass'=>'sofia::gateway_state','Gateway'=>strtoupper($gateway),
    'State'=>'FAIL_WAIT','Status'=>'904','Phrase'=>'PRIVATE','Authorization'=>'PRIVATE',
    'network-ip'=>'192.0.2.27','to-host'=>'example.test','to-user'=>'100'];
$consume=static fn(array $changes=[])=>$guard->consume($changes+$event);
$check($consume(['Gateway'=>'bad'])===['status'=>'ignored'],'Malformed gateway accepted.');
$check($consume(['State'=>'TRYING'])===['status'=>'ignored'],'Challenge recorded as failure.');
$check($db->writes===[],'Unexpected database write for ignored event.');
$check($consume()===['status'=>'observed'],'Local retry missed.');
$check($consume(['State'=>'FAILED','Status'=>'403'])===['status'=>'observed'],'SIP failure missed.');
$check($consume(['Status'=>'PRIVATE'])===['status'=>'observed'],'Invalid status suppressed the valid state.');
$check($consume(['State'=>'REGED','Status'=>'200'])===['status'=>'observed'],'Recovery missed.');
$check($db->writes===[[$gateway,'FAIL_WAIT',904],[$gateway,'FAILED',403],[$gateway,'FAIL_WAIT',null],[$gateway]],
    'Unexpected diagnostic fields or unsanitized data sent to storage.');
$db->owned=false;
$check($consume()===['status'=>'ignored'],'A missing gateway was treated as observed.');
$db->available=false;
$check($consume()===['status'=>'unavailable'],'A database fault leaked or stopped event handling.');
$check($consume(['Event-Subclass'=>'sofia::pre_register'])===['status'=>'ignored'],'Challenge handling changed.');
$check($firewall->calls===0,'A trunk observation reached the firewall.');
echo json_encode(['state'=>'passed','checks'=>$checks,'storage_double'=>true,'firewall_double'=>true],JSON_THROW_ON_ERROR),PHP_EOL;
