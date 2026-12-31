<?php
if (PHP_SAPI!=='cli')exit;
use SiteBridge\Deploy as D;
[$script,$mode,$base,$source,$dest]=$argv;
if(!preg_match('/^sbt_[a-f0-9]{12}$/D',$base))exit(2);
$local=$mode==='source';
$db=$base.($local?'_a':'_b');
$root=sys_get_temp_dir().'/'.$db;
if(!is_dir($root))mkdir($root);
define('WP_CONTENT_DIR',$root);
define('ABSPATH',rtrim(str_replace('\\','/',$source),'/').'/');
define('WP_ENVIRONMENT_TYPE',$mode==='factor'?'production':'staging');
define('SECURE_AUTH_KEY',hash('sha512','test-key'.$db));
define('SECURE_AUTH_SALT',hash('sha512','test-salt'.$db));
define('DB_NAME',$db);
define('DB_USER',getenv('SB_TEST_USER'));
define('DB_PASSWORD',getenv('SB_TEST_PASSWORD')?:'');
$port=getenv('SB_TEST_PORT')?:'3306';
if(!ctype_digit($port) || (int)$port<1 || (int)$port>65535)exit(2);
define('DB_HOST',getenv('SB_TEST_PORT')?'127.0.0.1:'.$port:'localhost');
define('DB_CHARSET','utf8mb4');
define('DB_COLLATE','');
if(!in_array($mode,['store','store-install','factor'],true))define('WP_INSTALLING',true);
define('DISABLE_WP_CRON',true);
define('WP_DEBUG',true);
define('WP_DEBUG_DISPLAY',false);
$url=$local?'https://local.test':'https://staging.test';
$_SERVER['HTTP_HOST']=substr($url,8);
$_SERVER['HTTPS']='on';
$_SERVER['REQUEST_URI']='/';
$_SERVER['SERVER_PROTOCOL']='HTTP/1.1';
$_SERVER['SERVER_PORT']=443;
$_SERVER['SERVER_NAME']=$_SERVER['HTTP_HOST'];
$_SERVER['REQUEST_METHOD']='GET';
$table_prefix='wp_';
$GLOBALS['wp_filter']['pre_wp_mail'][1][]=['function'=>static fn()=>true,'accepted_args'=>0];
$GLOBALS['wp_filter']['pre_http_request'][1][]=['function'=>static fn()=>new WP_Error('offline'),'accepted_args'=>0];
foreach(['themes/twentytwentyfive','plugins','uploads','mu-plugins'] as $d)if(!is_dir("$root/$d"))mkdir("$root/$d",0777,true);
$style="$root/themes/twentytwentyfive/style.css";
if(!file_exists($style)){
 file_put_contents($style,"/* Theme Name: Test */\n");file_put_contents(dirname($style).'/index.php','<?php');
}
require ABSPATH.'wp-settings.php';
require_once ABSPATH.'wp-admin/includes/upgrade.php';
require $dest.'/plugin/sitebridge-deployment-manager.php';
function expect5($v,$why){if(!$v)throw new Exception($why);}
function blocked5($cb,$message){
 try{$cb();}catch(Throwable $e){echo 'Rejected '.$e->getMessage()."\n";if(str_contains($e->getMessage(),$message))return;throw $e;}
 throw new Exception('Did not reject '.$message);
}
expect5(D\replace_same_text("<?php\r\n// example\n","<?php\n// example\n"),'mixed checkout line endings');
expect5(!D\replace_same_text("x\r\n","y\n"),'managed code edit');
expect5(!D\replace_same_text("x\0\r\n","x\0\n"),'binary difference');
expect5(!D\replace_same_text("x\r\r\n","x\r\n"),'extra carriage return');
if(in_array($mode,['source','target','store-init','factor-init'])){
 wp_install('Demo','sbdemo','demo@example.test',false,'',bin2hex(random_bytes(22)));
 update_option('home',$url);update_option('siteurl',$url);
 update_option('stylesheet','twentytwentyfive');update_option('template','twentytwentyfive');
 update_option('active_plugins',['sitebridge-deployment-manager/sitebridge-deployment-manager.php']);
}
wp_installing(false);
wp_cache_flush();
wp_set_current_user(1);
$bad=false;
add_filter('pre_http_request',function($v,$args,$url)use(&$bad){
 if(str_contains($url,'sbd_check'))return ['response'=>['code'=>$bad?500:200],'body'=>'<body>Site</body>'];
 return $v;
},5,3);
if($mode==='factor-init'){
 update_option('active_plugins',['two-factor/two-factor.php']);
 exit;
}
if($mode==='factor'){
 require __DIR__.'/factor.php';
 exit;
}
if($mode==='store-init'){
 update_option('active_plugins',['woocommerce/woocommerce.php']);
 exit;
}
if($mode==='store-install'){
 WC_Install::install();
 exit;
}
if($mode==='store'){
 require __DIR__.'/store.php';
 exit;
}
$key=hash('sha256',$base);
$path=sys_get_temp_dir().'/'.$base.'.sbc';
try{
 D\copy_access();
 if($local){
  update_option('sbd_seed','fake');
  update_option('example_nested',['test'=>serialize(['path'=>$url.'/page'])]);
  $wpdb->query("CREATE TABLE wp_sample (id int PRIMARY KEY, rawdata longblob, kind enum('manual','trigger')) ENGINE=InnoDB");
  $wpdb->query("INSERT INTO wp_sample VALUES(5,UNHEX('00FF40'),'trigger')");
  wp_insert_post(['post_title'=>'Local demo','post_type'=>'page','post_status'=>'publish','post_content'=>$url.'/wp-content/uploads/test.jpg']);
  file_put_contents($root.'/uploads/test.jpg',random_bytes(1300000));
  if(getenv('SB_LARGE_TEST')==='1'){
   expect5(PHP_INT_SIZE===8 && disk_free_space($root)>24*1024**3,'large test requires 24 GiB free');
   $large=new SplFileObject($root.'/uploads/large.bin','xb');
   $hash=hash_init('sha256');
   $zeros=str_repeat("\0",1048576);
   for($n=0;$n<5120;$n++){
    $block=$n%5===0?random_bytes(1048576):$zeros;
    hash_update($hash,$block);
    expect5($large->fwrite($block)===1048576,'large source write');
   }
   unset($large,$block,$zeros);
   update_option('large_sha',hash_final($hash));
   file_put_contents($root.'/uploads/after-large.txt','large boundary');
  }
  mkdir($root.'/uploads/elementor/css',0777,true);
  file_put_contents($root.'/uploads/elementor/css/post-7.css','source CSS');
  $f=new SplFileObject($path,'xb');D\copy_export($f,$key);unset($f);echo 'export ok '.filesize($path)."\n";
 }elseif($mode==='target'){

  if(getenv('SB_TEST_SOFTWARE')==='1'){
   require __DIR__.'/delivery.php';
   exit(0);
  }
  require __DIR__.'/guide.php';
  require __DIR__.'/backups.php';
  require __DIR__.'/sync.php';
  require __DIR__.'/references.php';
  require __DIR__.'/automation.php';
  require __DIR__.'/security.php';
  require __DIR__.'/developer.php';
  foreach(['-1','+2','1e6',[],null,'9223372036854775808','1.5'] as $invalid)
   blocked5(fn()=>D\copy_number($invalid),'Invalid upload position');
  expect5(D\copy_number('0')===0 && D\copy_number('4194304')===4194304,'valid upload numbers');
  blocked5(fn()=>D\validated_upload(['error'=>0,'tmp_name'=>$style,'size'=>filesize($style)],PHP_INT_MAX),'complete upload');
  $originalBytes=file_get_contents($style);
  $original=hash('sha256',$originalBytes);
  blocked5(fn()=>D\replace_install($style,$original,hash('sha256','expected'),0644,static fn($out)=>$out->fwrite('short')),'replacement failed');
  expect5(hash_file('sha256',$style)===$original && !glob(dirname($style).'/.sb-*.php'),'rejected replacement cleanup');
  blocked5(fn()=>D\replace_install($style,$original,hash('sha256','new'),0644,static function($out)use($style){
    $out->fwrite('new');
    file_put_contents($style,'concurrent');
  }),'replacement failed');
  expect5(file_get_contents($style)==='concurrent' && !glob(dirname($style).'/.sb-*.php'),'preserve concurrent edits');
  file_put_contents($style,$originalBytes);
  echo "Upload checks and failed swap passed\n";
  D\copy_fresh();echo "fresh install ok\n";
  foreach(['overview','export','copy','github','history','connections','changes','setup','gitsettings','content','plugins','database','checks','security','log','inbox'] as $tab){
   $_GET['tab']=$tab;ob_start();D\screen();$view=ob_get_clean();
   expect5(str_contains($view,'SiteBridge'),'screen '.$tab);
   if(in_array($tab,['overview','export'],true))expect5(str_contains($view,'fetch(form.getAttribute("action"),') && !str_contains($view,'fetch(form.action,'),'admin-post endpoint avoids named input collision');
   if($tab==='overview')expect5(str_contains($view,'Deployment path') && str_contains($view,'Release preview') && str_contains($view,'Deployment timeline') && str_contains($view,'Deployment order') && str_contains($view,'Review rollback options'),'home guidance');
   if($tab==='history')expect5(str_contains($view,'No recovery records yet') && str_contains($view,'host backup'),'recovery guidance');
   if($tab==='export')expect5(str_contains($view,'copy_download') && !str_contains($view,'copy_restore'),'export isolation');
   if($tab==='copy')expect5(!str_contains($view,'copy_download') && str_contains($view,'copy_restore'),'import isolation');
   if(getenv('SB_TEST_VIEWS') && in_array($tab,['copy','overview','github']))file_put_contents(sys_get_temp_dir().'/sbd5-'.$tab.'.html',preg_replace('/[a-f0-9]{64}/','samplekey',$view));
  }
  ob_start();
  D\sb_order(['connected'=>true,'blocks'=>['Native upgrade required'],'diff'=>array_fill_keys(['plugins','core','db','schema','settings','code'],[])],['changes'=>1]);
  $order=ob_get_clean();
  expect5(str_contains($order,'Blocked') && str_contains($order,'Native upgrade required'),'deployment order');
  if(!D\MANUAL_DELIVERY){
    expect5(!function_exists('SiteBridge\\Deploy\\pull_execute'),'manual code omitted');
    foreach(['manual_pair','pull_apply','pull_undo'] as $op)blocked5(fn()=>D\operation(['do'=>$op]),'unavailable');
    echo "Directory edition delivery guards passed\n";
  }
  expect5(!D\opt('timeline'),'empty timeline');
  $secret='secret-value-must-not-appear';
  blocked5(fn()=>D\DeploymentRun::execute(['do'=>'apply','confirm'=>1,'ticket'=>$secret]),'expired');
  $events=D\opt('timeline');$event=end($events);
  expect5($event['state']==='Failed' && !str_contains(D\json($events),$secret),'failed preflight privacy');
  ob_start();D\sb_timeline();$view=ob_get_clean();
  expect5(str_contains($view,'Failed') && !str_contains($view,'Review rollback'),'no stale undo');
  D\operation(['do'=>'clear']);
  expect5(!D\opt('timeline'),'clear timeline');
  for($attempt=0;$attempt<26;$attempt++){
    try{D\DeploymentRun::execute(['do'=>'restore','confirm'=>1,'ticket'=>'no-history']);}catch(D\Notice $ignored){}
  }
  expect5(count(D\opt('timeline'))===25,'timeline retention');
  D\operation(['do'=>'clear']);
  $test=['connected'=>true,'error'=>'','updates'=>[],'blocks'=>[],'diff'=>array_fill_keys(['plugins','core','db','schema','settings','code'],[])];
  D\save('target','https://preview.test');
  $rows=array_fill(1,25,['group'=>'changes']);
  ob_start();D\sb_release_preview($test,[],$rows,'');$view=ob_get_clean();
  expect5(substr_count($view,'name="ids[]"')===20,'preview limit');
  ob_start();D\sb_release_preview($test,['conflicts'=>1],$rows,'');$view=ob_get_clean();
  expect5(str_contains($view,'Review conflicts') && !str_contains($view,'Preview content batch'),'conflict pause');
  ob_start();D\sb_release_preview($test,[],$rows,'unavailable');$view=ob_get_clean();
  expect5(!str_contains($view,'Preview content batch'),'offline pause');
  D\forget('target');
  echo "screens ok\n";
 }elseif($mode==='large' && getenv('SB_LARGE_TEST')==='1'){
  $archive=new SplFileObject($path,'rb');
  $length=$archive->fstat()['size'];
  expect5($length>1024**3,'large archive length');
  $id='';
  for($offset=0;$offset<$length;$offset+=strlen($block)){
   $block=$archive->fread(4194304);
   expect5(is_string($block) && $block!=='','large upload block');
   $id=D\copy_part($id,$offset,$length,$block);
  }
  unset($block,$archive);
  echo D\copy_finish($id,$key)."\n";
  expect5(!file_exists(D\copy_part_path($id)),'large upload cleanup');
  echo 'Large archive OK, bytes '.$length.', peak PHP bytes '.memory_get_peak_usage(true)."\n";
 }elseif($mode==='populated'){
  $wpdb->query("CREATE TABLE wp_dest_only (id int PRIMARY KEY) ENGINE=InnoDB");
  $wpdb->query("INSERT INTO wp_dest_only VALUES(42)");
  update_option('target_only','old target');
  update_option('sbd_trust',['host'=>$url,'from'=>'https://local.test','key'=>str_repeat('1',64)]);
  wp_insert_user(['user_login'=>'destination-test','user_pass'=>bin2hex(random_bytes(20))]);
  $before=random_bytes(1080000);
  file_put_contents($root.'/uploads/test.jpg',$before);
  file_put_contents($root.'/uploads/existing.txt','preserved');
  file_put_contents($style,'/* destination style */');
  unlink(dirname($style).'/index.php');
  $_GET=['tab'=>'copy','restore'=>'replace'];
  ob_start();D\screen();$view=ob_get_clean();
  expect5(str_contains($view,'name="phrase"') && str_contains($view,'Replace existing website'),'replacement form unavailable');
  if(getenv('SB_TEST_VIEWS'))file_put_contents(sys_get_temp_dir().'/sbd5-replace.html',preg_replace('/[a-f0-9]{64}/','samplekey',$view));
  $approve=['method'=>'replace','confirm'=>1,'isolated'=>1,'address'=>$url,'phrase'=>'REPLACE'];
  blocked5(fn()=>D\replace_mode(array_merge($approve,['phrase'=>'wrong'])),'Confirm isolation');
  blocked5(fn()=>D\replace_mode(array_merge($approve,['address'=>'https://unrelated.test'])),'Confirm isolation');
  expect5(D\replace_mode($approve),'confirmation');
  blocked5(fn()=>D\copy_import(new SplFileObject($path,'rb'),$key),'unpaired');
  $restore=static fn()=>D\copy_import(new SplFileObject($path,'rb'),$key,true);
  $css=$root.'/uploads/elementor/css/post-7.css';
  mkdir(dirname($css),0777,true);
  add_filter('pre_http_request',static function($v,$args,$url)use($css){
   if(str_contains($url,'sbd_check'))file_put_contents($css,'generated CSS');
   return $v;
  },20,3);
  expect5(D\replace_generated_css('uploads','elementor/design-system-sync/design-system-sync.css')
   && !D\replace_generated_css('uploads','elementor/screenshots/image.png')
   && !D\replace_generated_css('themes','elementor/css/site.css'),'generated CSS scope');
  // Mutate a real upload after staging, during the second table inventory.
  $scans=0;
  $race=static function($sql)use(&$scans,$root){
   if(str_contains($sql,'information_schema.triggers') && ++$scans===2)
    file_put_contents($root.'/uploads/test.jpg','concurrent edit');
   return $sql;
  };
  $inventory=$wpdb->get_col('SHOW TABLES');
  add_filter('query',$race);
  blocked5($restore,'File uploads/test.jpg');
  remove_filter('query',$race);
  expect5($inventory===$wpdb->get_col('SHOW TABLES') && file_get_contents($root.'/uploads/test.jpg')==='concurrent edit','failed snapshot cleanup');
  file_put_contents($root.'/uploads/test.jpg',$before);
  foreach([
   [new WP_Error('http_request_failed','cURL error 28: secret'),'cURL 28'],
   [['response'=>['code'=>302],'headers'=>['location'=>'https://example.org/secret']],'HTTP 302'],
   [['response'=>['code'=>403]],'HTTP 403'],
   [['response'=>['code'=>200],'body'=>'incomplete'],'closing body'],
   [['response'=>['code'=>200],'body'=>'<body class="wp-die-message"></body>'],'WordPress error page']
  ] as [$sample,$expected]){
   $mock=static fn()=>$sample;
   add_filter('pre_http_request',$mock,50);
   try{D\copy_probe('Before restore');throw new Exception('probe should fail');}
   catch(D\Notice $e){
    expect5(str_contains($e->getMessage(),$expected) && !str_contains($e->getMessage(),'secret') && str_contains($e->getMessage(),'Before restore'),'health diagnostic '.$expected);
   }finally{remove_filter('pre_http_request',$mock,50);}
  }
  $timeouts=[];
  $cold=static function($v,$args)use(&$timeouts){
   $timeouts[]=$args['timeout'];
   return count($timeouts)===1?new WP_Error('http_request_failed','cURL error 28: timeout'):$v;
  };
  add_filter('pre_http_request',$cold,50,2);
  D\copy_probe('Cold homepage');
  remove_filter('pre_http_request',$cold,50);
  expect5(array_map('intval',$timeouts)===[45,15],'restore timeout retry');
  echo "Cold homepage retry verified\n";
  $calls=0;
  $fail=function($v,$args,$url)use(&$calls){
   if(str_contains($url,'sbd_check') && ++$calls===2)return ['response'=>['code'=>500],'body'=>'failed'];
   return $v;
  };
  add_filter('pre_http_request',$fail,30,3);
  blocked5($restore,'Previous tables and files restored.');
  remove_filter('pre_http_request',$fail,30);
  expect5(get_option('target_only')==='old target' && file_get_contents($root.'/uploads/test.jpg')===$before && !is_file(dirname($style).'/index.php') && !D\opt('replace_pending'),'rollback after failed check');
  $bytes=file_get_contents($path);$id='';
  for($i=0;$i<strlen($bytes);$i+=524288)$id=D\copy_part($id,$i,strlen($bytes),substr($bytes,$i,524288));
  echo D\copy_restore($approve+['upload'=>$id,'key'=>$key])."\n";
  expect5(get_option('home')===$url && !get_option('target_only') && get_option('example_nested') && D\opt('trust')['host']===$url,'target options');
  expect5(!in_array('wp_dest_only',D\copy_tables()) && (int)$wpdb->get_var('SELECT COUNT(*) FROM wp_users')===1,'replaced tables and accounts');
  expect5(file_get_contents($root.'/uploads/existing.txt')==='preserved' && filesize($root.'/uploads/test.jpg')===1300000,'existing upload replacement');
  file_put_contents($root.'/uploads/orig.sha',hash('sha256',$before));
  expect5(file_get_contents($css)==='generated CSS','generated CSS overwritten');
  file_put_contents($css,'regenerated after restore');
  ob_start();D\sb_recovery_guide(true);$summary=ob_get_clean();
  expect5(str_contains($summary,'Whole website') && str_contains($summary,'newer orders'),'site restore scope');
  echo "populated site replacement verified\n";
 }elseif($mode==='undo'){
  $undo=['address'=>$url,'phrase'=>'ROLL BACK','ticket'=>D\digest(D\opt('site_backup')),'confirm'=>1];
  blocked5(fn()=>D\operation(['do'=>'site_undo','phrase'=>'wrong']+$undo),'Confirm the current rollback point');
  $edited=file_get_contents($style);
  file_put_contents($style,'later edit');
  blocked5(fn()=>D\operation(['do'=>'site_undo']+$undo),'newer file edit');
  file_put_contents($style,$edited);
  echo D\operation(['do'=>'site_undo']+$undo)."\n";
  expect5(get_option('target_only')==='old target' && (int)$wpdb->get_var('SELECT id FROM wp_dest_only')===42 && (int)$wpdb->get_var('SELECT COUNT(*) FROM wp_users')===2,'rolled back users and database');
  expect5(hash_file('sha256',$root.'/uploads/test.jpg')===file_get_contents($root.'/uploads/orig.sha') && !is_file(dirname($style).'/index.php') && file_get_contents($style)==='/* destination style */','restored files');
  echo "populated site rollback verified\n";
 }elseif($mode==='restore'){
  $run=static fn()=>D\copy_import(new SplFileObject($path,'rb'),$key);
  blocked5(fn()=>D\copy_import(new SplFileObject($path,'rb'),str_repeat('0',64)),'Wrong backup key');
  $test=new SplTempFileObject(0);$test->fwrite(substr(file_get_contents($path),0,-18));$test->rewind();
  blocked5(fn()=>D\copy_import($test,$key),'Incomplete backup');
  expect5(!file_exists($root.'/uploads/test.jpg'),'partial file');
  $bad=true;
  blocked5($run,'Public page check failed');
  expect5(!file_exists($root.'/uploads/test.jpg') && !get_option('example_nested'),'restore rollback');
  $bad=false;
  $bytes=file_get_contents($path);$id='';
  for($i=0;$i<strlen($bytes);$i+=524288){
   $id=D\copy_part($id,$i,strlen($bytes),substr($bytes,$i,524288));
   if(!$i)blocked5(fn()=>D\copy_part($id,5,strlen($bytes),'bad'),'Interrupted upload');
  }
  $partial=D\copy_part_path($id);
  $handle=fopen($partial,'r+b');
  expect5(ftruncate($handle,strlen($bytes)-1),'test truncation');
  fclose($handle);
  blocked5(fn()=>D\copy_finish($id,$key),'Backup is incomplete');
  file_put_contents($partial,substr($bytes,-1),FILE_APPEND);
  echo D\copy_finish($id,$key)."\n";
  expect5(!file_exists(D\copy_part_path($id)),'chunk cleanup');
 }elseif($mode==='verify'){
  expect5(get_option('home')===$url && !get_option('sbd_seed'),'identity');
  expect5(unserialize(get_option('example_nested')['test'])['path']===$url.'/page','serialized');
  expect5($wpdb->get_var('SELECT HEX(rawdata) FROM wp_sample')==='00FF40','binary');
  expect5($wpdb->get_var("SELECT kind FROM wp_sample")==='trigger','enum migration');
  blocked5(fn()=>D\copy_schema('example','CREATE TABLE '.chr(96).'example'.chr(96).' (n int) ENGINE=InnoDB TRIGGER'),'Unsupported table definition');
  if(getenv('SB_LARGE_TEST')==='1'){
   expect5(filesize($root.'/uploads/large.bin')===5*1024**3 && hash_file('sha256',$root.'/uploads/large.bin')===get_option('large_sha'),'large media digest');
   expect5(file_get_contents($root.'/uploads/after-large.txt')==='large boundary','other media');
   echo "5 GiB verified OK\n";
  }
  expect5(filesize($root.'/uploads/test.jpg')===1300000,'media');
  blocked5(fn()=>D\copy_fresh(),'clean installation');
  echo "database, files, URLs and identity OK\n";
 if(!D\MANUAL_DELIVERY || getenv('SB_MIGRATION_ONLY')){echo "Finished $mode\n";exit(0);}
 $original=file_get_contents($style);
 $remote=$original;
 $readOnly=false;
 $head=str_repeat('a',40);
 $opts=['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA];
 if(getenv('OPENSSL_CONF'))$opts['config']=getenv('OPENSSL_CONF');
 $ssl=openssl_pkey_new($opts);
 expect5($ssl && openssl_pkey_export($ssl,$pem,null,$opts),'test key');
 add_filter('pre_http_request',function($pre,$args,$url)use($pem,&$head,&$remote,&$readOnly){
  if(!str_starts_with($url,'https://api.github.com/'))return $pre;
  $path=parse_url($url,PHP_URL_PATH);
  $payload=json_decode($args['body']??'',true);
  $sha=sha1('blob '.strlen($remote)."\0".$remote);
  $data=match(true){
    str_contains($path,'/app-manifests/')=>['id'=>123,'slug'=>'sb-test','permissions'=>['metadata'=>'read','contents'=>$readOnly?'read':'write','actions'=>'read'],'pem'=>$pem],
    $path==='/app/installations'=>[['id'=>33,'repository_selection'=>'selected']],
    $path==='/installation/repositories'=>['total_count'=>1,'repositories'=>[['id'=>456,'full_name'=>'example/repo','private'=>true]]],
    str_ends_with($path,'/access_tokens')=>['token'=>'fixture'],
    str_ends_with($path,'/git/trees') && isset($payload['tree'][0]['content'])=>['sha'=>str_repeat('e',40)],
    str_ends_with($path,'/git/commits')=>['sha'=>str_repeat('c',40)],
    str_ends_with($path,'/git/refs/heads/staging') && $payload['force']===false=>['object'=>['sha'=>$head=$payload['sha']]],
    str_contains($path,'/git/ref/heads/')=>['ref'=>'refs/heads/'.basename($path),'object'=>['sha'=>$head]],
    str_contains($path,'/git/commits/')=>['tree'=>['sha'=>str_repeat('b',40)]],
    str_ends_with($path,'/git/trees/'.str_repeat('f',40))=>['tree'=>[]],
    str_contains($path,'/actions/workflows/staging.yml/runs')=>$pre && is_array($pre)?json_decode($pre['body'],true):[],
    str_contains($path,'/git/trees/')=>['tree'=>[['type'=>'blob','mode'=>'100644','path'=>'wp-content/themes/twentytwentyfive/style.css','sha'=>$sha]]],
    str_ends_with($path,'/git/blobs/'.$sha)=>['encoding'=>'base64','content'=>base64_encode($remote)],
    default=>throw new Exception('Unexpected HTTP '.$path)
  };
  return ['response'=>['code'=>200],'body'=>D\json($data)];
 },10,3);
 ob_start();D\gh_manifest();$html=ob_get_clean();preg_match('/state=([a-f0-9]+)/',$html,$m);
 D\gh_convert($m[1],'codecode1234');
 $repo=D\gh_discover();
 echo D\operation(['do'=>'manual_pair','role'=>'local','ticket'=>D\digest($repo),'confirm'=>1])."\n";
 file_put_contents($style,$original.'body{margin:0}');
 $c=D\gh_config();
 $p=D\gh_preview($c,'fixture');
 echo D\DeploymentRun::execute(['do'=>'gh_push','ticket'=>D\digest([$c,$p]),'confirm'=>1])."\n";
 expect5($head===str_repeat('c',40),'manual staging push');
 $head=str_repeat('a',40);
 $pin=D\sb_publish_pin($c,'demo/demo.php','2.0',[]);
 expect5($pin['branch']==='staging' && $pin['commit']===str_repeat('c',40),'plugin version commit');
 blocked5(fn()=>D\sb_branches(['production_branch'=>'staging']),'two different branches');
 $plan=D\workflow_plan($repo,'production','main');
 if(getenv('SB_CHECK_WORKFLOWS')==='1')file_put_contents(sys_get_temp_dir().'/generated-production.yml',$plan['yaml']);
 expect5(str_contains($plan['yaml'],"branches: ['main']") && $plan['branch']==='main','workflow branch mapping');
 require __DIR__.'/approval.php';
 file_put_contents($style,$original);
 foreach(['staging','production'] as $role){
  D\forget('manual');
  if($role==='production'){
   D\forget('gh_app');$readOnly=true;
   ob_start();D\gh_manifest(true);$html=ob_get_clean();preg_match('/state=([a-f0-9]+)/',$html,$m);
   D\gh_convert($m[1],'codecode1234');
   blocked5(fn()=>D\gh_token(33,456,true),'read-only access');
  }
  $remote=$original;
  echo D\operation(['do'=>'manual_pair','role'=>$role,'production_branch'=>'main','ticket'=>D\digest($repo),'confirm'=>1])."\n";
  $remote.="body{color:green;}\n";$head=sha1($role);
  $c=D\manual_config();$p=D\pull_preview($c,'fixture');
  expect5(count($p['changed'])===1,'diff');
  if($role==='production')expect5(D\sb_branch($c,$p['branch'])==='main','production branch');
  $_GET['tab']='github';ob_start();D\screen();$screen=ob_get_clean();
  expect5(str_contains($screen,'Pull to '.ucfirst($role)),'pull UI');
  $input=['do'=>'pull_apply','confirm'=>1,'ticket'=>D\digest([$c,$p])];
  if($role==='production')blocked5(fn()=>D\operation($input),'Type production');
  $input['production']='production';
  file_put_contents($style,'local edit');
  blocked5(fn()=>D\operation($input),'Files or branch changed');
  file_put_contents($style,$original);
  $counter=0;
  $fail=function($r,$args,$url)use(&$counter){
    if(str_contains($url,'sbd_check') && ++$counter===2)return ['response'=>['code'=>500],'body'=>'bad'];
    return $r;
  };
  add_filter('pre_http_request',$fail,20,3);
  blocked5(fn()=>D\DeploymentRun::execute($input),'Public page check failed');
  $events=D\opt('timeline');
  expect5(str_contains(end($events)['reason'],'health check') && end($events)['state']==='Reverted','failed health recovery recorded');
  remove_filter('pre_http_request',$fail,20);
  expect5(file_get_contents($style)===$original && !D\opt('pull_journal'),'file rollback');
  echo D\DeploymentRun::execute($input)."\n";
  expect5(file_get_contents($style)===$remote,'pull');
  $events=D\opt('timeline');$last=end($events);
  expect5($last['point']===D\digest(D\opt('pull_backup')) && $last['count']===1,'linked recovery point');
  echo D\DeploymentRun::execute(['do'=>'pull_undo','confirm'=>1,'ticket'=>D\digest(D\opt('pull_backup'))])."\n";
  expect5(file_get_contents($style)===$original,'undo');
  expect5(!D\DeploymentRun::point('pull_apply'),'no stale pull restore point');
 }

 }
 echo "Finished $mode\n";
}catch(Throwable $e){echo get_class($e).' '.$e->getMessage().' '.$e->getFile().' '.$e->getLine()."\n".$e->getTraceAsString()."\n";exit(1);}