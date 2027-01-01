<?php
require __DIR__.'/app/bootstrap.php';
require_login();
require __DIR__.'/app/whatsapp.php';
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');

$message = '';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'source-add') {
            $name = trim((string)($_POST['name'] ?? ''));
            $link = trim((string)($_POST['channel_url'] ?? ''));
            if ($name === '' || strlen($name) > 190 || strlen($link) > 1000) throw new InvalidArgumentException('Enter a channel name and a valid-length channel link or identifier.');
            $s = $pdo->prepare("INSERT INTO sources(source_type,name,external_id,source_url,enabled,monitoring_enabled,channel_status,exclude_link_posts,filter_keywords) VALUES('whatsapp_channel',?,NULL,?,1,0,'unverified',1,?)");
            $s->execute([$name, $link, implode("\n", whatsapp_default_filter_keywords())]);
            log_event($pdo, 'info', 'WhatsApp Channel source added', ['source_id' => (int)$pdo->lastInsertId()]);
            $message = 'Source saved. Check its metadata, enable monitoring, then add its destination routes in Connections.';
        } elseif ($action === 'source-test') {
            $result = whatsapp_connector_request(['action' => 'source-test', 'sourceId' => (int)($_POST['source_id'] ?? 0)]);
            $message = 'Channel metadata verified: '.(string)($result['name'] ?? $result['id'] ?? 'channel').'. Access to new updates still requires a live test.';
        } elseif ($action === 'source-filters-save') {
            $id = (int)($_POST['source_id'] ?? 0);
            $excludeLinks = isset($_POST['exclude_link_posts']) ? 1 : 0;
            $keywords = whatsapp_normalize_filter_keywords((string)($_POST['filter_keywords'] ?? ''));
            $sourceQuery = $pdo->prepare("SELECT name FROM sources WHERE id=? AND source_type='whatsapp_channel'");
            $sourceQuery->execute([$id]);
            $sourceName = $sourceQuery->fetchColumn();
            if ($sourceName === false) throw new InvalidArgumentException('WhatsApp source was not found.');
            $save = $pdo->prepare("UPDATE sources SET exclude_link_posts=?,filter_keywords=? WHERE id=? AND source_type='whatsapp_channel'");
            $save->execute([$excludeLinks, implode("\n", $keywords), $id]);
            log_event($pdo, 'info', 'WhatsApp source filters updated', ['source_id' => $id]);
            $message = 'Post filters saved for "'.$sourceName.'". They apply to newly received posts only; existing queue items are unchanged.';
        } elseif ($action === 'source-monitor') {
            $id = (int)($_POST['source_id'] ?? 0);
            $enabled = (int)($_POST['enabled'] ?? 0) === 1 ? 1 : 0;
            if ($enabled && empty($_POST['follow_approved'])) throw new InvalidArgumentException('Confirm that the linked account may follow this Channel to monitor it.');
            $s = $pdo->prepare("UPDATE sources SET monitoring_enabled=? WHERE id=? AND source_type='whatsapp_channel'");
            $s->execute([$enabled, $id]);
            if ($enabled) {
                $result = whatsapp_connector_request(['action' => 'sync', 'sourceId' => $id]);
                $message = !empty($result['synced']) ? 'Monitoring enabled. Existing history was not imported; the source baseline is being established.' : 'Monitoring enabled, but the connector is not connected yet.';
            } else {
                $message = 'Monitoring disabled.';
            }
        } elseif ($action === 'source-remove') {
            $removed = whatsapp_remove_channel_source($pdo, (int)($_POST['source_id'] ?? 0));
            $message = 'Source "'.$removed['name'].'" removed. Its saved posts remain in History, its routes were deleted, and '.$removed['skipped'].' unpublished queue item(s) were skipped.';
        } elseif ($action === 'destination-add') {
            $name = trim((string)($_POST['name'] ?? ''));
            $link = trim((string)($_POST['channel_url'] ?? ''));
            if ($name === '' || strlen($name) > 190 || $link === '' || strlen($link) > 1000) throw new InvalidArgumentException('Enter a destination name and channel link or identifier.');
            $s = $pdo->prepare("INSERT INTO destinations(destination_type,name,channel_url,enabled) VALUES('whatsapp_channel',?,?,1)");
            $s->execute([$name, $link]);
            log_event($pdo, 'info', 'WhatsApp Channel destination added', ['destination_id' => (int)$pdo->lastInsertId()]);
            $message = 'Destination saved. Verify its metadata, send an administrator-approved test post, then link it to sources in Connections.';
        } elseif ($action === 'destination-test') {
            $result = whatsapp_connector_request(['action' => 'verify-destination', 'destinationId' => (int)($_POST['destination_id'] ?? 0)]);
            $message = 'Destination metadata verified: '.(string)($result['name'] ?? $result['id'] ?? 'channel').'. '.(string)($result['note'] ?? '');
        } elseif ($action === 'destination-enable') {
            $enabled = (int)($_POST['enabled'] ?? 0) === 1 ? 1 : 0;
            $pdo->prepare('UPDATE destinations SET enabled=? WHERE id=?')->execute([$enabled, (int)($_POST['destination_id'] ?? 0)]);
            $message = $enabled ? 'Destination enabled.' : 'Destination disabled.';
        } elseif ($action === 'test-publish') {
            if (empty($_POST['approved'])) throw new InvalidArgumentException('Confirm that you approve sending a real test post to this Channel.');
            $destinationId = (int)($_POST['destination_id'] ?? 0);
            $destinationQuery = $pdo->prepare("SELECT enabled,metadata_verified_at FROM destinations WHERE id=? AND destination_type='whatsapp_channel'");
            $destinationQuery->execute([$destinationId]);
            $testDestination = $destinationQuery->fetch();
            if (!$testDestination) throw new InvalidArgumentException('WhatsApp destination was not found.');
            if (!(int)$testDestination['enabled']) throw new InvalidArgumentException('Enable the destination before sending a test post.');
            if (empty($testDestination['metadata_verified_at'])) throw new InvalidArgumentException('Check destination metadata before sending a test post.');
            $result = whatsapp_connector_request([
                'action' => 'test-publish',
                'destinationId' => $destinationId,
                'text' => trim((string)($_POST['test_text'] ?? '')),
            ]);
            $message = 'WhatsApp acknowledged the test post (server ID '.(string)$result['serverId'].'). Publishing permission is now verified.';
        } elseif ($action === 'connection') {
            $result = whatsapp_connector_request(['action' => (($_POST['operation'] ?? '') === 'disconnect') ? 'disconnect' : 'connect']);
            $message = (($result['status'] ?? '') === 'waiting_qr') ? 'QR code is ready. Scan it using the dedicated WhatsApp account.' : 'Connector action completed. Current status: '.(string)($result['status'] ?? 'unknown').'.';
        } elseif ($action === 'media-reader') {
            $disconnect = (($_POST['operation'] ?? '') === 'disconnect');
            $result = whatsapp_connector_request(['action' => $disconnect ? 'media-reader-disconnect' : 'media-reader-connect']);
            $status = (string)($result['status'] ?? 'unknown');
            $message = $disconnect
                ? 'Image reader disconnected. Its linked-device session was retained.'
                : ($status === 'waiting_qr'
                    ? 'Image-reader QR code is ready. Scan it from Linked devices on the source account.'
                    : 'Image-reader action completed. Current status: '.$status.'.');
        } elseif ($action === 'sync') {
            $result = whatsapp_connector_request(['action' => 'sync']);
            $message = !empty($result['synced']) ? 'Manual sync completed; imported '.(int)($result['imported'] ?? 0).' new posts.' : 'Manual sync skipped; connect WhatsApp first.';
        } elseif ($action === 'automation') {
            $enable = (int)($_POST['enabled'] ?? 0) === 1;
            if ($enable) {
                if (empty($_POST['rights_confirmed'])) throw new InvalidArgumentException('Confirm that you own or have permission to reproduce the source content.');
                $verified = (int)$pdo->query("SELECT COUNT(*) FROM destinations WHERE enabled=1 AND metadata_verified_at IS NOT NULL AND permission_verified_at IS NOT NULL")->fetchColumn();
                if ($verified < 1) throw new InvalidArgumentException('Verify a destination and complete an acknowledged test post before enabling automatic reposting.');
                $pdo->prepare("INSERT INTO settings(setting_key,setting_value) VALUES('auto_repost_rights_confirmed','1') ON DUPLICATE KEY UPDATE setting_value='1'")->execute();
                $value = '1';
            } else {
                $value = '0';
            }
            $pdo->prepare("INSERT INTO settings(setting_key,setting_value) VALUES('auto_repost_enabled',?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)")->execute([$value]);
            $message = $enable ? 'Automatic reposting enabled.' : 'Automatic reposting disabled.';
        } elseif ($action === 'automation-settings') {
            $values = [
                'connector_poll_seconds' => (string)max(5, min(300, (int)($_POST['connector_poll_seconds'] ?? 20))),
                'connector_retry_limit' => (string)max(1, min(10, (int)($_POST['connector_retry_limit'] ?? 3))),
                'connector_retry_base_seconds' => (string)max(10, min(3600, (int)($_POST['connector_retry_base_seconds'] ?? 60))),
                'media_max_bytes' => (string)(max(1, min(24, (int)($_POST['media_max_mb'] ?? 16))) * 1048576),
            ];
            $save = $pdo->prepare('INSERT INTO settings(setting_key,setting_value) VALUES(?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
            foreach ($values as $key => $value) $save->execute([$key, $value]);
            $message = 'Automation settings saved. The running connector applies polling/media changes on its next cycle.';
        } elseif ($action === 'queue-retry') {
            if (empty($_POST['retry_confirmed'])) throw new InvalidArgumentException('Confirm that you checked the destination for an earlier post before retrying.');
            $id = (int)($_POST['queue_id'] ?? 0);
            $pdo->beginTransaction();
            $q = $pdo->prepare("UPDATE publishing_queue SET status='queued',next_attempt_at=NULL,lock_token=NULL,locked_until=NULL,last_error=NULL WHERE id=? AND status='failed'");
            $q->execute([$id]);
            if ($q->rowCount()) {
                $postQuery = $pdo->prepare('SELECT post_id FROM publishing_queue WHERE id=?');
                $postQuery->execute([$id]);
                $postId = (int)$postQuery->fetchColumn();
                if ($postId) whatsapp_update_post_delivery_status($pdo, $postId);
            }
            $pdo->commit();
            $message = 'Retry queued if the item was failed. Check the destination first to avoid duplicate posts.';
        } elseif ($action === 'queue-skip') {
            $id = (int)($_POST['queue_id'] ?? 0);
            $q = $pdo->prepare("UPDATE publishing_queue SET status='skipped',lock_token=NULL,locked_until=NULL WHERE id=? AND status IN ('queued','failed')");
            $q->execute([$id]);
            if ($q->rowCount()) {
                $postQuery = $pdo->prepare('SELECT post_id FROM publishing_queue WHERE id=?');
                $postQuery->execute([$id]);
                $postId = (int)$postQuery->fetchColumn();
                if ($postId) whatsapp_update_post_delivery_status($pdo, $postId);
            }
            $message = 'Queue item skipped.';
        } else {
            throw new InvalidArgumentException('Unknown action.');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e instanceof InvalidArgumentException ? $e->getMessage() : 'Action could not be completed: '.$e->getMessage();
    }
}

