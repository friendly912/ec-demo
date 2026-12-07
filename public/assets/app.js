/* 在庫管理システム 管理画面（フレームワーク不使用の素の JavaScript） */
'use strict';

const CSRF = document.querySelector('meta[name="csrf-token"]').content;
const view = document.getElementById('view');
const nav = document.getElementById('tabs');
const reduceMotion = matchMedia('(prefers-reduced-motion: reduce)').matches;

const MOVEMENT_TYPES = { inbound: '入庫', adjust: '棚卸調整', reserve: '引当', release: '引当解除', ship: '出荷', return: '返品入庫' };
const ORDER_STATUSES = { reserved: '引当済', shipped: '出荷済', cancelled: '取消', returned: '返品' };
const SYNC_STATUSES = { pending: '待機', processing: '処理中', done: '完了', failed: '失敗', superseded: '置換' };
const IMPORT_RESULTS = { ok: '成功', duplicate: '重複', error: 'エラー' };

// 画面内で使うアイコン（メニューのアイコンは index.php から受け取る）
const ICONS = {
  ...window.MENU_ICONS,
  plus: '<path d="M12 5v14M5 12h14"/>',
  search: '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
  alert: '<path d="M12 3 2 20h20z"/><path d="M12 10v4M12 17.5v.5"/>',
  check: '<circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/>',
  x: '<circle cx="12" cy="12" r="9"/><path d="m9 9 6 6M15 9l-6 6"/>',
  truck: '<path d="M3 6h11v10H3z"/><path d="M14 10h4l3 3v3h-7"/><circle cx="7" cy="18" r="2"/><circle cx="17" cy="18" r="2"/>',
  inbox: '<path d="M3 13h5l1 3h6l1-3h5"/><path d="M5 5h14l2 8v6H3v-6z"/>',
  file: '<path d="M14 3H6v18h12V7z"/><path d="M14 3v4h4"/>',
  link: '<path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1"/><path d="M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/>',
  download: '<path d="M12 4v11"/><path d="m7 10 5 5 5-5"/><path d="M5 20h14"/>',
  shield: '<path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6z"/><path d="m9 12 2 2 4-4"/>',
};
const icon = (name, cls = 'icon') => `<svg class="${cls}" viewBox="0 0 24 24" aria-hidden="true">${ICONS[name] ?? ''}</svg>`;

// ---------------------------------------------------------------- helpers

function esc(v) {
  return String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}
const num = n => Number(n ?? 0).toLocaleString('ja-JP');
const channelName = k => window.CHANNELS[k] ?? k;
const channelOptions = () => Object.entries(window.CHANNELS).map(([k, v]) => `<option value="${esc(k)}">${esc(v)}</option>`).join('');
const sleep = ms => new Promise(r => setTimeout(r, ms));
const sku = s => `<span class="sku">${esc(s)}</span>`;

async function api(action, { method = 'GET', body, params } = {}) {
  const qs = new URLSearchParams({ action, ...(params || {}) });
  const opt = { method, headers: { 'X-CSRF-Token': CSRF } };
  if (body instanceof FormData) {
    opt.body = body;
  } else if (body !== undefined) {
    opt.headers['Content-Type'] = 'application/json';
    opt.body = JSON.stringify(body);
  }
  const res = await fetch('api.php?' + qs, opt);
  let json;
  try { json = await res.json(); } catch { throw new Error('サーバーから不正な応答がありました'); }
  if (!res.ok) throw new Error(json.error || `エラー (${res.status})`);
  return json.data;
}
const post = (action, body) => api(action, { method: 'POST', body });

/** ボタンにスピナーを出しながら非同期処理を実行（二重送信防止） */
async function withBusy(btn, fn) {
  btn.disabled = true;
  btn.classList.add('busy');
  try { return await fn(); }
  finally { btn.disabled = false; btn.classList.remove('busy'); }
}

let toastTimer;
function toast(msg, isError = false) {
  const el = document.getElementById('toast');
  el.textContent = msg;
  el.className = 'show' + (isError ? ' error' : '');
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => (el.className = isError ? 'error' : ''), isError ? 6000 : 3000);
}

// ---------------------------------------------------------------- dialog

const dlg = document.getElementById('dlg');

