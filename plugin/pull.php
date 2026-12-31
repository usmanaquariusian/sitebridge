<?php
namespace SiteBridge\Deploy;
defined('ABSPATH') || exit;

function manual_pair($input){
    gh_ready();
    check(!opt('gh_config') && !opt('manual'),'Disconnect the previous delivery method first.');
    $r=gh_discover();
    check(!empty($input['confirm']) && hash_equals(digest($r),$input['ticket']??'') && $r['private'],'Review one private site repository.');
    $role=$input['role']??'';
    check(!guide_profile() || guide_profile()['role']===$role,'Review the site role in Setup guide.');
    check(empty(opt('gh_app')['readonly']) || $role==='production','This app is read-only. Choose production.');
    check(in_array($role,['local','staging','production'],true),'Choose a site role.');
    check(!opt('pull_journal'),'Resolve pending file recovery before switching.');
    $token=gh_token($r['installation'],$r['repo']);
    $r['branches']=sb_branches($input);
    $branch=$role==='production'?'production':'staging';
    $head=gh_tip($r,$token,$branch);
    [$tree,$files,$paths]=gh_index($r,$token,$head);
    automation_manual_guard($paths,$branch);
    check($files && !array_diff_key($files,gh_sources()),'Use a site repository with matching tracked theme or MU files on this site.');
    $c=$r+['role'=>$role,'site'=>site(),'target'=>opt('target',''),'stage'=>$role==='local'?'staging':'production'];
    if($role!=='local'){
        $initial=pull_local($files);
        check($initial===$files,'Pair after copying the same files to the branch and the destination. Resolve existing differences before enabling pulls.');
        $c['base']=$initial;
        $c['head']=$head;
    }
    save('manual',$c);
    forget('gh_config');
    forget('pull_backup');
    return 'Connected as '.$role.'. Open GitHub to review changes.';
}
function pull_local($files){
    $paths=gh_sources();
    check(!array_diff_key($files,$paths),'A managed file is missing. Review file additions or deletions separately.');
    $local=[];
    foreach($files as $name=>$sha){
        $data=gh_read($paths[$name]);
        $local[$name]=sha1('blob '.strlen($data)."\0".$data);
    }
    return $local;
}
function pull_preview($c,$token){
    $branch=$c['role'];
    check(in_array($branch,['staging','production'],true),'This site is a sender.');
    $head=gh_tip($c,$token,$branch);
    [, $files,$paths]=gh_index($c,$token,$head);
    automation_manual_guard($paths,$branch);
    check(!array_diff_key($files,$c['base']) && !array_diff_key($c['base'],$files),'Managed paths changed. Review additions or deletions separately.');
    $local=pull_local($files);
    $conflicts=array_keys(array_diff_assoc($local,$c['base']));
    $changed=array_keys(array_diff_assoc($files,$local));
    return compact('branch','head','files','local','conflicts','changed');
}
function pull_swap($path,$expected,$bytes){
    check(!is_link($path) && is_file($path) && wp_is_writable(dirname($path)) && hash_file('sha256',$path)===$expected,'A file changed or is not writable. Refresh before pulling.');
    replace_install($path,$expected,hash('sha256',$bytes),fileperms($path)&0777,static function($out)use($bytes){
        check($out->fwrite($bytes)===strlen($bytes),'Incomplete code write.');
    });
}
function pull_reverse($job){
    check($job && $job['before']['site']===site(),'No matching recovery point.');
    $paths=gh_sources();
    foreach($job['entries'] as $name=>$entry){
        check(isset($paths[$name]) && in_array(hash_file('sha256',$paths[$name]),[$entry['old'],$entry['new']],true),'Newer edits prevent automatic restoration of '.$name);
    }
    foreach(array_reverse($job['entries'],true) as $name=>$entry){
        if(hash_file('sha256',$paths[$name])!==$entry['old'])pull_swap($paths[$name],$entry['new'],base64_decode($entry['backup'],true));
    }
    save('manual',$job['before']);
    purge();
    forget('pull_journal');
}
function pull_execute($input){
    gh_ready();
    $c=manual_config();
    check($c && !empty($input['confirm']) && wp_is_file_mod_allowed('sitebridge') && current_user_can('edit_themes') && current_user_can('edit_plugins'),'Confirm this change as an administrator with file editing enabled.');
    check(!opt('pending') && !opt('recovery'),'Finish pending content or recovery first.');
    if($input['do']==='pull_undo'){
        $job=opt('pull_journal')?:opt('pull_backup');
        check($job && hash_equals(digest($job),$input['ticket']??''),'Recovery point changed.');
        save('pull_journal',$job);
        pull_reverse($job);
        forget('pull_backup');
        probe(site().'/');
        return 'Previous code restored on this site only. The branch is unchanged.';
    }
    check(!opt('pending') && !opt('recovery') && !opt('pull_journal'),'Finish pending content or recovery first.');
    $token=gh_token($c['installation'],$c['repo']);
    $p=pull_preview($c,$token);
    check(hash_equals(digest([$c,$p]),$input['ticket']??'') && !$p['conflicts'] && $p['head']!==$c['head'],'Files or branch changed. Refresh the preview.');
    check($c['role']!=='production' || ($input['production']??'')==='production','Type production to approve a live pull.');
    $paths=gh_sources();$data=[];$size=0;
    DeploymentRun::phase('Backup',count($p['changed']));
    $job=['before'=>$c,'entries'=>[],'head'=>$p['head']];
    foreach($p['changed'] as $name){
        $path=$paths[$name];
        $old=file_get_contents($path);
        $bytes=sb_read_git_blob($c,$token,$p['files'][$name]);
        check($old!==false && ($size+=max(strlen($old),strlen($bytes)))<=6291456,'Split this release into batches of at most 6 MiB.');
        if(str_ends_with(strtolower($name),'.php')){
            try{token_get_all($bytes,TOKEN_PARSE);}catch(\ParseError $e){throw new Notice(esc_html('PHP syntax error in '.$name.' at line '.$e->getLine().'.'));}
        }
        $data[$name]=$bytes;
        $job['entries'][$name]=['old'=>hash('sha256',$old),'new'=>hash('sha256',$bytes),'backup'=>base64_encode($old)];
    }
    probe(site().'/');
    backup_before('pull_apply');
    check(gh_tip($c,$token,$p['branch'])===$p['head'] && pull_local($p['files'])===$p['local'],'Branch or files changed during review.');
    save('pull_journal',$job);
    try{
        DeploymentRun::phase('Install code');
        foreach($data as $name=>$bytes)pull_swap($paths[$name],$job['entries'][$name]['old'],$bytes);
        DeploymentRun::phase('Verification');
        check(pull_local($p['files'])===$p['files'],'Installed code differs from GitHub.');
        purge();
        probe(site().'/');
        $c['base']=$p['files'];$c['head']=$p['head'];
        save('manual',$c);
        if($job['entries'])save('pull_backup',$job);
        forget('pull_journal');
    }catch(\Throwable $e){
        DeploymentRun::phase('Recovery');
        pull_reverse($job);
        DeploymentRun::phase('Recovered');
        throw $e;
    }
    event('Pulled '.$p['branch'].' '.substr($p['head'],0,10));
    return 'Applied '.count($data).' files. Verify the site before approving content.';
}
function pull_panel($c,$compact=false){
    if(!$c || $c['role']==='local' || !gh_allowed())return;
    box('Incoming code · '.ucfirst($c['role']),$c['name'].' / '.sb_branch($c,$c['role']));
    try{
        $token=gh_token($c['installation'],$c['repo']);
        $p=pull_preview($c,$token);
        $pending=$c['head']!==$p['head'];
        echo '<p>'.esc_html(substr($c['head'],0,9).' → '.substr($p['head'],0,9)).' · '.($p['conflicts']?'Local changes detected':($pending?count($p['changed']).' file changes available':'Up to date')).'</p>';
        if($p['conflicts'])echo '<p>Local edits block this pull. Review '.esc_html(implode(', ',$p['conflicts'])).'</p>';
        elseif($pending && $compact)echo '<a class="button button-primary" href="'.esc_url(admin_url_for('github')).'">Review update</a>';
        elseif($pending){
            echo '<p><a href="'.esc_url('https://github.com/'.$c['name'].'/compare/'.$c['head'].'...'.$p['head']).'" target="_blank" rel="noopener">Inspect commit changes on GitHub</a></p><pre>'.esc_html(implode("\n",$p['changed'])).'</pre>';
            form('pull_apply','github',digest([$c,$p]));
            if($c['role']==='production')echo '<p>Type production <input required name="production" pattern="production"></p>';
            echo '<label><input type="checkbox" required name="confirm" value="1"> I reviewed this commit and have an external backup. Only these code files will change.</label><br>';
            submit('Pull to '.ucfirst($c['role']));
        }
    }catch(\Throwable $e){echo '<p>'.esc_html(problem($e)).'</p>';}
    echo '</section>';
}

