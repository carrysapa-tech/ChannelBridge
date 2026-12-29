<?php
require __DIR__.'/app/bootstrap.php';require_login();if($_SERVER['REQUEST_METHOD']!=='POST')exit('POST only');verify_csrf();
$id='test-'.date('YmdHis');$s=$pdo->prepare("INSERT IGNORE INTO posts(source_id,external_post_id,content_text,content_type,status) VALUES(NULL,?,?, 'text','queued')");
$s->execute([$id,'ChannelBridge test post — '.date('Y-m-d H:i:s')]);log_event($pdo,'info','Test post created',['external_id'=>$id]);header('Location:index.php');exit;
