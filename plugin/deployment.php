<?php
namespace SiteBridge\Deploy;
defined('ABSPATH') || exit;

// Keep a short site-local activity record. Never store request data, exceptions or approval tickets.
final class DeploymentRun {
    private static $row=[];
    const ACTIONS=[
        'send'=>'Send content','apply'=>'Apply content','restore'=>'Undo content','recover'=>'Recover content',
        'software_send'=>'Send plugin version','software_receive'=>'Install plugin','software_undo'=>'Undo plugin',
        'gh_push'=>'Publish code','gh_rollback'=>'Reverse commit','pull_apply'=>'Pull code','pull_undo'=>'Undo pull'
    ];
    static function point($action){
        $point=match($action){
            'apply'=>opt('history')[0]??[],
            'software_receive'=>opt('plugin_backup'),
            'pull_apply'=>MANUAL_DELIVERY?opt('pull_backup'):[],
            'gh_push'=>opt('gh_history')[0]??[],
            default=>[]
        };
        return $point?digest($point):'';
    }
    static function phase($name,$count=null){
        if(!self::$row)return;
        self::$row['steps'][]=[$name,time()];
        if($count!==null)self::$row['count']=$count;
        // Losing telemetry must never turn a completed write into a failed deployment.
        try{
            $rows=opt('timeline');
            $rows[self::$row['id']]=self::$row;
            update_option('sbd_timeline',array_slice($rows,-25,null,true),false);
        }catch(\Throwable $ignored){}
    }
    static function execute($input){
        $action=$input['do']??'';
        if(!isset(self::ACTIONS[$action]) || ($action==='software_receive' && !empty($input['decline'])))return operation($input);
        $id='r'.bin2hex(random_bytes(6));
        $start=time();
        $before=self::point($action);
        $run=$input['sbd_progress']??'';
        $channel=is_string($run) && preg_match('/^[a-f0-9]{32}$/D',$run)?digest($run):'';
        self::$row=compact('id','action','start','channel')+['steps'=>[],'state'=>'Running','point'=>'','count'=>null];
        self::phase('Preflight');
        try{
            $message=operation($input);
            $point=self::point($action);
            if($point!==$before)self::$row['point']=$point;
            self::$row['state']=match($action){
                'send','software_send'=>'Sent for approval',
                'gh_push','gh_rollback'=>'Committed',
                'restore','recover','software_undo','pull_undo'=>'Restored',
                default=>'Completed'
            };
            self::phase(self::$row['state']);
            return $message;
        }catch(\Throwable $e){
            $last=end(self::$row['steps'])[0];
            $message=$e instanceof Notice?$e->getMessage():'';
            self::$row['reason']=match(true){
                str_contains($message,'Public page check failed')=>'The health check failed. Check server logs and loopback access.',
                str_contains($message,'Git updated.')=>'Git changed but the notification failed. Verify the branch before resending.',
                str_contains($message,'expired')=>'The approval expired or the connection changed. Request a fresh preview.',
                str_contains($message,'changed')=>'The reviewed state changed. Compare both copies before continuing.',
                str_contains($message,'database')=>'A database check failed. Review storage, permissions and native migrations.',
                default=>''
            };
            self::$row['state']=match($last){
                'Recovered'=>'Reverted','Recovery'=>'Check recovery',default=>'Failed'
            };
            self::phase(self::$row['state']);
            throw $e;
        }finally{
            automation_notify(self::ACTIONS[$action].' · '.self::$row['state']);
            self::$row=[];
        }
    }
}
function sb_timeline($limit=5){
    $rows=array_slice(array_reverse(opt('timeline')),0,$limit);
    echo '<section><h2>Deployment timeline</h2>';
    if(!$rows)echo '<p>Future sends, installs and reversals on this site will appear here.</p>';
    foreach($rows as $row){
        $steps=$row['steps'];
        $last=end($steps)[1];
        $state=$row['state'];
        if($state==='Running' && time()-$last>300)$state='Status unknown';
        $action=$row['action'];
        $name=DeploymentRun::ACTIONS[$action];
        if($row['count']!==null)$name.=' · '.$row['count'].($row['count']===1?' item':' items');
        echo '<details><summary>'.esc_html($name.' · '.$state.' · '.gmdate('Y-m-d H:i:s',$row['start']).' UTC').'</summary>';
        echo '<p>'.esc_html('#'.$row['id'].' · '.($last-$row['start']).'s to last event').'</p><ol>';
        foreach($steps as [$label,$when])echo '<li>'.esc_html(gmdate('H:i:s',$when).' · '.$label).'</li>';
        echo '</ol>';
        if($row['point'] && $row['point']===DeploymentRun::point($action) && ($action!=='gh_push' || (opt('gh_history')[0]['origin']??'')===digest(gh_config())))sb_link('history','Review rollback');
        if($state==='Committed')echo '<p>Check the receiving branch and site health before continuing.</p>';
        if($state==='Sent for approval')echo '<p>Open Notifications on the receiving site to review the request.</p>';
        if(in_array($state,['Failed','Reverted','Check recovery','Status unknown'],true)){
            if(!empty($row['reason']))echo '<p>'.esc_html($row['reason']).'</p>';
            $phase=$steps[max(0,count($steps)-2)][0];
            echo '<p>'.esc_html(match($phase){
                'Preflight'=>'Check permissions, versions and the latest preview.',
                'Verification'=>'Check site health and the destination logs.',
                'Backup'=>'Check free space and file permissions.',
                'Recovered'=>'Recovery completed. Verify the site before trying again.',
                default=>'Inspect the destination and recovery records before retrying.'
            }).'</p>';
            sb_link('log','Check diagnostics');
        }
        echo '</details>';
    }
    if($limit<25 && count(opt('timeline'))>$limit)sb_link('log','See all activity');
    echo '</section>';
}
add_action('wp_ajax_sbd_progress',static function(){
    check_ajax_referer('sbd_progress');
    if(!admin_ok())wp_send_json_error(null,403);
    $run=sanitize_key(wp_unslash($_POST['run']??''));
    if(!preg_match('/^[a-f0-9]{32}$/D',$run))wp_send_json_error(null,400);
    foreach(array_reverse(opt('timeline')) as $row){
        if($row['channel']===digest($run))wp_send_json_success(['phase'=>end($row['steps'])[0]]);
    }
    wp_send_json_success([]);
});
function sb_progress_script(){
    echo '<div hidden id="sb-progress" class="notice notice-info inline" role="status" tabindex="-1"></div><script>
    (() => {
        const actions='.wp_json_encode(array_keys(DeploymentRun::ACTIONS)).';
        const nonce='.wp_json_encode(wp_create_nonce('sbd_progress')).';
        const panel=document.getElementById("sb-progress");
        let busy=false;
        document.addEventListener("submit",async event=>{
            const form=event.target, action=form.elements.namedItem("do")?.value;
            if(!window.fetch || !window.crypto?.getRandomValues || typeof ajaxurl==="undefined" || event.defaultPrevented || !form.closest(".sbd") || !actions.includes(action) || event.submitter?.name==="decline")return;
            event.preventDefault();
            if(busy)return;
            const data=new FormData(form);
            const run=Array.from(crypto.getRandomValues(new Uint8Array(16)),v=>v.toString(16).padStart(2,"0")).join("");
            data.set("sbd_progress",run);
            busy=true;
            panel.hidden=false;
            panel.textContent="Checking the request. Keep this tab open.";
            panel.focus();
            let timer;
            async function poll(){
                try{
                    const response=await fetch(ajaxurl,{method:"POST",body:new URLSearchParams({action:"sbd_progress",_ajax_nonce:nonce,run})});
                    const {data}=await response.json();
                    if(busy && data?.phase)panel.textContent=data.phase+" · Keep this tab open.";
                }catch{}
                if(busy)timer=setTimeout(poll,1800);
            }
            timer=setTimeout(poll,900);
            try{
                const response=await fetch(form.getAttribute("action"),{method:"POST",body:data,redirect:"error"});
                const result=await response.json();
                if(!result.success || !result.data?.redirect)throw Error();
                const url=new URL(result.data.redirect,location.href);
                if(url.origin!==location.origin)throw Error();
                location.assign(url.href);
            }catch{
                panel.textContent="Result unknown. Refresh Home and check the timeline and receiving site before retrying.";
                panel.focus();
            }finally{busy=false;clearTimeout(timer);}
        });
    })();</script>';
}

