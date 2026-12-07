<?php
declare(strict_types=1);

namespace App;

/**
 * 受注と在庫引当。
 *
 * 状態遷移:
 *   reserved(引当済) --ship--> shipped(出荷済) --cancel--> returned(返品)
 *   reserved(引当済) --cancel--> cancelled(取消)
 *
 * 状態の更新は「UPDATE ... WHERE status = 旧状態」で行い、更新件数が 0 なら
 * 他の処理が先に状態を変えたとみなして中止する。これにより取消の二重実行で
 * 在庫が 2 回戻る、といった事故を防ぐ。
 */
final class OrderService
{
    public const STATUSES = [
        'reserved'  => '引当済',
        'shipped'   => '出荷済',
        'cancelled' => '取消',
        'returned'  => '返品',
    ];

    public function __construct(
        private readonly Database $db,
        private readonly InventoryService $inventory,
        private readonly array $channels,
    ) {}

    /**
     * 受注を登録し在庫を引き当てる。1明細でも在庫不足ならすべてロールバック。
     *
     * @param array<int, array{sku:string, qty:int|string}> $items
     * @throws DuplicateOrderException 同じチャネル・注文番号が登録済み
     * @throws InsufficientStockException
     */
    public function placeOrder(string $channel, string $externalId, ?string $customerName, array $items, string $actor): int
    {
        $externalId = trim($externalId);
        if (!isset($this->channels[$channel])) {
            throw new ValidationException("未登録のチャネルです: {$channel}");
        }
        if ($externalId === '' || mb_strlen($externalId) > 64) {
            throw new ValidationException('注文番号は 1〜64 文字で指定してください');
        }
        $lines = $this->normalizeItems($items);

        try {
            return $this->db->transaction(function (Database $db) use ($channel, $externalId, $customerName, $lines, $actor) {
                $existing = $db->value('SELECT id FROM orders WHERE channel = ? AND external_id = ?', [$channel, $externalId]);
                if ($existing) {
                    throw new DuplicateOrderException("注文 {$channel}:{$externalId} は取込済みです", (int)$existing);
                }

                $now = Database::now();
                $orderId = $db->insert(
                    "INSERT INTO orders (channel, external_id, customer_name, status, created_at, updated_at)
                     VALUES (?, ?, ?, 'reserved', ?, ?)",
                    [$channel, $externalId, $customerName !== null ? trim($customerName) : null, $now, $now]
                );

                foreach ($lines as $productId => $qty) {
                    $db->run('INSERT INTO order_items (order_id, product_id, qty) VALUES (?, ?, ?)', [$orderId, $productId, $qty]);
                    $this->inventory->applyChange($productId, 'reserve', 0, $qty, 'order', $orderId, "受注 {$channel}:{$externalId}", $actor);
                }
                return $orderId;
            });
        } catch (\PDOException $e) {
            // SELECT と INSERT の間に別プロセスが同じ注文を登録した場合の最終防衛線
            if (Database::isUniqueViolation($e)) {
                throw new DuplicateOrderException("注文 {$channel}:{$externalId} は取込済みです");
            }
            throw $e;
        }
    }

    /** 出荷確定：引当分を実在庫から差し引く */
    public function ship(int $orderId, string $actor): void
    {
        $this->db->transaction(function (Database $db) use ($orderId, $actor) {
            $this->transition($orderId, 'reserved', 'shipped');
            foreach ($this->items($orderId) as $it) {
                $this->inventory->applyChange((int)$it['product_id'], 'ship', -(int)$it['qty'], -(int)$it['qty'], 'order', $orderId, '出荷', $actor);
            }
        });
    }

