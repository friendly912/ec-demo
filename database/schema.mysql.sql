-- 在庫管理・在庫自動更新システム スキーマ（MySQL 8.0 / MariaDB 10.6+）
-- 各カラムの意味は schema.sqlite.sql のコメントを参照

CREATE TABLE IF NOT EXISTS products (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sku           VARCHAR(64)  NOT NULL UNIQUE,
    name          VARCHAR(255) NOT NULL,
    safety_stock  INT NOT NULL DEFAULT 0,
    created_at    DATETIME NOT NULL,
    updated_at    DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS stocks (
    product_id  INT UNSIGNED PRIMARY KEY,
    on_hand     INT NOT NULL DEFAULT 0,
    reserved    INT NOT NULL DEFAULT 0,
    updated_at  DATETIME NOT NULL,
    CONSTRAINT fk_stocks_product FOREIGN KEY (product_id) REFERENCES products(id),
    CONSTRAINT chk_on_hand  CHECK (on_hand  >= 0),
    CONSTRAINT chk_reserved CHECK (reserved >= 0),
    CONSTRAINT chk_reserved_le_on_hand CHECK (reserved <= on_hand)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS orders (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    channel        VARCHAR(32)  NOT NULL,
    external_id    VARCHAR(64)  NOT NULL,
    customer_name  VARCHAR(255) NULL,
    status         VARCHAR(16)  NOT NULL,
    created_at     DATETIME NOT NULL,
    updated_at     DATETIME NOT NULL,
    UNIQUE KEY uq_orders_channel_external (channel, external_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS order_items (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id    INT UNSIGNED NOT NULL,
    product_id  INT UNSIGNED NOT NULL,
    qty         INT NOT NULL,
    CONSTRAINT fk_items_order   FOREIGN KEY (order_id)   REFERENCES orders(id),
    CONSTRAINT fk_items_product FOREIGN KEY (product_id) REFERENCES products(id),
    CONSTRAINT chk_qty CHECK (qty > 0),
    KEY idx_order_items_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS stock_movements (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    product_id       INT UNSIGNED NOT NULL,
    type             VARCHAR(16) NOT NULL,
    delta_on_hand    INT NOT NULL DEFAULT 0,
    delta_reserved   INT NOT NULL DEFAULT 0,
    on_hand_after    INT NOT NULL,
    reserved_after   INT NOT NULL,
    ref_type         VARCHAR(16) NULL,
    ref_id           INT UNSIGNED NULL,
    note             VARCHAR(255) NULL,
    actor            VARCHAR(64) NOT NULL,
    created_at       DATETIME NOT NULL,
    CONSTRAINT fk_movements_product FOREIGN KEY (product_id) REFERENCES products(id),
    KEY idx_movements_product (product_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS import_logs (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source        VARCHAR(16) NOT NULL,
    channel       VARCHAR(32) NOT NULL,
    external_id   VARCHAR(64) NULL,
    result        VARCHAR(16) NOT NULL,
    message       VARCHAR(500) NULL,
    payload       TEXT NULL,
    created_at    DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sync_queue (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    product_id    INT UNSIGNED NOT NULL,
    channel       VARCHAR(32) NOT NULL,
    status        VARCHAR(16) NOT NULL DEFAULT 'pending',
    attempts      INT NOT NULL DEFAULT 0,
    last_error    VARCHAR(500) NULL,
    sent_quantity INT NULL,
    created_at    DATETIME NOT NULL,
    processed_at  DATETIME NULL,
    CONSTRAINT fk_sync_product FOREIGN KEY (product_id) REFERENCES products(id),
    KEY idx_sync_status (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
