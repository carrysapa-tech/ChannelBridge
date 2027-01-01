<?php
class WhatsAppAuthException extends RuntimeException {}

function whatsapp_setting(PDO $pdo, string $key, string $default = ''): string {
    $s = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key=?');
    $s->execute([$key]);
    $value = $s->fetchColumn();
    return $value === false ? $default : (string)$value;
}

function whatsapp_log(PDO $pdo, ?int $sourceId, string $type, string $status, string $message): void {
    $s = $pdo->prepare('INSERT INTO whatsapp_sync_logs(source_id,event_type,status,message) VALUES(?,?,?,?)');
    $s->execute([$sourceId, $type, $status, mb_substr($message, 0, 2000)]);
}

function whatsapp_default_filter_keywords(): array {
    return [
        'link',
        'links',
        'join',
        'check post for today code',
        'deleting in 5mins',
        'deleting in 5 mins',
        'follow this channel',
        'giveaway',
    ];
}

function whatsapp_normalize_filter_keywords(string $value): array {
    if (strlen($value) > 2000) throw new InvalidArgumentException('Filter keywords must be 2000 characters or fewer.');
    $keywords = [];
    foreach (preg_split('/\R/u', $value) ?: [] as $keyword) {
        $keyword = trim($keyword);
        if ($keyword === '') continue;
        if (mb_strlen($keyword) > 80) throw new InvalidArgumentException('Each filter keyword or phrase must be 80 characters or fewer.');
        $normalized = mb_strtolower($keyword, 'UTF-8');
        if (!in_array($normalized, $keywords, true)) $keywords[] = $normalized;
        if (count($keywords) > 50) throw new InvalidArgumentException('Use no more than 50 filter keywords or phrases.');
    }
    return $keywords;
}

function whatsapp_normalize_filter_text(string $value): string {
    $value = mb_strtolower($value, 'UTF-8');
    $normalized = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value);
    if ($normalized === null) throw new RuntimeException('Post text could not be checked against its filter rules.');
    return trim(preg_replace('/\s+/u', ' ', $normalized) ?? '');
}

function whatsapp_duplicate_text_tokens(string $text): array {
    $text = mb_substr($text, 0, 5000, 'UTF-8');
    $text = preg_replace('~(?:https?://|www\.)[^\s<>()]+|(?<![@\p{L}\p{N}_])(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}(?:/[^\s<>()]*)?~iu', ' ', $text) ?? $text;
    $normalized = whatsapp_normalize_filter_text($text);
    $stopWords = array_fill_keys([
        'a','about','after','again','all','am','an','and','are','as','at','be','been','before','being','but','by',
        'can','could','did','do','does','doing','down','during','each','few','for','from','further','had','has','have',
        'he','her','here','hers','him','his','how','i','if','in','into','is','it','its','just','me','more','most',
        'my','no','nor','not','now','of','off','on','once','only','or','other','our','out','over','own','same','she',
        'so','some','such','than','that','the','their','them','then','there','these','they','this','those','through',
        'to','too','under','until','up','very','was','we','were','what','when','where','which','while','who','why',
        'will','with','would','you','your',
    ], true);
    $tokens = [];
    foreach (explode(' ', $normalized) as $token) {
        if ($token === '' || isset($stopWords[$token])) continue;
        $length = mb_strlen($token, 'UTF-8');
        if ($length < 2) continue;
        if (!array_key_exists($token, $tokens)) $tokens[$token] = ctype_digit($token) ? 0.4 : 1.0;
        if (count($tokens) >= 60) break;
    }
    return $tokens;
}

function whatsapp_damerau_levenshtein(string $left, string $right): int {
    $leftChars = preg_split('//u', $left, -1, PREG_SPLIT_NO_EMPTY);
    $rightChars = preg_split('//u', $right, -1, PREG_SPLIT_NO_EMPTY);
    if ($leftChars === false || $rightChars === false) throw new RuntimeException('Post text could not be compared safely.');
    $leftLength = count($leftChars);
    $rightLength = count($rightChars);
    $distance = [];
    for ($i = 0; $i <= $leftLength; $i++) $distance[$i][0] = $i;
    for ($j = 0; $j <= $rightLength; $j++) $distance[0][$j] = $j;
    for ($i = 1; $i <= $leftLength; $i++) {
        for ($j = 1; $j <= $rightLength; $j++) {
            $cost = $leftChars[$i - 1] === $rightChars[$j - 1] ? 0 : 1;
            $distance[$i][$j] = min(
                $distance[$i - 1][$j] + 1,
                $distance[$i][$j - 1] + 1,
                $distance[$i - 1][$j - 1] + $cost
            );
            if ($i > 1 && $j > 1
                && $leftChars[$i - 1] === $rightChars[$j - 2]
                && $leftChars[$i - 2] === $rightChars[$j - 1]) {
                $distance[$i][$j] = min($distance[$i][$j], $distance[$i - 2][$j - 2] + 1);
            }
        }
    }
    return $distance[$leftLength][$rightLength];
}

function whatsapp_duplicate_token_similarity(string $left, string $right): float {
    if ($left === $right) return 1.0;
    if (ctype_digit($left) || ctype_digit($right)) return 0.0;
    $leftLength = mb_strlen($left, 'UTF-8');
    $rightLength = mb_strlen($right, 'UTF-8');
    $longest = max($leftLength, $rightLength);
    if (min($leftLength, $rightLength) < 3 || $longest > 30 || abs($leftLength - $rightLength) > $longest * 0.45) return 0.0;
    return 1.0 - whatsapp_damerau_levenshtein($left, $right) / $longest;
}