function closeDialog() {
  if (!dlg.open || dlg.classList.contains('closing')) return;
  if (reduceMotion) { dlg.close(); return; }
  dlg.classList.add('closing');
  const done = ev => {
    // 子要素や ::backdrop のアニメーション終了は無視し、ダイアログ本体の終了だけを待つ
    if (ev.target !== dlg || ev.animationName !== 'dialog-out') return;
    dlg.removeEventListener('animationend', done);
    dlg.classList.remove('closing');
    dlg.close();
  };
  dlg.addEventListener('animationend', done);
}
// Esc キーでも閉じるアニメーションを通す
dlg.addEventListener('cancel', ev => { ev.preventDefault(); closeDialog(); });
// 背景クリックで閉じる
dlg.addEventListener('click', ev => { if (ev.target === dlg) closeDialog(); });

/** フォームダイアログ。onSubmit が例外を投げたらダイアログを閉じずにエラー表示 */
function openDialog(title, fieldsHtml, onSubmit, submitLabel = '登録') {
  const form = document.getElementById('dlg-form');
  form.innerHTML = `
    <h2>${esc(title)}</h2>
    <div class="fields">${fieldsHtml}</div>
    <p class="dlg-error" hidden></p>
    <div class="actions">
      <button type="button" class="secondary" data-close>キャンセル</button>
      <button type="submit" class="primary">${esc(submitLabel)}</button>
    </div>`;
  form.querySelector('[data-close]').onclick = closeDialog;
  form.onsubmit = async ev => {
    ev.preventDefault();
    const errEl = form.querySelector('.dlg-error');
    errEl.hidden = true;
    try {
      await withBusy(form.querySelector('button[type=submit]'), () => onSubmit(new FormData(form), form));
      closeDialog();
    } catch (e) {
      errEl.textContent = e.message;
      errEl.hidden = false;
    }
  };
  dlg.classList.remove('closing');
  dlg.showModal();
  form.querySelector('input:not([type=hidden]), select')?.focus();
  return form;
}

// ---------------------------------------------------------------- 部品

/** ページヘッダー（アイコン・タイトル・説明・操作ボタン） */
function pageHeader(key, title, desc, actions = '') {
  return `<header class="page-header">
    <div class="page-title">
      <span class="icon-wrap">${icon(key)}</span>
      <div><h2>${esc(title)}</h2><p>${desc}</p></div>
    </div>
    ${actions ? `<div class="page-actions">${actions}</div>` : ''}
  </header>`;
}

/** カード */
function card(title, body, { count, extra = '', bodyClass = '' } = {}) {
  const head = title
    ? `<div class="card-head"><h3>${title}${count !== undefined ? ` <span class="count">${num(count)} 件</span>` : ''}</h3>${extra}</div>`
    : '';
  return `<section class="card">${head}${bodyClass === 'raw' ? body : `<div class="card-body ${bodyClass}">${body}</div>`}</section>`;
}

/**
 * テーブル。cols は '見出し' または ['見出し', 'num'|'center'] の配列。
 * 数値列は見出しも右寄せにして値と揃える。
 */
function table(cols, rows, empty = 'データがありません', emptyIcon = 'inbox') {
  if (!rows.length) return `<div class="empty">${icon(emptyIcon)}${esc(empty)}</div>`;
  const ths = cols.map(c => Array.isArray(c) ? `<th class="${c[1]}">${c[0]}</th>` : `<th>${c}</th>`).join('');
  const trs = rows.map((r, i) => r.replace(/^\s*<tr/, `<tr style="--i:${i}"`)).join('');
  return `<div class="table-wrap animate-rows"><table><thead><tr>${ths}</tr></thead><tbody>${trs}</tbody></table></div>`;
}

const badge = (text, kind) => `<span class="badge ${esc(kind)}">${esc(text)}</span>`;

function stockBar(p) {
  const max = Math.max(p.on_hand, p.safety_stock * 2, 1);
  const pct = Math.max(0, Math.min(100, (p.available / max) * 100));
  const cls = p.available <= 0 ? 'out' : p.low_stock ? 'low' : '';
  return `<div class="stock-bar"><span class="strong ${p.available <= 0 ? 'neg' : ''}">${num(p.available)}</span>
    <span class="bar"><i class="${cls}" style="width:${pct}%"></i></span></div>`;
}