$sources = $pdo->query("SELECT id,name,external_id,source_url,enabled,monitoring_enabled,channel_status,last_checked_at,exclude_link_posts,filter_keywords FROM sources WHERE source_type='whatsapp_channel' ORDER BY id DESC")->fetchAll();
$destinations = $pdo->query("SELECT id,name,channel_url,channel_jid,enabled,metadata_verified_at,permission_verified_at FROM destinations WHERE destination_type='whatsapp_channel' ORDER BY id DESC")->fetchAll();
$queue = $pdo->query("SELECT q.id,q.status,q.attempt_count,q.last_error,q.created_at,p.content_text,p.content_type,d.name AS destination_name FROM publishing_queue q JOIN posts p ON p.id=q.post_id JOIN destinations d ON d.id=q.destination_id ORDER BY q.id DESC LIMIT 30")->fetchAll();
$logs = $pdo->query('SELECT event_type,status,message,created_at FROM whatsapp_sync_logs ORDER BY id DESC LIMIT 20')->fetchAll();
$autoRepost = whatsapp_setting($pdo, 'auto_repost_enabled', '0') === '1';
$pollSeconds = whatsapp_setting($pdo, 'connector_poll_seconds', '20');
$retryLimit = whatsapp_setting($pdo, 'connector_retry_limit', '3');
$retryBase = whatsapp_setting($pdo, 'connector_retry_base_seconds', '60');
$mediaLimitMb = (string)max(1, (int)ceil((int)whatsapp_setting($pdo, 'media_max_bytes', '16777216') / 1048576));
$connection = $pdo->query('SELECT status,account_name,account_jid,last_sync_at,last_publish_at FROM whatsapp_connection WHERE id=1')->fetch() ?: [];
$connectorStatus = null;
try {
    $connectorStatus = whatsapp_connector_request(['action' => 'status']);
    $connection['status'] = $connectorStatus['status'] ?? ($connection['status'] ?? 'disconnected');
} catch (Throwable $e) {
    $connectorError = $e->getMessage();
}
$mediaReaderStatus = $connectorStatus['mediaReader'] ?? [];
$monitoringCount = count(array_filter($sources, static fn(array $source): bool =>
    (int)$source['enabled'] === 1 && (int)$source['monitoring_enabled'] === 1
));
$verifiedDestinationCount = count(array_filter($destinations, static fn(array $destination): bool =>
    (int)$destination['enabled'] === 1
    && !empty($destination['metadata_verified_at'])
    && !empty($destination['permission_verified_at'])
    && !empty($destination['channel_jid'])
));
$connectionStatus = (string)($connection['status'] ?? 'disconnected');
$connectionHasSession = $connectionStatus !== 'disconnected';
$connectionClass = $connectionStatus === 'connected' ? 'is-connected' : (in_array($connectionStatus, ['waiting_qr', 'connecting'], true) ? 'is-warning' : '');