function whatsapp_texts_are_near_duplicate(string $leftText, string $rightText): bool {
    $leftTokens = whatsapp_duplicate_text_tokens($leftText);
    $rightTokens = whatsapp_duplicate_text_tokens($rightText);
    if (count($leftTokens) < 3 || count($rightTokens) < 3) return false;

    $leftWeight = array_sum($leftTokens);
    $rightWeight = array_sum($rightTokens);
    $matchedWeight = 0.0;
    $matchedCount = 0;
    $availableRight = $rightTokens;
    foreach ($leftTokens as $left => $weight) {
        $bestToken = null;
        $bestSimilarity = 0.0;
        foreach ($availableRight as $right => $rightTokenWeight) {
            $similarity = whatsapp_duplicate_token_similarity($left, $right);
            if ($similarity > $bestSimilarity) {
                $bestToken = $right;
                $bestSimilarity = $similarity;
            }
        }
        if ($bestToken !== null && $bestSimilarity >= 0.48) {
            $matchedWeight += min($weight, $availableRight[$bestToken]) * $bestSimilarity;
            unset($availableRight[$bestToken]);
            $matchedCount++;
        }
    }
    $similarity = (2 * $matchedWeight) / max(1.0, $leftWeight + $rightWeight);
    return $matchedCount >= 2 && $similarity >= 0.70;
}

function whatsapp_post_text_for_similarity(string $text, ?string $contentData, string $contentType): string {
    if ($contentType !== 'poll' || !$contentData) return $text;
    $poll = json_decode($contentData, true);
    if (!is_array($poll)) return $text;
    $values = is_array($poll['values'] ?? null) ? array_filter($poll['values'], 'is_string') : [];
    return trim($text.' '.(string)($poll['name'] ?? '').' '.implode(' ', $values));
}

function whatsapp_find_cross_source_duplicate(PDO $pdo, int $destinationId, int $sourceId, string $text): ?int {
    if (count(whatsapp_duplicate_text_tokens($text)) < 3) return null;
    $candidates = $pdo->prepare(
        "SELECT p.id,p.content_text,p.content_data,p.content_type
         FROM publishing_queue q
         JOIN posts p ON p.id=q.post_id
         WHERE q.destination_id=? AND q.status IN ('queued','publishing','published','failed')
           AND q.created_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR)
           AND p.source_id<>? AND p.content_text IS NOT NULL
         ORDER BY q.created_at DESC FOR UPDATE"
    );
    $candidates->execute([$destinationId, $sourceId]);
    foreach ($candidates as $candidate) {
        $candidateText = whatsapp_post_text_for_similarity(
            (string)$candidate['content_text'],
            $candidate['content_data'] !== null ? (string)$candidate['content_data'] : null,
            (string)$candidate['content_type']
        );
        if (whatsapp_texts_are_near_duplicate($text, $candidateText)) return (int)$candidate['id'];
    }
    return null;
}

function whatsapp_source_filter_reason(array $source, string $text, string $contentData, string $contentType): ?string {
    $checkLinks = (int)($source['exclude_link_posts'] ?? 1) === 1;
    if ($checkLinks && (
        $contentType === 'link'
        || preg_match('~(?:https?://|www\.)[^\s<>()]+|(?<![@\p{L}\p{N}_])(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}(?:/[^\s<>()]*)?~iu', $text)
    )) {
        return 'contains a link';
    }

    $storedKeywords = $source['filter_keywords'] ?? null;
    $keywords = $storedKeywords === null
        ? whatsapp_default_filter_keywords()
        : whatsapp_normalize_filter_keywords((string)$storedKeywords);
    $normalizedText = ' '.whatsapp_normalize_filter_text($text.' '.$contentData).' ';
    foreach ($keywords as $keyword) {
        $normalizedKeyword = whatsapp_normalize_filter_text((string)$keyword);
        if ($normalizedKeyword !== '' && strpos($normalizedText, ' '.$normalizedKeyword.' ') !== false) {
            return 'contains filtered text: '.$keyword;
        }
    }
    return null;
}

function whatsapp_verify_connector(PDO $pdo, string $body): void {
    global $config;
    $secret = (string)($config['connector']['secret'] ?? '');
    $timestamp = (string)($_SERVER['HTTP_X_CHANNELBRIDGE_TIMESTAMP'] ?? '');
    $nonce = (string)($_SERVER['HTTP_X_CHANNELBRIDGE_NONCE'] ?? '');
    $signature = (string)($_SERVER['HTTP_X_CHANNELBRIDGE_SIGNATURE'] ?? '');
    if (strlen($secret) < 32 || !ctype_digit($timestamp) || abs(time() - (int)$timestamp) > 300
        || !preg_match('/^[a-f0-9]{64}$/', $nonce)
        || !preg_match('/^[a-f0-9]{64}$/', $signature)) {
        http_response_code(401);
        throw new WhatsAppAuthException('Invalid connector authentication.');
    }
    $expected = hash_hmac('sha256', $timestamp.'.'.$nonce.'.'.$body, $secret);
    if (!hash_equals($expected, $signature)) {
        http_response_code(401);
        throw new WhatsAppAuthException('Invalid connector authentication.');
    }
    $pdo->exec('DELETE FROM whatsapp_connector_nonces WHERE created_at < DATE_SUB(NOW(), INTERVAL 1 HOUR)');
    try {
        $s = $pdo->prepare('INSERT INTO whatsapp_connector_nonces(nonce) VALUES(?)');
        $s->execute([$nonce]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            http_response_code(409);
            throw new WhatsAppAuthException('Request replay rejected.');
        }
        throw $e;
    }
    $rate = $pdo->query("SELECT COUNT(*) FROM whatsapp_connector_nonces WHERE created_at>=DATE_SUB(NOW(),INTERVAL 1 MINUTE)")->fetchColumn();
    if ((int)$rate > 300) {
        http_response_code(429);
        throw new WhatsAppAuthException('Connector request rate limit exceeded.');
    }
}

function whatsapp_media_path(?string $relative): ?string {
    if (!$relative || !preg_match('~^storage/media/[a-f0-9]{32}\.(?:jpg|png|webp|gif|mp4|mov|3gp)$~', $relative)) return null;
    $root = realpath(dirname(__DIR__));
    $path = realpath($root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative));
    if (!$root || !$path || !is_file($path)) return null;
    $prefix = $root.DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'media'.DIRECTORY_SEPARATOR;
    if (stripos($path, $prefix) !== 0) return null;
    return $path;
}

