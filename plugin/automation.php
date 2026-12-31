<?php
namespace SiteBridge\Deploy;
defined('ABSPATH') || exit;

// Incoming GitHub events are advisory. All deploy decisions use fresh GitHub API data.
function automation_connection(){
    return manual_config()?:gh_config();
}
function automation_secret(){
    return defined('SITEBRIDGE_WEBHOOK_SECRET') && is_string(SITEBRIDGE_WEBHOOK_SECRET) && strlen(SITEBRIDGE_WEBHOOK_SECRET)>=32;
}
function automation_auth($request){
    if(!automation_secret() || !is_ssl() || !automation_connection())return false;
    $body=$request->get_body();
    return is_string($body) && strlen($body)<=2097152 &&
        hash_equals('sha256='.hash_hmac('sha256',$body,SITEBRIDGE_WEBHOOK_SECRET),(string)$request->get_header('x-hub-signature-256'));
}
add_action('rest_api_init',static function(){
    register_rest_route('sitebridge/v1','/github',[
        'methods'=>'POST','permission_callback'=>__NAMESPACE__.'\\automation_auth',
        'callback'=>__NAMESPACE__.'\\automation_receive'
    ]);
});
function automation_receive($request){
    if(!automation_auth($request))return new \WP_Error('unauthorized','Invalid delivery.',['status'=>403]);
    $event=$request->get_header('x-github-event');
    $id=$request->get_header('x-github-delivery');
    $body=$request->get_body();
    $p=json_decode($body,true,64);
    $c=automation_connection();
    if(!preg_match('/^[a-f0-9-]{32,40}$/iD',(string)$id) || ($p['repository']['id']??null)!==$c['repo'] ||
        ($p['repository']['full_name']??null)!==$c['name'])return new \WP_Error('wrong_repository','Unrecognized delivery.',['status'=>403]);
    if($event==='ping')return ['ok'=>true];
    if($event==='push' && empty($p['deleted']) && is_string($p['ref']??null) && str_starts_with($p['ref'],'refs/heads/')){
        $branch=substr($p['ref'],11);
        $sha=$p['after']??'';
        $state='Push';
    }elseif($event==='workflow_run' && ($p['action']??'')==='completed' && !isset($c['role'])){
        $run=$p['workflow_run']??[];
        $branch=$run['head_branch']??'';
        $sha=$run['head_sha']??'';
        if(($run['event']??'')!=='push' || ($run['path']??'')!=='.github/workflows/'.$c[$c['stage'].'_workflow'] ||
            ($run['head_repository']['id']??null)!==$c['repo'])return ['ignored'=>true];
        $state=($run['conclusion']??'')==='success'?'Workflow succeeded':'Workflow did not succeed';
    }else return ['ignored'=>true];
    $stage=isset($c['role'])?($c['role']==='production'?'production':'staging'):$c['stage'];
    if($branch!==sb_branch($c,$stage) || !is_string($sha) || !preg_match('/^[a-f0-9]{40}$/D',$sha))return ['ignored'=>true];
    try{
        return lock_call(static function()use($c,$body,$id,$state,$stage,$sha){
            check($c===automation_connection(),'Connection changed.');
            $events=opt('gh_events');
            $delivery=hash('sha256',$id);
            $fingerprint=hash('sha256',$body);
            foreach($events as $row)if($row['delivery']===$delivery || $row['fingerprint']===$fingerprint)return ['duplicate'=>true];
            array_unshift($events,compact('delivery','fingerprint','state','stage','sha')+['time'=>time(),'connection'=>digest($c)]);
            save('gh_events',array_slice($events,0,100));
            automation_notify($stage.' · '.$state.' · '.substr($sha,0,10));
            return ['ok'=>true];
        });
    }catch(\Throwable $e){return new \WP_Error('busy','Delivery unavailable. Retry later.',['status'=>503]);}
}
function automation_reviewer(){
    return defined('SITEBRIDGE_REVIEWER_ID')?(int)SITEBRIDGE_REVIEWER_ID:0;
}
function automation_eligible($id){
    $user=get_userdata($id);
    if(!$user)return false;
    foreach(['manage_options','unfiltered_html','edit_others_pages','install_plugins','update_plugins'] as $cap)
        if(!user_can($user,$cap))return false;
    return true;
}
function automation_slack(){
    return defined('SITEBRIDGE_SLACK_WEBHOOK') && is_string(SITEBRIDGE_SLACK_WEBHOOK) &&
        preg_match('~^https://hooks\.slack\.com/services/[a-zA-Z0-9_-]+/[a-zA-Z0-9_-]+/[a-zA-Z0-9_-]+$~D',SITEBRIDGE_SLACK_WEBHOOK);
}
function automation_notify($message){
    try{
        $prefs=opt('automation_alerts');
        if(($prefs['site']??'')!==site() || (!$prefs['email'] && !$prefs['slack']))return;
        $args=[$message,digest($prefs),bin2hex(random_bytes(8))];
        if(!wp_schedule_single_event(time()+5,'sbd_release_notice',$args))event('Could not schedule a release notice.',true);
    }catch(\Throwable $e){/* Notification failures must never change a deployment result. */}
}
add_action('sbd_release_notice',static function($message,$key,$id){
    $prefs=opt('automation_alerts');
    if(($prefs['site']??'')!==site() || digest($prefs)!==$key)return;
    $text='SiteBridge · '.wp_get_environment_type().' · '.$message;
    if($prefs['email']){
        $recipients=security_team()?security_reviewers():[$prefs['user']];
        foreach($recipients as $recipient){
            if(!automation_eligible($recipient) || (security_team() && !security_can_review($recipient)))continue;
            if(!wp_mail(get_userdata($recipient)->user_email,'SiteBridge activity',$text))event('Release email could not be sent.',true);
        }
    }
    if($prefs['slack'] && automation_slack()){
        $response=wp_safe_remote_post(SITEBRIDGE_SLACK_WEBHOOK,['redirection'=>0,'timeout'=>6,
            'headers'=>['Content-Type'=>'application/json'],'body'=>json(['text'=>$text])]);
        if(wp_remote_retrieve_response_code($response)!==200)event('Slack delivery failed.',true);
    }
},10,3);
function automation_settings(){
    if(!gh_allowed())return;
    $c=automation_connection();
    if(!$c)return;
    box('Release activity','GitHub notifications are optional. A webhook never applies a release or approves production.');
    echo '<p>Repository webhook · '.esc_html(automation_secret()?'Secret configured':'Set SITEBRIDGE_WEBHOOK_SECRET on the host').'</p>';
    echo '<code>'.esc_html(rest_url('sitebridge/v1/github')).'</code><p>Use HTTPS, JSON, Push and Workflow runs. Keep the shared secret outside WordPress. Use Actions directly if this host is private.</p>';
    $reviewer=automation_reviewer();
    if(defined('SITEBRIDGE_REVIEWERS'))echo '<p>Code review team · '.count(array_filter(security_reviewers(),__NAMESPACE__.'\\security_can_review')).' eligible reviewers</p>';
    elseif(defined('SITEBRIDGE_REVIEWER_ID'))echo '<p>Code reviewer · '.esc_html(automation_eligible($reviewer)?get_userdata($reviewer)->display_name:'Unavailable. Check SITEBRIDGE_REVIEWER_ID.').'</p>';
    else echo '<p>To require a second administrator for code pushes, set SITEBRIDGE_REVIEWERS to a list of administrator IDs on this host.</p>';
    $prefs=opt('automation_alerts');
    form('auto_alerts','gitsettings');
    echo '<p>Optional alerts include the environment, operation, outcome and short commit ID when available. Delivery uses WP-Cron.</p>';
    echo '<label><input type="checkbox" name="email" value="1" '.checked(!empty($prefs['email']),true,false).'> Email '.esc_html(security_team()?'the designated reviewers':'my administrator account').'</label><br>';
    echo '<label><input type="checkbox" name="slack" value="1" '.checked(!empty($prefs['slack']),true,false).' '.disabled(!automation_slack(),true,false).'> Send to Slack via the host’s SITEBRIDGE_SLACK_WEBHOOK</label><br>';
    submit('Save notifications',false,false);
    echo '</section>';
}
function automation_inbox(){
    if(!gh_allowed())return;
    $c=automation_connection();
    if(!$c)return;
    $review=opt('gh_review');
    if($review && $review['expires']>=time() && $review['connection']===digest($c)){
        box('Code approval requested',$c['name'].' · '.sb_branch($c,$c['stage']).' · '.count($review['paths']).' files');
        echo '<p>Open the current preview to review the files. The branch and files must still match this request.</p>';
        sb_link('github','Review code',true);
        if(get_current_user_id()===$review['requester'] || security_can_review(get_current_user_id())){
            form('auto_decline','inbox',digest($review));
            submit('Cancel request',false,false);
        }
        echo '</section>';
    }
    $rows=array_filter(opt('gh_events'),static fn($item)=>$item['connection']===digest($c));
    if(!$rows)return;
    box('GitHub activity','Latest signed events. Refresh GitHub to verify the current branch.');
    foreach(array_slice($rows,0,8) as $row)
        echo '<p>'.esc_html(gmdate('Y-m-d H:i',$row['time']).' UTC · '.$row['stage'].' · '.$row['state'].' · '.substr($row['sha'],0,10)).'</p>';
    sb_link('github','Check branch');
    echo '</section>';
}
function automation_may_push($c,$p){
    if(!security_team())return true;
    $r=opt('gh_review');
    return $r && $r['expires']>=time() && $r['requester']!==get_current_user_id() && automation_eligible($r['requester']) && access_allowed('auto_request',get_userdata($r['requester'])) &&
        security_can_review(get_current_user_id()) &&
        $r['connection']===digest($c) && hash_equals($r['ticket'],digest([$c,$p]));
}
function automation_action($input){
    gh_ready();
    $action=$input['do'];
    $c=automation_connection();
    check($c,'Connect GitHub first.');
    if($action==='auto_alerts'){
        check(empty($input['slack']) || automation_slack(),'Configure a Slack webhook on the host first.');
        save('automation_alerts',['site'=>site(),'user'=>get_current_user_id(),'email'=>!empty($input['email']),'slack'=>!empty($input['slack'])]);
        return 'Notification preferences saved.';
    }
    if($action==='auto_decline'){
        $r=opt('gh_review');
        check($r && (get_current_user_id()===$r['requester'] || security_can_review(get_current_user_id())) && digest($r)===$input['ticket'],'Refresh the approval request.');
        forget('gh_review');
        return 'Code request cancelled.';
    }
    if($action==='auto_switch')return automation_switch($c,$input);
    check($action==='auto_request' && gh_config()===$c && !empty($input['confirm']) && array_filter(array_diff(security_reviewers(),[get_current_user_id()]),__NAMESPACE__.'\\security_can_review'),'Choose an eligible second administrator.');
    $p=gh_preview($c,gh_token($c['installation'],$c['repo']));
    check($p['changed'] && !$p['different'] && !$p['missing'] && digest([$c,$p])===$input['ticket'],'Preview changed. Review again.');
    check((opt('gh_review')['expires']??0)<time(),'Resolve the existing request in Notifications first.');
    save('gh_review',['requester'=>get_current_user_id(),'ticket'=>$input['ticket'],'paths'=>array_keys($p['changed']),
        'connection'=>digest($c),'expires'=>time()+HOUR_IN_SECONDS]);
    automation_notify('Code approval requested · '.$c['stage']);
    return 'Review requested. The designated administrator can review the code in Notifications for one hour.';
}

