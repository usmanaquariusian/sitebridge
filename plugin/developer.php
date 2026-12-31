<?php
namespace SiteBridge\Deploy;
defined('ABSPATH') || exit;

// Deliberately separate telemetry from signed delivery and administrative credentials.
function tools_status(){
    $pending=opt('pending');
    return [
        'version'=>VER,
        'environment'=>wp_get_environment_type(),
        'attention'=>(bool)(opt('interrupted') || opt('recovery') || opt('display_journal')),
        'reserved'=>(bool)opt('lease'),
        'pending'=>($pending['expires']??0)>=time(),
        'rollback'=>!empty(opt('history')[0]) && opt('history')[0]['site']===site()
    ];
}
function tools_authorized($request){
    $hash=defined('SITEBRIDGE_STATUS_HASH')?SITEBRIDGE_STATUS_HASH:null;
    $key=$request->get_header('x-sitebridge-status');
    return is_ssl() && is_string($hash) && is_string($key) && preg_match('/^[a-f0-9]{64}$/D',$key)
        && hash_equals($hash,hash('sha256',$key));
}
add_action('rest_api_init',static function(){
    register_rest_route('sitebridge/v1','/status',[
        'methods'=>'POST','permission_callback'=>__NAMESPACE__.'\\tools_authorized',
        'callback'=>static function(){
            $response=new \WP_REST_Response(tools_status());
            $response->header('Cache-Control','private, no-store');
            return $response;
        }
    ]);
});

function tools_remote($row){
    $url=$row['url']??'';
    $key=$row['key']??'';
    if(!is_string($url) || !preg_match('~^https://[a-z0-9.-]+(?:/[a-zA-Z0-9_-]+)*$~D',$url)
        || !is_string($key) || !preg_match('/^[a-f0-9]{64}$/D',$key))return null;
    $result=wp_safe_remote_post($url.'/wp-json/sitebridge/v1/status',[
        'redirection'=>0,'timeout'=>3,'limit_response_size'=>1024,'sslverify'=>true,
        'headers'=>['X-SiteBridge-Status'=>$key]
    ]);
    if(wp_remote_retrieve_response_code($result)!==200)return null;
    $data=json_decode(wp_remote_retrieve_body($result),true);
    if(!is_array($data) || !is_string($data['version']??null) || !preg_match('/^\d+\.\d+\.\d+$/D',$data['version'])
        || !in_array($data['environment']??null,['local','development','staging','production'],true))return null;
    foreach(['attention','reserved','pending','rollback'] as $name)if(!is_bool($data[$name]??null))return null;
    return $data;
}
function tools_card($label,$data){
    box($label);
    if(!$data){
        echo '<p>Unavailable. Check HTTPS, the status key and the WordPress REST route.</p>';
    }else{
        $state=$data['attention']?'Check recovery':($data['reserved']?'Reserved':'No recovery alert');
        echo '<p><strong>'.esc_html(ucfirst($data['environment']).' · SiteBridge '.$data['version']).'</strong></p>';
        echo '<p>'.esc_html($state.' · '.($data['pending']?'Review inbox':'No pending release').' · '.
            ($data['rollback']?'Content restore point available':'No content restore point')).'</p>';
    }
    echo '</section>';
}
function tools_panel(){
    if(!access_allowed('sites_view')){echo '<p>Site monitoring is restricted.</p>';return;}
    box('Sites','Read-only overview. Open each site separately to review changes or restore content.');
    echo '<p>Refresh this tab for a new check. An unavailable site may still be running.</p></section>';
    tools_card('This installation',tools_status());
    $shown=0;
    if(defined('SITEBRIDGE_SITES') && is_array(SITEBRIDGE_SITES)){
        foreach(SITEBRIDGE_SITES as $label=>$row){
            if(!is_array($row) || !is_array($row['users']??null) || !in_array(get_current_user_id(),$row['users'],true))continue;
            tools_card((string)$label,tools_remote($row));
            if(++$shown===6)break;
        }
    }
    if(!$shown){
        box('Add another site','Ask your host administrator to set SITEBRIDGE_STATUS_HASH on the receiving site and SITEBRIDGE_SITES on this dashboard. Give each connection a unique read-only key.');
        echo '<p>See the developer tools section of the workflow guide for setup and rotation.</p></section>';
    }
}

function tools_cli($args,$options){
    check(access_allowed('sites_view'),'Select an authorized administrator with --user.');
    $command=$args[0]??'status';
    check(count($args)<=1,'Choose one command.');
    if($command==='status'){
        $status=tools_status();
        if($status['pending'] && access_allowed('apply'))$status['apply_id']=digest(opt('pending'));
        if($status['rollback'] && access_allowed('restore'))$status['rollback_id']=digest(opt('history')[0]);
        return json($status);
    }
    check(($options['confirm']??null)===site(),'Confirm the exact home URL with --confirm.');
    return lock_call(static function()use($command,$options){
        if($command==='backup')return security_execute(['do'=>'backup_create','label'=>'WP-CLI backup']);
        check(wp_get_environment_type()!=='production','Use the production confirmation screen in WordPress.');
        $id=$options['id']??'';
        if($command==='apply'){
            $pending=opt('pending');
            check($pending && digest($pending)===$id && !isset($pending['display']),'Review the pending release in Notifications and refresh status.');
            require_once ABSPATH.'wp-admin/includes/admin.php';
            return security_execute(['do'=>'apply','confirm'=>1,'ticket'=>$pending['ticket']]);
        }
        check($command==='rollback' && isset(opt('history')[0]) && digest(opt('history')[0])===$id,'Choose the current content rollback ID.');
        require_once ABSPATH.'wp-admin/includes/admin.php';
        return security_execute(['do'=>'restore','confirm'=>1,'ticket'=>$id]);
    });
}
if(defined('WP_CLI') && WP_CLI){
    \WP_CLI::add_command('sitebridge',static function($args,$options){
        try{\WP_CLI::line(tools_cli($args,$options));}
        catch(\Throwable $e){\WP_CLI::error($e instanceof Notice?$e->getMessage():'Check SiteBridge diagnostics.');}
    },['shortdesc'=>'Show status, create a backup, apply content or roll back content.',
        'synopsis'=>'[<action>] [--confirm=<url>] [--id=<digest>]']);
}
