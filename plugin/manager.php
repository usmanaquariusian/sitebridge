<?php
namespace SiteBridge\Deploy;
defined('ABSPATH') || exit;

const PAGE = 'sitebridge-deploy';
const TYPES = ['page','post','elementor_library','product','wp_navigation','wp_block'];
const META = ['_elementor_data','_elementor_page_settings','_elementor_edit_mode','_elementor_version',
    '_elementor_pro_version','_elementor_template_type','_elementor_template_sub_type',
    '_elementor_popup_display_settings','_wp_page_template','_thumbnail_id'];
const MAX_ITEMS = 20;
const MAX_BODY = 20 * 1024 * 1024; // Encoded media, content and signed metadata.
const MAX_MEDIA = 10 * 1024 * 1024;
const VER = '6.0.0';
const MANUAL_DELIVERY = true;
require_once __DIR__.'/copy.php';
require_once __DIR__.'/sync.php';
require_once __DIR__.'/automation.php';
require_once __DIR__.'/security.php';
require_once __DIR__.'/developer.php';
require_once __DIR__.'/backups.php';
require_once __DIR__.'/replace.php';
if(MANUAL_DELIVERY)require_once __DIR__.'/pull.php';
require_once __DIR__.'/workspace.php';
require_once __DIR__.'/dashboard.php';
require_once __DIR__.'/deployment.php';
require_once __DIR__.'/software.php';
require_once __DIR__.'/guide.php';

// Never derive upload paths from a client-provided filename.
function uploaded_path($field,$limit){
    check_admin_referer('sbd_manage');
    return validated_upload($_FILES[$field]??null,$limit);
}
function validated_upload($file,$limit){
    check(is_array($file) && ($file['error']??null)===UPLOAD_ERR_OK && is_string($file['tmp_name']??null)
        && is_int($file['size']??null) && $file['size']>0 && $file['size']<=$limit
        && is_uploaded_file($file['tmp_name']) && !is_link($file['tmp_name'])
        && filesize($file['tmp_name'])===$file['size'],'Select a complete upload within the size limit.');
    return $file['tmp_name'];
}
function local_stream($path,$mode){
    check(in_array($mode,['xb','rb','r+b'],true) && !is_link($path),'Unsupported file or access mode.');
    try{return new \SplFileObject($path,$mode);}
    catch(\RuntimeException $e){throw new Notice('Could not open a local file. Check permissions and disk space.');}
}
function local_permissions($path,$mode){
    require_once ABSPATH.'wp-admin/includes/class-wp-filesystem-base.php';
    require_once ABSPATH.'wp-admin/includes/class-wp-filesystem-direct.php';
    return $mode>0 && (new \WP_Filesystem_Direct(null))->chmod($path,$mode);
}

class Notice extends \RuntimeException {}
function check($ok,$message) {
    if (!$ok) throw new Notice(esc_html($message));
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
        // Retire legacy actor IDs while preserving the positional log format.
        foreach($log as $index=>$entry) $log[$index][1]=null;
        array_unshift($log,[gmdate('Y-m-d H:i:s'),null,$message,$error,PHP_VERSION,$wpdb->db_version(),get_bloginfo('version')]);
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
    check(str_starts_with($url,'https://') && wp_http_validate_url($url) && $url!==site(),'Save a different public HTTPS destination in Settings → Standard.');
    return $url;
}

