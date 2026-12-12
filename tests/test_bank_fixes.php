<?php
// November 2026 bank check: the statement is complete, and nothing in the books changes without a button press.
t_group('Bank check - November 2026');
$st = require __DIR__ . '/../includes/bank_stmt_nov2026.php';
t_eq('all 212 statement lines are in', count($st), 212, 0);
t_eq('they add up to the statement: 26,786.41 -> 2,31,611.90', round(array_sum(array_column($st, 1)), 2), 204825.49);
$src = file_get_contents(__DIR__ . '/../bank_fixes.php');
t_ok('only the admin can use it', strpos($src, "require_perm('cashbank.adjust')") !== false && strpos($src, 'is_full_admin()') !== false);
t_ok('books change only on a POST (the owner pressing a button)', preg_match_all('/UPDATE expenses|INSERT INTO (expenses|money_transfers)/', $src) === 4
    && strpos($src, "if (\$_SERVER['REQUEST_METHOD'] === 'POST' && \$bank)") < strpos($src, 'UPDATE expenses'));
t_ok('every change checks the period lock and is logged', substr_count($src, 'is_period_locked(') >= 3 && strpos($src, "log_activity('bank_fix_nov2026'") !== false);
t_ok('an expense is changed only when exactly one matches', strpos($src, 'count($e) !== 1') !== false);
t_ok('the page is in the Cash & Bank menu', strpos(file_get_contents(__DIR__ . '/../includes/menu.php'), "'bank_fixes.php'") !== false);
