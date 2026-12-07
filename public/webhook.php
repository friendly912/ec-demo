<?php
/**
 * EC チャネルからの注文通知を受け付ける Webhook
 *
 *   POST webhook.php?channel=mall_a
 *   Header: X-Signature: hex(HMAC-SHA256(body, channel secret))
 *   Body  : {"event":"order.created","external_id":"MA-1001","customer_name":"...",
 *            "items":[{"sku":"TS-WHT-M","qty":2}]}
 *           {"event":"order.cancelled","external_id":"MA-1001","reason":"..."}
 *
 * 同じ注文の再送は 200 {"result":"duplicate"} を返し、在庫は二重に引き当てない。
 */
declare(strict_types=1);

$config = require __DIR__ . '/../src/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'method not allowed']);
    exit;
}

try {
    $app = new App\App($config);
    $res = $app->imports->handleWebhook(
        (string)($_GET['channel'] ?? ''),
        (string)file_get_contents('php://input'),
        (string)($_SERVER['HTTP_X_SIGNATURE'] ?? '')
    );
    http_response_code($res['status']);
    echo json_encode($res['body'], JSON_UNESCAPED_UNICODE);
} catch (\Throwable $e) {
    error_log((string)$e);
    http_response_code(500); // チャネル側にリトライさせる
    echo json_encode(['error' => 'internal error']);
}
