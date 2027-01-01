<?php
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';
require_login();

function load_ai_keys(PDO $pdo): array {
    $stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'ai_gemini_keys' LIMIT 1");
    $stmt->execute();
    $raw = (string)($stmt->fetchColumn() ?: '');
    return array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $raw) ?: [])));
}

function save_ai_keys(PDO $pdo, array $keys): void {
    $stmt = $pdo->prepare(
        'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
    );
    $stmt->execute(['ai_gemini_keys', implode("\n", array_values(array_unique($keys)))]);
}

function mask_api_key(string $key): string {
    $len = strlen($key);
    if ($len <= 10) return str_repeat('•', $len);
    return substr($key, 0, 6) . str_repeat('•', max(4, $len - 10)) . substr($key, -4);
}

$flash = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? 'save_toggles');
    $keys = load_ai_keys($pdo);

    if ($action === 'save_toggles') {
        $fbEnabled = !empty($_POST['ai_dedupe_fb_enabled']) ? '1' : '0';
        $waEnabled = !empty($_POST['ai_dedupe_wa_enabled']) ? '1' : '0';
        $stmt = $pdo->prepare(
            'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        );
        $stmt->execute(['ai_dedupe_fb_enabled', $fbEnabled]);
        $stmt->execute(['ai_dedupe_wa_enabled', $waEnabled]);
        $flash = 'AI checker toggles saved.';
    } elseif ($action === 'add_key') {
        $newKey = trim((string)($_POST['new_api_key'] ?? ''));
        if ($newKey === '') {
            $flash = 'Please enter a Gemini API key.';
        } elseif (in_array($newKey, $keys, true)) {
            $flash = 'That API key is already in your list.';
        } else {
            $keys[] = $newKey;
            save_ai_keys($pdo, $keys);
            $flash = 'API key added.';
        }
    } elseif ($action === 'remove_key') {
        $idx = (int)($_POST['key_index'] ?? -1);
        if (isset($keys[$idx])) {
            array_splice($keys, $idx, 1);
            save_ai_keys($pdo, $keys);
            $flash = 'API key removed.';
        }
    }
}

$rows = $pdo->query(
    "SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('ai_dedupe_fb_enabled', 'ai_dedupe_wa_enabled')"
)->fetchAll(PDO::FETCH_KEY_PAIR);

$fbEnabled = ($rows['ai_dedupe_fb_enabled'] ?? '0') === '1';
$waEnabled = ($rows['ai_dedupe_wa_enabled'] ?? '0') === '1';
$aiKeys = load_ai_keys($pdo);

require __DIR__ . '/app/layout.php';
page_header('AI Check');
?>
<section class="panel dashboard-panel">
  <div class="top">
    <div>
      <h2>AI duplicate checker</h2>
      <p class="muted">Compare incoming posts against the last 24 hours across both Facebook and WhatsApp sources (90%+ similarity).</p>
    </div>
  </div>

  <?php if ($flash !== null): ?>
    <div class="notice" style="margin-bottom:14px;"><?=h($flash)?></div>
  <?php endif; ?>

  <form method="post" style="display:grid;gap:12px;max-width:680px;margin-bottom:24px;">
    <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
    <input type="hidden" name="action" value="save_toggles">

    <label style="display:flex;align-items:center;gap:10px;cursor:pointer;">
      <input type="checkbox" name="ai_dedupe_fb_enabled" value="1" <?=$fbEnabled ? 'checked' : ''?>>
      <span><strong>Facebook → WhatsApp</strong>: Check scraped Facebook posts before queuing</span>
    </label>

    <label style="display:flex;align-items:center;gap:10px;cursor:pointer;">
      <input type="checkbox" name="ai_dedupe_wa_enabled" value="1" <?=$waEnabled ? 'checked' : ''?>>
      <span><strong>WhatsApp → WhatsApp</strong>: Check incoming WhatsApp posts before queuing</span>
    </label>

    <div>
      <button class="btn primary" type="submit">Save toggles</button>
    </div>
  </form>

  <div style="border-top:1px solid var(--line);padding-top:18px;max-width:680px;">
    <h3 style="margin:0 0 6px;">Gemini API keys</h3>
    <p class="muted" style="margin:0 0 14px;">Keys are randomly rotated on each check with automatic fallback if a key fails or hits a quota limit.</p>

    <form method="post" style="display:flex;gap:10px;margin-bottom:16px;">
      <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
      <input type="hidden" name="action" value="add_key">
      <input type="password" name="new_api_key" required placeholder="Paste Gemini API key (AIzaSy...)" style="flex:1;padding:8px 10px;border:1px solid var(--line);border-radius:8px;background:var(--surface);color:var(--ink);">
      <button class="btn primary" type="submit">Add key</button>
    </form>

    <?php if (!$aiKeys): ?>
      <div class="empty-state">No API keys added yet. Add at least one Gemini API key above.</div>
    <?php else: ?>
      <table class="table">
        <thead>
          <tr><th>#</th><th>API Key</th><th style="text-align:right;">Action</th></tr>
        </thead>
        <tbody>
          <?php foreach ($aiKeys as $idx => $key): ?>
            <tr>
              <td><?=h((string)($idx + 1))?></td>
              <td><code><?=h(mask_api_key($key))?></code></td>
              <td style="text-align:right;">
                <form method="post" style="margin:0;display:inline;" onsubmit="return confirm('Remove this API key?');">
                  <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
                  <input type="hidden" name="action" value="remove_key">
                  <input type="hidden" name="key_index" value="<?=h((string)$idx)?>">
                  <button class="btn" type="submit">Remove</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
</section>
<?php page_footer(); ?>
