<?php
declare(strict_types=1);

session_start();
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$config = require __DIR__ . '/../src/bootstrap.php';
$channels = array_map(fn ($c) => $c['name'], $config['channels']);

// メニュー: [画面キー, 表示名, アイコン(SVG パス)]
$menu = [
    ['dashboard', 'ダッシュボード', '<rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/>'],
    ['products',  '商品・在庫',     '<path d="M21 8 12 3 3 8v8l9 5 9-5z"/><path d="m3 8 9 5 9-5"/><path d="M12 13v8"/>'],
    ['orders',    '受注',           '<rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4V3h6v1"/><path d="M9 10h6M9 14h6M9 18h3"/>'],
    ['import',    '注文取込',       '<path d="M12 3v12"/><path d="m7 10 5 5 5-5"/><path d="M4 15v4a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-4"/>'],
    ['movements', '入出庫履歴',     '<path d="M3 12a9 9 0 1 0 2.6-6.4L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l3 2"/>'],
    ['sync',      '在庫同期',       '<path d="M21 12a9 9 0 0 1-15.4 6.4L3 16"/><path d="M3 21v-5h5"/><path d="M3 12a9 9 0 0 1 15.4-6.4L21 8"/><path d="M21 3v5h-5"/>'],
];
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= htmlspecialchars($_SESSION['csrf'], ENT_QUOTES) ?>">
<title>在庫管理システム</title>
<link rel="stylesheet" href="assets/app.css">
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
      <?php foreach ($menu as [$key, $label, $icon]): ?>
        <a href="#/<?= $key ?>" data-view="<?= $key ?>">
          <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><?= $icon ?></svg>
          <span><?= htmlspecialchars($label) ?></span>
        </a>
      <?php endforeach; ?>
    </nav>
  </aside>

  <main id="view" tabindex="-1"></main>
</div>
<div id="toast" role="status" aria-live="polite"></div>

<dialog id="dlg"><form method="dialog" id="dlg-form"></form></dialog>

<script>
window.CHANNELS = <?= json_encode($channels, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
window.MENU_ICONS = <?= json_encode(array_column($menu, 2, 0), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
</script>
<script src="assets/app.js"></script>
</body>
</html>