    /**
     * 取消：未出荷なら引当解除、出荷済みなら返品として実在庫へ戻す。
     */
    public function cancel(int $orderId, string $actor, string $reason = ''): string
    {
        return $this->db->transaction(function (Database $db) use ($orderId, $actor, $reason) {
            $order = $this->get($orderId);
            $note  = $reason !== '' ? $reason : null;

            if ($order['status'] === 'reserved') {
                $this->transition($orderId, 'reserved', 'cancelled');
                foreach ($this->items($orderId) as $it) {
                    $this->inventory->applyChange((int)$it['product_id'], 'release', 0, -(int)$it['qty'], 'order', $orderId, $note ?? '受注取消', $actor);
                }
                return 'cancelled';
            }
            if ($order['status'] === 'shipped') {
                $this->transition($orderId, 'shipped', 'returned');
                foreach ($this->items($orderId) as $it) {
                    $this->inventory->applyChange((int)$it['product_id'], 'return', (int)$it['qty'], 0, 'order', $orderId, $note ?? '返品', $actor);
                }
                return 'returned';
            }
            throw new InvalidStateException('この受注は既に「' . self::STATUSES[$order['status']] . '」のため取消できません');
        });
    }

    /** チャネル注文番号で取消（Webhook 用） */
    public function cancelByExternalId(string $channel, string $externalId, string $actor, string $reason = ''): string
    {
        $id = $this->db->value('SELECT id FROM orders WHERE channel = ? AND external_id = ?', [$channel, trim($externalId)]);
        if (!$id) {
            throw new NotFoundException("注文 {$channel}:{$externalId} が見つかりません");
        }
        return $this->cancel((int)$id, $actor, $reason);
    }

    public function get(int $orderId): array
    {
        return $this->db->one('SELECT * FROM orders WHERE id = ?', [$orderId])
            ?? throw new NotFoundException('受注が見つかりません');
    }

    public function items(int $orderId): array
    {
        return $this->db->all(
            'SELECT i.product_id, i.qty, p.sku, p.name
               FROM order_items i JOIN products p ON p.id = i.product_id
              WHERE i.order_id = ? ORDER BY i.product_id',
            [$orderId]
        );
    }

    public function list(?string $status = null, int $limit = 100): array
    {
        $sql = 'SELECT o.*, (SELECT SUM(qty) FROM order_items i WHERE i.order_id = o.id) AS total_qty FROM orders o';
        $params = [];
        if ($status !== null && $status !== '') {
            $sql .= ' WHERE o.status = ?';
            $params[] = $status;
        }
        $sql .= ' ORDER BY o.id DESC LIMIT ' . max(1, min(500, $limit));
        $orders = $this->db->all($sql, $params);
        foreach ($orders as &$o) {
            $o['items'] = $this->items((int)$o['id']);
        }
        return $orders;
    }

    // ------------------------------------------------------------------

    private function transition(int $orderId, string $from, string $to): void
    {
        $n = $this->db->run(
            'UPDATE orders SET status = ?, updated_at = ? WHERE id = ? AND status = ?',
            [$to, Database::now(), $orderId, $from]
        )->rowCount();

        if ($n !== 1) {
            $order = $this->get($orderId);
            throw new InvalidStateException(
                '受注の状態が「' . (self::STATUSES[$order['status']] ?? $order['status']) . '」のため処理できません'
            );
        }
    }

    /**
     * 明細を検証し product_id => 数量 にまとめる。
     * 同一 SKU の重複行は合算し、product_id 昇順で並べる
     * （複数受注が同時に処理されてもロック順序が一定になりデッドロックを避けられる）。
     *
     * @return array<int,int>
     */
    private function normalizeItems(array $items): array
    {
        if ($items === []) {
            throw new ValidationException('明細がありません');
        }
        $lines = [];
        foreach ($items as $i => $it) {
            $sku = trim((string)($it['sku'] ?? ''));
            $qty = filter_var($it['qty'] ?? null, FILTER_VALIDATE_INT);
            if ($sku === '') {
                throw new ValidationException('明細' . ($i + 1) . ': SKU が空です');
            }
            if ($qty === false || $qty <= 0) {
                throw new ValidationException("明細" . ($i + 1) . ": 数量が不正です（{$sku}）");
            }
            $p = $this->inventory->findProductBySku($sku)
                ?? throw new ValidationException("未登録の SKU です: {$sku}");
            $pid = (int)$p['id'];
            $lines[$pid] = ($lines[$pid] ?? 0) + $qty;
        }
        ksort($lines);
        return $lines;
    }
}
