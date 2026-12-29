<?php
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';
require_login();
require __DIR__ . '/app/layout.php';

page_header('Facebook Watcher');
render_fb_posts_section($pdo, 20);
page_footer();