// Only relative filenames, version strings and fingerprints cross the pairing.
function code_paths() {
    $roots=['mu-plugins'=>WPMU_PLUGIN_DIR,'themes/'.get_stylesheet()=>get_stylesheet_directory()];
    $paths=[];
    foreach ($roots as $key=>$dir) {
        $names=$dir===WPMU_PLUGIN_DIR ? (glob($dir.'/*.php')?:[]) : [$dir.'/style.css',$dir.'/functions.php'];
        foreach ($names as $path) if(is_file($path))$paths[$key.'/'.basename($path)]=$path;
    }
    return apply_filters('sitebridge_code_files',$paths);
}
function code_files(){
    $files=[];
    foreach(code_paths() as $key=>$path){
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
        'columns'=>$wpdb->get_results($wpdb->prepare('SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE %s ORDER BY TABLE_NAME,ORDINAL_POSITION',$like),ARRAY_N),
        'indexes'=>$wpdb->get_results($wpdb->prepare('SELECT TABLE_NAME,INDEX_NAME,NON_UNIQUE,COLUMN_NAME,SUB_PART,INDEX_TYPE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE %s ORDER BY TABLE_NAME,INDEX_NAME,SEQ_IN_INDEX',$like),ARRAY_N)
    ] as $kind=>$rows){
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
        $settings[$name]=digest($name==='posts_per_page'?(string)get_option($name):get_option($name,null));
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
        else $blocks[]='Match versions and activation for '.$name.'. Open Changes → Software.';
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
function probe($url,$restore=false){
    check(str_starts_with($url,site().'/'),'Health check requires a same-site URL.');
    // A cold homepage can spend the first request rebuilding assets. Only retry a timed-out restore GET.
    foreach($restore?[45,15]:[15] as $timeout){
        $response=wp_safe_remote_get(add_query_arg('sbd_check',bin2hex(random_bytes(12)),$url),[
            'timeout'=>$timeout,'redirection'=>0,'limit_response_size'=>4194304,'headers'=>['Cache-Control'=>'no-cache']]);
        if(!is_wp_error($response) || !preg_match('/cURL error 28\b|timed out/i',$response->get_error_message()))break;
    }
    // WooCommerce redirects visitors with an empty basket to the cart.
    if(function_exists('wc_get_checkout_url') && $url===wc_get_checkout_url() &&
        wp_remote_retrieve_response_code($response)===302 && wc_get_cart_url()!==$url &&
        wp_remote_retrieve_header($response,'location')===wc_get_cart_url()){
        probe(wc_get_cart_url());
        return;
    }
    $failure='Public page check failed. ';
    if(is_wp_error($response)){
        $reason='WordPress HTTP request failed';
        if(preg_match('/cURL error (\d{1,3})\b/i',$response->get_error_message(),$match)){
            $reason='cURL '.$match[1].' · '.match((int)$match[1]){
                6=>'DNS lookup failed',7=>'connection refused or unreachable',28=>'request timed out',
                35,51,60,77=>'TLS or certificate validation failed',default=>'transport error'
            };
        }elseif($response->get_error_code()==='http_request_rejected')$reason='WordPress blocked the request';
        throw new Notice(esc_html($failure.$reason.'. Check loopback access from the WordPress host.'));
    }
    $status=(int)wp_remote_retrieve_response_code($response);
    $html=wp_remote_retrieve_body($response);
    if($status!==200){
        $detail=match(true){
            $status>=300 && $status<400=>'Redirect refused. Check the canonical homepage URL.',
            in_array($status,[401,403],true)=>'Access blocked. Check staging authentication and firewall rules.',
            $status>=500=>'Check the PHP and web server logs for this request.',
            default=>'Expected a successful homepage response.'
        };
        throw new Notice(esc_html($failure.'HTTP '.$status.'. '.$detail));
    }
    check(stripos($html,'wp-die-message')===false,$failure.'HTTP 200 with a WordPress error page.');
    check(stripos($html,'</body>')!==false,$failure.'HTTP 200 without a closing body tag. Received '.strlen($html).' bytes.');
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
        echo '<div class="notice inline notice-'.esc_attr($style).'"><p><strong>'.($key==='blocks'?'Content transfer blocked':'Review before approval').'</strong></p>';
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

function runner(){return [];}
function busy($unused){return false;}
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
/* Each origin owns a separate GitHub App. No shared secret is distributed. */
function gh_allowed(){
    return admin_ok() && current_user_can('install_plugins') && current_user_can('update_plugins') && !is_multisite();
}
function gh_ready(){
    check(gh_allowed(),'A site administrator with installation rights is required.');
    check(extension_loaded('openssl') && function_exists('sodium_crypto_secretbox'),'Enable OpenSSL and Sodium on this site.');
    $url=admin_url();
    check(str_starts_with($url,'https://') || in_array(wp_parse_url($url,PHP_URL_HOST),['localhost','127.0.0.1','[::1]'],true),'Use HTTPS for WordPress admin outside localhost.');
}
function gh_request($method,$path,$bearer='',$body=null){
    $headers=['Accept'=>'application/vnd.github+json','User-Agent'=>'SiteBridge/'.VER,'X-GitHub-Api-Version'=>'2022-11-28'];
    if($bearer!=='')$headers['Authorization']='Bearer '.$bearer;
    $args=['method'=>$method,'timeout'=>35,'redirection'=>0,'sslverify'=>true,'limit_response_size'=>8388608];
    if($body!==null){$headers['Content-Type']='application/json';$args['body']=json($body);}
    $args['headers']=$headers;
    $r=wp_safe_remote_request('https://api.github.com'.$path,$args);
    check(!is_wp_error($r),'GitHub connection failed. Check TLS, DNS and connectivity before retrying.');
    $code=wp_remote_retrieve_response_code($r);
    $hint=match($code){
        401=>'Reconnect your GitHub App and check the server clock.',
        403=>'Check repository permissions, branch protection and API limits.',
        404=>'Check the selected repository, branch, workflow and app installation.',
        409,422=>'The branch or repository changed, or a rule rejected the update. Review it on GitHub.',
        default=>'Check GitHub status and the app installation.'
    };
    check($code>=200 && $code<300,'GitHub HTTP '.$code.'. '.$hint);
    $value=json_decode(wp_remote_retrieve_body($r),true);
    check(is_array($value),'Incomplete GitHub response.');
    return $value;
}
function gh_key(){
    return hash_hmac('sha256','SiteBridge GitHub v1|'.site().'|'.admin_url(),wp_salt('secure_auth'),true);
}
function gh_wrap($pem){
    $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return base64_encode($nonce.sodium_crypto_secretbox($pem,$nonce,gh_key()));
}
function gh_unwrap($cipher){
    $data=base64_decode($cipher,true);
    $n=SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
    check($data!==false && strlen($data)>$n+16,'Connect GitHub again.');
    $value=sodium_crypto_secretbox_open(substr($data,$n),substr($data,0,$n),gh_key());
    check(is_string($value),'Site address or keys changed. Disconnect and authorize this site separately.');
    return $value;
}
function gh_b64($value){return rtrim(strtr(base64_encode($value),'+/','-_'),'=');}
function gh_jwt(){
    gh_ready();
    $app=opt('gh_app');
    check(!empty($app['id']) && ($app['site']??'')===site(),'Connect a GitHub App for this site.');
    $pem=gh_unwrap($app['cipher']);
    $body=gh_b64(json(['alg'=>'RS256','typ'=>'JWT'])).'.'.gh_b64(json(['iat'=>time()-60,'exp'=>time()+480,'iss'=>(string)$app['id']]));
    check(openssl_sign($body,$signature,$pem,OPENSSL_ALGO_SHA256),'GitHub signing failed. Reconnect this site.');
    sodium_memzero($pem);
    return $body.'.'.gh_b64($signature);
}
function gh_manifest($readonly=false){
    gh_ready();
    $state=bin2hex(random_bytes(32));
    $name='SiteBridge-'.substr($state,0,10);
    $manifest=['name'=>$name,'url'=>site().'/','public'=>false,'redirect_url'=>admin_url('index.php'),
        'setup_url'=>admin_url_for('gitsettings'),
        'default_permissions'=>['contents'=>$readonly?'read':'write','actions'=>'read','metadata'=>'read']];
    set_transient('sbd_gh_'.get_current_user_id().'_'.hash('sha256',$state),digest([site(),wp_get_session_token(),$readonly]),15*MINUTE_IN_SECONDS);
    echo '<form action="'.esc_url('https://github.com/settings/apps/new?state='.$state).'" method="post" target="_self">
        <input type="hidden" name="manifest" value="'.esc_attr(json($manifest)).'">
        <button class="button button-primary">'.($readonly?'Connect production · read only':(guide_profile()?'Connect GitHub for '.esc_html(guide_profile()['role']):'Connect local or staging')).'</button></form>';
}
function gh_convert($state,$code){
    check(access_allowed('gh_convert'),'GitHub configuration is restricted.');
    security_idle();
    gh_ready();
    check(!opt('gh_app') && preg_match('/^[a-f0-9]{64}$/D',$state) && preg_match('/^[a-zA-Z0-9_-]{8,256}$/D',$code),'Invalid GitHub authorization. Start again.');
    $slot='sbd_gh_'.get_current_user_id().'_'.hash('sha256',$state);
    $stored=(string)get_transient($slot);
    $readonly=hash_equals(digest([site(),wp_get_session_token(),true]),$stored);
    check(!guide_profile() || $readonly===(guide_profile()['role']==='production'),'Review GitHub access after changing the site role.');
    check(($readonly || hash_equals(digest([site(),wp_get_session_token(),false]),$stored)) && delete_transient($slot),'This link expired or belongs to another session.');
    $data=gh_request('POST','/app-manifests/'.$code.'/conversions');
    check(!empty($data['id']) && preg_match('/^[a-z0-9-]+$/D',$data['slug']??'') && !empty($data['pem']) &&
        empty($data['public']) && ($data['permissions']['contents']??'')===($readonly?'read':'write') &&
        ($data['permissions']['actions']??'')==='read' && !array_diff(array_keys($data['permissions']),['actions','contents','metadata']),
        'Unexpected app permissions. Check your app on GitHub and try again.');
    check(openssl_pkey_get_private($data['pem'])!==false,'GitHub returned an invalid key.');
    save('gh_app',['readonly'=>$readonly,'id'=>(int)$data['id'],'site'=>site(),'slug'=>$data['slug'],'cipher'=>gh_wrap($data['pem'])]);
    event('GitHub App registered. Select a single repository on GitHub.');
    return 'https://github.com/apps/'.$data['slug'].'/installations/new';
}
add_action('admin_init',static function(){
    global $pagenow;
    if($pagenow!=='index.php' || !isset($_GET['state'],$_GET['code']) || !is_string($_GET['state']) || !is_string($_GET['code']))return;
    $state=sanitize_text_field(wp_unslash($_GET['state']));
    $code=sanitize_text_field(wp_unslash($_GET['code']));
    if(
        !preg_match('/^[a-f0-9]{64}$/D',$state) || !gh_allowed() ||
        !get_transient('sbd_gh_'.get_current_user_id().'_'.hash('sha256',$state)))return;
    nocache_headers();header('Referrer-Policy: no-referrer');
    try{
        $install=lock_call(static fn()=>gh_convert($state,$code));
        add_filter('allowed_redirect_hosts',static function($hosts){$hosts[]='github.com';return $hosts;});
        wp_safe_redirect($install,303);exit;
    }catch(\Throwable $e){
        set_transient('sbd_flash_'.get_current_user_id(),[problem($e),true],120);
        wp_safe_redirect(admin_url_for('gitsettings'));exit;
    }
});
function gh_token($installation,$repo=0,$write=false,$setup=false){
    check(!$write || empty(opt('gh_app')['readonly']),'This app has read-only access.');
    $body=['permissions'=>['contents'=>$write?'write':'read','actions'=>'read']];
    if($setup)$body['permissions']['workflows']='write';
    if($repo)$body['repository_ids']=[(int)$repo];
    $r=gh_request('POST','/app/installations/'.(int)$installation.'/access_tokens',gh_jwt(),$body);
    check(!empty($r['token']),'Installation token unavailable.');
    if($setup)check(($r['permissions']['workflows']??'')==='write' && ($r['permissions']['contents']??'')==='write',
        'Approve temporary Workflows and Contents write access on the GitHub App installation first.');
    return $r['token'];
}
function gh_discover(){
    $list=gh_request('GET','/app/installations',gh_jwt());
    check(count($list)===1 && ($list[0]['repository_selection']??'')==='selected' && empty($list[0]['suspended_at']),
        'Install the app with Only select repositories and choose exactly one repository.');
    $id=(int)$list[0]['id'];
    $repos=gh_request('GET','/installation/repositories?per_page=2',gh_token($id));
    check(($repos['total_count']??0)===1,'Limit this GitHub App to one repository in GitHub settings.');
    $r=$repos['repositories'][0];
    check(empty($r['archived']) && preg_match('~^[a-zA-Z0-9_.-]+/[a-zA-Z0-9_.-]+$~D',$r['full_name']),'Choose an active repository.');
    return ['installation'=>$id,'repo'=>(int)$r['id'],'name'=>$r['full_name'],'private'=>(bool)$r['private']];
}

function manual_config(){
    if(!MANUAL_DELIVERY)return [];
    $c=opt('manual');
    return $c && $c['site']===site() && opt('gh_app')?$c:[];
}
function gh_config(){
    $m=manual_config();
    if($m)return $m['role']==='production' || $m['target']!==opt('target','') ? [] : $m;
    $c=opt('gh_config');
    return $c && opt('gh_app') && $c['site']===site() && $c['target']===opt('target','') ? $c : [];
}
function gh_api($c,$token,$method,$path,$data=null){
    return gh_request($method,'/repos/'.$c['name'].$path,$token,$data);
}
function gh_oid($id){
    check(is_string($id) && preg_match('/^[a-f0-9]{40}$/D',$id),'Invalid Git object. Check the repository.');
    return $id;
}
function gh_tip($c,$token,$branch){
    $branch=sb_branch($c,$branch);
    $ref=gh_api($c,$token,'GET','/git/ref/heads/'.rawurlencode($branch));
    check(($ref['ref']??'')==='refs/heads/'.$branch,'Select an existing release branch.');
    return gh_oid($ref['object']['sha']??null);
}
function gh_run($c,$token,$branch,$sha){
    if(isset($c['role'])){
        $verified=$branch==='staging' && $c['role']==='staging' && ($c['head']??null)===$sha;
        return ['status'=>$verified?'success':'Review on receiver','url'=>'https://github.com/'.$c['name'].'/commit/'.$sha];
    }
    $r=gh_api($c,$token,'GET','/actions/workflows/'.rawurlencode($c[$branch.'_workflow']).'/runs?branch='.sb_branch($c,$branch).'&event=push&head_sha='.$sha.'&per_page=1');
    $run=$r['workflow_runs'][0]??[];
    if(!$run)return ['status'=>'No matching push run','url'=>'https://github.com/'.$c['name'].'/actions'];
    check(($run['head_sha']??null)===$sha && ($run['head_branch']??null)===sb_branch($c,$branch) &&
        ($run['event']??null)==='push' && ($run['head_repository']['id']??null)===$c['repo'],'Wrong workflow run.');
    return ['status'=>$run['conclusion']??$run['status'],'url'=>'https://github.com/'.$c['name'].'/actions/runs/'.(int)$run['id']];
}
function gh_index($c,$token,$oid){
    $commit=gh_api($c,$token,'GET','/git/commits/'.$oid);
    $tree=gh_oid($commit['tree']['sha']??null);
    return gh_tree_index($c,$token,$tree);
}
function gh_tree_index($c,$token,$tree){
    $listing=gh_api($c,$token,'GET','/git/trees/'.gh_oid($tree).'?recursive=1');
    check(isset($listing['tree']) && empty($listing['truncated']),'The GitHub tree is too large to verify.');
    $files=[];
    foreach($listing['tree'] as $item){
        if(!str_starts_with($item['path'],'wp-content/'))continue;
        if($item['type']==='tree')continue;
        check($item['type']==='blob' && $item['mode']==='100644','Review executable files, links and submodules separately.');
        $files[substr($item['path'],11)]=gh_oid($item['sha']);
    }
    return [$tree,$files,array_column($listing['tree'],'path')];
}
function gh_sources(){
    $paths=code_paths();
    $root=get_stylesheet_directory();
    $iter=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS));
    foreach($iter as $file){
        if(!$file->isFile() || $file->isLink())continue;
        $name=str_replace('\\','/',substr($file->getPathname(),strlen($root)+1));
        if(preg_match('~(^|/)(\.|node_modules/|vendor/|cache/)~',$name))continue;
        $paths['themes/'.get_stylesheet().'/'.$name]=$file->getPathname();
    }
    $files=[];
    foreach($paths as $name=>$path){
        if(!preg_match('~^(?:themes/|mu-plugins/)[A-Za-z0-9_@+./-]+\.(?:php|css|js|mjs|html|twig|json|scss|txt)$~iD',$name)
            || str_contains($name,'..') || str_contains($name,'/.') || preg_match('~(^|/)(?:wp-config|secrets?|credentials?|auth|composer|package-lock|config-local)\.~i',$name))continue;
        $canonical=wp_normalize_path(realpath($path)?:'');
        check($canonical===wp_normalize_path(realpath(WP_CONTENT_DIR).'/'.$name) && !is_link($path),'Review linked or external code paths before pushing.');
        check(filesize($path)<=4194304,'A code file exceeds 4 MiB. Review it separately.');
        $files[$name]=$path;
    }
    ksort($files);
    return $files;
}
function gh_read($path){
    $data=file_get_contents($path);
    check($data!==false && !str_contains($data,"\0") && preg_match('//u',$data),'Git deployment supports UTF-8 text files only.');
    return str_replace("\r\n","\n",$data);
}
function gh_preview($c,$token){
    $branch=$c['stage'];
    $head=gh_tip($c,$token,$branch);
    [$base,$files,$pathsInRepo]=gh_index($c,$token,$head);
    if(isset($c['role']))automation_manual_guard($pathsInRepo,$branch);
    $source=$branch==='production'?gh_tip($c,$token,'staging'):$head;
    $tracked=$branch==='production'?gh_index($c,$token,$source)[1]:$files;
    $paths=gh_sources();
    $changed=[];$unknown=[];$missing=[];$different=[];
    foreach($paths as $name=>$path){
        if(!isset($tracked[$name])){$unknown[]=$name;continue;}
        $bytes=gh_read($path);
        check(!security_path($name),'Remove sensitive files from the managed paths.');
        security_scan($bytes);
        $oid=sha1('blob '.strlen($bytes)."\0".$bytes);
        if($branch==='production' && $tracked[$name]!==$oid)$different[]=$name;
        if(($files[$name]??null)!==$oid)$changed[$name]=$oid;
    }
    foreach($tracked as $name=>$id)if(!isset($paths[$name]) && ($branch==='staging' || ($files[$name]??null)!==$id))$missing[]=$name;
    if($branch==='production')$missing=array_merge($missing,array_keys(array_diff_key($files,$tracked)));
    return compact('head','base','source','changed','unknown','missing','different');
}
function gh_receipt($c,$old,$base,$new,$label,$count){
    $history=opt('gh_history');
    array_unshift($history,['origin'=>digest($c),'old'=>$old,'tree'=>$base,'new'=>$new,'label'=>$label,'date'=>gmdate('Y-m-d H:i'),'count'=>$count]);
    save('gh_history',array_slice($history,0,25));
    event($label.' '.substr($new,0,10).' on '.$c['stage']);
}
function gh_commit($c,$token,$head,$base,$tree,$label,$count){
    check($tree!==$base,'No code changes to deploy.');
    DeploymentRun::phase('Create commit',$count);
    $created=gh_api($c,$token,'POST','/git/commits',['message'=>'SiteBridge '.esc_html($label).' · '.$count.' files','tree'=>$tree,'parents'=>[$head]]);
    $new=gh_oid($created['sha']??null);
    check(gh_tip($c,$token,$c['stage'])===$head,'Branch changed during review. Scan again.');
    $ref=security_publish($c,static fn()=>gh_api($c,$token,'PATCH','/git/refs/heads/'.sb_branch($c,$c['stage']),['sha'=>$new,'force'=>false]));
    DeploymentRun::phase('Verification');
    check(($ref['object']['sha']??null)===$new,'Verify the branch on GitHub before retrying.');
    gh_receipt($c,$head,$base,$new,$label,$count);
    if(isset($c['role']))return 'Pushed '.substr($new,0,10).'. Open GitHub on the receiving site to review and pull.';
    return 'Submitted '.substr($new,0,10).' to '.$c['stage'].'. Check Actions for the deployment result.';
}