function automation_switch($c,$input){
    check(MANUAL_DELIVERY && isset($c['role']) && !opt('pull_journal') && !opt('recovery') && !opt('display_journal') &&
        (opt('pending')['expires']??0)<time() && (opt('gh_review')['expires']??0)<time(),'Resolve pending reviews or recovery first.');
    $candidate=$c;
    $candidate['branches']=sb_branches($input);
    $token=gh_token($c['installation'],$c['repo']);
    $preview=[];
    foreach(['staging','production'] as $stage){
        if(sb_branch($candidate,$stage)===sb_branch($c,$stage))continue;
        $head=gh_tip($candidate,$token,$stage);
        [, $files,$paths]=gh_index($candidate,$token,$head);
        automation_manual_guard($paths,$stage);
        check($files && count($files)<=400,'Select a branch with 1 to 400 managed files.');
        $local=pull_local($files);
        $preview[$stage]=['branch'=>sb_branch($candidate,$stage),'sha'=>$head,'changes'=>array_keys(array_diff_assoc($files,$local))];
        if($stage===$c['role']){
            check(!$preview[$stage]['changes'] && $c['base']===$files,'The receiving branch must match the verified local baseline. Pull or reconcile edits first.');
            $candidate['head']=$head;
        }
    }
    check((bool)$preview,'Change at least one branch.');
    $ticket=digest([$c,$candidate,$preview]);
    $slot='switch_'.get_current_user_id();
    if(empty($input['confirm'])){
        save($slot,['ticket'=>$ticket,'details'=>$preview,'expires'=>time()+600,'branches'=>$candidate['branches']]);
        return 'Review the new branch heads below. No files have changed.';
    }
    $saved=opt($slot);
    check(($saved['expires']??0)>=time() && $saved['ticket']===$ticket && ($input['ticket']??'')===$ticket,'Branch preview expired or changed. Preview again.');
    save('manual',$candidate);
    forget($slot);
    return 'Branch mapping updated. Review Changes before pushing or pulling.';
}
function automation_switch_panel($c){
    box('Switch manual branches','Preview existing branches without changing files. A receiving branch must match the current baseline. Restoring an older pull also restores its branch mapping.');
    form('auto_switch','gitsettings');
    sb_branch_inputs($c);
    submit('Preview branches',false,false);
    $saved=opt('switch_'.get_current_user_id());
    if(($saved['expires']??0)>=time()){
        foreach($saved['details'] as $stage=>$row){
            echo '<p><strong>'.esc_html($stage.' → '.$row['branch']).'</strong> · '.esc_html(substr($row['sha'],0,12)).' · '.count($row['changes']).' differences</p>';
            foreach($row['changes'] as $name)echo '<code>'.esc_html($name).'</code><br>';
        }
        form('auto_switch','gitsettings',$saved['ticket']);
        foreach($saved['branches'] as $stage=>$branch)echo '<input type="hidden" name="'.esc_attr($stage).'_branch" value="'.esc_attr($branch).'">';
        submit('Use reviewed branches',true);
    }
    echo '</section>';
}
function automation_manual_guard($paths,$stage){
    foreach(['yml','yaml'] as $ext)check(!in_array('.github/workflows/'.$stage.'.'.$ext,$paths,true),
        'A matching release workflow exists. Keep manual delivery on a separate branch without that workflow.');
}
function automation_destination($c,$reply){
    $mode=$reply['delivery']??'unknown';
    if(!isset($c['role']))check($mode==='external','Confirm external delivery on the paired destination. Disconnect manual pulls or upgrade SiteBridge there.');
}
function automation_production($c,$token,$source,$tree){
    check(gh_tip($c,$token,'staging')===$source && gh_run($c,$token,'staging',$source)['status']==='success',
        'The tested staging revision changed. Review production again.');
    $tested=gh_index($c,$token,$source)[1];
    $actual=gh_tree_index($c,$token,$tree)[1];
    ksort($actual);ksort($tested);
    check($tested && $actual===$tested,'Production files do not match the tested staging revision.');
}