const MOVEMENT_COLS = ['日時', '商品', '区分', ['実在庫', 'num'], ['引当', 'num'], ['変動後 (実在庫 / 引当)', 'num'], '参照', 'メモ', '操作者'];
function movementRow(m) {
  const d = v => (v > 0 ? `<span class="pos">+${num(v)}</span>` : v < 0 ? `<span class="neg">${num(v)}</span>` : '<span class="muted">—</span>');
  return `<tr>
    <td class="nowrap muted">${esc(m.created_at)}</td>
    <td><div class="product-cell"><span class="name">${esc(m.name)}</span>${sku(m.sku)}</div></td>
    <td>${badge(MOVEMENT_TYPES[m.type] ?? m.type, 'mv-' + m.type)}</td>
    <td class="num">${d(+m.delta_on_hand)}</td>
    <td class="num">${d(+m.delta_reserved)}</td>
    <td class="num">${num(m.on_hand_after)} / ${num(m.reserved_after)}</td>
    <td class="nowrap">${m.ref_type === 'order' ? `受注 #${esc(m.ref_id)}` : '<span class="muted">—</span>'}</td>
    <td>${esc(m.note)}</td>
    <td class="muted nowrap">${esc(m.actor)}</td>
  </tr>`;
}

/** 数値のカウントアップ */
function countUp(root, animate) {
  root.querySelectorAll('[data-count]').forEach(el => {
    const to = +el.dataset.count;
    if (!animate || reduceMotion || to === 0) { el.textContent = num(to); return; }
    const start = performance.now(), dur = 700;
    const step = t => {
      const p = Math.min(1, (t - start) / dur);
      el.textContent = num(Math.round(to * (1 - Math.pow(1 - p, 3))));
      if (p < 1) requestAnimationFrame(step);
    };
    requestAnimationFrame(step);
  });
}

// ---------------------------------------------------------------- 画面
// 各画面は load()（データ取得）と render(data)（描画・イベント設定）に分ける。
// 画面切替時はデータ取得と退場アニメーションを並行して行い、待ち時間を短くする。

const state = { q: '', status: '', productId: '' };

const views = {
  dashboard: {
    load: () => api('dashboard'),
    render(d) {
      const pending = (+d.sync.pending || 0) + (+d.sync.processing || 0);
      const failed = +d.sync.failed || 0;
      const tile = (i, ic, label, value, cls = '') =>
        `<div class="tile ${cls}" style="--i:${i}"><span class="icon-wrap">${icon(ic)}</span>
          <div><span>${label}</span><strong data-count="${value}">0</strong></div></div>`;

      return `
        ${pageHeader('dashboard', 'ダッシュボード', '在庫・受注・チャネル同期の状況をひと目で確認できます。')}
        <section class="tiles">
          ${tile(0, 'products', '登録商品数', d.products)}
          ${tile(1, 'orders', '出荷待ち受注', d.open_orders)}
          ${tile(2, 'alert', '在庫アラート', d.low_stock.length, d.low_stock.length ? 'warn' : 'ok')}
          ${tile(3, 'sync', '同期待ち', pending)}
          ${tile(4, 'x', '同期失敗', failed, failed ? 'danger' : 'ok')}
        </section>

        <div class="grid grid-main-side">
          ${card(`${icon('alert')}在庫アラート`, table(
            ['商品', ['実在庫', 'num'], ['引当', 'num'], ['有効在庫', 'num'], ['安全在庫', 'num']],
            d.low_stock.map(p => `<tr>
              <td><div class="product-cell"><span class="name">${esc(p.name)}</span>${sku(p.sku)}</div></td>
              <td class="num">${num(p.on_hand)}</td><td class="num">${num(p.reserved)}</td>
              <td class="num">${stockBar(p)}</td><td class="num">${num(p.safety_stock)}</td></tr>`),
            '在庫アラートはありません', 'check'), { count: d.low_stock.length, bodyClass: 'raw' })}

          ${card(`${icon('shield')}システム状態`, `
            <ul class="status-list">
              <li><span class="label">在庫と入出庫履歴の整合性</span>
                ${d.integrity.length ? badge(`不一致 ${d.integrity.length} 件`, 'imp-error') : badge('一致', 'imp-ok')}</li>
              <li><span class="label">チャネル同期</span>
                ${failed ? badge(`失敗 ${failed} 件`, 'sy-failed') : pending ? badge(`待機 ${pending} 件`, 'sy-pending') : badge('最新', 'sy-done')}</li>
              <li><span class="label">連携チャネル</span><span>${Object.values(d.channels).map(esc).join('・')}</span></li>
            </ul>
            ${d.integrity.length ? `<div class="card-body"><p class="alert danger">${icon('alert')}
              <span>在庫数と履歴の合計が一致しない商品があります：${d.integrity.map(r => esc(r.sku)).join(', ')}</span></p></div>` : ''}`,
            { bodyClass: 'raw' })}
        </div>

        ${card(`${icon('movements')}最近の入出庫`, table(MOVEMENT_COLS, d.movements.map(movementRow)),
          { bodyClass: 'raw', extra: `<a href="#/movements" class="muted">すべて表示 →</a>` })}`;
    },
    after: countUp,
  },

  products: {
    load: () => api('products', { params: { q: state.q } }),
    render(list) {
      return `
        ${pageHeader('products', '商品・在庫', '有効在庫 = 実在庫 − 引当（受注済み・未出荷）。各チャネルには有効在庫が自動で通知されます。',
          `<button class="primary" id="new-product">${icon('plus')}商品登録</button>`)}
        ${card('', `
          <div class="toolbar">
            <form id="search" class="search">${icon('search')}<input name="q" value="${esc(state.q)}" placeholder="SKU・商品名で検索" type="search"></form>
            <span class="spacer"></span><span class="muted">${num(list.length)} 件</span>
          </div>
          ${table(['商品', ['実在庫', 'num'], ['引当', 'num'], ['有効在庫', 'num'], ['安全在庫', 'num'], '更新日時', ['', 'num']], list.map(p => `
            <tr class="${p.low_stock ? 'row-warn' : ''}" data-row="${p.id}">
              <td><div class="product-cell"><span class="name">${esc(p.name)}</span>${sku(p.sku)}</div></td>
              <td class="num">${num(p.on_hand)}</td><td class="num">${num(p.reserved)}</td>
              <td class="num">${stockBar(p)}</td>
              <td class="num">${num(p.safety_stock)}</td>
              <td class="nowrap muted">${esc(p.updated_at)}</td>
              <td><div class="row-actions">
                <button class="small primary" data-act="inbound" data-id="${p.id}">入庫</button>
                <button class="small secondary" data-act="adjust" data-id="${p.id}">棚卸</button>
                <button class="small link" data-act="history" data-id="${p.id}">履歴</button>
              </div></td>
            </tr>`), state.q ? '該当する商品がありません' : '商品が登録されていません', 'products')}`, { bodyClass: 'raw' })}`;
    },
    bind(list) {
      const byId = Object.fromEntries(list.map(p => [p.id, p]));
      // 入力が止まったら自動で検索
      let t;
      const input = view.querySelector('#search input');
      input.oninput = () => { clearTimeout(t); t = setTimeout(() => { state.q = input.value.trim(); refresh(); }, 300); };
      view.querySelector('#search').onsubmit = ev => { ev.preventDefault(); clearTimeout(t); state.q = input.value.trim(); refresh(); };

      view.querySelector('#new-product').onclick = () => openDialog('商品登録', `
        <label>SKU<input name="sku" required maxlength="64" pattern="[A-Za-z0-9_.\\-]+" placeholder="例: TS-WHT-M"></label>
        <label>商品名<input name="name" required maxlength="255"></label>
        <label>安全在庫<input name="safety_stock" type="number" min="0" value="0" required></label>
        <label>初期在庫<input name="initial_qty" type="number" min="0" value="0" required></label>`,
        async fd => { const r = await post('product.create', Object.fromEntries(fd)); toast('商品を登録しました'); refresh(r.id); });

      view.querySelectorAll('button[data-act]').forEach(btn => btn.onclick = () => {
        const p = byId[btn.dataset.id];
        const head = `<p class="dlg-sub"><strong>${esc(p.name)}</strong> ${sku(p.sku)}<br>
          実在庫 ${num(p.on_hand)} ／ 引当 ${num(p.reserved)} ／ 有効在庫 <strong>${num(p.available)}</strong></p>`;
        if (btn.dataset.act === 'inbound') {
          openDialog('入庫登録', head + `
            <label>入庫数<input name="qty" type="number" min="1" required></label>
            <label>メモ<input name="note" placeholder="仕入先・伝票番号など" maxlength="255"></label>`,
            async fd => {
              await post('stock.inbound', { product_id: p.id, qty: fd.get('qty'), note: fd.get('note') || '入庫' });
              toast('入庫を登録しました'); refresh(p.id);
            });
        } else if (btn.dataset.act === 'adjust') {
          openDialog('棚卸調整', head + `
            <label>実棚数<input name="actual_qty" type="number" min="0" value="${p.on_hand}" required></label>
            <label>理由（必須）<input name="note" required maxlength="255" placeholder="破損・紛失・数え直し など"></label>`,
            async fd => {
              await post('stock.adjust', { product_id: p.id, actual_qty: fd.get('actual_qty'), note: fd.get('note') });
              toast('棚卸調整を登録しました'); refresh(p.id);
            }, '調整');
        } else {
          state.productId = String(p.id);
          location.hash = '#/movements';
        }
      });
    },
  },

  orders: {
    load: () => api('orders', { params: { status: state.status } }),
    render(list) {
      const seg = [['', 'すべて'], ...Object.entries(ORDER_STATUSES)]
        .map(([k, v]) => `<button type="button" data-status="${k}" class="${k === state.status ? 'active' : ''}">${v}</button>`).join('');
      return `
        ${pageHeader('orders', '受注', '受注登録時に在庫を引き当て、出荷確定で実在庫から差し引きます。',
          `<button class="primary" id="new-order">${icon('plus')}受注登録</button>`)}
        ${card('', `
          <div class="toolbar"><div class="segmented" id="status-filter">${seg}</div>
            <span class="spacer"></span><span class="muted">${num(list.length)} 件</span></div>
          ${table([['ID', 'num'], 'チャネル', '注文番号', '購入者', '明細', '状態', '受注日時', ['', 'num']], list.map(o => `
            <tr data-row="${o.id}">
              <td class="num muted">#${o.id}</td>
              <td class="nowrap">${esc(channelName(o.channel))}</td>
              <td>${sku(o.external_id)}</td>
              <td>${esc(o.customer_name) || '<span class="muted">—</span>'}</td>
              <td><div class="item-list">${o.items.map(i => `<div>${esc(i.name)} <span class="muted">× ${num(i.qty)}</span></div>`).join('')}</div></td>
              <td>${badge(ORDER_STATUSES[o.status] ?? o.status, 'st-' + o.status)}</td>
              <td class="nowrap muted">${esc(o.created_at)}</td>
              <td><div class="row-actions">
                ${o.status === 'reserved' ? `<button class="small primary" data-act="ship" data-id="${o.id}">${icon('truck')}出荷確定</button>` : ''}
                ${o.status === 'reserved' || o.status === 'shipped'
                  ? `<button class="small danger" data-act="cancel" data-id="${o.id}" data-shipped="${o.status === 'shipped' ? 1 : 0}">${o.status === 'shipped' ? '返品' : '取消'}</button>` : ''}
              </div></td>
            </tr>`), '受注がありません', 'orders')}`, { bodyClass: 'raw' })}`;
    },
    bind() {
      view.querySelector('#status-filter').onclick = ev => {
        const b = ev.target.closest('button[data-status]');
        if (!b || b.dataset.status === state.status) return;
        state.status = b.dataset.status;
        view.querySelectorAll('#status-filter button').forEach(x => x.classList.toggle('active', x === b));
        refresh();
      };
      view.querySelector('#new-order').onclick = newOrderDialog;
      view.querySelectorAll('button[data-act]').forEach(btn => btn.onclick = async () => {
        const id = +btn.dataset.id;
        if (btn.dataset.act === 'ship') {
          if (!confirm(`受注 #${id} を出荷確定します。実在庫から差し引かれます。`)) return;
          try {
            await withBusy(btn, () => post('order.ship', { id }));
            toast('出荷を確定しました'); refresh(id);
          } catch (e) { toast(e.message, true); }
        } else {
          const shipped = btn.dataset.shipped === '1';
          openDialog(shipped ? `受注 #${id} 返品` : `受注 #${id} 取消`, `
            <p class="dlg-sub">${shipped ? '出荷済みのため、返品として実在庫に戻します。' : '引当を解除し、有効在庫に戻します。'}</p>
            <label>理由<input name="reason" maxlength="255"></label>`,
            async fd => {
              await post('order.cancel', { id, reason: fd.get('reason') });
              toast(shipped ? '返品を登録しました' : '受注を取消しました'); refresh(id);
            }, shipped ? '返品登録' : '取消');
        }
      });
    },
  },

  import: {
    load: () => api('import.logs'),
    render(logs) {
      const webhookUrl = new URL('webhook.php?channel=mall_a', location.href.split('#')[0]).href;
      return `
        ${pageHeader('import', '注文取込', '各チャネルの注文を CSV または Webhook で取り込み、自動で在庫を引き当てます。')}
        <div class="grid grid-2">
          ${card(`${icon('file')}注文CSV取込`, `
            <p class="hint">列：注文番号, 購入者名, SKU, 数量（1行目はヘッダ）。同じ注文番号の行は1受注にまとめます。
              UTF-8 / Shift_JIS 対応。取込済みの注文番号は自動でスキップされます（二重引当防止）。</p>
            <form id="csv-form" class="fields">
              <label>チャネル<select name="channel" required>${channelOptions()}</select></label>
              <label>CSV ファイル<input type="file" name="file" accept=".csv,text/csv" required></label>
              <div class="inline-form"><button class="primary">${icon('import')}取込</button>
                <button type="button" class="link" id="sample-csv">${icon('download')}サンプルCSV</button></div>
            </form>`)}
          ${card(`${icon('link')}Webhook（自動取込）`, `
            <p class="hint">注文の発生・取消時に各チャネルから以下の URL へ POST されると、自動で在庫を引当・解除します。
              <code>X-Signature</code> ヘッダ（HMAC-SHA256）で送信元を検証します。</p>
            <div class="code-label">エンドポイント</div>
            <pre>POST ${esc(webhookUrl)}
X-Signature: hex(hmac_sha256(body, secret))</pre>
            <div class="code-label">リクエスト例</div>
            <pre>{"event":"order.created","external_id":"MA-1001",
 "customer_name":"山田 太郎",
 "items":[{"sku":"TS-WHT-M","qty":2}]}</pre>`)}
        </div>
        <div id="csv-result"></div>
        ${card(`${icon('movements')}取込ログ`, table(['日時', '経路', 'チャネル', '注文番号', '結果', 'メッセージ'], logs.map(l => `
          <tr><td class="nowrap muted">${esc(l.created_at)}</td><td>${l.source === 'csv' ? 'CSV' : 'Webhook'}</td>
          <td class="nowrap">${esc(channelName(l.channel))}</td><td>${l.external_id ? sku(l.external_id) : ''}</td>
          <td>${badge(IMPORT_RESULTS[l.result] ?? l.result, 'imp-' + l.result)}</td>
          <td>${esc(l.message)}</td></tr>`), 'ログはありません'), { count: logs.length, bodyClass: 'raw' })}`;
    },
    bind() {
      view.querySelector('#sample-csv').onclick = () => {
        const csv = '注文番号,購入者名,SKU,数量\nCSV-0001,田中 一郎,TS-WHT-M,1\nCSV-0001,田中 一郎,MUG-001,2\nCSV-0002,伊藤 美咲,TS-BLK-M,1\n';
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob(['﻿' + csv], { type: 'text/csv' }));
        a.download = 'orders_sample.csv';
        a.click();
        setTimeout(() => URL.revokeObjectURL(a.href), 1000);
      };
      view.querySelector('#csv-form').onsubmit = async ev => {
        ev.preventDefault();
        try {
          const r = await withBusy(ev.submitter || ev.target.querySelector('button.primary'), () => post('import.csv', new FormData(ev.target)));
          const resultHtml = card(`${icon('check')}取込結果`, `
            <div class="card-body"><p class="alert ${r.error ? 'warn' : 'ok'}">${icon(r.error ? 'alert' : 'check')}
              <span>成功 ${r.ok} 件 ／ 重複スキップ ${r.duplicate} 件 ／ エラー ${r.error} 件</span></p></div>` +
            table(['注文番号', 'CSV行', '結果', '内容'], r.details.map(x => `
              <tr><td>${sku(x.external_id)}</td><td class="muted">${esc(x.rows)}</td>
              <td>${badge(IMPORT_RESULTS[x.result], 'imp-' + x.result)}</td><td>${esc(x.message)}</td></tr>`)),
            { bodyClass: 'raw' });
          toast('CSV を取込みました');
          ev.target.reset();
          // ログを更新した後に結果を差し込む
          await refresh();
          const box = view.querySelector('#csv-result');
          box.innerHTML = resultHtml;
          box.firstElementChild.style.animation = 'rise .4s var(--ease) both';
          box.scrollIntoView({ behavior: reduceMotion ? 'auto' : 'smooth', block: 'nearest' });
        } catch (e) {
          toast(e.message, true);
        }
      };
    },
  },

  movements: {
    load: () => Promise.all([
      api('movements', { params: state.productId ? { product_id: state.productId } : {} }),
      api('products'),
    ]),
    render([list, products]) {
      return `
        ${pageHeader('movements', '入出庫履歴', 'すべての在庫変動を記録しています（削除・修正不可）。「参照」「操作者」から原因を追跡できます。')}
        ${card('', `
          <div class="toolbar">
            <select id="product-filter">
              <option value="">すべての商品</option>
              ${products.map(p => `<option value="${p.id}" ${String(p.id) === state.productId ? 'selected' : ''}>${esc(p.sku)}　${esc(p.name)}</option>`).join('')}
            </select>
            <span class="spacer"></span><span class="muted">${num(list.length)} 件</span>
          </div>
          ${table(MOVEMENT_COLS, list.map(movementRow), '履歴がありません', 'movements')}`, { bodyClass: 'raw' })}`;
    },
    bind() {
      view.querySelector('#product-filter').onchange = ev => { state.productId = ev.target.value; refresh(); };
    },
  },

  sync: {
    load: () => api('sync.queue'),
    render(list) {
      const counts = list.reduce((a, q) => (a[q.status] = (a[q.status] || 0) + 1, a), {});
      return `
        ${pageHeader('sync', '在庫同期', '在庫が変動すると各チャネルへの在庫通知を登録し、cron（bin/sync_worker.php）が1分毎に自動送信します。',
          `<button class="secondary" id="retry-sync" ${counts.failed ? '' : 'disabled'}>失敗分を再試行</button>
           <button class="primary" id="run-sync">${icon('sync')}今すぐ同期</button>`)}
        <section class="tiles">
          ${['pending', 'done', 'failed'].map((s, i) => `<div class="tile ${s === 'failed' && counts.failed ? 'danger' : s === 'done' ? 'ok' : ''}" style="--i:${i}">
            <span class="icon-wrap">${icon(s === 'pending' ? 'sync' : s === 'done' ? 'check' : 'x')}</span>
            <div><span>${SYNC_STATUSES[s]}</span><strong data-count="${counts[s] || 0}">0</strong></div></div>`).join('')}
        </section>
        ${card(`${icon('sync')}同期キュー`, `
          <div class="card-body"><p class="hint">送信直前に最新の有効在庫を読み込んで送るため、古い数値で上書きされることはありません。</p></div>
          ${table([['ID', 'num'], 'SKU', 'チャネル', '状態', ['送信数', 'num'], ['試行', 'num'], 'エラー', '登録', '処理'], list.map(q => `
            <tr><td class="num muted">${q.id}</td><td>${sku(q.sku)}</td><td class="nowrap">${esc(channelName(q.channel))}</td>
            <td>${badge(SYNC_STATUSES[q.status] ?? q.status, 'sy-' + q.status)}</td>
            <td class="num">${q.sent_quantity ?? '<span class="muted">—</span>'}</td><td class="num">${q.attempts}</td>
            <td class="neg">${esc(q.last_error)}</td>
            <td class="nowrap muted">${esc(q.created_at)}</td><td class="nowrap muted">${esc(q.processed_at)}</td></tr>`),
            'キューは空です', 'sync')}`, { bodyClass: 'raw', count: list.length })}`;
    },
    after: countUp,
    bind() {
      view.querySelector('#run-sync').onclick = async ev => {
        try {
          const r = await withBusy(ev.currentTarget, () => post('sync.run'));
          toast(`同期完了 ${r.done} 件 / 再試行待ち ${r.retry} 件 / 失敗 ${r.failed} 件`, r.failed > 0);
          refresh();
        } catch (e) { toast(e.message, true); }
      };
      view.querySelector('#retry-sync').onclick = async ev => {
        try {
          const r = await withBusy(ev.currentTarget, () => post('sync.retry'));
          toast(`${r.requeued} 件を再試行キューに戻しました`); refresh();
        } catch (e) { toast(e.message, true); }
      };
    },
  },
};

