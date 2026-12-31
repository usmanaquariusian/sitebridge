<?php
namespace SiteBridge\Deploy;
defined('ABSPATH') || exit;

// Transfer one reviewed display value. Never accept an option name from a peer.
const DISPLAY_KEYS=['posts_per_page'=>'Posts per page','date_format'=>'Date format','time_format'=>'Time format'];
function display_choices(){
    $choices=DISPLAY_KEYS;
    foreach((array)get_option('widget_text',[]) as $n=>$widget){
        if(is_int($n) && $n>0 && is_array($widget) && isset($widget['text']))
            $choices['text-'.$n]='Text widget #'.$n.' · '.wp_strip_all_tags($widget['title']??'');
    }
    return $choices;
}
function display_value($key){
    check(is_string($key) && isset(display_choices()[$key]),'Choose a supported setting or an existing matching Text widget.');
    if(isset(DISPLAY_KEYS[$key]))return (string)get_option($key);
    $widget=get_option('widget_text')[(int)substr($key,5)];
    return ['title'=>(string)($widget['title']??''),'text'=>(string)$widget['text']];
}
function display_validate($key,$value){
    $before=display_value($key);
    if($key==='posts_per_page')check(is_string($value) && preg_match('/^[1-9][0-9]{0,2}$/D',$value),'Choose 1 to 999 posts.');
    elseif(isset(DISPLAY_KEYS[$key]))check(is_string($value) && $value!=='' && strlen($value)<=80 && sanitize_text_field($value)===$value,'Invalid display format.');
    else check(is_array($value) && array_keys($value)===['title','text'] && is_string($value['title']) && is_string($value['text']) &&
        strlen(json($value))<=65536 && wp_strip_all_tags($value['title'])===$value['title'] && wp_kses_post($value['text'])===$value['text'],'Use a Text widget with a plain title and supported HTML.');
    return $before;
}
function display_queue($data,$nonce){
    check((opt('pending')['expires']??0)<time() && !opt('display_journal'),'Finish the pending review or recovery first.');
    $key=$data['key']??null;
    $after=display_urls($data['value']??null,false);
    $before=display_validate($key,$after);
    check($before!==$after,'Already in sync.');
    remember_unapplied(opt('pending'));
    save('pending',['source'=>opt('trust')['from'],'ticket'=>$nonce,'expires'=>time()+DAY_IN_SECONDS,
        'sourceScan'=>$data['sourceScan'],'destinationScan'=>$data['destinationScan'],'package'=>['rows'=>[]],
        'display'=>compact('key','before','after')+['site'=>site()]]);
    return ['ok'=>true];
}
function display_urls($value,$out){
    if(!is_array($value))return $value;
    foreach($value as $k=>$v){
        check(is_string($v) && (!$out || !str_contains($v,'{{sitebridge_home}}')),'Invalid widget text.');
        $value[$k]=$out?str_replace(site(),'{{sitebridge_home}}',$v):str_replace('{{sitebridge_home}}',site(),$v);
    }
    return $value;
}
function display_write($entry,$undo){
    $key=$entry['key'];
    $expected=$entry[$undo?'after':'before'];
    $value=$entry[$undo?'before':'after'];
    check($entry['site']===site() && display_value($key)===$expected,'Display value changed. Review the newer edits.');
    if(isset(DISPLAY_KEYS[$key]))update_option($key,$value);
    else{
        $widgets=get_option('widget_text');
        $n=(int)substr($key,5);
        $widgets[$n]=$value+$widgets[$n];
        update_option('widget_text',$widgets);
    }
    check(display_value($key)===$value,'WordPress modified the display value. Check the saved setting.');
}
function display_action($input){
    check(!empty($input['confirm']) && current_user_can('edit_theme_options'),'Confirm the display change first.');
    $action=$input['do'];
    if($action==='display_send'){
        $key=$input['key']??'';
        $value=display_value($key);
        foreach((array)$value as $text)security_scan($text);
        display_validate($key,$value);
        check(hash_equals(digest([$key,$value,target()]),$input['ticket']??''),'Source or destination changed. Refresh first.');
        send('display',['key'=>$key,'value'=>display_urls($value,true)]);
        return 'Sent for approval. Review the values in destination Notifications.';
    }
    $undo=$action==='display_undo';
    check($undo || $action==='display_apply','Invalid display action.');
    $pending=opt('pending');
    $journal=opt('display_journal');
    if($undo){
        $entry=$journal?:opt('display_last');
        check($entry && $entry['site']===site() && digest($entry)===$input['ticket'],'Refresh Rollback.');
        if($journal && display_value($entry['key'])===$entry['before']){
            forget('display_journal');
            return 'No outstanding display change.';
        }
    }else{
        $trust=opt('trust');
        check(!$journal && isset($pending['display']) && $pending['ticket']===$input['ticket'] && $pending['expires']>=time() &&
            ($trust['host']??'')===site() && ($trust['from']??'')===$pending['source'],'Display request expired or disconnected.');
        $entry=$pending['display'];
        pending_plan($pending);
        display_validate($entry['key'],$entry['after']);
        backup_before('apply');
        health_pages([]);
        pending_plan($pending);
    }
    check(!opt('recovery') && !opt('replace_pending') && !opt('plugin_journal') && !opt('pull_journal'),'Resolve recovery before changing settings.');
    if($undo){
        display_write($entry,true);
        forget($journal?'display_journal':'display_last');
        return 'Previous display value restored.';
    }
    check(display_value($entry['key'])===$entry['before'],'Display value changed. Discard and resend.');
    save('display_journal',$entry);
    try{
        display_write($entry,false);
        health_pages([]);
        save('display_last',$entry);
    }catch(\Throwable $e){
        if(display_value($entry['key'])===$entry['after'])display_write($entry,true);
        if(display_value($entry['key'])===$entry['before'])forget('display_journal');
        throw $e;
    }
    forget('display_journal');
    forget('pending');
    return 'Display value applied. Undo the latest display change under Rollback.';
}
function display_panel(){
    box('Send a display change','Send one value at a time for approval. Text widgets match by instance number. Verify the destination title and text before applying.');
    foreach(display_choices() as $key=>$label){
        $value=display_value($key);
        echo '<details><summary>'.esc_html($label).'</summary><pre style="white-space:pre-wrap">'.esc_html(is_array($value)?json($value):$value).'</pre>';
        form('display_send','database',digest([$key,$value,target()]));
        echo '<input type="hidden" name="key" value="'.esc_attr($key).'"><label><input type="checkbox" required name="confirm" value="1"> Send this value to '.esc_html(target()).'</label> ';
        submit('Send for review',false,false);
        echo '</details>';
    }
    echo '</section>';
}
function display_inbox($pending){
    $entry=$pending['display'];
    try{
        report_plan(pending_plan($pending));
        check(display_value($entry['key'])===$entry['before'],'Display value changed. Discard and resend.');
        echo '<h3>'.esc_html(display_choices()[$entry['key']]).'</h3><p>From '.esc_html($pending['source']).'</p>';
        foreach(['before'=>'Current','after'=>'Incoming'] as $key=>$label)
            echo '<strong>'.esc_html($label).'</strong><pre style="white-space:pre-wrap">'.esc_html(json($entry[$key])).'</pre>';
        form('display_apply','inbox',$pending['ticket']);
        submit('Apply display change',true);
    }catch(\Throwable $e){echo esc_html(problem($e));}
    form('discard','inbox',$pending['ticket']);
    submit('Discard',false,false);
}
function display_history(){
    $entry=opt('display_journal')?:opt('display_last');
    if(!$entry)return;
    box(opt('display_journal')?'Interrupted display change':'Latest display change',$entry['key']);
    form('display_undo','history',digest($entry));
    submit('Restore display value',true,false);
    echo '</section>';
}

