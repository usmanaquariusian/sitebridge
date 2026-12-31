<?php
namespace SiteBridge\Deploy;
defined('ABSPATH') || exit;

const SECURITY_GROUPS=[
    'content'=>['preview','send','upload','discard','apply','display_send','display_apply'],
    'software'=>['refresh_software','software_send','software_receive'],
    'request'=>['auto_request','auto_decline'],
    'code'=>['gh_push','pull_apply'],
    'restore'=>['restore','recover','pull_undo','gh_rollback','software_undo','display_undo','backup_restore','site_undo','security_unlock'],
    'export'=>['copy_download','backup_download','file_export'],
    'backup'=>['backup_create','backup_verify','backup_preview','backup_settings'],
    'import'=>['copy_restore','copy_part'],
    'monitor'=>['sites_view'],
    'audit'=>['audit_view','audit_clear'],
    'settings'=>['gh_pair','gh_convert','gh_disconnect','gh_propose','manual_pair','auto_switch','auto_alerts','guide_save',
        'target','trust','revoke','pair_request','pair_decide','debug','clear']
];
function access_group($action){
    foreach(SECURITY_GROUPS as $group=>$names)if(in_array($action,$names,true))return $group;
    return '';
}
function access_environment($action){
    if(in_array($action,['gh_push','gh_rollback','software_send','auto_request'],true) && gh_config())return gh_config()['stage'];
    if(in_array($action,['pull_apply','pull_undo'],true) && (manual_config()['role']??'')==='production')return 'production';
    return wp_get_environment_type();
}
function access_allowed($action,$user=null){
    $user=$user?:wp_get_current_user();
    $group=access_group($action);
    if(!$group || !$user->ID)return false;
    foreach(['manage_options','unfiltered_html','edit_others_pages'] as $cap)if(!user_can($user,$cap))return false;
    if(!defined('SITEBRIDGE_ACCESS'))return true;
    $rules=SITEBRIDGE_ACCESS;
    if(!is_array($rules))return false;
    $env=access_environment($action);
    $policy=$rules[$env]??$rules['*']??[];
    if(!is_array($policy))return false;
    $members=$policy[$group]??$policy['*']??[];
    if(!is_array($members))return false;
    foreach($members as $member){
        if(is_int($member) && $member===$user->ID)return true;
        if(is_string($member) && in_array($member,$user->roles,true))return true;
    }
    return false;
}
function security_reviewers(){
    $ids=defined('SITEBRIDGE_REVIEWERS')?SITEBRIDGE_REVIEWERS:[automation_reviewer()];
    return is_array($ids)?array_values(array_unique(array_filter($ids,static fn($id)=>is_int($id) && $id>0))):[];
}
function security_team(){
    return defined('SITEBRIDGE_REVIEWERS') || defined('SITEBRIDGE_REVIEWER_ID');
}
function security_can_review($id){
    return in_array($id,security_reviewers(),true) && automation_eligible($id) && access_allowed('gh_push',get_userdata($id));
}
function security_factor_needed($action){
    if(!in_array($action,['apply','restore','recover','display_apply','display_undo','software_receive','software_undo',
        'pull_apply','pull_undo','backup_restore','gh_push','gh_rollback','security_unlock','software_send'],true))return false;
    if($action==='software_send' && !gh_config())return false;
    return access_environment($action)==='production' ||
        (wp_get_environment_type()==='production' && !in_array($action,['gh_push','gh_rollback','software_send'],true));
}
function security_provider(){
    $user=wp_get_current_user();
    if(!is_callable(['Two_Factor_Core','get_enabled_providers_for_user']) ||
        !in_array('Two_Factor_Totp',\Two_Factor_Core::get_enabled_providers_for_user($user),true) ||
        !is_callable(['Two_Factor_Totp','get_instance']))return null;
    $provider=\Two_Factor_Totp::get_instance();
    return is_callable([$provider,'validate_code_for_user']) && $provider->is_available_for_user($user)?$provider:null;
}
function security_factor($code){
    check(is_ssl(),'Production confirmation requires HTTPS.');
    $provider=security_provider();
    check($provider,'Install WordPress Two-Factor and enable Authenticator App on your profile before deployment.');
    $slot='factor_'.get_current_user_id();
    $tries=array_values(array_filter(opt($slot),static fn($time)=>$time>time()-600));
    check(count($tries)<5,'Too many confirmation attempts. Wait ten minutes.');
    $tries[]=time();
    save($slot,$tries);
    check(is_string($code) && preg_match('/^[0-9]{6}$/D',$code) &&
        $provider->validate_code_for_user(wp_get_current_user(),$code),'Use a fresh authenticator code. A login code cannot be reused.');
    forget($slot);
}
function security_field($action){
    if(!access_allowed($action)){
        echo '<p class="notice inline notice-warning">Your deployment policy blocks this action.</p>';
        return;
    }
    if(!security_factor_needed($action))return;
    if(!security_provider())echo '<p>Production confirmation requires the <a href="https://wordpress.org/plugins/two-factor/">Two-Factor plugin</a> and Authenticator App in your profile.</p>';
    echo '<p><label>Production · Fresh authenticator code <input type="password" name="sbd_factor" autocomplete="one-time-code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required></label></p>';
}
function audit_days(){
    return defined('SITEBRIDGE_AUDIT_DAYS')?min(365,max(1,(int)SITEBRIDGE_AUDIT_DAYS)):30;
}
function audit_rows(){
    $cutoff=time()-DAY_IN_SECONDS*audit_days();
    return array_values(array_filter(opt('audit'),static fn($row)=>$row['time']>$cutoff));
}
function audit_record($action,$result){
    try{
        $rows=audit_rows();
        $actor=get_current_user_id()?substr(hash_hmac('sha256',site().'|'.get_current_user_id(),wp_salt('auth')),0,12):'system';
        array_unshift($rows,['time'=>time(),'actor'=>$actor,'action'=>access_group($action)?$action:'unknown',
            'environment'=>access_environment($action),'result'=>$result]);
        save('audit',array_slice($rows,0,500));
        if(!wp_next_scheduled('sbd_audit_trim'))wp_schedule_single_event(time()+DAY_IN_SECONDS,'sbd_audit_trim');
    }catch(\Throwable $e){/* Logging cannot change the result of an applied release. */}
}
add_action('sbd_audit_trim',static function(){
    try{
        lock_call(static function(){
            $rows=audit_rows();
            save('audit',$rows);
            if($rows)wp_schedule_single_event(time()+DAY_IN_SECONDS,'sbd_audit_trim');
        });
    }catch(\Throwable $e){wp_schedule_single_event(time()+600,'sbd_audit_trim');}
});
function security_panel(){
    box('Deployment permissions',wp_get_environment_type().' · '.(defined('SITEBRIDGE_ACCESS')?'Host policy enabled':'Standard administrator permissions'));
    echo '<p>Production deployments require WordPress Two-Factor with Authenticator App. '.esc_html(security_provider()?'Your authenticator is enabled.':'Set up your authenticator before going live.').'</p>';
    echo '<div class="list"><table class="widefat striped"><thead><tr><th>Operation</th><th>Access</th></tr></thead><tbody>';
    foreach(SECURITY_GROUPS as $group=>$names){
        $allowed=array_filter($names,__NAMESPACE__.'\\access_allowed');
        echo '<tr><td>'.esc_html(ucfirst($group)).'</td><td>'.esc_html(!$allowed?'Restricted':(count($allowed)===count($names)?'Allowed':'Depends on destination')).'</td></tr>';
    }
    echo '</tbody></table></div></section>';
    if(!access_allowed('audit_view'))return;
    box('Deployment audit','Latest 500 events, retained for up to '.audit_days().' days. Operator codes are local pseudonyms.');
    echo '<div class="list"><table class="widefat striped"><thead><tr><th>UTC</th><th>Operator</th><th>Environment</th><th>Action</th><th>Result</th></tr></thead><tbody>';
    foreach(audit_rows() as $row){
        echo '<tr>';
        foreach([gmdate('Y-m-d H:i:s',$row['time']),$row['actor'],$row['environment'],$row['action'],$row['result']] as $cell)
            echo '<td>'.esc_html($cell).'</td>';
        echo '</tr>';
    }
    echo '</tbody></table></div>';
    form('audit_clear','security',digest(audit_rows()));
    submit('Clear audit history',true,false);
    echo '</section>';
}
function security_path($name){
    return (bool)preg_match('~(?:^|/)(?:\.env(?:\..*)?|id_(?:rsa|ed25519|ecdsa|dsa)(?:\.pub)?|(?:service[-_]?account|credentials?|secrets?|private[-_]?key|auth\.local)(?:[-_.][^/]*)?\.(?:json|ini|ya?ml|txt|env)|[^/]+\.(?:p12|pfx|jks|kdbx|ppk|key|pem|sbi|block|sbc|sbd|sql(?:\.gz)?))$~iD',$name);
}
function security_scan($data){
    $pattern=<<<'PATTERN'
~-----BEGIN (?:[A-Z0-9 ]+ )?PRIVATE KEY-----|(?:gh[pousr]_|github_pat_|xox[baprs]-)[a-zA-Z0-9_-]{20,}|(?:AKIA|ASIA)[A-Z0-9]{16}\b|(?:sk_live_|rk_live_)[a-zA-Z0-9]{16,}|https://hooks\.slack\.com/services/[A-Za-z0-9_-]{6,}/[A-Za-z0-9_-]{6,}/[A-Za-z0-9_-]{15,}|https?://[^/\s:@]{1,80}:[^/@\s]{4,120}@|(?:DB_PASSWORD|api[_-]?secret|client[_-]?secret|access[_-]?token)['"]?\s{0,10}[=:,]\s{0,10}['"][A-Za-z0-9+/._=-]{16,}['"]~i
PATTERN;
    check(preg_match($pattern,$data)===0,'Possible credential found. Remove it from the selected files or content and rotate exposed credentials. No matching value was logged.');
}

