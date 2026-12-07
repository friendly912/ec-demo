/*
 * Netlify（静的ホスティング）用デモバックエンド
 *
 * 管理画面（app.js）が呼び出す api.php をブラウザ内で再現する。
 * 在庫ロジックは PHP 版（src/*.php）と同じ規則・同じエラーメッセージで実装しており、
 * データはこのブラウザの localStorage に保存される。
 *
 * PHP 版との違い:
 *  - 同時実行制御（行ロック）は不要（ブラウザ内の単一スレッドで処理するため）
 *  - トランザクションは「処理前の状態を退避し、失敗したら戻す」方式で再現
 *  - Webhook 受信・cron による自動同期は不可（「今すぐ同期」で模擬送信）
 */
(() => {
  'use strict';

  const STORAGE_KEY = 'inventory-demo-v1';
  const CHANNELS = { own_site: '自社EC', mall_a: 'モールA', mall_b: 'モールB' };
  const ORDER_STATUSES = { reserved: '引当済', shipped: '出荷済', cancelled: '取消', returned: '返品' };
  const MOVEMENT_TYPES = ['inbound', 'adjust', 'reserve', 'release', 'ship', 'return'];
  const ACTOR = 'staff:admin';

  window.CHANNELS = CHANNELS;

  // ------------------------------------------------------------------ errors

  class AppError extends Error {
    constructor(message, status = 400) { super(message); this.status = status; }
  }
  class DuplicateOrderError extends AppError {
    constructor(message, orderId = null) { super(message, 409); this.orderId = orderId; }
  }
  const notFound = msg => new AppError(msg, 404);
  const invalidState = msg => new AppError(msg, 409);

  // ------------------------------------------------------------------ storage

  let db;

  const emptyDb = () => ({
    seq: { products: 0, orders: 0, order_items: 0, movements: 0, import_logs: 0, sync_queue: 0 },
    products: [], stocks: {}, orders: [], order_items: [], movements: [], import_logs: [], sync_queue: [],
  });
  const nextId = table => ++db.seq[table];

  function save() {
    try { localStorage.setItem(STORAGE_KEY, JSON.stringify(db)); }
    catch { /* 容量超過・プライベートモード等：メモリ上では動作を継続 */ }
  }

  function load() {
    try {
      const raw = localStorage.getItem(STORAGE_KEY);
      if (raw) { db = JSON.parse(raw); return; }
    } catch { /* 壊れたデータは作り直す */ }
    db = emptyDb();
    seed();
    save();
  }

  /** トランザクション：失敗したら処理前の状態に戻す（ネスト可） */
  function tx(fn) {
    const snapshot = JSON.stringify(db);
    try { return fn(); }
    catch (e) { db = JSON.parse(snapshot); throw e; }
  }

  const pad = n => String(n).padStart(2, '0');
  function now() {
    const d = new Date();
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
  }
  const byIdDesc = (a, b) => b.id - a.id;
  const cmp = (a, b) => (a < b ? -1 : a > b ? 1 : 0);

  // ------------------------------------------------------------------ InventoryService

  const findProduct = id => db.products.find(p => p.id === id);
  const findProductBySku = sku => db.products.find(p => p.sku === String(sku).trim());

  function stockSnapshot(productId) {
    const s = db.stocks[productId];
    if (!s) throw notFound('商品が見つかりません');
    return { product_id: productId, on_hand: s.on_hand, reserved: s.reserved, available: s.on_hand - s.reserved };
  }

  function enqueueSync(productId) {
    for (const channel of Object.keys(CHANNELS)) {
      const exists = db.sync_queue.some(q => q.product_id === productId && q.channel === channel && q.status === 'pending');
      if (!exists) {
        db.sync_queue.push({
          id: nextId('sync_queue'), product_id: productId, channel, status: 'pending', attempts: 0,
          last_error: null, sent_quantity: null, created_at: now(), processed_at: null,
        });
      }
    }
  }

  /** 在庫変更の唯一の入口（PHP 版 InventoryService::applyChange と同じ規則） */
  function applyChange(productId, type, deltaOnHand, deltaReserved, refType, refId, note, actor) {
    if (!MOVEMENT_TYPES.includes(type)) throw new Error(`Unknown movement type: ${type}`);
    const s = db.stocks[productId];
    if (!s) throw notFound('商品が見つかりません');

    const onHand = s.on_hand + deltaOnHand;
    const reserved = s.reserved + deltaReserved;

    if (type === 'reserve' && onHand - reserved < 0) {
      const p = findProduct(productId);
      throw new AppError(`在庫不足: ${p.sku}（${p.name}）有効在庫 ${s.on_hand - s.reserved} / 必要数 ${deltaReserved}`, 409);
    }
    if (onHand < 0 || reserved < 0 || reserved > onHand) {
      throw invalidState(`在庫の整合性エラー（実在庫 ${onHand} / 引当 ${reserved}）。処理を中止しました`);
    }

    const t = now();
    Object.assign(s, { on_hand: onHand, reserved, updated_at: t });
    db.movements.push({
      id: nextId('movements'), product_id: productId, type,
      delta_on_hand: deltaOnHand, delta_reserved: deltaReserved,
      on_hand_after: onHand, reserved_after: reserved,
      ref_type: refType, ref_id: refId, note, actor, created_at: t,
    });
    if (deltaOnHand - deltaReserved !== 0) enqueueSync(productId);
    return stockSnapshot(productId);
  }

  function createProduct(sku, name, safetyStock, initialQty, actor) {
    sku = String(sku).trim();
    name = String(name).trim();
    if (!/^[A-Za-z0-9_\-.]{1,64}$/.test(sku)) throw new AppError('SKU は半角英数字・記号(-_.)で 1〜64 文字で入力してください');
    if (name === '') throw new AppError('商品名を入力してください');
    if (safetyStock < 0 || initialQty < 0) throw new AppError('数量に負の値は指定できません');

    return tx(() => {
      if (findProductBySku(sku)) throw new AppError(`SKU「${sku}」は既に登録されています`);
      const t = now();
      const id = nextId('products');
      db.products.push({ id, sku, name, safety_stock: safetyStock, created_at: t, updated_at: t });
      db.stocks[id] = { product_id: id, on_hand: 0, reserved: 0, updated_at: t };
      if (initialQty > 0) applyChange(id, 'inbound', initialQty, 0, null, null, '初期在庫', actor);
      else enqueueSync(id);
      return id;
    });
  }

  function listProducts(keyword = '') {
    const k = keyword.toLowerCase();
    return db.products
      .filter(p => !k || p.sku.toLowerCase().includes(k) || p.name.toLowerCase().includes(k))
      .sort((a, b) => cmp(a.sku, b.sku))
      .map(p => {
        const s = db.stocks[p.id];
        const available = s.on_hand - s.reserved;
        return {
          id: p.id, sku: p.sku, name: p.name, safety_stock: p.safety_stock,
          on_hand: s.on_hand, reserved: s.reserved, available, updated_at: s.updated_at,
          low_stock: available <= p.safety_stock,
        };
      });
  }

  function inbound(productId, qty, note, actor) {
    if (qty <= 0) throw new AppError('入庫数は 1 以上を指定してください');
    return tx(() => applyChange(productId, 'inbound', qty, 0, null, null, note, actor));
  }

  function adjust(productId, actualQty, note, actor) {
    if (actualQty < 0) throw new AppError('実棚数に負の値は指定できません');
    if (note.trim() === '') throw new AppError('棚卸調整には理由（メモ）の入力が必要です');
    return tx(() => {
      const s = db.stocks[productId];
      if (!s) throw notFound('商品が見つかりません');
      if (actualQty < s.reserved) {
        throw invalidState(`実棚数(${actualQty})が引当済み数(${s.reserved})を下回っています。先に受注の取消・調整を行ってください`);
      }
      const delta = actualQty - s.on_hand;
      if (delta === 0) return stockSnapshot(productId);
      return applyChange(productId, 'adjust', delta, 0, null, null, note, actor);
    });
  }

  function movements(productId, limit = 100) {
    return db.movements
      .filter(m => !productId || m.product_id === productId)
      .sort(byIdDesc)
      .slice(0, Math.max(1, Math.min(500, limit)))
      .map(m => { const p = findProduct(m.product_id); return { ...m, sku: p.sku, name: p.name }; });
  }

  function verifyIntegrity() {
    return db.products.flatMap(p => {
      const s = db.stocks[p.id];
      const ms = db.movements.filter(m => m.product_id === p.id);
      const ledgerOnHand = ms.reduce((a, m) => a + m.delta_on_hand, 0);
      const ledgerReserved = ms.reduce((a, m) => a + m.delta_reserved, 0);
      return s.on_hand !== ledgerOnHand || s.reserved !== ledgerReserved
        ? [{ sku: p.sku, on_hand: s.on_hand, reserved: s.reserved, ledger_on_hand: ledgerOnHand, ledger_reserved: ledgerReserved }]
        : [];
    });
  }

  // ------------------------------------------------------------------ OrderService

  const isInt = v => /^\s*[+-]?\d+\s*$/.test(String(v ?? ''));

  /** 明細を検証し [product_id, 数量] にまとめる（同一SKUは合算・商品ID順） */
  function normalizeItems(items) {
    if (!Array.isArray(items) || items.length === 0) throw new AppError('明細がありません');
    const lines = new Map();
    items.forEach((it, i) => {
      const sku = String(it?.sku ?? '').trim();
      const qty = isInt(it?.qty) ? parseInt(it.qty, 10) : NaN;
      if (sku === '') throw new AppError(`明細${i + 1}: SKU が空です`);
      if (!(qty > 0)) throw new AppError(`明細${i + 1}: 数量が不正です（${sku}）`);
      const p = findProductBySku(sku);
      if (!p) throw new AppError(`未登録の SKU です: ${sku}`);
      lines.set(p.id, (lines.get(p.id) ?? 0) + qty);
    });
    return [...lines].sort((a, b) => a[0] - b[0]);
  }

  function placeOrder(channel, externalId, customerName, items, actor) {
    externalId = String(externalId ?? '').trim();
    if (!(channel in CHANNELS)) throw new AppError(`未登録のチャネルです: ${channel}`);
    if (externalId === '' || [...externalId].length > 64) throw new AppError('注文番号は 1〜64 文字で指定してください');
    const lines = normalizeItems(items);

    return tx(() => {
      const existing = db.orders.find(o => o.channel === channel && o.external_id === externalId);
      if (existing) throw new DuplicateOrderError(`注文 ${channel}:${externalId} は取込済みです`, existing.id);

      const t = now();
      const orderId = nextId('orders');
      db.orders.push({
        id: orderId, channel, external_id: externalId,
        customer_name: customerName != null ? String(customerName).trim() : null,
        status: 'reserved', created_at: t, updated_at: t,
      });
      for (const [productId, qty] of lines) {
        db.order_items.push({ id: nextId('order_items'), order_id: orderId, product_id: productId, qty });
        applyChange(productId, 'reserve', 0, qty, 'order', orderId, `受注 ${channel}:${externalId}`, actor);
      }
      return orderId;
    });
  }

  function getOrder(orderId) {
    const o = db.orders.find(x => x.id === orderId);
    if (!o) throw notFound('受注が見つかりません');
    return o;
  }

  function orderItems(orderId) {
    return db.order_items
      .filter(i => i.order_id === orderId)
      .sort((a, b) => a.product_id - b.product_id)
      .map(i => { const p = findProduct(i.product_id); return { product_id: i.product_id, qty: i.qty, sku: p.sku, name: p.name }; });
  }

  function transition(orderId, from, to) {
    const o = getOrder(orderId);
    if (o.status !== from) throw invalidState(`受注の状態が「${ORDER_STATUSES[o.status] ?? o.status}」のため処理できません`);
    o.status = to;
    o.updated_at = now();
  }

  function ship(orderId, actor) {
    tx(() => {
      transition(orderId, 'reserved', 'shipped');
      for (const it of orderItems(orderId)) applyChange(it.product_id, 'ship', -it.qty, -it.qty, 'order', orderId, '出荷', actor);
    });
  }

  function cancel(orderId, actor, reason = '') {
    return tx(() => {
      const o = getOrder(orderId);
      const note = reason !== '' ? reason : null;
      if (o.status === 'reserved') {
        transition(orderId, 'reserved', 'cancelled');
        for (const it of orderItems(orderId)) applyChange(it.product_id, 'release', 0, -it.qty, 'order', orderId, note ?? '受注取消', actor);
        return 'cancelled';
      }
      if (o.status === 'shipped') {
        transition(orderId, 'shipped', 'returned');
        for (const it of orderItems(orderId)) applyChange(it.product_id, 'return', it.qty, 0, 'order', orderId, note ?? '返品', actor);
        return 'returned';
      }
      throw invalidState(`この受注は既に「${ORDER_STATUSES[o.status]}」のため取消できません`);
    });
  }

  function listOrders(status, limit = 100) {
    return db.orders
      .filter(o => !status || o.status === status)
      .sort(byIdDesc)
      .slice(0, Math.max(1, Math.min(500, limit)))
      .map(o => {
        const items = orderItems(o.id);
        return { ...o, total_qty: items.reduce((a, i) => a + i.qty, 0), items };
      });
  }

  // ------------------------------------------------------------------ ImportService（CSV）

  function logImport(source, channel, externalId, result, message, payload) {
    db.import_logs.push({
      id: nextId('import_logs'), source, channel, external_id: externalId, result,
      message: [...message].slice(0, 500).join(''), payload, created_at: now(),
    });
  }

  /** UTF-8（BOM有無）/ Shift_JIS を判定してテキスト化 */
  function decode(buf) {
    const bytes = new Uint8Array(buf);
    if (bytes[0] === 0xEF && bytes[1] === 0xBB && bytes[2] === 0xBF) return new TextDecoder('utf-8').decode(bytes.subarray(3));
    try { return new TextDecoder('utf-8', { fatal: true }).decode(bytes); }
    catch { return new TextDecoder('shift_jis').decode(bytes); }
  }

  /** RFC 4180 準拠の CSV パーサ（ダブルクォート内のカンマ・改行に対応） */
  function parseCsv(text) {
    const rows = [];
    let row = [], field = '', i = 0, quoted = false;
    while (i < text.length) {
      const c = text[i];
      if (quoted) {
        if (c === '"' && text[i + 1] === '"') { field += '"'; i += 2; continue; }
        if (c === '"') { quoted = false; i++; continue; }
        field += c; i++; continue;
      }
      if (c === '"') { quoted = true; i++; continue; }
      if (c === ',') { row.push(field); field = ''; i++; continue; }
      if (c === '\r' || c === '\n') {
        row.push(field); rows.push(row); row = []; field = '';
        i += c === '\r' && text[i + 1] === '\n' ? 2 : 1;
        continue;
      }
      field += c; i++;
    }
    if (field !== '' || row.length) { row.push(field); rows.push(row); }
    return rows;
  }

  async function importCsv(channel, file, actor) {
    if (!(channel in CHANNELS)) throw new AppError(`未登録のチャネルです: ${channel}`);
    if (!(file instanceof File) || file.size === 0) {
      throw new AppError(file instanceof File ? 'CSV ファイルが空です' : 'CSV ファイルを選択してください');
    }
    if (file.size > 5 * 1024 * 1024) throw new AppError('CSV は 5MB 以下にしてください');

    const rows = parseCsv(decode(await file.arrayBuffer()));
    const header = rows.shift();
    if (!header || header.length < 4) throw new AppError('CSV のヘッダ行が不正です（注文番号, 購入者名, SKU, 数量）');

    const orders = new Map();
    rows.forEach((row, idx) => {
      if (row.join('').trim() === '') return; // 空行
      const [extId, customer, sku, qty] = [...row, '', '', '', ''].slice(0, 4).map(v => v.trim());
      if (!orders.has(extId)) orders.set(extId, { customer, lines: [], items: [] });
      const o = orders.get(extId);
      o.lines.push(idx + 2);
      o.items.push({ sku, qty });
    });

    const summary = { ok: 0, duplicate: 0, error: 0, details: [] };
    for (const [extId, o] of orders) {
      let result, message;
      try {
        if (extId === '') throw new AppError('注文番号が空です');
        const id = placeOrder(channel, extId, o.customer || null, o.items, actor);
        result = 'ok'; message = `受注登録 #${id}`;
      } catch (e) {
        if (!(e instanceof AppError)) throw e;
        result = e instanceof DuplicateOrderError ? 'duplicate' : 'error';
        message = e.message;
      }
      summary[result]++;
      summary.details.push({ external_id: extId, rows: '行 ' + o.lines.join(','), result, message });
      logImport('csv', channel, extId, result, message, JSON.stringify(o));
    }
    return summary;
  }

  const importLogs = (limit = 100) => db.import_logs.slice().sort(byIdDesc).slice(0, limit)
    .map(({ payload, ...l }) => l);

  // ------------------------------------------------------------------ SyncService（模擬送信）

  function processSync(limit = 100) {
    const stats = { done: 0, retry: 0, failed: 0 };
    const jobs = db.sync_queue.filter(q => q.status === 'pending').sort((a, b) => a.id - b.id).slice(0, limit);
    for (const q of jobs) {
      const s = db.stocks[q.product_id];
      q.attempts++;
      // デモでは送信先（endpoint）が無いため、送信は常に成功扱い（PHP 版の endpoint 未設定時と同じ動作）
      Object.assign(q, { status: 'done', sent_quantity: Math.max(0, s.on_hand - s.reserved), last_error: null, processed_at: now() });
      stats.done++;
    }
    return stats;
  }

  function retryFailed() {
    let n = 0;
    for (const q of db.sync_queue) if (q.status === 'failed') { q.status = 'pending'; q.attempts = 0; n++; }
    return n;
  }

  const syncQueue = (limit = 100) => db.sync_queue.slice().sort(byIdDesc).slice(0, limit)
    .map(q => ({ ...q, sku: findProduct(q.product_id).sku }));

  const syncCounts = () => db.sync_queue.reduce((a, q) => (a[q.status] = (a[q.status] || 0) + 1, a), {});

  // ------------------------------------------------------------------ デモデータ（bin/migrate.php --seed と同じ内容）

  function seed() {
    const actor = 'seed';
    [
      ['TS-WHT-M', 'Tシャツ ホワイト M', 10, 40],
      ['TS-WHT-L', 'Tシャツ ホワイト L', 10, 25],
      ['TS-BLK-M', 'Tシャツ ブラック M', 10, 12],
      ['MUG-001', 'ロゴ入りマグカップ', 5, 30],
      ['BAG-TOTE', 'キャンバストートバッグ', 5, 6],
      ['CAP-NVY', 'ベースボールキャップ ネイビー', 3, 0],
    ].forEach(([sku, name, safety, qty]) => createProduct(sku, name, safety, qty, actor));

    placeOrder('own_site', 'OS-10001', '山田 太郎', [{ sku: 'TS-WHT-M', qty: 2 }, { sku: 'MUG-001', qty: 1 }], actor);
    placeOrder('mall_a', 'MA-55501', '佐藤 花子', [{ sku: 'TS-BLK-M', qty: 3 }], actor);
    ship(placeOrder('mall_b', 'MB-90001', '鈴木 一郎', [{ sku: 'BAG-TOTE', qty: 1 }], actor), actor);
    cancel(placeOrder('mall_a', 'MA-55502', '高橋 次郎', [{ sku: 'TS-WHT-L', qty: 1 }], actor), actor, 'お客様都合キャンセル');
    processSync();
  }

  // ------------------------------------------------------------------ API ルーティング（public/api.php と同じ）

  async function route(method, action, req) {
    const { intParam, strParam, body } = req;
    const routes = {
      'GET dashboard': () => {
        const products = listProducts();
        return {
          channels: CHANNELS,
          products: products.length,
          low_stock: products.filter(p => p.low_stock),
          open_orders: db.orders.filter(o => o.status === 'reserved').length,
          sync: syncCounts(),
          movements: movements(null, 10),
          integrity: verifyIntegrity(),
        };
      },
      'GET products': () => listProducts(strParam('q')),
      'POST product.create': () => ({
        id: createProduct(strParam('sku'), strParam('name'), intParam('safety_stock'), intParam('initial_qty'), ACTOR),
      }),
      'POST stock.inbound': () => inbound(intParam('product_id'), intParam('qty'), strParam('note', '入庫'), ACTOR),
      'POST stock.adjust': () => adjust(intParam('product_id'), intParam('actual_qty'), strParam('note'), ACTOR),
      'GET movements': () => movements(intParam('product_id', false), 200),

      'GET orders': () => listOrders(strParam('status')),
      'POST order.create': () => ({
        id: placeOrder(strParam('channel'), strParam('external_id'), strParam('customer_name'), body.items ?? [], ACTOR),
      }),
      'POST order.ship': () => { ship(intParam('id'), ACTOR); return { status: 'shipped' }; },
      'POST order.cancel': () => ({ status: cancel(intParam('id'), ACTOR, strParam('reason')) }),

      'POST import.csv': () => importCsv(strParam('channel'), body.file, 'csv:' + ACTOR),
      'GET import.logs': () => importLogs(),

      'GET sync.queue': () => syncQueue(),
      'POST sync.run': () => processSync(),
      'POST sync.retry': () => ({ requeued: retryFailed() }),
    };
    const handler = routes[`${method} ${action}`];
    if (!handler) throw new AppError('not found', 404);
    return handler();
  }

  const jsonResponse = (status, payload) =>
    new Response(JSON.stringify(payload), { status, headers: { 'Content-Type': 'application/json; charset=utf-8' } });

  const realFetch = window.fetch.bind(window);

  window.fetch = async (input, init = {}) => {
    const url = new URL(typeof input === 'string' ? input : input.url, location.href);
    if (!url.pathname.endsWith('/api.php')) return realFetch(input, init);

    // 実際の通信に近い待ち時間（画面のアニメーション・処理中表示を確認できるように）
    await new Promise(r => setTimeout(r, 120 + Math.random() * 120));

    const method = (init.method || 'GET').toUpperCase();
    let body = {};
    if (init.body instanceof FormData) body = Object.fromEntries(init.body);
    else if (typeof init.body === 'string' && init.body) body = JSON.parse(init.body);

    const raw = key => body[key] ?? url.searchParams.get(key) ?? undefined;
    const req = {
      body,
      strParam: (key, def = '') => String(raw(key) ?? def).trim(),
      intParam: (key, required = true) => {
        const v = raw(key);
        if ((v === undefined || v === null || v === '') && !required) return null;
        if (!isInt(v)) throw new AppError(`${key} は整数で指定してください`);
        return parseInt(v, 10);
      },
    };

    try {
      const data = await route(method, url.searchParams.get('action'), req);
      if (method === 'POST') save();
      return jsonResponse(200, { data });
    } catch (e) {
      if (e instanceof AppError) return jsonResponse(e.status, { error: e.message });
      console.error(e);
      return jsonResponse(500, { error: 'システムエラーが発生しました。管理者に連絡してください' });
    }
  };

  // ------------------------------------------------------------------ デモ版の案内（サイドメニュー下部）

  function mountDemoNotice() {
    const sidebar = document.querySelector('.sidebar');
    if (!sidebar) return;
    const box = document.createElement('div');
    box.className = 'demo-notice';
    box.innerHTML = `
      <strong>デモ版</strong>
      <p>データはこのブラウザ内に保存されます。Webhook 受信と cron による自動同期は PHP 版でのみ動作します。</p>
      <button type="button" class="demo-reset">デモデータをリセット</button>`;
    box.querySelector('.demo-reset').onclick = () => {
      if (!confirm('登録・変更した内容をすべて消去し、初期のデモデータに戻します。よろしいですか？')) return;
      localStorage.removeItem(STORAGE_KEY);
      location.reload();
    };
    sidebar.appendChild(box);
  }

  load();
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mountDemoNotice);
  else mountDemoNotice();
})();