require __DIR__.'/app/layout.php';
page_header('WhatsApp Integration');
?>
<section class="hero">
  <div class="hero-copy">
    <div class="eyebrow">WhatsApp · primary channel</div>
    <h1>WhatsApp workspace</h1>
    <p class="page-intro">Pair once, choose what to monitor, verify where you can publish, then manage delivery from here.</p>
  </div>
  <div class="hero-actions">
    <span class="hero-status <?=$connectionClass?>"><span class="topbar-dot"></span><?=h(str_replace('_', ' ', $connectionStatus))?></span>
    <a class="btn primary" href="#account"><?=$connectionStatus === 'connected' ? 'Connection details' : 'Connect WhatsApp'?></a>
  </div>
</section>
<nav class="section-nav" aria-label="WhatsApp workspace sections">
  <a href="#account">Account</a>
  <a href="#sources">Sources &amp; destinations</a>
  <a href="#automation">Automation</a>
  <a href="#queue">Publishing queue</a>
  <a href="#logs">Activity logs</a>
</nav>
<div class="notice compact"><b>Important:</b> This uses an unofficial WhatsApp Web connector. It may stop working or risk account restrictions. Use a dedicated test account, monitor only channels you are authorized to access, and publish content only with permission.</div>
<?php if($message):?><p class="ok"><?=h($message)?></p><?php endif;?>
<?php if($error):?><p class="bad"><?=h($error)?></p><?php endif;?>
<div class="panel whatsapp-panel" id="account">
  <div class="panel-heading"><div><h2>1. Link your WhatsApp account</h2><p class="panel-subtitle">Pair the account that will monitor sources and publish approved posts.</p>
  <p><span class="pill <?=h($connectionStatus)?>"><?=h(str_replace('_', ' ', $connectionStatus))?></span> <?=h($connection['account_name']??'No account connected')?> <?=!empty($connection['account_jid'])?'· '.h($connection['account_jid']):''?></p></div>
  <form method="post"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="connection"><input type="hidden" name="operation" value="<?=$connectionHasSession?'disconnect':'connect'?>"><button class="btn <?=$connectionHasSession?'':'primary'?>"><?= $connectionHasSession?'Disconnect and remove session':'Connect / show QR' ?></button></form></div>
  <?php if(!empty($connectorStatus['qrDataUrl']) && ($connection['status']??'')==='waiting_qr' && preg_match('~^data:image/png;base64,[a-zA-Z0-9+/=]+$~',$connectorStatus['qrDataUrl'])):?>
    <p>On your dedicated account, open <b>WhatsApp → Linked devices → Link a device</b>, then scan this code.</p><img class="connector-qr" alt="WhatsApp pairing QR code" width="280" height="280" src="<?=h($connectorStatus['qrDataUrl'])?>">
    <p class="muted">If this QR has expired, disconnect and remove the session above, then connect again to request a fresh code.</p>
  <?php elseif(isset($connectorError)):?><p class="bad">Connector unavailable: <?=h($connectorError)?></p>
  <?php elseif(($connection['status']??'')==='connected'):?><p class="ok">Connected. Pairing never publishes automatically.</p><?php endif;?>
  <div class="status-strip">
    <div class="status-item"><span>Source monitoring</span><strong><?=h((string)$monitoringCount)?> active</strong></div>
    <div class="status-item"><span>Verified destinations</span><strong><?=h((string)$verifiedDestinationCount)?></strong></div>
    <div class="status-item"><span>Last confirmed publish</span><strong><?=h($connection['last_publish_at']??'Never')?></strong></div>
  </div>
  <p class="muted">Last source sync: <?=h($connection['last_sync_at']??'Never')?></p>
  <form method="post" class="actions"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="sync"><button class="btn">Sync monitored sources now</button></form>