function workflow_plan($r,$stage,$branch=null){
    check(in_array($stage,['staging','production'],true),'Choose a release branch.');
    $token=gh_token($r['installation'],$r['repo']);
    $branch=$branch??$stage;
    check(preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,62}$/D',$branch),'Choose an existing release branch.');
    $head=gh_tip($r,$token,$branch);
    [$tree,$files,$existing]=gh_index($r,$token,$head);
    check(!in_array('.github/workflows/'.$stage.'.yml',$existing,true),'This workflow already exists. Review it in GitHub and connect it in the GitHub tab.');
    check($files && count($files)<=400 && !array_diff_key($files,gh_sources()),'Track only existing supported active theme and must-use plugin files under wp-content. For more than 400 files use a custom workflow.');
    $paths=[];
    foreach(array_keys($files) as $file){
        check(preg_match('~^(themes|mu-plugins)/[A-Za-z0-9_@+./-]+\.(php|css|js|mjs|html|twig|json|scss|txt)$~D',$file),'Unsupported path in release.');
        $paths[]='wp-content/'.$file;
    }
    $template=<<<'YAML'
name: SiteBridge __ENV__
on:
  push:
    branches: ['__BRANCH__']
permissions:
  contents: read
concurrency:
  group: sitebridge-__ENV__
  cancel-in-progress: false
jobs:
  deploy:
    runs-on: ubuntu-latest
    timeout-minutes: 12
    environment: __ENV__
    steps:
__ENABLE__      - uses: actions/checkout@v4
        with:
          persist-credentials: false
      - name: Check and package approved files
        run: |
          set -euo pipefail
          files=(
__FILES__
          )
          for file in "${files[@]}"; do
            test -f "$file" && test ! -L "$file" || exit 1
            if [[ "$file" == *.php ]]; then php -n -l "$file"; fi
          done
          git archive --format=tar HEAD -- "${files[@]}" > "$RUNNER_TEMP/release.tar"
      - name: Deploy and verify
        env:
          KEY: ${{ secrets.SITEBRIDGE_KEY }}
          HOSTS: ${{ secrets.SITEBRIDGE_KNOWN_HOSTS }}
          REMOTE: ${{ secrets.SITEBRIDGE_TARGET }}
          PORT: ${{ secrets.SITEBRIDGE_PORT }}
        run: |
          set -euo pipefail
          umask 077
          key="$RUNNER_TEMP/release-key"
          hosts="$RUNNER_TEMP/hosts"
          trap 'rm -f "$key" "$hosts"' EXIT
          printf '%s\n' "$KEY" > "$key"
          printf '%s\n' "$HOSTS" > "$hosts"
          ssh -T -i "$key" -p "${PORT:-22}" -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile="$hosts" -- "$REMOTE" sitebridge < "$RUNNER_TEMP/release.tar"

YAML;
    $guard=<<<'GATE'
      - name: Require staging automation opt-in
        env:
          ENABLED: ${{ vars.SITEBRIDGE_AUTO_STAGING }}
        run: |
          test "$ENABLED" = "true" || { echo "Set SITEBRIDGE_AUTO_STAGING to true in the staging environment after setup."; exit 1; }
GATE;
    $template=str_replace('__ENABLE__',$stage==='staging'?$guard."\n":'',$template);
    $yaml=str_replace(['__ENV__','__FILES__','__BRANCH__'],[$stage,"            '".implode("'\n            '",$paths)."'",$branch],$template);
    return compact('r','stage','branch','head','tree','paths','yaml');
}
function workflow_propose($input){
    check(!empty($input['confirm']),'Review the generated workflow first.');
    $r=gh_discover();
    $p=workflow_plan($r,$input['stage']??'',$input['branch']??null);
    check(hash_equals(digest($p),$input['ticket']??''),'Repository or files changed. Review again.');
    check(!empty($input['prepared']),'Confirm the external host and environment are ready.');
    $stage=$p['stage'];
    $branch='sitebridge-setup-'.$stage.'-'.substr(digest($p),0,10);
    $token=gh_token($r['installation'],$r['repo'],true,true);
    $tree=gh_api($r,$token,'POST','/git/trees',['base_tree'=>$p['tree'],'tree'=>[['path'=>'.github/workflows/'.$stage.'.yml','type'=>'blob','mode'=>'100644','content'=>$p['yaml']]]]);
    $commit=gh_api($r,$token,'POST','/git/commits',['tree'=>gh_oid($tree['sha']??''),'parents'=>[$p['head']],'message'=>'Review SiteBridge workflow for '.$stage]);
    $sha=gh_oid($commit['sha']??'');
    check(gh_tip($r,$token,$p['branch'])===$p['head'],'Release branch changed. Review again.');
    $ref=gh_api($r,$token,'POST','/git/refs',['ref'=>'refs/heads/'.$branch,'sha'=>$sha]);
    check(($ref['object']['sha']??null)===$sha,'Confirm the new branch on GitHub.');
    save('gh_proposal',['repo'=>$r['name'],'branch'=>$branch,'stage'=>$p['branch']]);
    event('Prepared workflow on '.$branch);
    return 'Review the new setup branch on GitHub. Remove Workflows write access after setup.';
}
function setup_page(){
    $scan=sb_scan();
    sb_cards($scan);
    if(gh_config()){
        $c=gh_config();
        box('Automatic code delivery',$c['name'].' → '.sb_branch($c,$c['stage']).' · '.$c[$c['stage'].'_workflow']);
        echo '<p>Push reviewed code from Changes → GitHub. Actions runs the workflow on the selected branch. Check its result before sending content. Plugin version requests require approval on the receiver.</p>';
        if($c['stage']==='staging')echo '<p>For workflows generated since 5.8, enable the staging environment variable <code>SITEBRIDGE_AUTO_STAGING</code> only after verifying the receiver, recovery plan and environment secrets. Set it to <code>true</code> to allow deployment on push.</p>';
        sb_link('github','Review changes',true);
        echo '<a class="button" href="'.esc_url('https://github.com/'.$c['name'].'/actions').'">View Actions</a></section>';
        return;
    }
    box('2 · Configure the server once','Use the Linux recovery kit or your hosting provider’s deployment system. The generated workflow requires the kit’s restricted SSH receiver, an exact file list, external backups and health checks.');
    echo '<p>In GitHub, protect the matching environment and limit it to its branch. Require approval for production. Set SITEBRIDGE_KEY, SITEBRIDGE_TARGET, SITEBRIDGE_KNOWN_HOSTS and optionally SITEBRIDGE_PORT there. Never enter SSH secrets here.</p></section>';
    echo '<section><h2>Enable staging after setup</h2><p>New staging workflows stop before checkout until you set the GitHub staging environment variable <code>SITEBRIDGE_AUTO_STAGING</code> to <code>true</code>. Disable manual pulls first. Existing workflows keep their current behavior.</p></section>';
    box('3 · Generate a GitHub Actions workflow','Skip this if you already have a deployment workflow. Install your private GitHub App on one repository first. Previewing reads the selected branch.');
    try{
        gh_ready();
        if(opt('gh_app')){
            $r=gh_discover();
            $proposal=opt('gh_proposal');
            if(($proposal['repo']??'')===$r['name'])echo '<p><a class="button button-primary" href="'.esc_url('https://github.com/'.$r['name'].'/compare/'.$proposal['stage'].'...'.$proposal['branch'].'?expand=1').'">Review setup branch on GitHub</a></p>';
            foreach(['staging'=>'staging','production'=>'main'] as $stage=>$default){
                echo '<form method="get" action="'.esc_url(admin_url('admin.php')).'"><input type="hidden" name="page" value="'.esc_attr(PAGE).'"><input type="hidden" name="tab" value="setup"><input type="hidden" name="preview" value="'.esc_attr($stage).'"><label>'.esc_html(ucfirst($stage)).' branch <input required name="branch" value="'.esc_attr($default).'" pattern="[A-Za-z0-9][A-Za-z0-9_\-]{0,62}"></label> <button class="button">Preview '.esc_html($stage).'.yml</button></form>';
            }
            if(isset($_GET['preview'])){
                $p=workflow_plan($r,sanitize_key(wp_unslash($_GET['preview'])),isset($_GET['branch'])?sanitize_text_field(wp_unslash($_GET['branch'])):null);
                echo '<h3>'.esc_html($r['name'].' / '.$p['branch'].' · '.substr($p['head'],0,10)).'</h3><p>Copy this list into the receiver configuration under files.</p><pre>'.esc_html(json($p['paths'])).'</pre><p>Review or copy .github/workflows/'.esc_html($p['stage']).'.yml</p><textarea readonly rows="12" class="large-text code" aria-label="Generated workflow">'.esc_textarea($p['yaml']).'</textarea>';
                echo '<p>For automatic creation, temporarily enable Workflows read and write in <a href="'.esc_url('https://github.com/settings/apps/'.opt('gh_app')['slug'].'/permissions').'">GitHub App permissions</a> and approve the installation update. This gives the app power to change workflows. Remove this permission afterwards. Alternatively copy the YAML into GitHub yourself.</p>';
                form('gh_propose','setup',digest($p));
                echo '<p><label><input type="checkbox" required name="prepared" value="1"> I configured the receiver, backup, health check and protected GitHub environment with its SSH secrets.</label></p>';
                echo '<input type="hidden" name="branch" value="'.esc_attr($p['branch']).'"><input type="hidden" name="stage" value="'.esc_attr($p['stage']).'"><label><input type="checkbox" required name="confirm" value="1"> Create a separate setup branch. Existing CI may run on new branches.</label><br>';
                submit('Create workflow for review');
            }
        }else echo '<a class="button button-primary" href="'.esc_url(admin_url_for('gitsettings')).'">Connect GitHub</a>';
    }catch(\Throwable $e){echo '<p>'.esc_html($e instanceof Notice?$e->getMessage():problem($e)).'</p>';}
    echo '</section>';
    box('4 · Test on staging','Merging the reviewed workflow into the release branch can deploy it immediately. Ensure the workflow is registered on the default branch too. Connect the repository in GitHub, then test a small change and verify the Actions run and the site.');
    echo '<p>For production, repeat from staging with a separate app and environment. Promote only after the staging run succeeds. Approve content separately in each receiving Notifications tab. Use Rollback on the sender for code and on the receiver for content.</p></section>';
}
function gh_execute($input){
    gh_ready();
    $action=$input['do'];
    if($action==='gh_propose'){
        check(!opt('manual'),'Keep automatic workflows separate from manual pulls.');
        return workflow_propose($input);
    }
    if($action==='gh_disconnect'){
        check(!opt('pull_journal') && (MANUAL_DELIVERY || !opt('pull_backup')),'Finish recovery and review existing restore points in the original edition before disconnecting.');
        check(!empty($input['confirm']),'Confirm disconnection.');
        forget('manual');forget('pull_backup');
        forget('gh_config');forget('gh_app');forget('gh_events');forget('gh_review');forget('automation_alerts');
        event('Local GitHub authorization removed.');
        return 'Local key removed. Uninstall or delete the app in GitHub to revoke access there.';
    }
    if($action==='gh_pair'){
        check((opt('gh_review')['expires']??0)<time(),'Cancel the pending code request before changing delivery settings.');
        check(empty(opt('gh_app')['readonly']) && !opt('manual'),'Use a sender app and disconnect manual mode before enabling automatic delivery.');
        $r=gh_discover();
        check(hash_equals(digest($r),$input['ticket']??'') && !empty($input['confirm']),'Repository selection changed or was not confirmed.');
        $stage=$input['stage']??'';
        check(in_array($stage,['staging','production'],true),'Choose a release destination.');
        check(!guide_profile() || guide_profile()['role']===($stage==='staging'?'local':'staging'),'Select the outgoing destination for your setup role.');
        $cfg=runner();
        check(!$cfg || $cfg['stage']===$stage,'This server is configured for a different deployment stage.');
        $c=$r+['site'=>site(),'target'=>opt('target',''),'stage'=>$stage,'branches'=>sb_branches($input)];
        $token=gh_token($c['installation'],$c['repo']);
        foreach(array_unique(['staging',$stage]) as $branch){
            $workflow=trim($input[$branch.'_workflow']??'');
            check(preg_match('/^[a-zA-Z0-9_-]+\.ya?ml$/D',$workflow),'Enter the workflow filename including .yml or .yaml.');
            $info=gh_api($c,$token,'GET','/actions/workflows/'.$workflow);
            check(($info['state']??'')==='active','Enable the selected GitHub workflow first.');
            gh_tip($c,$token,$branch);
            $c[$branch.'_workflow']=$workflow;
        }
        if($stage==='production')check($c['production_workflow']!==$c['staging_workflow'],'Use separate staging and production workflows.');
        if($c['target'])automation_destination($c,send('scan',[]));
        save('gh_config',$c);
        forget('gh_review');
        event('Connected GitHub repository for '.$stage);
        return 'Connected to '.$c['name'].' on '.sb_branch($c,$stage).'. Open Changes → GitHub to review code changes.';
    }
    $c=gh_config();
    check(!opt('pull_journal'),'Finish recovery first.');
    check($c && !empty($input['confirm']),'Review the destination and confirm the release.');
    check(!runner() || !busy(runner()),'Wait for your pending deployment.');
    if($action!=='gh_rollback'){
        check(!opt('recovery') && (opt('pending')['expires']??0)<time(),'Resolve incoming content first.');
        if($c['target']){
            $reply=send('scan',[]);
            automation_destination($c,$reply);
            check(!$reply['pending'] && !$reply['recovery'],'Review the destination Inbox or recovery first.');
        }
    }
    $token=gh_token($c['installation'],$c['repo'],true);
    if($action==='gh_rollback'){
        $last=opt('gh_history')[0]??[];
        check($last && $last['origin']===digest($c) && hash_equals(digest($last),$input['ticket']??'') && $last['label']!=='Rollback','Restore point changed.');
        $head=gh_tip($c,$token,$c['stage']);
        check($last['new']===$head,'New commits detected. Review them on GitHub before rollback.');
        if(isset($c['role']))automation_manual_guard(gh_index($c,$token,$head)[2],$c['stage']);
        elseif($c['target'])automation_destination($c,send('scan',[]));
        $current=gh_api($c,$token,'GET','/git/commits/'.$head);
        check(($current['parents'][0]['sha']??'')===$last['old'],'Release ancestry changed.');
        return gh_commit($c,$token,$head,gh_oid($current['tree']['sha']),$last['tree'],'Rollback',$last['count']);
    }
    check($action==='gh_push','Unknown GitHub action.');
    $p=gh_preview($c,$token);
    check(hash_equals(digest([$c,$p]),$input['ticket']??''),'The reviewed files or branch changed. Review again.');
    check(automation_may_push($c,$p),'Request approval from the designated code reviewer for these exact changes.');
    check($p['changed'] && !$p['missing'] && !$p['different'],'Resolve missing files or staging drift before deploying.');
    if($c['stage']==='production'){
        check(($input['production']??'')==='production','Type production to promote these files.');
        if(isset($c['role']))probe(site().'/');
        check(gh_run($c,$token,'staging',$p['source'])['status']==='success','The exact staging commit needs a successful workflow run.');
    }
    $paths=gh_sources();
    $entries=[];$total=0;
    foreach($p['changed'] as $name=>$oid){
        $entry=['path'=>'wp-content/'.$name,'mode'=>'100644','type'=>'blob'];
        if($c['stage']==='production')$entry['sha']=$oid;
        else{
            $data=gh_read($paths[$name]);
            security_scan($data);
            check(sha1('blob '.strlen($data)."\0".$data)===$oid,'Source changed during deployment.');
            check(($total+=strlen($data))<=6291456,'Split this change into smaller releases in Git.');
            $entry['content']=$data;
        }
        $entries[]=$entry;
    }
    $newTree=gh_api($c,$token,'POST','/git/trees',['base_tree'=>$p['base'],'tree'=>$entries]);
    if($c['stage']==='production')automation_production($c,$token,$p['source'],$newTree['sha']??null);
    $message=gh_commit($c,$token,$p['head'],$p['base'],gh_oid($newTree['sha']??null),'Release',count($entries));
    forget('gh_review');
    return $message;
}

