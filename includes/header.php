<?php
$u = current_user();
$page_title = $page_title ?? 'AK Computer';
$app_name = setting('app_name', 'AK Computer');

$_navMenu = nav_menu();
$_isSuper = function_exists('is_super_admin') && is_super_admin();   // the platform's login: no shop figures anywhere

// Notification bell: a small real, aggregated count (not decorative) - low
// stock items + this staff member's pending handovers + overdue unpaid
// bills, each gated by the same permission that page itself requires.
$_notifItems = [];
if ($u && !$_isSuper) {
    if (can('stock.view')) {
        $_lowStock = (int)val("SELECT COUNT(*) FROM (SELECT i.id, i.min_stock, COALESCE(SUM(s.qty),0) q FROM items i LEFT JOIN stock s ON s.item_id = i.id
                               WHERE i.is_active = 1 AND i.item_type <> 'service' AND i.min_stock > 0 GROUP BY i.id, i.min_stock HAVING q < i.min_stock) x");
        if ($_lowStock) $_notifItems[] = ['label' => $_lowStock . ' item(s) low on stock', 'href' => 'reports.php?r=low'];
    }
    $_myHandoversN = (int)val("SELECT COUNT(*) FROM handovers WHERE staff_id = ? AND status = 'pending' AND type = 'issue'", [$u['id']]);
    if ($_myHandoversN) $_notifItems[] = ['label' => $_myHandoversN . ' handover(s) pending your accept', 'href' => 'my_stock.php'];
    if (can('payments.view')) {
        $_overdue = (int)val("SELECT COUNT(*) FROM sales WHERE status <> 'paid' AND is_cancelled = 0 AND due_date IS NOT NULL AND due_date < CURDATE()");
        if ($_overdue) $_notifItems[] = ['label' => $_overdue . ' bill(s) overdue', 'href' => 'payments.php'];
    }
}
if ($u && !$_isSuper) {
    try {
        $_chatNew = (int)val('SELECT COUNT(*) FROM chat_messages WHERE from_user <> ? AND (to_user IS NULL OR to_user = ?) AND id > COALESCE((SELECT last_id FROM chat_reads WHERE user_id = ?), 0)',
                             [$u['id'], $u['id'], $u['id']]);
        if ($_chatNew) $_notifItems[] = ['label' => $_chatNew . ' new staff chat message' . ($_chatNew === 1 ? '' : 's'), 'href' => 'chat.php'];
    } catch (Exception $e) { /* before v89 */ }
}
$_notifCount = count($_notifItems);

$_navCur = basename($_SERVER['SCRIPT_NAME']);

function nav_visible_items($items) {
    $out = [];
    foreach ($items as $it) {
        if ($it[2] === null || can($it[2])) $out[] = $it;
    }
    return $out;
}

