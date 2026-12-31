<?php
use SiteBridge\Deploy as D;
if(PHP_SAPI!=='cli' || !isset($base) || !str_starts_with(DB_NAME,'sbt_'))exit(2);
function backups56($root,$dest){
    blocked5(fn()=>D\backup_root(),'SITEBRIDGE_BACKUP_KEY');
    $storage=dirname(realpath($root)).'/'.basename($root).'-private';
    expect5(mkdir($storage,0700),'private storage');
    define('SITEBRIDGE_BACKUP_DIR',wp_normalize_path($storage));
    define('SITEBRIDGE_BACKUP_KEY',bin2hex(random_bytes(32)));
    $image=$root.'/uploads/fixture.png';
    $original=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/a2QAAAAASUVORK5CYII=');
    file_put_contents($image,$original);
    $id=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Backup fixture','post_content'=>'Reviewed text']);
    try{
        wp_set_current_user(0);
        blocked5(fn()=>D\operation(['do'=>'backup_create','label'=>'No access']),'administrator');
        wp_set_current_user(1);
        D\operation(['do'=>'backup_settings','keep'=>3,'interval'=>'daily','required'=>1]);
        expect5(wp_next_scheduled(D\BACKUP_HOOK)>time(),'scheduled');
        D\operation(['do'=>'backup_create','label'=>'Named point']);
        wp_set_current_user(0);
        do_action(D\BACKUP_HOOK);
        wp_set_current_user(1);
        $points=array_values(D\opt('backup_points'));
        expect5(count($points)===2 && $points[0]['trigger']==='schedule' && $points[0]['reused']>0 && $points[0]['written']===0,'scheduled block reuse');
        $point=$points[0];$dir=$storage.'/'.$point['id'];
        $input=['point'=>$point['id'],'ticket'=>D\digest($point)];
        blocked5(fn()=>D\backup_read($dir,bin2hex(random_bytes(32))),'Wrong backup key');
        blocked5(fn()=>D\backup_read($dir,SITEBRIDGE_BACKUP_KEY,null,'https://elsewhere.test'),'another site');
        blocked5(fn()=>D\backup_directory($storage,'../outside'),'Invalid restore');
        $block=glob($dir.'/*.block')[0];
        rename($block,$block.'.hold');
        blocked5(fn()=>D\operation(['do'=>'backup_verify']+$input),'missing');
        rename($block.'.hold',$block);
        if(is_dir($dest.'/sitebridge-recovery')){
            $recovery=$dest.'/sitebridge-recovery/recover.php';
            foreach([['--verify'],[$storage.'/recover.bin','uploads/fixture.png'],[$storage.'/recover.sbc']] as $args){
                $proc=proc_open(array_merge([PHP_BINARY,$recovery,$dir],$args),[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
                fwrite($pipes[0],SITEBRIDGE_BACKUP_KEY."\n");fclose($pipes[0]);
                $out=stream_get_contents($pipes[1]);fclose($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[2]);
                expect5(proc_close($proc)===0 && str_contains($out,'Verified'),'offline recovery '.$err);
            }
            expect5(file_get_contents($storage.'/recover.bin')===$original,'offline extracted bytes');
            $stream=new D\CopyStream(new SplFileObject($storage.'/recover.sbc','rb'),SITEBRIDGE_BACKUP_KEY,false);
            do{[$type,$data]=$stream->next();}while($type!=='Z');
            unset($stream);
            expect5($data===[$point['rows'],$point['files']],'offline export counts');
            unlink($storage.'/recover.bin');unlink($storage.'/recover.sbc');
            echo "Offline recovery kit verified\n";
        }
        $page=$input+['kind'=>'page','item'=>(string)$id];
        wp_update_post(['ID'=>$id,'post_content'=>'Latest text']);
        D\operation(['do'=>'backup_preview']+$page);
        $slot='sbd_selection_'.get_current_user_id();
        $submit=['do'=>'backup_restore','confirm'=>1];
        $ticket=get_transient($slot)['token'];
        wp_update_post(['ID'=>$id,'post_content'=>'Concurrent edit']);
        blocked5(fn()=>D\operation($submit+['token'=>$ticket]+$page),'preview expired');
        expect5(get_post($id)->post_content==='Concurrent edit','conflict preserved');
        D\operation(['do'=>'backup_preview']+$page);
        D\operation($submit+['token'=>get_transient($slot)['token']]+$page);
        expect5(get_post($id)->post_content==='Reviewed text','post restored');
        file_put_contents($image,$original.'changed');
        $pick=$input+['kind'=>'image','item'=>'fixture.png'];
        D\operation(['do'=>'backup_preview']+$pick);
        D\operation($submit+['token'=>get_transient($slot)['token']]+$pick);
        expect5(file_get_contents($image)===$original,'image restored');
        expect5(!is_dir($storage.'/'.$points[1]['id']) && count(D\opt('backup_points'))===3,'retention');
        D\backup_read($dir,SITEBRIDGE_BACKUP_KEY);
        D\backup_before('apply');
        $latest=array_values(D\opt('backup_points'))[0];
        expect5($latest['trigger']==='deployment' && !is_dir($dir),'verified after pruning');
        $new=$storage.'/'.$latest['id'];
        $bad=glob($new.'/*.block')[0];
        $bytes=file_get_contents($bad);
        file_put_contents($bad,substr($bytes,0,-2));
        try{blocked5(fn()=>D\backup_before('apply'),'Incomplete backup');}
        finally{file_put_contents($bad,$bytes);}
        expect5(D\opt('backup_status')['state']==='Failed' && count(D\opt('backup_points'))===3,'failure leaves points in place');
        $fresh=D\backup_create('New baseline','manual',true);
        expect5($fresh['reused']===0 && $fresh['written']>0,'independent snapshot');
        D\operation(['do'=>'backup_settings','keep'=>3,'interval'=>'off']);
        expect5(!wp_next_scheduled(D\BACKUP_HOOK),'unscheduled');
        ob_start();D\backup_panel();$html=ob_get_clean();
        expect5(str_contains($html,'Verified') && !str_contains($html,SITEBRIDGE_BACKUP_KEY),'private key excluded');
        echo "Scheduled, incremental, integrity, selective recovery and retention checks passed\n";
    }finally{
        wp_set_current_user(1);
        foreach(D\opt('backup_points') as $saved)D\backup_remove($storage.'/'.$saved['id']);
        foreach(['backup_policy','backup_points','backup_status','backup_binding'] as $key)D\forget($key);
        wp_delete_post($id,true);
        unlink($image);
        rmdir($storage);
    }
}
backups56($root,$dest);
