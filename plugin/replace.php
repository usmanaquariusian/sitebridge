<?php
namespace SiteBridge\Deploy;
defined('ABSPATH') || exit;

// Staging only. This path never depends on a user-supplied hostname to grant access.
function replace_ready($undo=false){
    global $wpdb;
    copy_access();
    check(in_array(wp_get_environment_type(),['staging','local','development'],true),'The host must identify this installation as staging, development or local. Production is blocked.');
    check(!wp_using_ext_object_cache(),'Pause the persistent object cache before replacing or rolling back a site.');
    check(!opt('pull_journal') && !is_multisite() && current_user_can('manage_options') && current_user_can('delete_users'),'Resolve pending recovery or check administrator permissions.');
    if(!$undo)check(!opt('replace_pending'),'An earlier replacement was interrupted. Review the recovery point first.');
    $tables=copy_tables();
    check($wpdb->get_var("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND LEFT(event_object_table,LENGTH('{$wpdb->prefix}'))='{$wpdb->prefix}'")==='0','Remove database triggers through a reviewed migration first.');
    foreach($tables as $t){
        $ddl=$wpdb->get_row($wpdb->prepare('SHOW CREATE TABLE %i',$t),ARRAY_N);
        check($ddl && !preg_match('/\bFOREIGN KEY\b/i',$ddl[1]),'Foreign key constraints require a separate migration.');
    }
    return $tables;
}
function replace_mode($input){
    $mode=$input['method']??'fresh';
    check(in_array($mode,['fresh','replace'],true),'Choose a restore method.');
    if($mode==='replace'){
        check(($input['phrase']??'')==='REPLACE' && !empty($input['isolated']) && ($input['address']??'')===site(),'Confirm isolation, the destination URL and REPLACE.');
        replace_ready();
    }else copy_fresh();
    return $mode==='replace';
}
function replace_path($area,$name,$roots){
    $dir=$roots[$area]??'';
    check($dir && !is_link($dir),'Unsupported content root.');
    $parts=copy_path($name);
    check($area!=='uploads' || !preg_match('/\.(?:php\d*|phtml|phar|cgi|pl)(?:\.|$)/i',$name),'Executable upload refused.');
    foreach($parts as $part){
        $dir.='/'.$part;
        check(!is_link($dir),'Linked paths cannot be replaced.');
    }
    check(!file_exists($dir) || is_file($dir),'Content path is not a regular file.');
    return $dir;
}
function replace_same_text($a,$b){
    foreach([$a,$b] as $text){
        if(str_contains($text,"\0") || !preg_match('//u',$text) || preg_match('/\r(?!\n)/',$text))return false;
    }
    return str_replace("\r\n","\n",$a)===str_replace("\r\n","\n",$b);
}
function replace_hash($path){
    if(!file_exists($path))return null;
    $hash=hash_file('sha256',$path);
    check(is_string($hash),'Unable to verify an existing file.');
    return $hash;
}
function replace_generated_css($area,$name){
    return $area==='uploads' && ($name==='elementor/design-system-sync/design-system-sync.css'
        || preg_match('~^elementor/css/[^/]+\.css$~D',$name)===1);
}
final class ReplaceFiles {
    public $stream;
    public $changes=[];
    private $seen=[];
    private $roots;
    function __construct(){
        $this->roots=copy_roots();
        $this->stream=new \SplTempFileObject(0);
    }
    function stage($archive,$data){
        [$area,$name,$size]=$data;
        $path=replace_path($area,$name,$this->roots);
        $unique=hash('sha256',strtolower(wp_normalize_path($path)));
        check(!isset($this->seen[$unique]) && is_int($size) && $size>=0,'Duplicate or invalid file.');
        $this->seen[$unique]=true;
        // Still consume and authenticate all archive blocks, including older archives.
        $generated=replace_generated_css($area,$name);
        $old=$generated?null:replace_hash($path);
        $offset=$this->stream->ftell();
        check(is_int($offset) && $offset>=0,'Cannot determine the staged file position.');
        $remaining=$size;
        $hash=hash_init('sha256');
        while($remaining>0){
            [$tag,$bytes]=$archive->next();
            check($tag==='B' && strlen($bytes)>0 && strlen($bytes)<=$remaining,'Invalid file block.');
            hash_update($hash,$bytes);
            check($this->stream->fwrite($bytes)===strlen($bytes),'Insufficient temporary storage.');
            $remaining-=strlen($bytes);
        }
        $new=hash_final($hash);
        // Git may have checked out the same managed MU source with LF on Linux.
        // Compare only bounded text. Never rewrite permissions or skip a real code change.
        $same=false;
        if($new!==$old && $old!==null && $area==='mu' && $size>0 && $size<=4194304
            && preg_match('/\.(php|css|js|html|twig|scss|txt|json)$/i',$name)
            && !wp_is_writable(dirname($path)) && filesize($path)<=4194304){
            check($this->stream->fseek($offset)===0,'Cannot read staged source.');
            $source=$this->stream->fread($size);
            $target=file_get_contents($path,false,null,0,4194305);
            $same=is_string($source) && strlen($source)===$size && is_string($target)
                && hash('sha256',$target)===$old && replace_same_text($source,$target);
        }
        if($generated || $new===$old || $same){
            check($this->stream->fseek($offset)===0,'Cannot rewind temporary storage.');
            return;
        }
        $parent=dirname($path);
        while(!file_exists($parent) && $parent!==dirname($parent))$parent=dirname($parent);
        check(is_dir($parent) && wp_is_writable($parent),'Protected file differs. Deploy it through your code workflow before retrying restore. File '.$area.'/'.$name);
        $mode=$old===null?0644:(fileperms($path)&0777);
        $this->changes[]=compact('area','name','old','new','offset','size','mode');
    }
    function snapshot($id,&$created){
        global $wpdb;
        $db=$wpdb->dbh;
        check($db->query("CREATE TABLE {$id}_files (item INT UNSIGNED, seq INT UNSIGNED, bytes MEDIUMBLOB NOT NULL, PRIMARY KEY(item,seq)) ENGINE=InnoDB")===true,'Cannot create file recovery storage.');
        $created=true;
        $insert=$db->prepare("INSERT INTO {$id}_files VALUES (?,?,?)");
        foreach($this->changes as $i=>$change){
            $path=replace_path($change['area'],$change['name'],$this->roots);
            $label=$change['area'].'/'.$change['name'];
            clearstatcache(true,$path);
            check(replace_hash($path)===$change['old'],'File changed while preparing recovery. Pause writes and retry. File '.$label);
            if($change['old']===null)continue;
            $in=local_stream($path,'rb');
            $hash=hash_init('sha256');
            try{
                for($n=0;!$in->eof();$n++){
                    $block=$in->fread(524288);
                    check($block!==false,'File backup read failed.');
                    if($block==='')break;
                    hash_update($hash,$block);
                    check($insert->execute([$i,$n,$block]),'Cannot save a file recovery block.');
                }
            }finally{unset($in);}
            check(hash_final($hash)===$change['old'],'File changed during recovery backup. Pause writes and retry. File '.$label);
        }
    }
    function apply(){
        foreach($this->changes as $ch){
            $path=replace_path($ch['area'],$ch['name'],$this->roots);
            check($this->stream->fseek($ch['offset'])===0,'Cannot read staged data.');
            replace_install($path,$ch['old'],$ch['new'],$ch['mode'],function($out)use($ch){
                for($left=$ch['size'];$left>0;$left-=strlen($block)){
                    $block=$this->stream->fread(min($left,524288));
                    check(is_string($block) && $block!=='' && $out->fwrite($block)===strlen($block),'File write failed.');
                }
            });
        }
    }
}
function replace_install($path,$from,$to,$mode,$writer){
    check(wp_mkdir_p(dirname($path)) && replace_hash($path)===$from,'File changed before installation. Check '.basename($path));
    check(!is_link($path),'Linked destinations cannot be replaced.');
    $tmp=dirname($path).'/.sb-'.bin2hex(random_bytes(16)).'.php';
    $out=local_stream($tmp,'xb');
    try{
        try{$writer($out);check($out->fflush(),'File flush failed.');}finally{unset($out);}
        clearstatcache(true,$path);
        check(!is_link($tmp) && !is_link($path) && replace_hash($tmp)===$to && local_permissions($tmp,$mode)
            && replace_hash($path)===$from,'File replacement failed.');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic same-directory swap. WP_Filesystem_Direct::move deletes the current file before replacing it.
        check(rename($tmp,$path),'File replacement failed.');
        if(function_exists('opcache_invalidate'))opcache_invalidate($path,true);
    }finally{if(is_file($tmp))wp_delete_file($tmp);}
}
function replace_reverse_files($id,$changes){
    global $wpdb;
    $roots=copy_roots();
    $read=$wpdb->dbh->prepare("SELECT bytes FROM {$id}_files WHERE item=? AND seq=?");
    foreach($changes as $ch){
        $path=replace_path($ch['area'],$ch['name'],$roots);
        check(in_array(replace_hash($path),[$ch['new'],$ch['old']],true),'A newer file edit prevents rollback. Check '.$ch['name']);
    }
    foreach(array_reverse($changes,true) as $index=>$ch){
        $path=replace_path($ch['area'],$ch['name'],$roots);
        if(replace_hash($path)===$ch['old'])continue;
        if($ch['old']===null){
            check(!is_link($path) && replace_hash($path)===$ch['new'],'Imported file changed before rollback.');
            // Older WordPress versions return void. Verify the filesystem after deletion.
            wp_delete_file($path);
            clearstatcache(true,$path);
            check(!file_exists($path) && !is_link($path),'Cannot remove an imported file.');
            if(function_exists('opcache_invalidate'))opcache_invalidate($path,true);
        }else{
            replace_install($path,$ch['new'],$ch['old'],$ch['mode'],static function($out)use($read,$index){
                for($n=0;;$n++){
                    check($read->execute([$index,$n]),'Cannot read recovery storage.');
                    $record=$read->get_result()->fetch_row();
                    if(!$record)break;
                    check($out->fwrite($record[0])===strlen($record[0]),'Cannot restore file.');
                }
            });
        }
    }
}
// Keep each previous table intact, including tables present only on the destination.
function replace_queries($id,$old,$incoming){
    global $wpdb;
    check(preg_match('/^(sb|zz)[0-9a-f]{12}$/D',$id),'Invalid recovery reference.');
    $forward=$reverse=[];
    foreach([$old,$incoming] as $names){
        check(!array_diff($wpdb->tables('all'),$names),'Invalid table inventory.');
        foreach($names as $name)check(str_starts_with($name,$wpdb->prefix) && preg_match('/^[a-zA-Z0-9_]{1,64}$/D',$name),'Invalid table name.');
    }
    foreach(array_values($old) as $i=>$table){
        $name=chr(96).$table.chr(96);
        $forward[]="$name TO {$id}_o$i";
        $reverse[]="{$id}_o$i TO $name";
    }
    foreach(array_values($incoming) as $i=>$table){
        $name=chr(96).$table.chr(96);
        $forward[]="{$id}_n$i TO $name";
        array_unshift($reverse,"$name TO {$id}_n$i");
    }
    return [$forward,$reverse];
}
function replace_record($id,$old,$incoming,$changes,$options){
    global $wpdb;
    $data=['site'=>site(),'date'=>gmdate('Y-m-d H:i:s'),'id'=>$id,'old'=>$old,'incoming'=>$incoming,'changes'=>$changes];
    $data['mac']=hash_hmac('sha256',json($data),wp_salt('secure_auth'));
    $put=$wpdb->dbh->prepare("INSERT INTO $options (option_name,option_value,autoload) VALUES (?,?,'no')");
    check($put->execute(['sbd_site_backup',serialize($data)]),'Could not save the rollback record.');
    // Preserve only this destination's verified incoming trust, never the source admin's keys.
    $trust=opt('trust');
    if(($trust['host']??'')===site())check($put->execute(['sbd_trust',serialize($trust)]),'Cannot retain destination pairing.');
    save('replace_pending',$data);
}
function replace_undo($input){
    global $wpdb;
    $tables=replace_ready(true);
    $pending=opt('replace_pending');
    $job=$pending?:opt('site_backup');
    check($job && $job['site']===site() && !empty($input['confirm']) && ($input['phrase']??'')==='ROLL BACK' && ($input['address']??'')===site() && hash_equals(digest($job),$input['ticket']??''),'Confirm the current rollback point and address.');
    $mac=$job['mac'];
    unset($job['mac']);
    check(hash_equals(hash_hmac('sha256',json($job),wp_salt('secure_auth')),$mac),'Recovery metadata changed.');
    [, $reverse]=replace_queries($job['id'],$job['old'],$job['incoming']);
    check($tables===($pending?$job['old']:$job['incoming']),'Table inventory changed. Review on the host before rollback.');
    replace_reverse_files($job['id'],$job['changes']);
    if(!$pending){
        check($wpdb->dbh->query('RENAME TABLE '.implode(',',$reverse))===true,'Database reversal failed. Keep recovery tables intact.');
        wp_cache_flush();
    }
    forget('replace_pending');
    purge();
    wp_clear_auth_cookie();
    return 'Restored the previous site. Sign in with its previous administrator account.';
}
