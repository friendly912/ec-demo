-- 在庫管理・在庫自動更新システム スキーマ（SQLite）

PRAGMA foreign_keys = ON;

-- 商品マスタ
CREATE TABLE IF NOT EXISTS products (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    sku           TEXT    NOT NULL UNIQUE,
    name          TEXT    NOT NULL,
    safety_stock  INTEGER NOT NULL DEFAULT 0,          -- 安全在庫（これを下回るとアラート）
    created_at    TEXT    NOT NULL,
    updated_at    TEXT    NOT NULL
);

-- 在庫（1商品1行）
--   on_hand  : 実在庫（倉庫にある数）
--   reserved : 引当済み数（受注済み・未出荷）
--   有効在庫 = on_hand - reserved
CREATE TABLE IF NOT EXISTS stocks (
    product_id  INTEGER PRIMARY KEY REFERENCES products(id),
    on_hand     INTEGER NOT NULL DEFAULT 0,
    reserved    INTEGER NOT NULL DEFAULT 0,
    updated_at  TEXT    NOT NULL,
    CHECK (on_hand  >= 0),
    CHECK (reserved >= 0),
    CHECK (reserved <= on_hand)
);

-- 受注
--   status: reserved(引当済) / shipped(出荷済) / cancelled(取消) / returned(返品)
CREATE TABLE IF NOT EXISTS orders (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    channel        TEXT    NOT NULL,
    external_id    TEXT    NOT NULL,                    -- チャネル側の注文番号
    customer_name  TEXT,
    status         TEXT    NOT NULL,
    created_at     TEXT    NOT NULL,
    updated_at     TEXT    NOT NULL,
    UNIQUE (channel, external_id)                       -- 同一注文の二重取込を DB レベルで防止
);

CREATE TABLE IF NOT EXISTS order_items (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    order_id    INTEGER NOT NULL REFERENCES orders(id),
    product_id  INTEGER NOT NULL REFERENCES products(id),
    qty         INTEGER NOT NULL CHECK (qty > 0)
);
CREATE INDEX IF NOT EXISTS idx_order_items_order ON order_items(order_id);

-- 入出庫履歴（すべての在庫変動を記録。UPDATE/DELETE しない追記専用テーブル）
--   type: inbound(入庫) / adjust(棚卸調整) / reserve(引当) / release(引当解除)
--         ship(出荷) / return(返品入庫)
CREATE TABLE IF NOT EXISTS stock_movements (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    product_id       INTEGER NOT NULL REFERENCES products(id),
    type             TEXT    NOT NULL,
    delta_on_hand    INTEGER NOT NULL DEFAULT 0,
    delta_reserved   INTEGER NOT NULL DEFAULT 0,
    on_hand_after    INTEGER NOT NULL,
    reserved_after   INTEGER NOT NULL,
    ref_type         TEXT,                              -- 'order' など
    ref_id           INTEGER,
    note             TEXT,
    actor            TEXT    NOT NULL,                  -- 操作者 / 'webhook:mall_a' / 'csv' 等
    created_at       TEXT    NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_movements_product ON stock_movements(product_id, id);

-- 取込ログ（Webhook / CSV で受け取った注文の処理結果。原因追跡用）
CREATE TABLE IF NOT EXISTS import_logs (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    source        TEXT    NOT NULL,                     -- 'webhook' / 'csv' / 'manual'
    channel       TEXT    NOT NULL,
    external_id   TEXT,
    result        TEXT    NOT NULL,                     -- 'ok' / 'duplicate' / 'error'
    message       TEXT,
    payload       TEXT,
    created_at    TEXT    NOT NULL
);

-- 在庫同期キュー（各チャネルへ有効在庫数を通知するためのアウトボックス）
CREATE TABLE IF NOT EXISTS sync_queue (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    product_id    INTEGER NOT NULL REFERENCES products(id),
    channel       TEXT    NOT NULL,
    status        TEXT    NOT NULL DEFAULT 'pending',   -- pending / processing / done / failed / superseded
    attempts      INTEGER NOT NULL DEFAULT 0,
    last_error    TEXT,
    sent_quantity INTEGER,                               -- 実際に送信した有効在庫数
    created_at    TEXT    NOT NULL,
    processed_at  TEXT
);
CREATE INDEX IF NOT EXISTS idx_sync_status ON sync_queue(status, id);