function gh_panel($historyOnly=false){
    $c=gh_config();
    if(!$c || !gh_allowed())return;
    $label=sb_branch($c,$c['stage']);
    box('GitHub · '.$c['name'].' / '.$label);
    try{
        $token=gh_token($c['installation'],$c['repo']);
        $p=gh_preview($c,$token);
        $run=gh_run($c,$token,$c['stage'],$p['head']);
        echo '<p><code>'.esc_html(substr($p['head'],0,10)).'</code> · <a href="'.esc_url($run['url']).'" target="_blank" rel="noopener"> '.esc_html((isset($c['role'])?'Commit · ':'Actions · ').$run['status']).'</a></p>';
        $last=opt('gh_history')[0]??null;
        if(!$historyOnly){
            echo '<p><a class="button" href="'.esc_url('https://github.com/'.$c['name'].'/archive/'.$p['head'].'.zip').'"><span class="dashicons dashicons-download" aria-hidden="true"></span> Download ZIP</a> Downloads this commit for review. Local files and data stay unchanged.</p>';
            $blocked=$p['missing'] || $p['different'];
            if($p['missing'])echo '<p>Review missing or unsupported tracked files before deploying. '.esc_html(implode(', ',array_slice($p['missing'],0,10))).'</p>';
            if($p['different'])echo '<p>Staging differs from GitHub. '.esc_html(implode(', ',$p['different'])).'</p>';
            if($p['unknown'])echo '<details><summary>'.count($p['unknown']).' untracked files excluded</summary><p>'.esc_html(implode(', ',array_slice($p['unknown'],0,50))).'</p><p>Add files to the repository separately after review.</p></details>';
            if($p['changed']){
                echo '<h3>'.count($p['changed']).' changed files</h3><ul>';
                foreach($p['changed'] as $path=>$sha)echo '<li><code>'.esc_html($path).'</code></li>';
                echo '</ul>';
            }else echo '<p>No tracked code changes to push.</p>';
            if($c['stage']==='production'){
                $stageRun=gh_run($c,$token,'staging',$p['source']);
                echo '<p>Staging · <a href="'.esc_url($stageRun['url']).'">'.esc_html(substr($p['source'],0,10).' · '.$stageRun['status']).'</a></p>';
                $blocked=$blocked || $stageRun['status']!=='success';
            }
            if(!$c['private'])echo '<p><strong>Public repository. Pushed code will be visible to everyone.</strong></p>';
            if(!$blocked && $p['changed'] && !automation_may_push($c,$p)){
                if(security_can_review(get_current_user_id()) && count(security_reviewers())===1)echo '<p>A different administrator must request approval for this exact preview first.</p>';
                elseif((opt('gh_review')['expires']??0)>=time())sb_link('inbox','Review pending request');
                else{
                    form('auto_request','github',digest([$c,$p]));
                    submit('Request code approval',true);
                }
            }elseif(!$blocked && $p['changed']){
                form('gh_push','github',digest([$c,$p]));
                if($c['stage']==='production')echo '<p><label>Type production to confirm promotion <input type="text" required pattern="production" name="production"></label></p>';
                echo '<label><input type="checkbox" required name="confirm" value="1"> I reviewed these files and approve the '.esc_html($label).' branch update.</label><br>';
                submit('Push to '.$label);
            }else echo '<button class="button" disabled>Push to '.esc_html($label).'</button> '.($blocked?'Resolve the issues above first.':'No changes to deploy.');
        }
        if($last && $last['origin']===digest($c) && $last['new']===$p['head'] && $last['label']!=='Rollback'){
            if($last['label']==='Plugin version')echo '<p>Reverting Git changes only the branch record. Decline any pending request in Notifications or restore the installed plugin on the receiver.</p>';
            echo '<details class="sb-undo"><summary>Roll back Git to '.esc_html(substr($last['old'],0,10)).'</summary>';
            form('gh_rollback','history',digest($last));
            echo '<p><label><input type="checkbox" required name="confirm" value="1"> Create a new commit restoring the previous Git tree. Database records stay unchanged.</label></p>';
            submit('Roll back '.$label.' code',false,false);
            echo '</details>';
        }
    }catch(\Throwable $e){echo '<p>'.esc_html(problem($e)).'</p>';}
    if($historyOnly)foreach(opt('gh_history') as $entry)if($entry['origin']===digest($c))echo '<p>'.esc_html($entry['date'].' UTC · '.$entry['label'].' · '.substr($entry['new'],0,10)).'</p>';
    echo '</section>';
}
function gh_page(){
    box('GitHub connection',opt('gh_app')?'GitHub App authorized on this site.':'Authorize a private GitHub App on each site. Choose one website repository.');
    try{
        gh_ready();
        $app=opt('gh_app');
        if(!$app){
            if(!MANUAL_DELIVERY && (guide_profile()['role']??'')==='production'){
                echo '<p>Production receives code through your external workflow. Connect Standard for incoming content.</p></section>';
                return;
            }
            if(!MANUAL_DELIVERY)echo '<p>Create a private GitHub App on the sending site and install it on one private website repository. This sends site and callback URLs to GitHub and requests repository contents read/write, Actions read and metadata access. Configure an independent deployment workflow.</p>';
            else echo '<p>1. Create a private GitHub App using your GitHub account. This sends your site and admin callback URLs to GitHub.</p>
            <p>2. Install it on <strong>Only select repositories</strong> and select one repository. Local and staging request Contents read/write. Production only needs read access. Both read Actions and repository metadata.</p>
            <p>3. Return here and select Local, Staging or Production. Only Advanced needs a delivery workflow.</p>';
            $role=guide_profile()['role']??'';
            if($role){
                echo '<p>Setup role: <strong>'.esc_html(ucfirst($role)).'</strong></p>';
                gh_manifest($role==='production');
                sb_link('guide','Review setup');
            }else{
                gh_manifest();
                if(MANUAL_DELIVERY)gh_manifest(true);
            }
        }else{
            echo '<details '.(!gh_config() && !manual_config()?'open':'').'><summary>Manage GitHub access</summary>';
            echo '<p><a href="'.esc_url('https://github.com/apps/'.$app['slug'].'/installations/new').'">Install on one repository</a> · <a href="https://github.com/settings/installations">Manage GitHub access</a></p>';
            form('gh_disconnect','gitsettings');
            echo '<label><input type="checkbox" name="confirm" value="1" required> Remove the stored key and connection from this site.</label> ';
            submit('Disconnect',false,false);
            echo '</details></section>';
            if(!MANUAL_DELIVERY && (opt('manual') || !empty($app['readonly']))){
                echo '<p>Existing manual connection is paused. Resolve any recovery in the original edition before disconnecting.</p>';
                return;
            }
            if(manual_config()){
                automation_switch_panel(manual_config());
                echo '<p>Connected as <strong>'.esc_html(manual_config()['role']).'</strong> · '.esc_html(manual_config()['name'].' · '.sb_branch(manual_config(),'staging').' → '.sb_branch(manual_config(),'production')).'. Disconnect to change the role. Disconnecting removes the pull restore point.</p>';
                if(!gh_config() && manual_config()['role']!=='production')echo '<p>Your content destination changed. Reconfirm the site role after disconnecting, before your next push.</p>';
                return;
            }
            if(gh_config()){
                $c=gh_config();
                box('Advanced CI/CD connected',$c['name'].' · '.sb_branch($c,$c['stage']).' · '.$c[$c['stage'].'_workflow']);
                sb_link('github','Review push');sb_link('setup','Workflow details');
                echo '</section><section><details><summary>Change branches or workflow</summary>';
                $r=gh_discover();
            }else{
                $c=[];
                $r=gh_discover();
                if(MANUAL_DELIVERY && (guide_profile()['method']??'')!=='auto')manual_form($r);
                if(!empty($app['readonly']))return;
                echo '<section><details '.((guide_profile()['method']??'')==='auto'?'open':'').'><summary>Advanced · Automatic delivery through Actions</summary>';
            }
            echo '<h3>'.esc_html($r['name']).' · '.($r['private']?'Private':'Public').'</h3>';
            if($c)echo '<p>Connected to <b>'.esc_html(sb_branch($c,$c['stage'])).'</b>. <a href="'.esc_url(admin_url_for('overview')).'">View deployments</a></p>';
            form('gh_pair','gitsettings',digest($r));
            echo '<p><label>Sending from <select name="stage">';
            foreach(['local'=>['staging','Local → staging'],'staging'=>['production','Staging → production']] as $role=>[$stage,$label]){
                if(guide_profile() && guide_profile()['role']!==$role)continue;
                echo '<option value="'.esc_attr($stage).'" '.selected($c['stage']??'',$stage,false).'>'.esc_html($label).'</option>';
            }
            echo '</select></label></p>';
            sb_branch_inputs($c);
            foreach(['staging','production'] as $stage)echo '<p><label>'.esc_html(ucfirst($stage)).' workflow filename'.($stage==='production'?' (for production only)':'').'<br><input type="text" name="'.esc_attr($stage).'_workflow" value="'.esc_attr($c[$stage.'_workflow']??$stage.'.yml').'"></label></p>';
            echo '<p>Use protected staging and production branches with separate deployment workflows. Production requires a successful staging run. Check that the destination has external backups and a health check.</p>
            <label><input type="checkbox" name="confirm" required value="1"> I verified this repository and release destination.</label><br>';
            submit($c?'Save delivery settings':'Connect repository');
            echo '</details>';
        }
    }catch(\Throwable $e){echo '<p>'.esc_html($e instanceof Notice?$e->getMessage():problem($e)).'</p>';}
    echo '</section>';
}

