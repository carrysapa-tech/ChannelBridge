<?php
require __DIR__.'/app/bootstrap.php';
require_login();
require __DIR__.'/app/whatsapp.php';

$message = '';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'route-add') {
            $sourceId = filter_var($_POST['source_id'] ?? null, FILTER_VALIDATE_INT);
            $rawDestinationIds = $_POST['destination_ids'] ?? [];
            if (!$sourceId || !is_array($rawDestinationIds) || !$rawDestinationIds) {
                throw new InvalidArgumentException('Choose one source and at least one destination.');
            }
            $destinationIds = [];
            foreach ($rawDestinationIds as $rawId) {
                if (!is_scalar($rawId)) {
                    throw new InvalidArgumentException('One or more selected destinations are invalid.');
                }
                $destinationId = filter_var($rawId, FILTER_VALIDATE_INT);
                if (!$destinationId || $destinationId < 1) {
                    throw new InvalidArgumentException('One or more selected destinations are invalid.');
                }
                $destinationIds[] = (int)$destinationId;
            }
            $destinationIds = array_values(array_unique($destinationIds));
            if (count($destinationIds) > 100) {
                throw new InvalidArgumentException('Select no more than 100 destinations at a time.');
            }

            $sourceCheck = $pdo->prepare("SELECT id FROM sources WHERE id=? AND source_type IN ('facebook_page','whatsapp_channel')");
            $sourceCheck->execute([(int)$sourceId]);
            if (!$sourceCheck->fetchColumn()) {
                throw new InvalidArgumentException('The selected source does not exist or is not a supported channel.');
            }
            $placeholders = implode(',', array_fill(0, count($destinationIds), '?'));
            $destinationCheck = $pdo->prepare(
                "SELECT COUNT(*) FROM destinations WHERE id IN ($placeholders) AND destination_type='whatsapp_channel'"
            );
            $destinationCheck->execute($destinationIds);
            if ((int)$destinationCheck->fetchColumn() !== count($destinationIds)) {
                throw new InvalidArgumentException('One or more selected destinations do not exist or are not WhatsApp Channels.');
            }

            $pdo->beginTransaction();
            $save = $pdo->prepare(
                'INSERT INTO source_destination_routes(source_id,destination_id,enabled) VALUES(?,?,1)
                 ON DUPLICATE KEY UPDATE enabled=1'
            );
            foreach ($destinationIds as $destinationId) {
                $save->execute([(int)$sourceId, $destinationId]);
            }
            log_event($pdo, 'info', 'Source-to-destination routes saved', [
                'source_id' => (int)$sourceId,
                'destination_ids' => $destinationIds,
            ]);
            $pdo->commit();
            $message = 'Routes saved. New eligible posts from this source will go to the selected destinations.';
        } elseif ($action === 'route-toggle') {
            $sourceId = filter_var($_POST['source_id'] ?? null, FILTER_VALIDATE_INT);
            $destinationId = filter_var($_POST['destination_id'] ?? null, FILTER_VALIDATE_INT);
            $enabled = filter_var($_POST['enabled'] ?? null, FILTER_VALIDATE_INT);
            if (!$sourceId || !$destinationId || $enabled === false || !in_array($enabled, [0, 1], true)) {
                throw new InvalidArgumentException('Invalid route update.');
            }
            $update = $pdo->prepare(
                'UPDATE source_destination_routes SET enabled=? WHERE source_id=? AND destination_id=?'
            );
            $update->execute([$enabled, (int)$sourceId, (int)$destinationId]);
            if ($update->rowCount() === 0) {
                $check = $pdo->prepare(
                    'SELECT COUNT(*) FROM source_destination_routes WHERE source_id=? AND destination_id=?'
                );
                $check->execute([(int)$sourceId, (int)$destinationId]);
                if (!(int)$check->fetchColumn()) {
                    throw new InvalidArgumentException('The selected route no longer exists.');
                }
            }
            log_event($pdo, 'info', $enabled ? 'Source-to-destination route enabled' : 'Source-to-destination route paused', [
                'source_id' => (int)$sourceId,
                'destination_id' => (int)$destinationId,
            ]);
            $message = $enabled ? 'Route enabled for new posts.' : 'Route paused for new posts.';
        } elseif ($action === 'route-remove') {
            $sourceId = filter_var($_POST['source_id'] ?? null, FILTER_VALIDATE_INT);
            $destinationId = filter_var($_POST['destination_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$sourceId || !$destinationId) {
                throw new InvalidArgumentException('Invalid route selection.');
            }
            $remove = $pdo->prepare(
                'DELETE FROM source_destination_routes WHERE source_id=? AND destination_id=?'
            );
            $remove->execute([(int)$sourceId, (int)$destinationId]);
            if (!$remove->rowCount()) {
                throw new InvalidArgumentException('The selected route no longer exists.');
            }
            log_event($pdo, 'info', 'Source-to-destination route removed', [
                'source_id' => (int)$sourceId,
                'destination_id' => (int)$destinationId,
            ]);
            $message = 'Route removed. Existing queue items were not changed.';
        } else {
            throw new InvalidArgumentException('Unknown action.');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $e instanceof InvalidArgumentException
            ? $e->getMessage()
            : 'Route could not be saved: '.$e->getMessage();
    }
}

