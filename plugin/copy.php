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
function copy_access(){
    gh_ready();
    check(function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push') && function_exists('gzdeflate') && wp_is_file_mod_allowed('sitebridge') && current_user_can('export') && current_user_can('import'),'Enable Sodium, zlib and site administrator file changes.');
    check(!opt('pending') && !opt('recovery'),'Resolve pending content or recovery first.');
}
function copy_roots(){
    $uploads=wp_get_upload_dir();
    return ['themes'=>get_theme_root(),'plugins'=>WP_PLUGIN_DIR,'mu'=>WPMU_PLUGIN_DIR,'uploads'=>$uploads['basedir'],'languages'=>WP_LANG_DIR];
}
function copy_path($name){
    $parts=explode('/',$name);
    check(strlen($name)<2048 && !preg_match('~[\\\\:\x00-\x1f]~',$name),'Unsafe file name.');
    foreach($parts as $part)check($part!=='' && !preg_match('/^[.]|[. ]$|^(con|nul|prn|aux|com[1-9]|lpt[1-9])(\.|$)/i',$part),'Unsafe path component.');
    check(!preg_match('/(?:^|\/)(?:wp-config\.php|sitebridge-deployment-manager|sitebridge-local\.php|[^\/]*\.sbc|[^\/]*\.sbd|[^\/]*\.sql(?:\.gz)?|[^\/]*\.pem|[^\/]*\.key)(?:$|\/)/i',$name),'Private or excluded file.');
    return $parts;
}
function copy_tables(){
    global $wpdb;
    $names=$wpdb->get_results('SHOW FULL TABLES',ARRAY_N);
    check(is_array($names) && preg_match('/^[a-zA-Z0-9_]+$/D',$wpdb->prefix),'Check the database prefix and permissions.');
    $out=[];
    foreach($names as [$name,$kind]){
        if(!str_starts_with($name,$wpdb->prefix))continue;
        check($kind==='BASE TABLE' && preg_match('/^[a-zA-Z0-9_]+$/D',$name),'Views and custom table names require a separate migration.');
        $out[]=$name;
    }
    check(!array_diff($wpdb->tables('all'),$out),'Required WordPress tables are missing.');
    sort($out);
    return $out;
}
function copy_schema($name,$sql){
    $start='CREATE TABLE ' . chr(96).$name.chr(96).' ';
    check(str_starts_with($sql,$start),'Invalid table definition.');
    $body=substr($sql,strlen($start));
    // Import-history plugins use 'trigger' as an enum label. Check real triggers separately.
    $definition=str_ireplace("'trigger'", "'label'", $body);
    check(str_starts_with($body,'(') && preg_match('/\) ENGINE=(?:InnoDB|MyISAM)\b/i',$body) &&
        !preg_match('~;|/\*|--|#|\b(?:SELECT|UNION|OUTFILE|INFILE|TRIGGER|FOREIGN\s+KEY|REFERENCES|TABLESPACE|DIRECTORY|PARTITION|GENERATED|AS\s*\(|CONNECTION\s*=)\b~i',$definition),'Unsupported table definition for '.$name.'. Check custom constraints or storage options.');
    return $body;
}
function copy_export($file,$key){
    global $wpdb;
    $stream=new CopyStream($file,$key,true);
    $tables=copy_tables();
    check($wpdb->get_var("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND LEFT(event_object_table,LENGTH('{$wpdb->prefix}'))='{$wpdb->prefix}'")==='0','Database triggers require a separate migration.');
    $stream->put('H',['version'=>VER,'wp'=>get_bloginfo('version'),'prefix'=>$wpdb->prefix,'home'=>site(),'url'=>site_url(),'uploads'=>wp_get_upload_dir()['baseurl'],'path'=>wp_normalize_path(ABSPATH),'tables'=>$tables]);
    $rows=$files=0;
    foreach($tables as $table){
        $ddl=$wpdb->get_row($wpdb->prepare('SHOW CREATE TABLE %i',$table),ARRAY_N);
        check($ddl && copy_schema($table,$ddl[1]),'Cannot read database structure.');
        $stream->put('T',[$table,$ddl[1]]);
        // Stream a single table on the same connection. A buffered result can exhaust PHP memory.
        $result=$wpdb->dbh->query($wpdb->prepare('SELECT * FROM %i',$table),MYSQLI_USE_RESULT);
        check($result!==false,'Cannot read '.$table);
        try{
            foreach($result->fetch_fields() as $field)check(preg_match('/^[a-zA-Z0-9_]+$/D',$field->name),'Unsupported column in '.$table);
            while($row=$result->fetch_assoc()){
                if($table===$wpdb->options && preg_match('/^(?:sbd_|_(?:site_)?transient_|cron$|rewrite_rules$)/',$row['option_name']))continue;
                if($table===$wpdb->usermeta && in_array($row['meta_key'],['session_tokens','_application_passwords'],true))continue;
                $stream->put('R',array_map(static fn($v)=>$v===null?null:base64_encode($v),$row));
                ++$rows;
            }
            check(!$wpdb->dbh->errno,'Unable to finish reading '.$table);
        }finally{$result->free();}
    }
    foreach(copy_roots() as $area=>$dir){
        if(!is_dir($dir))continue;
        check(!is_link($dir),'Linked content roots need separate migration.');
        $dir=untrailingslashit($dir);
        $tree=new \RecursiveCallbackFilterIterator(new \RecursiveDirectoryIterator($dir,\FilesystemIterator::SKIP_DOTS),static function($entry)use($area){
            $n=$entry->getFilename();
            return !$entry->isLink() && $n[0]!=='.' && !in_array(strtolower($n),['sitebridge-deployment-manager','sitebridge-local.php','cache','backups','ai1wm-backups','updraft','node_modules','wp-config.php'],true)
                && !preg_match('/\.(?:sbc|sbd|pem|key|log|wpress|sql(?:\.gz)?)$/i',$n)
                && !($area==='uploads' && preg_match('/\.(?:php\d*|phtml|phar|cgi|pl)(?:\.|$)/i',$n));
        });
        foreach(new \RecursiveIteratorIterator($tree) as $item){
            if(!$item->isFile())continue;
            $name=wp_normalize_path(substr($item->getPathname(),strlen($dir)+1));
            copy_path($name);
            $left=$item->getSize();
            $stream->put('F',[$area,$name,$left]);
            $f=local_stream($item->getPathname(),'rb');
            try{
                while($left>0){
                    $bytes=$f->fread(min(1048576,$left));
                    check($bytes!==false && $bytes!=='','A source file changed. Export again.');
                    $stream->put('B',$bytes);
                    $left-=strlen($bytes);
                }
                check($f->fread(1)==='','A source file grew. Export again.');
            }finally{unset($f);}
            ++$files;
        }
    }
    check($files>0,'No content files found.');
    $stream->put('Z',[$rows,$files]);
    check($file->fflush(),'Cannot flush the backup.');
}
function copy_fresh(){
    global $wpdb;
    check(in_array(wp_get_environment_type(),['staging','local','development'],true),'Restore is only enabled on a fresh staging, local or development installation.');
    check(!wp_using_ext_object_cache() && !opt('trust') && !opt('target') && !opt('gh_app'),'Use a fresh unpaired site with external object caching disabled.');
    $names=copy_tables();
    check(!array_diff($names,$wpdb->tables('all')) && !array_diff(get_option('active_plugins',[]),['sitebridge-deployment-manager/sitebridge-deployment-manager.php']),'Restore requires a clean installation with only SiteBridge active and no additional database tables.');
    foreach([
        $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE ID > 1',$wpdb->users)),
        $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE post_status <> 'auto-draft' AND (ID > 3 OR post_type NOT IN ('post','page') OR post_status NOT IN ('publish','draft'))",$wpdb->posts))
    ] as $count){
        check($count==='0','This site already contains records. Restore into a fresh installation.');
    }
    check((int)$wpdb->get_var("SELECT COUNT(*) FROM $wpdb->users")===1,'Expected one initial administrator.');
    return $names;
}
// Recalculate serialized string lengths without instantiating application objects.
function copy_replace($v,$map,$depth=0){
    if(!is_string($v) || $v==='' || !preg_match('//u',$v))return $v;
    if(!is_serialized($v))return strtr($v,$map);
    check($depth<12,'Nested serialized value exceeds migration limits.');
    $out='';$pos=0;
    while(preg_match('/s:(\d+):"/',$v,$m,PREG_OFFSET_CAPTURE,$pos)){
        $start=$m[0][1]+strlen($m[0][0]);$length=(int)$m[1][0];
        check($length<=strlen($v)-$start && substr($v,$start+$length,2)==='";','Unsupported serialized string.');
        $part=copy_replace(substr($v,$start,$length),$map,$depth+1);
        $out.=substr($v,$pos,$m[0][1]-$pos).'s:'.strlen($part).':"'.$part.'";';
        $pos=$start+$length+2;
    }
    return $out.substr($v,$pos);
}
function copy_row($table,$row,$map){
    global $wpdb;
    foreach($row as $k=>$v){
        check(preg_match('/^[a-zA-Z0-9_]+$/D',$k),'Unsupported column.');
        if($v===null)continue;
        $decoded=base64_decode($v,true);
        check($decoded!==false,'Invalid row encoding.');
        $row[$k]=copy_replace($decoded,$map);
    }
    if($table===$wpdb->options){
        $name=$row['option_name'];
        check(!preg_match('/^sbd_/i',$name),'Backup contains a site identity.');
        $row['option_value']=match($name){
            'home'=>site(),'siteurl'=>site_url(),'upload_path','upload_url_path'=>'','blog_public'=>'0',
            'active_plugins'=>serialize(array_values(array_unique(array_merge(['sitebridge-deployment-manager/sitebridge-deployment-manager.php'],unserialize($row['option_value'],['allowed_classes'=>false]))))),
            default=>$row['option_value']
        };
    }
    return $row;
}
function copy_write_file($stream,$data,&$created){
    [$area,$name,$size]=$data;
    $base=copy_roots()[$area]??null;
    check($base && is_int($size) && $size>=0 && !is_link($base),'Invalid content root.');
    check($area!=='uploads' || !preg_match('/\.(?:php\d*|phtml|phar|cgi|pl)(?:\.|$)/i',$name),'Executable upload refused.');
    $parts=copy_path($name);
    $leaf=array_pop($parts);
    foreach($parts as $dir){
        $base.='/'.$dir;
        check(!is_link($base),'Linked directory refused.');
    }
    $path=$base.'/'.$leaf;
    check(!is_link($path) && wp_mkdir_p($base),'Cannot create content directory.');
    $exists=file_exists($path);
    $hash=hash_init('sha256');
    $f=null;
    if(!$exists){
        $f=local_stream($path,'xb');
        $created[]=$path;
    }
    try{
        while($size>0){
            [$tag,$bytes]=$stream->next();
            check($tag==='B' && strlen($bytes)>0 && strlen($bytes)<=$size,'Invalid file block.');
            hash_update($hash,$bytes);
            if($f)check($f->fwrite($bytes)===strlen($bytes),'Cannot write '.$name);
            $size-=strlen($bytes);
        }
        if($f)check($f->fflush(),'Cannot finish writing the imported file.');
    }finally{unset($f);}
    check(is_file($path) && hash_file('sha256',$path)===hash_final($hash),'Existing file differs or could not be verified. Check '.$area.'/'.$name);
}
function copy_probe($phase){
    try{probe(site().'/',true);}
    catch(Notice $e){throw new Notice(esc_html($phase.' · '.gmdate('H:i:s').' UTC. '.$e->getMessage()));}
}
function copy_import($file,$key,$replace=false){
    global $wpdb;
    $old=$replace?replace_ready():copy_fresh();
    $batch=$replace?new ReplaceFiles():null;
    $writing=false;$snapshot=false;$transaction=false;
    $s=new CopyStream($file,$key,false);
    [$type,$h]=$s->next();
    check($type==='H' && in_array($h['version']??'',[VER,'5.4.0','5.3.2','5.3.1','5.3.0','5.2.1','5.2.0','5.1.5','5.1.4','5.1.3','5.1.2','5.1.1','5.1.0','5.0.2'],true) && $h['wp']===get_bloginfo('version') && $h['prefix']===$wpdb->prefix && $h['home']!==site(),'Use a 5.0.2, 5.1.0, 5.1.1, 5.1.2, 5.1.3, 5.1.4, 5.1.5, 5.2.0, 5.2.1, 5.3.0, 5.3.1, 5.3.2, 5.4.0 or 5.5.0 backup from a different URL with matching WordPress version and table prefix.');
    check(!array_diff($replace?$wpdb->tables('all'):$old,$h['tables']) && count($h['tables'])===count(array_unique($h['tables'])),'Incomplete database manifest.');
    // Homepage requests can rebuild files. Warm up before recording any destination hashes.
    if($batch)copy_probe('Before restore. No site changes applied');
    $map=[$h['home']=>site(),$h['url']=>site_url(),$h['uploads']=>wp_get_upload_dir()['baseurl'],$h['path']=>wp_normalize_path(ABSPATH)];
    foreach($map as $from=>$to){
        check(strlen($from)>1,'Invalid source URL.');
        $map[str_replace('/','\/',$from)]=str_replace('/','\/',$to);
    }
    $id=(str_starts_with('sb',$wpdb->prefix)?'zz':'sb').bin2hex(random_bytes(6));
    $new=$created=$forward=$reverse=[];
    $files=$rows=0;$swapped=false;$stmt=null;
    $sqlMode=$wpdb->get_var('SELECT @@SESSION.sql_mode');
    $conn=$wpdb->dbh;
    $run=static function($sql)use($conn){
        check($conn->query($sql)===true,'Database operation failed. Check permissions and schema compatibility.');
    };
    try{
        $run("SET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO,STRICT_ALL_TABLES'");
        while(true){
            [$tag,$data]=$s->next();
            if($tag==='Z')break;
            if($transaction && $tag!=='R'){
                check($conn->commit(),'Cannot commit staged rows.');
                $transaction=false;
            }
            if($tag==='T'){
                [$table,$schema]=$data;
                check(!$files && ($h['tables'][count($new)]??null)===$table && str_starts_with($table,$wpdb->prefix) && preg_match('/^[A-Za-z0-9_]{1,64}$/D',$table),'Invalid table order.');
                $tmp=$id.'_n'.count($new);
                $run('CREATE TABLE '.$tmp.' '.copy_schema($table,$schema));
                $new[$table]=$tmp;
                $fields=array_column($wpdb->get_results($wpdb->prepare('SHOW COLUMNS FROM %i',$tmp),ARRAY_A),'Field');
                $stmt=$conn->prepare("INSERT INTO $tmp VALUES (".implode(',',array_fill(0,count($fields),'?')).')');
            }elseif($tag==='R'){
                check($stmt && !$files && array_keys($data)===$fields,'Unexpected row.');
                if(!$transaction){
                    check($conn->begin_transaction(),'Cannot start the table import.');
                    $transaction=true;
                }
                $values=array_values(copy_row($table,$data,$map));
                check($stmt->execute($values),'Database row refused.');
                ++$rows;
            }elseif($tag==='F'){
                check(array_keys($new)===$h['tables'],'Missing tables.');
                if($batch)$batch->stage($s,$data);else copy_write_file($s,$data,$created);
                ++$files;
            }else throw new Notice('Unknown archive record.');
        }
        if($transaction){
            check($conn->commit(),'Cannot commit the last table.');
            $transaction=false;
        }
        check($data===[$rows,$files] && $files>0 && array_keys($new)===$h['tables'],'Incomplete backup.');
        check((int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i',$new[$wpdb->users]))>0,'Missing source users.');
        [$forward,$reverse]=replace_queries($id,$old,array_keys($new));
        if($batch){
            check(replace_ready()===$old,'Target table list changed during restore.');
            $batch->snapshot($id,$snapshot);
            replace_record($id,$old,array_keys($new),$batch->changes,$new[$wpdb->options]);
            $writing=true;
            $batch->apply();
        }else check(copy_fresh()===$old,'Destination changed. Stop other writers.');
        $run('RENAME TABLE '.implode(',',$forward));
        $swapped=true;
        wp_cache_flush();
        check(get_option('siteurl')===$map[$h['url']] && get_option('home')===$map[$h['home']],'Destination addresses failed verification.');
        if($batch)purge();
        copy_probe('After database switch');
        wp_clear_auth_cookie();
        if($batch)return 'Website replaced. Restored '.$rows.' rows and checked '.$files.' files. Recovery point '.$id.'. Sign in with the source administrator. Open SiteBridge → Rollback to restore the previous website.';
        return 'Restored '.$rows.' rows and '.$files.' files. Sign in with the source administrator. Original tables retained under '.$id.'_o.';
    }catch(\Throwable $e){
        if($transaction)$conn->rollback();
        if($swapped){
            $run('RENAME TABLE '.implode(',',$reverse));
            wp_cache_flush();
        }
        if($writing){
            replace_reverse_files($id,$batch->changes);
            forget('replace_pending');
            purge();
        }
        if($snapshot)$run("DROP TABLE {$id}_files");
        foreach(array_reverse($created) as $path)if(is_file($path) && !is_link($path))wp_delete_file($path);
        foreach($new as $tmp)$run('DROP TABLE '.$tmp);
        if($swapped && $e instanceof Notice)throw new Notice(esc_html($e->getMessage().' Previous tables and files restored.'));
        throw $e;
    }finally{
        if(is_string($sqlMode) && preg_match('/^[A-Z0-9_,]*$/D',$sqlMode))$run("SET SESSION sql_mode='$sqlMode'");
    }
}
// Long admin exports and restores may exceed the default limit. Respect disabled host functions.
function extend_transfer_time(){
    if(function_exists('set_time_limit'))set_time_limit(0);
}
function copy_download($input){
    copy_access();
    check(!empty($input['confirm']),'Confirm you saved your backup key.');
    extend_transfer_time();
    $file=new \SplTempFileObject(0);
    lock_call(static fn()=>copy_export($file,trim($input['key']??'')));
    copy_stream_download($file);
}
function copy_stream_download($file){
    $length=$file->fstat()['size']??0;
    check($length>28 && $file->fseek(0)===0 && $file->fread(4)==='SBC1' && $file->fseek(0)===0,'The temporary archive is incomplete.');
    send_attachment($file,$length,'sbc');
}
function send_attachment(\SplFileObject $file,int $length,string $extension){
    check(in_array($extension,['sbc','sbd'],true) && $length>0 && $file->fstat()['size']===$length && $file->fseek(0)===0,'Incomplete download.');
    // A page buffer can accumulate even small chunks and duplicate the archive on shutdown.
    foreach(ob_get_status(true) as $buffer){
        check(($buffer['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE)!==0,'An output handler prevents streaming. Disable page buffering for admin-post.php.');
    }
    while(ob_get_level()>0){
        check(ob_end_clean(),'Cannot clear the download buffer.');
    }
    if(ini_get('zlib.output_compression'))ini_set('zlib.output_compression','0');
    check(!headers_sent() && !ini_get('zlib.output_compression'),'Output already started or compression is still active. Check server output settings.');
    nocache_headers();
    header('Cache-Control: private, no-store, no-transform');
    header('X-Accel-Buffering: no');
    header('Content-Length: '.$length);
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="sitebridge-'.gmdate('Ymd-His').'.' . $extension . '"');
    // Stream the exact binary payload. Content-Length lets the browser detect truncation.
    $file->fpassthru();
    exit;
}
function copy_restore($input){
    copy_access();
    check(!empty($input['confirm']) && ($input['address']??'')===site(),'Type the full destination address to confirm.');
    $replace=replace_mode($input);
    extend_transfer_time();
    if(!empty($input['upload'])){
        return copy_finish($input['upload'],trim($input['key']??''),$replace);
    }
    $path=uploaded_path('backup',wp_max_upload_size());
    return copy_import(local_stream($path,'rb'),trim($input['key']??''),$replace);
}

// Upload encrypted fragments outside the webroot. The recovery key is sent only on final submit.
function copy_part_path($id){
    check(is_string($id) && preg_match('/^[a-f0-9]{48}$/D',$id),'Invalid upload reference.');
    $dir=realpath(sys_get_temp_dir());
    check($dir && wp_is_writable($dir),'Enable private temporary storage.');
    foreach([ABSPATH,wp_normalize_path(wp_unslash($_SERVER['DOCUMENT_ROOT']??''))] as $root){
        if(!$root || !realpath($root))continue;
        check(!str_starts_with(strtolower(wp_normalize_path($dir).'/'),strtolower(wp_normalize_path(realpath($root)).'/')),'Temporary storage must be outside the webroot.');
    }
    return $dir.'/sitebridge-'.$id.'.part';
}
function copy_expire($id){
    $path=copy_part_path($id);
    if(is_file($path) && !is_link($path))wp_delete_file($path);
}
add_action('sbd_expire_upload',__NAMESPACE__.'\\copy_expire');
function copy_number($raw){
    check(is_string($raw) && preg_match('/^(0|[1-9][0-9]{0,18})$/D',$raw)
        && (string)(int)$raw===$raw,'Invalid upload position.');
    return (int)$raw;
}
function copy_part($id,$offset,$total,$bytes){
    $slot='part_'.get_current_user_id();
    $state=opt($slot);
    $session=hash('sha256',wp_get_session_token());
    $size=strlen($bytes);
    check($size>0 && $size<=4194304 && $total>0 && $offset>=0 && $offset<=$total-$size,'Invalid upload size.');
    if($offset===0){
        check($id==='' && str_starts_with($bytes,'SBC1'),'Choose a SiteBridge backup.');
        if($state)copy_expire($state['id']);
        $id=bin2hex(random_bytes(24));
        $path=copy_part_path($id);
        $free=disk_free_space(dirname($path));
        check($free!==false && $total<$free*0.8,'Insufficient temporary storage.');
        check(wp_schedule_single_event(time()+DAY_IN_SECONDS,'sbd_expire_upload',[$id]),'Cannot schedule temporary file cleanup.');
        $state=compact('id','total','session')+['expires'=>time()+DAY_IN_SECONDS];
        save($slot,$state);
    }
    check(($state['id']??'')===$id && $state['total']===$total && $state['session']===$session && $state['expires']>time(),'Upload expired. Select the file again.');
    $path=copy_part_path($id);
    check(!is_link($path) && (!$offset || is_file($path)),'Temporary upload missing.');
    $f=local_stream($path,$offset?'r+b':'xb');
    try{
        if(!$offset)check(local_permissions($path,0600),'Cannot protect temporary file.');
        check($f->fseek(0,SEEK_END)===0 && $f->ftell()===$offset && $f->fwrite($bytes)===$size && $f->fflush(),'Interrupted upload. Start again.');
    }finally{unset($f);}
    return $id;
}
add_action('wp_ajax_sbd_copy_part',static function(){
    check_ajax_referer('sbd_manage');
    if(sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD']??''))!=='post')wp_send_json_error('POST required.',405);
    try{
        copy_access();
        $path=validated_upload($_FILES['part']??null,4194304);
        $digits=['options'=>['regexp'=>'/^(0|[1-9][0-9]{0,18})$/D']];
        $offset=copy_number(filter_input(INPUT_POST,'offset',FILTER_VALIDATE_REGEXP,$digits));
        $total=copy_number(filter_input(INPUT_POST,'total',FILTER_VALIDATE_REGEXP,$digits));
        $upload=sanitize_text_field(wp_unslash($_POST['upload']??''));
        $mode=[
            'method'=>sanitize_key(wp_unslash($_POST['method']??'fresh')),
            'phrase'=>sanitize_text_field(wp_unslash($_POST['phrase']??'')),
            'address'=>esc_url_raw(wp_unslash($_POST['address']??'')),
            'isolated'=>isset($_POST['isolated']) && '1'===sanitize_text_field(wp_unslash($_POST['isolated']))
        ];
        $id=lock_call(static function()use($path,$offset,$total,$upload,$mode){
            if(!$offset && replace_mode($mode))copy_probe('Upload preflight. No site changes applied');
            $bytes=file_get_contents($path,false,null,0,4194305);
            check(is_string($bytes) && strlen($bytes)===filesize($path),'Incomplete upload.');
            return copy_part($upload,$offset,$total,$bytes);
        });
        wp_send_json_success($id);
    }catch(\Throwable $e){wp_send_json_error(problem($e),400);}
});
function copy_finish($id,$key,$replace=false){
    $slot='part_'.get_current_user_id();
    $state=opt($slot);
    check($state && $state['id']===$id && $state['session']===hash('sha256',wp_get_session_token()) && $state['expires']>time(),'Upload expired.');
    $path=copy_part_path($id);
    clearstatcache(true,$path);
    check(is_file($path) && !is_link($path),'Backup is incomplete.');
    $f=local_stream($path,'rb');
    $complete=false;
    try{
        // A path stat may still describe a previous chunk on older PHP versions.
        check(($f->fstat()['size']??null)===$state['total'],'Backup is incomplete.');
        $complete=true;
        forget($slot);
        return copy_import($f,$key,$replace);
    }finally{
        unset($f);
        if($complete)copy_expire($id);
    }
}
