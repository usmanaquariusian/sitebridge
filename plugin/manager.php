<?php
namespace SiteBridge\Deploy;
defined('ABSPATH') || exit;

const PAGE = 'sitebridge-deploy';
const TYPES = ['page','post','elementor_library','product'];
const META = ['_elementor_data','_elementor_page_settings','_elementor_edit_mode','_elementor_version',
    '_elementor_pro_version','_elementor_template_type','_elementor_template_sub_type',
    '_elementor_popup_display_settings','_wp_page_template','_thumbnail_id'];
const MAX_ITEMS = 20;
const MAX_BODY = 20 * 1024 * 1024; // Encoded media, content and signed metadata.
const MAX_MEDIA = 10 * 1024 * 1024;
const VER = '3.0.0';

class Notice extends \RuntimeException {}
function check($ok,$message) {
    if (!$ok) throw new Notice($message);
}
function site() { return untrailingslashit(home_url()); }
function json($value) { return json_encode($value,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR); }
function digest($value) { return hash('sha256',json($value)); }
function save($name,$value) {
    if (!update_option('sbd_'.$name,$value,false)) {
        check(get_option('sbd_'.$name)===$value,'Database write failed. Check storage and database permissions.');
    }
}
function opt($name,$default=[]) { return get_option('sbd_'.$name,$default); }
function forget($name) { delete_option('sbd_'.$name); }
function admin_ok() {
    return current_user_can('manage_options') && current_user_can('unfiltered_html')
        && current_user_can('edit_others_pages') && (!is_multisite() || is_super_admin());
}
function event($message,$error=false) {
    global $wpdb;
    static $writing=false;
    if ($writing) return;
    $writing=true;
    try {
        $log=opt('log');
        array_unshift($log,[gmdate('Y-m-d H:i:s'),get_current_user_id(),$message,$error,PHP_VERSION,$wpdb->db_version(),get_bloginfo('version')]);
        update_option('sbd_log',array_slice($log,0,100),false);
    } finally { $writing=false; }
}
function problem($e) {
    global $wpdb;
    $msg=$e instanceof Notice ? $e->getMessage() : get_class($e).' in '.basename($e->getFile()).' line '.$e->getLine();
    if ($wpdb->last_error) $msg.=' · Database error '.substr(hash('sha256',$wpdb->last_error),0,10);
    event($msg,true);
    return $msg;
}
function diagnostics() {
    static $started=false;
    if ($started) return;
    $started=true;
    register_shutdown_function(static function(){
        $last=error_get_last();
        if ($last && in_array($last['type'],[E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR,E_USER_ERROR],true)) {
            event('Fatal PHP error '.$last['type'].' in '.basename($last['file']).' line '.$last['line'],true);
        }
    });
    if (opt('debug',0)>time()) {
        $previous=null;
        $previous=set_error_handler(static function($level,$message,$file,$line) use (&$previous){
            static $count=0;
            if ((error_reporting() & $level) && ++$count<=8) {
                $reason=match($level){E_DEPRECATED,E_USER_DEPRECATED=>'Deprecated API',E_WARNING,E_USER_WARNING=>'Warning',default=>'PHP diagnostic '.$level};
                if (preg_match('/(?:Function |Creation of dynamic property |Method )([a-zA-Z0-9_\\\\:$]+)(?:\(\))? is deprecated/',$message,$m)) $reason.=' '.$m[1];
                event($reason.' in '.basename($file).' line '.$line,true);
            }
            return $previous ? $previous($level,$message,$file,$line) : false;
        });
    }
}
function lock_call($callback) {
    global $wpdb;
    $key='sbd_'.md5(DB_NAME.$wpdb->prefix);
    check((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$key))===1,'Another deployment is running or database locking is unavailable.');
    try { return $callback(); }
    finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$key)); }
}
function pair() {
    check(function_exists('sodium_crypto_sign_seed_keypair'),'Enable the PHP sodium extension for signed transfers.');
    if (!opt('seed','')) add_option('sbd_seed',bin2hex(random_bytes(32)),'',false);
    return sodium_crypto_sign_seed_keypair(hash_hmac('sha256',site().'|'.opt('seed',''),wp_salt('auth'),true));
}
function identity() { return bin2hex(sodium_crypto_sign_publickey(pair())); }
function target() {
    $url=opt('target','');
    check(str_starts_with($url,'https://') && wp_http_validate_url($url) && $url!==site(),'Save a different public HTTPS destination in Connections.');
    return $url;
}

// Only relative filenames, version strings and fingerprints cross the pairing.
function code_files() {
    $roots=['mu-plugins'=>WPMU_PLUGIN_DIR,'themes/'.get_stylesheet()=>get_stylesheet_directory()];
    $paths=[];
    foreach ($roots as $key=>$dir) {
        $names=$dir===WPMU_PLUGIN_DIR ? (glob($dir.'/*.php')?:[]) : [$dir.'/style.css',$dir.'/functions.php'];
        foreach ($names as $path) if(is_file($path))$paths[$key.'/'.basename($path)]=$path;
    }
    $files=[];
    foreach(apply_filters('sitebridge_code_files',$paths) as $key=>$path){
        check(is_file($path) && is_readable($path) && filesize($path)<=10485760,'Cannot fingerprint a configured code file.');
        $bytes=file_get_contents($path);
        check($bytes!==false,'Code scan failed.');
        $files[$key]=hash('sha256',str_replace("\r\n","\n",$bytes));
    }
    ksort($files);
    return $files;
}
function schema_map(){
    global $wpdb;
    $tables=[];
    $like=$wpdb->esc_like($wpdb->prefix).'%';
    foreach([
        'columns'=>'SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE %s ORDER BY TABLE_NAME,ORDINAL_POSITION',
        'indexes'=>'SELECT TABLE_NAME,INDEX_NAME,NON_UNIQUE,COLUMN_NAME,SUB_PART,INDEX_TYPE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE %s ORDER BY TABLE_NAME,INDEX_NAME,SEQ_IN_INDEX'
    ] as $kind=>$sql){
        $rows=$wpdb->get_results($wpdb->prepare($sql,$like),ARRAY_N);
        check($rows && !$wpdb->last_error,'Cannot read MySQL table metadata. Check database access.');
        foreach($rows as $row){
            $name=substr(array_shift($row),strlen($wpdb->prefix));
            if($kind==='columns')$row[1]=preg_replace('/^(tinyint|smallint|mediumint|int|bigint)\(\d+\)/i','$1',$row[1]);
            $tables[$name][$kind][]=$row;
        }
    }
    return array_map(__NAMESPACE__.'\\digest',$tables);
}
function inventory(){
    global $wpdb,$wp_db_version;
    require_once ABSPATH.'wp-admin/includes/plugin.php';
    $plugins=$issues=$settings=[];
    $db=['WordPress'=>(string)get_option('db_version')];
    if($db['WordPress']!==(string)$wp_db_version)$issues[]='Finish the WordPress database upgrade.';
    foreach(get_plugins() as $file=>$p){
        $active=is_plugin_active($file);
        $plugins[$file]=$p['Version'].($active?' · active':' · inactive');
        if(!$active)continue;
        foreach(['RequiresPHP'=>PHP_VERSION,'RequiresWP'=>get_bloginfo('version')] as $field=>$version){
            if(!empty($p[$field]) && version_compare($version,$p[$field],'<'))$issues[]=$file.' needs '.$field.' '.$p[$field].' or newer.';
        }
        $option=['woocommerce/woocommerce.php'=>'woocommerce_db_version','elementor/elementor.php'=>'elementor_version','elementor-pro/elementor-pro.php'=>'elementor_pro_version'][$file]??null;
        if($option){
            $db[$option]=(string)get_option($option);
            if(!$db[$option] || ($option==='woocommerce_db_version'
                ? (!is_callable(['WC_Install','needs_db_update']) || \WC_Install::needs_db_update())
                : version_compare($db[$option],$p['Version'],'!=')))$issues[]='Check the native updater for '.$file.'.';
        }
    }
    ksort($plugins);ksort($db);
    foreach(['permalink_structure','show_on_front','posts_per_page','timezone_string','date_format','time_format','blog_public',
        'woocommerce_currency','woocommerce_price_num_decimals','woocommerce_calc_taxes','woocommerce_prices_include_tax',
        'woocommerce_weight_unit','woocommerce_dimension_unit','elementor_css_print_method','elementor_disable_color_schemes',
        'elementor_disable_typography_schemes','elementor_experiment-container','elementor_experiment-e_nested_elements'] as $name)
        $settings[$name]=digest(get_option($name,null));
    $theme=wp_get_theme();
    $core=['SiteBridge'=>VER,'WordPress'=>get_bloginfo('version'),'Theme'=>get_stylesheet().' '.$theme->get('Version'),
        'Parent theme'=>get_template().' '.wp_get_theme(get_template())->get('Version')];
    $runtime=['PHP'=>PHP_VERSION,'Database server'=>$wpdb->db_version()];
    return compact('core','plugins','runtime','db','issues','settings')+['code'=>code_files(),'schema'=>schema_map()];
}
function differences($a,$b,$group){
    $out=[];
    foreach(array_unique(array_merge(array_keys($a[$group]),array_keys($b[$group]))) as $key)
        if(($a[$group][$key]??null)!==($b[$group][$key]??null))$out[$key]=[$a[$group][$key]??'Missing',$b[$group][$key]??'Missing'];
    return $out;
}
function plan($a,$b){
    check(isset($a['core']['SiteBridge'],$b['core']['SiteBridge']),'Upgrade SiteBridge on both sites and preview again.');
    $blocks=$review=[];
    foreach(['code','core','plugins','runtime','db','schema','settings'] as $group)$diff[$group]=differences($a,$b,$group);
    if($diff['code'])$blocks[]='Push custom code through Git first. Wait for the deployment health check and scan again.';
    if($diff['core'])$blocks[]='Match the WordPress, SiteBridge and theme versions before transferring content.';
    foreach($diff['plugins'] as $name=>[$left,$right]){
        if(in_array($name,apply_filters('sitebridge_environment_plugins',[],$name,$left,$right),true) ||
            (!str_ends_with($left,' · active') && !str_ends_with($right,' · active')))$review[]='Review environment or inactive plugin '.$name.'.';
        else $blocks[]='Match versions and activation for '.$name.'. Use the plugin push below when available.';
    }
    foreach(['Source'=>$a,'Destination'=>$b] as $label=>$site)foreach($site['issues'] as $issue)$blocks[]=$label.' · '.$issue;
    if($diff['db'])$blocks[]='After plugin deployment, scan again. Complete any remaining native database upgrades before sending content.';
    if($diff['schema'])$review[]='Check the listed table structures with the plugin owner before approval. Run required migrations on the destination.';
    if($diff['settings'])$review[]='Review the listed settings in WordPress. Keep intentional environment differences.';
    if($diff['runtime'])$review[]='Runtime versions differ. Verify compatibility on the destination.';
    return compact('blocks','review','diff');
}
function preflight($source,$destination){
    $plan=plan($source,$destination);
    check(!$plan['blocks'],$plan['blocks'][0]??'Deployment blocked.');
    return $plan;
}
function pending_plan($d){
    $here=inventory();
    check(isset($d['sourceScan'],$d['destinationScan']) && $d['destinationScan']===digest($here),'The destination environment changed. Discard and preview again.');
    return preflight($d['sourceScan'],$here);
}
function probe($url){
    check(str_starts_with($url,site().'/'),'Health check requires a same-site URL.');
    $response=wp_safe_remote_get(add_query_arg('sbd_check',bin2hex(random_bytes(12)),$url),[
        'timeout'=>15,'redirection'=>0,'limit_response_size'=>4194304,'headers'=>['Cache-Control'=>'no-cache']]);
    // WooCommerce redirects visitors with an empty basket to the cart.
    if(function_exists('wc_get_checkout_url') && $url===wc_get_checkout_url() &&
        wp_remote_retrieve_response_code($response)===302 && wc_get_cart_url()!==$url &&
        wp_remote_retrieve_header($response,'location')===wc_get_cart_url()){
        probe(wc_get_cart_url());
        return;
    }
    $html=wp_remote_retrieve_body($response);
    check(!is_wp_error($response) && wp_remote_retrieve_response_code($response)===200 &&
        stripos($html,'</body>')!==false && stripos($html,'wp-die-message')===false,
        'Public page check failed. Check HTTPS, redirects, server logs and loopback access.');
}
function health_pages($entries){
    $urls=[site().'/'];
    foreach(array_keys($entries) as $id)if(get_post_type($id)!=='elementor_library' && get_post_status($id)==='publish' && is_post_type_viewable(get_post_type($id))){
        $url=get_permalink($id);
        if($url && !in_array($url,$urls,true))$urls[]=$url;
        if(count($urls)>=3)break;
    }
    foreach($urls as $url)probe($url);
}

