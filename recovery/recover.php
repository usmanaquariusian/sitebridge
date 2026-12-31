<?php
// Run from a private recovery kit, never from the web server.
namespace SiteBridge\Deploy;
if(PHP_SAPI!=='cli')exit(1);
define('ABSPATH',__DIR__.'/');
function check($ok,$message){if(!$ok)throw new \RuntimeException($message);}
function json($value){return json_encode($value,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);}
require_once __DIR__.'/backup-format.php';
umask(0077);
$created=false;
try{
    check(in_array($argc,[3,4],true),'Usage: php recover.php POINT --verify | POINT NEW.sbc | POINT NEW.bin AREA/PATH. Supply the site backup key on stdin.');
    $dir=rtrim($argv[1],'/\\');
    $dest=$argv[2];
    $wanted=$argv[3]??null;
    check(is_dir($dir) && !is_link($dir) && preg_match('/^[a-f0-9]{32}$/D',basename($dir)),'Choose a point directory.');
    $key=trim((string)fgets(STDIN,128));
    check(preg_match('/^[a-f0-9]{64}$/D',$key),'Read the site backup key from a protected file on stdin.');
    if($dest==='--verify'){
        check(!$wanted,'Choose one operation.');
        backup_read($dir,$key);
        echo "Verified index and all blocks.\n";
        exit(0);
    }
    check(!file_exists($dest) && !is_link($dest) && str_ends_with($dest,$wanted?'.bin':'.sbc'),'Choose a new, private .bin or .sbc output path.');
    $file=new \SplFileObject($dest,'xb');
    $created=true;
    $stream=$wanted?null:new CopyStream($file,$key,true);
    $collect=$found=false;
    backup_read($dir,$key,static function($tag,$data)use($file,$stream,$wanted,&$collect,&$found){
        if($stream){$stream->put($tag,$data);return;}
        if($tag==='F'){
            $collect=$data[0].'/'.$data[1]===$wanted;
            if($collect){check(!$found,'Duplicate path.');$found=true;}
        }
        if($tag==='B' && $collect)check($file->fwrite($data)===strlen($data),'Short write.');
    });
    check((!$wanted || $found) && $file->fflush(),'Check the selected file and available disk space.');
    echo "Verified and exported. Review in isolation before restoring.\n";
}catch(\Throwable $e){
    unset($file,$stream);
    if($created && is_file($dest) && !is_link($dest))unlink($dest);
    fwrite(STDERR,($e instanceof \RuntimeException?$e->getMessage():'Check backup integrity, key and output permissions.')."\n");
    exit(1);
}
