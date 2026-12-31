<?php
namespace SiteBridge\Deploy;
defined('ABSPATH') || exit;

const BACKUP_HOOK='sbd_backup_tick';
function backup_access(){
    gh_ready();
    check(current_user_can('export') && current_user_can('import') && wp_is_file_mod_allowed('sitebridge'),'Administrator import, export and file permissions are required.');
}
function backup_root(){
    check(!is_multisite() && wp_is_file_mod_allowed('sitebridge') && function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push') && function_exists('gzdeflate'),'Enable file changes, Sodium and zlib.');
    check(defined('SITEBRIDGE_BACKUP_KEY') && is_string(SITEBRIDGE_BACKUP_KEY) && preg_match('/^[a-f0-9]{64}$/D',SITEBRIDGE_BACKUP_KEY),'Set a random 64-character lowercase hex SITEBRIDGE_BACKUP_KEY on this host.');
    $path=defined('SITEBRIDGE_BACKUP_DIR')?SITEBRIDGE_BACKUP_DIR:'';
    check(is_string($path) && $path && !is_link($path) && is_dir($path) && wp_is_writable($path),'Set SITEBRIDGE_BACKUP_DIR to an existing private writable directory.');
    $base=wp_normalize_path(realpath($path));
    check($base && $base===untrailingslashit(wp_normalize_path($path)) && dirname($base)!==$base,'Use the absolute, canonical backup directory.');
    foreach(array_merge([ABSPATH,WP_CONTENT_DIR,getenv('DOCUMENT_ROOT')?:''],copy_roots()) as $root){
        if(!$root)continue;
        $root=strtolower(trailingslashit(wp_normalize_path(realpath($root)?:$root)));
        $dir=strtolower(trailingslashit($base));
        check(!str_starts_with($dir,$root) && !str_starts_with($root,$dir),'Keep backups outside the web root and all content directories.');
    }
    if(DIRECTORY_SEPARATOR==='/')check((fileperms($base)&0077)===0,'Restrict the backup directory to its owner with mode 0700.');
    $binding=opt('backup_binding','');
    check(!$binding || hash_equals($binding,hash_hmac('sha256',json([$base,site()]),hex2bin(SITEBRIDGE_BACKUP_KEY))),'Storage location, address or key changed. Restore the original configuration before continuing.');
    return $base;
}
function backup_policy(){
    return opt('backup_policy')+['interval'=>'off','keep'=>5,'required'=>false];
}
function backup_directory($base,$id){
    check(is_string($id) && preg_match('/^[a-f0-9]{32}$/D',$id) && !is_link($base.'/'.$id),'Invalid restore point.');
    return $base.'/'.$id;
}
function backup_fs(){
    require_once ABSPATH.'wp-admin/includes/class-wp-filesystem-base.php';
    require_once ABSPATH.'wp-admin/includes/class-wp-filesystem-direct.php';
    return new \WP_Filesystem_Direct(null);
}
function backup_remove($dir){
    check(is_dir($dir) && !is_link($dir),'Review the private backup directory.');
    clearstatcache();
    $names=array_diff(scandir($dir),['.','..']);
    foreach($names as $name)check(preg_match('/^(?:index\.sbi|ready|[a-f0-9]{64}\.block)$/D',$name) && !is_link($dir.'/'.$name) && is_file($dir.'/'.$name),'Unexpected backup files. Review storage manually.');
    foreach(array_unique(array_merge(['ready'],$names)) as $name){
        $path=$dir.'/'.$name;
        if(is_file($path))wp_delete_file($path);
    }
    check(backup_fs()->rmdir($dir),'Check backup retention permissions.');
}
function backup_create($label,$trigger='manual',$independent=false){
    $time=time();
    save('backup_status',['state'=>'Running','time'=>$time,'trigger'=>$trigger]);
    $dir=null;
    $published=false;
    try{
        $base=backup_root();
        check(!opt('replace_pending') && !opt('plugin_journal') && !opt('pull_journal') && !opt('recovery'),'Resolve interrupted recovery before making a new backup.');
        extend_transfer_time();
        $points=opt('backup_points');
        $previous=!$independent && $points?backup_directory($base,array_key_first($points)):'';
        $id=bin2hex(random_bytes(16));
        $path=backup_directory($base,$id);
        check(!file_exists($path) && backup_fs()->mkdir($path,0700),'Cannot create a private restore point.');
        $dir=$path;
        $key=SITEBRIDGE_BACKUP_KEY;
        $blocks=new BackupBlocks($dir,$key,$previous);
        $index=local_stream($dir.'/index.sbi','xb');
        copy_export($index,$key,$blocks,compact('id','label','time','trigger')+['format'=>1]);
        unset($index);
        $info=backup_read($dir,$key,null,site());
        $info['written']=$blocks->written;
        $info['reused']=$blocks->reused;
        $info['verified']=time();
        $new=[$id=>$info]+$points;
        save('backup_binding',hash_hmac('sha256',json([$base,site()]),hex2bin($key)));
        save('backup_points',$new);
        $published=true;
        $marker=local_stream($dir.'/ready','xb');
        check($marker->fwrite("1\n")===2 && $marker->fflush(),'Cannot mark restore point ready.');
        unset($marker);
        save('backup_status',['state'=>'Verified','time'=>time(),'trigger'=>$trigger]);
        // Never prune before a full authenticated read of the new snapshot.
        foreach(array_slice($new,backup_policy()['keep'],null,true) as $old=>$unused){
            try{
                backup_remove(backup_directory($base,$old));
                unset($new[$old]);
                save('backup_points',$new);
            }catch(\Throwable $e){
                save('backup_status',['state'=>'Verified · cleanup needed','time'=>time(),'trigger'=>$trigger]);
                break;
            }
        }
        return $info;
    }catch(\Throwable $e){
        unset($index,$marker);
        if($dir && !$published){
            try{backup_remove($dir);}catch(\Throwable $ignored){}
        }
        save('backup_status',['state'=>'Failed','time'=>time(),'trigger'=>$trigger]);
        throw $e;
    }
}
function backup_before($action){
    if(!backup_policy()['required'])return;
    backup_access();
    DeploymentRun::phase('Create and verify restore point');
    backup_create('Before '.DeploymentRun::ACTIONS[$action],'deployment');
    DeploymentRun::phase('Backup verified');
}
function backup_tick(){
    try{
        lock_call(static function(){
            security_idle();
            if(backup_policy()['interval']!=='off')backup_create('Scheduled backup','schedule');
        });
    }catch(\Throwable $e){
        if((opt('backup_status')['state']??'')!=='Failed')update_option('sbd_backup_skip',time(),false);
        event('Scheduled backup failed or another deployment holds the lock. Check storage, configuration and the next run.',true);
    }
}
add_action(BACKUP_HOOK,__NAMESPACE__.'\\backup_tick');
function backup_settings($input){
    $interval=$input['interval']??'off';
    $keep=(int)($input['keep']??0);
    $required=!empty($input['required']);
    check(in_array($interval,['off','daily','weekly'],true) && $keep>=2 && $keep<=30,'Choose a valid schedule and keep 2–30 points.');
    if($required || $interval!=='off')backup_root();
    $old=backup_policy();
    if($old['interval']!==$interval || ($interval!=='off' && !wp_next_scheduled(BACKUP_HOOK))){
        $removed=wp_clear_scheduled_hook(BACKUP_HOOK,[],true);
        check(!is_wp_error($removed) && $removed!==false,'Could not update the scheduled task.');
        if($interval!=='off' && !wp_schedule_event(time()+300,$interval,BACKUP_HOOK)){
            if($old['interval']!=='off')wp_schedule_event(time()+300,$old['interval'],BACKUP_HOOK);
            throw new Notice('Could not schedule the backup. Check WordPress cron.');
        }
    }
    save('backup_policy',compact('interval','keep','required'));
    return 'Backup settings saved. Retention applies after the next verified point.';
}
function backup_point($input){
    $id=$input['point']??'';
    $dir=backup_directory(backup_root(),$id);
    $point=opt('backup_points')[$id]??null;
    check($point && digest($point)===($input['ticket']??''),'Refresh the restore points.');
    return $dir;
}
function backup_download($input){
    backup_access();
    check(!empty($input['confirm']),'Save the download key separately.');
    $file=new \SplTempFileObject(0);
    lock_call(static fn()=>security_export('backup_download',static function()use($input,$file){
        extend_transfer_time();
        $out=new CopyStream($file,trim($input['key']??''),true);
        backup_read(backup_point($input),SITEBRIDGE_BACKUP_KEY,static fn($tag,$data)=>$out->put($tag,$data),site());
        check($file->fflush(),'Check temporary disk space.');
    }));
    copy_stream_download($file);
}
function backup_action($input){
    backup_access();
    if($input['do']==='backup_settings')return backup_settings($input);
    check(in_array($input['do'],['backup_create','backup_verify','backup_preview','backup_restore'],true),'Invalid backup action.');
    if($input['do']==='backup_create'){
        $label=sanitize_text_field($input['label']??'');
        check($label!=='' && strlen($label)<=100,'Give this restore point a short name.');
        backup_create($label,'manual',!empty($input['independent']));
        return 'Restore point saved and verified.';
    }
    $dir=backup_point($input);
    if($input['do']==='backup_verify'){
        extend_transfer_time();
        backup_read($dir,SITEBRIDGE_BACKUP_KEY,null,site());
        $points=opt('backup_points');
        $points[$input['point']]['verified']=time();
        save('backup_points',$points);
        return 'The full index and every file block passed verification.';
    }
    return backup_selection($dir,$input);
}

function backup_item($dir,$kind,$name){
    global $wpdb;
    $value=null;
    $table=$collect=false;
    if($kind==='page'){
        check(ctype_digit($name) && (int)$name>0,'Enter the existing page or post ID.');
    }else{
        check($kind==='image' && preg_match('/\.(?:jpg|jpeg|png|webp)$/iD',$name),'Choose a JPEG, PNG or WebP upload.');
        copy_path($name);
    }
    backup_read($dir,SITEBRIDGE_BACKUP_KEY,static function($tag,$data)use(&$value,&$table,&$collect,$wpdb,$kind,$name){
        if($tag==='T')$table=$data[0]===$wpdb->posts;
        if($kind==='page' && $tag==='R' && $table && base64_decode($data['ID'])===$name){
            $value=[];
            foreach(['post_title','post_content','post_excerpt','post_type','post_name','post_password'] as $field)$value[$field]=base64_decode($data[$field],true);
        }
        if($tag==='F'){
            $collect=$kind==='image' && $data[0]==='uploads' && $data[1]===$name;
            if($collect){
                check($data[2]<=8388608,'Choose an image under 8 MiB.');
                $value='';
            }
        }
        if($tag==='B' && $collect)$value.=$data;
    },site());
    check($value!==null,'The selected item is absent from that snapshot.');
    return $value;
}
function backup_current($kind,$name,$value){
    if($kind==='page'){
        $id=(int)$name;
        $p=get_post($id);
        check($p && in_array($p->post_type,['page','post'],true) && $p->post_type===$value['post_type'] && $p->post_name===$value['post_name'] &&
            !$p->post_password && !$value['post_password'] && current_user_can('edit_post',$id) && !wp_check_post_lock($id) &&
            !get_post_meta($id,'_elementor_data',true),'Use an unlocked regular page or post with the same ID and slug.');
        return digest(record($id));
    }
    $path=replace_path('uploads',$name,copy_roots());
    $expected=match(strtolower(pathinfo($name,PATHINFO_EXTENSION))){'jpg','jpeg'=>'image/jpeg','webp'=>'image/webp','png'=>'image/png'};
    check(current_user_can('upload_files') && is_file($path) && wp_get_image_mime($path)===$expected &&
        (getimagesizefromstring($value)['mime']??'')===$expected,'Use an existing upload with matching image format.');
    return replace_hash($path);
}
function backup_selection($dir,$input){
    check(!opt('pending') && !opt('recovery'),'Resolve pending content and recovery first.');
    $kind=$input['kind']??'';
    $name=trim($input['item']??'');
    extend_transfer_time();
    $point=$input['point'];
    $value=backup_item($dir,$kind,$name);
    $before=backup_current($kind,$name,$value);
    $after=$kind==='page'?digest($value):hash('sha256',$value);
    $slot='sbd_selection_'.get_current_user_id();
    $review=compact('kind','name','point','before','after');
    if($input['do']==='backup_preview'){
        $review['summary']=$kind==='page'?wp_html_excerpt(wp_strip_all_tags($value['post_title'].' · '.$value['post_content']),240):size_format(strlen($value));
        $review['token']=bin2hex(random_bytes(16));
        set_transient($slot,$review,600);
        return 'Selection verified. Review the item below before restoring.';
    }
    $saved=get_transient($slot);
    check($input['do']==='backup_restore' && !empty($input['confirm']) && $saved && hash_equals($saved['token'],$input['token']??'') &&
        array_intersect_key($saved,$review)===$review,'The preview expired or an item changed. Preview again.');
    delete_transient($slot);
    backup_create('Before selective restore','recovery');
    if($kind==='page')clean_post_cache((int)$name);
    check(backup_current($kind,$name,$value)===$before,'A newer edit stopped recovery.');
    if($kind==='page'){
        $fields=array_intersect_key($value,array_flip(['post_title','post_content','post_excerpt']));
        $id=wp_update_post(wp_slash(['ID'=>(int)$name]+$fields),true);
        check(!is_wp_error($id) && $id && array_replace($fields,array_intersect_key(get_post($id,ARRAY_A),$fields))===$fields,'Review the saved post and recovery point. A filter changed the content.');
    }else{
        $path=replace_path('uploads',$name,copy_roots());
        replace_install($path,$before,$after,fileperms($path)&0777,static function($out)use($value){
            check($out->fwrite($value)===strlen($value),'Incomplete image write.');
        });
        check(replace_hash($path)===$after,'Check the saved image and recovery point.');
    }
    purge();
    return 'Restored one item and saved a new recovery point. Review the result on this site.';
}
function backup_form($action,$point){
    form($action,'backups',digest($point));
    echo '<input type="hidden" name="point" value="'.esc_attr($point['id']).'">';
}
function backup_panel(){
    try{backup_access();}catch(\Throwable $e){echo '<p>Administrator backup access required.</p>';return;}
    $ready=true;
    try{backup_root();}catch(\Throwable $e){$ready=false;}
    $policy=backup_policy();
    $last=opt('backup_status');
    $next=wp_next_scheduled(BACKUP_HOOK);
    echo '<div class="sb-home"><small>BACKUPS</small><h2>'.esc_html($ready?'Private storage ready':'Set up private storage').'</h2>';
    if($last){
        $state=$last['state']==='Running' && time()-$last['time']>3600?'Completion unknown':$last['state'];
        echo '<p>Last attempt · '.esc_html($state.' · '.$last['trigger'].' · '.gmdate('Y-m-d H:i',$last['time']).' UTC').'</p>';
    }
    if(opt('backup_skip',0)>($last['time']??0))echo '<p>Scheduled run skipped. Check Diagnostics and the next run.</p>';
    if(defined('DISABLE_WP_CRON') && DISABLE_WP_CRON && $policy['interval']!=='off')echo '<p>WordPress cron is disabled. Confirm your host runs scheduled events.</p>';
    echo '<p>Next run · '.esc_html($next?gmdate('Y-m-d H:i',$next).' UTC':($policy['interval']==='off'?'Off':'Missing · save the schedule again')).'</p>';
    sb_link('export','Export a one-time backup');echo '</div>';
    if(!$ready){
        box('Connect a private folder','Ask your host to create a dedicated writable directory outside all public web roots. Use owner-only permissions. Keep the key in a password manager and outside the database.');
        echo '<p>In wp-config.php set <code>SITEBRIDGE_BACKUP_DIR</code> to the absolute directory and <code>SITEBRIDGE_BACKUP_KEY</code> to 64 random lowercase hex characters from <code>openssl rand -hex 32</code>. Never commit the key. Existing points need their original storage and key.</p></section>';
        if(!$policy['required'] && $policy['interval']==='off')return;
    }
    if($ready){
        box('Create a restore point','Includes the database and supported files. Unchanged file blocks can share storage. Avoid concurrent site edits. Keep this tab open until verification finishes.');
        form('backup_create','backups');
        echo '<p><label>Point name <input name="label" maxlength="100" required placeholder="Before theme update"></label></p>';
        echo '<p><label><input type="checkbox" name="independent" value="1"> Write all file blocks again. Use this if shared blocks are damaged or you need a separate copy.</label></p>';
        submit('Back up and verify');echo '</section>';
    }
    box('Automatic backups','WordPress cron runs on site visits. Use a host scheduler for quiet sites. The first scheduled run is due five minutes after setup.');
    form('backup_settings','backups');
    echo '<p><label>Schedule <select name="interval">';
    foreach(['off'=>'Off','daily'=>'Daily','weekly'=>'Weekly'] as $key=>$name)echo '<option value="'.esc_attr($key).'" '.selected($policy['interval'],$key,false).'>'.esc_html($name).'</option>';
    echo '</select></label> <label>Keep the newest <input type="number" class="small-text" required min="2" max="30" name="keep" value="'.(int)$policy['keep'].'"> points</label></p>
    <label><input type="checkbox" name="required" value="1" '.checked($policy['required'],true,false).'> Require a verified local backup before applying content, pulling code or installing an approved plugin on this site.</label>
    <p>Failure stops those operations. Retention deletes older points after the next verified backup, including named points. External deployments need separate host backups.</p>';
    submit('Save backup settings');echo '</section>';
    if(!$ready)return;
    echo '<details><summary>Offsite copies and emergency recovery</summary><p>Use the separate SiteBridge recovery kit outside WordPress. A host administrator can schedule verified copies to a configured rclone remote such as Google Drive or Amazon S3. Local verification does not confirm cloud delivery. Check your host job logs and keep the site key offline.</p></details>';
    $points=opt('backup_points');
    $review=get_transient('sbd_selection_'.get_current_user_id());
    if($review && isset($points[$review['point']])){
        box('Review one item · '.$points[$review['point']]['label'],$review['name'].' · '.$review['summary'].' · '.site());
        echo '<p>Restoring overwrites the current item and creates a safety point first. Check the source and destination before approving.</p>';
        backup_form('backup_restore',$points[$review['point']]);
        foreach(['kind','name','token'] as $key)echo '<input type="hidden" name="'.($key==='name'?'item':esc_attr($key)).'" value="'.esc_attr($review[$key]).'">';
        submit('Restore selected item',true);echo '</section>';
    }
    box('Restore points','Expand a point to verify it, download a complete encrypted copy or restore one item. Full website imports still require an isolated destination.');
    if(!$points)echo '<p>No points yet. Create your first backup above.</p>';
    foreach($points as $point){
        echo '<details><summary>'.esc_html($point['label'].' · '.gmdate('Y-m-d H:i:s',$point['time']).' UTC').'</summary><p>'.esc_html($point['id']).'</p><p>'.(int)$point['files'].' files · '.(int)$point['rows'].' rows · '.(int)$point['written'].' new blocks · '.(int)$point['reused'].' shared blocks · Verified '.esc_html(gmdate('Y-m-d H:i',$point['verified'])).' UTC</p>';
        backup_form('backup_verify',$point);submit('Verify again',false,false);
        backup_form('backup_download',$point);
        echo '<p><label>Save this download key separately <input readonly name="key" autocomplete="off" value="'.esc_attr(bin2hex(random_bytes(32))).'"></label></p><label><input required type="checkbox" name="confirm" value="1"> I saved the key for this download.</label> ';
        submit('Download encrypted copy',false,false);
        backup_form('backup_preview',$point);
        echo '<p><label>Restore <select name="kind"><option value="page">Post or page text</option><option value="image">Uploaded image</option></select></label> <label>ID or uploads path <input required name="item" placeholder="42 or 2026/01/photo.jpg"></label></p><p>Only title, body and excerpt for regular posts and pages, or an existing JPEG, PNG or WebP up to 8 MiB. Image thumbnails and metadata stay unchanged.</p>';
        submit('Preview one item',false,false);
        echo '</details>';
    }
    echo '</section>';
}
