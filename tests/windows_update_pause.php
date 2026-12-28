<?php
// Execute only the embedded PHP probe using a synthetic call engine.
if (PHP_SAPI !== 'cli') exit(1);
$source=file_get_contents(dirname(__DIR__).'/packaging/windows/Upgrade-OpenWebPBX.ps1');
if (!preg_match('~function PauseEngine \{\s*\$probe=@\x27\s*<\?php\s*require "C:/OpenWebPBX/web/resources/require.php";(.*?)\r?\n\x27@~s',$source,$match)) throw new Exception('Missing embedded probe.');
$stub= <<<'STUB'
class event_socket {
 static bool $paused=false;
 static function api(string $action): string {
    $mode=$GLOBALS['argv'][1];
    switch($action) {
      case 'fsctl pause_check': return self::$paused || $mode==='maintenance' ? 'true' : 'false';
      case 'fsctl pause': self::$paused=true; return '+OK';
      case 'show channels as json': return $mode==='channels' ? '{"row_count":1}' : '{"row_count":0}';
      case 'show calls as json': return $mode==='idle' ? '{"row_count":0}' : '{"row_count":1}';
      case 'fsctl resume': self::$paused=$mode==='stuck'; return '+OK';
      default: throw new Exception('Unknown call engine operation.');
    }
 }
}
STUB;
foreach (['maintenance'=>75,'channels'=>75,'calls'=>75,'stuck'=>1,'idle'=>0] as $mode=>$expected) {
    $process=proc_open([PHP_BINARY,'-n','-r',$stub.$match[1],$mode],[], $pipes);
    if (!$process || proc_close($process)!==$expected) throw new Exception("Unexpected pause result for $mode");
}
echo "Five Windows call engine pause and resume controls passed.\n";
