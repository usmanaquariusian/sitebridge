<?php
namespace SiteBridge\Deploy;
defined('ABSPATH') || exit;

function sb_link($tab,$label,$primary=false){
    echo '<a class="button '.($primary?'button-primary':'').'" href="'.esc_url(admin_url_for($tab)).'">'.esc_html($label).'</a> ';
}
function sb_branch($c,$stage){
    return $c['branches'][$stage]??$stage;
}
function sb_branches($input){
    $out=[];
    foreach(['staging','production'] as $stage){
        $name=trim($input[$stage.'_branch']??$stage);
        check(preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,62}$/D',$name),'Choose an existing simple branch name using letters, numbers, underscores or hyphens.');
        $out[$stage]=$name;
    }
    check($out['staging']!==$out['production'],'Choose two different branches.');
    return $out;
}
function sb_branch_inputs($c=[]){
    foreach(['staging'=>'Staging','production'=>'Live'] as $role=>$label)
        echo '<p><label>'.esc_html($label).' branch <input required type="text" pattern="[A-Za-z0-9][A-Za-z0-9_\-]{0,62}" name="'.esc_attr($role).'_branch" value="'.esc_attr($c?sb_branch($c,$role):($role==='production'?'main':'staging')).'"></label></p>';
}
function sb_pair_code($from,$key,$to){
    return strtoupper(substr(digest([$from,$key,$to]),0,10));
}
function sb_invites(){
    return array_filter(opt('invites'),static fn($r)=>$r['expires']>time() && $r['to']===site());
}
function sb_receive_invite($req){
    try{
        $body=$req->get_body();
        check(!opt('trust'),'Unavailable');
        check(is_ssl() && !is_multisite() && strlen($body)<2048 && function_exists('sodium_crypto_sign_verify_detached'),'Unavailable');
        $data=json_decode($body,true,6,JSON_THROW_ON_ERROR);
        check(is_array($data) && is_int($data['time']??null) && is_string($data['key']??null),'Invalid request');
        $from=$data['from']??'';$key=$data['key']??'';$to=$data['to']??'';
        $sig=$req->get_header('x-sitebridge')??'';
        check(is_string($from) && strlen($from)<400 && preg_match('~^https?://[A-Za-z0-9._-]+(?::[0-9]+)?(?:/[A-Za-z0-9._-]+)*$~D',$from)
            && $from!==site() && $to===site() && abs(time()-($data['time']??0))<180
            && preg_match('/^[a-f0-9]{64}$/D',$key) && preg_match('/^[a-f0-9]{128}$/D',$sig)
            && sodium_crypto_sign_verify_detached(hex2bin($sig),$body,hex2bin($key)),'Invalid request');
        return lock_call(static function()use($from,$key,$to,$body){
            $requests=sb_invites();
            $id=digest([$from,$key]);
            check(!opt('trust') && !isset($requests[$id]) && count($requests)<8 && !get_transient('sbd_invite_'.digest($body)),'Unavailable');
            set_transient('sbd_invite_'.digest($body),1,400);
            $requests[$id]=compact('from','key','to')+['expires'=>time()+1800];
            save('invites',$requests);
            return ['ok'=>true];
        });
    }catch(\Throwable $e){return new \WP_Error('sbd_invite','Connection request unavailable.',['status'=>403]);}
}
add_action('rest_api_init',static function(){
    register_rest_route('sitebridge/v1','/request',['methods'=>'POST','permission_callback'=>'__return_true','callback'=>__NAMESPACE__.'\\sb_receive_invite']);
});
function sb_pair_action($input){
    gh_ready();
    if($input['do']==='pair_request'){
        $to=untrailingslashit(trim($input['target']??''));
        $parts=wp_parse_url($to);
        check(str_starts_with($to,'https://') && !isset($parts['user']) && !isset($parts['query']) && !isset($parts['fragment']) && wp_http_validate_url($to) && $to!==site(),'Enter a public HTTPS destination home URL.');
        check(!opt('target') || opt('target')===$to,'Disconnect the previous destination first.');
        $from=site();$key=identity();
        $body=json(compact('from','key','to')+['time'=>time(),'nonce'=>bin2hex(random_bytes(16))]);
        $response=wp_safe_remote_post($to.'/?rest_route=/sitebridge/v1/request',[
            'headers'=>['Content-Type'=>'application/json','X-SiteBridge'=>bin2hex(sodium_crypto_sign_detached($body,sodium_crypto_sign_secretkey(pair())))],
            'body'=>$body,'redirection'=>0,'timeout'=>15,'limit_response_size'=>4096]);
        check(wp_remote_retrieve_response_code($response)===200 && (json_decode(wp_remote_retrieve_body($response),true)['ok']??false)===true,'Request failed. Check HTTPS, SiteBridge 5.2 or later, and existing trusted sources on the destination.');
        save('target',$to);save('requested',time()+1800);
        return 'Open Notifications on the destination and enter this code from Settings. '.sb_pair_code($from,$key,$to);
    }
    $requests=sb_invites();
    $id=$input['request']??'';
    $r=$requests[$id]??null;
    check($r && digest($r)===($input['ticket']??''),'The request expired or changed.');
    unset($requests[$id]);
    if(!empty($input['decline'])){
        save('invites',$requests);
        return 'Request declined.';
    }
    check(!opt('trust') && is_ssl() && !empty($input['confirm']) && hash_equals(sb_pair_code($r['from'],$r['key'],site()),strtoupper(trim($input['code']??''))),'Verify the code shown on the sending site and confirm the source.');
    save('trust',['from'=>$r['from'],'key'=>$r['key'],'host'=>site()]);
    forget('invites');
    event('Approved Standard connection.');
    return 'Standard connected. Content and plugin requests require separate approval.';
}
function sb_requests(){
    foreach(sb_invites() as $id=>$r){
        box('Standard connection request',$r['from'].' wants to send updates. Only approve a source you administer. The address is supplied by the sender.');
        form('pair_decide','inbox',digest($r));
        echo '<input type="hidden" name="request" value="'.esc_attr($id).'"><p><label>Verification code from the sending site’s Settings <input type="text" name="code" maxlength="10" required autocomplete="off"></label></p>
        <label><input type="checkbox" name="confirm" value="1" required> I verified the source and trust its administrators.</label><br>
        <button class="button" name="decline" value="1" formnovalidate>Decline</button> ';
        submit('Approve connection');echo '</section>';
    }
}
function sb_scan(){
    static $scan=null;
    if($scan!==null)return $scan;
    $scan=['connected'=>false,'error'=>'','diff'=>array_fill_keys(['core','db','plugins','settings','code','runtime','schema'],[]),'updates'=>[],'blocks'=>[]];
    if(!opt('target'))return $scan;
    try{
        $reply=send('scan',[]);
        $here=inventory();$there=$reply['inventory'];
        $p=plan($here,$there);
        $updates=upgrades($p);
        unset($updates['sitebridge-deployment-manager/sitebridge-deployment-manager.php']);
        set_transient('sbd_checked_'.digest([site(),opt('target')]),time(),MONTH_IN_SECONDS);
        $scan=['connected'=>true,'error'=>'']+$p+compact('updates','reply','here','there');
    }catch(\Throwable $e){$scan['error']=$e instanceof Notice?$e->getMessage():'Comparison unavailable. Check Diagnostics.';}
    return $scan;
}
function sb_branch_status(){
    $c=manual_config()?:gh_config();
    if(!$c)return opt('gh_config') || opt('manual')?['error'=>'Review GitHub settings before sending code.']:[];
    if(!gh_allowed())return ['error'=>'GitHub comparison unavailable with current permissions.'];
    try{
        $token=gh_token($c['installation'],$c['repo']);
        if(MANUAL_DELIVERY && isset($c['role']) && $c['role']!=='local'){
            $p=pull_preview($c,$token);
            return ['incoming'=>$p['head']!==$c['head'],'count'=>count($p['changed']),'conflicts'=>count($p['conflicts']),'branch'=>sb_branch($c,$p['branch'])];
        }
        $p=gh_preview($c,$token);
        return ['count'=>count($p['changed']),'incoming'=>false,'conflicts'=>count(array_unique(array_merge($p['missing'],$p['different']))),'push'=>$p];
    }catch(\Throwable $e){return ['error'=>'GitHub comparison unavailable. Open Changes → GitHub for details.'];}
}
function sb_branch_notice($scan){
    if(empty($scan['branch']['incoming']))return;
    box('New commit on '.$scan['branch']['branch'],$scan['branch']['count'].' tracked files differ. Review the commit and any separate plugin requests.');
    sb_link('github','Review pull',true);echo '</section>';
}
function sb_totals($scan){
    $d=$scan['diff'];
    return ['plugins'=>count(array_diff_key($d['plugins'],['sitebridge-deployment-manager/sitebridge-deployment-manager.php'=>1]))+count($d['core'])+count(sb_offers()),
        'database'=>count($d['db'])+count($d['schema'])+count($d['settings']),
        'github'=>max(count($d['code']),$scan['branch']['count']??0)];
}
function sb_connections($scan){
    $manual=manual_config();$auto=gh_config();$trust=opt('trust');
    $dest=opt('target','');
    $in=($trust['host']??'')===site()?$trust['from']:'';
    $repo=$manual?:$auto;
    $standard=$scan['connected']?'Connected':($dest?(opt('requested',0)>time()?'Awaiting approval':'Check connection'):($in?'Connected':'Disconnected'));
    $scope=$manual?($manual['role']==='production'?'production':'staging'):($auto['stage']??'staging');
    return [
        'Standard'=>[$standard,trim(($dest?'Send to '.$dest:'').($in?' · Receive from '.$in:''),' ·')?:'Approve WordPress content and plugin updates between two sites.','connections'],
        'GitHub'=>[$repo?'Connected':(opt('gh_app')?'Authorized':'Disconnected'),$repo?$repo['name'].' · '.sb_branch($repo,$scope):'Choose your private repository and deployment branches.','gitsettings'],
        'Advanced CI/CD'=>[$auto && !$manual?'Connected':($manual?'Manual delivery':'Not configured'),$auto && !$manual?'GitHub Actions · '.$auto[$auto['stage'].'_workflow']:'Use a reviewed workflow and server receiver for automatic code delivery.',($auto && !$manual)?'setup':'gitsettings']
    ];
}
function sb_cards($scan){
    echo '<div class="sb-grid sb-cards">';
    foreach(sb_connections($scan) as $title=>[$state,$detail,$tab]){
        echo '<section><span class="sb-chip '.($state==='Connected'?'ok':'').'">'.esc_html($state).'</span><h2>'.esc_html($title).'</h2><p>'.esc_html($detail).'</p>';
        sb_link($tab,match($state){'Connected'=>'Manage','Disconnected'=>'Connect','Not configured'=>'Set up',default=>'Review'});
        echo '</section>';
    }
    echo '</div>';
}
function sb_settings($scan){
    $dest=opt('target','');$trust=opt('trust');
    box('Standard connection','Send from this website to a different WordPress site running SiteBridge. Approve requests under Notifications on the receiver.');
    if($dest){
        echo '<p><b>'.esc_html($dest).'</b> · '.esc_html(sb_connections($scan)['Standard'][0]).'</p>';
        if(!$scan['connected'] && opt('requested',0)>time())echo '<p>Enter this code on the destination <code>'.esc_html(sb_pair_code(site(),identity(),$dest)).'</code></p>';
        if($scan['error'])echo '<p>'.esc_html($scan['error']).'</p>';
        form('target','connections');echo '<input type="hidden" name="target" value="">';submit('Disconnect destination',true,false);
    }
    if(!$dest || !$scan['connected']){
        form('pair_request','connections');
        echo '<p><label>Destination website<br><input name="target" type="url" value="'.esc_attr($dest).'" required placeholder="https://staging.example.com"></label></p>';
        submit($dest?'Send request again':'Request connection');
    }
    if($trust){
        echo '<hr><p>Receiving from <strong>'.esc_html($trust['from']).'</strong></p>';
        form('revoke','connections');submit('Disconnect source',true,false);
    }else echo '<p>Incoming connection requests appear under Notifications. Approval requires HTTPS.</p>';
    echo '</section>';
}
function sb_recovery_guide($detail=false){
    $items=[];
    $manual=opt('pull_journal')?:opt('pull_backup');
    $plugin=opt('plugin_journal')?:opt('plugin_backup');
    $website=opt('replace_pending')?:opt('site_backup');
    $history=opt('history');
    $interrupted=opt('replace_pending') || opt('pull_journal') || opt('plugin_journal') || opt('recovery');
    if($website)$items['Whole website']='Restores earlier tables and overwritten files. Back up newer orders and users before continuing.';
    if($plugin)$items['Plugin files']='Check that the temporary backup still exists. Database migrations need separate recovery.';
    if($manual)$items['Pulled files']=MANUAL_DELIVERY?'Restores files here only. The branch stays unchanged.':'Use the original edition for this recovery. Keep your existing connection.';
    if(opt('recovery') || $history)$items['Content']=opt('recovery')?'Inspect interrupted edits before recovering.':'Restore the newest release first. Later edits can prevent recovery. Uploaded files remain.';
    $c=gh_config();
    if($c && (opt('gh_history')[0]['origin']??'')===digest($c))$items['GitHub commit']='A reversal creates a new commit and can start a deployment. Verify the branch head first.';
    $heading=$interrupted?'Recovery needed':($items?'Recovery records':'No recovery records yet');
    echo '<section class="sb-recovery"><h2>'.esc_html($heading).'</h2>';
    if(!$items)echo '<p>Keep a separate file and database backup. Recovery options appear here after supported changes.</p>';
    elseif(!$detail)echo '<p>'.esc_html(implode(' · ',array_keys($items))).'. Review availability before relying on a restore point.</p>';
    else{
        echo '<p>Confirm this site before restoring <strong>'.esc_html(site()).'</strong>. Pause edits and take a current backup.</p><dl>';
        foreach($items as $type=>$hint)echo '<dt><strong>'.esc_html($type).'</strong></dt><dd>'.esc_html($hint).'</dd>';
        echo '</dl>';
    }
    if($detail){
        echo '<p>If WordPress cannot open, use your host backup or independent deployment receiver. Verify the homepage and admin login after recovery.</p>';
        sb_link('log','Open diagnostics');
    }else sb_link('history','Review rollback options');
    echo '</section>';
}
function sb_order($scan,$counts){
    $totals=sb_totals($scan);
    $steps=[
        ['Code','github',$totals['github'],'Review tracked files and verify delivery.'],
        ['Software','plugins',$totals['plugins'],'Match active versions on both sites.'],
        ['Database','database',$totals['database'],'Finish native updates and compare settings.'],
        ['Content','content',$counts['changes']??null,'Preview selected records before sending.']
    ];
    echo '<h2>Deployment order</h2><ol class="sb-grid sb-order">';
    foreach($steps as $i=>[$label,$tab,$count,$hint]){
        $unknown=(!$scan['connected'] && (!$count || $tab==='content')) || $count===null || ($tab==='github' && !empty($scan['branch']['error']));
        $status=$unknown?'Check status':($count?$count.' to review':'No differences');
        if($tab==='github' && !empty($scan['branch']['conflicts']))$status='Conflict';
        if(!$unknown && $tab==='content' && !empty($counts['conflicts']))$status='Review conflicts';
        if($tab==='content' && !empty($scan['blocks']))$status='Blocked';
        echo '<li><a href="'.esc_url(admin_url_for($tab)).'"><strong>'.esc_html(($i+1).' · '.$label).'</strong><span>'.esc_html($status).'</span></a><p>'.esc_html($hint).'</p></li>';
    }
    echo '</ol>';
    if(!empty($scan['blocks'])){
        echo '<div class="sb-alert"><strong>Before sending content</strong><p>'.esc_html(implode(' ',$scan['blocks'])).'</p>';
        sb_link('checks','Compare environments');echo '</div>';
    }
    if(!empty($scan['branch']['error']))echo '<p>'.esc_html($scan['branch']['error']).'</p>';
}
function sb_home($scan,$counts,$pending,$warning,$catalog=[]){
    $n=sb_totals($scan);$updates=count($scan['updates']);$offers=count(sb_offers());
    $content=$counts['changes']??0;
    $code=$n['github']>0;
    [$title,$hint,$to,$button]=match(true){
        (bool)(opt('replace_pending')||opt('pull_journal')||opt('recovery')||opt('plugin_journal'))=>['Recovery needed','Resolve the interrupted deployment first.','history','Open rollback'],
        !empty($scan['reply']['recovery'])=>['Destination needs recovery','Open Rollback on the receiving site before sending more changes.','checks','Compare environments'],
        !empty($scan['reply']['pending'])=>['Waiting for destination approval','Review the release in Notifications on the destination.','waiting','View sent content'],
        (bool)sb_invites()=>['New connection request','Verify the sending site before approval.','inbox','View notifications'],
        !empty($scan['branch']['conflicts'])=>['Code conflict','Review missing paths and local edits before deploying.','github','Review conflicts'],
        !empty($scan['branch']['incoming'])=>['Code ready to pull','Check the latest commit on the receiving branch.','github','Review pull'],
        !empty($scan['branch']['error'])=>['GitHub comparison unavailable','Check repository access before deciding what to deploy.','github','Check GitHub'],
        $code=>['Code changes to review','Review the GitHub branch before deployment.','github','Review code'],
        $offers>0=>['Plugin update ready','Review the requested version and back up this site before installing.','plugins','Review and pull'],
        $updates>0=>[$updates.' plugin update'.($updates===1?'':'s').' to send',implode(', ',array_map(static fn($file,$v)=>ucfirst(dirname($file)).' '.$v['old'].' → '.$v['new'],array_keys($scan['updates']),array_values($scan['updates']))).' · Update the destination before sending content.','plugins','Review updates'],
        (bool)$scan['error']=>[opt('requested',0)>time()?'Awaiting connection approval':'Destination unavailable',$scan['error'],'connections','Check settings'],
        $pending=>['Content waiting for approval','Review the incoming release.','inbox','View notifications'],
        !empty($scan['blocks'])=>['Content transfer blocked',$scan['blocks'][0],'checks','Review blockers'],
        $n['database']>0=>['Database differences to review','Check native upgrade markers, settings and schema.','database','Review differences'],
        (bool)$warning=>['Comparison incomplete','Content approval status is unknown. Refresh after checking the connection.','connections','Check connection'],
        !empty($counts['conflicts'])=>['Content needs review','Check destination edits, pending versions and blocked records.','send','Inspect all content'],
        $content>0=>[$content.' content changes','Select pages and posts for approval.','content','Review content'],
        guide_new()=>['Welcome to SiteBridge','Choose this site’s role and get a step-by-step checklist for your first deployment.','guide','Start setup'],
        guide_profile() && !$scan['connected'] && !opt('trust')=>['Continue setup','Review your next connection and verification steps.','guide','Open my checklist'],
        !$scan['connected'] && !opt('trust')=>['Connect your first site','Export a copy or connect a matching destination.','connections','Connect sites'],
        default=>['Deployment overview',$warning?:'Review your connections and check for updates.','changes','View changes']
    };
    echo '<div class="sb-home"><small>DEPLOYMENT OVERVIEW</small><h2>'.esc_html($title).'</h2><p>'.esc_html($hint).'</p>';
    sb_link($to,$button,true);echo '</div>';sb_route($scan);
    echo '<details><summary>Connections</summary>';sb_cards($scan);echo '</details>';
    sb_branch_notice($scan);
    sb_order($scan,$warning?[]:$counts);
    sb_release_preview($scan,$counts,$catalog,$warning);
    sb_timeline();
    sb_link('backups','Manage backups');
    sb_recovery_guide();
}
function sb_changes($scan,$counts){
    $totals=sb_totals($scan);
    echo '<div class="sb-metrics">';
    foreach(['plugins'=>'Software','database'=>'Database','content'=>'Content','github'=>'Code'] as $key=>$title){
        $num=$key==='content'?($counts['changes']??0):$totals[$key];
        if(($key==='content' && (!$scan['connected'] || !isset($counts['changes']))) || ($key==='github' && !empty($scan['branch']['error'])) || (!$scan['connected'] && !$num && !($key==='github' && isset($scan['branch']['count']))))$num='—';
        echo '<a href="'.esc_url(admin_url_for($key)).'"><strong>'.esc_html($num).'</strong>'.esc_html($title).' <span>→</span></a>';
    }
    echo '</div><p>Software includes plugin, theme and core differences. Database checks cover version markers, selected settings and schema. Code shows the larger of the managed file differences against the destination and the branch.</p>';
    if($scan['error'])echo '<p>'.esc_html($scan['error']).'</p>';
    if(!empty($scan['branch']['error']))echo '<p>'.esc_html($scan['branch']['error']).'</p>';
}
function sb_environment($scan,$tab){
    if(!$scan['connected']){
        box('This website',site());
        $current=inventory();
        foreach($current['runtime']+$current['core'] as $key=>$value)echo '<p>'.esc_html($key.' · '.$value).'</p>';
        echo '<p>'.esc_html($scan['error']?:'Connect a destination to compare sites.').'</p>';sb_link('connections','Standard settings');echo '</section>';return;
    }
    $db=$tab==='database';
    if($db && !$scan['blocks'])display_panel();
    box($db?'Database review':'Environment',site().' → '.target());
    if($scan['blocks'])echo '<div class="sb-alert"><b>Before sending content</b><p>'.esc_html(implode(' ',$scan['blocks'])).'</p></div>';
    sb_link('plugins','Software updates');sb_link('github','Review code');sb_link($tab,'Refresh');
    echo '</section>';
    foreach(($db?['db'=>'Database versions','schema'=>'Table structures','settings'=>'Site settings']:['core'=>'WordPress and themes','runtime'=>'Server','plugins'=>'Installed plugins','code'=>'Managed code']) as $k=>$title){
        $diff=$scan['diff'][$k];
        box($title.' · '.count($diff).' differences');
        $hash=in_array($k,['schema','settings','code'],true);
        if($k==='db')echo '<p>Install the matching plugin first. Run its own updater if requested, then refresh. Version markers cannot be copied safely.</p>';
        if($hash)echo '<p>Review changes separately. Intentional differences between environments can remain.</p>';
        echo '<div class="list"><table class="widefat"><thead><tr><th>Item</th><th>Source</th><th>Destination</th></tr></thead><tbody>';
        foreach($diff+($hash?[]:array_diff_key($scan['here'][$k],$diff)) as $key=>$unused){
            echo '<tr><td>'.esc_html($key).'</td>';
            foreach(['here','there'] as $side){
                $val=$scan[$side][$k][$key]??'Missing';
                echo '<td>'.esc_html($hash && $val!=='Missing'?substr($val,0,10):$val).'</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div></section>';
    }
}
