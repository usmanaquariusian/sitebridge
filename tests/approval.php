<?php
if(PHP_SAPI!=='cli')exit;
use SiteBridge\Deploy as D;

(static function($c,$repo,&$head){
    $stage=D\workflow_plan($repo,'staging','review');
    expect5(str_contains($stage['yaml'],'vars.SITEBRIDGE_AUTO_STAGING') &&
        str_contains($stage['yaml'],"branches: ['review']") && !str_contains($stage['yaml'],'__ENABLE__'),'guarded staging workflow');
    if(getenv('SB_CHECK_WORKFLOWS')==='1')file_put_contents(sys_get_temp_dir().'/generated-staging.yml',$stage['yaml']);
    blocked5(fn()=>D\gh_token(33,456,true,true),'temporary Workflows');
    $switch=['do'=>'auto_switch','staging_branch'=>'review','production_branch'=>'main'];
    D\operation($switch);
    $confirm=$switch+['confirm'=>1,'ticket'=>D\opt('switch_1')['ticket']];
    $old=$head;$head=str_repeat('f',40);
    blocked5(fn()=>D\operation($confirm),'preview expired or changed');
    $head=$old;
    D\operation($confirm);
    expect5(D\manual_config()['branches']['staging']==='review','manual branch switch');
    D\save('manual',$c);
    $reviewer=wp_insert_user(['user_login'=>'approver','user_pass'=>wp_generate_password(),'role'=>'administrator']);
    expect5(!is_wp_error($reviewer),'fixture reviewer');
    $alternate=wp_insert_user(['user_login'=>'alternate','user_pass'=>wp_generate_password(),'role'=>'administrator']);
    expect5(!is_wp_error($alternate),'second team member');
    define('SITEBRIDGE_REVIEWERS',[1,$reviewer,$alternate]);
    $p=D\gh_preview($c,'fixture');
    $input=['ticket'=>D\digest([$c,$p]),'confirm'=>1];
    blocked5(fn()=>D\operation(['do'=>'gh_push']+$input),'designated code reviewer');
    D\operation(['do'=>'auto_request']+$input);
    expect5(!D\automation_may_push($c,$p),'no self approval');
    wp_set_current_user($alternate);
    expect5(D\automation_may_push($c,$p),'another eligible administrator may approve');
    wp_set_current_user($reviewer);
    expect5(D\automation_may_push($c,$p) && !D\automation_may_push($c,$p+['drift'=>true]),'exact preview');
    D\operation(['do'=>'auto_decline','ticket'=>D\digest(D\opt('gh_review'))]);
    wp_set_current_user(1);
    $promote=$c;
    $promote['role']='staging';
    $promote['head']=$head;
    D\automation_production($promote,'fixture',$head,str_repeat('b',40));
    blocked5(fn()=>D\automation_production($promote,'fixture',str_repeat('d',40),str_repeat('b',40)),'revision changed');
    $advanced=$promote;
    unset($advanced['role']);
    $advanced['staging_workflow']='staging.yml';
    $status='failure';
    $filter=static function($pre,$args,$url)use(&$status,$head){
        if(!str_contains($url,'/actions/workflows/staging.yml/runs'))return $pre;
        return ['response'=>['code'=>200],'body'=>D\json(['workflow_runs'=>[['id'=>789,'head_branch'=>'staging','head_sha'=>$head,
            'event'=>'push','head_repository'=>['id'=>456],'conclusion'=>$status]]])];
    };
    add_filter('pre_http_request',$filter,9,3);
    try{
        blocked5(fn()=>D\automation_production($advanced,'fixture',$head,str_repeat('b',40)),'revision changed');
        $status='success';
        D\automation_production($advanced,'fixture',$head,str_repeat('b',40));
        blocked5(fn()=>D\automation_production($advanced,'fixture',$head,str_repeat('f',40)),'do not match');
    }finally{remove_filter('pre_http_request',$filter,9);}
    echo "Automation workflows, branch switching, reviewer and promotion checks passed\n";
})($c,$repo,$head);
