<?php
namespace SiteBridge\Deploy;
defined('ABSPATH') || exit;

// A single authenticated stream. No password, SQL dump or plaintext archive on disk.
final class CopyStream {
    private $state;
    function __construct(private $file,string $key,bool $writing) {
        check($file instanceof \SplFileObject && preg_match('/^[a-f0-9]{64}$/D',$key),'Enter the 64-character backup key.');
        if($writing){
            [$this->state,$header]=sodium_crypto_secretstream_xchacha20poly1305_init_push(hex2bin($key));
            $this->write("SBC1".$header);
        }else{
            check($this->read(4)==="SBC1",'Choose a SiteBridge site backup.');
            $this->state=sodium_crypto_secretstream_xchacha20poly1305_init_pull($this->read(24),hex2bin($key));
        }
    }
    function close(){ $this->file=null; }
    private function write($s){
        check($this->file->fwrite($s)===strlen($s),'Backup storage is full.');
    }
    private function read($n){
        $s='';
        while(strlen($s)<$n){
            $part=$this->file->fread($n-strlen($s));
            check($part!==false && $part!=='','Incomplete backup.');
            $s.=$part;
        }
        return $s;
    }
    function put($type,$data){
        $raw=$type.($type==='B'?$data:json($data));
        check(strlen($raw)<=16777216,'One record exceeds 16 MiB encoded.');
        $cipher=sodium_crypto_secretstream_xchacha20poly1305_push($this->state,gzdeflate($raw,2),'',$type==='Z'?3:0);
        $this->write(pack('N',strlen($cipher)).$cipher);
    }
    function next(){
        $size=unpack('N',$this->read(4))[1];
        check($size>17 && $size<=17000000,'Invalid backup block.');
        $block=sodium_crypto_secretstream_xchacha20poly1305_pull($this->state,$this->read($size));
        check(is_array($block),'Wrong backup key or damaged file.');
        $raw=gzinflate($block[0],16777216);
        check(is_string($raw) && $raw!=='' && $block[1]===($raw[0]==='Z'?3:0),'Invalid backup record.');
        if($raw[0]==='Z')check($this->file->fread(1)==='','Unexpected trailing data.');
        return [$raw[0],$raw[0]==='B'?substr($raw,1):json_decode(substr($raw,1),true,512,JSON_THROW_ON_ERROR)];
    }
}

// Each point has a complete authenticated index. Reused blocks have their own
// directory entries so deleting a different point cannot remove a dependency.
final class BackupBlocks {
    public int $reused=0;
    public int $written=0;

    public function __construct(private string $dir,private string $key,private string $previous=''){}
    private function name($bytes){
        return hash_hmac('sha256',$bytes,hex2bin($this->key));
    }
    public function store($bytes){
        $name=$this->name($bytes);
        $path=$this->dir.'/'.$name.'.block';
        check(!is_link($path),'Linked backup block refused.');
        if(is_file($path))return $name;
        $old=$this->previous.'/'.$name.'.block';
        if($this->previous && !is_link($old) && is_file($old) && function_exists('link') && link($old,$path)){
            ++$this->reused;
            return $name;
        }
        $file=new \SplFileObject($path,'xb');
        $block=new CopyStream($file,$this->key,true);
        $block->put('B',$bytes);
        $block->put('Z',[]);
        check($file->fflush(),'Cannot flush backup block.');
        ++$this->written;
        return $name;
    }
    public function load($name){
        check(is_string($name) && preg_match('/^[a-f0-9]{64}$/D',$name),'Invalid block reference.');
        $path=$this->dir.'/'.$name.'.block';
        check(is_file($path) && !is_link($path),'A required backup block is missing.');
        $block=new CopyStream(new \SplFileObject($path,'rb'),$this->key,false);
        try{
            [$type,$bytes]=$block->next();
            check($type==='B' && $block->next()===['Z',[]] && hash_equals($name,$this->name($bytes)),'Backup block verification failed.');
            return $bytes;
        }finally{$block->close();}
    }
}

// The CLI recovery kit uses this same verifier without loading WordPress.
function backup_read($directory,$key,$visitor=null,$home=''){
    $index=$directory.'/index.sbi';
    check(is_file($index) && !is_link($index) && !is_link($directory),'Missing or linked backup index.');
    $stream=new CopyStream(new \SplFileObject($index,'rb'),$key,false);
    try{return backup_verify_stream($stream,$directory,$key,$visitor,$home);}
    finally{$stream->close();}
}
function backup_verify_stream($stream,$directory,$key,$visitor,$home){
    $blocks=new BackupBlocks($directory,$key);
    [$tag,$info]=$stream->next();
    check($tag==='V' && $info['id']===basename($directory) && $info['format']===1,'Wrong restore point.');
    [$tag,$header]=$stream->next();
    check($tag==='H' && (!$home || $header['home']===$home),'This backup belongs to another site.');
    if($visitor)$visitor('H',$header);
    $rows=$files=$remaining=0;
    $tables=[];
    do{
        [$tag,$data]=$stream->next();
        if($remaining){
            check($tag==='I','File data is incomplete.');
            $data=$blocks->load($data);
            $remaining-=strlen($data);
            check($remaining>=0 && $data!=='','Unexpected file size.');
            $tag='B';
        }elseif($tag==='T' && !$files){
            $tables[]=$data[0];
        }elseif($tag==='R' && $tables && !$files){
            ++$rows;
        }elseif($tag==='F' && is_int($data[2]) && $data[2]>=0){
            $remaining=$data[2];
            ++$files;
        }else{
            check($tag==='Z' && $tables===$header['tables'] && $files && $data===[$rows,$files],'Incomplete backup manifest.');
        }
        if($visitor)$visitor($tag,$data);
    }while($tag!=='Z');
    return $info+compact('files','rows');
}
