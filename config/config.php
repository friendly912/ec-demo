<?php
/**
 * アプリケーション設定
 *
 * 本番環境では config.local.php を作成して上書きしてください（Git管理外推奨）。
 */
$config = [
    // ---- データベース ----
    // SQLite（デモ・検証用）
    'db' => [
        'dsn'      => 'sqlite:' . __DIR__ . '/../storage/inventory.sqlite',
        'user'     => null,
        'password' => null,
    ],
    // MySQL を使う場合の例:
    // 'db' => [
    //     'dsn'      => 'mysql:host=localhost;dbname=inventory;charset=utf8mb4',
    //     'user'     => 'inventory',
    //     'password' => 'secret',
    // ],

    // ---- 販売チャネル（ECモール・自社サイト等） ----
    // secret   : Webhook 署名検証用の共有シークレット（HMAC-SHA256）
    // endpoint : 在庫数を通知する先の URL。null の場合は送信をシミュレートしてログのみ記録
    'channels' => [
        'own_site' => ['name' => '自社EC',   'secret' => 'change-me-own-site', 'endpoint' => null],
        'mall_a'   => ['name' => 'モールA',  'secret' => 'change-me-mall-a',   'endpoint' => null],
        'mall_b'   => ['name' => 'モールB',  'secret' => 'change-me-mall-b',   'endpoint' => null],
    ],

    // 在庫同期キューの最大リトライ回数
    'sync_max_attempts' => 5,

    'timezone' => 'Asia/Tokyo',
];

$local = __DIR__ . '/config.local.php';
if (is_file($local)) {
    $config = array_replace_recursive($config, require $local);
}

return $config;
