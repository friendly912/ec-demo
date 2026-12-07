<?php
declare(strict_types=1);

namespace App;

/**
 * 業務エラーの基底クラス。httpStatus は API レスポンスのステータスコードに使う。
 */
class AppException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $httpStatus = 400, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}

class ValidationException extends AppException {}

class NotFoundException extends AppException
{
    public function __construct(string $message)
    {
        parent::__construct($message, 404);
    }
}

/** 有効在庫不足（引当不可） */
class InsufficientStockException extends AppException
{
    public function __construct(string $message, public readonly string $sku = '')
    {
        parent::__construct($message, 409);
    }
}

/** 同一チャネル・同一注文番号の二重取込 */
class DuplicateOrderException extends AppException
{
    public function __construct(string $message, public readonly ?int $orderId = null)
    {
        parent::__construct($message, 409);
    }
}

/** 状態遷移できない操作（出荷済みの再出荷、取消済みの再取消など） */
class InvalidStateException extends AppException
{
    public function __construct(string $message)
    {
        parent::__construct($message, 409);
    }
}