function whatsapp_store_media_bytes(PDO $pdo, string $media): array {
    $maxBytes = max(1024, min(25165824, (int)whatsapp_setting($pdo, 'media_max_bytes', '16777216')));
    if ($media === '' || strlen($media) > $maxBytes) throw new InvalidArgumentException('Media is empty or exceeds the configured size limit.');
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->buffer($media);
    $extensions = [
        'image/jpeg' => ['jpg', 'image'],
        'image/png' => ['png', 'image'],
        'image/webp' => ['webp', 'image'],
        'image/gif' => ['gif', 'image'],
        'video/mp4' => ['mp4', 'video'],
        'video/quicktime' => ['mov', 'video'],
        'video/3gpp' => ['3gp', 'video'],
    ];
    if (!isset($extensions[$mime])) throw new InvalidArgumentException('Media type is not supported for safe storage.');
    $directory = dirname(__DIR__).DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'media';
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Media storage could not be created.');
    }
    [$extension, $type] = $extensions[$mime];
    $filename = bin2hex(random_bytes(16)).'.'.$extension;
    $path = $directory.DIRECTORY_SEPARATOR.$filename;
    if (file_put_contents($path, $media, LOCK_EX) !== strlen($media)) {
        if (is_file($path)) unlink($path);
        throw new RuntimeException('Media could not be stored.');
    }
    @chmod($path, 0600);
    return ['path' => 'storage/media/'.$filename, 'mime' => $mime, 'contentType' => $type];
}

function whatsapp_cleanup_media(PDO $pdo): int {
    $days = max(1, min(3650, (int)whatsapp_setting($pdo, 'media_retention_days', '30')));
    $rows = $pdo->query(
        "SELECT p.id,p.media_url FROM posts p
         WHERE p.media_url REGEXP '^storage/media/[a-f0-9]{32}[.](jpg|png|webp|gif|mp4|mov|3gp)$'
           AND p.created_at<DATE_SUB(NOW(), INTERVAL ".$days." DAY)
           AND NOT EXISTS (
             SELECT 1 FROM publishing_queue q WHERE q.post_id=p.id
               AND q.status IN ('queued','publishing','failed')
           )"
    )->fetchAll();
    $deleted = 0;
    foreach ($rows as $row) {
        $path = whatsapp_media_path($row['media_url']);
        if ($path && is_file($path) && !unlink($path)) continue;
        $s = $pdo->prepare('UPDATE posts SET media_url=NULL WHERE id=? AND media_url=?');
        $s->execute([$row['id'], $row['media_url']]);
        $deleted += $s->rowCount();
    }
    if ($deleted) whatsapp_log($pdo, null, 'media_cleanup', 'info', $deleted.' expired media file(s) removed after '.$days.' days.');
    return $deleted;
}

function whatsapp_update_post_delivery_status(PDO $pdo, int $postId): void {
    $queue = $pdo->prepare('SELECT status,last_error FROM publishing_queue WHERE post_id=?');
    $queue->execute([$postId]);
    $items = $queue->fetchAll();
    if (!$items) return;

    $hasPublishing = false;
    $hasQueued = false;
    $hasFailed = false;
    $hasPublished = false;
    $hasSkipped = false;
    $error = null;
    foreach ($items as $item) {
        if ($item['status'] === 'publishing') $hasPublishing = true;
        elseif ($item['status'] === 'queued') $hasQueued = true;
        elseif ($item['status'] === 'failed') {
            $hasFailed = true;
            if ($error === null && $item['last_error'] !== null) $error = $item['last_error'];
        } elseif ($item['status'] === 'published') $hasPublished = true;
        elseif ($item['status'] === 'skipped') $hasSkipped = true;
    }

    if ($hasPublishing || $hasQueued) {
        $status = $hasPublishing ? 'publishing' : 'queued';
        $error = null;
    } elseif ($hasFailed) {
        $status = 'failed';
    } elseif ($hasPublished) {
        $status = 'published';
        $error = null;
    } elseif ($hasSkipped) {
        $status = 'skipped';
        $error = null;
    } else {
        return;
    }
    $update = $pdo->prepare('UPDATE posts SET status=?,error_message=? WHERE id=?');
    $update->execute([$status, $error, $postId]);
}