</div>

<div id="channels" class="grid channel-forms">
  <div class="panel whatsapp-panel"><h2>Add a source Channel</h2><p class="panel-subtitle">A source is a Channel you want the linked account to monitor for new posts.</p><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="source-add"><label for="source-name">Display name</label><input id="source-name" name="name" maxlength="190" required placeholder="e.g. News and updates"><label for="source-link">Channel link or identifier</label><input id="source-link" name="channel_url" placeholder="https://whatsapp.com/channel/… or …@newsletter" maxlength="1000" required><button class="btn primary">Add source</button></form></div>
  <div class="panel whatsapp-panel"><h2>Add a destination Channel</h2><p class="panel-subtitle">A destination is a Channel where approved content may be published.</p><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="destination-add"><label for="destination-name">Display name</label><input id="destination-name" name="name" maxlength="190" required placeholder="e.g. Community announcements"><label for="destination-link">Channel link or identifier</label><input id="destination-link" name="channel_url" placeholder="https://whatsapp.com/channel/… or …@newsletter" maxlength="1000" required><button class="btn primary">Add destination</button></form></div>
</div>

<details class="panel disclosure">
  <summary>Advanced · experimental full-resolution image reader <span class="pill"><?=h($mediaReaderStatus['status']??'disconnected')?></span></summary>
  <div class="disclosure-content">
  <div class="top"><div><h2>Image reader</h2><p>Status: <span class="pill"><?=h($mediaReaderStatus['status']??'disconnected')?></span></p>
  <p class="muted">Uses the source account's additional linked device only to retrieve original Channel images. Baileys remains the publisher; no forwarding or extra Channel posts are used.</p></div>
  <form method="post"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="media-reader"><input type="hidden" name="operation" value="<?=($mediaReaderStatus['status']??'')==='ready'?'disconnect':'connect'?>"><button class="btn primary"><?=($mediaReaderStatus['status']??'')==='ready'?'Disconnect reader (keep linked session)':'Connect / show reader QR'?></button></form></div>
  <?php if(!empty($mediaReaderStatus['retryScheduled'])):?><p class="notice">The image reader is retrying automatically. Its saved linked-device session is retained; if a new QR appears, scan it from the source account.</p><?php endif;?>
  <?php if(!empty($mediaReaderStatus['qrDataUrl']) && ($mediaReaderStatus['status']??'')==='waiting_qr' && preg_match('~^data:image/png;base64,[a-zA-Z0-9+/=]+$~',$mediaReaderStatus['qrDataUrl'])):?>
    <p>On the source account's phone, open <b>Linked devices → Link a device</b> and scan this QR. This adds a linked device; it does not replace the publishing connection.</p><img class="connector-qr" alt="WhatsApp Web media-reader pairing QR code" width="280" height="280" src="<?=h($mediaReaderStatus['qrDataUrl'])?>">
  <?php elseif(!empty($mediaReaderStatus['error'])):?><p class="bad"><?=h($mediaReaderStatus['error'])?></p>
  <?php elseif(($mediaReaderStatus['status']??'')==='ready'):?><p class="ok">Reader connected. New eligible source images will try full-resolution retrieval before the preview fallback.</p><?php endif;?>
  </div>