function newOrderDialog() {
  const lineHtml = `<div class="line"><input name="sku[]" placeholder="SKU" required><input name="qty[]" type="number" min="1" value="1" required aria-label="数量"><button type="button" class="small link" data-remove>削除</button></div>`;
  const form = openDialog('受注登録（手動）', `
    <label>チャネル<select name="channel" required>${channelOptions()}</select></label>
    <label>注文番号<input name="external_id" required maxlength="64"></label>
    <label>購入者名<input name="customer_name" maxlength="255"></label>
    <div class="lines-label">明細</div>
    <div id="lines">${lineHtml}</div>
    <div><button type="button" class="small secondary" id="add-line">${icon('plus')}明細追加</button></div>`,
    async fd => {
      const skus = fd.getAll('sku[]'), qtys = fd.getAll('qty[]');
      const r = await post('order.create', {
        channel: fd.get('channel'), external_id: fd.get('external_id'), customer_name: fd.get('customer_name'),
        items: skus.map((s, i) => ({ sku: s, qty: qtys[i] })),
      });
      toast('受注を登録し、在庫を引き当てました');
      refresh(r.id);
    });
  const lines = form.querySelector('#lines');
  form.querySelector('#add-line').onclick = () => { lines.insertAdjacentHTML('beforeend', lineHtml); lines.lastElementChild.querySelector('input').focus(); };
  lines.onclick = ev => {
    if (ev.target.matches('[data-remove]') && lines.children.length > 1) ev.target.parentElement.remove();
  };
}

