<?php
declare(strict_types=1);

namespace App;

use PDO;

/**
 * PDO の薄いラッパー。
 *
 * - transaction() はネスト可能（最外側でのみ BEGIN / COMMIT）
 * - SQLite では BEGIN IMMEDIATE で書込みロックを先に取得し、
 *   「読んでから書く」間に他プロセスが割り込むことを防ぐ
 * - MySQL では lockStockRow() の SELECT ... FOR UPDATE で行ロックを取る
 */
final class Database
{
    private PDO $pdo;
    private int $depth = 0;
    public readonly string $driver;

    public function __construct(array $db)
    {
        $this->pdo = new PDO($db['dsn'], $db['user'] ?? null, $db['password'] ?? null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 10, // SQLite: ロック待ちの最大秒数
        ]);
        $this->driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($this->driver === 'sqlite') {
            $this->pdo->exec('PRAGMA busy_timeout = 10000');
            $this->pdo->exec('PRAGMA foreign_keys = ON');
            $this->pdo->exec('PRAGMA journal_mode = WAL');
        }
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * @template T
     * @param callable(Database):T $fn
     * @return T
     */
    public function transaction(callable $fn): mixed
    {
        if ($this->depth === 0) {
            $this->driver === 'sqlite'
                ? $this->pdo->exec('BEGIN IMMEDIATE')
                : $this->pdo->beginTransaction();
        }
        $this->depth++;

        try {
            $result = $fn($this);
            $this->depth--;
            if ($this->depth === 0) {
                $this->driver === 'sqlite' ? $this->pdo->exec('COMMIT') : $this->pdo->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            $this->depth--;
            if ($this->depth === 0) {
                $this->driver === 'sqlite' ? $this->pdo->exec('ROLLBACK') : $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function inTransaction(): bool
    {
        return $this->depth > 0;
    }

    public function run(string $sql, array $params = []): \PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public function all(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    public function value(string $sql, array $params = []): mixed
    {
        $v = $this->run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    public function insert(string $sql, array $params = []): int
    {
        $this->run($sql, $params);
        return (int)$this->pdo->lastInsertId();
    }

    /** 在庫行を排他ロックして取得（トランザクション内で呼ぶこと） */
    public function lockStockRow(int $productId): ?array
    {
        $sql = 'SELECT product_id, on_hand, reserved FROM stocks WHERE product_id = ?';
        if ($this->driver === 'mysql') {
            $sql .= ' FOR UPDATE';
        }
        return $this->one($sql, [$productId]);
    }

    public static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    /** 一意制約違反か（SQLite / MySQL 共通で SQLSTATE 23000） */
    public static function isUniqueViolation(\PDOException $e): bool
    {
        return ($e->errorInfo[0] ?? $e->getCode()) === '23000'
            && (str_contains($e->getMessage(), 'UNIQUE') || str_contains($e->getMessage(), 'Duplicate'));
    }
}