</details>

<div class="panel whatsapp-panel" id="sources"><div class="panel-heading"><div><h2>Source Channels</h2><p class="panel-subtitle">Check access, opt in to monitoring, and tune filters for each source.</p></div><span class="pill"><?=count($sources)?> source<?=count($sources)===1?'':'s'?></span></div><p class="muted">Duplicate protection checks text separately for each destination over the previous 24 hours. It can catch close text matches, but not every paraphrase or translation.</p><table class="table"><tr><th>Channel</th><th>Status</th><th>Monitoring</th><th>Last sync</th><th>Actions</th></tr>
<?php foreach($sources as $source):?><tr><td><?=h($source['name'])?><br><small><?=h($source['external_id']??$source['source_url']??'')?></small></td><td><?=h($source['channel_status'])?></td><td><?=$source['monitoring_enabled']?'On':'Off'?></td><td><?=h($source['last_checked_at']??'Never')?></td><td><div class="actions">
<form method="post"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="source-test"><input type="hidden" name="source_id" value="<?=h((string)$source['id'])?>"><button class="btn">Check access</button></form>
<form method="post"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="source-monitor"><input type="hidden" name="source_id" value="<?=h((string)$source['id'])?>"><input type="hidden" name="enabled" value="<?=$source['monitoring_enabled']?0:1?>"><?php if(!$source['monitoring_enabled']):?><label><input type="checkbox" name="follow_approved" value="1" required style="width:auto"> Allow the linked account to follow this Channel</label><?php endif;?><button class="btn"><?=$source['monitoring_enabled']?'Stop monitoring':'Enable monitoring'?></button></form>
<form method="post" onsubmit="return confirm('Delete this source channel and its routes? Saved posts stay in History, and unpublished deliveries will be skipped.')"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="source-remove"><input type="hidden" name="source_id" value="<?=h((string)$source['id'])?>"><button class="btn">Delete source</button></form>
</div></td></tr><tr><td colspan="5"><details><summary>Post filters for <?=h($source['name'])?></summary><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="source-filters-save"><input type="hidden" name="source_id" value="<?=h((string)$source['id'])?>"><label><input type="checkbox" name="exclude_link_posts" value="1" <?=$source['exclude_link_posts']?'checked':''?> style="width:auto"> Skip posts containing a URL</label><label>Skip if text contains any of these (one per line)</label><textarea name="filter_keywords" rows="6" maxlength="2000"><?=h($source['filter_keywords']??implode("\n", whatsapp_default_filter_keywords()))?></textarea><small>These rules are only for this channel. Matching posts are saved as skipped and never queued. Existing queue items are unchanged.</small><button class="btn">Save filters</button></form></details></td></tr><?php endforeach;?>
<?php if(!$sources):?><tr><td colspan="5" class="muted">No WhatsApp Channel sources configured.</td></tr><?php endif;?></table></div>

