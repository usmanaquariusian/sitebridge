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
    echo '<div class="sb-transfer" hidden><progress max="100"></progress><strong role="status"></strong><p>Do not refresh, close this tab or start another transfer until the download finishes.</p></div>';
    submit('Download encrypted backup');
    echo <<<'HTML'
<style>
.sb-transfer{padding:14px 16px;background:#f0f6fc;border-left:4px solid #2271b1;margin:16px 0;color:#1d2327}
.sb-transfer progress{display:block;width:100%;height:14px;margin-bottom:8px;accent-color:#00736c}
.sb-transfer p{margin:6px 0 0}
</style>
<script>
(()=>{
 const form=document.currentScript.previousElementSibling.previousElementSibling;
 const panel=form.querySelector('.sb-transfer'), bar=panel.querySelector('progress'), status=panel.querySelector('strong');
 const button=form.querySelector('button'), warning=panel.querySelector('p');
 const guard=e=>{e.preventDefault();e.returnValue='';};
 form.addEventListener('submit',async e=>{
  if(button.disabled){e.preventDefault();return;}
  panel.hidden=false;
  warning.hidden=bar.hidden=false;
  bar.removeAttribute('value');
  status.textContent='Preparing encrypted backup…';
  if(!window.showSaveFilePicker || !window.ReadableStream || !window.fetch){
   status.textContent='Preparing and downloading your backup. Check browser Downloads for completion.';
   return;
  }
  e.preventDefault();
  const data=new FormData(form);
  button.disabled=true;
  let writer,complete=false;
  try{
   const name='sitebridge-'+new Date().toISOString().replace(/[-:]/g,'').replace('T','-').slice(0,15)+'.sbc';
   const handle=await window.showSaveFilePicker({suggestedName:name});
   window.addEventListener('beforeunload',guard);
   const response=await fetch(form.action,{method:'POST',body:data,credentials:'same-origin',redirect:'error'});
   const total=Number(response.headers.get('Content-Length'));
   if(!response.ok || !response.body || !response.headers.get('Content-Type')?.startsWith('application/octet-stream') || !(total>28))
    throw new Error('No valid backup returned. Check your session and server settings.');
   writer=await handle.createWritable();
   const reader=response.body.getReader();
   let size=0,last=-1;
   while(true){
    const {done,value}=await reader.read();
    if(done)break;
    await writer.write(value);
    size+=value.length;
    const pct=Math.floor(100*size/total);
    if(pct!==last){
     last=bar.value=pct;
     status.textContent='Downloading backup · '+pct+'% of '+Math.ceil(total/1048576)+' MB';
    }
   }
   if(size!==total)throw new Error('Incomplete download. Please retry.');
   await writer.close();
   complete=true;
   status.textContent='Backup saved. Keep the recovery key separate from the file.';
  }catch(error){
   if(writer)await writer.abort().catch(()=>{});
   status.textContent=error.name==='AbortError'?'Download cancelled.':'Download failed. '+error.message;
  }finally{
   window.removeEventListener('beforeunload',guard);
   warning.hidden=true;
   bar.hidden=!complete;
   button.disabled=false;
  }
 });
})();
</script>
HTML;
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
    echo <<<'HTML'
<style>
.sbd #restore-method{scroll-margin-top:60px;--accent:#006c62;--line:#cfdce0;color:#193441;margin-top:18px}
#restore-method *{box-sizing:border-box}
.sb-methods,.sb-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.sb-methods{align-items:stretch;gap:8px}
.sbd .sb-choice{display:flex;align-items:center;gap:12px;text-decoration:none;color:#405668;background:#f5f7f8;padding:18px;border:1px solid var(--line);border-bottom:0;border-radius:10px 10px 0 0}
.sbd .sb-choice b{display:block;font-size:15px;margin-bottom:4px}
.sbd .sb-choice:hover{background:#ecf6f5;color:var(--accent)}
.sbd .sb-choice[aria-current]{position:relative;background:#edf9f6;color:#00574f;border-color:var(--accent);box-shadow:inset 0 3px var(--accent)}
.sb-choice[aria-current]:after{content:"";position:absolute;bottom:-1px;left:0;right:0;height:2px;background:#edf9f6}
.sb-choice:before{content:"";flex:none;width:16px;height:16px;border-radius:50%;border:1px solid #8296a0;background:white}
.sb-choice[aria-current]:before{background:var(--accent);box-shadow:inset 0 0 0 3px white;border-color:var(--accent)}
.sb-restore-body{border:1px solid var(--accent);border-radius:0 0 10px 10px;overflow:hidden}
.sb-restore-body>form,.sb-restore-body>p,.sb-restore-body>details{margin:0;padding:20px 24px}
.sb-target{padding:14px 24px;background:#edf9f6;display:flex;align-items:center;gap:6px 12px;flex-wrap:wrap;color:#00574f}
.sb-target span{font-weight:600}
.sb-caution{border-left:3px solid #c78516;background:#fff8e8;color:#634312;padding:12px 16px;line-height:1.6;border-radius:4px}
.sb-part{margin:20px 0 0;padding:0;border:0;min-width:0}
.sb-part+.sb-part{border-top:1px solid #dae3e7;padding-top:18px}
.sbd .sb-part h3{display:flex;align-items:center;gap:9px;margin:0 0 14px;font-size:15px;color:#193441}
.sb-part h3 span{border-radius:50%;background:#e1f4f0;color:var(--accent);font-size:13px;line-height:25px;text-align:center;width:25px}
.sb-fields label:only-child{grid-column:1/-1}
.sb-fields label,.sb-file{font-weight:600;display:block;min-width:0}
#restore-method .sb-fields input{display:block;margin:7px 0 0;padding:7px 11px;width:100%;min-height:44px;border:1px solid #92a8b3;border-radius:6px;font-size:14px}
#restore-method input:focus-visible,.sb-choice:focus-visible{outline:2px solid var(--accent);outline-offset:2px}
.sb-file input{display:block;width:100%;max-width:100%;margin-top:7px;background:#f8fafb;padding:9px;border:1px dashed #8da8ae;border-radius:6px;color:#344e59;font-weight:400}
.sb-file input::file-selector-button{border:1px solid #b4cbc8;background:white;color:#006459;font-weight:600;padding:6px 10px;border-radius:5px;cursor:pointer;margin-right:10px}
.sb-review{display:flex;gap:12px;align-items:flex-start;line-height:1.55;border:1px solid var(--line);border-radius:7px;padding:12px 14px;margin:9px 0;cursor:pointer}
#restore-method .sb-review input{margin:2px 0 0;flex:none;width:17px;height:17px}
.sb-review:has(:checked){background:#f1fbf8;border-color:#64ac9f}
.sb-review b{display:block;color:#193441}
.sb-review span,.sb-part p{color:#476073}
.sb-part .sb-fields{margin-top:16px}
.sb-part code{font-size:13px;background:#eaf1f3;border-radius:4px}
#restore-method button.button{padding:7px 20px;font-size:14px;line-height:27px;min-height:44px;border-radius:6px}
@media(max-width:760px){
.sb-fields{grid-template-columns:minmax(0,1fr)}
.sb-part code{font-family:inherit;font-size:12px;padding:1px 2px}
.sbd .sb-choice{padding:13px 9px;gap:6px;flex-direction:column;text-align:center;justify-content:center}
.sb-choice small{display:none}
.sbd .sb-choice b{font-size:13px;margin:0}
.sb-restore-body>form,.sb-target{padding:14px}
#restore-method button.button{width:100%}
}
</style>
<div id="restore-method"><div class="sb-methods">
HTML;
    foreach(['fresh'=>['Fresh installation','For an empty WordPress site.'],'replace'=>['Replace existing website','For a staging site that already has content.']] as $value=>[$title,$hint]){
        $selected=($value==='replace')===$replacing;
        echo '<a class="sb-choice" id="sb-mode-'.$value.'" '.($selected?'aria-current="page"':'href="'.esc_url(add_query_arg('restore',$value,admin_url_for('copy')).'#restore-method').'"').'><span><b>'.$title.'</b><small>'.$hint.'</small></span></a>';
    }
    echo '</div><div class="sb-restore-body" role="region" aria-labelledby="sb-mode-'.($replacing?'replace':'fresh').'"><div class="sb-target"><span>Destination</span><strong>'.esc_html(site()).'</strong></div>';
    try{
        if($replacing)replace_ready();else copy_fresh();
        form('copy_restore','copy');
        if($replacing)echo '<input type="hidden" name="method" value="replace">';
        echo '<div class="sb-caution"><strong>'.($replacing?'This replaces users, orders, submissions, settings and matching files.':'This replaces the initial database and user accounts.').'</strong> Sign in afterwards with the source administrator account. '.($replacing?'SiteBridge creates a recovery point before replacement. The destination URL, server configuration and files absent from the backup stay in place.':'').'</div>
        <div class="sb-part"><h3><span>1</span> Backup and recovery key</h3>
        <div class="sb-fields">
        <label class="sb-file">Encrypted backup (.sbc)<input type="file" data-size="'.(wp_max_upload_size()>=8388608?4194304:524288).'" required name="backup" accept=".sbc"></label>
        <label>Private recovery key<input type="password" name="key" autocomplete="off" placeholder="Paste the 64-character key" required pattern="[a-f0-9]{64}"></label>
        </div></div>
        <div class="sb-part"><h3><span>2</span> Review and confirm</h3>';
        if($replacing)echo '<label class="sb-review"><input type="checkbox" required name="isolated" value="1"><span><b>I isolated staging and verified an independent backup.</b>Public access, edits, scheduled tasks, payments, webhooks and outgoing mail are paused.</span></label>';
        else echo '<p>Pause public access, outgoing mail, scheduled tasks and payments before restoring.</p>';
        echo '<label class="sb-review"><input required type="checkbox" name="confirm" value="1"><span><b>I trust this backup and authorize the restore.</b>The destination users and data will be replaced.</span></label>
        <div class="sb-fields"><label>Type <code>'.esc_html(site()).'</code><input required name="address" type="text" placeholder="Exact destination URL" autocomplete="off" spellcheck="false"></label>';
        if($replacing)echo '<label>Type <code>REPLACE</code> to confirm<input name="phrase" type="text" required pattern="REPLACE" autocomplete="off" spellcheck="false" placeholder="REPLACE"></label>';
        echo '</div><p>Keep this tab open until upload, restoration and site checks finish.</p></div>';
        echo '<input type="hidden" name="upload" value=""><div class="sb-transfer" hidden><progress max="100"></progress><strong class="sb-progress" role="status"></strong><p>Do not refresh or close this tab until restoration and site checks finish.</p></div>';
        submit($replacing?'Replace existing website':'Restore this site');
        echo <<<'HTML'
<script>
(()=>{
 const form=document.currentScript.previousElementSibling;
 if(!window.fetch || !window.FormData || !form || form.tagName!=='FORM')return;
 const status=form.querySelector('.sb-progress'), button=form.querySelector('button'), field=form.elements.backup;
 const panel=status.parentElement, bar=panel.querySelector('progress'), warning=panel.querySelector('p');
 const guard=e=>{e.preventDefault();e.returnValue='';};
 form.addEventListener('submit',async event=>{
  panel.hidden=warning.hidden=bar.hidden=false;
  window.addEventListener('beforeunload',guard);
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
    bar.value=Math.floor(offset*100/file.size);
    status.textContent=offset===0 && data.get('method')==='replace'?'Checking the destination homepage…':'Uploading backup · '+bar.value+'% of '+Math.ceil(file.size/1048576)+' MB';
    const response=await fetch(window.ajaxurl,{method:'POST',body:data,credentials:'same-origin'});
    const result=await response.json();
    if(!result.success)throw new Error(result.data||'Check the upload limit or sign in again.');
    id=result.data;
   }
   if(!id)throw new Error('Choose a non-empty backup.');
   form.elements.upload.value=id;
   field.disabled=true;
   status.textContent='Uploaded 100%. Restoring and checking your site…';
   bar.removeAttribute('value');
   window.removeEventListener('beforeunload',guard);
   HTMLFormElement.prototype.submit.call(form);
  }catch(error){window.removeEventListener('beforeunload',guard);warning.hidden=bar.hidden=true;status.textContent='Upload stopped. '+error.message;button.disabled=false;field.disabled=false;}
 });
})();
</script>
HTML;
    }catch(\Throwable $e){
        if($replacing)echo '<p>'.esc_html($e instanceof Notice?$e->getMessage():'Review staging configuration.').'</p>';
        else echo '<p>'.esc_html($e instanceof Notice?$e->getMessage():'Check the destination configuration.').'</p><details><summary>Prepare a fresh staging site</summary><p>Set WP_ENVIRONMENT_TYPE to staging on the new host. Activate only SiteBridge. Disable external object cache, block external side effects and keep the site private. Never change a live site’s environment to bypass these checks.</p></details>';
    }
    echo '</div></div></section>';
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
