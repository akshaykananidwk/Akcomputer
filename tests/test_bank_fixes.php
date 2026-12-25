<?php
// November 2026 bank check: the statement is complete, and nothing in the books changes without a button press.
t_group('Bank check - November 2026');
$st = require __DIR__ . '/../includes/bank_stmt_nov2026.php';
t_eq('all 212 statement lines are in', count($st), 212, 0);
t_eq('they add up to the statement: 26,786.41 -> 2,31,611.90', round(array_sum(array_column($st, 1)), 2), 204825.49);
$src = file_get_contents(__DIR__ . '/../bank_fixes.php');
$oc = require __DIR__ . '/../includes/bank_stmt_oct2026.php';
t_eq('October: all 231 statement lines are in', count($oc), 231, 0);
t_eq('October adds up to the statement: 11,866.00 -> 26,786.41', round(array_sum(array_column($oc, 1)), 2), 14920.41);
$dc = require __DIR__ . '/../includes/bank_stmt_dec2026.php';
t_eq('December: all 65 statement lines (1-12 Dec) are in', count($dc), 65, 0);
t_eq('December adds up to the statement: 2,31,611.90 -> 1,61,624.62', round(array_sum(array_column($dc, 1)), 2), -69987.28);
$dr = require __DIR__ . '/../includes/bank_dates_2026.php';
t_ok('every month has its "same day as the bank" list, each entry moved by up to 3 days (three known longer ones)', count($dr) === 3 && count(array_filter(array_merge(...array_values($dr)), fn($r) => abs($r[0] - $r[1]) > 3)) === 3);
t_ok('a "_cash" key never swallows a fix whose own name ends in _cash', !preg_match("/'[a-z0-9_]*_cash' => \\[/", $src));
t_ok('moving a date checks the period lock on both days', strpos($src, 'is_period_locked($from) || is_period_locked($to)') !== false);
t_ok('a ticked bank line becomes an expense when money went out, income when it came in', strpos($src, "\$addLine(\$kind === 'out' ? 'exp' : 'in'") !== false);
t_ok('a moved payment date is checked against the period lock too', strpos($src, "\$dates[] = \$op[4]['pay_date']") !== false);
t_ok('only the admin can use it', strpos($src, "require_perm('cashbank.adjust')") !== false && strpos($src, 'is_full_admin()') !== false);
$post = strpos($src, "if (\$_SERVER['REQUEST_METHOD'] === 'POST' && \$bank)");
preg_match_all('/(UPDATE expenses|DELETE FROM|INSERT INTO (expenses|money_transfers))/', $src, $m, PREG_OFFSET_CAPTURE);
$fn = strpos($src, '$addLine = function'); $fnEnd = strpos($src, '};', $fn);
$outside = array_filter(array_column($m[0], 1), fn($o) => $o < $fn || $o > $fnEnd);   // the helper only runs when called
preg_match_all('/\$addLine\(/', $src, $calls, PREG_OFFSET_CAPTURE);
t_ok('books change only on a POST (the owner pressing a button)', $post && count($m[0]) >= 7 && min($outside) > $post && min(array_column($calls[0], 1)) > $post, count($m[0]));
t_ok('a multi-row fix needs every row found exactly once, changes them together, and keeps the old rows as proof',
    strpos($src, 'count($f) !== 1') !== false && strpos($src, 'beginTransaction()') !== false && strpos($src, 'json_encode(array_column($rows, 1)') !== false);
t_ok('a line already typed in by hand is not offered again', strpos($src, "\$done[\$key] = 'already in the books'") !== false);
t_ok('every change checks the period lock and is logged', substr_count($src, 'is_period_locked(') >= 3 && strpos($src, "log_activity('bank_fix_nov2026'") !== false);
t_ok('an expense is changed only when exactly one matches', strpos($src, 'count($e) !== 1') !== false);
t_ok('the page is in the Cash & Bank menu', strpos(file_get_contents(__DIR__ . '/../includes/menu.php'), "'bank_fixes.php'") !== false);