$sources = $pdo->query(
    "SELECT id,name,source_type,source_url,enabled,monitoring_enabled
     FROM sources WHERE source_type IN ('facebook_page','whatsapp_channel')
     ORDER BY name,id"
)->fetchAll();
$destinations = $pdo->query(
    "SELECT id,name,channel_url,channel_jid,enabled,metadata_verified_at,permission_verified_at
     FROM destinations WHERE destination_type='whatsapp_channel'
     ORDER BY name,id"
)->fetchAll();
$routes = $pdo->query(
    "SELECT r.source_id,r.destination_id,r.enabled AS route_enabled,
           s.name AS source_name,s.source_type,s.external_id AS source_external_id,s.enabled AS source_enabled,s.monitoring_enabled,
            d.name AS destination_name,d.enabled AS destination_enabled,
            d.channel_jid AS destination_channel_jid,d.metadata_verified_at,d.permission_verified_at
     FROM source_destination_routes r
     JOIN sources s ON s.id=r.source_id
     JOIN destinations d ON d.id=r.destination_id
     WHERE s.source_type IN ('facebook_page','whatsapp_channel') AND d.destination_type='whatsapp_channel'
     ORDER BY s.name,d.name"
)->fetchAll();

$activeRouteCount = 0;
foreach ($routes as &$route) {
    if (!(int)$route['route_enabled']) {
        $route['state'] = 'Paused';
        $route['state_class'] = 'status-warn';
    } elseif (!(int)$route['source_enabled']) {
        $route['state'] = 'Source disabled';
        $route['state_class'] = 'status-warn';
    } elseif ($route['source_type'] === 'whatsapp_channel' && !(int)$route['monitoring_enabled']) {
        $route['state'] = 'Source not monitoring';
        $route['state_class'] = 'status-warn';
    } elseif (!(int)$route['destination_enabled']) {
        $route['state'] = 'Destination disabled';
        $route['state_class'] = 'status-warn';
    } elseif (empty($route['destination_channel_jid'])) {
        $route['state'] = 'Verify destination';
        $route['state_class'] = 'status-warn';
    } elseif ($route['source_type'] === 'whatsapp_channel'
        && empty($route['source_external_id'])) {
        $route['state'] = 'Verify channel identity';
        $route['state_class'] = 'status-warn';
    } elseif ($route['source_type'] === 'whatsapp_channel'
        && $route['destination_channel_jid'] === $route['source_external_id']) {
        $route['state'] = 'Same channel excluded';
        $route['state_class'] = 'status-warn';
    } elseif (empty($route['metadata_verified_at'])) {
        $route['state'] = 'Verify destination';
        $route['state_class'] = 'status-warn';
    } elseif (empty($route['permission_verified_at'])) {
        $route['state'] = 'Test permission';
        $route['state_class'] = 'status-warn';
    } else {
        $route['state'] = 'Ready';
        $route['state_class'] = 'status-good';
        $activeRouteCount++;
    }
}
unset($route);

require __DIR__.'/app/layout.php';
page_header('Connections');
?>
<div class="top">
  <div>
    <h1>Connections</h1>
    <p class="page-intro">Choose exactly where each source is allowed to publish. A source can connect to many destinations, and a destination can receive posts from many sources.</p>
  </div>
  <a class="btn" href="whatsapp.php">WhatsApp setup</a>
</div>
<?php if ($message): ?><p class="ok"><?=h($message)?></p><?php endif; ?>
<?php if ($error): ?><p class="bad"><?=h($error)?></p><?php endif; ?>
<div class="notice"><b>Routing safety:</b> Only enabled Facebook sources or monitored WhatsApp sources with a verified destination can publish. Changes apply to new posts; existing queue items are left unchanged. Global automatic reposting must also be enabled in WhatsApp setup.</div>

