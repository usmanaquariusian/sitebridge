<?php
if(PHP_SAPI!=='cli')exit;
use SiteBridge\Deploy as D;

(static function(){
    $id=wp_insert_post(['post_title'=>'Shared','post_name'=>'review-sync','post_type'=>'page','post_status'=>'publish','post_content'=>'Original']);
    expect5($id>0,'sync page');
    $row=D\record($id);
    $key=D\sync_key($row);
    $query=static fn($r)=>D\comparison_status([['type'=>$r['type'],'slug'=>$r['slug'],'fields'=>D\comparison_fields($r)]])['statuses'][0];
    try {
        expect5(!$query($row)['known'],'first comparison');
        $source=$row;
        $source['meta']['_thumbnail_id']='133';
        update_post_meta($id,'_thumbnail_id','244');
        $base=['id'=>$id,'source'=>D\comparison_fields($source),'destination'=>D\comparison_fields(D\record($id))];
        D\save($key,$base);
        expect5($query($source)['state']==='same','mapped IDs stay in sync');
        $edit=$source;
        $edit['title']='Incoming';
        expect5($query($edit)['state']==='different','source edits');
        wp_update_post(['ID'=>$id,'post_content'=>'Destination']);
        expect5($query($source)['state']==='destination','destination edits');
        $delta=$query($edit);
        expect5($delta['state']==='both' && $delta['source']===['Title'] && $delta['destination']===['Content'],'disjoint edits');
        $pkg=['rows'=>[$edit],'media'=>[],'uploads'=>'{{sitebridge_uploads}}'];
        $state=D\inspect($pkg);
        blocked5(fn()=>D\sync_review($pkg,$state,[]),'explicitly choose');
        blocked5(fn()=>D\sync_review($pkg,$state,['wrong']),'explicitly choose');
        $review=D\sync_review($pkg,$state);
        $token=D\digest([$state['items'][0],$review[0]]);
        expect5(D\sync_review($pkg,$state,[$token])===$review,'approved record');
        wp_update_post(['ID'=>$id,'post_content'=>'Third revision']);
        blocked5(fn()=>D\sync_review($pkg,D\inspect($pkg),[$token]),'explicitly choose');
        $edit['content']='Third revision';
        expect5(!$query($edit)['destination'],'matching edits');
        wp_trash_post($id);
        expect5(in_array('Record identity',$query($edit)['destination'],true),'destination deletion');
        D\sync_restore(['sync'=>[$key,[]]]);
        expect5(!$query($edit)['known'],'rollback initial sync');
        echo "Synchronization review passed\n";
    } finally {
        D\forget($key);
        wp_delete_post($id,true);
    }
})();