function whatsapp_remove_channel_source(PDO $pdo, int $sourceId): array {
    if ($sourceId < 1) throw new InvalidArgumentException('Choose a valid WhatsApp source channel.');
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        $sourceQuery = $pdo->prepare("SELECT id,name FROM sources WHERE id=? AND source_type='whatsapp_channel' FOR UPDATE");
        $sourceQuery->execute([$sourceId]);
        $source = $sourceQuery->fetch();
        if (!$source) throw new InvalidArgumentException('WhatsApp source channel was not found.');

        $queueQuery = $pdo->prepare(
            'SELECT q.post_id,q.status FROM publishing_queue q
             JOIN posts p ON p.id=q.post_id WHERE p.source_id=? FOR UPDATE'
        );
        $queueQuery->execute([$sourceId]);
        $queueItems = $queueQuery->fetchAll();
        $postIdsToUpdate = [];
        foreach ($queueItems as $item) {
            if ($item['status'] === 'publishing') {
                throw new RuntimeException('A source post is currently being published. Wait for it to finish, then remove the source.');
            }
            if (in_array($item['status'], ['queued', 'failed'], true)) {
                $postIdsToUpdate[(int)$item['post_id']] = true;
            }
        }

        $skipped = 0;
        if ($postIdsToUpdate) {
            $skipQueue = $pdo->prepare(
                "UPDATE publishing_queue q
                 JOIN posts p ON p.id=q.post_id
                 SET q.status='skipped',q.last_error='Source removed before delivery.',
                     q.next_attempt_at=NULL,q.lock_token=NULL,q.locked_until=NULL
                 WHERE p.source_id=? AND q.status IN ('queued','failed')"
            );
            $skipQueue->execute([$sourceId]);
            $skipped = $skipQueue->rowCount();
            foreach (array_keys($postIdsToUpdate) as $postId) {
                whatsapp_update_post_delivery_status($pdo, $postId);
            }
        }

        $delete = $pdo->prepare("DELETE FROM sources WHERE id=? AND source_type='whatsapp_channel'");
        $delete->execute([$sourceId]);
        if ($delete->rowCount() !== 1) throw new RuntimeException('WhatsApp source channel could not be removed.');
        log_event($pdo, 'info', 'WhatsApp source channel removed', [
            'source_id' => $sourceId,
            'skipped_queue_items' => $skipped,
        ]);
        if ($ownsTransaction) $pdo->commit();
        return ['name' => (string)$source['name'], 'skipped' => $skipped];
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function whatsapp_import_post(PDO $pdo, array $data): array {
    $sourceId = filter_var($data['sourceId'] ?? null, FILTER_VALIDATE_INT);
    $externalId = trim((string)($data['messageId'] ?? ''));
    if (!$sourceId || $externalId === '' || strlen($externalId) > 255) throw new InvalidArgumentException('Invalid source post identifier.');
    $sourceQuery = $pdo->prepare("SELECT id,name,source_type,enabled,monitoring_enabled,exclude_link_posts,filter_keywords FROM sources WHERE id=?");
    $sourceQuery->execute([$sourceId]);
    $source = $sourceQuery->fetch();
    if (!$source || $source['source_type'] !== 'whatsapp_channel' || !(int)$source['enabled'] || !(int)$source['monitoring_enabled']) {
        throw new InvalidArgumentException('Source is not enabled for monitoring.');
    }
    $exists = $pdo->prepare('SELECT id,status FROM posts WHERE source_id=? AND external_post_id=? LIMIT 1');
    $exists->execute([$sourceId, $externalId]);
    $existing = $exists->fetch();
    if ($existing && !in_array($existing['status'], ['detected','downloading'], true)) return ['duplicate' => true];

    $text = isset($data['text']) ? (string)$data['text'] : '';
    if (strlen($text) > 500000) throw new InvalidArgumentException('Post text is too large.');
    $contentType = (string)($data['contentType'] ?? 'text');
    if (!in_array($contentType, ['text','link','image','video','poll','quiz','unsupported'], true)) $contentType = 'unsupported';
    $pollData = null;
    if ($contentType === 'poll') {
        $poll = $data['poll'] ?? null;
        $name = is_array($poll) ? trim((string)($poll['name'] ?? '')) : '';
        $values = is_array($poll) && is_array($poll['values'] ?? null) ? array_values($poll['values']) : [];
        $selectableCount = is_array($poll) && isset($poll['selectableCount'])
            ? filter_var($poll['selectableCount'], FILTER_VALIDATE_INT)
            : 0;
        if ($name === '' || strlen($name) > 1000 || count($values) < 2 || count($values) > 12
            || $selectableCount === false || $selectableCount < 0 || $selectableCount > count($values)) {
            throw new InvalidArgumentException('The source poll is incomplete or has unsupported options.');
        }
        foreach ($values as $value) {
            if (!is_string($value) || trim($value) === '' || strlen($value) > 1000) {
                throw new InvalidArgumentException('The source poll contains an invalid option.');
            }
        }
        $text = $name;
        $pollData = json_encode([
            'name' => $name,
            'values' => $values,
            'selectableCount' => $selectableCount,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $filterReason = whatsapp_source_filter_reason($source, $text, (string)($pollData ?? ''), $contentType);
    $mediaRelative = null;
    $media = null;
    if ($filterReason === null && !empty($data['mediaBase64'])) {
        $media = base64_decode((string)$data['mediaBase64'], true);
        if ($media === false) throw new InvalidArgumentException('Invalid media encoding.');
        $storedMedia = whatsapp_store_media_bytes($pdo, $media);
        $mediaRelative = $storedMedia['path'];
    }

    try {
        $pdo->beginTransaction();
        $publishedAt = null;
        if (isset($data['timestamp']) && is_numeric($data['timestamp']) && (int)$data['timestamp'] > 0) {
            $publishedAt = date('Y-m-d H:i:s', (int)$data['timestamp']);
        }
        $postStatus = ($filterReason !== null || in_array($contentType, ['unsupported','quiz'], true)) ? 'skipped' : 'queued';
        $skipReason = mb_substr(trim((string)($data['skipReason'] ?? '')), 0, 1000);
        $postError = $filterReason !== null
            ? 'Filtered by source rules: '.$filterReason.'.'
            : ($contentType === 'quiz'
            ? 'Quiz polls are skipped because correct-answer behavior cannot be safely recreated.'
            : ($contentType === 'unsupported'
                ? ($skipReason !== '' ? $skipReason : 'This update type or its media is unavailable for safe automatic publishing.')
                : null));
        if ($existing) {
            $update = $pdo->prepare("UPDATE posts SET content_text=?,content_data=?,media_url=?,content_type=?,published_at=?,status=?,error_message=? WHERE id=? AND status IN ('detected','downloading')");
            $update->execute([trim($text) !== '' ? $text : null, $pollData, $mediaRelative, $contentType, $publishedAt, $postStatus, $postError, $existing['id']]);
            if (!$update->rowCount()) {
                $pdo->rollBack();
                if ($mediaRelative && is_file(dirname(__DIR__).DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $mediaRelative))) unlink(dirname(__DIR__).DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $mediaRelative));
                return ['duplicate' => true];
            }
            $postId = (int)$existing['id'];
        } else {
            $insert = $pdo->prepare("INSERT IGNORE INTO posts(source_id,external_post_id,content_text,content_data,media_url,content_type,published_at,status,error_message) VALUES(?,?,?,?,?,?,?,?,?)");
            $insert->execute([$sourceId, $externalId, trim($text) !== '' ? $text : null, $pollData, $mediaRelative, $contentType, $publishedAt, $postStatus, $postError]);
            if (!$insert->rowCount()) {
                $pdo->rollBack();
                if ($mediaRelative && is_file(dirname(__DIR__).DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $mediaRelative))) unlink(dirname(__DIR__).DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $mediaRelative));
                return ['duplicate' => true];
            }
            $postId = (int)$pdo->lastInsertId();
        }
        $queued = false;
        $queuedDestinations = 0;
        $duplicateDestinations = 0;
        if ($filterReason === null && !in_array($contentType, ['unsupported','quiz'], true)
            && whatsapp_setting($pdo, 'auto_repost_enabled', '0') === '1'
            && whatsapp_setting($pdo, 'auto_repost_rights_confirmed', '0') === '1') {
            $routes = $pdo->prepare(
                "SELECT d.id
                 FROM source_destination_routes r
                 JOIN destinations d ON d.id=r.destination_id
                 WHERE r.source_id=? AND r.enabled=1
                   AND d.destination_type='whatsapp_channel' AND d.enabled=1
                   AND d.metadata_verified_at IS NOT NULL AND d.permission_verified_at IS NOT NULL
                   AND d.channel_jid<>(SELECT external_id FROM sources WHERE id=?)"
                 ." ORDER BY d.id FOR UPDATE"
            );
            $routes->execute([$sourceId, $sourceId]);
            $insertQueued = $pdo->prepare("INSERT IGNORE INTO publishing_queue(post_id,destination_id,status) VALUES(?,?,'queued')");
            $insertSkipped = $pdo->prepare("INSERT IGNORE INTO publishing_queue(post_id,destination_id,status,last_error) VALUES(?,?,'skipped',?)");
function whatsapp_ai_is_duplicate(PDO $pdo, string $newText, int $excludePostId): bool {
    if (trim($newText) === '' || !function_exists('curl_init')) return false;
    if (whatsapp_setting($pdo, 'ai_dedupe_wa_enabled', '0') !== '1') return false;

    $rawKeys = whatsapp_setting($pdo, 'ai_gemini_keys', '');
    $keys = array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $rawKeys) ?: [])));
    if (!$keys) return false;

    $stmt = $pdo->prepare(
        "SELECT content_text FROM posts
         WHERE id <> ? AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
           AND content_text IS NOT NULL AND content_text <> ''
         ORDER BY id DESC LIMIT 30"
    );
    $stmt->execute([$excludePostId]);
    $recent = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (!$recent) return false;

    $list = [];
    foreach ($recent as $i => $t) {
        $list[] = ($i + 1) . '. ' . mb_substr((string)$t, 0, 300);
    }
    $prompt = "Compare the NEW POST against the RECENT POSTS from the last 24 hours.\n"
        . "If the NEW POST reports the exact same news, event, or fact (even with different grammar or wording) as any recent post with >= 90% certainty, reply ONLY: DUPLICATE\n"
        . "If it is a new event, a scoreline update (e.g. 1-0 vs 2-0), or a different story, reply ONLY: NEW\n\n"
        . "NEW POST:\n" . mb_substr($newText, 0, 500) . "\n\nRECENT POSTS:\n" . implode("\n", $list);

    shuffle($keys);
    $payload = json_encode([
        'contents' => [['parts' => [['text' => $prompt]]]],
        'generationConfig' => ['temperature' => 0, 'maxOutputTokens' => 10],
    ]);

    foreach ($keys as $apiKey) {
        $ch = curl_init('https://generativelanguage.googleapis.com/v1beta/models/gemini-2.0-flash:generateContent?key=' . rawurlencode($apiKey));
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body !== false && $code >= 200 && $code < 300) {
            $data = json_decode($body, true);
            $reply = strtoupper(trim((string)($data['candidates'][0]['content']['parts'][0]['text'] ?? '')));
            return str_contains($reply, 'DUPLICATE');
        }
    }
    return false;
}

            $similarityText = whatsapp_post_text_for_similarity($text, $pollData, $contentType);
            $aiDuplicate = whatsapp_ai_is_duplicate($pdo, $similarityText, $postId);
            foreach ($routes as $route) {
                $destinationId = (int)$route['id'];
                $duplicatePostId = whatsapp_find_cross_source_duplicate($pdo, $destinationId, $sourceId, $similarityText);
                if ($duplicatePostId !== null) {
                    $reason = 'Near-duplicate of post #'.$duplicatePostId.' from another source within 24 hours.';
                    $insertSkipped->execute([$postId, $destinationId, $reason]);
                    $duplicateDestinations += $insertSkipped->rowCount() > 0 ? 1 : 0;
                } elseif ($aiDuplicate) {
                    $insertSkipped->execute([$postId, $destinationId, 'AI detected near-duplicate within 24 hours.']);
                    $duplicateDestinations += $insertSkipped->rowCount() > 0 ? 1 : 0;
                } else {
                    $insertQueued->execute([$postId, $destinationId]);
                    $queuedDestinations += $insertQueued->rowCount() > 0 ? 1 : 0;
                }
            }
            $queued = $queuedDestinations > 0;
            if ($queuedDestinations > 0 || $duplicateDestinations > 0) {
                whatsapp_update_post_delivery_status($pdo, $postId);
                if ($duplicateDestinations > 0 && $queuedDestinations === 0) {
                    $reason = 'Near-duplicate content from another source was skipped within 24 hours.';
                    $pdo->prepare("UPDATE posts SET status='skipped',error_message=? WHERE id=?")->execute([$reason, $postId]);
                }
            }
        }
        $logMessage = $filterReason !== null
            ? 'Channel post filtered and skipped: '.$filterReason.'.'
            : ($duplicateDestinations > 0
            ? ($queued
                ? 'Post queued to other destinations; near-duplicate skipped on '.$duplicateDestinations.' destination(s).'
                : 'Near-duplicate post skipped on '.$duplicateDestinations.' destination(s) within 24 hours.')
            : ($contentType === 'quiz'
            ? 'Quiz poll imported and skipped because correct-answer behavior is not reproduced.'
            : ($postStatus === 'skipped'
                ? 'Channel update imported but skipped because its type or media is unsupported.'
                : ($queued ? 'New channel post imported and queued for publishing.' : 'New channel post imported; automatic publishing is off or no verified destination is active.'))));
        $logStatus = $filterReason !== null || $postStatus === 'skipped' || $duplicateDestinations > 0 ? 'warning' : 'info';
        whatsapp_log($pdo, (int)$sourceId, 'import', $logStatus, $logMessage);
        $pdo->prepare('UPDATE sources SET last_checked_at=NOW() WHERE id=?')->execute([$sourceId]);
        $pdo->commit();
        return [
            'duplicate' => false,
            'filtered' => $filterReason !== null,
            'postId' => $postId,
            'queued' => $queued,
            'queuedDestinations' => $queuedDestinations,
            'duplicateDestinations' => $duplicateDestinations,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($mediaRelative) {
            $stored = dirname(__DIR__).DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $mediaRelative);
            if (is_file($stored)) unlink($stored);
        }
        throw $e;
    }
}

