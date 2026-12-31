<?php
if(PHP_SAPI!=='cli')exit;
use SiteBridge\Deploy as D;

(static function(){
    define('SITEBRIDGE_WEBHOOK_SECRET',bin2hex(random_bytes(32)));
    define('SITEBRIDGE_SLACK_WEBHOOK','https://hooks.slack.com/services/TEST/LOCAL/FIXTURE');
    $app=D\opt('gh_app');
    $config=D\opt('gh_config');
    $c=['name'=>'example/repo','repo'=>456,'site'=>D\site(),'stage'=>'staging','target'=>D\opt('target',''),'staging_workflow'=>'deploy.yml'];
    D\save('gh_app',['id'=>100]);
    D\save('gh_config',$c);
    try{
        $repo=['id'=>456,'full_name'=>'example/repo'];
        $push=['repository'=>$repo,'ref'=>'refs/heads/staging','after'=>str_repeat('a',40)];
        $request=static function($body,$type='push'){
            $r=new WP_REST_Request('POST','/sitebridge/v1/github');
            $r->set_body(D\json($body));
            $r->set_header('x-github-event',$type);
            $r->set_header('x-github-delivery',wp_generate_uuid4());
            $r->set_header('x-hub-signature-256','sha256='.hash_hmac('sha256',$r->get_body(),SITEBRIDGE_WEBHOOK_SECRET));
            return $r;
        };
        $bad=$request($push);
        $bad->set_body('changed');
        expect5(!D\automation_auth($bad) && is_wp_error(D\automation_receive($bad)),'changed body');
        $other=$push;$other['repository']['id']=1;
        expect5(is_wp_error(D\automation_receive($request($other))),'wrong repository');
        $other=$push;$other['ref']='refs/heads/main';
        expect5(D\automation_receive($request($other))===['ignored'=>true],'wrong branch');
        $first=$request($push);
        expect5(D\automation_receive($first)===['ok'=>true],'signed event');
        expect5(D\automation_receive($first)===['duplicate'=>true] && D\automation_receive($request($push))===['duplicate'=>true],'redelivery');
        $run=['action'=>'completed','repository'=>$repo,'workflow_run'=>['head_repository'=>$repo,'head_branch'=>'staging','head_sha'=>$push['after'],
            'event'=>'push','path'=>'.github/workflows/deploy.yml','conclusion'=>'failure']];
        expect5(D\automation_receive($request($run,'workflow_run'))===['ok'=>true] && count(D\opt('gh_events'))===2,'workflow status');
        expect5(!str_contains(D\json(D\opt('gh_events')),'repository') && !D\opt('gh_history'),'no payload or commit');
        blocked5(fn()=>D\automation_destination($c,['delivery'=>'manual']),'external delivery');
        blocked5(fn()=>D\automation_manual_guard(['.github/workflows/staging.yml'],'staging'),'matching release');
        D\automation_destination($c,['delivery'=>'external']);
        $sent=0;$mail=0;
        $fake=static function($pre,$args,$url)use(&$sent){
            if($url===SITEBRIDGE_SLACK_WEBHOOK){
                expect5($args['redirection']===0 && !str_contains($args['body'],'secret'),'minimal notification');
                ++$sent;
                return ['response'=>['code'=>200]];
            }
            return $pre;
        };
        $email=static function()use(&$mail){++$mail;return true;};
        add_filter('pre_http_request',$fake,50,3);
        add_filter('pre_wp_mail',$email,50);
        try{
            D\automation_action(['do'=>'auto_alerts','email'=>1,'slack'=>1]);
            $key=D\digest(D\opt('automation_alerts'));
            do_action('sbd_release_notice','Release committed',$key,'fixture');
            D\forget('automation_alerts');
            do_action('sbd_release_notice','Release committed',$key,'fixture');
            expect5($sent===1 && $mail===1,'opt-in notices and cancelled delivery');
        }finally{
            remove_filter('pre_http_request',$fake,50);
            remove_filter('pre_wp_mail',$email,50);
        }
        echo "Automation events and notice checks passed\n";
    }finally{
        foreach(['gh_events','automation_alerts','gh_app','gh_config'] as $name)D\forget($name);
        if($app)D\save('gh_app',$app);
        if($config)D\save('gh_config',$config);
    }
})();