function manual_form($r){
    $c=manual_config();
    box('GitHub · Review before pulling','Use separate staging and production branches for your website. Do not combine manual pulls with automatic delivery to the same site.');
    echo '<p><b>'.esc_html($r['name']).'</b></p>';
    if($c)echo '<p>Connected as '.esc_html($c['role']).'.</p>';
    else{
        form('manual_pair','gitsettings',digest($r));
        sb_branch_inputs();
        echo '<p><label>This site is <select name="role">';
        foreach(['local'=>'Local · push to staging','staging'=>'Staging · pull and promote','production'=>'Production · pull approved code'] as $role=>$label){
            if((guide_profile() && guide_profile()['role']!==$role) || (!empty(opt('gh_app')['readonly']) && $role!=='production'))continue;
            echo '<option value="'.esc_attr($role).'">'.esc_html($label).'</option>';
        }
        echo '</select></label></p>
        <p>Connect receivers while their files still match the chosen branch. Use a private repository containing only managed website code under wp-content.</p>
        <label><input type="checkbox" required name="confirm" value="1"> I verified the repository, branch protection and site role. No automatic deployment runs on this branch.</label><br>';
        submit('Connect for manual delivery');
    }
    echo '</section>';
}
function pull_recovery(){
    $job=opt('pull_journal')?:opt('pull_backup');
    if(!$job || !gh_allowed())return;
    box('Restore pulled files','Undo the most recent pull on this site. Content and GitHub remain unchanged.');
    form('pull_undo','history',digest($job));
    submit('Restore previous files',true,false);
    echo '</section>';
}
