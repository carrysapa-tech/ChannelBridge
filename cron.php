<?php
// CLI poller. Run: php cron.php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require __DIR__.'/app/bootstrap.php';
$settings=$pdo->query('SELECT setting_key,setting_value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
if(($settings['auto_import_enabled']??'1')!=='1'){echo "Auto import disabled.\n";exit;}
$sources=$pdo->query("SELECT * FROM sources WHERE enabled=1 AND source_type='facebook_page' AND external_id IS NOT NULL AND access_token IS NOT NULL")->fetchAll();
foreach($sources as $src){
  try {
    $token=decrypt_facebook_access_token((string)$src['access_token']);
    if(!str_starts_with((string)$src['access_token'],'cb1:')){
      $pdo->prepare('UPDATE sources SET access_token=? WHERE id=?')->execute([encrypt_facebook_access_token($token),$src['id']]);
    }
    $version=$config['graph_api_version']??'v27.0';
    $url='https://graph.facebook.com/'.$version.'/'.rawurlencode($src['external_id']).'/posts?fields=id,message,created_time,permalink_url,attachments{media_type,media,url}&limit=25';
    $ch=curl_init($url);curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>25,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token]]);$body=curl_exec($ch);$http=curl_getinfo($ch,CURLINFO_HTTP_CODE);$err=curl_error($ch);curl_close($ch);
    if($body===false || $http>=400) throw new RuntimeException('Graph API HTTP '.$http.': '.($err?:substr((string)$body,0,500)));
    $data=json_decode($body,true,512,JSON_THROW_ON_ERROR);
    foreach(($data['data']??[]) as $post){
      $pid=$post['id']??null;if(!$pid)continue;
      $text=$post['message']??'';$media=null;$type='text';
      $att=$post['attachments']['data'][0]??[];
      if(!empty($att['media_type']))$type=$att['media_type'];
      if(!empty($att['url']))$media=$att['url'];
      $created=isset($post['created_time'])?date('Y-m-d H:i:s',strtotime($post['created_time'])):null;
      $ins=$pdo->prepare("INSERT IGNORE INTO posts(source_id,external_post_id,content_text,media_url,permalink,content_type,published_at,status) VALUES(?,?,?,?,?,?,?,'queued')");
      $ins->execute([$src['id'],$pid,$text,$media,$post['permalink_url']??null,$type,$created]);
      if($ins->rowCount()) log_event($pdo,'info','Facebook post imported',['source'=>$src['name'],'post_id'=>$pid]);
    }
    $pdo->prepare('UPDATE sources SET last_checked_at=NOW() WHERE id=?')->execute([$src['id']]);
    echo "Checked {$src['name']}\n";
  } catch(Throwable $e) {
    log_event($pdo,'error','Facebook source polling failed',['source'=>$src['name'],'error'=>$e->getMessage()]);
    echo "ERROR {$src['name']}: {$e->getMessage()}\n";
  }
}
echo "Poll complete.\n";