// An explicit per-site allowlist keeps private fields and commerce metadata out of transfers.
function sync_acf($id){
    $result=[];
    if(!function_exists('acf_get_field') || !in_array(get_post_type($id),['page','post'],true))return [];
    foreach((array)apply_filters('sitebridge_acf_fields',[],$id) as $key){
        if(!is_string($key) || !preg_match('/^field_[a-zA-Z0-9_]+$/D',$key))continue;
        $field=acf_get_field($key);
        $name=$field['name']??'';
        if(!preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/D',$name) || get_post_meta($id,'_'.$name,true)!==$key ||
            !in_array($field['type']??'',['text','textarea','url','image','file'],true))continue;
        $value=get_post_meta($id,$name,true);
        if(is_string($value))$result[$key]=['name'=>$name,'type'=>$field['type'],'value'=>$value];
    }
    ksort($result);
    return $result;
}
function sync_acf_check($id,$row){
    $fields=$row['acf']??[];
    $local=$id?sync_acf($id):[];
    check(is_array($fields) && array_keys($fields)===array_keys($local),'Match the approved ACF fields on both records first.');
    foreach($fields as $key=>$field){
        check(is_array($field) && array_keys($field)===['name','type','value'] && $field['name']===$local[$key]['name'] &&
            $field['type']===$local[$key]['type'] && is_string($field['value']),'ACF field definition changed.');
    }
}
function sync_attachment($id,&$media){
    if(!$id)return;
    check(is_numeric($id) && get_post_type((int)$id)==='attachment' && current_user_can('read_post',(int)$id),'Missing or inaccessible media reference.');
    $asset=asset(wp_get_attachment_url((int)$id),(int)$id);
    check($asset,'Use local year/month media for linked attachments.');
    $media[$asset['name']]=$asset;
}
function sync_reference($id,$type,&$refs){
    check(is_numeric($id) && (int)$id>0 && in_array($type,TYPES,true) && get_post_type((int)$id)===$type &&
        current_user_can('read_post',(int)$id),'Unsupported or inaccessible linked content.');
    $row=record((int)$id);
    check(locate($row)===(int)$id,'Linked records need unique permalinks.');
    $refs[(int)$id]=['type'=>$type,'slug'=>$row['slug']];
}
function sync_resolve($refs){
    $map=[];
    check(is_array($refs) && count($refs)<=250,'Too many linked records.');
    foreach($refs as $old=>$ref){
        $id=locate($ref);
        check(is_int($old) && $old>0 && $id && in_array(get_post_status($id),['publish','draft'],true) && !get_post_field('post_password',$id),
            'Create the matching linked record at the destination first.');
        $map[$old]=$id;
    }
    return $map;
}
// Walk parsed blocks and change only attributes with a known WordPress meaning.
function sync_blocks(&$blocks,&$media,&$refs,$writing=false){
    $changed=false;
    foreach($blocks as &$block){
        $kind=$block['blockName'];
        $attrs=&$block['attrs'];
        $links=[];
        if($kind==='core/block')$links['ref']='wp_block';
        if($kind==='core/navigation')$links['ref']='wp_navigation';
        if(in_array($kind,['core/navigation-link','core/navigation-submenu'],true) && ($attrs['kind']??'')==='post-type')
            $links['id']=$attrs['type']??'';
        if(in_array($kind,['core/image','core/video','core/audio','core/cover','core/file'],true))$links['id']='attachment';
        if($kind==='core/media-text')$links['mediaId']='attachment';
        foreach($links as $key=>$type){
            $id=$attrs[$key]??0;
            if(!$id)continue;
            if(!$writing){
                if($type==='attachment')sync_attachment($id,$media);
                else sync_reference($id,$type,$refs);
            }else{
                $new=$type==='attachment'?($media[$id]??0):($refs[$id]??0);
                check($new && ($type==='attachment' || get_post_type($new)===$type),'Unmapped block reference.');
                if($new!==(int)$id){$attrs[$key]=$new;$changed=true;}
                if($key==='id' && $type!=='attachment'){
                    $link=get_permalink($new);
                    check($link && get_post_status($new)==='publish','Publish linked menu targets first.');
                    if(($attrs['url']??'')!==$link){$attrs['url']=$link;$changed=true;}
                }
            }
        }
        if(!empty($block['innerBlocks']) && sync_blocks($block['innerBlocks'],$media,$refs,$writing))$changed=true;
        unset($attrs);
    }
    return $changed;
}
function sync_templates($node,&$refs,$writing=false){
    if(!is_array($node) && !is_object($node))return false;
    $changed=false;
    if(is_object($node) && ($node->widgetType??'')==='template' && !empty($node->settings->template_id)){
        $old=$node->settings->template_id;
        if(!$writing)sync_reference($old,'elementor_library',$refs);
        else{
            $new=$refs[$old]??0;
            check($new && get_post_type($new)==='elementor_library','Unmapped Elementor template.');
            if((int)$old!==$new){
                $node->settings->template_id=is_string($old)?(string)$new:$new;
                $changed=true;
            }
        }
    }
    foreach($node as $child)if(sync_templates($child,$refs,$writing))$changed=true;
    return $changed;
}
function sync_urls($value,$map){
    if(is_array($value)){
        foreach($value as $k=>$v)$value[$k]=sync_urls($v,$map);
        return $value;
    }
    return is_string($value)?copy_replace($value,$map):$value;
}
