<?php
if(PHP_SAPI!=='cli')exit;
use SiteBridge\Deploy as D;
if(!function_exists('acf_get_field')){
    function acf_get_field($key){
        return ['name'=>'hero','type'=>'image'];
    }
}
(static function(){
    $page=wp_insert_post(['post_title'=>'Link target','post_type'=>'page','post_status'=>'publish']);
    $template=wp_insert_post(['post_title'=>'Shared block','post_type'=>'wp_block','post_status'=>'publish']);
    $menu=wp_insert_post(['post_title'=>'Block menu','post_type'=>'wp_navigation','post_status'=>'publish']);
    register_post_type('elementor_library',['public'=>true]);
    $layout=wp_insert_post(['post_type'=>'elementor_library','post_status'=>'publish','post_title'=>'Reusable layout']);
    $old=get_option('posts_per_page');
    $widget=get_option('widget_text');
    $allow=static fn()=>['field_hero'];
    try{
        $source='https://example.test';
        $value=['nested'=>serialize(['image'=>serialize([$source.'/a.jpg'])])];
        $portable=D\sync_urls($value,[$source=>'{{sitebridge_home}}']);
        $mapped=D\translate_content($portable,'{{sitebridge_home}}','{{sitebridge_uploads}}',[]);
        expect5($mapped['nested']===serialize(['image'=>serialize([D\site().'/a.jpg'])]),'nested serialized URL lengths');
        $row=D\record($menu);
        $row['content']='<!-- wp:navigation-link {"kind":"post-type","type":"page","id":901} /--><!-- wp:block {"ref":902} /--><!-- wp:image {"id":903} --><img class="wp-image-903"/><!-- /wp:image -->';
        $row['refs']=[901=>['type'=>'page','slug'=>get_post_field('post_name',$page)],902=>['type'=>'wp_block','slug'=>get_post_field('post_name',$template)]];
        $pkg=['uploads'=>'{{sitebridge_uploads}}','rows'=>[$row],'media'=>[]];
        $result=D\adjusted($row,$pkg,$source,[903=>700]);
        $blocks=parse_blocks($result['content']);
        expect5($blocks[0]['attrs']['id']===$page && $blocks[0]['attrs']['url']===get_permalink($page) &&
            $blocks[1]['attrs']['ref']===$template && $blocks[2]['attrs']['id']===700 &&
            str_contains($result['content'],'wp-image-700'),'navigation, pattern and image mapping');
        D\write_row($menu,$result);
        expect5(D\record($menu)['content']===$result['content'],'block menu saved');
        blocked5(fn()=>D\sync_resolve([901=>['type'=>'page','slug'=>'does-not-exist']]),'matching linked record');
        $element=D\record($page);
        $element['meta']['_elementor_data']='[{"widgetType":"template","settings":{"template_id":"876"}}]';
        $element['refs']=[876=>['type'=>'elementor_library','slug'=>get_post_field('post_name',$layout)]];
        $translated=D\adjusted($element,$pkg,$source,[]);
        expect5(json_decode($translated['meta']['_elementor_data'])[0]->settings->template_id===(string)$layout,'Elementor template remapping');
        $element['meta']['_elementor_data']=D\json([['settings'=>['url'=>D\site().'/asset']]]);
        $portable=D\comparison_fields($element);
        $element['meta']['_elementor_data']=str_replace(D\site(),'{{sitebridge_home}}',$element['meta']['_elementor_data']);
        expect5($portable===D\comparison_fields($element,true),'Elementor URL comparison');
        add_filter('sitebridge_acf_fields',$allow);
        update_post_meta($page,'hero','903');
        update_post_meta($page,'_hero','field_hero');
        $item=D\record($page);
        $mapped=D\adjusted($item,$pkg,$source,[903=>700]);
        D\write_row($page,$mapped);
        expect5(get_post_meta($page,'hero',true)==='700','approved image field');
        $mapped['acf']['field_hero']['name']='_stock';
        blocked5(fn()=>D\write_row($page,$mapped),'ACF field definition');
        blocked5(fn()=>D\display_validate('siteurl','wrong'),'supported setting');
        blocked5(fn()=>D\display_validate('woocommerce_currency','wrong'),'supported setting');
        update_option('widget_text',[3=>['title'=>'Old','text'=>'Copy','visual'=>true],4=>['text'=>'Keep']]);
        $change=['site'=>D\site(),'key'=>'text-3','before'=>D\display_value('text-3'),'after'=>['title'=>'New','text'=>'Body']];
        D\display_write($change,false);
        expect5(get_option('widget_text')[3]['visual'] && get_option('widget_text')[4]['text']==='Keep','widget siblings');
        D\display_write($change,true);
        D\save('trust',['host'=>D\site(),'from'=>$source]);
        $scan=D\inventory();
        $request=['sourceScan'=>$scan,'destinationScan'=>D\digest($scan),'key'=>'posts_per_page','value'=>'27'];
        D\display_queue($request,'ticket');
        $action=['do'=>'display_apply','ticket'=>'ticket','confirm'=>1];
        $fail=static fn($v)=>get_option('posts_per_page')==27?['response'=>['code'=>500],'body'=>'bad']:$v;
        add_filter('pre_http_request',$fail,24);
        try{blocked5(fn()=>D\operation($action),'Public page check failed');}
        finally{remove_filter('pre_http_request',$fail,24);}
        expect5(get_option('posts_per_page')==$old && !D\opt('display_journal'),'automatic display rollback');
        D\operation($action);
        $undo=['do'=>'display_undo','ticket'=>D\digest(D\opt('display_last')),'confirm'=>1];
        update_option('posts_per_page',31);
        blocked5(fn()=>D\operation($undo),'newer edits');
        update_option('posts_per_page',27);
        D\operation($undo);
        expect5(get_option('posts_per_page')==$old,'display undo');
        echo "Synchronization references, settings and widgets passed\n";
    }finally{
        remove_filter('sitebridge_acf_fields',$allow);
        foreach(['display_last','display_journal','pending','trust'] as $k)D\forget($k);
        update_option('posts_per_page',$old);
        if($widget===false)delete_option('widget_text');else update_option('widget_text',$widget);
        foreach([$page,$template,$menu,$layout] as $id)wp_delete_post($id,true);
        unregister_post_type('elementor_library');
    }
})();