function report_plan($p){
    foreach(['blocks'=>'error','review'=>'warning'] as $key=>$style)if($p[$key]){
        echo '<div class="notice inline notice-'.$style.'"><p><strong>'.($key==='blocks'?'Content transfer blocked':'Review before approval').'</strong></p>';
        foreach($p[$key] as $message)echo '<p>'.esc_html($message).'</p>';
        echo '</div>';
    }
    foreach(['code'=>'Custom code','core'=>'WordPress and themes','plugins'=>'Plugins','db'=>'Database versions','schema'=>'Table structures','settings'=>'Settings','runtime'=>'Runtime'] as $key=>$label){
        $rows=$p['diff'][$key];
        if(!$rows)continue;
        echo '<details open><summary><b>'.esc_html($label).' ('.count($rows).')</b></summary><table class="widefat striped"><thead><tr><th>Item</th><th>Source</th><th>Destination</th></tr></thead><tbody>';
        foreach($rows as $name=>[$left,$right]){
            echo '<tr><td>'.esc_html($name).'</td>';
            foreach([$left,$right] as $value){
                if($value!=='Missing' && in_array($key,['schema','settings','code'],true))$value='Fingerprint '.substr($value,0,10);
                echo '<td>'.esc_html($value).'</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></details>';
    }
}

function plugin_tree($file,$source=false){
    require_once ABSPATH.'wp-admin/includes/plugin.php';
    check(preg_match('~^[a-zA-Z0-9_-]+/[a-zA-Z0-9_.-]+\.php$~D',$file) && isset(get_plugins()[$file]) && is_plugin_active($file),'Choose an installed active directory plugin.');
    $root=WP_PLUGIN_DIR.'/'.dirname($file);
    check(is_dir($root) && !is_link($root),'Linked plugin folders require manual deployment.');
    $paths=[];$total=0;
    $iter=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::SELF_FIRST);
    foreach($iter as $f){
        check(!$f->isLink(),'Linked plugin files require manual review.');
        if(!$f->isFile())continue;
        $name=str_replace('\\','/',substr($f->getPathname(),strlen($root)+1));
        // Elementor Pro ships a hidden development-only Webpack configuration.
        if($source && $file==='elementor-pro/elementor-pro.php' && $name==='modules/notes/.grunt-config/webpack.config.js')continue;
        check(count($paths)<30000 && ($total+=$f->getSize())<=268435456,'Plugin exceeds 256 MiB or 30,000 files.');
        if($source)check(strlen($name)<500 && preg_match('~^(?!\.)(?!.*\/\.)[a-zA-Z0-9_@+., /-]+$~D',$name) &&
            !preg_match('~(?:^|/)(?:wp-config\.php|[^/]*\.(?:key|pem|log|sql|bak|zip|gz|ini))$~i',$name),'Review unsupported or private plugin files before deployment.');
        $paths[$name]=hash_file('sha256',$f->getPathname());
        check($paths[$name]!==false,'Cannot read a plugin file.');
    }
    ksort($paths,SORT_STRING);
    return digest($paths);
}
function runner(){
    $config=apply_filters('sitebridge_runner',[]);
    if(!$config || ($config['target']??'')!==opt('target','') || !in_array($config['stage']??'', ['staging','production'],true))return [];
    $dir=realpath($config['directory']??'');
    if(!$dir || !is_dir($dir) || str_starts_with(strtolower(wp_normalize_path($dir)).'/',strtolower(wp_normalize_path(ABSPATH))))return [];
    $config['directory']=$dir;
    return $config;
}
function helper_state($cfg,$name){
    $path=$cfg['directory'].'/'.$name.'.json';
    return is_file($path) && filesize($path)<8192 ? (json_decode(file_get_contents($path),true)?:[]) : [];
}
function busy($config){
    $dir=$config['directory'];
    return file_exists($dir.'/request.job') || file_exists($dir.'/running.job');
}
function online($config){
    $beat=helper_state($config,'heartbeat');
    return ($beat['target']??null)===$config['target'] && abs(time()-($beat['time']??0))<180;
}
function upgrades($p){
    $updates=[];
    foreach($p['diff']['plugins'] as $file=>[$a,$b]){
        if(!preg_match('~^[a-zA-Z0-9_-]+/[a-zA-Z0-9_.-]+\.php$~D',$file) ||
            !str_ends_with($a,' · active') || !str_ends_with($b,' · active'))continue;
        $new=explode(' · ',$a)[0];$old=explode(' · ',$b)[0];
        if(version_compare($new,$old,'>'))$updates[$file]=compact('old','new');
    }
    return $updates;
}
function queue_job($input){
    $cfg=runner();
    check(admin_ok() && current_user_can('update_plugins') && current_user_can('install_plugins') && !is_multisite() && !empty($input['confirm']),'An administrator must approve this deployment.');
    check($cfg && !busy($cfg) && online($cfg),'Check the deployment helper and previous request.');
    $dest=target();
    $scan=send('scan',[]);
    $local=inventory();$remote=$scan['inventory'];
    check(!$scan['pending'] && !$scan['recovery'] && !opt('recovery') && (opt('pending')['expires']??0)<time(),'Resolve pending reviews or recovery first.');
    check(hash_equals(digest([$local,$remote,$dest]),$input['ticket']??''),'The comparison changed. Review the latest scan.');
    $p=plan($local,$remote);
    $job=['kind'=>$input['do']==='push_git'?'git':'plugin','to'=>$dest,'time'=>time(),'id'=>bin2hex(random_bytes(16))];
    if($job['kind']==='git'){
        check($p['diff']['code'],'No custom code changes.');
        check(!array_diff_key($remote['code'],$local['code']),'File removal requires manual review.');
        $job['code']=$local['code'];
    }else{
        check(!$p['diff']['code'] && !$p['diff']['core'] && !$local['issues'] && !$remote['issues'],'Deploy code first and resolve native update warnings.');
        $file=$input['plugin']??'';
        $versions=upgrades($p)[$file]??null;
        check($versions && $file!=='sitebridge-deployment-manager/sitebridge.php','Only active matching plugins can be upgraded. Update SiteBridge separately.');
        $remoteTree=send('fingerprint',['file'=>$file]);
        check($remoteTree['version']===$versions['old'],'Destination changed.');
        $job+=$versions+['file'=>$file,'tree'=>plugin_tree($file,true),'expected'=>$remoteTree['tree']];
    }
    $raw=json($job);
    $request=bin2hex(sodium_crypto_sign_detached($raw,sodium_crypto_sign_secretkey(pair())))."\n".$raw;
    $file=$cfg['directory'].'/request.job';
    $tmp=$file.'.'.$job['id'];
    check(strlen($raw)<131072 && file_put_contents($tmp,$request,LOCK_EX)===strlen($request) && rename($tmp,$file),'Could not save the approved request.');
    $message='Queued '.($job['file']??'custom code').' for '.$dest.'. Check Overview for the result.';
    event($message);
    return $message;
}
function pipeline($local,$remote,$p,$paused,$counts){
    $cfg=runner();
    $stage=$cfg?ucfirst($cfg['stage']):'Destination';
    $git=$p['diff']['code'];$updates=upgrades($p);
    $ticket=digest([$local,$remote,target()]);
    $busy=$cfg && busy($cfg);
    $ready=$cfg && online($cfg) && !$busy && !$paused && current_user_can('install_plugins') && current_user_can('update_plugins');
    box('Push to '.$stage);
    if($cfg){
        $result=helper_state($cfg,'result');
        if($result)echo '<p><b>'.esc_html(gmdate('Y-m-d H:i',$result['time']).' UTC · '.$result['status']).'</b> '.esc_html($result['message']).'</p>';
        if($busy)echo '<p>Deployment queued or running. Scan again in a minute.</p>';
        elseif(!online($cfg))echo '<p>The deployment helper is offline. Sign in on the configured computer and scan again.</p>';
        if(!empty($cfg['actions']))echo '<a href="'.esc_url($cfg['actions']).'" target="_blank" rel="noopener">View GitHub Actions</a>';
    }else echo '<p>Connect the private deployment helper for Git and plugin updates. Content approvals are available through the paired Inbox.</p>';
    if($paused)echo '<p>Resolve pending approvals or recovery first.</p>';
    echo '<hr><h3>1 · Custom code via Git</h3>';
    if(!$git)echo '<p>Scanned files match.</p>';
    else{
        echo '<p>'.esc_html(implode(', ',array_keys($git))).'</p>';
        if($ready){
            form('push_git','overview',$ticket);
            echo '<p><label><input name="confirm" type="checkbox" value="1" required> I reviewed these files and approve committing and pushing them to '.esc_html(target()).'.</label></p>';
            submit('Push code to '.$stage);
        }
    }
    echo '<hr><h3>2 · Plugin updates</h3>';
    if(!$updates)echo '<p>No active plugin upgrades ready.</p>';
    foreach($updates as $file=>$versions){
        echo '<p><strong>'.esc_html($file).'</strong> · '.esc_html($versions['old'].' → '.$versions['new']).'</p>';
        if($ready && !$git && !$p['diff']['core'] && !$local['issues'] && !$remote['issues']){
            form('push_plugin','overview',$ticket);
            echo '<input type="hidden" name="plugin" value="'.esc_attr($file).'"><label><input type="checkbox" name="confirm" value="1" required> I approve deploying this trusted installed plugin directory to '.esc_html(target()).'. The server backs up plugins and the database before installation.</label><br>';
            submit('Push '.dirname($file).' to '.$stage);
        }
    }
    echo '<hr><h3>3 · Database content</h3><p>'.(int)$counts['changes'].' changes · '.(int)$counts['waiting'].' awaiting approval</p>';
    if($p['blocks'] || $paused || $busy)echo '<p>Content is paused until the earlier steps are resolved.</p>';
    elseif($counts['changes'])echo '<a class="button button-primary" href="'.esc_url(admin_url_for('changes')).'">Choose changes for '.esc_html($stage).'</a>';
    echo '<p>Preview and send selected records. Approve them in the destination Inbox. To undo an applied batch, use History on that site.</p></section>';
}

function overview($target,$pending,$counts,$warning){
    if(opt('recovery')){
        box('Resolve the interrupted release first','Open History and Diagnostics on this site. Further incoming changes are paused.');
        echo '</section>';
    }
    if($pending){
        box('Incoming release','Check the source and every proposed change before approval.');
        echo '<a class="button button-primary" href="'.esc_url(admin_url_for('inbox')).'">Review Inbox</a></section>';
    }
    if(!$target){
        box('Receiving site','Review incoming releases in Inbox. Use History to reverse the last approved content deployment.');
        echo '<a class="button" href="'.esc_url(admin_url_for('history')).'">Restore content</a></section>';
        box('Push to Production · Disconnected','Connect a verified production destination in Connections and configure its separate deployment helper before promotion.');
        echo '</section>';return;
    }
    try {
        $here=inventory();
        $reply=send('scan',[]);
        $there=$reply['inventory'];
        $p=plan($here,$there);
        if($reply['recovery'])array_unshift($p['blocks'],'Resolve the interrupted release in destination History.');
        if($reply['pending'])$p['blocks'][]='Review or discard the queued release in the destination Inbox.';
        if($warning)$p['blocks'][]=$warning;
        box('Next step',$p['blocks'][0]??($p['review']?'Review the differences below before sending content.':($counts['changes']?'Open Changes and preview a batch.':'No supported content changes detected.')));
        echo '<p><b>'.(int)$counts['changes'].' content changes · '.(int)$counts['waiting'].' awaiting approval</b></p>';
        echo '<a class="button" href="'.esc_url(admin_url_for('overview')).'">Scan again</a> <a class="button" href="'.esc_url(admin_url_for('changes')).'">View changes</a></section>';
        pipeline($here,$there,$p,$reply['recovery'] || $reply['pending'] || opt('recovery') || ($pending['expires']??0)>=time(),$counts);
        echo '<details><summary>Deployment order and recovery</summary>';
        box('Deployment order');
        echo '<ol><li>Back up destination files and database. Confirm you can restore them outside WordPress.</li>
        <li>Deploy custom code through Git and wait for the health check. Match required core, theme and plugin versions using their installers.</li>
        <li>Complete native database upgrades. Review schema and settings differences, then scan again.</li>
        <li>Preview selected content, send it and approve it in the destination Inbox.</li>
        <li>Verify storefront, checkout and edited pages. Use History to restore the last content release if needed.</li></ol></section>';
        echo '</details>';
        box('Environment comparison',count($here['code']).' code files · '.count($here['plugins']).' installed plugins · '.count($here['schema']).' tables · '.count($here['settings']).' settings on the source');
        report_plan($p);
        if(!array_filter($p['diff']) && !$p['blocks'])echo '<p>All scanned components match.</p>';
        echo '<p>File fingerprints compare deployed bytes with local files. Check Git for commit and push status. Table checks cover columns and indexes. Settings and schema comparisons are read-only.</p></section>';
        box('Installed plugins');
        echo '<table class="widefat striped"><thead><tr><th>Plugin</th><th>Source</th><th>Destination</th></tr></thead><tbody>';
        foreach($here['plugins']+$there['plugins'] as $file=>$unused)echo '<tr><td>'.esc_html($file).'</td><td>'.esc_html($here['plugins'][$file]??'Missing').'</td><td>'.esc_html($there['plugins'][$file]??'Missing').'</td></tr>';
        echo '</tbody></table></section>';
    }catch(\Throwable $e){
        box('Scan incomplete','Check the connection and install the same SiteBridge version on both sites. '.problem($e));
        echo '</section>';
    }
}

function safe_recovery($backup){
    $entries=[];
    foreach($backup['entries'] as $id=>$entry){
        clean_post_cache($id);
        if($entry['before']===null && get_post_status($id)==='trash')continue;
        $current=record($id);
        if($entry['before']===$current)continue;
        check(!wp_check_post_lock($id),'An editor holds a lock. Wait before recovery.');
        if(isset($entry['after'])){
            check($entry['after']===digest($current),'New edits detected. Manual recovery required.');
        }else{
            // A fatal error can interrupt the write between individual metadata fields.
            $start=$entry['start']??$entry['before'];
            $wanted=$entry['wanted']??null;
            check($start && $wanted,'Incomplete snapshot. Restore from your external backup.');
            foreach(['type','slug','title','content','excerpt'] as $key)
                check(in_array($current[$key],[$start[$key],$wanted[$key]],true),'New text detected. Manual recovery required.');
            foreach(META as $key)
                check(in_array($current['meta'][$key]??null,[$start['meta'][$key]??null,$wanted['meta'][$key]??null],true),'New metadata detected. Manual recovery required.');
        }
        $entries[$id]=$entry;
    }
    restore(['entries'=>$entries],true);
}
function envelope($action,$data) {
    $url=target();
    if(!in_array($action,['scan','status','fingerprint'],true))$data['sourceScan']=inventory();
    if ($action==='preview') {
        foreach($data['package']['rows'] as &$item) {
            $item['content']=$item['excerpt']=$item['title']='';
            $item['meta']=array_intersect_key($item['meta'],['_elementor_template_type'=>1]);
        }
        unset($item,$data['package']['uploads']);
    } elseif (!in_array($action,['scan','status','fingerprint'],true)) {
        // Keep internal development addresses out of portable content.
        $origin=site();
        $uploads=$data['package']['uploads'];
        $rows=json($data['package']['rows']);
        foreach([$uploads=>'{{sitebridge_uploads}}',$origin=>'{{sitebridge_home}}'] as $src=>$token) {
            check($src!=='' && !str_contains($rows,$token),'Invalid or reserved source URL.');
            $rows=str_replace([$src,str_replace('/','\\\\/',$src)],$token,$rows);
        }
        $data['package']['rows']=json_decode($rows,true,512,JSON_THROW_ON_ERROR);
        $data['package']['uploads']='{{sitebridge_uploads}}';
    }
    $body=json(['version'=>1,'from'=>hash('sha256',site()),'to'=>$url,'time'=>time(),'nonce'=>bin2hex(random_bytes(16)),'action'=>$action,'data'=>$data]);
    check(strlen($body)<=MAX_BODY,'Release too large. Select fewer items or pre-stage large media.');
    $sig=bin2hex(sodium_crypto_sign_detached($body,sodium_crypto_sign_secretkey(pair())));
    return [$body,$sig];
}
function send($action,$data) {
    $url=target();
    [$body,$sig]=envelope($action,$data);
    $result=wp_safe_remote_post($url.'/?rest_route=/sitebridge/v1/inbox',[
        'headers'=>['Content-Type'=>'application/json','X-SiteBridge'=>$sig],
        'body'=>$body,'sslverify'=>true,'redirection'=>0,'timeout'=>60,'limit_response_size'=>131072
    ]);
    check(!is_wp_error($result),'Connection failed. Check HTTPS, DNS, certificate and server timeout.');
    $code=wp_remote_retrieve_response_code($result);
    $value=json_decode(wp_remote_retrieve_body($result),true);
    if ($code!==200 || !isset($value['ok'])) {
        $reason=match($code){409=>'Open Overview and re-scan. Check destination Diagnostics for conflicts or pending updates.',401,403=>'Check trusted source, public key and server clocks.',413=>'Reduce media size or check the server request limit.',404=>'Check the destination URL and plugin activation.',default=>'Check destination diagnostics and pending changes.'};
        throw new Notice("Destination returned HTTP $code. $reason");
    }
    if($action==='preview')$value['state']['environment']=$value['environment'];
    return $value;
}
function authorized($req) {
    $trusted=opt('trust');
    $sig=$req->get_header('x-sitebridge')??'';
    $body=$req->get_body();
    if (!is_ssl() || !function_exists('sodium_crypto_sign_verify_detached') || empty($trusted['key']) ||
        ($trusted['host']??'')!==site() || strlen($body)>MAX_BODY || !preg_match('/^[a-f0-9]{128}$/D',$sig)) return false;
    return sodium_crypto_sign_verify_detached(hex2bin($sig),$body,hex2bin($trusted['key']));
}
add_action('rest_api_init',static function(){
    register_rest_route('sitebridge/v1','/inbox',['methods'=>'POST','permission_callback'=>__NAMESPACE__.'\\authorized','callback'=>__NAMESPACE__.'\\receive']);
});


// Compare only the fields this manager deploys, independently of WordPress revision dates.
function comparison_fields($row,$portable=false) {
    $parts=[
        'Title'=>$row['title'],'Content'=>$row['content'],'Excerpt'=>$row['excerpt'],
        'Elementor layout'=>$row['meta']['_elementor_data']??'',
        'Page settings'=>$row['meta']['_elementor_page_settings']??[],
        'Featured image'=>$row['meta']['_thumbnail_id']??'',
        'Template'=>array_diff_key($row['meta'],array_flip(['_elementor_data','_elementor_page_settings','_thumbnail_id']))
    ];
    if ($parts['Elementor layout']!=='') {
        $decoded=json_decode($parts['Elementor layout']);
        if (json_last_error()===JSON_ERROR_NONE) $parts['Elementor layout']=$decoded;
    }
    $out=[];
    foreach($parts as $name=>$value){
        $raw=json($value);
        if (!$portable) $raw=str_replace([wp_get_upload_dir()['baseurl'],site()],['{{sitebridge_uploads}}','{{sitebridge_home}}'],$raw);
        $out[$name]=hash('sha256',$raw);
    }
    return $out;
}
function remember_unapplied($release) {
    if (!$release)return;
    $unapplied=opt('unapplied');
    foreach ($release['package']['rows'] as $row) {
        $unapplied[ref($row)]=digest(comparison_fields($row,$release['package']['uploads']==='{{sitebridge_uploads}}'));
    }
    save('unapplied',array_slice($unapplied,-500,null,true));
}
function comparison_status($queries) {
    check(is_array($queries) && count($queries)<=80,'Invalid comparison size.');
    $pending=opt('pending');
    $waiting=[];
    if($pending && $pending['expires']>=time() && $pending['source']===(opt('trust')['from']??'')){
        foreach($pending['package']['rows'] as $row)
            $waiting[ref($row)]=comparison_fields($row,$pending['package']['uploads']==='{{sitebridge_uploads}}');
    }
    $unapplied=opt('unapplied');
    if ($pending && $pending['expires']<time()){
        foreach ($pending['package']['rows'] as $row)
            $unapplied[ref($row)]=digest(comparison_fields($row,$pending['package']['uploads']==='{{sitebridge_uploads}}'));
    }
    $out=[];
    foreach($queries as $q){
        check(is_array($q['fields']??null) && count($q['fields'])===7,'Invalid comparison fields.');
        try {
            $id=locate($q);
            $key=ref($q);
            $current=$id?comparison_fields(record($id)):[];
            $changed=array_keys(array_diff_assoc($q['fields'],$current));
            $samePending=isset($waiting[$key]) && $waiting[$key]===$q['fields'];
            $state=$samePending?'waiting':(isset($waiting[$key])?'newer':(!$id?'new':($changed?'different':'same')));
            if($state==='different' && ($unapplied[$key]??'')===digest($q['fields']))$state='unapplied';
            $out[]=['state'=>$state,'fields'=>$changed];
        } catch (Notice $e) {
            $out[]=['state'=>'blocked','fields'=>[]];
        }
    }
    return ['ok'=>true,'statuses'=>$out];
}
function change_list($target) {
    $sent=opt('tracking')[$target]??[];
    $queries=$rows=[];
    foreach(get_posts(['post_type'=>TYPES,'post_status'=>['draft','publish'],'numberposts'=>-1,'orderby'=>'modified','has_password'=>false]) as $p){
        $id=$p->ID;
        if(!$p->post_name || !current_user_can('edit_post',$id) || get_post_meta($id,'_elementor_template_type',true)==='kit')continue;
        $row=record($id);
        $queries[$id]=['slug'=>$row['slug'],'type'=>$row['type'],'fields'=>comparison_fields($row)];
        $rows[$id]=['title'=>$p->post_title?:$p->post_name,'type'=>$p->post_type,'date'=>get_post_modified_time('Y-m-d H:i',false,$id),
            'local'=>!isset($sent[$id])?'New':(digest($row)===$sent[$id]?'Unchanged':'Modified')];
    }
    $remote=[];
    $warning='';
    try {
        foreach(array_chunk($queries,80,true) as $group){
            $reply=send('status',['items'=>array_values($group)]);
            check(isset($reply['statuses']) && count($reply['statuses'])===count($group),'Destination comparison unavailable.');
            $remote+=array_combine(array_keys($group),$reply['statuses']);
        }
    } catch(\Throwable $e) {
        $warning='Destination check unavailable. Showing local changes since the last submission. Approval status is unknown. '.($e instanceof Notice?$e->getMessage():'Check the connection.');
    }
    $counts=['changes'=>0,'send'=>count($rows),'waiting'=>0];
    foreach($rows as $id=>&$info) {
        $status=$remote[$id]['state']??'offline';
        $info['state']=match($status) {
            'same'=>'In sync','new'=>'New','unapplied'=>'Not applied','waiting'=>'Awaiting approval','newer'=>'Changed since submission',
            'blocked'=>'Check permalink or template',
            'different'=>$info['local']==='Unchanged'?'Destination differs':'Modified',
            default=>$info['local']==='Unchanged'?'Last sent':$info['local']
        };
        $info['reason']=in_array($status,['different','newer','unapplied'],true)?implode(', ',$remote[$id]['fields']):'';
        $info['group']=match($status){
            'same'=>'send','waiting'=>'waiting',
            'offline','blocked','different'=>$info['local']==='Unchanged'?'send':'changes',
            default=>'changes'
        };
        if($info['group']!=='send')++$counts[$info['group']];
    }
    unset($info);
    return [$rows,$counts,$warning];
}

function record($id) {
    $p=get_post($id);
    check($id && $p && in_array($p->post_type,TYPES,true) && in_array($p->post_status,['publish','draft','private'],true)
        && !$p->post_password,'Unsupported, deleted or password-protected content.');
    $meta=[];
    foreach (META as $key) if (metadata_exists('post',$id,$key)) $meta[$key]=get_post_meta($id,$key,true);
    return ['type'=>$p->post_type,'slug'=>$p->post_name,'title'=>$p->post_title,'content'=>$p->post_content,
        'excerpt'=>$p->post_excerpt,'meta'=>$meta];
}
function ref($row) { return $row['type'].'/'.$row['slug']; }
function locate($row) {
    global $wpdb;
    check(is_array($row) && in_array($row['type']??'',TYPES,true) && is_string($row['slug']??null) &&
        $row['slug']!=='' && sanitize_title($row['slug'])===$row['slug'],'Save a valid unique permalink first.');
    $ids=$wpdb->get_col($wpdb->prepare("SELECT ID FROM $wpdb->posts WHERE post_type=%s AND post_name=%s AND post_status NOT IN ('trash','auto-draft') LIMIT 2",$row['type'],$row['slug']));
    check(count($ids)<2,'Ambiguous slug. Give the item a unique permalink before deployment.');
    $id=(int)($ids[0]??0);
    if (!$id) check(in_array($row['type'],['post','page'],true),'Create the matching product or Elementor template on the destination first.');
    return $id;
}
function shape($row) {
    foreach(['title','content','excerpt'] as $k) check(is_string($row[$k]??null),'Invalid content format.');
    check(is_array($row['meta']??null) && !array_diff(array_keys($row['meta']),META),'Unsupported metadata.');
    foreach($row['meta'] as $key=>$value) {
        check(is_scalar($value)||is_array($value),'Unsupported metadata value.');
        if ($key==='_elementor_data' && $value!=='') check(is_string($value)&&is_array(json_decode($value,true,512,JSON_THROW_ON_ERROR)),'Invalid Elementor JSON.');
    }
}
function asset($url,$id=0) {
    $dir=wp_get_upload_dir();
    $base=trailingslashit($dir['baseurl']);
    if (!is_string($url)||!str_starts_with($url,$base)) return null;
    $rel=rawurldecode(explode('?',substr($url,strlen($base)))[0]);
    if (!preg_match('~^[0-9]{4}/[0-9]{2}/[^/\\\\]+$~uD',$rel)) return null;
    $path=realpath($dir['basedir'].'/'.$rel);
    check($path && is_file($path) && str_starts_with(wp_normalize_path($path),trailingslashit(wp_normalize_path(realpath($dir['basedir'])))),'A selected upload is missing or outside the uploads directory.');
    return ['name'=>$rel,'id'=>(int)$id,'hash'=>hash_file('sha256',$path),'size'=>filesize($path)];
}
function static_settings($data) {
    if(!is_array($data))return $data;
    foreach((array)($data['__dynamic__']??[]) as $key=>$tag) {
        if(isset($data[$key]['url']) && is_string($data[$key]['url']) && str_contains((string)$tag,'acf-'))unset($data[$key]);
    }
    return array_map(__NAMESPACE__.'\\static_settings',$data);
}
function discover($data,&$media) {
    if (!is_array($data)) return;
    if (!empty($data['url']) && is_string($data['url'])) {
        $a=asset($data['url'],is_numeric($data['id']??null)?$data['id']:0);
        if ($a) $media[$a['name']]=$a;
    }
    foreach($data as $v) if (is_array($v)) discover($v,$media);
}
function build($ids) {
    check(count($ids)>0 && count($ids)<=MAX_ITEMS,'Choose between one and twenty items.');
    $rows=$media=[];
    foreach($ids as $id){
        check($id>0 && current_user_can('edit_post',$id),'Cannot export this item.');
        $r=record($id);
        shape($r);
        check(locate($r)===$id,'Source permalink mismatch.');
        $rows[]=$r;
        $scan=$r;
        $scan['meta']['_elementor_data']=static_settings(json_decode($r['meta']['_elementor_data']??'',true));
        discover($scan['meta']['_elementor_data'],$media);
        discover($r['meta']['_elementor_page_settings']??[],$media);
        if ($thumb=(int)($r['meta']['_thumbnail_id']??0)){
            $a=asset(wp_get_attachment_url($thumb),$thumb);
            check($a,'Featured image must use local year/month uploads.');
            $media[$a['name']]=$a;
        }
        $text=str_replace('\/','/',json($scan));
        preg_match_all('~'.preg_quote(trailingslashit(wp_get_upload_dir()['baseurl']),'~').'[0-9]{4}/[0-9]{2}/[a-zA-Z0-9_%+.-]+\.(?:png|jpe?g|webp|gif|mp4|avif|svg)\b~i',$text,$matches);
        foreach(array_unique($matches[0]) as $url){
            $a=asset($url,attachment_url_to_postid($url));
            if ($a && empty($media[$a['name']]['id'])) $media[$a['name']]=$a;
        }
    }
    return ['rows'=>$rows,'media'=>array_values($media),'uploads'=>wp_get_upload_dir()['baseurl']];
}
function media_path($a) {
    check(is_string($a['name']??null) && preg_match('~^[0-9]{4}/(?:0[1-9]|1[0-2])/[a-zA-Z0-9_+-][a-zA-Z0-9_.+-]*\.(?:jpe?g|png|webp|gif|avif|mp4|svg)$~iD',$a['name'])
        && !str_contains($a['name'],'..') && !preg_match('/\.(php\d*|phtml|phar|cgi|html?|js|pl|sh)\./i',$a['name'])
        && is_int($a['id']) && $a['id']>=0 && preg_match('/^[a-f0-9]{64}$/D',$a['hash']),'Invalid media path or fingerprint.');
    return wp_get_upload_dir()['basedir'].'/'.$a['name'];
}
function inspect($pkg) {
    check(is_array($pkg['rows']??null) && count($pkg['rows'])>0 && count($pkg['rows'])<=MAX_ITEMS && is_array($pkg['media']) && count($pkg['media'])<=250,'Invalid selection size.');
    $result=['files'=>[],'items'=>[]];
    foreach($pkg['rows'] as $r) {
        shape($r);
        $id=locate($r);
        $current=$id?record($id):null;
        if ($id && $r['type']==='elementor_library') {
            check(($r['meta']['_elementor_template_type']??'')===($current['meta']['_elementor_template_type']??''),'Template types do not match.');
            check(($r['meta']['_elementor_template_type']??'')!=='kit','Global kits require separate review.');
        }
        $result['items'][]=['id'=>$id,'hash'=>digest($current)];
    }
    foreach($pkg['media'] as $a) {
        $path=media_path($a);
        $exists=is_file($path);
        if ($exists) check(hash_file('sha256',$path)===$a['hash'],'An upload already exists with different bytes. Rename the source upload.');
        else check(strtolower(pathinfo($path,PATHINFO_EXTENSION))!=='svg','New SVG files require separate sanitization and upload.');
        $result['files'][]=$exists;
    }
    return $result;
}
function receive($req) {
    return accept_message($req,false);
}
function accept_message($req,$offline) {
    try {
        diagnostics();
        $msg=json_decode($req->get_body(),true,512,JSON_THROW_ON_ERROR);
        check($msg['version']===1 && $msg['from']===hash('sha256',opt('trust')['from']) && $msg['to']===site() && abs(time()-$msg['time'])<($offline?DAY_IN_SECONDS:180) && preg_match('/^[a-f0-9]{32}$/D',$msg['nonce']),'Rejected expired or misdirected request.');
        return lock_call(static function() use ($msg,$offline){
            $bucket=$offline?'imports':'seen';
            $seen=array_filter(opt($bucket),static fn($t)=>$t>time()-($offline?2*DAY_IN_SECONDS:400));
            check(!isset($seen[$msg['nonce']]) && count($seen)<100,'Duplicate request or rate limit.');
            $seen[$msg['nonce']]=time();
            save($bucket,$seen);
            $data=$msg['data'];
            if (!$offline && $msg['action']==='status')return comparison_status($data['items']??null);
            if(!$offline && $msg['action']==='fingerprint'){
                $file=$data['file']??'';
                $hash=plugin_tree($file);
                return ['ok'=>true,'tree'=>$hash,'version'=>get_plugins()[$file]['Version']];
            }
            if(!$offline && $msg['action']==='scan')return ['ok'=>true,'inventory'=>inventory(),'pending'=>(opt('pending')['expires']??0)>=time(),'recovery'=>(bool)opt('recovery')];
            check(!opt('recovery'),'Resolve recovery in History first.');
            $here=inventory();
            preflight($data['sourceScan']??[],$here);
            $data['destinationScan']=digest($here);
            $environment=digest([$data['sourceScan'],$here]);
            if(!$offline && $msg['action']!=='preview'){
                check(($data['state']['environment']??null)===$environment,'Environment changed since preview.');
                unset($data['state']['environment']);
            }
            $state=inspect($data['package']);
            $total=0;
            foreach($data['package']['media'] as $i=>$asset) {
                if(!isset($asset['bytes'])) continue;
                check(is_string($asset['bytes']),'Invalid file format.');
                if($state['files'][$i]) {
                    unset($data['package']['media'][$i]['bytes']);
                    continue;
                }
                $decoded=base64_decode($asset['bytes'],true);
                check($decoded!==false,'Invalid file encoding.');
                $total+=strlen($decoded);
                unset($decoded);
                check($total<=MAX_MEDIA,'Over 10 MB of new media. Split the transfer.');
            }
            if ($msg['action']==='preview') {global $wpdb;return ['ok'=>true,'state'=>$state,'environment'=>$environment,'runtime'=>[PHP_VERSION,$wpdb->db_version(),get_bloginfo('version')]];}
            if (!$offline && $msg['action']==='validate') {
                check($state===$data['state'],'Destination changed.');
                health_pages(array_fill_keys(array_filter(array_column($state['items'],'id')),true));
                foreach($data['package']['media'] as $i=>$a) if (!$state['files'][$i]) validate_file($a);
                return ['ok'=>true];
            }
            if($offline) $data['state']=$state;
            check($msg['action']===($offline?'file':'submit') && $state===$data['state'],'Destination changed. Preview again.');
            check(!opt('pending') || opt('pending')['expires']<time(),'Review or discard the pending release first.');
            foreach($data['package']['media'] as $i=>$a) if (!$state['files'][$i]) validate_file($a);
            $data['source']=opt('trust')['from'];
            $data['expires']=time()+DAY_IN_SECONDS;
            $data['ticket']=$msg['nonce'];
            remember_unapplied(opt('pending'));
            save('pending',$data);
            event('Received review request for '.count($state['items']).' items.');
            return ['ok'=>true];
        });
    } catch (\Throwable $e) {
        problem($e);
        return new \WP_Error('review_failed','Request rejected. See destination diagnostics.',['status'=>409]);
    }
}

function validate_file($a) {
    $raw=base64_decode($a['bytes']??'',true);
    check($raw!==false && strlen($raw)>0 && strlen($raw)<=MAX_MEDIA && hash('sha256',$raw)===$a['hash'],'Missing or damaged media.');
    $ext=strtolower(pathinfo($a['name'],PATHINFO_EXTENSION));
    $mime=wp_check_filetype($a['name'])['type'];
    if ($ext==='mp4') check($mime==='video/mp4' && substr($raw,4,4)==='ftyp','Invalid video.');
    else {
        $image=@getimagesizefromstring($raw);
        check($image && $image['mime']===$mime && $image[0]*$image[1]<=40000000 && in_array($mime,['image/jpeg','image/png','image/webp','image/gif','image/avif'],true),'Invalid or oversized image.');
    }
    return $raw;
}
function import_media($pkg) {
    global $wpdb;
    $map=[];
    require_once ABSPATH.'wp-admin/includes/image.php';
    foreach($pkg['media'] as $a) {
        $path=media_path($a);
        $id=(int)$wpdb->get_var($wpdb->prepare("SELECT p.ID FROM $wpdb->posts p JOIN $wpdb->postmeta m ON p.ID=m.post_id WHERE p.post_type='attachment' AND m.meta_key='_wp_attached_file' AND m.meta_value=%s LIMIT 1",$a['name']));
        if (!is_file($path)) {
            check(current_user_can('upload_files'),'Upload permission required.');
            $bytes=validate_file($a);
            $base=wp_normalize_path(realpath(wp_get_upload_dir()['basedir']));
            check(!is_link(dirname($path,2)) && !is_link(dirname($path)) && wp_mkdir_p(dirname($path)) && str_starts_with(wp_normalize_path(realpath(dirname($path))),$base.'/'),'Upload directory unavailable.');
            $fp=@fopen($path,'xb');
            check($fp,'Cannot create upload.');
            $written=fwrite($fp,$bytes);
            fclose($fp);
            if ($written!==strlen($bytes)) {unlink($path); throw new Notice('Incomplete file write.');}
            check(chmod($path,0644) && hash_file('sha256',$path)===$a['hash'],'Verify upload permissions and content.');
        }
        if ($a['id'] && !$id) {
            check(current_user_can('upload_files') && !str_ends_with(strtolower($path),'.svg'),'Register this attachment in the media library first.');
            $id=wp_insert_attachment(['post_mime_type'=>wp_check_filetype($path)['type'],'post_title'=>sanitize_text_field(pathinfo($path,PATHINFO_FILENAME)),'post_status'=>'inherit'],$path,0,true);
            check(!is_wp_error($id) && $id,'Could not register uploaded media.');
            wp_update_attachment_metadata($id,wp_generate_attachment_metadata($id,$path));
        }
        if ($a['id']) $map[$a['id']]=(int)$id;
    }
    return $map;
}
function translate($value,$from,$uploads,$map) {
    if (is_array($value)) {
        if (isset($value['url'],$value['id']) && is_numeric($value['id']) && isset($map[$value['id']])) $value['id']=$map[$value['id']];
        foreach ($value as $key=>$item) $value[$key]=translate($item,$from,$uploads,$map);
    } elseif (is_string($value)) {
        $value=str_replace(trailingslashit($uploads),trailingslashit(wp_get_upload_dir()['baseurl']),$value);
        $value=str_replace(trailingslashit($from),trailingslashit(site()),$value);
        if ($value===$from) $value=site();
        if ($from==='{{sitebridge_home}}') $value=str_replace([$uploads,$from],[wp_get_upload_dir()['baseurl'],site()],$value);
        $value=preg_replace_callback('/\b(wp-image-|attachment_)(\d+)\b/',static fn($m)=>$m[1].($map[$m[2]]??$m[2]),$value);
    }
    return $value;
}
function adjusted($r,$pkg,$from,$map) {
    if ($pkg['uploads']==='{{sitebridge_uploads}}') $from='{{sitebridge_home}}';
    $raw=$r['meta']['_elementor_data']??'';
    $r=translate($r,$from,$pkg['uploads'],$map);
    if ($raw!=='') {
        $raw=str_replace('\/','/',$raw);
        $raw=translate($raw,$from,$pkg['uploads'],$map);
        $tree=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        if (array_filter($map,static fn($v,$k)=>$v!==$k,ARRAY_FILTER_USE_BOTH)) {
            $nodes=json_decode($raw,false,512,JSON_THROW_ON_ERROR);
            $walk=static function($node) use (&$walk,$map) {
                if(is_object($node) && isset($node->url,$node->id) && is_numeric($node->id) && isset($map[$node->id])) $node->id=$map[$node->id];
                if(is_array($node)||is_object($node))foreach($node as $child)$walk($child);
            };
            $walk($nodes);
            $raw=json($nodes);
        }
        $r['meta']['_elementor_data']=$raw;
    }
    if (!empty($r['meta']['_thumbnail_id'])) {
        $thumb=$r['meta']['_thumbnail_id'];
        check(isset($map[$thumb]),'Unmapped featured image.');
        $r['meta']['_thumbnail_id']=(string)$map[$thumb];
    }
    return $r;
}
function write_row($id,$r,$restore=false) {
    check(current_user_can('edit_post',$id),'Insufficient editing privileges.');
    $fields=['ID'=>$id,'post_title'=>$r['title'],'post_content'=>$r['content'],'post_excerpt'=>$r['excerpt']];
    $result=wp_update_post(wp_slash($fields),true);
    check(!is_wp_error($result) && $result===$id,'WordPress could not save the item.');
    foreach(META as $key) {
        if(array_key_exists($key,$r['meta']))update_post_meta($id,$key,wp_slash($r['meta'][$key]));
        elseif($restore || $key==='_thumbnail_id')delete_post_meta($id,$key);
    }
    foreach(['_elementor_css','_elementor_element_cache','_elementor_page_assets'] as $key)delete_post_meta($id,$key);
    clean_post_cache($id);
    $now=record($id);
    foreach(['title','content','excerpt'] as $key) check($now[$key]===$r[$key],'A destination filter changed the saved text.');
    foreach($r['meta'] as $k=>$v)check(($now['meta'][$k]??null)===$v,'Metadata verification failed.');
}
function purge() {
    if (class_exists('\Elementor\Plugin')) \Elementor\Plugin::$instance->files_manager->clear_cache();
    if (function_exists('wpfc_clear_all_cache')) wpfc_clear_all_cache();
    do_action('sitebridge_cache_purge');
}
function restore($backup,$failure=false) {
    foreach($backup['entries'] as $id=>$entry){
        check(current_user_can('edit_post',$id),'You cannot restore this item.');
        check(!wp_check_post_lock($id),'An editor holds a lock. Wait before recovery.');
        if(!$failure) check(digest(record($id))===$entry['after'],'Newer edits detected. Restore would overwrite them.');
    }
    foreach(array_reverse($backup['entries'],true) as $id=>$entry){
        if ($entry['before']===null) {
            check(current_user_can('delete_post',$id) && wp_trash_post($id),'Could not trash a new draft.');
        } else write_row($id,$entry['before'],true);
    }
    purge();
}
function apply_release($ticket,$reviewed=false) {
    $d=opt('pending');
    check((opt('trust')['host']??'')===site() && $d && hash_equals($d['ticket'],$ticket) && $d['expires']>=time() && ($d['source']=== (opt('trust')['from']??'')),'Release expired or disconnected.');
    $plan=pending_plan($d);
    check(!$plan['review'] || $reviewed,'Review environment differences first.');
    $pkg=$d['package'];
    check(inspect($pkg)===$d['state'],'Content changed after preview. Discard and preview again.');
    $backup=['date'=>gmdate('Y-m-d H:i:s'),'entries'=>[],'site'=>site()];
    foreach($d['state']['items'] as $i=>$item){
        $id=$item['id'];
        $r=$pkg['rows'][$i];
        if (!empty($r['meta']['_elementor_data']))check(class_exists('\Elementor\Plugin'),'Activate Elementor first.');
        if ($id) {
            check(current_user_can('edit_post',$id) && !wp_check_post_lock($id),'An item is locked or unavailable for editing.');
            $backup['entries'][$id]=['before'=>record($id)];
        } else check(current_user_can(get_post_type_object($r['type'])->cap->create_posts),'Cannot create drafts.');
    }
    health_pages($backup['entries']);
    pending_plan($d);
    check(inspect($pkg)===$d['state'],'Destination changed during health checks. Preview again.');
    $map=import_media($pkg);
    $touched=[];
    try {
        foreach($pkg['rows'] as $i=>$row) {
            $r=adjusted($row,$pkg,$d['source'],$map);
            $id=$d['state']['items'][$i]['id'];
            if($id){
                clean_post_cache($id);
                check(!wp_check_post_lock($id) && digest(record($id))===$d['state']['items'][$i]['hash'],'Concurrent edit detected. Preview again.');
            }else{
                check(!locate($r),'A matching draft appeared. Preview again.');
                $id=wp_insert_post(wp_slash(['post_type'=>$r['type'],'post_status'=>'draft','post_name'=>$r['slug'],'post_title'=>$r['title']]),true);
                check(!is_wp_error($id) && $id,'Draft creation failed.');
                $backup['entries'][$id]=['before'=>null,'start'=>record($id)];
            }
            $touched[$id]=$backup['entries'][$id]+['wanted'=>$r];
            save('recovery',['site'=>site(),'entries'=>$touched]);
            write_row($id,$r);
            unset($backup['entries'][$id]['start']);
            $touched[$id]=$backup['entries'][$id]+['after'=>digest(record($id))];
            $backup['entries'][$id]=$touched[$id];
            save('recovery',['site'=>site(),'entries'=>$touched]);
        }
        purge();
        health_pages($touched);
        $history=opt('history');
        array_unshift($history,$backup);
        save('history',array_slice($history,0,5));
    } catch(\Throwable $e) {
        problem($e);
        try {
            safe_recovery(['entries'=>$touched]);
        }catch(\Throwable $recoveryError){
            problem($recoveryError);
            throw new Notice('Automatic recovery stopped. Check History and Diagnostics before retrying.');
        }
        forget('recovery');
        throw new Notice('Deployment failed. Reverted touched content. See Diagnostics.');
    }
    $unapplied=opt('unapplied');
    foreach($pkg['rows'] as $row)unset($unapplied[ref($row)]);
    save('unapplied',$unapplied);
    forget('pending');forget('recovery');
    event('Applied release to IDs '.implode(', ',array_keys($touched)));
}

function operation($input) {
    $action=$input['do']??'';
    $slot='review_'.get_current_user_id();
    if(in_array($action,['push_git','push_plugin'],true))return queue_job($input);
    if ($action==='target') {
        $url=untrailingslashit(trim($input['target']));
        $parts=wp_parse_url($url);
        check($url==='' || (str_starts_with($url,'https://') && !isset($parts['user']) && !isset($parts['query']) && !isset($parts['fragment']) && wp_http_validate_url($url) && $url!==site()),'Use a different public HTTPS WordPress home URL.');
        save('target',$url);
        forget($slot);
        return 'Destination saved.';
    }
    if ($action==='trust') {
        $from=untrailingslashit(trim($input['source']));
        $key=trim($input['key']);
        check(is_ssl() && $from!==site() && preg_match('~^https?://[a-zA-Z0-9.:_-]+(?:/[a-zA-Z0-9._/-]*)?$~D',$from) && preg_match('/^[a-f0-9]{64}$/D',$key) && $key!==identity(),'Check the source URL, public key and destination HTTPS.');
        save('trust',['from'=>$from,'key'=>$key,'host'=>site()]);
        forget('pending');
        event('Trusted source changed.');
        return 'Trusted source saved.';
    }
    if ($action==='revoke') {
        forget('trust');forget('pending');event('Source revoked.');
        return 'Incoming transfers disabled.';
    }
    if ($action==='upload') {
        $f=$_FILES['release']??[];
        check(($f['error']??1)===UPLOAD_ERR_OK && is_uploaded_file($f['tmp_name']) && $f['size']<=MAX_BODY+129,'Select a signed SiteBridge release within your PHP upload limit.');
        $file=file_get_contents($f['tmp_name']);
        $req=new \WP_REST_Request('POST','/sitebridge/v1/inbox');
        $req->set_header('x-sitebridge',substr($file,0,128));
        $req->set_body(substr($file,129));
        check(authorized($req),'Untrusted or damaged release.');
        $result=accept_message($req,true);
        check(!is_wp_error($result),'Could not queue file. Check diagnostics.');
        return 'Signature verified. Review this release before applying it.';
    }
    if ($action==='preview') {
        check(!runner() || !busy(runner()),'Wait for the current deployment to finish.');
        forget($slot);
        $ids=array_values(array_unique(array_map('absint',$input['ids']??[])));
        $pkg=build($ids);
        $scan=send('scan',[]);
        check(empty($scan['recovery']) && empty($scan['pending']),'Check destination History and Inbox before another transfer.');
        preflight(inventory(),$scan['inventory']);
        $state=send('preview',['package'=>$pkg])['state'];
        check(count($state['files'])===count($pkg['media']) && count($state['items'])===count($ids),'Unexpected preview.');
        $bytes=0;
        foreach($pkg['media'] as $i=>$file) if(!$state['files'][$i]) $bytes+=$file['size'];
        $preview=['bytes'=>$bytes,'ids'=>$ids,'state'=>$state,'hash'=>digest($pkg),'url'=>target(),'expires'=>time()+900,'ticket'=>bin2hex(random_bytes(16))];
        save($slot,$preview);
        return 'Compared with the destination. No content has been applied.';
    }
    if ($action==='send') {
        check(!runner() || !busy(runner()),'Wait for the current deployment to finish.');
        $review=opt($slot);
        check($review && $review['ticket']===$input['ticket'] && $review['expires']>=time() && $review['url']===target(),'Preview again before sending.');
        $pkg=build($review['ids']);
        check(digest($pkg)===$review['hash'],'Local changes detected. Preview again.');
        $size=0;
        foreach($pkg['media'] as $i=>$a) if (!$review['state']['files'][$i]){
            $size+=$a['size'];
            check($size<=MAX_MEDIA,'Over 10 MB of new media. Pre-stage large files using the same upload paths first.');
            $pkg['media'][$i]['bytes']=base64_encode(file_get_contents(media_path($a)));
        }
        send('submit',['package'=>$pkg,'state'=>$review['state']]);
        $tracking=opt('tracking');
        foreach($review['ids'] as $i=>$id)$tracking[target()][$id]=digest($pkg['rows'][$i]);
        save('tracking',$tracking);
        forget($slot);
        event('Sent IDs '.implode(', ',$review['ids']).' for review.');
        return 'Sent. Open the destination Inbox to approve this release.';
    }
    if ($action==='debug') {
        save('debug',opt('debug',0)>time()?0:time()+3600);
        return 'Diagnostic mode updated.';
    }
    if ($action==='clear') {forget('log');return 'Log cleared.';}
    if ($action==='discard') {
        check((opt('pending')['ticket']??null)===$input['ticket'],'Refresh the inbox.');
        remember_unapplied(opt('pending'));forget('pending');event('Release discarded.');return 'Discarded.';
    }
    check(!empty($input['confirm']),'Confirm the content change first.');
    if ($action==='recover') {
        $backup=opt('recovery');
        check($backup && $backup['site']===site(),'No recovery copy.');
        safe_recovery($backup); forget('recovery'); event('Recovered interrupted deployment.');
        return 'Recovered the saved content.';
    }
    check(!opt('recovery'),'Resolve the interrupted deployment in History first.');
    if ($action==='apply') {
        apply_release($input['ticket'],!empty($input['reviewed']));
        return 'Release applied. Check the updated pages and publish any new drafts.';
    }
    if ($action==='restore'){
        $history=opt('history');
        check($history && $history[0]['site']===site() && digest($history[0])===$input['ticket'],'Restore point changed.');
        restore($history[0]);array_shift($history);save('history',$history);
        event('Restored previous content.');
        return 'Previous content restored. Uploaded files were retained.';
    }
    throw new Notice('Invalid action.');
}
function admin_url_for($tab) { return admin_url('tools.php?page='.PAGE.'&tab='.$tab); }
add_action('admin_post_sbd_manage',static function(){
    if (!admin_ok())wp_die('Access denied.',403);
    check_admin_referer('sbd_manage');
    diagnostics();
    $input=wp_unslash($_POST);
    $tab=sanitize_key($input['tab']??'send');
    if(isset($input['download'])) {
        try {
            $pkg=build(array_values(array_unique(array_map('absint',$input['ids']??[]))));
            $size=0;
            foreach ($pkg['media'] as &$asset) {
                if ($size+$asset['size']<=MAX_MEDIA && !str_ends_with(strtolower($asset['name']),'.svg')) {
                    $asset['bytes']=base64_encode(file_get_contents(media_path($asset)));
                    $size+=$asset['size'];
                }
            }
            unset($asset);
            [$body,$sig]=envelope('file',['package'=>$pkg]);
            event('Exported signed release for '.count($pkg['rows']).' items.');
            nocache_headers();
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="sitebridge-'.gmdate('Ymd-His').'.sbd"');
            echo $sig."\n".$body;exit;
        } catch(\Throwable $e){wp_die(esc_html(problem($e)));}
    }
    $level=ob_get_level();
    ob_start();
    try {
        require_once ABSPATH.'wp-admin/includes/post.php';
        $msg=lock_call(static fn()=>operation($input));
        $error=false;
    } catch(\Throwable $e){$msg=problem($e);$error=true;}
    while(ob_get_level()>$level)ob_end_clean();
    set_transient('sbd_flash_'.get_current_user_id(),[$msg,$error],120);
    wp_safe_redirect(admin_url_for($tab));exit;
});
add_action('admin_menu',static function(){
    if(admin_ok())add_management_page('Deployment Manager','Deployment Manager','manage_options',PAGE,__NAMESPACE__.'\\screen');
});
function form($action,$tab,$ticket='') {
    echo '<form method="post" enctype="multipart/form-data" action="'.esc_url(admin_url('admin-post.php')).'">';
    wp_nonce_field('sbd_manage');
    foreach(['action'=>'sbd_manage','do'=>$action,'tab'=>$tab,'ticket'=>$ticket] as $name=>$value)echo '<input type="hidden" name="'.$name.'" value="'.esc_attr($value).'">';
}
function submit($text,$confirm=false,$primary=true) {
    if ($confirm)echo '<p><label><input type="checkbox" name="confirm" value="1" required> I reviewed the changes and authorize this update to '.esc_html(site()).'.</label></p>';
    echo '<button class="button '.($primary?'button-primary':'button-secondary').'">'.esc_html($text).'</button></form>';
}
function box($heading,$desc='') {
    echo '<section><h2>'.esc_html($heading).'</h2>';
    if($desc)echo '<p>'.esc_html($desc).'</p>';
}
function screen(){
    if(!admin_ok())wp_die('Access denied.',403);
    diagnostics();
    global $wpdb;
    $tabs=['overview'=>'Overview','changes'=>'Changes','send'=>'All content','waiting'=>'Awaiting approval','inbox'=>'Inbox','history'=>'History','connections'=>'Connections','log'=>'Diagnostics'];
    $tab=sanitize_key($_GET['tab']??'overview');
    if(!isset($tabs[$tab]))$tab='changes';
    $pending=opt('pending');
    if ($pending)$tabs['inbox'].=' (1)';
    $target=opt('target','');
    $trust=opt('trust');
    $catalog=[];$warning='';
    $counts=[];
    if($target && in_array($tab,['overview','changes','send','waiting'],true)) {
        [$catalog,$counts,$warning]=change_list($target);
        foreach($counts as $key=>$total)$tabs[$key].=' ('.$total.')';
    }
    echo '<div class="wrap sbd"><h1>Deployment Manager</h1><style>
    .sbd{max-width:1080px}.sbd header{margin:18px 0;background:#142c3d;color:#fff;padding:24px;border-radius:10px;display:flex;justify-content:space-between;gap:16px;flex-wrap:wrap;overflow-wrap:anywhere}.sbd header small{display:block;color:#9dded2;letter-spacing:1.4px;margin-bottom:9px}.sbd header b{font-size:16px}
    .sbd section{background:white;border:1px solid #dce1e5;border-radius:9px;padding:22px;margin:16px 0;overflow-wrap:anywhere}.sbd section h2{margin:0 0 14px;font-size:17px}.sbd nav{display:flex;flex-wrap:wrap;gap:18px;border-bottom:1px solid #ccd4da}.sbd nav a{padding:10px 0;text-decoration:none;font-weight:600;color:#475866}.sbd nav a.active{color:#006c62;border-bottom:3px solid #087c70}.sbd code{overflow-wrap:anywhere}.sbd .button-primary{background:#006c62;border-color:#006c62}.sbd .list{max-height:420px;overflow:auto;margin:16px 0}.sbd td,.sbd th{overflow-wrap:anywhere}.sbd .button{margin-top:10px}.sbd input[type=text],.sbd input[type=url]{max-width:100%;width:660px}.sbd summary{cursor:pointer;padding:10px 0}.sbd pre{white-space:pre-wrap;max-height:300px;overflow:auto}</style>';
    echo '<header><div><small>CURRENT SITE</small><b>'.esc_html(site()).'</b></div><div><small>DESTINATION</small><b>'.esc_html($target?:'Not connected').'</b></div></header><nav>';
    foreach($tabs as $key=>$title) echo '<a class="'.($key===$tab?'active':'').'" href="'.esc_url(admin_url_for($key)).'">'.esc_html($title).'</a>';
    echo '</nav>';
    $flash='sbd_flash_'.get_current_user_id();
    if($f=get_transient($flash)){delete_transient($flash);echo '<div class="notice inline notice-'.($f[1]?'error':'success').'"><p>'.esc_html($f[0]).'</p></div>';}
    if($tab==='overview')overview($target,$pending,$counts,$warning);
    elseif ($tab==='connections') {
        box('1 · Send from this site','On the destination, enter this site address and public key under Trusted source. Verify both before trusting. Never share WordPress salts or private credentials.');
        try { echo '<p><code>'.esc_html(site()).'</code></p><p><code>'.esc_html(identity()).'</code></p>'; }
        catch(\Throwable $e){echo esc_html(problem($e));}
        form('target',$tab);
        echo '<label>Destination home URL<br><input type="url" name="target" placeholder="https://staging.example.com" value="'.esc_attr($target).'"></label><br>';
        submit('Save destination');echo '</section>';
        box('2 · Trusted source','Only trust administrators who can publish unrestricted HTML. A signed transfer enters your inbox for approval. Changing the source discards pending content.');
        if ($trust) {
            echo '<p>Receiving from <strong>'.esc_html($trust['from']).'</strong></p><code>'.esc_html($trust['key']).'</code>';
            form('revoke',$tab);submit('Disconnect source',false,false);
        } elseif (!is_ssl())echo '<p>Receiving is disabled on HTTP. Use HTTPS for destination sites.</p>';
        else {
            form('trust',$tab);
            echo '<p><label>Source home URL<br><input type="url" name="source" required></label></p><label>Source public key<br><input type="text" name="key" pattern="[a-f0-9]{64}" required></label><br>';
            submit('Trust this source');
        }
        echo '</section>';
    } elseif (in_array($tab,['changes','send','waiting'],true)) {
        if($warning)echo '<div class="notice inline notice-warning"><p>'.esc_html($warning).'</p></div>';
        $review=opt('review_'.get_current_user_id());
        if ($tab!=='waiting' && $review && $review['expires']>=time() && $review['url']===$target) {
            box('Review transfer','Existing items keep their publication status. New pages and posts arrive as drafts. Destination approval is required.');
            foreach ($review['ids'] as $i=>$id) echo '<p>'.esc_html(get_the_title($id)).' · '.($review['state']['items'][$i]['id']?'Update':'Create draft').'</p>';
            echo '<p>'.count(array_filter($review['state']['files'])).' media files already present · '.count(array_filter($review['state']['files'],static fn($v)=>!$v)).' new files</p>';
            $bytes=$review['bytes']??0;
            echo '<p>New media · '.esc_html(size_format($bytes,2)).' of 10 MB</p>';
            if ($bytes>MAX_MEDIA) echo '<p>Split this batch or copy large uploads to the destination first.</p>';
            else {form('send',$tab,$review['ticket']);submit(runner()?'Push content to '.ucfirst(runner()['stage']).' for approval':'Send for approval');}
            echo '</section>';
        }
        box(match($tab){'changes'=>'Changes to deploy','waiting'=>'Awaiting approval',default=>'All content'},
            match($tab){
                'changes'=>'New and modified local content appears here when you open this tab. Select up to 20 items. Only supported text, featured images, Elementor layouts and page settings are compared.',
                'waiting'=>'These versions are already in the destination Inbox. Approve or discard them there.',
                default=>'All supported posts, pages, existing products and Elementor templates. Destination differences alone do not count as local edits.'
            });
        $visible=array_filter($catalog,static fn($item)=>$tab==='send'||$item['group']===$tab);
        if (!$target) echo '<a href="'.esc_url(admin_url_for('connections')).'">Connect a destination first</a>';
        elseif (!$visible) {
            echo '<p>'.($tab==='waiting'?($warning?'Approval status unavailable.':'No releases awaiting approval.'):($tab==='changes'?'No local changes to deploy.':'No eligible content found.')).'</p>';
            echo '<a class="button" href="'.esc_url(admin_url_for($tab)).'">Refresh</a>';
        } elseif ($tab==='waiting') {
            foreach($visible as $item)echo '<p><strong>'.esc_html($item['title']).'</strong> · '.esc_html($item['type']).'</p>';
            echo '<a class="button" href="'.esc_url($target.'/wp-admin/tools.php?page='.PAGE.'&tab=inbox').'">Open destination Inbox</a>';
        } else {
            form('preview',$tab);
            echo '<div id="sbd-picker" data-limit="'.MAX_ITEMS.'" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
                <input type="search" placeholder="Filter by title, type or state" aria-label="Filter content">
                <a href="'.esc_url(admin_url_for($tab)).'">Refresh</a>
                <button type="button" class="button" data-pick style="margin:0">Select 20</button>
                <button type="button" class="button" data-next style="margin:0">Next 20</button>
                <button type="button" class="button-link" data-clear>Clear selection</button>
                <strong role="status" aria-live="polite"></strong>
            </div>';
            echo '<div class="list"><table class="widefat striped"><thead><tr><th>Title</th><th>Type</th><th>Status and fields</th><th>Last edited locally</th></tr></thead><tbody>';
            foreach($visible as $id=>$item){
                $note=$item['reason']?'<br><small>'.esc_html($item['reason']).'</small>':'';
                echo '<tr><td><label><input type="checkbox" name="ids[]" value="'.(int)$id.'"> '.esc_html($item['title']).'</label></td><td>'.esc_html($item['type']).'</td><td><strong>'.esc_html($item['state']).'</strong>'.$note.'</td><td>'.esc_html($item['date']).'</td></tr>';
            }
            echo '</tbody></table></div>';
            echo <<<'HTML'
<script>
(function(){
    const bar=document.getElementById('sbd-picker'), form=bar.closest('form');
    const list=form.querySelector('.list'), boxes=Array.from(list.querySelectorAll('input[name="ids[]"]'));
    const search=bar.querySelector('[type=search]');
    const pick=bar.querySelector('[data-pick]'), next=bar.querySelector('[data-next]'), clear=bar.querySelector('[data-clear]');
    const limit=Number(bar.dataset.limit), status=bar.querySelector('[role=status]');
    let matches=[], offset=0;
    function update(){
        const selected=boxes.filter(box=>box.checked);
        const hidden=selected.filter(box=>box.closest('tr').hidden).length;
        for(const box of boxes) box.disabled=!box.checked && selected.length>=limit;
        status.textContent=selected.length+' of '+limit+' selected'+(hidden?' ('+hidden+' hidden)':'')+' · '+matches.length+' matching';
        pick.disabled=!matches.length;
        pick.textContent='Select '+Math.min(limit,matches.length);
        next.disabled=offset+limit>=matches.length;
        next.textContent=next.disabled?'Next batch':'Next '+Math.min(limit,matches.length-offset-limit);
        clear.disabled=!selected.length;
        for(const button of form.querySelectorAll('button:not([type=button])')) button.disabled=!selected.length;
    }
    function filter(){
        offset=0;
        const query=search.value.toLowerCase().trim();
        matches=boxes.filter(box=>{
            const row=box.closest('tr');
            row.hidden=!row.textContent.toLowerCase().includes(query);
            return !row.hidden;
        });
        list.scrollTop=0;
        update();
    }
    function batch(start){
        offset=start;
        const group=new Set(matches.slice(start,start+limit));
        for(const box of boxes) box.checked=group.has(box);
        list.scrollTop=matches[start]?matches[start].closest('tr').getBoundingClientRect().top-list.getBoundingClientRect().top+list.scrollTop:0;
        if (!start) list.scrollTop=0;
        update();
    }
    search.addEventListener('input',filter);

    pick.addEventListener('click',()=>batch(0));
    next.addEventListener('click',()=>batch(offset+limit));
    clear.addEventListener('click',()=>{for(const box of boxes)box.checked=false;offset=0;update();});
    list.addEventListener('change',update);
    document.addEventListener('DOMContentLoaded',update,{once:true});
    filter();
})();
</script>
HTML;
            echo '<button name="download" value="1" class="button" style="float:right">Download signed file</button>';
            submit('Preview changes');
            echo '<p>For sites blocking direct transfers, upload the signed file in the destination Inbox within 24 hours. Files are signed, not encrypted. Store privately. Pre-stage media over the 10 MB total limit.</p>';
        }
        echo '</section>';
    } elseif ($tab==='inbox') {
        box('Incoming release',$pending?'Review every change. Content can include embedded scripts and forms. New files remain in Media after rollback.':'No changes waiting for review.');
        if ($trust && (!$pending || $pending['expires']<time())) {
            form('upload',$tab);
            echo '<input type="file" name="release" required accept=".sbd"> ';
            submit('Review signed file',false,false);
        }
        if ($pending) {
            echo '<p>From '.esc_html($pending['source']).' · Expires '.esc_html(gmdate('Y-m-d H:i',$pending['expires'])).' UTC</p>';
            $valid=$pending['expires']>=time();
            try {
                $plan=pending_plan($pending);
                report_plan($plan);
                $valid=$valid && inspect($pending['package'])===$pending['state'];
                foreach($pending['package']['rows'] as $i=>$r) {
                    $id=$pending['state']['items'][$i]['id'];
                    $was=$id?record($id):[];
                    echo '<details><summary><strong>'.esc_html(ref($r)).'</strong> · '.($id?'Update #'.$id:'New draft').'</summary>';
                    foreach(['title','excerpt','content','meta'] as $k) {
                        if (($was[$k]??null)===$r[$k])continue;
                        echo '<h4>'.esc_html(ucfirst($k)).'</h4>';
                        foreach(['Current'=>$was[$k]??null,'Incoming'=>$r[$k]] as $label=>$value){
                            if(is_array($value)&&!empty($value['_elementor_data']))$value['_elementor_data']=json_decode($value['_elementor_data']);
                            echo '<b>'.$label.'</b><pre>'.esc_html(json_encode($value,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)).'</pre>';
                        }
                    }
                    echo '</details>';
                }
                foreach($pending['package']['media'] as $i=>$a)if(!$pending['state']['files'][$i])echo '<p>New upload · '.esc_html($a['name']).'</p>';
            }catch(\Throwable $e){$valid=false;echo esc_html(problem($e));}
            if($valid){
                form('apply',$tab,$pending['ticket']);
                if($plan['review'])echo '<p><label><input type="checkbox" required name="reviewed" value="1"> I reviewed the environment differences and confirmed required migrations are complete.</label></p>';
                echo '<p>Keep an external backup. SiteBridge snapshots supported content and tests the homepage and up to two published pages before and after saving.</p>';
                submit('Back up and apply',true);
            }
            else echo '<p>Expired or conflicting release. Discard and preview again.</p>';
            form('discard',$tab,$pending['ticket']);submit('Discard',false,false);
        }
        echo '</section>';
    } elseif ($tab==='history') {
        if(opt('recovery')){
            box('Interrupted update','Review the diagnostic log first. Recovery checks for newer edits before restoring touched content.');
            form('recover',$tab);submit('Recover previous content',true);echo '</section>';
        }
        if($cfg=runner()){
            box('Outgoing code and plugin history');
            $log=$cfg['directory'].'/history.jsonl';
            if(is_file($log))foreach(array_reverse(array_slice(file($log,FILE_IGNORE_NEW_LINES),-20)) as $line){
                $entry=json_decode($line,true);
                if($entry)echo '<p>'.esc_html(gmdate('Y-m-d H:i',$entry['time']).' UTC · '.$entry['status'].' · '.$entry['message']).'</p>';
            }
            echo '<p>Plugin backups are server-side. Database recovery requires review to preserve new orders.</p></section>';
        }
        box('Restore points','The last five incoming content releases are retained. Restore the latest first. Later edits block normal rollback.');
        if (!opt('history')) echo '<p>No releases applied yet.</p>';
        foreach(opt('history') as $i=>$b){
            echo '<p><strong>'.esc_html($b['date']).' UTC</strong> · '.esc_html(implode(', ',array_map('get_the_title',array_keys($b['entries'])))).'</p>';
            if (!$i){form('restore',$tab,digest($b));submit('Restore latest',true,false);}
        }
        echo '</section>';
    } elseif ($tab==='log') {
        box('Runtime checks','The deployment log retains 100 events. Diagnostic mode records PHP warnings and deprecations during deployment requests for one hour. It excludes raw error messages, request bodies and credentials.');
        echo '<p>'.esc_html('SiteBridge '.VER.' · PHP '.PHP_VERSION.' · MySQL-compatible server '.$wpdb->db_version().' · WordPress '.get_bloginfo('version').' · Elementor '.(defined('ELEMENTOR_VERSION')?ELEMENTOR_VERSION:'inactive')).'</p>';
        echo '<p>Signing '.(function_exists('sodium_crypto_sign_detached')?'available':'unavailable').' · PHP memory '.esc_html(ini_get('memory_limit')).' · POST limit '.esc_html(ini_get('post_max_size')).'</p>';
        form('debug',$tab);submit(opt('debug',0)>time()?'Disable diagnostics':'Enable diagnostics for one hour');
        echo '<div class="list"><table class="widefat striped"><thead><tr><th>UTC</th><th>User ID</th><th>Event</th><th>PHP / DB / WP</th></tr></thead><tbody>';
        foreach(opt('log') as [$when,$user,$msg,$bad,$php,$db,$wp])echo '<tr><td>'.esc_html($when).'</td><td>'.(int)$user.'</td><td>'.esc_html(($bad?'⚠ ':'').$msg).'</td><td>'.esc_html("$php / $db / $wp").'</td></tr>';
        echo '</tbody></table></div>';
        form('clear',$tab);submit('Clear log',false,false);echo '</section>';
    }
    echo '<p>SiteBridge 3.0 · Use Git for custom code and native installers for plugin and database upgrades.</p></div>';
}
