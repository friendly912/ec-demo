<?php
/**
 * 業務ルールのテスト（外部ライブラリ不要）
 *   php tests/run.php
 */
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\App;
use App\DuplicateOrderException;
use App\InsufficientStockException;
use App\InvalidStateException;

$passed = 0;
$failed = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        $passed++;
        echo "  ok   {$name}\n";
    } catch (\Throwable $e) {
        $failed++;
        echo "  FAIL {$name}\n       " . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
}

function eq(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException(($msg ? "{$msg}: " : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function throws(string $class, callable $fn): void
{
    try {
        $fn();
    } catch (\Throwable $e) {
        if ($e instanceof $class) {
            return;
        }
        throw new \RuntimeException("expected {$class}, got " . get_class($e) . ': ' . $e->getMessage());
    }
    throw new \RuntimeException("expected {$class}, nothing thrown");
}

/** テストごとに新しい DB ファイルを用意 */
function freshApp(?callable $sender = null): App
{
    $path = sys_get_temp_dir() . '/inventory_test_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '.sqlite';
    $config = [
        'db'       => ['dsn' => "sqlite:{$path}", 'user' => null, 'password' => null],
        'channels' => [
            'shop'  => ['name' => 'Shop',  'secret' => 's3cret', 'endpoint' => 'https://example.invalid/shop'],
            'mall'  => ['name' => 'Mall',  'secret' => 'm4ll',   'endpoint' => null],
        ],
        'sync_max_attempts' => 3,
    ];
    $app = new App($config, $sender ?? static function (): void {});
    $app->migrate();
    $GLOBALS['tempDbs'][] = $path;
    return $app;
}

function stock(App $app, string $sku): array
{
    return $app->inventory->stockSnapshot((int)$app->inventory->findProductBySku($sku)['id']);
}

echo "在庫・受注\n";

test('受注で引当され、有効在庫が減る', function () {
    $app = freshApp();
    $app->inventory->createProduct('A', '商品A', 0, 10, 't');
    $app->orders->placeOrder('shop', 'O1', null, [['sku' => 'A', 'qty' => 3]], 't');
    eq(['product_id' => 1, 'on_hand' => 10, 'reserved' => 3, 'available' => 7], stock($app, 'A'));
});

test('在庫不足の明細が1つでもあれば受注全体をロールバック', function () {
    $app = freshApp();
    $app->inventory->createProduct('A', '商品A', 0, 10, 't');
    $app->inventory->createProduct('B', '商品B', 0, 1, 't');
    throws(InsufficientStockException::class, fn () =>
        $app->orders->placeOrder('shop', 'O1', null, [['sku' => 'A', 'qty' => 2], ['sku' => 'B', 'qty' => 2]], 't'));
    eq(0, stock($app, 'A')['reserved'], 'A の引当は戻っている');
    eq(0, (int)$app->db->value('SELECT COUNT(*) FROM orders'), '受注は作られていない');
});

test('同一SKUの複数行は合算して引当', function () {
    $app = freshApp();
    $app->inventory->createProduct('A', '商品A', 0, 5, 't');
    throws(InsufficientStockException::class, fn () =>
        $app->orders->placeOrder('shop', 'O1', null, [['sku' => 'A', 'qty' => 3], ['sku' => 'A', 'qty' => 3]], 't'));
    $app->orders->placeOrder('shop', 'O2', null, [['sku' => 'A', 'qty' => 2], ['sku' => 'A', 'qty' => 3]], 't');
    eq(0, stock($app, 'A')['available']);
});

test('同じ注文の二重取込は拒否され、在庫は1回分だけ引当', function () {
    $app = freshApp();
    $app->inventory->createProduct('A', '商品A', 0, 10, 't');
    $app->orders->placeOrder('shop', 'O1', null, [['sku' => 'A', 'qty' => 2]], 't');
    throws(DuplicateOrderException::class, fn () => $app->orders->placeOrder('shop', 'O1', null, [['sku' => 'A', 'qty' => 2]], 't'));
    eq(2, stock($app, 'A')['reserved']);
    // 別チャネルなら同じ注文番号でも別注文
    $app->orders->placeOrder('mall', 'O1', null, [['sku' => 'A', 'qty' => 1]], 't');
    eq(3, stock($app, 'A')['reserved']);
});

test('出荷で実在庫と引当が同時に減る', function () {
    $app = freshApp();
    $app->inventory->createProduct('A', '商品A', 0, 10, 't');
    $id = $app->orders->placeOrder('shop', 'O1', null, [['sku' => 'A', 'qty' => 4]], 't');
    $app->orders->ship($id, 't');
    eq(['product_id' => 1, 'on_hand' => 6, 'reserved' => 0, 'available' => 6], stock($app, 'A'));
    throws(InvalidStateException::class, fn () => $app->orders->ship($id, 't'));
    eq(6, stock($app, 'A')['on_hand'], '二重出荷で減らない');
});

test('未出荷の取消は引当解除、二重取消しても在庫は1回だけ戻る', function () {
    $app = freshApp();
    $app->inventory->createProduct('A', '商品A', 0, 10, 't');
    $id = $app->orders->placeOrder('shop', 'O1', null, [['sku' => 'A', 'qty' => 4]], 't');
    eq('cancelled', $app->orders->cancel($id, 't'));
    throws(InvalidStateException::class, fn () => $app->orders->cancel($id, 't'));
    eq(['product_id' => 1, 'on_hand' => 10, 'reserved' => 0, 'available' => 10], stock($app, 'A'));
});

test('出荷後の取消は返品として実在庫に戻る', function () {
    $app = freshApp();
    $app->inventory->createProduct('A', '商品A', 0, 10, 't');
    $id = $app->orders->placeOrder('shop', 'O1', null, [['sku' => 'A', 'qty' => 4]], 't');
    $app->orders->ship($id, 't');
    eq('returned', $app->orders->cancel($id, 't'));
    eq(10, stock($app, 'A')['on_hand']);
});

test('棚卸で引当済み数を下回る実棚数は拒否', function () {
    $app = freshApp();
    $app->inventory->createProduct('A', '商品A', 0, 10, 't');
    $app->orders->placeOrder('shop', 'O1', null, [['sku' => 'A', 'qty' => 6]], 't');
    throws(InvalidStateException::class, fn () => $app->inventory->adjust(1, 5, '数え直し', 't'));
    $app->inventory->adjust(1, 8, '破損2', 't');
    eq(['product_id' => 1, 'on_hand' => 8, 'reserved' => 6, 'available' => 2], stock($app, 'A'));
});

test('すべての操作後、在庫と入出庫履歴の合計が一致する', function () {
    $app = freshApp();
    $app->inventory->createProduct('A', '商品A', 0, 10, 't');
    $app->inventory->inbound(1, 5, '仕入', 't');
    $o1 = $app->orders->placeOrder('shop', 'O1', null, [['sku' => 'A', 'qty' => 3]], 't');
    $o2 = $app->orders->placeOrder('shop', 'O2', null, [['sku' => 'A', 'qty' => 2]], 't');
    $app->orders->ship($o1, 't');
    $app->orders->cancel($o2, 't');
    $app->orders->cancel($o1, 't');
    $app->inventory->adjust(1, 14, '紛失1', 't');
    eq([], $app->inventory->verifyIntegrity());
    eq(8, count($app->inventory->movements(1)));
});

echo "\n外部取込\n";

test('Webhook: 署名不正は 401、在庫は変わらない', function () {
    $app = freshApp();
    $app->inventory->createProduct('A', '商品A', 0, 10, 't');
    $body = json_encode(['event' => 'order.created', 'external_id' => 'W1', 'items' => [['sku' => 'A', 'qty' => 1]]]);
    eq(401, $app->imports->handleWebhook('shop', $body, 'bad')['status']);
    eq(0, stock($app, 'A')['reserved']);
});

test('Webhook: 作成 → 再送は duplicate → 取消', function () {
    $app = freshApp();
    $app->inventory->createProduct('A', '商品A', 0, 10, 't');
    $body = json_encode(['event' => 'order.created', 'external_id' => 'W1', 'items' => [['sku' => 'A', 'qty' => 2]]]);
    $sig  = hash_hmac('sha256', $body, 's3cret');
    eq(201, $app->imports->handleWebhook('shop', $body, $sig)['status']);
    $r = $app->imports->handleWebhook('shop', $body, $sig);
    eq([200, 'duplicate'], [$r['status'], $r['body']['result']]);
    eq(2, stock($app, 'A')['reserved']);

    $cancel = json_encode(['event' => 'order.cancelled', 'external_id' => 'W1']);
    eq(200, $app->imports->handleWebhook('shop', $cancel, hash_hmac('sha256', $cancel, 's3cret'))['status']);
    eq(0, stock($app, 'A')['reserved']);
    eq(3, (int)$app->db->value('SELECT COUNT(*) FROM import_logs'));
});

test('CSV: Shift_JIS・複数行注文・重複・エラーを注文単位で処理', function () {
    $app = freshApp();
    $app->inventory->createProduct('A', '商品A', 0, 10, 't');
    $app->inventory->createProduct('B', '商品B', 0, 1, 't');
    $csv = "注文番号,購入者名,SKU,数量\nC1,山田,A,2\nC1,山田,B,1\nC2,佐藤,B,5\nC3,鈴木,ZZZ,1\n\n";
    $file = tempnam(sys_get_temp_dir(), 'csv');
    file_put_contents($file, mb_convert_encoding($csv, 'SJIS-win', 'UTF-8'));

    $r = $app->imports->importCsv('shop', $file, 't');
    eq([1, 0, 2], [$r['ok'], $r['duplicate'], $r['error']]);
    eq('山田', $app->db->value("SELECT customer_name FROM orders WHERE external_id = 'C1'"));

    $r = $app->imports->importCsv('shop', $file, 't'); // 同じファイルを再取込
    eq([0, 1, 2], [$r['ok'], $r['duplicate'], $r['error']]);
    eq(2, stock($app, 'A')['reserved']);
    unlink($file);
});

echo "\n在庫同期\n";

test('在庫変動で同期キュー登録、未処理分は1件にまとまる', function () {
    $app = freshApp();
    $app->inventory->createProduct('A', '商品A', 0, 10, 't');
    $app->inventory->inbound(1, 1, '', 't');
    $app->orders->placeOrder('shop', 'O1', null, [['sku' => 'A', 'qty' => 1]], 't');
    eq(2, (int)$app->db->value("SELECT COUNT(*) FROM sync_queue WHERE status = 'pending'"), 'チャネル数分のみ');
});

test('送信時点の最新の有効在庫を送る', function () {
    $sent = [];
    $app = freshApp(function (string $url, array $payload) use (&$sent) { $sent[] = $payload; });
    $app->inventory->createProduct('A', '商品A', 0, 10, 't');
    $app->orders->placeOrder('shop', 'O1', null, [['sku' => 'A', 'qty' => 4]], 't');
    eq(['done' => 2, 'retry' => 0, 'failed' => 0], $app->sync->process());
    eq([['sku' => 'A', 'available' => 6]], $sent, 'endpoint 設定済みの shop にだけ送信');
});

test('送信失敗はリトライし、上限で failed。再試行で復旧', function () {
    $fail = true;
    $app = freshApp(function () use (&$fail) { if ($fail) throw new \RuntimeException('HTTP 503'); });
    $app->inventory->createProduct('A', '商品A', 0, 10, 't');
    eq(['done' => 1, 'retry' => 1, 'failed' => 0], $app->sync->process());
    $app->sync->process();
    eq(['done' => 0, 'retry' => 0, 'failed' => 1], $app->sync->process());
    $fail = false;
    eq(1, $app->sync->retryFailed());
    eq(['done' => 1, 'retry' => 0, 'failed' => 0], $app->sync->process());
});

echo "\n同時実行\n";

test('複数プロセスが同時に受注しても在庫数を超えて引当しない', function () {
    if (!function_exists('pcntl_fork')) {
        echo "       (pcntl 拡張が無いためスキップ)\n";
        return;
    }
    $app = freshApp();
    $app->inventory->createProduct('A', '商品A', 0, 5, 't');
    $config = $app->config;
    $app = null; // SQLite の接続を fork 前に閉じる（接続を子プロセスへ引き継がない）
    $workers = 12;
    $pids = [];
    for ($i = 0; $i < $workers; $i++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            // 子プロセス：独自の接続で 1 個ずつ注文
            $child = new App($config);
            try {
                $child->orders->placeOrder('shop', "P{$i}", null, [['sku' => 'A', 'qty' => 1]], 'race');
                exit(0);
            } catch (InsufficientStockException) {
                exit(1);
            } catch (\Throwable $e) {
                fwrite(STDERR, $e->getMessage() . "\n");
                exit(2);
            }
        }
        $pids[] = $pid;
    }
    $codes = [];
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
        $codes[] = pcntl_wexitstatus($status);
    }
    sort($codes);
    $app = new App($config);
    eq(array_merge(array_fill(0, 5, 0), array_fill(0, $workers - 5, 1)), $codes, '成功5件・在庫不足7件');
    eq(['product_id' => 1, 'on_hand' => 5, 'reserved' => 5, 'available' => 0], stock($app, 'A'));
    eq([], $app->inventory->verifyIntegrity());
});

foreach ($GLOBALS['tempDbs'] ?? [] as $path) {
    array_map('unlink', glob($path . '*'));
}

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
