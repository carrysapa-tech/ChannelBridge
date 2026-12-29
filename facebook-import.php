<?php
require __DIR__.'/app/bootstrap.php';
require_login();
require __DIR__.'/app/whatsapp.php';
require __DIR__.'/app/facebook.php';

$message = '';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        if (($_POST['rights_confirmed'] ?? null) !== '1') {
            throw new InvalidArgumentException('Confirm that the Page owner licensed you to reproduce this post and its media on your WhatsApp Channel.');
        }
        $sourceId = filter_var($_POST['source_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$sourceId) throw new InvalidArgumentException('Choose the Facebook Page this post came from.');
        if (!isset($_POST['post_url'], $_POST['caption']) || !is_string($_POST['post_url']) || !is_string($_POST['caption'])) {
            throw new InvalidArgumentException('Provide the original post link and text as plain form values.');
        }

        $mediaBytes = null;
        $upload = $_FILES['media'] ?? null;
        if (is_array($upload)) {
            if (!isset($upload['error']) || !is_scalar($upload['error'])) {
                throw new InvalidArgumentException('The media upload data is invalid.');
            }
            $uploadError = (int)$upload['error'];
            if ($uploadError !== UPLOAD_ERR_NO_FILE) {
                if ($uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE) {
                    throw new InvalidArgumentException('The upload exceeds the server limit. Reduce the file size and try again.');
                }
                if ($uploadError !== UPLOAD_ERR_OK) throw new RuntimeException('The media upload did not complete (PHP upload error '.$uploadError.').');
                $temporaryPath = (string)($upload['tmp_name'] ?? '');
                if ($temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
                    throw new InvalidArgumentException('The media upload could not be verified.');
                }
                $size = filesize($temporaryPath);
                $limit = max(1024, min(25165824, (int)whatsapp_setting($pdo, 'media_max_bytes', '16777216')));
                if ($size === false || $size < 1 || $size > $limit) {
                    throw new InvalidArgumentException('The file is empty or exceeds the configured media size limit.');
                }
                $mediaBytes = file_get_contents($temporaryPath);
                if ($mediaBytes === false || strlen($mediaBytes) !== $size) {
                    throw new RuntimeException('The uploaded media could not be read completely.');
                }
            }
        }

        $result = facebook_import_manual_post(
            $pdo,
            (int)$sourceId,
            $_POST['post_url'],
            $_POST['caption'],
            $mediaBytes
        );
        $message = 'Post imported and queued for '.$result['destinationCount'].' verified WhatsApp destination(s).';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Facebook post could not be imported: '.$e->getMessage();
    }
}

$sources = $pdo->query(
    "SELECT id,name,source_url
     FROM sources WHERE source_type='facebook_page' AND enabled=1
     ORDER BY name,id"
)->fetchAll();
$maxMediaMb = (string)max(1, (int)ceil((int)whatsapp_setting($pdo, 'media_max_bytes', '16777216') / 1048576));
$routeCounts = $pdo->query(
    "SELECT r.source_id,COUNT(*) AS destination_count
     FROM source_destination_routes r
     JOIN destinations d ON d.id=r.destination_id
     WHERE r.enabled=1 AND d.destination_type='whatsapp_channel' AND d.enabled=1
       AND d.channel_jid IS NOT NULL
       AND d.metadata_verified_at IS NOT NULL AND d.permission_verified_at IS NOT NULL
     GROUP BY r.source_id"
)->fetchAll(PDO::FETCH_KEY_PAIR);

require __DIR__.'/app/layout.php';
page_header('Facebook import');
?>
<div class="top">
  <div>
    <h1>Import a licensed Facebook post</h1>
    <p class="page-intro">Manually add a post you are authorized to reuse, then deliver it through your existing WhatsApp publishing queue.</p>
  </div>
  <a class="btn" href="connections.php">Manage routes</a>
</div>
<div class="notice"><b>No Facebook scraping:</b> Facebook does not provide an approved, dependable way for this app to fetch third-party Page post content without the required API access. Paste the original text and upload the original image/video yourself. The link is stored as attribution; ChannelBridge does not open it or log in to Facebook.</div>
<?php if ($message): ?><p class="ok"><?=h($message)?></p><?php endif; ?>
<?php if ($error): ?><p class="bad"><?=h($error)?></p><?php endif; ?>

<section class="panel">
  <h2>Post details</h2>
  <?php if (!$sources): ?>
    <div class="empty-state">First add a Facebook Page in <a href="sources.php">Sources</a>, then connect it to a verified WhatsApp destination in <a href="connections.php">Connections</a>.</div>
  <?php else: ?>
    <form method="post" enctype="multipart/form-data">
      <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
      <label for="source_id">Facebook Page</label>
      <select id="source_id" name="source_id" required>
        <option value="">Choose a Page</option>
        <?php foreach ($sources as $source): ?>
          <option value="<?=h((string)$source['id'])?>">
            <?=h($source['name'])?> · <?=h((string)($routeCounts[$source['id']] ?? '0'))?> ready destination(s)
          </option>
        <?php endforeach; ?>
      </select>
      <p class="muted">Each imported post is sent to every enabled, verified destination route for the selected Page. Set routes in Connections before importing.</p>

      <label for="post_url">Original Facebook post link</label>
      <input id="post_url" name="post_url" type="url" inputmode="url" maxlength="2048" placeholder="https://www.facebook.com/..." required>

      <label for="caption">Original post text / caption</label>
      <textarea id="caption" name="caption" rows="7" maxlength="450000" placeholder="Paste the post text exactly as it appears. The Facebook Page name and original post link will be appended as attribution."></textarea>

      <label for="media">Original image or video (optional)</label>
      <input id="media" name="media" type="file" accept="image/jpeg,image/png,image/webp,image/gif,video/mp4,video/quicktime,video/3gpp">
      <p class="muted">One file per post. Accepted formats: JPEG, PNG, WebP, GIF, MP4, MOV, 3GP. Maximum <?=h($maxMediaMb)?> MB, subject to your PHP upload limits. The uploaded file is checked by its actual MIME type.</p>

      <label class="check-card">
        <input type="checkbox" name="rights_confirmed" value="1" required>
        <span><strong>I have explicit permission to reproduce this post and its uploaded media on my WhatsApp destination.</strong><small>Public visibility alone is not permission.</small></span>
      </label>
      <p style="margin-top:16px"><button class="btn primary" type="submit">Import and queue post</button></p>
    </form>
  <?php endif; ?>
</section>

<section class="panel">
  <h2>What this import does</h2>
  <ul>
    <li>Keeps the caption text and uploaded media as provided.</li>
    <li>Appends the Facebook Page name and original post link to the WhatsApp caption for attribution.</li>
    <li>Uses the Page’s enabled, verified routes. It does not publish to unconfigured destinations.</li>
    <li>Rejects duplicate post links and unsafe or oversized media.</li>
    <li>Does not retrieve the post from Facebook automatically. Graph API access for third-party Page data still requires Meta approval and an allowed use case.</li>
  </ul>
</section>
<?php page_footer(); ?>
