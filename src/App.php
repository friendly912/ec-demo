<?php
declare(strict_types=1);

namespace App;

/** サービスの組み立て（簡易 DI コンテナ） */
final class App
{
    public readonly Database $db;
    public readonly InventoryService $inventory;
    public readonly OrderService $orders;
    public readonly ImportService $imports;
    public readonly SyncService $sync;

    public function __construct(public readonly array $config, ?callable $syncSender = null)
    {
        $channels        = $config['channels'];
        $this->db        = new Database($config['db']);
        $this->inventory = new InventoryService($this->db, $channels);
        $this->orders    = new OrderService($this->db, $this->inventory, $channels);
        $this->imports   = new ImportService($this->db, $this->orders, $channels);
        $this->sync      = new SyncService($this->db, $channels, (int)($config['sync_max_attempts'] ?? 5), $syncSender);
    }

    /** スキーマ作成（既存テーブルは変更しない） */
    public function migrate(): void
    {
        $file = __DIR__ . '/../database/schema.' . ($this->db->driver === 'mysql' ? 'mysql' : 'sqlite') . '.sql';
        $sql  = (string)file_get_contents($file);
        // コメント行を除去してから ; で分割
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
            $this->db->pdo()->exec($stmt);
        }
    }
}
