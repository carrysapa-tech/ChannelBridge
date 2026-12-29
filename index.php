<?php
require __DIR__.'/app/bootstrap.php';
require_login();
require __DIR__.'/app/whatsapp.php';

$counts = $pdo->query(
    "SELECT
      (SELECT COUNT(*) FROM sources WHERE source_type='whatsapp_channel') AS source_total,
      (SELECT COUNT(*) FROM sources WHERE source_type='whatsapp_channel' AND enabled=1 AND monitoring_enabled=1) AS source_active,
      (SELECT COUNT(*) FROM destinations WHERE destination_type='whatsapp_channel' AND enabled=1
        AND metadata_verified_at IS NOT NULL AND permission_verified_at IS NOT NULL AND channel_jid IS NOT NULL) AS destination_ready,
      (SELECT COUNT(*) FROM posts p JOIN sources s ON s.id=p.source_id WHERE s.source_type='whatsapp_channel') AS imported,
      (SELECT COUNT(*) FROM publishing_queue WHERE status='queued') AS queued,
      (SELECT COUNT(*) FROM publishing_queue WHERE status='publishing') AS publishing,
      (SELECT COUNT(*) FROM publishing_queue WHERE status='published') AS published,
      (SELECT COUNT(*) FROM publishing_queue WHERE status='failed') AS failed,
      (SELECT COUNT(*) FROM publishing_queue WHERE status='skipped') AS skipped,
      (SELECT COUNT(*) FROM source_destination_routes r
        JOIN sources s ON s.id=r.source_id
        JOIN destinations d ON d.id=r.destination_id
        WHERE s.source_type='whatsapp_channel' AND d.destination_type='whatsapp_channel') AS route_total,
      (SELECT COUNT(*) FROM source_destination_routes r
        JOIN sources s ON s.id=r.source_id
        JOIN destinations d ON d.id=r.destination_id
        WHERE r.enabled=1 AND s.enabled=1
          AND s.source_type='whatsapp_channel' AND s.monitoring_enabled=1
          AND d.enabled=1 AND d.metadata_verified_at IS NOT NULL
          AND d.permission_verified_at IS NOT NULL
          AND d.channel_jid IS NOT NULL
          AND d.channel_jid<>s.external_id) AS route_ready"
)->fetch();
$connection = $pdo->query('SELECT status,last_sync_at,last_publish_at FROM whatsapp_connection WHERE id=1')->fetch() ?: [];
$latest = $pdo->query(
    "SELECT p.*,s.name AS source_name
     FROM posts p JOIN sources s ON s.id=p.source_id
     WHERE s.source_type='whatsapp_channel'
     ORDER BY p.id DESC LIMIT 8"
)->fetchAll();
$routes = $pdo->query(
    "SELECT r.enabled AS route_enabled,s.name AS source_name,s.source_type,s.enabled AS source_enabled,
            s.monitoring_enabled,d.name AS destination_name,d.enabled AS destination_enabled,
            s.external_id AS source_external_id,d.channel_jid AS destination_channel_jid,
            d.metadata_verified_at,d.permission_verified_at
     FROM source_destination_routes r
     JOIN sources s ON s.id=r.source_id
     JOIN destinations d ON d.id=r.destination_id
     WHERE s.source_type='whatsapp_channel' AND d.destination_type='whatsapp_channel'
     ORDER BY s.name,d.name LIMIT 8"
)->fetchAll();
$activity = $pdo->query(
    "SELECT status AS level,message,created_at FROM whatsapp_sync_logs
     ORDER BY created_at DESC LIMIT 6"
)->fetchAll();
$autoRepost = whatsapp_setting($pdo, 'auto_repost_enabled', '0') === '1';
$connectionStatus = (string)($connection['status'] ?? 'disconnected');
$connectionClass = $connectionStatus === 'connected' ? 'is-connected' : (in_array($connectionStatus, ['waiting_qr', 'connecting'], true) ? 'is-warning' : '');
$dashboardMetrics = [
    ['source_total', 'WhatsApp sources', 'Channels configured', 'broadcast', 'blue'],
    ['source_active', 'Sources monitoring', 'Enabled and watching', 'broadcast', 'green'],
    ['destination_ready', 'Verified destinations', 'Test post acknowledged', 'shield', 'teal'],
    ['route_ready', 'Routes ready', 'Verified delivery paths', 'route', 'violet'],
    ['queued', 'Waiting to publish', 'Items in the queue', 'send', 'amber'],
    ['published', 'Published', 'Confirmed by WhatsApp', 'check', 'green'],
    ['failed', 'Needs attention', 'Failed deliveries to review', 'alert', 'rose'],
];

require __DIR__.'/app/layout.php';
page_header('Dashboard');
?>
<section class="hero">
  <div class="hero-copy">
    <div class="eyebrow">WhatsApp publishing workspace</div>
    <h1>Your channel operations, at a glance</h1>
    <p class="page-intro">Monitor sources, verify destinations, and keep every delivery on track from one place.</p>
  </div>
  <div class="hero-actions">
    <span class="hero-status <?=$connectionClass?>"><span class="topbar-dot"></span>WhatsApp <?=h(str_replace('_', ' ', $connectionStatus))?></span>
    <a class="btn primary" href="whatsapp.php">Open WhatsApp workspace</a>
  </div>
