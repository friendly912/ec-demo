<?php
/**
 * テーブル作成（＋任意でデモデータ投入）
 *   php bin/migrate.php          テーブル作成のみ
 *   php bin/migrate.php --seed   デモ用の商品・受注を投入
 */
declare(strict_types=1);

$config = require __DIR__ . '/../src/bootstrap.php';

if (str_starts_with($config['db']['dsn'], 'sqlite:')) {
    @mkdir(dirname(substr($config['db']['dsn'], 7)), 0775, true);
}

$app = new App\App($config);
$app->migrate();
echo "migrated ({$app->db->driver})\n";

if (in_array('--seed', $argv, true)) {
    if ((int)$app->db->value('SELECT COUNT(*) FROM products') > 0) {
        echo "products already exist; seed skipped\n";
        exit(0);
    }
    $actor = 'seed';
    $products = [
        ['TS-WHT-M',  'Tシャツ ホワイト M',        10, 40],
        ['TS-WHT-L',  'Tシャツ ホワイト L',        10, 25],
        ['TS-BLK-M',  'Tシャツ ブラック M',        10, 12],
        ['MUG-001',   'ロゴ入りマグカップ',          5, 30],
        ['BAG-TOTE',  'キャンバストートバッグ',      5,  6],
        ['CAP-NVY',   'ベースボールキャップ ネイビー', 3,  0],
    ];
    foreach ($products as [$sku, $name, $safety, $qty]) {
        $app->inventory->createProduct($sku, $name, $safety, $qty, $actor);
    }

    $app->orders->placeOrder('own_site', 'OS-10001', '山田 太郎', [['sku' => 'TS-WHT-M', 'qty' => 2], ['sku' => 'MUG-001', 'qty' => 1]], $actor);
    $app->orders->placeOrder('mall_a',   'MA-55501', '佐藤 花子', [['sku' => 'TS-BLK-M', 'qty' => 3]], $actor);
    $id = $app->orders->placeOrder('mall_b', 'MB-90001', '鈴木 一郎', [['sku' => 'BAG-TOTE', 'qty' => 1]], $actor);
    $app->orders->ship($id, $actor);
    $id = $app->orders->placeOrder('mall_a', 'MA-55502', '高橋 次郎', [['sku' => 'TS-WHT-L', 'qty' => 1]], $actor);
    $app->orders->cancel($id, $actor, 'お客様都合キャンセル');

    $app->sync->process();
    echo "seeded demo data\n";
}
