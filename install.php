<?php
declare(strict_types=1);
require __DIR__.'/app/bootstrap.php';

$adminExists = (int)$pdo->query('SELECT COUNT(*) FROM admins')->fetchColumn() > 0;
$error = '';

if (!$adminExists && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if (mb_strlen($username) < 3 || mb_strlen($username) > 80) {
        $error = 'Username must be between 3 and 80 characters.';
    } elseif (mb_strlen($password) < 12 || mb_strlen($password) > 200) {
        $error = 'Password must be between 12 and 200 characters.';
    } else {
        $lockName = 'channelbridge_initial_admin';
        $lock = (int)$pdo->query("SELECT GET_LOCK('".$lockName."', 5)")->fetchColumn();
        if ($lock !== 1) {
            $error = 'Could not safely start initial setup. Please try again.';
        } else {
            try {
                $adminExists = (int)$pdo->query('SELECT COUNT(*) FROM admins')->fetchColumn() > 0;
                if ($adminExists) {
                    $error = 'An administrator already exists. Sign in instead.';
                } else {
                    $statement = $pdo->prepare('INSERT INTO admins (username, password_hash) VALUES (?, ?)');
                    $statement->execute([$username, password_hash($password, PASSWORD_DEFAULT)]);
                    session_regenerate_id(true);
                    $_SESSION['admin_id'] = (int)$pdo->lastInsertId();
                    header('Location: index.php', true, 303);
                    exit;
                }
            } finally {
                $pdo->query("SELECT RELEASE_LOCK('".$lockName."')");
            }
        }
    }
}

require __DIR__.'/app/layout.php';
page_header('Initial setup');
?>
<section class="panel" style="max-width:520px;margin:36px auto">
  <?php if ($adminExists): ?>
    <h1>Setup is complete</h1>
    <p>An administrator account already exists. Sign in to continue.</p>
    <a class="btn primary" href="login.php">Go to sign in</a>
  <?php else: ?>
    <h1>Create administrator</h1>
    <p class="page-intro">Create the first account for this ChannelBridge installation.</p>
    <?php if ($error !== ''): ?><p class="bad"><?=h($error)?></p><?php endif; ?>
    <form method="post">
      <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
      <label for="username">Username</label>
      <input id="username" name="username" minlength="3" maxlength="80" autocomplete="username" required>
      <label for="password">Password</label>
      <input id="password" type="password" name="password" minlength="12" maxlength="200" autocomplete="new-password" required>
      <button class="btn primary" type="submit">Create account</button>
    </form>
  <?php endif; ?>
</section>
<?php page_footer(); ?>