// Theme: no row in user_preferences = "auto" = follow the OS
// (prefers-color-scheme, handled purely in CSS) - the data-theme attribute
// is only emitted for an explicit light/dark choice made via the avatar
// menu toggle, so it can override the OS setting in either direction.
$_theme = $u ? user_pref($u['id'], 'theme', 'auto') : 'auto';
$_ui = ui_prefs();
$_uiClass = trim(($_ui['text'] !== 'normal' ? 't-' . $_ui['text'] : '') . ($_ui['cbsafe'] ? ' cb-safe' : ''));
?><!DOCTYPE html>
<html lang="<?= e(in_array($_ui['lang'], ['gu', 'hi'], true) ? $_ui['lang'] : 'en') ?>"<?= $_theme !== 'auto' ? ' data-theme="' . e($_theme) . '"' : '' ?><?= $_uiClass ? ' class="' . e($_uiClass) . '"' : '' ?>>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#1a56db">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<link rel="manifest" href="manifest.php">
<link rel="icon" href="assets/icon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="assets/icon-192.png">
<title><?= e($page_title) ?> - <?= e($app_name) ?></title>
<link rel="stylesheet" href="assets/style.css?v=<?= asset_v('style.css') ?>">
<?php if (in_phone_app()): ?><script src="assets/appshim.js?v=<?= asset_v('appshim.js') ?>"></script><?php endif; ?>
</head>
<body>
<?php if ($u): ?>
<header class="topbar">
  <button class="menu-btn" id="menuBtn" aria-label="Menu"><?= icon('menu', 22) ?></button>
  <div class="topbar-title"><?= e($page_title) ?></div>
  <div class="topbar-search no-print"<?= $_isSuper ? ' style="display:none"' : '' ?>>
    <?= icon('search', 16) ?>
    <input type="text" id="navSearch" placeholder="Search menu..." autocomplete="off">
    <div class="topbar-search-results" id="navSearchResults"></div>
  </div>
  <div class="topbar-user">
    <div class="topbar-bell" id="bellBtn">
      <?= icon('bell', 20) ?>
      <?php if ($_notifCount): ?><span class="bell-badge"><?= $_notifCount > 9 ? '9+' : $_notifCount ?></span><?php endif; ?>
      <div class="bell-panel" id="bellPanel">
        <?php if ($_notifItems): foreach ($_notifItems as $_ni2): ?>
          <a href="<?= e($_ni2['href']) ?>"><?= e($_ni2['label']) ?></a>
        <?php endforeach; else: ?>
          <div class="bell-empty">No notifications</div>
        <?php endif; ?>
      </div>
    </div>
    <div class="topbar-avatar" id="avatarBtn" title="<?= e($u['name']) ?>">
      <?= e(mb_strtoupper(mb_substr($u['name'], 0, 1))) ?>
      <div class="avatar-panel" id="avatarPanel">
        <div class="avatar-panel-name"><?= e($u['name']) ?><span><?= $_isSuper ? '👑 Super Admin' : e($u['role_name']) . ' · ' . e($u['location_name']) ?></span></div>
        <a href="my_account.php"><?= icon('gear', 16) ?> My Account</a>
        <!-- the live online store's home page (Display & language is under My Account) -->
        <?php if (!$_isSuper): ?><a href="catalog.php" target="_blank" rel="noopener">🌐 <span>Live Website</span></a><?php endif; ?>
        <button type="button" id="themeToggleBtn" data-theme="<?= e($_theme) ?>"><?= icon('moon', 16) ?> <span id="themeToggleLabel"><?= $_theme === 'dark' ? 'Light Mode' : ($_theme === 'light' ? 'Auto Theme' : 'Dark Mode') ?></span></button>
        <a href="logout.php" onclick="return confirm('Logout?')"><?= icon('log-out', 16) ?> Logout</a>
      </div>
    </div>
  </div>
</header>
<div class="sidebar-overlay" id="sidebarOverlay"></div>
<nav class="sidebar" id="sidebar">
  <div class="sidebar-head">
    <div class="sidebar-avatar"><?= $_isSuper ? '👑' : '🏪' ?></div>
    <div>
      <div class="sidebar-appname"><?= $_isSuper ? 'Super Admin' : e($app_name) ?></div>
      <div class="sidebar-username"><?= $_isSuper ? e($u['name']) . '<br>All shops on this software' : e($u['name']) . ' · ' . e($u['role_name']) . '<br>' . e($u['location_name']) ?></div>
    </div>
  </div>
  <div class="sidebar-search no-print"<?= $_isSuper ? ' style="display:none"' : '' ?>>
    <?= icon('search', 16) ?>
    <input type="text" id="sidebarSearch" placeholder="Search parties, items, bills..." autocomplete="off">
  </div>
  <div class="sidebar-search-results" id="sidebarSearchResults"></div>
  <div class="sidebar-links">
  <?php foreach ($_navMenu as $_nm): ?>
    <?php if ($_nm[0] === 'link'):
        if ($_nm[4] !== null && !can($_nm[4])) continue; ?>
      <a href="<?= $_nm[1] ?>" class="nav-link <?= $_navCur === $_nm[1] ? 'active' : '' ?>"><span class="nav-ico"><?= icon($_nm[2]) ?></span><?= $_nm[3] ?></a>
    <?php else:
        $_navItems = nav_visible_items($_nm[4]);
        if (!$_navItems) continue;
        $_navOpen = false;
        foreach ($_navItems as $_ni) if (basename(parse_url($_ni[0], PHP_URL_PATH)) === $_navCur) $_navOpen = true;
    ?>
      <div class="nav-group <?= $_navOpen ? 'open' : '' ?>" data-group="<?= $_nm[1] ?>">
        <button type="button" class="nav-group-head <?= $_navOpen ? 'active' : '' ?>">
          <span class="nav-ico"><?= icon($_nm[2]) ?></span><?= $_nm[3] ?><span class="nav-chev"><?= icon('chevron-right', 14) ?></span>
        </button>
        <div class="nav-sub">
        <?php foreach ($_navItems as $_ni): ?>
          <div class="nav-sub-row">
            <a href="<?= $_ni[0] ?>" class="<?= basename(parse_url($_ni[0], PHP_URL_PATH)) === $_navCur ? 'active' : '' ?>"><?= $_ni[1] ?></a>
            <?php if ($_ni[3] && ($_ni[4] === null || can($_ni[4]))): ?>
              <a href="<?= $_ni[3] ?>" class="nav-plus" title="Add new">＋</a>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
        </div>
      </div>
    <?php endif; ?>
  <?php endforeach; ?>
  </div>
  <div class="sidebar-foot">v<?= e(setting('app_version', '2.2.0')) ?></div>
