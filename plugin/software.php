<?php
namespace SiteBridge\Deploy;
defined('ABSPATH') || exit;

function sb_read_git_blob($c,$token,$sha){
    $blob=gh_api($c,$token,'GET','/git/blobs/'.gh_oid($sha));
    check(($blob['encoding']??'')==='base64','Expected GitHub file content.');
    $bytes=base64_decode($blob['content']??'',true);
    check($bytes!==false && strlen($bytes)<=4194304 && !str_contains($bytes,"\0") && preg_match('//u',$bytes) && sha1('blob '.strlen($bytes)."\0".$bytes)===$sha,'Invalid or oversized GitHub content.');
    return $bytes;
}

// A release names an installed plugin and two versions. Never accept a remote download URL.
function sb_valid_offer($file,$v){
    return is_string($file) && preg_match('~^[a-z0-9_-]+/[a-zA-Z0-9_-]+\.php$~D',$file)
        && dirname($file)!=='sitebridge-deployment-manager'
        && is_array($v) && is_string($v['old']??null) && is_string($v['new']??null)
        && preg_match('/^[0-9][0-9A-Za-z._-]{0,48}$/D',$v['new']) && preg_match('/^[0-9][0-9A-Za-z._-]{0,48}$/D',$v['old'])
        && version_compare($v['new'],$v['old'],'>');
}
function sb_offers(){
    $trust=opt('trust');
    if(!$trust || ($trust['host']??'')!==site())return [];
    return array_filter(opt('offers'),static fn($r)=>$r['expires']>time() && $r['trust']===digest($trust));
}
function sb_receive_offer($data){
    $file=$data['file']??'';
    $v=$data['versions']??[];
    check(sb_valid_offer($file,$v) && ($data['sourceScan']['plugins'][$file]??'')===$v['new'].' · active','Invalid source version.');
    $here=inventory();
    check(($here['plugins'][$file]??'')===$v['old'].' · active','Installed version changed.');
    $pin=$data['pin']??[];
    if($pin)check(preg_match('~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~D',$pin['repo']) && gh_oid($pin['commit']) && preg_match('/^[A-Za-z0-9_-]+$/D',$pin['branch']),'Invalid release reference.');
    $offers=sb_offers();
    $offers[$file]=['file'=>$file,'versions'=>['old'=>$v['old'],'new'=>$v['new']],'pin'=>$pin,'expires'=>time()+DAY_IN_SECONDS,'trust'=>digest(opt('trust'))];
    save('offers',$offers);
    return ['ok'=>true];
}
function sb_pin_path($file){return '.sitebridge/plugins/'.dirname($file).'.json';}
function sb_pin_bytes($file,$version){
    return json(['plugin'=>$file,'version'=>$version])."\n";
}
function sb_read_pin($c,$token,$head,$file){
    $commit=gh_api($c,$token,'GET','/git/commits/'.$head);
    $base=gh_oid($commit['tree']['sha']??null);
    $list=gh_api($c,$token,'GET','/git/trees/'.$base.'?recursive=1');
    check(isset($list['tree']) && empty($list['truncated']),'Cannot verify repository.');
    foreach($list['tree'] as $item)if($item['path']===sb_pin_path($file)){
        check($item['type']==='blob' && $item['mode']==='100644','Unexpected plugin record.');
        return [$base,sb_read_git_blob($c,$token,$item['sha'])];
    }
    return [$base,null];
}
function sb_publish_pin($c,$file,$version,$input){
    check($c && $c['private'] && empty(opt('gh_app')['readonly']) && !opt('pull_journal'),'Select a private repository with write access.');
    $stage=$c['stage'];$branch=sb_branch($c,$stage);
    $token=gh_token($c['installation'],$c['repo'],true);
    $head=gh_tip($c,$token,$stage);
    if(isset($c['role']))automation_manual_guard(gh_index($c,$token,$head)[2],$stage);
    elseif(!empty($c['target']))automation_destination($c,send('scan',[]));
    $bytes=sb_pin_bytes($file,$version);
    if($stage==='production'){
        check(($input['production']??'')==='production','Type production to promote.');
        $staging=gh_tip($c,$token,'staging');
        check(sb_read_pin($c,$token,$staging,$file)[1]===$bytes && gh_run($c,$token,'staging',$staging)['status']==='success','The reviewed staging release must contain this version.');
        probe(site().'/');
    }
    [$base,$current]=sb_read_pin($c,$token,$head,$file);
    if($current!==$bytes){
        if($current!==null){
            $previous=json_decode($current,true);
            check(($previous['plugin']??'')===$file && version_compare($version,$previous['version']??'','>'),'A different or newer plugin record is on the branch.');
        }
        $tree=gh_api($c,$token,'POST','/git/trees',['base_tree'=>$base,'tree'=>[['path'=>sb_pin_path($file),'type'=>'blob','mode'=>'100644','content'=>$bytes]]]);
        gh_commit($c,$token,$head,$base,gh_oid($tree['sha']??null),'Plugin version',1);
        $head=opt('gh_history')[0]['new'];
    }
    return ['repo'=>$c['name'],'branch'=>$branch,'commit'=>$head];
}
function sb_verify_pin($offer){
    $pin=$offer['pin'];
    $c=manual_config();
    if(!$pin || !$c)return;
    check($c['role']!=='local' && $pin['repo']===$c['name'] && $pin['branch']===sb_branch($c,$c['role']),'Check the receiving repository and branch.');
    $token=gh_token($c['installation'],$c['repo']);
    $head=gh_tip($c,$token,$c['role']);
    check(sb_read_pin($c,$token,$head,$offer['file'])[1]===sb_pin_bytes($offer['file'],$offer['versions']['new']),'The version on the branch changed. Request a fresh release.');
}
function sb_update_card($scan,$file,$v){
    $c=gh_config();
    box(ucfirst(dirname($file)).' · '.$v['old'].' → '.$v['new'],target().' · '. $file);
    $available=get_site_transient('update_plugins');
    $item=$available->no_update[$file]??$available->response[$file]??null;
    if(!sb_valid_offer($file,$v) || ($item->id??'')!=='w.org/plugins/'.dirname($file)){
        echo '<p>WordPress.org package unavailable or unverified. Check for updates on this site or use the vendor installer.</p>';
        form('refresh_software','plugins');submit('Check WordPress.org again',false,false);echo '</section>';return;
    }
    if(version_compare($scan['there']['core']['SiteBridge'],'5.2.0','<')){
        echo '<p>Install SiteBridge 5.2 or later on the receiving site to enable approval and pull.</p>';
        echo '<a class="button" href="'.esc_url(target().'/wp-admin/plugin-install.php?tab=upload').'">Update destination SiteBridge</a></section>';return;
    }
    form('software_send','plugins',digest([$file,$v,target(),$c]));
    echo '<input type="hidden" name="file" value="'.esc_attr($file).'">';
    if($c){
        echo '<p>'.esc_html($c['name'].' / '.sb_branch($c,$c['stage'])).' · Commits a version record only. A push can trigger existing workflows. The destination approves installation separately.</p>';
        if($c['stage']==='production')echo '<p>Type production <input required name="production" pattern="production"></p>';
    }
    echo '<p><label><input type="checkbox" name="confirm" value="1" required> Send '.esc_html($v['new'].' to '.target()).' for approval.</label></p>';
    submit($c?'Push to '.sb_branch($c,$c['stage']):'Send update for approval');
    echo '</section>';
}
function sb_software($scan){
    $offers=sb_offers();
    box('Plugin updates','Send a version to the receiving administrator. Pull installs the exact WordPress.org update offered there. Private or premium packages need their vendor installer.');
    if($scan['error'])echo '<p>'.esc_html($scan['error']).'</p>';
    if(!$scan['connected'] && !$offers)echo '<p>Check Notifications for incoming releases or connect a destination in Settings.</p>';
    if($scan['connected'] && !$scan['updates'])echo '<p>No newer active plugin versions on this source.</p>';
    if($scan['connected'] && version_compare($scan['there']['core']['SiteBridge'],'5.2.0','<') && !$scan['updates']){
        echo '<p>Upgrade the receiving site to SiteBridge 5.2 or later before sending software.</p>';
    }
    if($offers)sb_link('inbox',count($offers).' incoming · Review and pull',true);
    sb_link('plugins','Refresh');echo '</section>';
    foreach($scan['updates'] as $file=>$v)sb_update_card($scan,$file,$v);
    foreach(['core'=>'WordPress, themes and SiteBridge','plugins'=>'Other plugin differences'] as $group=>$title){
        $rows=array_diff_key($scan['diff'][$group],$scan['updates']);
        if($group==='plugins')unset($rows['sitebridge-deployment-manager/sitebridge-deployment-manager.php']);
        if(!$rows)continue;
        box($title,'Review installation, activation and environment-specific differences separately.');
        foreach($rows as $file=>[$left,$right])echo '<p><b>'.esc_html($file).'</b> · Source '.esc_html($left).' · Destination '.esc_html($right).'</p>';
        echo '</section>';
    }
}
function sb_offer_cards(){
    foreach(sb_offers() as $file=>$offer){
        $v=$offer['versions'];$pin=$offer['pin'];
        box('Pull '.ucfirst(dirname($file)).' · '.$v['old'].' → '.$v['new'],opt('trust')['from'].' · '.$file);
        if($pin)echo '<p><a href="'.esc_url('https://github.com/'.$pin['repo'].'/commit/'.$pin['commit']).'">'.esc_html($pin['repo'].' / '.$pin['branch'].' · '.substr($pin['commit'],0,9)).'</a> · Signed version request</p>';
        echo '<p>Only the installed plugin is updated through WordPress.org. Plugin database upgrades can run automatically. Keep an independent database backup. File rollback cannot reverse migrations.</p>';
        form('software_receive','inbox',digest($offer));
        echo '<input type="hidden" name="file" value="'.esc_attr($file).'"><label><input type="checkbox" name="confirm" required value="1"> I verified this release and have a current backup.</label><br><button class="button" name="decline" value="1" formnovalidate>Decline</button> ';
        submit('Pull and update');echo '</section>';
    }
}
function sb_plugin_files($file,$zip=null){
    $slug=dirname($file);$dir=WP_PLUGIN_DIR.'/'.$slug;
    check(!is_link($dir) && is_dir($dir) && wp_is_writable($dir) && is_file(WP_PLUGIN_DIR.'/'.$file),'Plugin directory unavailable.');
    $files=[];
    foreach(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::SELF_FIRST) as $item){
        check(!$item->isLink(),'Linked plugin files require a separate backup.');
        if($item->isDir())continue;
        $path=$item->getPathname();
        $rel=wp_normalize_path(substr($path,strlen(WP_PLUGIN_DIR)+1));
        $hash=hash_file('sha256',$path);
        check($item->isFile() && $hash && (!$zip || $zip->addFile($path,$rel)),'Cannot back up the plugin.');
        $files[$rel]=$hash;
    }
    ksort($files);
    return digest($files);
}
function sb_plugin_backup($file,$v){
    check(class_exists('ZipArchive'),'Enable PHP ZipArchive on the receiver.');
    $id=bin2hex(random_bytes(24));
    $path=copy_part_path($id).'.zip';
    $zip=new \ZipArchive();
    check($zip->open($path,\ZipArchive::CREATE|\ZipArchive::EXCL)===true,'Private backup storage unavailable.');
    try{
        $before=sb_plugin_files($file,$zip);
        check($zip->close() && local_permissions($path,0600) && $before===sb_plugin_files($file),'Plugin files changed while backing up.');
    }catch(\Throwable $e){
        unset($zip);
        if(is_file($path) && !is_link($path))wp_delete_file($path);
        throw $e;
    }
    $job=['site'=>site(),'file'=>$file,'versions'=>$v,'before'=>$before,'id'=>$id,'sha'=>hash_file('sha256',$path),'date'=>gmdate('Y-m-d H:i')];
    check($job['sha'],'Backup failed.');
    return $job;
}
function sb_upgrader(){
    require_once ABSPATH.'wp-admin/includes/file.php';
    require_once ABSPATH.'wp-admin/includes/plugin.php';
    require_once ABSPATH.'wp-admin/includes/class-wp-upgrader.php';
    check(get_filesystem_method([],WP_PLUGIN_DIR)==='direct','The receiver needs direct WordPress filesystem access.');
    return new \Plugin_Upgrader(new \Automatic_Upgrader_Skin());
}
function sb_restore_plugin($job,$automatic=false){
    $file=$job['file'];
    check($job['site']===site() && sb_valid_offer($file,$job['versions']),'Wrong recovery site.');
    $path=copy_part_path($job['id']).'.zip';
    check(!is_link($path) && is_file($path) && $job['sha']===hash_file('sha256',$path),'The temporary plugin snapshot expired. Restore the host backup.');
    if(!$automatic)check(isset($job['after']) && sb_plugin_files($file)===$job['after'],'Plugin files changed. Review the host backup.');
    $ok=sb_upgrader()->install($path,['overwrite_package'=>true]);
    wp_clean_plugins_cache(false);
    check($ok===true && sb_plugin_files($file)===$job['before'],'File recovery failed. Use the host backup.');
    if(!is_plugin_active($file))activate_plugin($file,'',false,true);
    check(is_plugin_active($file),'Review plugin activation after recovery.');
    forget('plugin_journal');
    if(!$automatic)forget('plugin_backup');
    if(is_file($path))wp_delete_file($path);
    probe(site().'/',true);
}
function sb_install_offer($offer){
    $file=$offer['file'];$v=$offer['versions'];
    check(sb_valid_offer($file,$v) && !opt('plugin_journal') && !opt('replace_pending') && !opt('pull_journal') && !opt('recovery') && !opt('pending'),'Resolve pending work first.');
    sb_verify_pin($offer);
    $upgrader=sb_upgrader();
    check((inventory()['plugins'][$file]??'')===$v['old'].' · active','Installed version changed.');
    check(empty(get_plugins()[$file]['UpdateURI']),'Use the vendor updater for plugins with custom update sources.');
    $slug=dirname($file);
    delete_site_transient('update_plugins');
    wp_update_plugins();
    $update=get_site_transient('update_plugins')->response[$file]??null;
    $package='https://downloads.wordpress.org/plugin/'.$slug.'.'.$v['new'].'.zip';
    check(($update->id??'')==='w.org/plugins/'.$slug && ($update->slug??'')===$slug && ($update->new_version??'')===$v['new'] && ($update->package??'')===$package,
        'WordPress.org does not currently offer this exact release here. Update the source to the latest compatible version and send again.');
    check(empty($update->requires_php) || version_compare(PHP_VERSION,$update->requires_php,'>='),'Update PHP first.');
    check(empty($update->requires) || version_compare(get_bloginfo('version'),$update->requires,'>='),'Update WordPress first.');
    probe(site().'/',true);
    backup_before('software_receive');
    check((inventory()['plugins'][$file]??'')===$v['old'].' · active','Plugin changed during backup.');
    DeploymentRun::phase('Backup',1);
    $job=sb_plugin_backup($file,$v);
    save('plugin_journal',$job);
    try{
        $guard=static function($reply,$url)use($package){
            return $url===$package?$reply:new \WP_Error('sbd_version','The reviewed package changed.');
        };
        add_filter('upgrader_pre_download',$guard,PHP_INT_MAX,2);
        DeploymentRun::phase('Install plugin');
        try{$ok=$upgrader->upgrade($file);}
        finally{remove_filter('upgrader_pre_download',$guard,PHP_INT_MAX);}
        wp_clean_plugins_cache(false);
        if($ok===true && !is_plugin_active($file))activate_plugin($file,'',false,true);
        check($ok===true && (inventory()['plugins'][$file]??'')===$v['new'].' · active','WordPress did not install the expected version.');
        DeploymentRun::phase('Verification');
        $job['after']=sb_plugin_files($file);
        save('plugin_journal',$job);
        probe(site().'/',true);
        $previous=opt('plugin_backup');
        save('plugin_backup',$job);
        forget('plugin_journal');
        if($previous && $previous['site']===site()){
            try{copy_expire_zip($previous);}catch(\Throwable $ignored){event('Old plugin snapshot cleanup deferred.',true);}
        }
    }catch(\Throwable $e){
        if(is_file(WP_PLUGIN_DIR.'/'.$file) && sb_plugin_files($file)===$job['before'] && is_plugin_active($file)){
            forget('plugin_journal');copy_expire_zip($job);
        }else{
            DeploymentRun::phase('Recovery');
            sb_restore_plugin($job,true);
            DeploymentRun::phase('Recovered');
        }
        throw $e;
    }
}
function copy_expire_zip($job){
    $path=copy_part_path($job['id']).'.zip';
    if(is_file($path) && !is_link($path) && hash_file('sha256',$path)===$job['sha'])wp_delete_file($path);
}
function sb_software_action($input){
    gh_ready();
    check(current_user_can('update_plugins') && wp_is_file_mod_allowed('sitebridge'),'Plugin update permission required.');
    $file=$input['file']??'';
    $ticket=$input['ticket']??'';
    if($input['do']==='software_send'){
        $scan=sb_scan();$c=gh_config();
        $v=$scan['updates'][$file]??null;
        check(!empty($input['confirm']) && sb_valid_offer($file,$v) && digest([$file,$v,target(),$c])===$ticket && version_compare($scan['there']['core']['SiteBridge'],'5.2.0','>='),'Refresh and review the plugin version on both sites.');
        check(!opt('manual') || $c,'Confirm the configured sender and its destination before publishing.');
        check(!opt('gh_config') || $c,'Reconfirm the GitHub destination in Settings.');
        $feed=get_site_transient('update_plugins');
        $meta=$feed->no_update[$file]??$feed->response[$file]??null;
        check(($meta->id??'')==='w.org/plugins/'.dirname($file),'Refresh WordPress.org metadata before publishing.');
        $pin=$c?sb_publish_pin($c,$file,$v['new'],$input):[];
        DeploymentRun::phase('Notify destination',1);
        try{send('software',['file'=>$file,'versions'=>$v,'pin'=>$pin]);}
        catch(\Throwable $e){throw new Notice(esc_html(($pin?'Git updated. Retry sending the notification. ':'').$e->getMessage()));}
        return 'Version sent. Open Notifications on the receiving site and choose Pull and update.';
    }
    if($input['do']==='software_undo'){
        $job=opt('plugin_journal')?:opt('plugin_backup');
        check($job && !empty($input['confirm']) && digest($job)===$ticket,'Refresh the recovery point.');
        sb_restore_plugin($job);
        return 'Previous plugin files restored. Verify native database compatibility.';
    }
    $offers=sb_offers();$offer=$offers[$file]??null;
    check($offer && digest($offer)===$ticket,'Request expired or changed.');
    if(empty($input['decline'])){
        check(!empty($input['confirm']),'Confirm the backup first.');
        sb_install_offer($offer);
    }
    unset($offers[$file]);save('offers',$offers);
    return !empty($input['decline'])?'Request declined.':'Plugin updated. Check its native database updater, then refresh the source.';
}
function sb_plugin_recovery(){
    $job=opt('plugin_journal')?:opt('plugin_backup');
    if(!$job)return;
    box('Plugin files · '.$job['file'],$job['date'].' UTC · Temporary backup of '.$job['versions']['old'].'. Newer file changes block rollback. Database changes need a host backup.');
    if(isset($job['after'])){
        form('software_undo','history',digest($job));
        submit('Restore previous plugin files',true,false);
    }else echo '<p>Interrupted update. Inspect the host backup before continuing.</p>';
    echo '</section>';
}
