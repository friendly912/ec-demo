<?php
/**
 * 在庫同期ワーカー（cron で 1 分毎に実行）
 *   * * * * * php /path/to/bin/sync_worker.php >> /path/to/storage/sync.log 2>&1
 *
 * 多重起動しても SyncService 側で行単位に確保するため二重送信は起きないが、
 * 無駄な起動を避けるためファイルロックも取る。
 */
declare(strict_types=1);

$config = require __DIR__ . '/../src/bootstrap.php';

$lockFile = __DIR__ . '/../storage/sync_worker.lock';
$lock = fopen($lockFile, 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0); // 前回の実行がまだ続いている
}

$app   = new App\App($config);
$stats = $app->sync->process(500);
printf("[%s] done=%d retry=%d failed=%d\n", date('Y-m-d H:i:s'), $stats['done'], $stats['retry'], $stats['failed']);

// 在庫と入出庫履歴の突合（不一致があれば標準エラーに出力 → cron のメール通知等で検知）
foreach ($app->inventory->verifyIntegrity() as $r) {
    fwrite(STDERR, "INTEGRITY MISMATCH {$r['sku']}: stock={$r['on_hand']}/{$r['reserved']} ledger={$r['ledger_on_hand']}/{$r['ledger_reserved']}\n");
}
