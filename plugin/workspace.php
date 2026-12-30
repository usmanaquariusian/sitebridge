<?php
namespace SiteBridge\Deploy;
defined('ABSPATH') || exit;

function workspace_nav($tab,$tabs){
    $groups=['overview'=>['Home',['overview']],'copy'=>['Site copy',['copy']],'changes'=>['Content',['changes','send','waiting','inbox','connections']],'github'=>['GitHub',['github']],'history'=>['Recovery',['history']],'setup'=>['Advanced',['setup','log','checks']]];
    echo '<style>
    .sbd{max-width:1120px}.sbd .sb-top{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;padding:18px 0}
    .sbd .sb-top strong{font-size:22px;letter-spacing:-.7px}.sbd .sb-top .dashicons{background:#08675e;color:#fff;width:26px;height:26px;line-height:26px;border-radius:8px}
    .sbd nav{gap:4px;background:white;border:1px solid #d8e0e5;padding:6px;border-radius:12px}
    .sbd .sb-home{background:linear-gradient(105deg,#102a3d,#075d59);padding:clamp(18px,3vw,36px);color:white;border-radius:16px;margin:20px 0;overflow-wrap:anywhere}
    .sbd .sb-home h2{font-size:clamp(21px,3vw,30px);line-height:1.2;color:white;letter-spacing:-.5px;margin:10px 0}
    .sbd .sb-home p{max-width:640px;color:#d2efeb;font-size:15px}
    .sbd .sb-home a.button{background:#fff;color:#104846;border:0}.sbd .sb-home small{font-weight:bold;color:#9ae4d7;letter-spacing:1.8px}
    .sbd .sb-grid section{border-radius:14px;padding:24px}.sbd .sb-grid .dashicons{width:36px;height:36px;line-height:36px;font-size:21px;border-radius:10px;background:#dcf4ef;color:#07675e;margin-bottom:16px}
    .sbd input[type=password],.sbd input[type=file]{max-width:100%}.sbd summary{font-weight:600}.sbd .sb-grid section p{font-size:14px}
    .sbd .sb-site{overflow-wrap:anywhere;color:#385966}.sbd .sb-grid a.button{display:inline-block}
    </style><div class="sb-top"><strong><span class="dashicons dashicons-randomize"></span> SiteBridge</strong><span class="sb-site">'.esc_html(site()).'</span></div><nav>';
    foreach($groups as $key=>[$title,$values]){
        $active=in_array($tab,$values,true);
        if($active)$sub=$values;
        echo '<a '.($active?'class="active" aria-current="page"':'').' href="'.esc_url(admin_url_for($key)).'">'.esc_html($title).'</a>';
    }
    echo '</nav>';
    if(count($sub??[])>1){
        echo '<nav>';
        foreach($sub as $key)echo '<a class="'.($tab===$key?'active':'').'" href="'.esc_url(admin_url_for($key)).'">'.esc_html($tabs[$key]).'</a>';
        echo '</nav>';
    }
}
function workspace_home($target,$pending,$counts,$warning){
    $manual=manual_config();
    $in=opt('trust');
    $next=match(true){
        (bool)(opt('recovery')||opt('pull_journal'))=>['Recovery needed','Check the interrupted deployment before continuing.','history','Review recovery'],
        (bool)$pending=>['Content ready for review','Check the incoming changes before applying them here.','inbox','Open Inbox'],
        (bool)$warning=>['Check your connection',$warning,'connections','Review pairing'],
        !empty($counts['changes'])=>[$counts['changes'].' content changes','Review the changes for '.$target.' and send them for approval.','changes','Review changes'],
        !empty($counts['waiting'])=>['Waiting for approval','Open the receiving site to approve the latest release.','waiting','View submission'],
        (bool)($in||$target)=>['Content connected',$target?'Sending to '.$target:'Receiving from '.$in['from'],$target?'changes':'inbox',$target?'View changes':'Check Inbox'],
        (bool)($manual||gh_config())=>['Code connected','Check the repository for updates or pair WordPress sites to send content.','github','Review code'],
        default=>['Start with a site copy','Download an encrypted copy or restore it on an isolated staging site. Already have matching sites? Choose Standard below.','copy','Copy a site']
    };
    echo '<div class="sb-home"><small>NEXT STEP</small><h2>'.esc_html($next[0]).'</h2><p>'.esc_html($next[1]).'</p><a class="button" href="'.esc_url(admin_url_for($next[2])).'">'.esc_html($next[3]).' →</a></div>';
    if(!opt('pull_journal'))pull_panel($manual,true);
    echo '<div class="sb-grid">';
    foreach([
        ['admin-page','Standard','Send pages, posts and supported product details. Approve each batch in the Inbox.',($target||$in)?'See content':'Connect sites',$target?'changes':($in?'inbox':'connections')],
        ['editor-code','GitHub','Push code to a branch. Review and pull updates on each receiving site. No server workflow required.',opt('gh_app')?'Review code':'Connect GitHub','github'],
        ['admin-tools','Advanced','Set up automatic delivery through GitHub Actions and a separate server receiver.','Set up automation','setup']
    ] as [$icon,$name,$desc,$label,$tab]){
        echo '<section><span aria-hidden="true" class="dashicons dashicons-'.$icon.'"></span><h2>'.$name.'</h2><p>'.$desc.'</p><a class="button" href="'.esc_url(admin_url_for($tab)).'">'.$label.'</a></section>';
    }
    echo '</div><p><a class="button" href="'.esc_url(admin_url_for('overview')).'">Refresh status</a> <a class="button" href="'.esc_url(admin_url_for('checks')).'">Compare environments</a></p>';
}
function copy_page(){
    try{copy_access();}catch(\Throwable $e){box('Site copy unavailable',problem($e));echo '</section>';return;}
    box('1 · Download a site backup','Includes the database, plugins, themes, MU plugins, languages and uploads. Keeps WordPress core, server configuration, caches and SiteBridge identity separate. Use a quiet source and store the key separately from the file.');
    form('copy_download','copy');
    echo '<p><label>Save this private recovery key<br><input type="text" name="key" autocomplete="off" readonly value="'.esc_attr(bin2hex(random_bytes(32))).'" onclick="this.select()"></label></p>
    <p>Protect this file like a database backup. It includes users, orders and third-party settings. Keep the page open while it downloads.</p>
    <label><input required type="checkbox" name="confirm" value="1"> I saved the key. SiteBridge cannot recover a lost key.</label><br>';
    submit('Download encrypted backup');
    echo '</section>';
    $replacing=($_GET['restore']??'')==='replace';
    $backup=opt('replace_pending')?:opt('site_backup');
    if($backup){
        box('Recover the previous website','Recovery point from '.($backup['date']??'').' UTC. This returns users, orders and settings to their earlier state. Any newer data will no longer be live.');
        echo '<details><summary>Roll back website</summary>';
        form('site_undo','copy',digest($backup));
        echo '<p><label>Type '.esc_html(site()).'<br><input name="address" required autocomplete="off" type="text"></label></p>
        <p><label>Type ROLL BACK<br><input name="phrase" required pattern="ROLL BACK" autocomplete="off"></label></p>';
        submit('Roll back website',true,false);
        echo '</details></section>';
    }
    box('2 · Restore a backup','Choose a destination type. Only use backups you created and trust.');
    echo '<div class="sb-grid">';
    foreach(['fresh'=>['Fresh installation','Start with a clean WordPress database. Existing site data will block this method.'],'replace'=>['Replace existing website','Replace the database and matching files on a populated staging site. Save a recovery point automatically.']] as $value=>[$title,$hint]){
        $selected=($value==='replace')===$replacing;
        echo '<section><h2>'.$title.'</h2><p>'.$hint.'</p><a class="button '.($selected?'button-primary':'').'" href="'.esc_url(add_query_arg('restore',$value,admin_url_for('copy')).'#restore-method').'">'.($selected?'Selected':'Choose').' · '.$title.'</a></section>';
    }
    echo '</div><div id="restore-method" style="scroll-margin-top:75px"></div><h3>'.($replacing?'Replace '.esc_html(site()):'Restore to fresh WordPress').'</h3>';
    try{
        if($replacing)replace_ready();else copy_fresh();
        form('copy_restore','copy');
        if($replacing){
            echo '<input type="hidden" name="method" value="replace">
            <div class="notice notice-warning inline"><p><strong>Users, orders, submissions and settings here will be replaced.</strong> Sign in afterwards with the source administrator. The destination URL and server configuration stay in place. Files absent from the backup remain on disk. Stop edits and isolate the site from customers, payments, webhooks and email.</p></div>
            <p><label><input type="checkbox" required name="isolated" value="1"> I have isolated this staging site, paused other writes and verified an independent backup.</label></p>
            <p><label>Type REPLACE to confirm<br><input name="phrase" required pattern="REPLACE" autocomplete="off"></label></p>';
        }
        echo '<p>Disable outgoing mail, payments, scheduled tasks and public access first. Only restore a backup you made yourself. Large files upload in chunks. Keep this tab open. The final restore still needs sufficient server time and disk space.</p>
        <p><label>Backup file · .sbc<br><input type="file" data-size="'.(wp_max_upload_size()>=8388608?4194304:524288).'" required name="backup" accept=".sbc"></label></p>
        <p><label>Private recovery key<br><input type="password" name="key" autocomplete="off" size="64" required pattern="[a-f0-9]{64}"></label></p>
        <p><label>Type '.esc_html(site()).' to replace this installation<br><input required name="address" type="text" autocomplete="off"></label></p>
        <label><input required type="checkbox" name="confirm" value="1"> I trust this backup and authorize replacing the destination users and data.</label><br>';
        echo '<input type="hidden" name="upload" value=""><p class="sb-progress" role="status" aria-live="polite"></p>';
        submit($replacing?'Replace existing website':'Restore this site');
        echo <<<'HTML'
<script>
(()=>{
 const form=document.currentScript.previousElementSibling;
 if(!window.fetch || !window.FormData || !form || form.tagName!=='FORM')return;
 const status=form.querySelector('.sb-progress'), button=form.querySelector('button'), field=form.elements.backup;
 form.addEventListener('submit',async event=>{
  event.preventDefault();
  if(button.disabled)return;
  button.disabled=true;
  const file=field.files[0], step=Number(field.dataset.size)||524288;
  let id='';
  try{
   for(let offset=0;offset<file.size;offset+=step){
    const data=new FormData();
    data.set('action','sbd_copy_part');
    for(const key of ['method','phrase','address','isolated']){
     const el=form.elements.namedItem(key);
     if(el && (el.type!=='checkbox'||el.checked))data.set(key,el.value);
    }
    data.set('_wpnonce',form.elements._wpnonce.value);
    data.set('part',file.slice(offset,offset+step),'part.bin');
    data.set('upload',id);
    data.set('offset',offset);
    data.set('total',file.size);
    status.textContent='Uploading '+Math.floor(offset*100/file.size)+'%';
    const response=await fetch(window.ajaxurl,{method:'POST',body:data,credentials:'same-origin'});
    const result=await response.json();
    if(!result.success)throw new Error(result.data||'Check the upload limit or sign in again.');
    id=result.data;
   }
   if(!id)throw new Error('Choose a non-empty backup.');
   form.elements.upload.value=id;
   field.disabled=true;
   status.textContent='Uploaded 100%. Restoring and checking your site…';
   HTMLFormElement.prototype.submit.call(form);
  }catch(error){status.textContent='Upload stopped. '+error.message;button.disabled=false;field.disabled=false;}
 });
})();
</script>
HTML;
    }catch(\Throwable $e){
        if($replacing)echo '<p>'.esc_html($e instanceof Notice?$e->getMessage():'Review staging configuration.').'</p>';
        else echo '<p>'.esc_html($e instanceof Notice?$e->getMessage():'Check the destination configuration.').'</p><details><summary>Prepare a fresh staging site</summary><p>Set WP_ENVIRONMENT_TYPE to staging on the new host. Activate only SiteBridge. Disable external object cache, block external side effects and keep the site private. Never change a live site’s environment to bypass these checks.</p></details>';
    }
    echo '</section>';
    box('3 · Connect your sites','Once both sites match, use Standard for future changes. Pair with the public signing key on the receiving site.');
    echo '<a class="button" href="'.esc_url(admin_url_for('connections')).'">Connect sites</a></section>';
}
function manual_form($r){
    $c=manual_config();
    box('GitHub · Review before pulling','Use separate staging and production branches for your website. Do not combine manual pulls with automatic delivery to the same site.');
    echo '<p><b>'.esc_html($r['name']).'</b></p>';
    if($c)echo '<p>Connected as '.esc_html($c['role']).'.</p>';
    else{
        form('manual_pair','github',digest($r));
        echo '<p><label>This site is <select name="role">'.(empty(opt('gh_app')['readonly'])?'<option value="local">Local · push to staging</option><option value="staging">Staging · pull and promote</option>':'').'<option value="production">Production · pull approved code</option></select></label></p>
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