function sb_route($scan){
    $role=guide_suggest();
    $manual=manual_config();
    $repo=$manual?:gh_config();
    $target=opt('target','');
    $trust=opt('trust');
    $from=($trust['host']??'')===site()?$trust['from']:'';
    $previous=['production'=>'staging','staging'=>'local'][$role]??'';
    $next=['local'=>'staging','staging'=>'production'][$role]??'';
    $checked=get_transient('sbd_checked_'.digest([site(),$target]));
    echo '<h2>Deployment path</h2>';
    if(!$role || ($from && !$previous) || ($target && !$next)){
        echo '<p>Confirm the role of this site and the order of your connections in the setup guide.</p>';
        sb_link('guide','Choose site role');
    }
    echo '<div class="sb-grid sb-route">';
    foreach(['local','staging','production'] as $stage){
        $thisSite=$stage===$role;
        $out=$next===$stage && $target;
        $in=$previous===$stage && $from;
        $address=$thisSite?site():($out?$target:($in?$from:''));
        $status=match(true){
            $thisSite=>'This site',
            $out=>$scan['connected']?'Verified':(opt('requested',0)>time()?'Awaiting approval':'Check connection'),
            $in=>'Source approved',
            default=>'No direct connection'
        };
        echo '<section><span class="sb-chip">'.esc_html($status).'</span><h3>'.esc_html(ucfirst($stage)).'</h3>';
        if($address)echo '<p>'.esc_html($address).'</p>';
        if($in || $out)echo '<strong>Standard</strong>';
        if($repo && $stage!=='local' && (($manual && $stage===$role) || $repo['stage']===$stage))
            echo '<p>'.esc_html(($manual?'GitHub':'Advanced CI/CD').' · '.sb_branch($repo,$stage)).'</p>';
        if($out || $in)echo '<p>Last successful scan · '.esc_html($out && $checked?gmdate('Y-m-d H:i:s',$checked).' UTC':'Unknown').'</p>';
        echo '</section>';
    }
    echo '</div>';
}
function sb_release_preview($scan,$counts,$catalog,$warning){
    $branch=$scan['branch']??[];
    $target=opt('target','');
    $online=$scan['connected'];
    $conflicts=$counts['conflicts']??0;
    $codeIssues=$branch['conflicts']??0;
    $changes=array_filter($catalog,static fn($row)=>$row['group']==='changes' && empty($row['conflict']));
    $busy=opt('recovery') || opt('pull_journal') || opt('plugin_journal') || opt('replace_pending') ||
        !empty($scan['reply']['recovery']) || !empty($scan['reply']['pending']) || (opt('pending')['expires']??0)>=time();
    echo '<section class="sb-preview"><h2>Release preview</h2><p>'.($target?'Sending to <strong>'.esc_html($target).'</strong>':'No outgoing destination selected.').'</p>';
    if($target && (!$online || $warning))echo '<p><strong>Comparison incomplete.</strong> Refresh after checking the destination. Local estimates cannot confirm a match.</p>';
    if($busy)echo '<p>Resolve pending approvals or recovery on both sites before continuing.</p>';
    if($codeIssues || $conflicts)echo '<p><strong>Review conflicts</strong> · '.(int)$codeIssues.' code paths · '.(int)$conflicts.' content records. Check both copies before overwriting anything.</p>';
    if($conflicts)sb_link('send','Inspect all content');
    if($codeIssues)sb_link('github','Inspect code');
    if($online){
        echo '<p>'.count($scan['diff']['code']).' managed file differences between sites · '.count($scan['updates']).' newer active plugins · '.(int)($counts['waiting']??0).' awaiting approval</p>';
        echo '<details><summary>Review scope and exclusions</summary>';
        foreach(['code'=>'Files','plugins'=>'Plugins','core'=>'Core and themes','db'=>'Version markers','schema'=>'Table structures','settings'=>'Settings'] as $key=>$title){
            if($scan['diff'][$key])echo '<p><b>'.esc_html($title).'</b> · '.esc_html(implode(', ',array_slice(array_keys($scan['diff'][$key]),0,20))).'</p>';
        }
        foreach($scan['review']??[] as $note)echo '<p>'.esc_html($note).'</p>';
        echo '<p>Only selected posts, supported fields and linked media travel with content. Orders, customer accounts, stock, arbitrary tables and untracked code stay outside this transfer.</p></details>';
    }
    if(backup_policy()['required'])echo '<p>Local restore point required before this site applies content, pulls files or installs an approved plugin.</p>';
    echo '<p><b>Independent backup · Unverified.</b> Take a host backup before deployment. Content rollback retains uploads. File recovery cannot reverse database upgrades.</p>';
    if(!empty($branch['push']['unknown']))echo '<p>'.count($branch['push']['unknown']).' untracked files excluded. Review them separately in GitHub.</p>';
    $clear=$online && $target && !$busy && !$warning && !$codeIssues && empty($branch['error']) && !sb_offers();
    if(!empty($branch['incoming']))sb_link('github','Review incoming commit');
    elseif(!empty($branch['count']) || $scan['diff']['code']){
        $c=gh_config();
        if($clear && $c && $c['stage']==='staging' && !empty($branch['push']) && automation_may_push($c,$branch['push'])){
            echo '<h3>Push tracked files to '.esc_html(sb_branch($c,'staging')).'</h3><p>'.esc_html($c['name']).' · '.($c['private']?'Private':'Public').' · Workflows may start immediately.</p>';
            foreach($branch['push']['changed'] as $path=>$hash)echo '<p><code>'.esc_html($path).'</code></p>';
            form('gh_push','overview',digest([$c,$branch['push']]));
            echo '<label><input type="checkbox" required name="confirm" value="1"> I reviewed these files and approve the staging commit.</label> ';
            submit('Push to staging');
        }else sb_link('github','Review code first');
    }elseif($clear && $scan['updates']){
        if(count($scan['updates'])===1 && !$scan['diff']['core'] && gh_allowed()){
            $file=array_key_first($scan['updates']);
            sb_update_card($scan,$file,$scan['updates'][$file]);
        }else sb_link('plugins','Review plugin versions',true);
    }elseif($clear && !$scan['blocks'] && !$conflicts && $changes){
        $ids=array_slice(array_keys($changes),0,MAX_ITEMS);
        form('preview','content');
        echo '<p>Compare '.count($ids).' of '.count($changes).' content changes. Review the batch before sending.</p>';
        foreach($ids as $id)echo '<input type="hidden" name="ids[]" value="'.(int)$id.'">';
        submit('Preview content batch');
    }
    echo '</section>';
}