// ---------------------------------------------------------------- ルーター・画面切替

let current = null;
let navToken = 0;

function skeleton() {
  return `<div class="page skeleton"><div class="sk sk-head"></div>
    <div class="sk-tiles">${'<div class="sk sk-tile"></div>'.repeat(4)}</div><div class="sk sk-block"></div></div>`;
}

function draw(name, data, { animate }) {
  const v = views[name];
  view.innerHTML = `<div class="page">${v.render(data)}</div>`;
  v.bind?.(data);
  v.after?.(view, animate);
  view.classList.remove('entering');
  if (animate && !reduceMotion) {
    void view.offsetWidth; // アニメーションを再始動
    view.classList.add('entering');
  }
}

/** 画面切替：退場アニメーションとデータ取得を並行。300ms 以上かかる場合のみスケルトンを表示 */
async function show(name) {
  if (!views[name]) name = 'dashboard';
  const token = ++navToken;
  const switching = current !== name;
  current = name;
  moveIndicator(name);
  if (switching) document.title = `${nav.querySelector(`[data-view="${name}"] span`)?.textContent ?? ''} | 在庫管理システム`;

  const dataP = views[name].load();
  if (!reduceMotion && view.firstElementChild) {
    view.classList.add('leaving');
    await sleep(120);
  }
  const slow = setTimeout(() => { if (token === navToken) { view.classList.remove('leaving'); view.innerHTML = skeleton(); } }, 300);

  try {
    const data = await dataP;
    if (token !== navToken) return; // 後から押された画面を優先
    clearTimeout(slow);
    view.classList.remove('leaving');
    draw(name, data, { animate: true });
    if (switching) { window.scrollTo({ top: 0 }); view.focus({ preventScroll: true }); }
  } catch (e) {
    clearTimeout(slow);
    if (token !== navToken) return;
    view.classList.remove('leaving');
    view.innerHTML = `<div class="page"><p class="alert danger">${icon('alert')}<span>${esc(e.message)}</span></p></div>`;
  }
}