<div class="panel whatsapp-panel" id="destinations"><div class="panel-heading"><div><h2>Destination Channels</h2><p class="panel-subtitle">Verify the Channel and send an approved test post before using it in a route.</p></div><span class="pill"><?=count($destinations)?> destination<?=count($destinations)===1?'':'s'?></span></div><table class="table"><tr><th>Channel</th><th>Metadata</th><th>Publishing permission</th><th>Active</th><th>Actions</th></tr>
<?php foreach($destinations as $destination):?><tr><td><?=h($destination['name'])?><br><small><?=h($destination['channel_jid']??$destination['channel_url']??'')?></small></td><td><?=!empty($destination['metadata_verified_at'])?'Verified':'Not checked'?></td><td><?=!empty($destination['permission_verified_at'])?'Verified by acknowledged test post':'Not verified'?></td><td><?=$destination['enabled']?'On':'Off'?></td><td><div class="actions">
<form method="post"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="destination-test"><input type="hidden" name="destination_id" value="<?=h((string)$destination['id'])?>"><button class="btn">Check metadata</button></form>
<form method="post"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="destination-enable"><input type="hidden" name="destination_id" value="<?=h((string)$destination['id'])?>"><input type="hidden" name="enabled" value="<?=$destination['enabled']?0:1?>"><button class="btn"><?=$destination['enabled']?'Disable':'Enable'?></button></form>
</div>
<?php if(empty($destination['metadata_verified_at'])):?><p class="muted">Check metadata before sending the administrator-approved test post.</p><?php endif;?>
<form method="post" onsubmit="return confirm('This sends a real post to your WhatsApp Channel. Continue only if this test post is approved.')"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="test-publish"><input type="hidden" name="destination_id" value="<?=h((string)$destination['id'])?>"><label>Administrator-approved test post</label><input name="test_text" maxlength="500" required placeholder="ChannelBridge publishing permission test"><label><input type="checkbox" name="approved" value="1" required style="width:auto"> I approve publishing this real test post</label><button class="btn" <?=empty($destination['metadata_verified_at'])?'disabled':''?>>Send test post</button></form>
</td></tr><?php endforeach;?>
<?php if(!$destinations):?><tr><td colspan="5" class="muted">No WhatsApp Channel destinations configured.</td></tr><?php endif;?></table></div>

