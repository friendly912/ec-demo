<?php
declare(strict_types=1);

namespace App;

/**
 * 外部（ECモール・自社サイト）からの注文取込。
 *
 * - Webhook: HMAC-SHA256 署名を検証した上で注文作成／取消を受け付ける
 * - CSV    : モールの注文CSVを一括取込（1注文ずつ独立したトランザクション）
 *
 * いずれも処理結果を import_logs に残し、「なぜ在庫が合わないか」を後から追跡できるようにする。
 * 同じ注文を再送された場合は 'duplicate' として正常応答する（冪等）。
 */
final class ImportService
{
    public function __construct(
        private readonly Database $db,
        private readonly OrderService $orders,
        private readonly array $channels,
    ) {}

    /**
     * @return array{status:int, body:array}
     */
    public function handleWebhook(string $channel, string $rawBody, string $signature): array
    {
        if (!isset($this->channels[$channel])) {
            return ['status' => 404, 'body' => ['error' => 'unknown channel']];
        }
        $expected = hash_hmac('sha256', $rawBody, (string)$this->channels[$channel]['secret']);
        if (!hash_equals($expected, strtolower(trim($signature)))) {
            $this->log('webhook', $channel, null, 'error', '署名検証に失敗しました', $rawBody);
            return ['status' => 401, 'body' => ['error' => 'invalid signature']];
        }

        $data = json_decode($rawBody, true);
        if (!is_array($data) || empty($data['external_id']) || empty($data['event'])) {
            $this->log('webhook', $channel, null, 'error', 'JSON 形式が不正です', $rawBody);
            return ['status' => 400, 'body' => ['error' => 'invalid payload']];
        }

        $externalId = (string)$data['external_id'];
        $actor      = "webhook:{$channel}";

        try {
            switch ($data['event']) {
                case 'order.created':
                    $orderId = $this->orders->placeOrder(
                        $channel, $externalId, $data['customer_name'] ?? null, (array)($data['items'] ?? []), $actor
                    );
                    $this->log('webhook', $channel, $externalId, 'ok', "受注登録 #{$orderId}", $rawBody);
                    return ['status' => 201, 'body' => ['result' => 'created', 'order_id' => $orderId]];

                case 'order.cancelled':
                    $result = $this->orders->cancelByExternalId($channel, $externalId, $actor, (string)($data['reason'] ?? 'モール側取消'));
                    $this->log('webhook', $channel, $externalId, 'ok', "取消処理: {$result}", $rawBody);
                    return ['status' => 200, 'body' => ['result' => $result]];

                default:
                    $this->log('webhook', $channel, $externalId, 'error', "未対応のイベント: {$data['event']}", $rawBody);
                    return ['status' => 400, 'body' => ['error' => 'unsupported event']];
            }
        } catch (DuplicateOrderException $e) {
            // 再送は正常扱い（モール側のリトライで在庫が二重に引き当たらない）
            $this->log('webhook', $channel, $externalId, 'duplicate', $e->getMessage(), $rawBody);
            return ['status' => 200, 'body' => ['result' => 'duplicate', 'order_id' => $e->orderId]];
        } catch (AppException $e) {
            $this->log('webhook', $channel, $externalId, 'error', $e->getMessage(), $rawBody);
            return ['status' => $e->httpStatus, 'body' => ['error' => $e->getMessage()]];
        }
    }

    /**
     * 注文CSVを取込む。
     * 列: 注文番号, 購入者名, SKU, 数量（1行目はヘッダ）。同じ注文番号の行は1受注にまとめる。
     * 文字コードは UTF-8（BOM有無とも可）/ Shift_JIS(CP932) に対応。
     *
     * @return array{ok:int, duplicate:int, error:int, details:array}
     */
    public function importCsv(string $channel, string $path, string $actor): array
    {
        if (!isset($this->channels[$channel])) {
            throw new ValidationException("未登録のチャネルです: {$channel}");
        }
        $content = file_get_contents($path);
        if ($content === false || $content === '') {
            throw new ValidationException('CSV ファイルが空です');
        }
        $content = $this->toUtf8($content);

        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $content);
        rewind($fh);

        $header = fgetcsv($fh, escape: '');
        if ($header === false || count($header) < 4) {
            throw new ValidationException('CSV のヘッダ行が不正です（注文番号, 購入者名, SKU, 数量）');
        }

        // 注文番号ごとにまとめる（行番号も保持してエラー表示に使う）
        $orders = [];
        $lineNo = 1;
        while (($row = fgetcsv($fh, escape: '')) !== false) {
            $lineNo++;
            if ($row === [null] || trim(implode('', $row)) === '') {
                continue; // 空行
            }
            [$extId, $customer, $sku, $qty] = array_map(static fn ($v) => trim((string)$v), array_pad($row, 4, ''));
            $orders[$extId]['customer'] ??= $customer;
            $orders[$extId]['lines'][]   = $lineNo;
            $orders[$extId]['items'][]   = ['sku' => $sku, 'qty' => $qty];
        }
        fclose($fh);

        $summary = ['ok' => 0, 'duplicate' => 0, 'error' => 0, 'details' => []];
        foreach ($orders as $extId => $o) {
            $extId = (string)$extId;
            $rows  = '行 ' . implode(',', $o['lines']);
            try {
                if ($extId === '') {
                    throw new ValidationException('注文番号が空です');
                }
                $orderId = $this->orders->placeOrder($channel, $extId, $o['customer'] ?: null, $o['items'], $actor);
                $result  = 'ok';
                $message = "受注登録 #{$orderId}";
            } catch (DuplicateOrderException $e) {
                $result  = 'duplicate';
                $message = $e->getMessage();
            } catch (AppException $e) {
                $result  = 'error';
                $message = $e->getMessage();
            }
            $summary[$result]++;
            $summary['details'][] = ['external_id' => $extId, 'rows' => $rows, 'result' => $result, 'message' => $message];
            $this->log('csv', $channel, $extId, $result, $message, json_encode($o, JSON_UNESCAPED_UNICODE));
        }
        return $summary;
    }

    public function logs(int $limit = 100): array
    {
        return $this->db->all(
            'SELECT id, source, channel, external_id, result, message, created_at
               FROM import_logs ORDER BY id DESC LIMIT ' . max(1, min(500, $limit))
        );
    }

    private function log(string $source, string $channel, ?string $externalId, string $result, string $message, ?string $payload): void
    {
        $this->db->run(
            'INSERT INTO import_logs (source, channel, external_id, result, message, payload, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$source, $channel, $externalId, $result, mb_substr($message, 0, 500), $payload, Database::now()]
        );
    }

    private function toUtf8(string $s): string
    {
        if (str_starts_with($s, "\xEF\xBB\xBF")) {
            return substr($s, 3);
        }
        if (function_exists('mb_check_encoding') && !mb_check_encoding($s, 'UTF-8')) {
            return mb_convert_encoding($s, 'UTF-8', 'SJIS-win');
        }
        return $s;
    }
}
