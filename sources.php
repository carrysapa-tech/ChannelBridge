<?php
require __DIR__.'/app/bootstrap.php';require_login();
$msg='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 verify_csrf();
 $type=(string)($_POST['source_type']??'facebook_page');
 $name=trim((string)($_POST['name']??''));
 $external=trim((string)($_POST['external_id']??''));
 $token=trim((string)($_POST['access_token']??''));
 $url=trim((string)($_POST['source_url']??''));
 if(!in_array($type,['facebook_page','whatsapp_channel'],true))$msg='Choose a supported source type.';
 elseif($name===''||strlen($name)>190||strlen($external)>255||strlen($token)>5000||strlen($url)>2000)$msg='Check the source name and field lengths.';
 else{
  try{
   $storedToken=$type==='facebook_page'&&$token!==''?encrypt_facebook_access_token($token):null;
   $s=$pdo->prepare('INSERT INTO sources(source_type,name,external_id,access_token,source_url) VALUES(?,?,?,?,?)');
   $s->execute([$type,$name,$external?:null,$storedToken,$url?:null]);
   log_event($pdo,'info','Source added',['type'=>$type,'name'=>$name]);
   $msg='Source saved.'.($type==='facebook_page'?' Add it to the Connections page before importing licensed posts.':'');
  }catch(Throwable $e){$msg='Source could not be saved: '.$e->getMessage();}
 }
}
$rows=$pdo->query('SELECT id,source_type,name,external_id,source_url,enabled,last_checked_at FROM sources ORDER BY id DESC')->fetchAll();
require __DIR__.'/app/layout.php';page_header('Sources');?><h1>Sources</h1><p class="page-intro">Manage the channels ChannelBridge monitors. Set delivery destinations on the <a href="connections.php">Connections</a> page.</p><div class="panel"><h2>Add a source</h2><?php if($msg)echo '<p class="notice">'.h($msg).'</p>';?><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><label>Source type</label><select name="source_type"><option value="facebook_page">Facebook Page (manual licensed-post import)</option><option value="whatsapp_channel">WhatsApp Channel (manage and verify in WhatsApp Integration)</option></select><label>Display name</label><input name="name" maxlength="190" required><label>Facebook Page ID (optional for manual import)</label><input name="external_id" maxlength="255"><label>Page access token (only for an approved Graph API integration)</label><textarea name="access_token" rows="3" maxlength="5000" placeholder="Optional. Saved encrypted; never paste tokens into chat."></textarea><label>Page URL</label><input name="source_url" maxlength="2000" placeholder="https://www.facebook.com/..."><button class="btn primary">Save source</button></form></div>
<div class="panel"><h2>Configured sources</h2><table class="table"><tr><th>Type</th><th>Name</th><th>ID</th><th>Enabled</th><th>Last checked</th></tr><?php foreach($rows as $r):?><tr><td><?=h($r['source_type'])?></td><td><?=h($r['name'])?></td><td><?=h($r['external_id']??'â€”')?></td><td><?= $r['enabled']?'Yes':'No'?></td><td><?=h($r['last_checked_at']??'Never')?></td></tr><?php endforeach;?><?php if(!$rows):?><tr><td colspan="5">No sources configured.</td></tr><?php endif;?></table></div><?php page_footer();?>