<div class="panel whatsapp-panel" id="automation"><h2>Automatic reposting</h2><p>Automatic publishing is <b><?=$autoRepost?'ON':'OFF'?></b>. It starts OFF and can only be enabled after at least one destination passes an acknowledged test post.</p>
<form method="post" onsubmit="return <?= $autoRepost ? 'true' : "confirm('Enable automatic publishing of new source posts to the verified destination?')" ?>"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="automation"><input type="hidden" name="enabled" value="<?=$autoRepost?0:1?>">
<?php if(!$autoRepost):?><label><input type="checkbox" name="rights_confirmed" value="1" required style="width:auto"> I own this content or have permission to reproduce and publish it.</label><?php endif;?>
<button class="btn <?= $autoRepost?'':'primary'?>"><?=$autoRepost?'Turn automatic reposting OFF':'Turn automatic reposting ON'?></button></form>
<p class="muted">Only newly received eligible posts are automatically routed. Review each route and your content permissions before enabling.</p></div>

<details class="panel disclosure"><summary>Advanced automation settings · polling, retries, media</summary><div class="disclosure-content"><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="automation-settings">
<label>Source sync / queue polling interval (seconds)</label><input type="number" name="connector_poll_seconds" min="5" max="300" value="<?=h($pollSeconds)?>">
<label>Retry limit (server-confirmed transient rejections only)</label><input type="number" name="connector_retry_limit" min="1" max="10" value="<?=h($retryLimit)?>">
<label>Initial retry delay (seconds; exponential backoff capped at 1 hour)</label><input type="number" name="connector_retry_base_seconds" min="10" max="3600" value="<?=h($retryBase)?>">
<label>Maximum downloaded media size (MB)</label><input type="number" name="media_max_mb" min="1" max="24" value="<?=h($mediaLimitMb)?>">
<button class="btn primary">Save automation settings</button></form></div></details>

