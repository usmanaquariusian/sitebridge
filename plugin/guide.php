<?php
namespace SiteBridge\Deploy;
defined('ABSPATH') || exit;

// These preferences guide the UI. Never derive authorization or restore eligibility from them.
function guide_methods(){
    return MANUAL_DELIVERY ? ['standard','manual','auto'] : ['standard','auto'];
}
function guide_profile(){
    $saved=opt('guide');
    return ($saved['site']??'')===site()
        && in_array($saved['role']??'',['local','staging','production'],true)
        && in_array($saved['method']??'',guide_methods(),true) ? $saved : [];
}
function guide_bound_role(){
    $manual=manual_config();
    if($manual)return $manual['role'];
    $auto=opt('gh_config');
    if(($auto['site']??'')===site())return $auto['stage']==='production'?'staging':'local';
    if(!empty(opt('gh_app')['readonly']))return 'production';
    return '';
}
function guide_suggest(){
    if(guide_bound_role())return guide_bound_role();
    if(guide_profile())return guide_profile()['role'];
    $host=wp_parse_url(site(),PHP_URL_HOST);
    if(in_array($host,['localhost','127.0.0.1','[::1]'],true))return 'local';
    if(wp_get_environment_type()==='staging')return 'staging';
    if(in_array(wp_get_environment_type(),['local','development'],true))return 'local';
    return ''; // WordPress defaults to production even when the host is a test site.
}
function guide_save($input){
    check(admin_ok() && !is_multisite(),'Use a single-site administrator account.');
    $role=$input['role']??'';
    $method=$input['method']??'';
    check(in_array($role,['local','staging','production'],true) && in_array($method,guide_methods(),true),'Choose the role and delivery method.');
    check(!guide_bound_role() || $role===guide_bound_role(),'The role must match the existing GitHub connection.');
    check(!($role==='production' && opt('gh_app') && empty(opt('gh_app')['readonly'])),'Disconnect the write-enabled app before setting up production.');
    check(!($role==='production' && $method==='auto'),'Automatic delivery is configured by the sending site.');
    check(!($method==='manual' && opt('gh_config')) && !($method==='auto' && manual_config()),'Review the existing delivery method in GitHub settings first.');
    save('guide',compact('role','method')+['site'=>site()]);
    return 'Guide saved. Connections, files and the WordPress environment are unchanged.';
}
function guide_new(){
    return !guide_profile() && !opt('trust') && !opt('target') && !opt('gh_app') && !opt('manual') && !opt('gh_config');
}
function guide_screen($scan){
    $profile=guide_profile();
    $role=guide_suggest();
    $manual=manual_config();
    $auto=gh_config() && !$manual;
    $method=$profile['method']??($manual?'manual':($auto?'auto':'standard'));
    $roles=['local'=>['Local','Prepare changes and send them to staging.'],'staging'=>['Staging','Review incoming changes and test before promotion.'],'production'=>['Production','Receive approved releases on the live site.']];
    $methods=['standard'=>['Standard','Pair two sites for selected content and plugin updates. No GitHub required.'],'manual'=>['GitHub','Review website code before each push and pull. Use a private repository.'],'auto'=>['Advanced CI/CD','Send code through GitHub Actions to an external receiver. Requires server setup.']];
    if(!MANUAL_DELIVERY)unset($methods['manual']);
    $edit=!$profile || isset($_GET['edit_guide']) || ($profile && $role!==$profile['role']);
    echo '<style>.sbd .sb-options{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(210px,100%),1fr));gap:12px;margin:12px 0 20px}.sbd .sb-options label{border:1px solid #bbcbd1;border-radius:10px;padding:16px;line-height:1.5}.sbd .sb-options label:has(:checked){border-color:#006c62;background:#eefaf6;box-shadow:inset 0 0 0 1px #006c62}.sbd .sb-options small{display:block;margin-top:8px;font-size:13px}.sbd .sb-options label:has(:disabled){opacity:.65}.sbd .sb-guide legend{font-weight:600;font-size:16px}.sbd .sb-guide h3{margin:0 0 6px}.sbd .sb-guide section{margin:10px 0}</style>';
    echo '<div class="sb-guide"><div class="sb-home"><small>SETUP GUIDE</small><h2>'.($edit?'How will you use this site?':esc_html($roles[$role][0].' · '.$methods[$method][0])).'</h2><p>WordPress environment: '.esc_html(wp_get_environment_type()).'. Verify the role before continuing. Your choice only changes guidance and GitHub defaults.</p></div>';
    if($edit){
        box('Choose your setup','Confirm both selections. Existing GitHub connections determine the available roles. Automatic delivery starts on local or staging.');
        form('guide_save','guide');
        foreach(['role'=>['1. This website is',$roles,$role],'method'=>['2. Delivery method',$methods,$method]] as $key=>[$legend,$options,$selected]){
            echo '<fieldset><legend>'.esc_html($legend).'</legend><div class="sb-options">';
            foreach($options as $value=>[$label,$desc]){
                $disabled=$key==='role' ? (guide_bound_role() && guide_bound_role()!==$value) : (($value==='manual' && opt('gh_config')) || ($value==='auto' && ($manual || guide_bound_role()==='production')));
                echo '<label><input type="radio" required name="'.esc_attr($key).'" value="'.esc_attr($value).'" '.checked($selected,$value,false).' '.disabled($disabled,true,false).'> <strong>'.esc_html($label).'</strong><small>'.esc_html($desc).'</small></label>';
            }
            echo '</div></fieldset>';
        }
        echo MANUAL_DELIVERY ? '<p>Production uses a read-only GitHub App. Configure automatic delivery on the sender.</p>' : '<p>For production choose Standard. Configure automatic code delivery on the sender.</p>';
        submit('Show my checklist');
        echo '</section>';
    }else{
        echo '<p><a href="'.esc_url(add_query_arg('edit_guide',1,admin_url_for('guide'))).'">Change setup preferences</a> · ';
        sb_link('guide','Refresh checks');
        echo '</p>';
        $incoming=(opt('trust')['host']??'')===site();
        $paired=$role==='local'?$scan['connected']:$incoming;
        $steps=[];
        $steps[]=['Prepare matching sites',$role==='local'?'Install the same SiteBridge version on staging. If the sites differ, export a trusted copy and keep its key separate.':($role==='staging'?'Use an isolated staging copy. Back up first. Skip importing if the sites already match.':'Back up live files and the database independently. Never import a staging copy over live orders.'),$role==='local'?'export':($role==='staging'?'copy':'history'),'Review'];
        $steps[]=['Pair with '.($role==='local'?'staging':'the sender'),$role==='local'?'Enter the HTTPS staging URL in Standard. Verify the code in Notifications on staging.':'Request the connection from '.($role==='staging'?'local':'staging').'. Compare the code on both screens before approval.', $role==='local'?'connections':'inbox',$paired?'Connected':($scan['error']?'Check connection':'Pending')];
        if($role==='staging')$steps[]=['Optional · connect to live','Only when ready to promote, request approval from production. Set this destination before pairing an outgoing GitHub branch.','connections',$scan['connected']?'Connected':'Optional'];
        if($method!=='standard'){
            $repo=$manual?:gh_config();
            $flow=sb_branch($repo,'staging').' → '.sb_branch($repo,'production');
            $steps[]=['Connect GitHub',($role==='production'?'Use read-only access. ':'Use the sender app. ').'Select only the private website repository. '.($repo?'Configured branches: '.$flow.'.':'Suggested branches: staging and main. Verify the actual names.').' Use only one delivery method on each branch.','gitsettings',($method==='manual'?$manual:$auto)?'Connected':(opt('gh_app')?'Authorized':'Pending')];
            if($method==='auto')$steps[]=['Verify the external receiver','Have the server administrator configure backups, credentials and a health check. Review the workflow and verify the Actions run.','setup','Review'];
        }
        $steps[]=['Check compatibility', $role==='local'?'Review software, schema and database markers. Resolve blocking differences before sending content.':'Compare environments on the sender. Review local diagnostics here before approval.', $role==='local'?'checks':'log','Review'];
        $steps[]=['Test a small release',$role==='local'?'Start with one draft page. Preview and submit it, then approve on staging. Verify the result and review Rollback on staging.':'Review incoming changes and approve only the expected release. Test the page, sign-in and checkout where applicable. Review Rollback here.', $role==='local'?'changes':'inbox','Review'];
        foreach($steps as $i=>[$title,$desc,$tab,$state]){
            echo '<section><span class="sb-chip '.($state==='Connected'?'ok':'').'">'.esc_html($state).'</span><h3 style="margin-top:14px">'.(int)($i+1).'. '.esc_html($title).'</h3><p>'.esc_html($desc).'</p>';
            sb_link($tab,'Open '.sb_navigation_label($tab));echo '</section>';
        }
        sb_link('overview','Back to Home',true);
    }
    echo '</div>';
}
function sb_navigation_label($tab){
    return ['gitsettings'=>'GitHub','setup'=>'CI/CD','log'=>'Diagnostics','connections'=>'Standard'][$tab]??sb_navigation()[$tab][0];
}
