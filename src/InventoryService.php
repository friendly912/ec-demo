<?php
declare(strict_types=1);

namespace App;

/**
 * 在庫の増減を一手に引き受けるサービス。
 *
 * 在庫数を変更する処理は必ず applyChange() を通す。これにより
 *   1. 行ロック → 2. 整合性チェック → 3. 更新 → 4. 入出庫履歴の記録 → 5. 同期キュー登録
 * が常に同じ順序・同じトランザクションで行われ、「在庫は変わったが履歴が無い」
 * 「履歴はあるがモールへ通知されていない」といった不整合が起きない。
 */
final class InventoryService
{
    public const TYPES = [
        'inbound' => '入庫',
        'adjust'  => '棚卸調整',
        'reserve' => '引当',
        'release' => '引当解除',
        'ship'    => '出荷',
        'return'  => '返品入庫',
    ];

    public function __construct(
        private readonly Database $db,
        private readonly array $channels,
    ) {}

    // ------------------------------------------------------------------
    // 商品
    // ------------------------------------------------------------------

    public function createProduct(string $sku, string $name, int $safetyStock, int $initialQty, string $actor): int
    {
        $sku  = trim($sku);
        $name = trim($name);
        if ($sku === '' || !preg_match('/^[A-Za-z0-9_\-\.]{1,64}$/', $sku)) {
            throw new ValidationException('SKU は半角英数字・記号(-_.)で 1〜64 文字で入力してください');
        }
        if ($name === '') {
            throw new ValidationException('商品名を入力してください');
        }
        if ($safetyStock < 0 || $initialQty < 0) {
            throw new ValidationException('数量に負の値は指定できません');
        }

        return $this->db->transaction(function (Database $db) use ($sku, $name, $safetyStock, $initialQty, $actor) {
            $now = Database::now();
            try {
                $id = $db->insert(
                    'INSERT INTO products (sku, name, safety_stock, created_at, updated_at) VALUES (?, ?, ?, ?, ?)',
                    [$sku, $name, $safetyStock, $now, $now]
                );
            } catch (\PDOException $e) {
                if (Database::isUniqueViolation($e)) {
                    throw new ValidationException("SKU「{$sku}」は既に登録されています");
                }
                throw $e;
            }
            $db->run('INSERT INTO stocks (product_id, on_hand, reserved, updated_at) VALUES (?, 0, 0, ?)', [$id, $now]);

            if ($initialQty > 0) {
                $this->applyChange($id, 'inbound', $initialQty, 0, null, null, '初期在庫', $actor);
            } else {
                $this->enqueueSync($id);
            }
            return $id;
        });
    }

    public function findProductBySku(string $sku): ?array
    {
        return $this->db->one('SELECT * FROM products WHERE sku = ?', [trim($sku)]);
    }

    /** 商品一覧（在庫・有効在庫・アラート付き） */
    public function listProducts(string $keyword = ''): array
    {
        $sql = 'SELECT p.id, p.sku, p.name, p.safety_stock, s.on_hand, s.reserved,
                       (s.on_hand - s.reserved) AS available, s.updated_at
                  FROM products p JOIN stocks s ON s.product_id = p.id';
        $params = [];
        if ($keyword !== '') {
            $sql .= ' WHERE p.sku LIKE ? OR p.name LIKE ?';
            $params = ["%{$keyword}%", "%{$keyword}%"];
        }
        $sql .= ' ORDER BY p.sku';

        return array_map(static function (array $r) {
            foreach (['id', 'safety_stock', 'on_hand', 'reserved', 'available'] as $k) {
                $r[$k] = (int)$r[$k];
            }
            $r['low_stock'] = $r['available'] <= $r['safety_stock'];
            return $r;
        }, $this->db->all($sql, $params));
    }

    // ------------------------------------------------------------------
    // 在庫操作（画面から行うもの）
    // ------------------------------------------------------------------

    /** 入庫（仕入・生産完了など） */
    public function inbound(int $productId, int $qty, string $note, string $actor): array
    {
        if ($qty <= 0) {
            throw new ValidationException('入庫数は 1 以上を指定してください');
        }
        return $this->db->transaction(
            fn () => $this->applyChange($productId, 'inbound', $qty, 0, null, null, $note, $actor)
        );
    }

    /**
     * 棚卸調整：実棚数を入力し、差分を履歴に残す。
     * 引当済み数を下回る実棚数は「出荷できない受注が発生する」ためエラーにする。
     */
    public function adjust(int $productId, int $actualQty, string $note, string $actor): array
    {
        if ($actualQty < 0) {
            throw new ValidationException('実棚数に負の値は指定できません');
        }
        if (trim($note) === '') {
            throw new ValidationException('棚卸調整には理由（メモ）の入力が必要です');
        }
        return $this->db->transaction(function (Database $db) use ($productId, $actualQty, $note, $actor) {
            $row = $db->lockStockRow($productId) ?? throw new NotFoundException('商品が見つかりません');
            if ($actualQty < (int)$row['reserved']) {
                throw new InvalidStateException(
                    "実棚数({$actualQty})が引当済み数({$row['reserved']})を下回っています。先に受注の取消・調整を行ってください"
                );
            }
            $delta = $actualQty - (int)$row['on_hand'];
            if ($delta === 0) {
                return $this->stockSnapshot($productId);
            }
            return $this->applyChange($productId, 'adjust', $delta, 0, null, null, $note, $actor);
        });
    }

