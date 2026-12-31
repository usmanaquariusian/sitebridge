<?php
// CLI fixture for tests/check-stream.py. Never load a site or open customer data.
if(PHP_SAPI!=='cli')exit;
define('ABSPATH',__DIR__.'/');
function add_action(...$args){} function nocache_headers(){}
function check($ok,$msg){if(!$ok)throw new RuntimeException($msg);}
require dirname(__DIR__).'/plugin/copy.php';
ob_start();
echo 'stray page output';
ob_start(static function($s){return 'filtered:'.$s;});
echo 'unexpected plugin output';
$f=new SplTempFileObject(0);
if(($argv[1]??'')==='signed'){
    $bytes=str_repeat('a',128)."\n".'{"field":"<a>&"}';
    $f->fwrite($bytes);
    SiteBridge\Deploy\send_attachment($f,strlen($bytes),'sbd');
}
$f->fwrite('SBC1');
for($i=0;$i<96;$i++)$f->fwrite(str_repeat(chr($i),524288));
SiteBridge\Deploy\copy_stream_download($f);