/**
 * 同じ画面の再読み込み（操作後・検索・絞込み）。
 * 画面全体を作り直さず、スクロール位置と入力中のフォーカスを保ったまま中身だけ差し替える。
 * highlightId を渡すと、その行を一瞬ハイライトする。
 */
async function refresh(highlightId) {
  const name = current;
  const token = ++navToken;
  try {
    const data = await views[name].load();
    if (token !== navToken) return;
    const active = document.activeElement;
    const focusSel = active?.id ? `#${active.id}` : active?.closest('#search') ? '#search input' : null;
    const caret = active?.selectionStart;
    const y = window.scrollY;

    draw(name, data, { animate: false });

    window.scrollTo({ top: y });
    if (focusSel) {
      const el = view.querySelector(focusSel);
      el?.focus();
      if (el && caret != null && el.setSelectionRange) el.setSelectionRange(caret, caret);
    }
    if (highlightId) {
      const row = view.querySelector(`tr[data-row="${highlightId}"]`);
      row?.querySelectorAll('td').forEach(td => td.classList.add('flash'));
    }
  } catch (e) {
    toast(e.message, true);
  }
}

/** 選択中メニューの背景を滑らかに移動 */
function moveIndicator(name) {
  const link = nav.querySelector(`[data-view="${name}"]`);
  nav.querySelectorAll('a').forEach(a => {
    a.classList.toggle('active', a === link);
    if (a === link) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current');
  });
  const ind = nav.querySelector('.nav-indicator');
  if (!link || !ind) return;
  ind.style.transform = `translateY(${link.offsetTop}px)`;
  ind.style.height = `${link.offsetHeight}px`;
  requestAnimationFrame(() => ind.classList.add('ready'));
}

const routeFromHash = () => (location.hash.replace(/^#\/?/, '') || 'dashboard');
window.addEventListener('hashchange', () => show(routeFromHash()));
window.addEventListener('resize', () => moveIndicator(current));

// 初回表示時はメニュー背景をアニメーションさせずに配置
const ind = nav.querySelector('.nav-indicator');
ind.style.transition = 'none';
show(routeFromHash());
requestAnimationFrame(() => requestAnimationFrame(() => (ind.style.transition = '')));