<div class="panel whatsapp-panel" id="queue"><div class="panel-heading"><div><h2>Publishing queue</h2><p class="panel-subtitle">Review pending deliveries and safely recover failed items.</p></div><span class="pill"><?=count($queue)?> recent</span></div><table class="table"><tr><th>Post</th><th>Destination</th><th>Status</th><th>Attempts</th><th>Error</th><th>Actions</th></tr>
<?php foreach($queue as $item):?><tr><td><?=h(mb_strimwidth($item['content_text']??'['.$item['content_type'].']',0,80,'…'))?></td><td><?=h($item['destination_name'])?></td><td><?=h($item['status'])?></td><td><?=h((string)$item['attempt_count'])?></td><td><?=h($item['last_error']??'')?></td><td><?php if(in_array($item['status'],['failed','queued'],true)):?><div class="actions">
<?php if($item['status']==='failed'):?><form method="post" onsubmit="return confirm('Retry can create a duplicate if WhatsApp accepted the earlier post but its acknowledgement was lost. Have you checked the destination?')"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="queue-retry"><input type="hidden" name="queue_id" value="<?=h((string)$item['id'])?>"><input type="hidden" name="retry_confirmed" value="1"><button class="btn">Retry</button></form><?php endif;?>
<form method="post"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="queue-skip"><input type="hidden" name="queue_id" value="<?=h((string)$item['id'])?>"><button class="btn">Skip</button></form>
</div><?php endif;?></td></tr><?php endforeach;?>
<?php if(!$queue):?><tr><td colspan="6" class="muted">No publishing queue items.</td></tr><?php endif;?></table></div>

<details class="panel disclosure" id="logs"><summary>Advanced · recent connector activity logs</summary><div class="disclosure-content"><table class="table"><tr><th>Time</th><th>Type</th><th>Level</th><th>Message</th></tr><?php foreach($logs as $log):?><tr><td><?=h($log['created_at'])?></td><td><?=h($log['event_type'])?></td><td><?=h($log['status'])?></td><td><?=h($log['message'])?></td></tr><?php endforeach;?><?php if(!$logs):?><tr><td colspan="4" class="muted">No connector events yet.</td></tr><?php endif;?></table></div></details>
<?php if(in_array(($connection['status']??''),['waiting_qr','connecting'],true)||in_array(($mediaReaderStatus['status']??''),['waiting_qr','connecting'],true)||!empty($mediaReaderStatus['retryScheduled'])):?><script>setTimeout(function(){location.replace(window.location.pathname)},8000);</script><?php endif;?>
<?php page_footer();?>
