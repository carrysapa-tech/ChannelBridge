<?php
function facebook_validate_public_url(string $url, string $field): string {
    $url = trim($url);
    if ($url === '' || strlen($url) > 2048 || filter_var($url, FILTER_VALIDATE_URL) === false) {
        throw new InvalidArgumentException('Enter a valid HTTPS '.$field.' URL.');
    }
    $parts = parse_url($url);
    $host = strtolower((string)($parts['host'] ?? ''));
    $allowedHost = $host === 'facebook.com'
        || str_ends_with($host, '.facebook.com')
        || $host === 'fb.com'
        || str_ends_with($host, '.fb.com')
        || $host === 'fb.watch'
        || str_ends_with($host, '.fb.watch');
    if (strtolower((string)($parts['scheme'] ?? '')) !== 'https'
        || !$allowedHost
        || isset($parts['user'])
        || isset($parts['pass'])
        || (isset($parts['port']) && (int)$parts['port'] !== 443)) {
        throw new InvalidArgumentException('Use a direct HTTPS Facebook Page or post link.');
    }
    if (isset($parts['query'])) {
        parse_str((string)$parts['query'], $query);
        foreach (array_keys($query) as $key) {
            if (in_array(strtolower((string)$key), ['access_token','accesstoken','token','code'], true)) {
                throw new InvalidArgumentException('Do not include API tokens or login codes in a Facebook link.');
            }
        }
    }
    return $url;
}

function facebook_import_manual_post(PDO $pdo, int $sourceId, string $postUrl, string $caption, ?string $mediaBytes): array {
    $postUrl = facebook_validate_public_url($postUrl, 'post');
    if (strlen($caption) > 450000) throw new InvalidArgumentException('Post text is too large.');
    if (trim($caption) === '' && ($mediaBytes === null || $mediaBytes === '')) {
        throw new InvalidArgumentException('Paste the original post text or upload its licensed image/video.');
    }

    $sourceQuery = $pdo->prepare(
        "SELECT id,name,external_id FROM sources WHERE id=? AND source_type='facebook_page' AND enabled=1"
    );
    $sourceQuery->execute([$sourceId]);
    $source = $sourceQuery->fetch();
    if (!$source) throw new InvalidArgumentException('Choose an enabled Facebook Page source.');

    if (whatsapp_setting($pdo, 'auto_repost_enabled', '0') !== '1'
        || whatsapp_setting($pdo, 'auto_repost_rights_confirmed', '0') !== '1') {
        throw new InvalidArgumentException('Enable automatic reposting in WhatsApp Integration before queueing this licensed post.');
    }

    $routeCheck = $pdo->prepare(
        "SELECT COUNT(*)
         FROM source_destination_routes r
         JOIN destinations d ON d.id=r.destination_id
         WHERE r.source_id=? AND r.enabled=1 AND d.destination_type='whatsapp_channel'
           AND d.enabled=1 AND d.channel_jid IS NOT NULL
           AND d.metadata_verified_at IS NOT NULL AND d.permission_verified_at IS NOT NULL"
    );
    $routeCheck->execute([$sourceId]);
    if (!(int)$routeCheck->fetchColumn()) {
        throw new InvalidArgumentException('Add at least one enabled, verified WhatsApp destination route for this Facebook Page first.');
    }

    $mediaRelative = null;
    try {
        $mediaType = null;
        if ($mediaBytes !== null) {
            $storedMedia = whatsapp_store_media_bytes($pdo, $mediaBytes);
            $mediaRelative = $storedMedia['path'];
            $mediaType = $storedMedia['contentType'];
        }

        $externalId = 'manual-facebook-'.hash('sha256', $postUrl);
        $attribution = "\n\nSource: ".$source['name']."\nOriginal Facebook post: ".$postUrl;
        $content = $caption !== '' ? $caption.$attribution : ltrim($attribution);
        $contentType = $mediaType ?? 'link';

        $pdo->beginTransaction();
        $duplicate = $pdo->prepare('SELECT id FROM posts WHERE source_id=? AND external_post_id=? LIMIT 1');
        $duplicate->execute([$sourceId, $externalId]);
        if ($duplicate->fetchColumn()) {
            throw new InvalidArgumentException('This Facebook post link has already been imported for that Page.');
        }
        $insert = $pdo->prepare(
            "INSERT INTO posts(source_id,external_post_id,content_text,media_url,permalink,content_type,status)
             VALUES(?,?,?,?,?,?, 'detected')"
        );
        $insert->execute([$sourceId, $externalId, $content, $mediaRelative, $postUrl, $contentType]);
        $postId = (int)$pdo->lastInsertId();

        $queue = $pdo->prepare(
            "INSERT IGNORE INTO publishing_queue(post_id,destination_id,status)
             SELECT ?,d.id,'queued'
             FROM source_destination_routes r
             JOIN destinations d ON d.id=r.destination_id
             JOIN sources s ON s.id=r.source_id
             WHERE r.source_id=? AND r.enabled=1 AND s.enabled=1
               AND d.destination_type='whatsapp_channel' AND d.enabled=1
               AND d.channel_jid IS NOT NULL
               AND d.metadata_verified_at IS NOT NULL AND d.permission_verified_at IS NOT NULL
               AND (s.external_id IS NULL OR d.channel_jid<>s.external_id)"
        );
        $queue->execute([$postId, $sourceId]);
        $queued = $queue->rowCount();
        if (!$queued) throw new RuntimeException('No eligible destination route accepted this post.');

        $pdo->prepare("UPDATE posts SET status='queued' WHERE id=?")->execute([$postId]);
        log_event($pdo, 'info', 'Licensed Facebook post imported and queued', [
            'source_id' => $sourceId,
            'post_id' => $postId,
            'destination_count' => $queued,
        ]);
        $pdo->commit();
        return ['postId' => $postId, 'destinationCount' => $queued];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($mediaRelative) {
            $storedPath = whatsapp_media_path($mediaRelative);
            if ($storedPath && is_file($storedPath)) unlink($storedPath);
        }
        throw $e;
    }
}