function security_lease($action,$token){
    check(is_string($token) && preg_match('/^[0-9a-f]{64}$/D',$token),'Invalid deployment reservation.');
    $owner=digest([opt('trust'),site(),$token]);
    if($action==='release'){
        check((opt('lease')['owner']??null)===$owner,'Reservation changed.');
        forget('lease');
    }else{
        check($action==='reserve' && !opt('lease') && !opt('interrupted') && !opt('recovery') && !opt('display_journal') &&
            !opt('pull_journal') && !opt('plugin_journal') && !opt('replace_pending') && (opt('pending')['expires']??0)<time(),
            'Resolve pending work before reserving the destination.');
        save('lease',['owner'=>$owner,'time'=>time()]);
    }
    return ['ok'=>true,'reserved'=>$action==='reserve'];
}
function security_publish($c,$callback){
    if(empty($c['target']))return $callback();
    $token=bin2hex(random_bytes(32));
    $lease=send('reserve',['token'=>$token]);
    check(!empty($lease['reserved']),'Upgrade the paired destination before publishing.');
    try{return $callback();}
    finally{
        try{send('release',['token'=>$token]);}
        catch(\Throwable $e){event('Could not release the destination reservation. Check its Rollback screen.',true);}
    }
}
function security_idle(){
    check(!opt('lease') && !opt('interrupted'),'A release is reserved or interrupted. Check Rollback before continuing.');
}
function security_recovery(){
    $job=opt('interrupted')?:opt('lease');
    if(!$job)return;
    box('Check interrupted work',gmdate('Y-m-d H:i:s',$job['time']).' UTC · '.($job['action']??'Paired Git publication'));
    echo '<p>Verify the other site and GitHub first. Clearing this marker does not undo any changes. Check the recovery tools below before retrying.</p>';
    if(opt('lease') && time()<$job['time']+180)echo '<p>Wait three minutes from the start before clearing an abandoned reservation.</p>';
    else{form('security_unlock','history',digest($job));submit('Clear interrupted marker',true,false);}
    echo '</section>';
}
function security_execute($input){
    $action=is_string($input['do']??null)?$input['do']:'';
    $result='Denied';
    try{
        check(access_allowed($action),'Your deployment policy blocks this action.');
        if($action!=='security_unlock' && !in_array($action,['audit_clear','revoke','clear','debug'],true))security_idle();
        if(security_factor_needed($action) && !($action==='software_receive' && !empty($input['decline'])))
            security_factor($input['sbd_factor']??'');
        unset($input['sbd_factor']);
        if($action==='security_unlock'){
            $job=opt('interrupted')?:opt('lease');
            check($job && !empty($input['confirm']) && digest($job)===($input['ticket']??'') &&
                (!opt('lease') || $job['time']+180<=time()),'Wait and refresh the recovery screen.');
            forget(opt('interrupted')?'interrupted':'lease');
            $result='Cleared';
            return 'Marker cleared. Check any remaining recovery points.';
        }
        if($action==='audit_clear'){
            check(!empty($input['confirm']) && digest(audit_rows())===($input['ticket']??''),'Refresh and confirm the audit history.');
            forget('audit');
            $result='Cleared';
            return 'Previous audit entries cleared.';
        }
        $result='Failed';
        $guard=isset(DeploymentRun::ACTIONS[$action]) || in_array($action,['display_apply','display_undo','backup_restore'],true);
        if($guard)save('interrupted',['action'=>$action,'time'=>time()]);
        try{
            $message=DeploymentRun::execute($input);
            $result='Completed';
            return $message;
        }finally{if($guard)forget('interrupted');}
    }finally{audit_record($action,$result);}
}
function security_export($action,$callback){
    try{
        check(access_allowed($action),'Your export permission is restricted.');
        security_idle();
        $callback();
        audit_record($action,'Prepared');
    }catch(\Throwable $e){
        audit_record($action,'Blocked');
        throw $e;
    }
}
