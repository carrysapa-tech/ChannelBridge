<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';
require_login();

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

$limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 50;
$limit = max(1, min(50, $limit));

try {
    $stmt = $pdo->prepare(
        'SELECT id, post_id, page_url, content_text, image_url, published_at, scraped_at
         FROM fb_posts
         WHERE is_seed = 0
         ORDER BY id DESC
         LIMIT ?'
    );
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();

    $posts = array_map(static function (array $row): array {
        return [
            'id' => (int)$row['id'],
            'post_id' => h($row['post_id']),
            'page_url' => h($row['page_url']),
            'content_text' => h($row['content_text'] ?? ''),
            'image_url' => (string)($row['image_url'] ?? ''),
            'published_at' => h($row['published_at'] ?? ''),
            'scraped_at' => h($row['scraped_at'] ?? ''),
        ];
    }, $rows);

    echo json_encode([
        'ok' => true,
        'count' => count($posts),
        'posts' => $posts,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'error' => 'Failed to load Facebook posts.',
    ]);
}
