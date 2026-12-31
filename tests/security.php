<?php
if(PHP_SAPI!=='cli' || !str_starts_with(DB_NAME,'sbt_'))exit;
use SiteBridge\Deploy as D;
(static function(){
    define('SITEBRIDGE_ACCESS',[
        'staging'=>['*'=>['administrator'],'audit'=>[1],'export'=>[]],
        'production'=>['code'=>[2],'request'=>[1]]
    ]);
    expect5(D\access_allowed('apply') && D\access_allowed('audit_view') && !D\access_allowed('copy_download'),'role and actor rules');
    expect5(!D\access_allowed('unknown'),'unknown operation');
    $other=wp_insert_user(['user_login'=>'second_operator','user_pass'=>wp_generate_password(),'role'=>'administrator']);
    expect5(!is_wp_error($other) && !D\access_allowed('audit_view',get_userdata($other)),'restricted audit');
    require_once ABSPATH.'wp-admin/includes/user.php';
    wp_delete_user($other);
    $callback=static fn()=>throw new Exception('Export should be blocked.');
    blocked5(fn()=>D\security_export('file_export',$callback),'restricted');
    expect5(!D\security_factor_needed('apply'),'staging does not require production code');
    D\save('gh_app',['id'=>23]);
    D\save('gh_config',['site'=>D\site(),'target'=>D\opt('target',''),'stage'=>'production']);
    try{
        expect5(D\security_factor_needed('gh_push') && D\security_factor_needed('software_send'),'live branch confirmation');
        expect5(!D\access_allowed('gh_push') && D\access_allowed('auto_request'),'destination policy');
        blocked5(fn()=>D\security_execute(['do'=>'gh_push']),'policy blocks');
    }finally{D\forget('gh_app');D\forget('gh_config');}
    $token=bin2hex(random_bytes(32));
    D\security_lease('reserve',$token);
    blocked5(fn()=>D\security_lease('reserve',$token),'pending work');
    blocked5(fn()=>D\security_lease('release',str_repeat('a',64)),'Reservation changed');
    blocked5(fn()=>D\security_execute(['do'=>'apply']),'reserved or interrupted');
    D\security_lease('release',$token);
    D\security_idle();
    $job=['time'=>time(),'action'=>'apply'];
    D\save('interrupted',$job);
    blocked5(fn()=>D\security_execute(['do'=>'send']),'reserved or interrupted');
    D\security_execute(['do'=>'security_unlock','confirm'=>1,'ticket'=>D\digest($job)]);
    D\security_idle();
    expect5(D\security_path('uploads/private-key.json') && D\security_path('id_ed25519') && !D\security_path('theme.css'),'sensitive paths');
    foreach(['ghp_'.str_repeat('a',30),'-----BEGIN '. 'PRIVATE KEY-----','client_secret="'.str_repeat('x',30).'"'] as $value)
        blocked5(fn()=>D\security_scan($value),'Possible credential');
    D\security_scan('body{color:blue} /* sample */');
    $rows=D\audit_rows();
    ob_start();D\security_panel();$html=ob_get_clean();
    expect5(str_contains($html,'Deployment audit') && !str_contains($html,$token),'audit screen');
    expect5($rows && array_keys($rows[0])===['time','actor','action','environment','result'] &&
        !str_contains(D\json($rows),$token) && strlen($rows[0]['actor'])===12,'audit minimization');
    $rows[]=['time'=>time()-31*DAY_IN_SECONDS];
    D\save('audit',$rows);
    expect5(count(D\audit_rows())===count($rows)-1,'audit retention');
    D\security_execute(['do'=>'audit_clear','ticket'=>D\digest(D\audit_rows()),'confirm'=>1]);
    expect5(count(D\audit_rows())===1 && D\audit_rows()[0]['action']==='audit_clear','audit clear record');
    D\forget('audit');
    wp_clear_scheduled_hook('sbd_audit_trim');
    echo "Security permissions, reservations, credential and audit checks passed\n";
})();
