<?php
require __DIR__.'/app/bootstrap.php';
$error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 $s=$pdo->prepare('SELECT * FROM admins WHERE username=?');$s->execute([trim($_POST['username']??'')]);$a=$s->fetch();
 if($a && password_verify($_POST['password']??'',$a['password_hash'])){session_regenerate_id(true);$_SESSION['admin_id']=$a['id'];header('Location:index.php');exit;}
 $error='Incorrect username or password.';
}
require __DIR__.'/app/layout.php';page_header('Login');?>
<div class="panel" style="max-width:430px;margin:50px auto"><h1>Sign in</h1><?php if($error)echo '<p class="bad">'.h($error).'</p>';?><form method="post"><label>Username</label><input name="username" required><label>Password</label><input type="password" name="password" required><button class="btn primary">Sign in</button></form><small>First time? Visit install.php.</small></div><?php page_footer();?>
