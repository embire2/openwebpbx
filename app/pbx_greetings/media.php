<?php
require_once dirname(__DIR__,2).'/resources/require.php';require_once PROJECT_ROOT.'/resources/check_auth.php';
header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');
try{
    $id=$_GET['id']??'';if(!is_string($id))throw new InvalidArgumentException('Choose a greeting.');
    $media=(new pbx_greetings)->media($id);$file=fopen($media['file_path'],'rb');if(!$file)throw new RuntimeException('Greeting unavailable.');
    try {
        $stat=fstat($file);if(!$stat||$stat['size']<44)throw new RuntimeException('Greeting unavailable.');
        $size=$stat['size'];$first=0;$last=$size-1;
        if(isset($_SERVER['HTTP_RANGE'])){
            if(!preg_match('/^bytes=(\d*)-(\d*)$/D',$_SERVER['HTTP_RANGE'],$range)||($range[1]===''&&$range[2]==='')){
                http_response_code(416);header('Content-Range: bytes */'.$size);return;
            }
            if($range[1]==='')$first=max(0,$size-(int)$range[2]);
            else {$first=(int)$range[1];if($range[2]!=='')$last=min($last,(int)$range[2]);}
            if($first>$last){http_response_code(416);header('Content-Range: bytes */'.$size);return;}
            http_response_code(206);header('Content-Range: bytes '.$first.'-'.$last.'/'.$size);
        }
        $remaining=$last-$first+1;
        header('Content-Type: audio/wav');header('Content-Length: '.$remaining);header('Accept-Ranges: bytes');
        header('Content-Disposition: '.(isset($_GET['download'])?'attachment':'inline').'; filename="openweb-greeting-'.$id.'.wav"');
        session_write_close();
        if(($_SERVER['REQUEST_METHOD']??'')==='HEAD')return;
        fseek($file,$first);
        while($remaining>0&&($chunk=fread($file,min(1048576,$remaining)))!==false&&$chunk!==''){
            echo $chunk;$remaining-=strlen($chunk);
        }
    } finally {fclose($file);}
}catch(DomainException){http_response_code(403);echo 'Access denied.';}catch(Throwable){http_response_code(404);echo 'Greeting unavailable.';}
