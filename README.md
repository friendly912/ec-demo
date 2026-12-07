# 在庫管理・在庫自動更新システム（EC事業者向け）

複数の販売チャネル（自社EC・ECモール）の受注と在庫を連携させ、手作業での在庫更新をなくすためのシステムです。
PHP（フレームワーク不使用）＋素の JavaScript で構築しており、一般的なレンタルサーバーでそのまま動作します。

## 主な機能

| 機能 | 内容 |
|---|---|
| 商品・在庫管理 | 実在庫・引当数・有効在庫（実在庫 − 引当）を管理。安全在庫を下回るとアラート表示 |
| 受注・在庫引当 | 受注登録時に在庫を引当。1明細でも在庫不足なら受注全体を登録しない |
| 出荷・取消・返品 | 出荷確定で実在庫を減算。未出荷の取消は引当解除、出荷後の取消は返品として在庫に戻す |
| 入庫・棚卸調整 | 仕入入庫、実棚数による調整（理由の入力必須） |
| 注文の自動取込 | Webhook（署名検証付き）／注文CSV一括取込（UTF-8・Shift_JIS対応） |
| 在庫の自動更新 | 在庫が変わると各チャネルへの在庫通知をキューに登録し、cron で自動送信。失敗時は自動リトライ |
| 入出庫履歴 | すべての在庫変動を「誰が・いつ・何の処理で」まで記録（追記専用） |
| 整合性チェック | 在庫数と入出庫履歴の合計を突合し、不一致を画面と cron で検知 |

## データの整合性を守るための設計

在庫管理で実際に問題になる例外ケースへの対策です。

| 起こりがちな問題 | 対策 | 該当コード |
|---|---|---|
| 同時注文で在庫数以上に売れてしまう | 在庫行をロックしてから判定・更新（MySQL: `SELECT … FOR UPDATE` / SQLite: `BEGIN IMMEDIATE`）。DB の CHECK 制約で `引当 ≦ 実在庫` を最終保証 | `InventoryService::applyChange()` |
| モールのリトライで同じ注文が二重に取り込まれる | `(チャネル, 注文番号)` の一意制約＋事前チェック。再送は「duplicate」として正常応答し、在庫は動かさない | `OrderService::placeOrder()` |
| 取消ボタンの二度押しで在庫が2回戻る | 状態更新を `UPDATE … WHERE status = 旧状態` で行い、更新0件なら中止 | `OrderService::transition()` |
| 複数明細の一部だけ引当されて残る | 受注1件を1トランザクションで処理し、失敗時は全明細をロールバック | `OrderService::placeOrder()` |
| 在庫は変わったが履歴が無い／モールに通知されていない | 在庫更新・履歴記録・同期キュー登録を必ず同一トランザクションで実行（変更の入口を1つに限定） | `InventoryService::applyChange()` |
| 古い在庫数がモールに送られ上書きされる | キューには「通知が必要」という事実だけを積み、送信直前に最新の有効在庫を読む | `SyncService::process()` |
| 同時処理でのデッドロック | 明細を商品ID順に並べ替えてからロックし、ロック順序を一定にする | `OrderService::normalizeItems()` |
| 原因が追えない | 入出庫履歴・取込ログ（受信内容含む）・同期キュー（エラー内容含む）をすべて保存 | 各テーブル |

## 動作環境

- PHP 8.1 以上（拡張: `pdo_sqlite` または `pdo_mysql`、`mbstring`）
- データベース: SQLite（デモ・検証用）／ MySQL 8.0・MariaDB 10.6 以上（本番用）

## セットアップ

```bash
# テーブル作成＋デモデータ投入（SQLite: storage/inventory.sqlite が作られます）
php bin/migrate.php --seed

# 開発用サーバーで起動 → http://localhost:8000
php -S localhost:8000 -t public

# テスト実行（同時注文テストは pcntl 拡張がある環境で実行されます）
php tests/run.php
```

MySQL を使う場合は `config/config.local.php` を作成して接続先を指定してから `php bin/migrate.php` を実行します。

```php
<?php
return [
    'db' => ['dsn' => 'mysql:host=localhost;dbname=inventory;charset=utf8mb4', 'user' => '...', 'password' => '...'],
    'channels' => [
        'mall_a' => ['secret' => '十分に長いランダム文字列', 'endpoint' => 'https://…/stock'],
    ],
];
```

### 本番サーバーへの設置

- ドキュメントルートを `public/` に設定します。設定できないレンタルサーバーでは、`config/` `src/` などに同梱の `.htaccess` で外部からのアクセスを拒否しています。
- cron に在庫同期ワーカーを登録します。

```
* * * * * php /path/to/bin/sync_worker.php >> /path/to/storage/sync.log 2>&1
```

- 管理画面（`public/index.php` / `api.php`）は、Basic 認証または既存のログイン機能の配下に置いてください（本デモにはログイン機能は含めていません）。

## Netlify で公開する（デモ版）

Netlify は PHP を実行できないため、ブラウザだけで動くデモ版を公開します。

- 画面（`public/assets/app.js` / `app.css`）は PHP 版と共通です。
- `api.php` への通信は `netlify-demo/mock-api.js` がブラウザ内で処理します。在庫ロジックは PHP 版と同じ規則です。
- データはブラウザの localStorage に保存され、サイドメニューの「デモデータをリセット」で初期状態に戻せます。
- Webhook の受信と cron による自動同期は PHP 版でのみ動作します。デモでは「今すぐ同期」で送信を模擬します。

| デプロイ方法 | 手順 |
|---|---|
| Git 連携 | リポジトリを接続するだけ。`netlify.toml` の設定で `node netlify-demo/build.mjs` が実行され、`dist/` が公開される |
| ドラッグ＆ドロップ | ローカルで `node netlify-demo/build.mjs` を実行し、生成された `dist` フォルダをアップロードする |

公開されるのは `dist/` の静的ファイルだけで、PHP のソースや設定ファイルは含まれません。

## Webhook の動作確認

```bash
BODY='{"event":"order.created","external_id":"MA-1001","customer_name":"テスト","items":[{"sku":"TS-WHT-M","qty":2}]}'
SIG=$(printf '%s' "$BODY" | openssl dgst -sha256 -hmac 'change-me-mall-a' | sed 's/^.* //')
curl -s -X POST "http://localhost:8000/webhook.php?channel=mall_a" -H "X-Signature: $SIG" -d "$BODY"
# => {"result":"created","order_id":5}
# 同じコマンドをもう一度 => {"result":"duplicate","order_id":5}（在庫は二重に引き当てられない）
```

## ディレクトリ構成

```
public/            ドキュメントルート
  index.php          管理画面
  api.php            管理画面用 JSON API（CSRF トークン必須）
  webhook.php        チャネルからの注文受信
  assets/            JavaScript / CSS
src/
  InventoryService.php  在庫の増減（すべての在庫変更はここを通る）
  OrderService.php      受注・引当・出荷・取消
  ImportService.php     Webhook / CSV 取込
  SyncService.php       チャネルへの在庫自動更新
  Database.php          トランザクション・ロック
bin/
  migrate.php          テーブル作成・デモデータ投入
  sync_worker.php      在庫同期（cron）＋整合性チェック
database/            スキーマ（SQLite / MySQL）、サンプルCSV
tests/run.php        業務ルールのテスト
netlify-demo/        Netlify 用デモ版（ブラウザ内 API・ビルドスクリプト）
netlify.toml         Netlify のビルド設定
```