function safe_recovery($backup){
    $entries=[];
    foreach($backup['entries'] as $id=>$entry){
        clean_post_cache($id);
        if($entry['before']===null && get_post_status($id)==='trash')continue;
        $current=record($id);
        if($entry['before']===$current){sync_restore($entry);continue;}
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
            foreach($current['acf']??[] as $key=>$field)
                check(in_array($field,[$start['acf'][$key]??null,$wanted['acf'][$key]??null],true),'New ACF edit detected.');
            foreach(META as $key)
                check(in_array($current['meta'][$key]??null,[$start['meta'][$key]??null,$wanted['meta'][$key]??null],true),'New metadata detected. Manual recovery required.');
        }
        $entries[$id]=$entry;
    }
    restore(['entries'=>$entries],true);
}
function envelope($action,$data) {
    $url=target();
    if(!in_array($action,['scan','status','reserve','release'],true))$data['sourceScan']=inventory();
    if ($action==='preview') {
        foreach($data['package']['rows'] as &$item) {
            $data['comparisons'][]=['type'=>$item['type'],'slug'=>$item['slug'],'fields'=>comparison_fields($item)];
            unset($item['acf']);
            $item['content']=$item['excerpt']=$item['title']='';
            $item['meta']=array_intersect_key($item['meta'],['_elementor_template_type'=>1]);
        }
        unset($item,$data['package']['uploads']);
    } elseif (in_array($action,['submit','file'],true)) {
        // Keep internal development addresses out of portable content.
        $origin=site();
        $uploads=$data['package']['uploads'];
        $rows=json($data['package']['rows']);
        foreach([$uploads=>'{{sitebridge_uploads}}',$origin=>'{{sitebridge_home}}'] as $src=>$token) {
            check($src!=='' && !str_contains($rows,$token),'Invalid or reserved source URL.');
            $data['package']['rows']=sync_urls($data['package']['rows'],[$src=>$token,str_replace('/','\/',$src)=>$token]);
        }
        $encoded=json($data['package']['rows']);
        check(!str_contains($encoded,$origin) && !str_contains($encoded,str_replace('/','\\/',$origin)),'An unsupported field contains the source URL. Review before sending.');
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
        $reason=match($code){409=>'Refresh Home. Check destination Diagnostics for conflicts or pending updates.',401,403=>'Check trusted source, public key and server clocks.',413=>'Reduce media size or check the server request limit.',404=>'Check the destination URL and plugin activation.',default=>'Check destination diagnostics and pending changes.'};
        throw new Notice(esc_html("Destination returned HTTP $code. $reason"));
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
    if(!empty($row['acf']))$parts['ACF']=$row['acf'];
    if ($parts['Elementor layout']!=='') {
        $decoded=json_decode($parts['Elementor layout']);
        if (json_last_error()===JSON_ERROR_NONE) $parts['Elementor layout']=$decoded;
    }
    $out=[];
    foreach($parts as $name=>$value){
        $raw=json($value);
        if(!$portable){
            $urls=[];
            foreach([wp_get_upload_dir()['baseurl']=>'{{sitebridge_uploads}}',site()=>'{{sitebridge_home}}'] as $url=>$token){
                $urls[$url]=$token;
                $urls[str_replace('/','\/',$url)]=$token;
            }
            if($name!=='Elementor layout' && (is_array($value) || is_string($value)))$raw=json(sync_urls($value,$urls));
            else $raw=strtr($raw,$urls);
        }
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
// Use separate fingerprints because media IDs may differ after import.
function sync_key($row) {
    return 'sync_'.digest([site(),opt('trust'),ref($row)]);
}
function sync_delta($row,$incoming,$current,$id) {
    $base=opt(sync_key($row));
    $different=array_keys(array_diff_assoc($incoming,$current));
    $source=$destination=[];
    if($base){
        $source=array_keys(array_diff_assoc($incoming,$base['source']));
        $destination=array_keys(array_diff_assoc($base['destination'],$current));
        // Ignore unchanged remapped values, but flag a replaced or deleted record.
        $different=array_values(array_intersect($different,array_merge($source,$destination)));
        if($base['id']!==$id){
            $destination[]='Record identity';
            $different[]='Record identity';
        }
    }
    $risk=array_values(array_intersect($destination,$different));
    return ['fields'=>$different,'source'=>$source,'destination'=>$risk,'known'=>(bool)$base];
}
function sync_review($pkg,$state,$decisions=null) {
    $reviews=[];
    foreach($pkg['rows'] as $i=>$row){
        $id=$state['items'][$i]['id'];
        $current=$id?comparison_fields(record($id)):[];
        $incoming=comparison_fields($row,$pkg['uploads']==='{{sitebridge_uploads}}');
        $delta=sync_delta($row,$incoming,$current,$id);
        if($decisions!==null && $delta['destination']){
            check(($decisions[$i]??'')===digest([$state['items'][$i],$delta]),'Review destination edits and explicitly choose the incoming record or discard this transfer.');
        }
        $reviews[$i]=$delta;
    }
    return $reviews;
}
function sync_summary($delta) {
    if(!$delta['known'])return 'First comparison. Review all differences.';
    $label=$delta['source']?'Source edits include '.implode(', ',$delta['source']).'.':'No new source edits.';
    if($delta['destination'])$label.=' At risk on destination: '.implode(', ',$delta['destination']).'.';
    return $label;
}
function sync_restore($entry) {
    if(!isset($entry['sync']))return;
    [$key,$previous]=$entry['sync'];
    if($previous)save($key,$previous);
    else forget($key);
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
        check(is_array($q['fields']??null) && in_array(count($q['fields']),[7,8],true),'Invalid comparison fields.');
        try {
            $id=locate($q);
            $key=ref($q);
            $current=$id?comparison_fields(record($id)):[];
            $delta=sync_delta($q,$q['fields'],$current,$id);
            $changed=$delta['fields'];
            $samePending=isset($waiting[$key]) && $waiting[$key]===$q['fields'];
            $state=$samePending?'waiting':(isset($waiting[$key])?'newer':(!$id?'new':($changed?'different':'same')));
            if($state==='different' && ($unapplied[$key]??'')===digest($q['fields']))$state='unapplied';
            if($delta['destination'] && !$samePending)$state=$delta['source']?'both':'destination';
            $out[]=['state'=>$state]+$delta;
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
    $counts=['changes'=>0,'send'=>count($rows),'waiting'=>0,'conflicts'=>0];
    foreach($rows as $id=>&$info) {
        $status=$remote[$id]['state']??'offline';
        $info['conflict']=in_array($status,['blocked','newer','both','destination'],true) || ($status==='different' && $info['local']==='Unchanged');
        if($info['conflict'])++$counts['conflicts'];
        $info['state']=match($status) {
            'same'=>'In sync','new'=>'New','unapplied'=>'Not applied','waiting'=>'Awaiting approval','newer'=>'Changed since submission',
            'both'=>'Both sites edited','destination'=>'Destination edited',
            'blocked'=>'Check permalink or template',
            'different'=>$info['local']==='Unchanged'?'Destination differs':'Modified',
            default=>$info['local']==='Unchanged'?'Last sent':$info['local']
        };
        $info['reason']=in_array($status,['different','newer','unapplied'],true)?implode(', ',$remote[$id]['fields']):'';
        if(in_array($status,['both','destination'],true))$info['reason']=sync_summary($remote[$id]);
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
    $acf=sync_acf($id);
    return ($acf?['acf'=>$acf]:[])+['type'=>$p->post_type,'slug'=>$p->post_name,'title'=>$p->post_title,'content'=>$p->post_content,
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
    if (!$id) check(in_array($row['type'],['post','page'],true),'Create the matching product, block menu, pattern or Elementor template on the destination first.');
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
        array_walk_recursive($r,static function($v){if(is_string($v))security_scan($v);});
        check(locate($r)===$id,'Source permalink mismatch.');
        $refs=[];
        if(has_blocks($r['content'])){
            $blocks=parse_blocks($r['content']);
            sync_blocks($blocks,$media,$refs);
        }
        sync_templates(json_decode($r['meta']['_elementor_data']??''),$refs);
        if($refs)$r['refs']=$refs;
        foreach($r['acf']??[] as $field)if(in_array($field['type'],['image','file'],true))sync_attachment($field['value'],$media);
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
    $seen=[];
    foreach($pkg['rows'] as $r) {
        shape($r);
        check(!isset($seen[ref($r)]),'Duplicate record in transfer.');
        $seen[ref($r)]=true;
        $id=locate($r);
        $current=$id?record($id):null;
        if ($id && $r['type']==='elementor_library') {
            check(($r['meta']['_elementor_template_type']??'')===($current['meta']['_elementor_template_type']??''),'Template types do not match.');
            check(($r['meta']['_elementor_template_type']??'')!=='kit','Global kits require separate review.');
        }
        if(isset($pkg['uploads']))sync_acf_check($id,$r);
        $item=['id'=>$id,'hash'=>digest($current)];
        if(isset($r['refs']))$item['refs']=sync_resolve($r['refs']);
        $result['items'][]=$item;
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
            check(!isset($data['display']),'Unexpected display data.');
            if(!$offline && in_array($msg['action'],['reserve','release'],true))return security_lease($msg['action'],$data['token']??'');
            if(!in_array($msg['action'],['scan','status'],true))security_idle();
            if(!$offline && $msg['action']==='software')return sb_receive_offer($data);
            if (!$offline && $msg['action']==='status')return comparison_status($data['items']??null);
            if(!$offline && $msg['action']==='scan')return ['ok'=>true,'inventory'=>inventory(),'delivery'=>opt('manual')?'manual':'external','pending'=>(opt('pending')['expires']??0)>=time(),'recovery'=>(bool)(opt('lease') || opt('interrupted') || opt('recovery') || opt('display_journal') || opt('pull_journal') || opt('plugin_journal') || opt('replace_pending'))];
            check(!opt('recovery') && !opt('display_journal'),'Resolve recovery in Rollback first.');
            $here=inventory();
            preflight($data['sourceScan']??[],$here);
            $data['destinationScan']=digest($here);
            if(!$offline && $msg['action']==='display')return display_queue($data,$msg['nonce']);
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
            if ($msg['action']==='preview') {global $wpdb;return ['ok'=>true,'state'=>$state,'comparisons'=>comparison_status($data['comparisons']??[])['statuses'],'environment'=>$environment,'runtime'=>[PHP_VERSION,$wpdb->db_version(),get_bloginfo('version')]];}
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
            $fp=local_stream($path,'xb');
            try{$written=$fp->fwrite($bytes);if(!$fp->fflush())$written=false;}
            finally{unset($fp);}
            if ($written!==strlen($bytes)) {wp_delete_file($path); throw new Notice('Incomplete file write.');}
            check(local_permissions($path,0644) && hash_file('sha256',$path)===$a['hash'],'Verify upload permissions and content.');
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
function translate_content($value,$from,$uploads,$map) {
    if (is_array($value)) {
        if (isset($value['url'],$value['id']) && is_numeric($value['id']) && isset($map[$value['id']])) $value['id']=$map[$value['id']];
        foreach ($value as $key=>$item) $value[$key]=translate_content($item,$from,$uploads,$map);
    } elseif (is_string($value)) {
        if(is_serialized($value))return copy_replace($value,[$uploads=>wp_get_upload_dir()['baseurl'],$from=>site()]);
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
    $refs=sync_resolve($r['refs']??[]);
    unset($r['refs']);
    $raw=$r['meta']['_elementor_data']??'';
    $r=translate_content($r,$from,$pkg['uploads'],$map);
    if(has_blocks($r['content'])){
        $blocks=parse_blocks($r['content']);
        if(sync_blocks($blocks,$map,$refs,true))$r['content']=serialize_blocks($blocks);
    }
    foreach($r['acf']??[] as $key=>$field){
        if(in_array($field['type'],['image','file'],true) && $field['value']){
            check(isset($map[$field['value']]),'Unmapped ACF attachment.');
            $r['acf'][$key]['value']=(string)$map[$field['value']];
        }
    }
    if ($raw!=='') {
        $raw=str_replace('\/','/',$raw);
        $raw=translate_content($raw,$from,$pkg['uploads'],$map);
        $nodes=json_decode($raw,false,512,JSON_THROW_ON_ERROR);
        if(sync_templates($nodes,$refs,true))$raw=json($nodes);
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
    sync_acf_check($id,$r);
    $fields=['ID'=>$id,'post_title'=>$r['title'],'post_content'=>$r['content'],'post_excerpt'=>$r['excerpt']];
    $result=wp_update_post(wp_slash($fields),true);
    check(!is_wp_error($result) && $result===$id,'WordPress could not save the item.');
    foreach($r['acf']??[] as $field)update_post_meta($id,$field['name'],wp_slash($field['value']));
    foreach(META as $key) {
        if(array_key_exists($key,$r['meta']))update_post_meta($id,$key,wp_slash($r['meta'][$key]));
        elseif($restore || $key==='_thumbnail_id')delete_post_meta($id,$key);
    }
    foreach(['_elementor_css','_elementor_element_cache','_elementor_page_assets'] as $key)delete_post_meta($id,$key);
    clean_post_cache($id);
    $now=record($id);
    check(($now['acf']??[])===($r['acf']??[]),'ACF verification failed.');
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
        sync_restore($entry);
    }
    purge();
}
function apply_release($ticket,$reviewed=false,$decisions=[]) {
    $d=opt('pending');
    check(!isset($d['display']) && !opt('display_journal'),'Finish the display change separately.');
    check((opt('trust')['host']??'')===site() && $d && hash_equals($d['ticket'],$ticket) && $d['expires']>=time() && ($d['source']=== (opt('trust')['from']??'')),'Release expired or disconnected.');
    $plan=pending_plan($d);
    check(!$plan['review'] || $reviewed,'Review environment differences first.');
    $pkg=$d['package'];
    check(inspect($pkg)===$d['state'],'Content changed after preview. Discard and preview again.');
    sync_review($pkg,$d['state'],(array)$decisions);
    DeploymentRun::phase('Backup',count($pkg['rows']));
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
    backup_before('apply');
    health_pages($backup['entries']);
    pending_plan($d);
    check(inspect($pkg)===$d['state'],'Destination changed during health checks. Preview again.');
    DeploymentRun::phase('Prepare media');
    $map=import_media($pkg);
    check(inspect($pkg)['items']===$d['state']['items'],'Linked records changed during media import. Preview again.');
    $touched=[];
    try {
        DeploymentRun::phase('Apply content');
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
            $key=sync_key($row);
            $backup['entries'][$id]['sync']=[$key,opt($key)];
            $touched[$id]=$backup['entries'][$id]+['wanted'=>$r];
            save('recovery',['site'=>site(),'entries'=>$touched]);
            write_row($id,$r);
            unset($backup['entries'][$id]['start']);
            $touched[$id]=$backup['entries'][$id]+['after'=>digest(record($id))];
            $backup['entries'][$id]=$touched[$id];
            save('recovery',['site'=>site(),'entries'=>$touched]);
        }
        purge();
        DeploymentRun::phase('Verification');
        health_pages($touched);
        foreach($pkg['rows'] as $row){
            $id=locate($row);
            clean_post_cache($id);
            $now=record($id);
            check(isset($touched[$id]) && digest($now)===$touched[$id]['after'],'Content changed during verification.');
            save(sync_key($row),['id'=>$id,'source'=>comparison_fields($row,$pkg['uploads']==='{{sitebridge_uploads}}'),'destination'=>comparison_fields($now)]);
        }
        $history=opt('history');
        array_unshift($history,$backup);
        save('history',array_slice($history,0,5));
    } catch(\Throwable $e) {
        problem($e);
        try {
            DeploymentRun::phase('Recovery');
            safe_recovery(['entries'=>$touched]);
        }catch(\Throwable $recoveryError){
            problem($recoveryError);
            throw new Notice('Automatic recovery stopped. Check History and Diagnostics before retrying.');
        }
        forget('recovery');
        DeploymentRun::phase('Recovered');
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
    if(str_starts_with($action,'display_'))return display_action($input);
    if(str_starts_with($action,'auto_'))return automation_action($input);
    if(str_starts_with($action,'backup_'))return backup_action($input);
    if($action==='guide_save')return guide_save($input);
    if(in_array($action,['pair_request','pair_decide'],true))return sb_pair_action($input);
    if(in_array($action,['software_send','software_receive','software_undo'],true))return sb_software_action($input);
    if(!MANUAL_DELIVERY && in_array($action,['manual_pair','pull_apply','pull_undo'],true))
        throw new Notice('Manual code delivery is unavailable in this edition.');
    if($action==='manual_pair')return manual_pair($input);
    if($action==='refresh_software'){
        gh_ready();
        delete_site_transient('update_plugins');wp_update_plugins();
        return 'WordPress checked for available plugin releases.';
    }
    if(in_array($action,['pull_apply','pull_undo'],true))return pull_execute($input);
    if($action==='site_undo')return replace_undo($input);
    if($action==='copy_restore')return copy_restore($input);
    if(str_starts_with($action,'gh_'))return gh_execute($input);

    if ($action==='target') {
        $url=untrailingslashit(trim($input['target']));
        $parts=wp_parse_url($url);
        check($url==='' || (str_starts_with($url,'https://') && !isset($parts['user']) && !isset($parts['query']) && !isset($parts['fragment']) && wp_http_validate_url($url) && $url!==site()),'Use a different public HTTPS WordPress home URL.');
        if(!$url)forget('requested');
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
        forget('offers');forget('trust');forget('pending');event('Source revoked.');
        return 'Incoming transfers disabled.';
    }
    if ($action==='upload') {
        $file=file_get_contents(uploaded_path('release',MAX_BODY+129),false,null,0,MAX_BODY+130);
        check(is_string($file) && strlen($file)>129 && strlen($file)<=MAX_BODY+129 && $file[128]==="\n",'Invalid signed release.');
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
        $reply=send('preview',['package'=>$pkg]);
        $state=$reply['state'];
        check(count($state['files'])===count($pkg['media']) && count($state['items'])===count($ids),'Unexpected preview.');
        $bytes=0;
        foreach($pkg['media'] as $i=>$file) if(!$state['files'][$i]) $bytes+=$file['size'];
        $preview=['comparisons'=>$reply['comparisons']??[],'bytes'=>$bytes,'ids'=>$ids,'state'=>$state,'hash'=>digest($pkg),'url'=>target(),'expires'=>time()+900,'ticket'=>bin2hex(random_bytes(16))];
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
        DeploymentRun::phase('Send for approval',count($review['ids']));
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
    if ($action==='clear') {forget('log');forget('timeline');return 'Log and timeline cleared.';}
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
    check(!opt('recovery'),'Resolve the interrupted deployment in Rollback first.');
    if ($action==='apply') {
        apply_release($input['ticket'],!empty($input['reviewed']),$input['resolve']??[]);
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
add_action('admin_init',static function(){
    if(($GLOBALS['pagenow']??'')==='tools.php' && sanitize_key(wp_unslash($_GET['page']??''))===PAGE && admin_ok()){
        $url=admin_url_for(sanitize_key(wp_unslash($_GET['tab']??'overview')));
        if(sanitize_key(wp_unslash($_GET['restore']??''))==='replace')$url=add_query_arg('restore','replace',$url);
        wp_safe_redirect($url);exit;
    }
});
function admin_url_for($tab) { return admin_url('admin.php?page='.PAGE.'&tab='.$tab); }
add_action('admin_post_sbd_manage',static function(){
    if (!admin_ok())wp_die('Access denied.',403);
    check_admin_referer('sbd_manage');
    if(sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD']??''))!=='post')wp_die('POST required.',405);
    diagnostics();
    $input=wp_unslash($_POST);
    $tab=sanitize_key($input['tab']??'send');
    if(($input['do']??'')==='backup_download'){
        try{backup_download($input);}catch(\Throwable $e){wp_die(esc_html(problem($e)));}
    }
    if(($input['do']??'')==='copy_download'){
        try{copy_download($input);}catch(\Throwable $e){wp_die(esc_html(problem($e)));}
    }
    if(isset($input['download'])) {
        try {
            $pkg=lock_call(static function()use($input){
                $package=[];
                security_export('file_export',static function()use($input,&$package){
                    $package=build(array_values(array_unique(array_map('absint',$input['ids']??[]))));
                });
                return $package;
            });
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
            $attachment=new \SplTempFileObject(0);
            check($attachment->fwrite($sig."\n")===129 && $attachment->fwrite($body)===strlen($body)
                && $attachment->fflush() && $attachment->fseek(0)===0,'Unable to prepare signed release.');
            send_attachment($attachment,129+strlen($body),'sbd');
        } catch(\Throwable $e){wp_die(esc_html(problem($e)));}
    }
    $level=ob_get_level();
    ob_start();
    try {
        require_once ABSPATH.'wp-admin/includes/post.php';
        $msg=lock_call(static fn()=>security_execute($input));
        $error=false;
    } catch(\Throwable $e){$msg=problem($e);$error=true;}
    while(ob_get_level()>$level)ob_end_clean();
    if(!$error && in_array($input['do']??'',['copy_restore','site_undo'],true))wp_die(esc_html($msg).' <a href="'.esc_url(wp_login_url()).'">Sign in</a>','Site restored',['response'=>200]);
    set_transient('sbd_flash_'.get_current_user_id(),[$msg,$error],120);
    $redirect=admin_url_for($tab);
    if($tab==='copy' && ($input['method']??'')==='replace')$redirect=add_query_arg('restore','replace',$redirect);
    if(!empty($input['sbd_progress']) && isset(DeploymentRun::ACTIONS[$input['do']??'']))
        wp_send_json_success(['redirect'=>wp_validate_redirect($redirect,admin_url_for('overview'))]);
    wp_safe_redirect($redirect);exit;
});
add_filter('submenu_file',static function($selected){
    if(sanitize_key(wp_unslash($_GET['page']??''))!==PAGE)return $selected;
    foreach(sb_navigation() as $key=>$item)if(in_array(sanitize_key(wp_unslash($_GET['tab']??'overview')),$item[1],true))
        return $key==='overview'?PAGE:'admin.php?page='.PAGE.'&tab='.$key;
    return $selected;
});
add_action('admin_menu',static function(){
    if(!admin_ok())return;
    $notifications=(int)((opt('gh_review')['expires']??0)>=time())+count(sb_invites())+count(sb_offers())+(int)((opt('pending')['expires']??0)>time());
    $label='SiteBridge'.($notifications?' <span class="awaiting-mod">'.$notifications.'</span>':'');
    add_menu_page('SiteBridge',$label,'manage_options',PAGE,__NAMESPACE__.'\\screen','dashicons-randomize',81);
    add_submenu_page(PAGE,'SiteBridge','Home','manage_options',PAGE,__NAMESPACE__.'\\screen');
    foreach(sb_navigation() as $key=>$entry)if($key!=='overview')
        add_submenu_page(PAGE,$entry[0],$entry[0],'manage_options','admin.php?page='.PAGE.'&tab='.$key);
});
function form($action,$tab,$ticket='') {
    echo '<form method="post" enctype="multipart/form-data" action="'.esc_url(admin_url('admin-post.php')).'">';
    wp_nonce_field('sbd_manage');
    security_field($action);
    foreach(['action'=>'sbd_manage','do'=>$action,'tab'=>$tab,'ticket'=>$ticket] as $name=>$value)echo '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr($value).'">';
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
    $tabs=['backups'=>'Backups','guide'=>'Setup guide','copy'=>'Import site','export'=>'Export site','checks'=>'Environment','overview'=>'Home','setup'=>'CI/CD','github'=>'GitHub','changes'=>'Summary','content'=>'Content','plugins'=>'Software','database'=>'Database','send'=>'All content','waiting'=>'Sent','inbox'=>'Notifications','history'=>'Rollback','connections'=>'Standard','gitsettings'=>'GitHub','sites'=>'Sites','security'=>'Security and audit','log'=>'Diagnostics'];
    $tab=sanitize_key(wp_unslash($_GET['tab']??'overview'));
    if(!isset($tabs[$tab]))$tab='overview';
    $pending=opt('pending');
    if(($pending['expires']??0)<time())$pending=[];
    $target=opt('target','');$trust=opt('trust');
    $catalog=$counts=[];$warning='';
    $scan=['diff'=>array_fill_keys(['core','plugins','db','settings','schema','code'],[]),'updates'=>[],'connected'=>false,'error'=>''];
    if(in_array($tab,['overview','guide','checks','setup','changes','plugins','database','content','send','waiting','connections','github'],true)){
        $scan=sb_scan();
        if($target && in_array($tab,['overview','content','changes','send','waiting'],true)){
            [$catalog,$counts,$warning]=change_list($target);
            set_transient('sbd_counts_'.get_current_user_id(),[site(),$target,$warning?[]:$counts],120);
        }else{
            $recent=get_transient('sbd_counts_'.get_current_user_id());
            if($recent && $recent[0]===site() && $recent[1]===$target)$counts=$recent[2];
        }
    }
    if(in_array($tab,['overview','changes','inbox'],true)){
        $scan['branch']=sb_branch_status();
    }
    if($warning || !$scan['connected'])unset($counts['changes'],$counts['waiting']);
    $badges=sb_totals($scan)+['content'=>$counts['changes']??0,'waiting'=>$counts['waiting']??0,'send'=>$counts['send']??0];
    $badges['changes']=$badges['plugins']+$badges['database']+$badges['github']+$badges['content'];
    $badgeKey='sbd_badges_'.get_current_user_id();
    if(in_array($tab,['overview','changes'],true))set_transient($badgeKey,$badges['changes'],120);
    elseif(!in_array($tab,['checks','setup','plugins','database','content','send','waiting','connections','github'],true))$badges['changes']=(int)get_transient($badgeKey);
    $badges['inbox']=(int)((opt('gh_review')['expires']??0)>=time())+(int)!empty($scan['branch']['incoming'])+count(sb_invites())+count(sb_offers())+(int)(bool)$pending;
    echo '<div class="wrap sbd"><h1 class="screen-reader-text">SiteBridge</h1><style>
    .sbd{max-width:1080px}.sbd header{margin:18px 0;background:#142c3d;color:#fff;padding:24px;border-radius:10px;display:flex;justify-content:space-between;gap:16px;flex-wrap:wrap;overflow-wrap:anywhere}.sbd header small{display:block;color:#9dded2;letter-spacing:1.4px;margin-bottom:9px}.sbd header b{font-size:16px}
    .sbd section{background:white;border:1px solid #dce1e5;border-radius:9px;padding:22px;margin:16px 0;overflow-wrap:anywhere}.sbd section h2{margin:0 0 14px;font-size:17px}.sbd nav{display:flex;flex-wrap:wrap;gap:18px;border-bottom:1px solid #ccd4da}.sbd nav a{padding:10px 0;text-decoration:none;font-weight:600;color:#475866}.sbd nav a.active{color:#006c62;border-bottom:3px solid #087c70}.sbd code{overflow-wrap:anywhere}.sbd .button-primary{background:#006c62;border-color:#006c62}.sbd .list{max-height:420px;overflow:auto;margin:16px 0}.sbd td,.sbd th{overflow-wrap:anywhere}.sbd .button{margin-top:10px}.sbd input[type=text],.sbd input[type=url]{max-width:100%;width:660px}.sbd summary{cursor:pointer;padding:10px 0}.sbd pre{white-space:pre-wrap;max-height:300px;overflow:auto}
.sbd{max-width:1180px;--ink:#142c3d;--green:#006c62;color:var(--ink)}
.sbd header{background:linear-gradient(115deg,#11293d,#075d59);box-shadow:0 4px 12px #102f4010}
.sbd nav{gap:5px;border:none;margin-bottom:16px}.sbd nav a{border-radius:6px;padding:9px 12px}.sbd nav a.active,.sbd nav a:hover{background:#d4ede9;color:#064e49;border:0}
.sbd .sb-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,250px),1fr));gap:14px}
.sbd .sb-order{margin:12px 0;list-style:none;padding:0}
.sbd .sb-order li{background:#fff;border:1px solid #cfdee0;border-radius:12px;padding:16px;min-width:0}
.sbd .sb-order a{display:block;text-decoration:none;color:#105c59;font-size:16px}
.sbd .sb-order span{display:block;font-size:13px;margin-top:8px}
.sbd .sb-order p{margin:6px 0 0;color:#465e70}
.sbd .sb-recovery dd{margin:4px 0 12px}
.sbd .sb-grid section{display:flex;flex-direction:column;align-items:flex-start;margin:0;box-shadow:0 3px 7px #122a3908;min-width:0}
.sbd .sb-grid small{color:var(--green);font-size:11px;letter-spacing:1.3px;font-weight:700}
.sbd .sb-grid h2{font-size:21px;margin:14px 0 0;line-height:1.25}
.sbd .sb-grid p{flex:1;color:#486073;margin:9px 0 16px}
.sbd .button,.sbd .sb-undo summary{border-radius:6px;padding:5px 13px;font-weight:600;white-space:normal;height:auto}
.sbd .button:not(.button-primary),.sbd .sb-undo summary{background:#f6fafb;border:1px solid #b0c8cc;color:#154959}
.sbd .button:hover:not(:disabled){background:#084d4b;color:white;border-color:#084d4b}
.sbd .dashicons{vertical-align:middle;margin-right:5px;font-size:17px}
.sbd .sb-tools{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap;margin:6px 0 16px;color:#425768}
.sbd .sb-undo summary{width:fit-content;margin:14px 0;padding:10px 14px}
.sbd #sb-code{scroll-margin-top:60px}.sbd .sb-grid .button{margin-top:0}
.sbd table{table-layout:fixed}.sbd .list table{table-layout:auto}
@media(max-width:600px){.sbd section,.sbd header{padding:15px}.sbd nav a{padding:8px}.sbd section{overflow:auto}}</style>';
    workspace_nav($tab,$tabs,$badges);
    if(in_array($tab,['overview','changes','github','plugins','inbox','history','content','send'],true))sb_progress_script();
    $flash='sbd_flash_'.get_current_user_id();
    if($f=get_transient($flash)){delete_transient($flash);echo '<div class="notice inline notice-'.($f[1]?'error':'success').'"><p>'.esc_html($f[0]).'</p></div>';}
    if($tab==='gitsettings')automation_settings();
    if($tab==='inbox')automation_inbox();
    if($tab==='guide')guide_screen($scan);
    elseif($tab==='setup'){
        if(manual_config()){sb_cards($scan);box('Manual pulls enabled','To enable automatic delivery, change the delivery method in GitHub settings first.');sb_link('gitsettings','GitHub settings');echo '</section>';}
        else setup_page();
    }
    elseif($tab==='copy')copy_page();
    elseif($tab==='export')sb_export_page();
    elseif($tab==='backups')backup_panel();
    elseif($tab==='overview')sb_home($scan,$counts,$pending,$warning,$catalog);
    elseif($tab==='changes'){
        sb_changes($scan,$warning?[]:$counts);
        sb_branch_notice($scan);
        sb_software($scan);
        if($counts['changes']??0)sb_link('content','Review content',true);
        if($warning)echo '<p>'.esc_html($warning).'</p>';
    }
    elseif($tab==='plugins')sb_software($scan);
    elseif(in_array($tab,['checks','database'],true))sb_environment($scan,$tab);
    elseif($tab==='connections')sb_settings($scan);
    elseif($tab==='gitsettings')gh_page();
    elseif($tab==='github'){
        if(opt('pull_journal'))echo '<p>Resolve the interrupted pull in Rollback first.</p>';
        elseif(MANUAL_DELIVERY)pull_panel(manual_config());
        if(gh_config() && !opt('pull_journal'))gh_panel();
        if(!gh_config() && !manual_config())sb_link('gitsettings','Configure GitHub',true);
        if($scan['updates'] || sb_offers())sb_software($scan);
    }
    elseif(in_array($tab,['content','send','waiting'],true)){
        if($warning)echo '<div class="notice inline notice-warning"><p>'.esc_html($warning).'</p></div>';
        $review=opt('review_'.get_current_user_id());
        if ($tab!=='waiting' && $review && $review['expires']>=time() && $review['url']===$target) {
            box('Review transfer to '.$target,'Existing items keep their publication status. New pages and posts arrive as drafts. Destination approval is required.');
            foreach ($review['ids'] as $i=>$id) {
                $delta=$review['comparisons'][$i]??[];
                echo '<p><strong>'.esc_html(get_the_title($id)).'</strong> · '.($review['state']['items'][$i]['id']?'Update':'Create draft');
                if(isset($delta['known']))echo '<br>'.esc_html(sync_summary($delta)).'<br>Differences · '.esc_html(implode(', ',$delta['fields'])?:'None');
                echo '</p>';
            }
            echo '<p>'.count(array_filter($review['state']['files'])).' media files already present · '.count(array_filter($review['state']['files'],static fn($v)=>!$v)).' new files</p>';
            $bytes=$review['bytes']??0;
            echo '<p>New media · '.esc_html(size_format($bytes,2)).' of 10 MB</p>';
            if ($bytes>MAX_MEDIA) echo '<p>Split this batch or copy large uploads to the destination first.</p>';
            else {form('send',$tab,$review['ticket']);submit('Push content to '.ucfirst(gh_config()['stage']??runner()['stage']??'destination').' for approval');}
            echo '</section>';
        }
        box(match($tab){'content'=>'Content to deploy','waiting'=>'Awaiting approval',default=>'All content'},
            match($tab){
                'content'=>'New and modified local content appears here when you open this tab. Select up to 20 items. Compare text, media, Elementor, approved ACF fields, block menus and synced patterns.',
                'waiting'=>'These versions are already in the destination Inbox. Approve or discard them there.',
                default=>'All supported posts, pages, existing products, block menus, synced patterns and Elementor templates. Destination differences alone do not count as local edits.'
            });
        $visible=array_filter($catalog,static fn($item)=>$tab==='send'||$item['group']===($tab==='content'?'changes':$tab));
        if (!$target) echo '<a href="'.esc_url(admin_url_for('connections')).'">Connect a destination first</a>';
        elseif (!$visible) {
            echo '<p>'.($tab==='waiting'?($warning?'Approval status unavailable.':'No releases awaiting approval.'):($tab==='content'?($warning?'Destination status unknown. No local changes detected.':'No changed pages or posts. Check Software for plugin updates.'):'No eligible content found.')).'</p>';
            echo '<a class="button" href="'.esc_url(admin_url_for($tab)).'">Refresh</a>';
        } elseif ($tab==='waiting') {
            foreach($visible as $item)echo '<p><strong>'.esc_html($item['title']).'</strong> · '.esc_html($item['type']).'</p>';
            echo '<a class="button" href="'.esc_url($target.'/wp-admin/admin.php?page='.PAGE.'&tab=inbox').'">Open destination Inbox</a>';
        } else {
            form('preview',$tab);
            echo '<div id="sbd-picker" data-limit="'.(int)(MAX_ITEMS).'" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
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
                echo '<tr><td><label><input type="checkbox" name="ids[]" value="'.(int)$id.'"> '.esc_html($item['title']).'</label></td><td>'.esc_html($item['type']).'</td><td><strong>'.esc_html($item['state']).'</strong>'.wp_kses_post($note).'</td><td>'.esc_html($item['date']).'</td></tr>';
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
        sb_requests();sb_offer_cards();sb_branch_notice($scan);
        box('Content inbox',$pending?'Review every change. Content can include embedded scripts and forms. New files remain in Media after rollback.':'No content awaiting review.');
        if ($trust && (!$pending || $pending['expires']<time())) {
            form('upload',$tab);
            echo '<input type="file" name="release" required accept=".sbd"> ';
            submit('Review signed file',false,false);
        }
        if(isset($pending['display']))display_inbox($pending);
        elseif ($pending) {
            echo '<p>From '.esc_html($pending['source']).' · Expires '.esc_html(gmdate('Y-m-d H:i',$pending['expires'])).' UTC</p>';
            $valid=$pending['expires']>=time();
            try {
                $plan=pending_plan($pending);
                report_plan($plan);
                $valid=$valid && inspect($pending['package'])===$pending['state'];
                $reviews=sync_review($pending['package'],$pending['state']);
                foreach($pending['package']['rows'] as $i=>$r) {
                    $id=$pending['state']['items'][$i]['id'];
                    $was=$id?record($id):[];
                    echo '<details><summary><strong>'.esc_html(ref($r)).'</strong> · '.($id?'Update #'.(int)$id:'New draft').'</summary>';
                    echo '<p>'.esc_html(sync_summary($reviews[$i])).'</p>';
                    foreach(['title','excerpt','content','meta','acf'] as $k) {
                        if (($was[$k]??null)===($r[$k]??null))continue;
                        echo '<h4>'.esc_html(ucfirst($k)).'</h4>';
                        foreach(['Current'=>$was[$k]??null,'Incoming'=>$r[$k]??null] as $label=>$value){
                            if(is_array($value)&&!empty($value['_elementor_data']))$value['_elementor_data']=json_decode($value['_elementor_data']);
                            echo '<b>'.esc_html($label).'</b><pre>'.esc_html(json_encode($value,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)).'</pre>';
                        }
                    }
                    echo '</details>';
                }
                foreach($pending['package']['media'] as $i=>$a)if(!$pending['state']['files'][$i])echo '<p>New upload · '.esc_html($a['name']).'</p>';
            }catch(\Throwable $e){$valid=false;echo esc_html(problem($e));}
            if($valid){
                form('apply',$tab,$pending['ticket']);
                foreach($reviews as $i=>$delta){
                    if(!$delta['destination'])continue;
                    $choice=digest([$pending['state']['items'][$i],$delta]);
                    echo '<div class="notice inline notice-warning"><p><strong>'.esc_html(ref($pending['package']['rows'][$i])).'</strong> · '.esc_html(sync_summary($delta)).'</p>';
                    echo '<p>Discard the transfer to keep destination edits, or review the record above.</p><p><label><input type="checkbox" required name="resolve['.(int)$i.']" value="'.esc_attr($choice).'"> Use the incoming record and overwrite these destination changes.</label></p></div>';
                }
                if($plan['review'])echo '<p><label><input type="checkbox" required name="reviewed" value="1"> I reviewed the environment differences and confirmed required migrations are complete.</label></p>';
                echo '<p>Keep an external backup. SiteBridge snapshots supported content and tests the homepage and up to two published pages before and after saving.</p>';
                submit('Back up and apply',true);
            }
            else echo '<p>Expired or conflicting release. Discard and preview again.</p>';
            form('discard',$tab,$pending['ticket']);submit('Discard',false,false);
        }
        echo '</section>';
    } elseif ($tab==='history') {
        security_recovery();
        display_history();
        sb_recovery_guide(true);
        sb_site_recovery();sb_plugin_recovery();
        if(MANUAL_DELIVERY)pull_recovery();
        gh_panel(true);
        if(opt('recovery')){
            box('Interrupted update','Review the diagnostic log first. Recovery checks for newer edits before restoring touched content.');
            form('recover',$tab);submit('Recover previous content',true);echo '</section>';
        }
        box('Restore points','The last five incoming content releases are retained. Restore the latest first. Later edits block normal rollback.');
        if (!opt('history')) echo '<p>No releases applied yet.</p>';
        foreach(opt('history') as $i=>$b){
            echo '<p><strong>'.esc_html($b['date']).' UTC</strong> · '.esc_html(implode(', ',array_map('get_the_title',array_keys($b['entries'])))).'</p>';
            if (!$i){form('restore',$tab,digest($b));submit('Restore latest',true,false);}
        }
        echo '</section>';
    } elseif ($tab==='sites') {
        tools_panel();
    } elseif ($tab==='security') {
        security_panel();
    } elseif ($tab==='log') {
        sb_timeline(25);
        box('Runtime checks','The deployment log retains 100 events. Diagnostic mode records PHP warnings and deprecations during deployment requests for one hour. It excludes raw error messages, request bodies and credentials.');
        echo '<p>'.esc_html('SiteBridge '.VER.' · PHP '.PHP_VERSION.' · MySQL-compatible server '.$wpdb->db_version().' · WordPress '.get_bloginfo('version').' · Elementor '.(defined('ELEMENTOR_VERSION')?ELEMENTOR_VERSION:'inactive')).'</p>';
        echo '<p>Signing '.(function_exists('sodium_crypto_sign_detached')?'available':'unavailable').' · PHP memory '.esc_html(ini_get('memory_limit')).' · POST limit '.esc_html(ini_get('post_max_size')).'</p>';
        form('debug',$tab);submit(opt('debug',0)>time()?'Disable diagnostics':'Enable diagnostics for one hour');
        echo '<div class="list"><table class="widefat striped"><thead><tr><th>UTC</th><th>Event</th><th>PHP / DB / WP</th></tr></thead><tbody>';
        foreach(opt('log') as [$when,,$msg,$bad,$php,$db,$wp])echo '<tr><td>'.esc_html($when).'</td><td>'.esc_html(($bad?'⚠ ':'').$msg).'</td><td>'.esc_html("$php / $db / $wp").'</td></tr>';
        echo '</tbody></table></div>';
        form('clear',$tab);submit('Clear log and timeline',false,false);echo '</section>';
    }
    echo '<p>SiteBridge '.esc_html(VER).' · Review software and database changes before sending content.</p></div>';
}