<div class="grid" style="margin-bottom:18px">
  <div class="metric-card"><div class="metric-label">Source channels</div><div class="metric"><?=count($sources)?></div></div>
  <div class="metric-card"><div class="metric-label">Destination channels</div><div class="metric"><?=count($destinations)?></div></div>
  <div class="metric-card"><div class="metric-label">Configured routes</div><div class="metric"><?=count($routes)?></div></div>
  <div class="metric-card"><div class="metric-label">Ready to publish</div><div class="metric"><?=h((string)$activeRouteCount)?></div></div>
</div>

<section class="panel">
  <div class="top">
    <div>
      <h2>Add routes</h2>
      <p class="muted">Pick one source, then select every destination that should receive its future posts.</p>
    </div>
  </div>
  <?php if (!$sources || !$destinations): ?>
    <div class="empty-state">Add at least one source and one destination in <a href="whatsapp.php">WhatsApp setup</a> before creating routes.</div>
  <?php else: ?>
    <form method="post">
      <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
      <input type="hidden" name="action" value="route-add">
      <div class="route-builder">
        <div>
          <label for="source_id">Source channel or Page</label>
          <select id="source_id" name="source_id" required>
            <option value="">Choose a source</option>
            <?php foreach ($sources as $source): ?>
              <option value="<?=h((string)$source['id'])?>"><?=h($source['name'])?> · <?= $source['source_type'] === 'facebook_page' ? 'Facebook Page' : 'WhatsApp Channel' ?><?=$source['source_type'] === 'whatsapp_channel' && !$source['monitoring_enabled'] ? ' · monitoring off' : ''?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label>Send posts to</label>
          <div class="destination-picker">
            <?php foreach ($destinations as $destination): ?>
              <label class="check-card">
                <input type="checkbox" name="destination_ids[]" value="<?=h((string)$destination['id'])?>">
                <span>
                  <strong><?=h($destination['name'])?></strong>
                  <small><?=$destination['permission_verified_at'] ? 'Publishing permission verified' : 'Permission test required before publishing'?></small>
                </span>
              </label>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
      <button class="btn primary" type="submit">Save selected routes</button>
    </form>
  <?php endif; ?>
</section>

<section class="panel">
  <div class="top">
    <div>
      <h2>Routing table</h2>
      <p class="muted">Each row is one source-to-destination connection. Pause a route without deleting it.</p>
    </div>
    <span class="pill"><?=count($routes)?> route<?=count($routes) === 1 ? '' : 's'?></span>
  </div>
  <table class="table">
    <thead><tr><th>Source</th><th>Destination</th><th>Readiness</th><th>Route</th><th>Actions</th></tr></thead>
    <tbody>
      <?php foreach ($routes as $route): ?>
        <tr>
          <td><?=h($route['source_name'])?></td>
          <td><?=h($route['destination_name'])?></td>
          <td><span class="status <?=$route['state_class']?>"><?=h($route['state'])?></span></td>
          <td><span class="pill"><?=$route['route_enabled'] ? 'On' : 'Off'?></span></td>
          <td>
            <div class="actions">
              <form method="post">
                <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
                <input type="hidden" name="action" value="route-toggle">
                <input type="hidden" name="source_id" value="<?=h((string)$route['source_id'])?>">
                <input type="hidden" name="destination_id" value="<?=h((string)$route['destination_id'])?>">
                <input type="hidden" name="enabled" value="<?=$route['route_enabled'] ? '0' : '1'?>">
                <button class="btn" type="submit"><?=$route['route_enabled'] ? 'Pause' : 'Enable'?></button>
              </form>
              <form method="post" onsubmit="return confirm('Remove this route? Existing queue items will remain unchanged.')">
                <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
                <input type="hidden" name="action" value="route-remove">
                <input type="hidden" name="source_id" value="<?=h((string)$route['source_id'])?>">
                <input type="hidden" name="destination_id" value="<?=h((string)$route['destination_id'])?>">
                <button class="btn danger" type="submit">Remove</button>
              </form>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$routes): ?><tr><td colspan="5"><div class="empty-state">No routes yet. Add a source-to-destination connection above.</div></td></tr><?php endif; ?>
    </tbody>
  </table>
</section>
<?php page_footer(); ?>
