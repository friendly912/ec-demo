<?php
/**
 * 管理画面用 JSON API
 *   GET  api.php?action=dashboard
 *   POST api.php?action=product.create   など（下の $routes 参照）
 *
 * POST は X-CSRF-Token ヘッダ必須（index.php が発行したセッショントークン）。
 */
declare(strict_types=1);

use App\App;
use App\AppException;
use App\ValidationException;

$config = require __DIR__ . '/../src/bootstrap.php';

session_start();
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

function respond(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

function input(): array
{
    static $data = null;
    if ($data === null) {
        $data = str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')
            ? (json_decode((string)file_get_contents('php://input'), true) ?: [])
            : $_POST;
    }
    return $data;
}

function intParam(string $key, bool $required = true): ?int
{
    $v = input()[$key] ?? $_GET[$key] ?? null;
    if (($v === null || $v === '') && !$required) {
        return null;
    }
    $i = filter_var($v, FILTER_VALIDATE_INT);
    if ($i === false) {
        throw new ValidationException("{$key} は整数で指定してください");
    }
    return $i;
}

function strParam(string $key, string $default = ''): string
{
    return trim((string)(input()[$key] ?? $_GET[$key] ?? $default));
}

$method = $_SERVER['REQUEST_METHOD'];
$action = (string)($_GET['action'] ?? '');

if ($method === 'POST') {
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $token)) {
        respond(403, ['error' => 'セッションの有効期限が切れました。画面を再読み込みしてください']);
    }
}

// 操作者名（本番ではログインユーザー名を使用）
$actor = 'staff:' . ($_SESSION['user'] ?? 'admin');

$app = new App($config);

$routes = [
    'GET dashboard' => function () use ($app) {
        $products = $app->inventory->listProducts();
        return [
            'channels'   => array_map(fn ($c) => $c['name'], $app->config['channels']),
            'products'   => count($products),
            'low_stock'  => array_values(array_filter($products, fn ($p) => $p['low_stock'])),
            'open_orders'=> (int)$app->db->value("SELECT COUNT(*) FROM orders WHERE status = 'reserved'"),
            'sync'       => $app->sync->counts(),
            'movements'  => $app->inventory->movements(null, 10),
            'integrity'  => $app->inventory->verifyIntegrity(),
        ];
    },
    'GET products'         => fn () => $app->inventory->listProducts(strParam('q')),
    'POST product.create'  => fn () => ['id' => $app->inventory->createProduct(
        strParam('sku'), strParam('name'), intParam('safety_stock'), intParam('initial_qty'), $actor
    )],
    'POST stock.inbound'   => fn () => $app->inventory->inbound(intParam('product_id'), intParam('qty'), strParam('note', '入庫'), $actor),
    'POST stock.adjust'    => fn () => $app->inventory->adjust(intParam('product_id'), intParam('actual_qty'), strParam('note'), $actor),
    'GET movements'        => fn () => $app->inventory->movements(intParam('product_id', false), 200),

    'GET orders'           => fn () => $app->orders->list(strParam('status')),
    'POST order.create'    => fn () => ['id' => $app->orders->placeOrder(
        strParam('channel'), strParam('external_id'), strParam('customer_name'), (array)(input()['items'] ?? []), $actor
    )],
    'POST order.ship'      => function () use ($app, $actor) {
        $app->orders->ship(intParam('id'), $actor);
        return ['status' => 'shipped'];
    },
    'POST order.cancel'    => fn () => ['status' => $app->orders->cancel(intParam('id'), $actor, strParam('reason'))],

    'POST import.csv'      => function () use ($app, $actor) {
        $f = $_FILES['file'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK) {
            throw new ValidationException('CSV ファイルを選択してください');
        }
        if ($f['size'] > 5 * 1024 * 1024) {
            throw new ValidationException('CSV は 5MB 以下にしてください');
        }
        return $app->imports->importCsv(strParam('channel'), $f['tmp_name'], 'csv:' . $actor);
    },
    'GET import.logs'      => fn () => $app->imports->logs(),

    'GET sync.queue'       => fn () => $app->sync->queue(),
    'POST sync.run'        => fn () => $app->sync->process(),
    'POST sync.retry'      => fn () => ['requeued' => $app->sync->retryFailed()],
];

$handler = $routes["{$method} {$action}"] ?? null;
if ($handler === null) {
    respond(404, ['error' => 'not found']);
}

try {
    respond(200, ['data' => $handler()]);
} catch (AppException $e) {
    respond($e->httpStatus, ['error' => $e->getMessage()]);
} catch (\Throwable $e) {
    error_log((string)$e);
    respond(500, ['error' => 'システムエラーが発生しました。管理者に連絡してください']);
}
