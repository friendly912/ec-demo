<?php
declare(strict_types=1);

namespace App;

/**
 * 在庫自動更新：同期キューを処理し、各チャネルへ「現在の有効在庫数」を送信する。
 *
 * - cron で bin/sync_worker.php を 1 分毎に実行する想定（画面からの手動実行も可）
 * - 送信値はキュー登録時ではなく「送信直前」に DB から読む → 古い値で上書きしない
 * - 1 行ずつ pending → processing に更新して確保するので、ワーカーが重複起動しても二重送信しない
 * - 失敗時は attempts を加算して再試行。上限に達したら failed として画面に表示
 * - endpoint 未設定のチャネルは送信をシミュレートする（デモ・検証環境用）
 */
final class SyncService
{
    /** @var callable(string $url, array $payload, string $secret):void */
    private $sender;

    public function __construct(
        private readonly Database $db,
        private readonly array $channels,
        private readonly int $maxAttempts = 5,
        ?callable $sender = null,
    ) {
        $this->sender = $sender ?? $this->httpPost(...);
    }

    /** @return array{done:int, retry:int, failed:int} */
    public function process(int $limit = 100): array
    {
        $stats = ['done' => 0, 'retry' => 0, 'failed' => 0];
        $ids = $this->db->all(
            "SELECT id FROM sync_queue WHERE status = 'pending' ORDER BY id LIMIT " . max(1, min(1000, $limit))
        );

        foreach ($ids as ['id' => $id]) {
            // 確保（他ワーカーが先に取っていれば 0 件）
            $claimed = $this->db->run(
                "UPDATE sync_queue SET status = 'processing', attempts = attempts + 1 WHERE id = ? AND status = 'pending'",
                [$id]
            )->rowCount();
            if ($claimed !== 1) {
                continue;
            }

            $job = $this->db->one(
                'SELECT q.*, p.sku, (s.on_hand - s.reserved) AS available
                   FROM sync_queue q
                   JOIN products p ON p.id = q.product_id
                   JOIN stocks s   ON s.product_id = q.product_id
                  WHERE q.id = ?',
                [$id]
            );
            $channel = $this->channels[$job['channel']] ?? null;

            try {
                if ($channel === null) {
                    throw new \RuntimeException("チャネル設定がありません: {$job['channel']}");
                }
                $available = max(0, (int)$job['available']);
                if (!empty($channel['endpoint'])) {
                    ($this->sender)($channel['endpoint'], ['sku' => $job['sku'], 'available' => $available], (string)$channel['secret']);
                }
                $this->db->run(
                    "UPDATE sync_queue SET status = 'done', sent_quantity = ?, last_error = NULL, processed_at = ? WHERE id = ?",
                    [$available, Database::now(), $id]
                );
                $stats['done']++;
            } catch (\Throwable $e) {
                $final = (int)$job['attempts'] >= $this->maxAttempts;
                // 再試行待ちの間に新しい pending が積まれていれば、そちらに任せる
                $newer = $this->db->value(
                    "SELECT 1 FROM sync_queue WHERE product_id = ? AND channel = ? AND status = 'pending' AND id > ?",
                    [$job['product_id'], $job['channel'], $id]
                );
                $next = $final ? 'failed' : ($newer ? 'superseded' : 'pending');
                $this->db->run(
                    'UPDATE sync_queue SET status = ?, last_error = ?, processed_at = ? WHERE id = ?',
                    [$next, mb_substr($e->getMessage(), 0, 500), Database::now(), $id]
                );
                $stats[$final ? 'failed' : 'retry']++;
            }
        }
        return $stats;
    }

    /** 失敗した同期を再試行対象に戻す */
    public function retryFailed(): int
    {
        return $this->db->run("UPDATE sync_queue SET status = 'pending', attempts = 0 WHERE status = 'failed'")->rowCount();
    }

    public function queue(int $limit = 100): array
    {
        return $this->db->all(
            'SELECT q.id, q.channel, q.status, q.attempts, q.last_error, q.sent_quantity, q.created_at, q.processed_at, p.sku
               FROM sync_queue q JOIN products p ON p.id = q.product_id
              ORDER BY q.id DESC LIMIT ' . max(1, min(500, $limit))
        );
    }

    public function counts(): array
    {
        $rows = $this->db->all('SELECT status, COUNT(*) AS n FROM sync_queue GROUP BY status');
        return array_column($rows, 'n', 'status');
    }

    /** チャネルの在庫更新 API へ POST（署名ヘッダ付き） */
    private function httpPost(string $url, array $payload, string $secret): void
    {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $ctx = stream_context_create(['http' => [
            'method'        => 'POST',
            'header'        => "Content-Type: application/json\r\nX-Signature: " . hash_hmac('sha256', $body, $secret) . "\r\n",
            'content'       => $body,
            'timeout'       => 10,
            'ignore_errors' => true,
        ]]);
        $res = @file_get_contents($url, false, $ctx);
        $statusLine = $http_response_header[0] ?? '';
        if ($res === false || !preg_match('#^HTTP/\S+\s+2\d\d#', $statusLine)) {
            throw new \RuntimeException('送信失敗: ' . ($statusLine ?: '接続できません'));
        }
    }
}
