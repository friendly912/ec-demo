/**
 * Netlify 用デモ版のビルド（Node.js のみ・外部パッケージ不要）
 *   node netlify-demo/build.mjs   →  dist/ を生成
 *
 * 画面（app.js / app.css）とメニュー定義は PHP 版（public/）からそのまま取り込むため、
 * 画面を修正すれば PHP 版・デモ版の両方に反映される。
 * dist/ には静的ファイルだけを出力し、PHP のソースや設定ファイルは公開しない。
 */
import { readFileSync, writeFileSync, mkdirSync, copyFileSync, rmSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const dist = join(root, 'dist');

// ---- public/index.php の $menu 定義（['キー', '表示名', 'SVG'] の配列）を読み取る
const php = readFileSync(join(root, 'public/index.php'), 'utf8');
const menuBlock = php.match(/\$menu = \[([\s\S]*?)\n\];/);
if (!menuBlock) throw new Error('public/index.php に $menu が見つかりません');
const menu = [...menuBlock[1].matchAll(/\['(\w+)',\s*'([^']+)',\s*'([^']*)'\]/g)].map(m => ({ key: m[1], label: m[2], icon: m[3] }));
if (menu.length === 0) throw new Error('メニュー項目を読み取れませんでした');

const esc = s => s.replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
const json = v => JSON.stringify(v).replace(/</g, '\\u003c').replace(/&/g, '\\u0026');

const html = `<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="demo">
<title>在庫管理システム（デモ）</title>
<link rel="stylesheet" href="assets/app.css">
<link rel="stylesheet" href="assets/demo.css">
</head>
<body>
<div class="layout">
  <aside class="sidebar">
    <div class="brand">
      <span class="brand-mark" aria-hidden="true">
        <svg viewBox="0 0 24 24"><path d="M21 8 12 3 3 8v8l9 5 9-5z"/><path d="m3 8 9 5 9-5"/><path d="M12 13v8"/></svg>
      </span>
      <span class="brand-text">在庫管理<small>在庫自動更新</small></span>
    </div>
    <nav id="tabs" aria-label="メインメニュー">
      <span class="nav-indicator" aria-hidden="true"></span>
${menu.map(m => `      <a href="#/${m.key}" data-view="${m.key}">
        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">${m.icon}</svg>
        <span>${esc(m.label)}</span>
      </a>`).join('\n')}
    </nav>
  </aside>

  <main id="view" tabindex="-1"></main>
</div>
<div id="toast" role="status" aria-live="polite"></div>

<dialog id="dlg"><form method="dialog" id="dlg-form"></form></dialog>

<script>window.MENU_ICONS = ${json(Object.fromEntries(menu.map(m => [m.key, m.icon])))};</script>
<script src="assets/mock-api.js"></script>
<script src="assets/app.js"></script>
</body>
</html>
`;

rmSync(dist, { recursive: true, force: true });
mkdirSync(join(dist, 'assets'), { recursive: true });
writeFileSync(join(dist, 'index.html'), html);
copyFileSync(join(root, 'public/assets/app.js'), join(dist, 'assets/app.js'));
copyFileSync(join(root, 'public/assets/app.css'), join(dist, 'assets/app.css'));
copyFileSync(join(root, 'netlify-demo/mock-api.js'), join(dist, 'assets/mock-api.js'));
copyFileSync(join(root, 'netlify-demo/demo.css'), join(dist, 'assets/demo.css'));
copyFileSync(join(root, 'database/sample_orders.csv'), join(dist, 'sample_orders.csv'));

console.log(`dist/ を生成しました（メニュー ${menu.length} 項目）`);
