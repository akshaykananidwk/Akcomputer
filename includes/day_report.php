<?php
// 🌙 The owner's end-of-day WhatsApp report: sales, money in/out, purchase,
// expenses by head, and what is due on both sides till today - one plain-text
// message laid out with WhatsApp's own *bold* / _italic_ so it reads well on
// a phone and can be shown to anyone. Sent by Scheduled Reports (report key
// 'day_full'), normally at 10 PM.
require_once __DIR__ . '/dashboard.php';

function day_report_inr($n) { $n = round((float)$n); return ($n < 0 ? '-' : '') . '₹' . preg_replace('/\.00$/', '', money(abs($n))); }

/** "↑ 12% vs yesterday" - only when yesterday had something to compare with. */
function day_report_trend($now, $before) {
    if ($before < 1) return '';
    $p = round(($now - $before) / $before * 100);
    return $p === 0.0 || $p == 0 ? '  _(same as yesterday)_' : '  _(' . ($p > 0 ? '▲ ' : '▼ ') . abs($p) . '% vs yesterday)_';
}

function day_report_message($date = null, $locId = null) {
    $d = $date ?: today();
    $y = date('Y-m-d', strtotime("$d -1 day"));
    $mStart = substr($d, 0, 8) . '01';
    $shop = setting('app_name', 'AK Computer');
    $L = $locId ? ' AND location_id = ' . (int)$locId : '';
    $sL = $locId ? ' AND s.location_id = ' . (int)$locId : '';
    $line = '━━━━━━━━━━━━━━━━━━';
    $o = [];

    // ---- sales
    $s = row("SELECT COUNT(*) c, COALESCE(SUM(total),0) t FROM sales WHERE is_cancelled = 0 AND sale_date = ?$L", [$d]);
    $sy = (float)val("SELECT COALESCE(SUM(total),0) FROM sales WHERE is_cancelled = 0 AND sale_date = ?$L", [$y]);
    $ret = (float)val("SELECT COALESCE(SUM(total),0) FROM sales_returns WHERE return_date = ?$L", [$d]);
    $cost = (float)val("SELECT COALESCE(SUM(" . profit_cost_sql() . "),0) FROM sale_items si JOIN sales s ON s.id = si.sale_id JOIN items i ON i.id = si.item_id
                        WHERE s.is_cancelled = 0 AND s.sale_date = ?$sL", [$d]);
    $credit = (float)val("SELECT COALESCE(SUM(total - paid),0) FROM sales WHERE is_cancelled = 0 AND sale_date = ?$L", [$d]);

    $o[] = "🌙 *$shop*";
    $o[] = '*Daily Business Report*';
    $o[] = '📅 ' . date('l, d M Y', strtotime($d));
    $o[] = $line;
    $o[] = '🧾 *SALES*';
    $o[] = 'Total sale: *' . day_report_inr($s['t']) . '*' . day_report_trend((float)$s['t'], $sy);
    $o[] = 'Bills: ' . (int)$s['c'] . ((int)$s['c'] ? '  ·  Avg bill: ' . day_report_inr($s['t'] / $s['c']) : '');
    if ($ret > 0.009) $o[] = 'Returns: −' . day_report_inr($ret);
    if ((float)$s['t'] > 0.009 && $cost > 0.009) $o[] = 'Gross profit (est.): *' . day_report_inr($s['t'] - $ret - $cost) . '*';
    if ($credit > 0.009) $o[] = 'Given on credit today: ' . day_report_inr($credit);

    // ---- money in / out (real money only - not discounts, contra or credit notes)
    $nc = "'" . implode("','", money_noncash_modes()) . "'";
    $pay = all("SELECT p.direction dir, COALESCE(pm.type, 'other') kind, COALESCE(pm.name, p.mode) mname, SUM(p.amount) amt
                FROM payments p LEFT JOIN payment_methods pm ON pm.code = p.mode
                WHERE p.pay_date = ? AND p.mode NOT IN ($nc) GROUP BY p.direction, kind, mname ORDER BY amt DESC", [$d]);
    $in = array_values(array_filter($pay, fn($r) => $r['dir'] === 'in'));
    $out = array_values(array_filter($pay, fn($r) => $r['dir'] === 'out'));
    $o[] = $line;
    $o[] = '💰 *MONEY RECEIVED*: *' . day_report_inr(array_sum(array_column($in, 'amt'))) . '*';
    foreach ($in as $r) $o[] = '   • ' . $r['mname'] . ': ' . day_report_inr($r['amt']);
    if ($out) {
        $o[] = '💸 *PAID TO SUPPLIERS*: ' . day_report_inr(array_sum(array_column($out, 'amt')));
        foreach ($out as $r) $o[] = '   • ' . $r['mname'] . ': ' . day_report_inr($r['amt']);
    }

    // ---- purchase
    $pu = row("SELECT COUNT(*) c, COALESCE(SUM(total),0) t FROM purchases WHERE is_cancelled = 0 AND purchase_date = ?$L", [$d]);
    $o[] = $line;
    $o[] = '🛒 *PURCHASE*: *' . day_report_inr($pu['t']) . '*' . ((int)$pu['c'] ? '  (' . (int)$pu['c'] . ' bill' . ((int)$pu['c'] > 1 ? 's' : '') . ')' : '');

    // ---- expenses by head
    $ex = all("SELECT category, SUM(amount) amt FROM expenses WHERE exp_date = ?$L GROUP BY category ORDER BY amt DESC", [$d]);
    $exT = array_sum(array_column($ex, 'amt'));
    $o[] = $line;
    $o[] = '📤 *EXPENSES*: *' . day_report_inr($exT) . '*';
    if (!$ex) $o[] = '   _No expense today_ ✅';
    $home = 0.0;
    foreach ($ex as $r) {
        $isHome = expense_is_home($r['category']); if ($isHome) $home += $r['amt'];
        $o[] = '   • ' . $r['category'] . ($isHome ? ' 🏠' : '') . ': ' . day_report_inr($r['amt']);
    }
    if ($home > 0.009 && $home < $exT - 0.009) $o[] = '   _Shop ' . day_report_inr($exT - $home) . ' · Home 🏠 ' . day_report_inr($home) . '_';
    $inT = array_sum(array_column($in, 'amt')); $outT = array_sum(array_column($out, 'amt')) + $exT;
    $o[] = $line;
    $o[] = '🧮 *NET MONEY TODAY*';
    $o[] = 'In ' . day_report_inr($inT) . '  −  Out ' . day_report_inr($outT) . '  =  *' . ($inT - $outT >= 0 ? '+' : '') . day_report_inr($inT - $outT) . '*';

    // ---- till today
    $bal = dash_balances();
    $cash = total_cash_in_hand();
    $bank = 0.0;
    foreach (all("SELECT id FROM bank_accounts WHERE is_active = 1 AND account_type <> 'credit_card'") as $b) $bank += bank_account_balance($b['id']);
    $o[] = $line;
    $o[] = '📊 *TILL TODAY*';
    $o[] = '🟢 To receive (customers): *' . day_report_inr($bal['receivable']) . '*';
    if (($bal['walkin_due'] ?? 0) > 0.009) $o[] = '   + walk-in bills unpaid: ' . day_report_inr($bal['walkin_due']);
    $o[] = '🔴 To pay (suppliers): *' . day_report_inr($bal['payable']) . '*';
    $o[] = '💵 Cash in hand: ' . day_report_inr($cash);
    $o[] = '🏦 Bank balance: ' . day_report_inr($bank);

    // ---- this month so far
    $ms = (float)val("SELECT COALESCE(SUM(total),0) FROM sales WHERE is_cancelled = 0 AND sale_date BETWEEN ? AND ?$L", [$mStart, $d]);
    $me = (float)val("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE exp_date BETWEEN ? AND ?$L", [$mStart, $d]);
    $mp = (float)val("SELECT COALESCE(SUM(total),0) FROM purchases WHERE is_cancelled = 0 AND purchase_date BETWEEN ? AND ?$L", [$mStart, $d]);
    $o[] = $line;
    $o[] = '📆 *' . strtoupper(date('F', strtotime($d))) . ' SO FAR*';
    $o[] = 'Sale: ' . day_report_inr($ms) . '  ·  Purchase: ' . day_report_inr($mp);
    $o[] = 'Expenses: ' . day_report_inr($me);
    $o[] = $line;
    $o[] = '_Sent automatically by ' . $shop . ' software · ' . date('h:i A') . '_';
    return implode("\n", $o);
}