</nav>

<?php if (!$_isSuper): ?>
<!-- quick action sheet (center + button) -->
<div class="sheet-overlay" id="sheetOverlay"></div>
<div class="action-sheet" id="actionSheet">
  <div class="sheet-handle"></div>
  <h3>Quick Actions</h3>
  <div class="sheet-grid">
    <?php
    $_navQuick = [
        ['sales.php?action=new', 'receipt', 'New Bill', 'sales.add'],
        ['estimates.php?action=new', 'receipt', 'Estimate', 'estimates.add'],
        ['purchases.php?action=new', 'box', 'Purchase', 'purchases.add'],
        ['payments.php?action=new&dir=in', 'arrow-down', 'Payment In', 'payments.add'],
        ['payments.php?action=new&dir=out', 'arrow-up', 'Payment Out', 'payments.add'],
        ['expenses.php', 'wallet', 'Expense', 'expenses.add'],
        ['repairs.php?action=new', 'tool', 'Repair Job', 'repairs.add'],
        ['tasks.php?action=new', 'tool', 'Task', 'tasks.add'],
        ['handover.php?action=new', 'handshake', 'Handover', 'handover.add'],
        ['challans.php?action=new', 'truck', 'Challan', 'challans.add'],
        ['parties.php?action=new', 'users', 'Party', 'parties.add'],
        ['items.php?action=new', 'box', 'Item', 'items.add'],
        ['sales_return.php?action=new', 'return', 'Sale Return', 'sales_return.add'],
        ['leads.php?action=new', 'handshake', 'Lead', 'leads.add'],
        ['tickets.php?action=new', 'bell', 'Ticket', 'tickets.add'],
        ['follow_ups.php?action=new', 'archive', 'Follow-up', 'followups.add'],
    ];
    foreach ($_navQuick as $_nq): if (!can($_nq[3])) continue; ?>
    <a href="<?= $_nq[0] ?>" class="sheet-item"><span><?= icon($_nq[1], 24) ?></span><?= $_nq[2] ?></a>
    <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>
<?php endif; ?>
<script>var CSRF_TOKEN = <?= json_encode(csrf_token()) ?>;<?php if ($_ui['lang'] !== 'en' && ($_dict = i18n_dict($_ui['lang']))): ?> var I18N = <?= json_encode($_dict, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;<?php endif; ?></script>
<script src="assets/app.js?v=<?= asset_v('app.js') ?>"></script>
<script src="assets/searchselect.js?v=<?= asset_v('searchselect.js') ?>"></script>
<?php unset($_navMenu, $_navItems, $_navQuick, $_nm, $_ni, $_nq, $_navOpen); ?>
<main class="content<?= $u ? '' : ' content-full' ?>">
<?php if ($u && !empty($_SESSION['impersonator_id'])): ?>
<div class="impersonate-bar">👁️ Viewing as <?= e($u['name']) ?> (<?= e($u['role_name']) ?>)
  <form method="post" action="users.php" style="display:inline">
    <?= csrf_field() ?><input type="hidden" name="do" value="stop_impersonate">
    <button type="submit" class="btn btn-sm">Back to Admin</button>
  </form>
</div>
<?php endif; ?>
<?php foreach (get_flashes() as $f): ?>
  <div class="flash flash-<?= e($f['type']) ?>"><?= e($f['msg']) ?><?php if (!empty($f['undo'])): ?>
    <form method="post" action="undo.php" style="display:inline;margin-left:8px"><?= csrf_field() ?><input type="hidden" name="t" value="<?= e($f['undo']) ?>"><button class="btn btn-sm btn-outline" type="submit">↩ Undo</button></form><?php endif; ?></div>
<?php endforeach; ?>