</section>

<div class="grid dashboard-metrics" style="margin-bottom:20px" aria-label="WhatsApp publishing metrics">
  <?php foreach ($dashboardMetrics as [$key, $label, $hint, $icon, $tone]): ?>
    <article class="metric-card dashboard-metric">
      <div class="dashboard-metric-top">
        <div class="metric-label"><?=h($label)?></div>
        <span class="metric-icon tone-<?=h($tone)?>"><?=ui_icon_svg($icon)?></span>
      </div>
      <div class="metric"><?=h((string)($counts[$key] ?? 0))?></div>
      <small class="metric-hint"><?=h($hint)?></small>
    </article>
  <?php endforeach; ?>
</div>

<div class="status-strip dashboard-status">
  <div class="status-item"><span>Linked account</span><strong><?=h($connectionStatus === 'connected' ? 'Connected' : 'Not connected')?></strong></div>
  <div class="status-item"><span>Automatic publishing</span><strong><?=$autoRepost ? 'On' : 'Off — review setup'?></strong></div>
  <div class="status-item"><span>Last confirmed delivery</span><strong><?=h($connection['last_publish_at'] ?? 'None yet')?></strong></div>
</div>

<section class="steps" aria-label="WhatsApp setup steps">
  <article class="step-card"><span class="step-number">1</span><strong>Link your account</strong><p>Pair your dedicated WhatsApp account with the connector.</p><a href="whatsapp.php#account">Connection setup</a></article>
  <article class="step-card"><span class="step-number">2</span><strong>Add channels</strong><p>Choose the Channels to monitor and the Channels you publish to.</p><a href="whatsapp.php#channels">Manage channels</a></article>
  <article class="step-card"><span class="step-number">3</span><strong>Verify and route</strong><p>Test publishing permission before connecting sources to destinations.</p><a href="connections.php">Configure routes</a></article>
  <article class="step-card"><span class="step-number">4</span><strong>Review automation</strong><p>Automatic reposting is opt-in and requires verified destinations.</p><a href="whatsapp.php#automation">Automation controls</a></article>
</section>

<section class="panel dashboard-panel">
  <div class="top">
    <div>
      <h2>WhatsApp delivery routes</h2>
      <p class="muted">Each route controls which verified destinations receive new posts from a monitored source.</p>
    </div>
    <a class="btn" href="connections.php">Edit routes</a>
  </div>
  <table class="table">
    <thead><tr><th>Source</th><th>Destination</th><th>Route</th><th>Readiness</th></tr></thead>
    <tbody>
      <?php foreach ($routes as $route): ?>
        <?php
        $ready = (int)$route['route_enabled'] && (int)$route['source_enabled']
            && ($route['source_type'] === 'facebook_page' || (int)$route['monitoring_enabled'])
            && (int)$route['destination_enabled'] && !empty($route['metadata_verified_at'])
            && !empty($route['permission_verified_at']) && !empty($route['destination_channel_jid'])
            && ($route['source_type'] === 'facebook_page' || $route['destination_channel_jid'] !== $route['source_external_id']);
        ?>
        <tr>
          <td><?=h($route['source_name'])?></td>
          <td><?=h($route['destination_name'])?></td>
          <td><span class="pill"><?=$route['route_enabled'] ? 'On' : 'Off'?></span></td>
          <td><span class="status <?=$ready ? 'status-good' : 'status-warn'?>"><?=$ready ? 'Ready' : 'Needs attention'?></span></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$routes): ?><tr><td colspan="4"><div class="empty-state">No routes configured. <a href="connections.php">Create your first connection</a>.</div></td></tr><?php endif; ?>
    </tbody>
  </table>
</section>

<section class="panel dashboard-panel">
  <div class="top">  <h2>Recent WhatsApp posts</h2><a class="btn" href="history.php">View publishing history</a></div>
  <table class="table">
    <thead><tr><th>Content</th><th>Source</th><th>Status</th><th>Added</th></tr></thead>
    <tbody>
      <?php foreach ($latest as $post): ?>
        <tr>
          <td><?=h(mb_strimwidth($post['content_text'] ?? '['.$post['content_type'].']', 0, 90, '…'))?></td>
          <td><?=h($post['source_name'] ?? 'Test / removed source')?></td>
          <td><span class="pill <?=h((string)$post['status'])?>"><?=h($post['status'])?></span></td>
          <td><?=h($post['created_at'])?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$latest): ?><tr><td colspan="4" class="muted">No posts yet. Add a source in WhatsApp setup.</td></tr><?php endif; ?>
    </tbody>
  </table>
</section>

<section class="panel dashboard-panel">
  <div class="top"><h2>Recent activity</h2><a class="btn" href="history.php">Open history</a></div>
  <?php foreach ($activity as $item): ?>
    <p><span class="pill"><?=h($item['level'])?></span> <?=h($item['message'])?> <small><?=h($item['created_at'])?></small></p>
  <?php endforeach; ?>
  <?php if (!$activity): ?><p class="muted">No activity recorded yet.</p><?php endif; ?>
</section>
<?php page_footer(); ?>