    // ------------------------------------------------------------------
    // 在庫変更の唯一の入口
    // ------------------------------------------------------------------

    /**
     * 在庫を変更し、履歴と同期キューを記録する。必ずトランザクション内で呼ぶ。
     *
     * @return array 変更後の在庫 {product_id, on_hand, reserved, available}
     */
    public function applyChange(
        int $productId,
        string $type,
        int $deltaOnHand,
        int $deltaReserved,
        ?string $refType,
        ?int $refId,
        ?string $note,
        string $actor,
    ): array {
        if (!$this->db->inTransaction()) {
            throw new \LogicException('applyChange() はトランザクション内で呼び出してください');
        }
        if (!isset(self::TYPES[$type])) {
            throw new \InvalidArgumentException("Unknown movement type: {$type}");
        }

        $row = $this->db->lockStockRow($productId) ?? throw new NotFoundException('商品が見つかりません');
        $onHand   = (int)$row['on_hand'] + $deltaOnHand;
        $reserved = (int)$row['reserved'] + $deltaReserved;

        if ($type === 'reserve' && $onHand - $reserved < 0) {
            $p = $this->db->one('SELECT sku, name FROM products WHERE id = ?', [$productId]);
            $available = (int)$row['on_hand'] - (int)$row['reserved'];
            throw new InsufficientStockException(
                "在庫不足: {$p['sku']}（{$p['name']}）有効在庫 {$available} / 必要数 {$deltaReserved}",
                $p['sku']
            );
        }
        if ($onHand < 0 || $reserved < 0 || $reserved > $onHand) {
            throw new InvalidStateException(
                "在庫の整合性エラー（実在庫 {$onHand} / 引当 {$reserved}）。処理を中止しました"
            );
        }

        $now = Database::now();
        $this->db->run(
            'UPDATE stocks SET on_hand = ?, reserved = ?, updated_at = ? WHERE product_id = ?',
            [$onHand, $reserved, $now, $productId]
        );
        $this->db->run(
            'INSERT INTO stock_movements
                (product_id, type, delta_on_hand, delta_reserved, on_hand_after, reserved_after,
                 ref_type, ref_id, note, actor, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$productId, $type, $deltaOnHand, $deltaReserved, $onHand, $reserved,
             $refType, $refId, $note, $actor, $now]
        );

        // 有効在庫（= チャネルに公開する数）が変わる場合のみ通知
        if ($deltaOnHand - $deltaReserved !== 0) {
            $this->enqueueSync($productId);
        }

        return ['product_id' => $productId, 'on_hand' => $onHand, 'reserved' => $reserved, 'available' => $onHand - $reserved];
    }

    /**
     * 各チャネルへの在庫通知をキューに積む。
     * 同じ商品・チャネルで未処理(pending)の行があれば積まない：
     * 送信時点の最新在庫を読んで送るので、古い数値が後から送られることはない。
     */
    public function enqueueSync(int $productId): void
    {
        $now = Database::now();
        foreach (array_keys($this->channels) as $channel) {
            $exists = $this->db->value(
                "SELECT 1 FROM sync_queue WHERE product_id = ? AND channel = ? AND status = 'pending'",
                [$productId, $channel]
            );
            if (!$exists) {
                $this->db->run(
                    "INSERT INTO sync_queue (product_id, channel, status, created_at) VALUES (?, ?, 'pending', ?)",
                    [$productId, $channel, $now]
                );
            }
        }
    }

    public function stockSnapshot(int $productId): array
    {
        $r = $this->db->one('SELECT product_id, on_hand, reserved FROM stocks WHERE product_id = ?', [$productId])
            ?? throw new NotFoundException('商品が見つかりません');
        $r = array_map('intval', $r);
        $r['available'] = $r['on_hand'] - $r['reserved'];
        return $r;
    }

    public function movements(?int $productId, int $limit = 100): array
    {
        $sql = 'SELECT m.*, p.sku, p.name FROM stock_movements m JOIN products p ON p.id = m.product_id';
        $params = [];
        if ($productId) {
            $sql .= ' WHERE m.product_id = ?';
            $params[] = $productId;
        }
        $sql .= ' ORDER BY m.id DESC LIMIT ' . max(1, min(500, $limit));
        return $this->db->all($sql, $params);
    }

    /**
     * 整合性チェック：入出庫履歴を合算した値と現在の在庫が一致するかを検証する。
     * 不一致の商品を返す（正常なら空配列）。夜間バッチや障害調査で使用。
     */
    public function verifyIntegrity(): array
    {
        return $this->db->all(
            'SELECT p.sku, s.on_hand, s.reserved,
                    COALESCE(SUM(m.delta_on_hand), 0)  AS ledger_on_hand,
                    COALESCE(SUM(m.delta_reserved), 0) AS ledger_reserved
               FROM products p
               JOIN stocks s ON s.product_id = p.id
               LEFT JOIN stock_movements m ON m.product_id = p.id
              GROUP BY p.id, p.sku, s.on_hand, s.reserved
             HAVING s.on_hand <> COALESCE(SUM(m.delta_on_hand), 0)
                 OR s.reserved <> COALESCE(SUM(m.delta_reserved), 0)'
        );
    }
}
