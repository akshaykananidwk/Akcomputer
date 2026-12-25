<?php
// Regression suite for the money, stock and permission rules.
// Run from the project root:  php tests/run.php
//
// Everything runs inside ONE transaction that is rolled back at the end,
// so the suite is safe to run against a copy of live data and leaves the
// database exactly as it found it.

if (PHP_SAPI !== 'cli') { http_response_code(403); die('CLI only'); }

define('AK_EARN_DRY_RUN', true);   // never send test data to the real AK Earn master
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib.php';

echo "\n\033[1mAK Computer — regression suite\033[0m\n";
echo str_repeat('─', 58) . "\n";

// one real order through api.php, as the phone app sends it - in its own process, because the API ends with exit
$runApp = fn(...$a) => json_decode((string)strstr((string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/app_order.php') . ' ' . implode(' ', array_map('escapeshellarg', $a)) . ' 2>&1'), '{"app_order"'), true) ?: [];
$APP_ORDER = ['alert' => $runApp('worder', '99781 23146'), 'none' => $runApp('worder', ''), 'catalog' => $runApp('catalog', '99781 23146')];

$pdo = db();
$pdo->beginTransaction();

try {
    foreach (['money', 'payments', 'stock', 'permissions', 'health', 'settlement', 'dashboard', 'customer', 'purchase', 'ai', 'market', 'campaign', 'forecast', 'scaling', 'reports', 'api', 'voice', 'wa_buttons', 'tenant', 'biz', 'ui', 'hr', 'books', 'security2', 'connect', 'mail', 'accounting_audit', 'paylink', 'ledger', 'item_limits', 'attendance_rules', 'category_plan', 'expense_ai', 'party_merge', 'mobile_first', 'items_list', 'credit_card', 'ak_earn', 'serial_optional', 'sold_on_day', 'store', 'store_account', 'item_content', 'item_names', 'blog', 'captcha', 'launch', 'site_visits', 'bank_fixes', 'seo_audit'] as $suite) {
        require __DIR__ . '/test_' . $suite . '.php';
    }
} catch (Throwable $e) {
    echo "\n\033[31mSUITE CRASHED:\033[0m " . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
    $GLOBALS['_t']['fail']++;
    $GLOBALS['_t']['fails'][] = 'suite crashed: ' . $e->getMessage();
}

$pdo->rollBack(); // nothing the tests did is kept

// ...but the dashboard's cache is a FILE, and a file does not roll back.
// A suite run renders those summaries from its own fixtures, and the JSON
// left behind would then be served to a live owner for up to its TTL - real
// screens showing numbers that no longer exist in the database. Dropping it
// here costs one cache miss and closes that window.
foreach (glob(__DIR__ . '/../uploads/cache/*.json') as $stale) @unlink($stale);
echo "\n\033[90m(all test data rolled back)\033[0m\n";
exit(t_summary());
