<?php
use SiteBridge\Deploy as D;
if(PHP_SAPI!=='cli'||!isset($base)||!str_starts_with(DB_NAME,'sbt_'))exit(2);
expect5(D\guide_new() && D\guide_suggest()==='staging','new guide suggestion');
$guideInput=['do'=>'guide_save','role'=>'staging','method'=>'standard'];
blocked5(fn()=>D\operation(array_replace($guideInput,['method'=>'other'])),'Choose the role');
blocked5(fn()=>D\operation(array_replace($guideInput,['method'=>'auto','role'=>'production'])),'Automatic delivery');
wp_set_current_user(0);
blocked5(fn()=>D\operation($guideInput),'administrator');
wp_set_current_user(1);
$before=D\opt('target');
$pluginFile=realpath($dest.'/plugin/sitebridge-deployment-manager.php');
do_action('activate_'.plugin_basename($pluginFile),false);
expect5((bool)get_transient('sbd_welcome_'.get_current_user_id()),'activation prompt');
delete_transient('sbd_welcome_'.get_current_user_id());
foreach(['local','staging','production'] as $role){
 foreach(['standard','manual','auto'] as $method){
    if(!D\MANUAL_DELIVERY && $method==='manual'){
        blocked5(fn()=>D\operation(['role'=>$role,'method'=>$method]+$guideInput),'Choose the role');
        continue;
    }
    if($method==='auto' && $role==='production')continue;
    D\operation(compact('role','method')+$guideInput);
    expect5(D\guide_profile()['role']===$role && D\guide_profile()['method']===$method && D\opt('target')===$before && !D\opt('trust') && !D\opt('gh_app'),'preferences only');
    $_GET=['tab'=>'guide'];ob_start();D\screen();$guideView=ob_get_clean();
    expect5(str_contains($guideView,'Refresh checks') && str_contains($guideView,'Test a small release'),'checklist');
 }
 $_GET=['tab'=>'gitsettings'];ob_start();D\screen();$guideView=ob_get_clean();
 expect5(str_contains($guideView,'Connect production')===(D\MANUAL_DELIVERY && $role==='production') && str_contains($guideView,'Connect GitHub for')===($role!=='production'),'GitHub scope');
}
D\forget('guide');
D\save('gh_app',['readonly'=>true]);
blocked5(fn()=>D\operation($guideInput),'existing GitHub');
D\forget('gh_app');
D\save('gh_config',['site'=>D\site(),'stage'=>'staging']);
blocked5(fn()=>D\operation($guideInput),'existing GitHub');
D\forget('gh_config');
$_GET=[];
expect5(D\guide_new(),'clean');
echo "Setup roles, checklists, GitHub choices and guards passed\n";