function whatsapp_claim_publications(PDO $pdo): array {
    $autoEnabled = whatsapp_setting($pdo, 'auto_repost_enabled', '0') === '1'
        && whatsapp_setting($pdo, 'auto_repost_rights_confirmed', '0') === '1';
    $pdo->beginTransaction();
    try {
        $stale = $pdo->query("SELECT id,post_id FROM publishing_queue WHERE status='publishing' AND locked_until<NOW()")->fetchAll();
        foreach ($stale as $item) {
            $error = 'Worker stopped while delivery was in progress; outcome is uncertain. Check the destination before retrying.';
            $pdo->prepare("UPDATE publishing_queue SET status='failed',last_error=?,lock_token=NULL,locked_until=NULL WHERE id=?")->execute([$error, $item['id']]);
            whatsapp_update_post_delivery_status($pdo, (int)$item['post_id']);
        }
        if (!$autoEnabled) {
            $pdo->commit();
            return [];
        }
        $rows = $pdo->query(
            "SELECT q.id AS queue_id,q.post_id,q.destination_id,p.content_text,p.content_data,p.content_type,p.media_url,d.channel_jid
             FROM publishing_queue q
             JOIN posts p ON p.id=q.post_id
             JOIN destinations d ON d.id=q.destination_id
             LEFT JOIN sources s ON s.id=p.source_id
             WHERE q.status='queued' AND (q.next_attempt_at IS NULL OR q.next_attempt_at<=NOW())
               AND (q.locked_until IS NULL OR q.locked_until<NOW())
               AND d.enabled=1 AND d.metadata_verified_at IS NOT NULL AND d.permission_verified_at IS NOT NULL
               AND d.channel_jid IS NOT NULL
               AND (s.id IS NULL OR s.external_id IS NULL OR d.channel_jid<>s.external_id)
             ORDER BY q.id ASC LIMIT 1 FOR UPDATE"
        )->fetchAll();
        $out = [];
        foreach ($rows as $row) {
            if ($row['content_type'] === 'poll') {
                $row['poll'] = json_decode((string)$row['content_data'], true, 16, JSON_THROW_ON_ERROR);
                if (!is_array($row['poll']) || !isset($row['poll']['name'], $row['poll']['values'])) {
                    throw new RuntimeException('Queued poll data is invalid.');
                }
            } elseif ($row['content_type'] === 'album') {
                $albumPaths = json_decode((string)$row['content_data'], true, 16, JSON_THROW_ON_ERROR);
                if (!is_array($albumPaths) || count($albumPaths) < 2 || count($albumPaths) > 10) {
                    throw new RuntimeException('Queued album data is invalid.');
                }
                $row['albumMediaBase64'] = [];
                foreach ($albumPaths as $albumPath) {
                    if (!is_string($albumPath)) throw new RuntimeException('Queued album media path is invalid.');
                    $mediaPath = whatsapp_media_path($albumPath);
                    if (!$mediaPath) throw new RuntimeException('Queued album media path is invalid.');
                    $bytes = file_get_contents($mediaPath);
                    if ($bytes === false) throw new RuntimeException('Queued album media could not be read.');
                    $row['albumMediaBase64'][] = base64_encode($bytes);
                }
            }
            unset($row['content_data']);
            $token = bin2hex(random_bytes(16));
            $lock = $pdo->prepare("UPDATE publishing_queue SET status='publishing',attempt_count=attempt_count+1,lock_token=?,locked_until=DATE_ADD(NOW(),INTERVAL 5 MINUTE) WHERE id=?");
            $lock->execute([$token, $row['queue_id']]);
            $pdo->prepare("UPDATE posts SET status='publishing' WHERE id=?")->execute([$row['post_id']]);
            $mediaPath = whatsapp_media_path($row['media_url']);
            $row['mediaBase64'] = $mediaPath ? base64_encode((string)file_get_contents($mediaPath)) : null;
            $row['lockToken'] = $token;
            $out[] = $row;
        }
        $pdo->commit();
        return $out;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function whatsapp_handle_connector(PDO $pdo, array $data): array {
    $action = (string)($data['action'] ?? '');
    if ($action === 'connection-status') {
        $statuses = ['disconnected','waiting_qr','connecting','connected','connection_lost','authentication_expired'];
        $status = (string)($data['status'] ?? '');
        if (!in_array($status, $statuses, true)) throw new InvalidArgumentException('Invalid connection status.');
        $name = isset($data['accountName']) ? mb_substr((string)$data['accountName'], 0, 190) : null;
        $jid = isset($data['accountJid']) ? mb_substr((string)$data['accountJid'], 0, 255) : null;
        $s = $pdo->prepare('UPDATE whatsapp_connection SET status=?,account_name=?,account_jid=? WHERE id=1');
        $s->execute([$status, $name, $jid]);
        if ($status === 'connected') $pdo->exec("UPDATE whatsapp_connection SET updated_at=NOW() WHERE id=1");
        whatsapp_log($pdo, null, 'connection', $status === 'connection_lost' || $status === 'authentication_expired' ? 'warning' : 'info', 'WhatsApp connection status: '.$status);
        return ['updated' => true];
    }
    if ($action === 'list-sources') {
        return ['sources' => $pdo->query("SELECT id,name,external_id,source_url,last_cursor,monitoring_enabled FROM sources WHERE source_type='whatsapp_channel' AND enabled=1 AND monitoring_enabled=1")->fetchAll()];
    }
    if ($action === 'connector-settings') {
        return ['settings' => [
            'pollSeconds' => max(5, min(300, (int)whatsapp_setting($pdo, 'connector_poll_seconds', '20'))),
            'maxMediaBytes' => max(1024, min(25165824, (int)whatsapp_setting($pdo, 'media_max_bytes', '16777216'))),
        ]];
    }
    if ($action === 'source-info') {
        $id = filter_var($data['sourceId'] ?? null, FILTER_VALIDATE_INT);
        $s = $pdo->prepare("SELECT id,name,external_id,source_url FROM sources WHERE id=? AND source_type='whatsapp_channel' AND enabled=1");
        $s->execute([$id]);
        $source = $s->fetch();
        return ['source' => $source ?: null];
    }
    if ($action === 'destination-info') {
        $id = filter_var($data['destinationId'] ?? null, FILTER_VALIDATE_INT);
        $s = $pdo->prepare("SELECT id,name,channel_url,channel_jid,metadata_verified_at,permission_verified_at FROM destinations WHERE id=? AND destination_type='whatsapp_channel' AND enabled=1");
        $s->execute([$id]);
        $destination = $s->fetch();
        return ['destination' => $destination ?: null];
    }
    if ($action === 'source-status') {
        $id = filter_var($data['sourceId'] ?? null, FILTER_VALIDATE_INT);
        $status = mb_substr((string)($data['status'] ?? 'unverified'), 0, 32);
        $jid = mb_substr((string)($data['channelJid'] ?? ''), 0, 255);
        if (!$id || !preg_match('/^[a-z_]+$/', $status) || ($jid !== '' && !preg_match('/^\d+@newsletter$/', $jid))) throw new InvalidArgumentException('Invalid source status update.');
        $s = $pdo->prepare("UPDATE sources SET channel_status=?,external_id=COALESCE(NULLIF(?,''),external_id),name=COALESCE(NULLIF(?,''),name),last_checked_at=NOW() WHERE id=? AND source_type='whatsapp_channel'");
        $s->execute([$status, $jid, mb_substr((string)($data['channelName'] ?? ''), 0, 190), $id]);
        whatsapp_log($pdo, (int)$id, 'source_check', $status === 'verified' ? 'info' : 'warning', mb_substr((string)($data['message'] ?? 'Channel metadata check completed.'), 0, 500));
        return ['updated' => $s->rowCount() > 0];
    }
    if ($action === 'source-checkpoint') {
        $id = filter_var($data['sourceId'] ?? null, FILTER_VALIDATE_INT);
        $cursor = mb_substr((string)($data['cursor'] ?? ''), 0, 255);
        if (!$id || $cursor === '') throw new InvalidArgumentException('Invalid source cursor.');
        if (!preg_match('/^v1:\d+:\d+$/', $cursor)) throw new InvalidArgumentException('Invalid source cursor.');
        $s = $pdo->prepare("UPDATE sources SET last_cursor=?,last_checked_at=NOW(),channel_status='verified' WHERE id=? AND source_type='whatsapp_channel' AND monitoring_enabled=1");
        $s->execute([$cursor, $id]);
        $pdo->exec('UPDATE whatsapp_connection SET last_sync_at=NOW() WHERE id=1');
        return ['updated' => $s->rowCount() > 0];
    }
    if ($action === 'source-sync-complete') {
        $id = filter_var($data['sourceId'] ?? null, FILTER_VALIDATE_INT);
        if (!$id) throw new InvalidArgumentException('Invalid source ID.');
        $pdo->prepare("UPDATE sources SET last_checked_at=NOW() WHERE id=? AND source_type='whatsapp_channel' AND monitoring_enabled=1")->execute([$id]);
        $pdo->exec('UPDATE whatsapp_connection SET last_sync_at=NOW() WHERE id=1');
        return ['updated' => true];
    }
    if ($action === 'detect-post') {
        $sourceId = filter_var($data['sourceId'] ?? null, FILTER_VALIDATE_INT);
        $externalId = trim((string)($data['messageId'] ?? ''));
        if (!$sourceId || $externalId === '' || strlen($externalId) > 255) throw new InvalidArgumentException('Invalid source post identifier.');
        $source = $pdo->prepare("SELECT id FROM sources WHERE id=? AND source_type='whatsapp_channel' AND enabled=1 AND monitoring_enabled=1");
        $source->execute([$sourceId]);
        if (!$source->fetchColumn()) throw new InvalidArgumentException('Source is not enabled for monitoring.');
        $timestamp = is_numeric($data['timestamp'] ?? null) ? (int)$data['timestamp'] : 0;
        $publishedAt = $timestamp > 0 ? date('Y-m-d H:i:s', $timestamp) : null;
        $insert = $pdo->prepare("INSERT IGNORE INTO posts(source_id,external_post_id,content_text,content_type,published_at,status) VALUES(?,?,?,?,?,'detected')");
        $insert->execute([$sourceId, $externalId, isset($data['text']) ? (string)$data['text'] : null, mb_substr((string)($data['contentType'] ?? 'unsupported'), 0, 40), $publishedAt]);
        if ($insert->rowCount()) return ['duplicate' => false, 'detected' => true];
        $existing = $pdo->prepare('SELECT status FROM posts WHERE source_id=? AND external_post_id=?');
        $existing->execute([$sourceId, $externalId]);
        return ['duplicate' => !in_array((string)$existing->fetchColumn(), ['detected','downloading'], true), 'detected' => false];
    }
    if ($action === 'post-status') {
        $sourceId = filter_var($data['sourceId'] ?? null, FILTER_VALIDATE_INT);
        $externalId = trim((string)($data['messageId'] ?? ''));
        $status = (string)($data['status'] ?? '');
        if (!$sourceId || $externalId === '' || $status !== 'downloading') throw new InvalidArgumentException('Invalid source post status.');
        $s = $pdo->prepare("UPDATE posts p JOIN sources s ON s.id=p.source_id SET p.status='downloading' WHERE p.source_id=? AND p.external_post_id=? AND p.status IN ('detected','downloading') AND s.source_type='whatsapp_channel' AND s.enabled=1 AND s.monitoring_enabled=1");
        $s->execute([$sourceId, $externalId]);
        return ['updated' => $s->rowCount() > 0];
    }
    if ($action === 'import') return whatsapp_import_post($pdo, $data);
    if ($action === 'claim-publications') return ['items' => whatsapp_claim_publications($pdo)];
    if ($action === 'publish-result') {
        $queueId = filter_var($data['queueId'] ?? null, FILTER_VALIDATE_INT);
        $token = (string)($data['lockToken'] ?? '');
        $serverId = mb_substr((string)($data['serverId'] ?? ''), 0, 255);
        $success = !empty($data['success']);
        $q = $pdo->prepare('SELECT post_id,attempt_count FROM publishing_queue WHERE id=? AND lock_token=? AND status=\'publishing\'');
        $q->execute([$queueId, $token]);
        $item = $q->fetch();
        if (!$item) throw new InvalidArgumentException('Publication lease expired or invalid.');
        if ($success && $serverId === '') throw new InvalidArgumentException('A server acknowledgement is required to mark a post published.');
        if ($success) {
            $pdo->prepare("UPDATE publishing_queue SET status='published',published_server_id=?,last_error=NULL,lock_token=NULL,locked_until=NULL,next_attempt_at=NULL WHERE id=?")->execute([$serverId, $queueId]);
            $pdo->prepare("UPDATE posts SET published_at=NOW() WHERE id=?")->execute([$item['post_id']]);
            whatsapp_update_post_delivery_status($pdo, (int)$item['post_id']);
            $pdo->exec('UPDATE whatsapp_connection SET last_publish_at=NOW() WHERE id=1');
            log_event($pdo, 'info', 'WhatsApp Channel post published with server acknowledgement', ['post_id' => (int)$item['post_id'], 'server_id' => $serverId]);
            whatsapp_log($pdo, null, 'publish', 'info', 'WhatsApp confirmed a channel post.');
            return ['updated' => true];
        }
        $retryable = !empty($data['retryable']);
        $limit = max(1, min(10, (int)whatsapp_setting($pdo, 'connector_retry_limit', '3')));
        $base = max(10, min(3600, (int)whatsapp_setting($pdo, 'connector_retry_base_seconds', '60')));
        $willRetry = $retryable && (int)$item['attempt_count'] < $limit;
        $error = mb_substr((string)($data['error'] ?? 'Publishing failed.'), 0, 1000);
        if ($willRetry) {
            $delay = min(3600, $base * (2 ** min(8, (int)$item['attempt_count'] - 1)));
            $pdo->prepare("UPDATE publishing_queue SET status='queued',next_attempt_at=DATE_ADD(NOW(),INTERVAL ? SECOND),last_error=?,lock_token=NULL,locked_until=NULL WHERE id=?")->execute([$delay, $error, $queueId]);
        } else {
            $pdo->prepare("UPDATE publishing_queue SET status='failed',last_error=?,lock_token=NULL,locked_until=NULL WHERE id=?")->execute([$error, $queueId]);
        }
        whatsapp_update_post_delivery_status($pdo, (int)$item['post_id']);
        whatsapp_log($pdo, null, 'publish', 'error', $error);
        return ['updated' => true, 'retryScheduled' => $willRetry];
    }
    if ($action === 'destination-metadata') {
        $id = filter_var($data['destinationId'] ?? null, FILTER_VALIDATE_INT);
        $jid = mb_substr((string)($data['channelJid'] ?? ''), 0, 255);
        if (!$id || !str_ends_with($jid, '@newsletter')) throw new InvalidArgumentException('Invalid destination metadata.');
        $s = $pdo->prepare('UPDATE destinations SET permission_verified_at=CASE WHEN channel_jid=? THEN permission_verified_at ELSE NULL END,channel_jid=?,metadata_verified_at=NOW() WHERE id=?');
        $s->execute([$jid, $jid, $id]);
        return ['updated' => $s->rowCount() > 0];
    }
    if ($action === 'test-publish-result') {
        $id = filter_var($data['destinationId'] ?? null, FILTER_VALIDATE_INT);
        $serverId = mb_substr((string)($data['serverId'] ?? ''), 0, 255);
        if (!$id || $serverId === '') throw new InvalidArgumentException('A server acknowledgement is required to verify publishing permission.');
        $pdo->prepare('UPDATE destinations SET permission_verified_at=NOW() WHERE id=? AND metadata_verified_at IS NOT NULL')->execute([$id]);
        $check = $pdo->prepare('SELECT COUNT(*) FROM destinations WHERE id=? AND metadata_verified_at IS NOT NULL AND permission_verified_at IS NOT NULL');
        $check->execute([$id]);
        if ((int)$check->fetchColumn() !== 1) throw new InvalidArgumentException('Destination metadata must be verified before recording the acknowledged test post.');
        $pdo->exec('UPDATE whatsapp_connection SET last_publish_at=NOW() WHERE id=1');
        whatsapp_log($pdo, null, 'destination_test', 'info', 'Administrator-approved test post was acknowledged by WhatsApp.');
        log_event($pdo, 'info', 'WhatsApp destination permission confirmed by server acknowledgement', ['destination_id' => (int)$id]);
        return ['verified' => true, 'serverId' => $serverId];
    }
    if ($action === 'sync-log') {
        $sourceId = filter_var($data['sourceId'] ?? null, FILTER_VALIDATE_INT);
        $status = in_array(($data['status'] ?? ''), ['info','warning','error'], true) ? (string)$data['status'] : 'info';
        whatsapp_log($pdo, $sourceId ?: null, mb_substr((string)($data['eventType'] ?? 'sync'), 0, 40), $status, mb_substr((string)($data['message'] ?? 'Connector event.'), 0, 1000));
        return ['logged' => true];
    }
    if ($action === 'cleanup-media') return ['deleted' => whatsapp_cleanup_media($pdo)];
    throw new InvalidArgumentException('Unsupported connector action.');
}
