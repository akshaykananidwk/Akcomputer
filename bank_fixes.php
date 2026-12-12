<?php
// 🏦 Bank check - November 2026 (Bank of Baroda ...41902). The owner's bank
// statement was compared line by line with the Bank Ledger. This page:
//  - loads the 212 statement lines into Bank statement check (bank_lines - the
//    statement itself, not an accounting entry), and
//  - lists every difference found. A change to the books happens ONLY when the
//    owner presses its button (each one logged, period lock respected); what
//    needs a person's knowledge (who paid, a duplicate?) is shown with a link.
require_once __DIR__ . '/includes/init.php';
require_perm('cashbank.adjust');
if (!is_full_admin()) { flash('Only the admin can use the bank check.', 'error'); redirect('cash_bank.php'); }
$u = current_user();

$banks = all("SELECT * FROM bank_accounts WHERE is_active = 1 AND account_type <> 'credit_card'" . bank_hide_sql() . ' ORDER BY is_default DESC, id');
$bankId = (int)(post('bank') ?: get('bank'));
if (!$bankId) foreach ($banks as $b) if (preg_match('/41902$/', preg_replace('/\D/', '', (string)$b['account_number']))) { $bankId = (int)$b['id']; break; }
if (!$bankId && $banks) $bankId = (int)$banks[0]['id'];
$bank = $bankId ? row('SELECT * FROM bank_accounts WHERE id = ?', [$bankId]) : null;
$done = json_decode((string)setting('bank_fix_nov2026'), true) ?: [];
$mark = function ($k, $what) use (&$done) { $done[$k] = date('Y-m-d H:i') . ' · ' . $what; set_setting('bank_fix_nov2026', json_encode($done)); log_activity('bank_fix_nov2026', "$k: $what"); };
$bankPm = function () use ($bankId) { $code = (string)val("SELECT code FROM payment_methods WHERE type = 'bank' ORDER BY bank_account_id = ? DESC, code = 'bank' DESC, id LIMIT 1", [$bankId]) ?: 'bank'; return [$code, resolve_payment_target($code, $bankId)]; };

// the statement goes into Bank statement check (same rows a CSV upload makes) - once, on first open
if ($bank && empty($done['stmt_' . $bankId])) {
    $n = 0;
    foreach (require __DIR__ . '/includes/bank_stmt_nov2026.php' as [$d, $amt, $desc]) {
        $date = sprintf('2026-11-%02d', $d);
        $n += q('INSERT IGNORE INTO bank_lines (bank_account_id, line_date, description, amount, ref, fingerprint) VALUES (?,?,?,?,?,?)',
                [$bankId, $date, $desc, $amt, '', sha1($bankId . '|' . $date . '|' . $amt . '|' . $desc . '|nov26-' . $n)])->rowCount();
    }
    $mark('stmt_' . $bankId, "$n statement lines loaded");
}

// corrections that are clear from the statement: one button each
$fixes = [
    'interest' => ['➕ Bank interest ₹219 (01-11) is not in the books', 'The statement shows "Int.Pd" ₹219.00 on 01-11. It is added as other income on the bank.'],
    'playstore' => ['✏️ 16-11 "Software & AI" ₹12,377.09 → ₹12,493.75', 'The bank paid Play Store ₹12,493.75 that day (₹116.66 more than written).'],
    'petrol' => ['✏️ 06-11 "Petrol & Vehicle" ₹552 → ₹522', 'No ₹552 left the bank; ₹522 was paid on 05-11 to the same pump as the ₹660 entry. Most likely 522 was typed as 552.'],
];
$findExp = function ($date, $amt) use ($bankId) {
    return all('SELECT * FROM expenses WHERE exp_date BETWEEN DATE_SUB(?, INTERVAL 1 DAY) AND DATE_ADD(?, INTERVAL 1 DAY) AND ABS(amount - ?) < 0.005 AND (bank_account_id = ? OR mode <> \'cash\')', [$date, $date, $amt, $bankId]);
};
// step 2 (after the owner's second ledger, 12-12-2026): each needs every row found exactly once,
// all change together, and the old rows are kept in the log as proof
$more = [
    'fb' => ['✏️ 12-11 Marketing ₹440.80 → ₹448.40, and remove "Balance adjusted −₹7.60" (14-11)', 'Facebook Ads took ₹448.40 from the bank on 11-11. The −₹7.60 adjustment was covering that gap. Bank balance does not change.',
             [['exp', '2026-11-12', 440.80, 448.40], ['adj', '2026-11-14', 7.60, 'reduce', null]]],
    'adj3' => ['🗑️ Remove 3 balance adjustments: +₹31 (06-11), +₹2.21 (25-11), −₹307.16 (25-11)', 'No bank line is behind them; they only hid differences that are now fixed line by line.',
             [['adj', '2026-11-06', 31, 'add', null], ['adj', '2026-11-25', 2.21, 'add', null], ['adj', '2026-11-25', 307.16, 'reduce', null]]],
    'own' => ['❓ 11-11 Owner Drawings ₹288 + Personal Misc ₹60', 'No bank line for these. The ₹40 (09-11) + ₹175 + ₹115 (10-11) UPI payments are now in the books. If ₹288/₹60 are the same spends → remove them. If they were paid in cash → move them to Cash.',
             [['exp', '2026-11-11', 288, null], ['exp', '2026-11-11', 60, null]]],
];
$findAdj = function ($date, $amt, $dir) use ($bankId) {
    return all("SELECT * FROM money_transfers WHERE txn_type = 'bank_adjust' AND to_bank_id = ? AND txn_date = ? AND adjust_dir = ? AND ABS(amount - ?) < 0.005", [$bankId, $date, $dir, $amt]);
};
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $bank) {
    $do = (string)post('do');
    $key = preg_replace('/_cash$/', '', $do);
    if (isset($more[$key]) && empty($done[$key])) {
        $rows = [];
        foreach ($more[$key][2] as $op) {
            $f = $op[0] === 'exp' ? array_values(array_filter($findExp($op[1], $op[2]), fn($e) => $e['exp_date'] === $op[1])) : $findAdj($op[1], $op[2], $op[3]);
            if (count($f) !== 1 || is_period_locked($op[1])) { flash('₹' . money($op[2]) . ' on ' . dmy($op[1]) . (count($f) !== 1 ? ' was not found exactly once' : ' is in a locked period') . ' - nothing was changed. Fix it by hand.', 'error'); redirect('bank_fixes.php'); }
            $rows[] = [$op, $f[0]];
        }
        db()->beginTransaction();
        foreach ($rows as [$op, $r]) {
            if ($op[0] === 'adj') q('DELETE FROM money_transfers WHERE id = ?', [$r['id']]);
            elseif ($do === $key . '_cash') q("UPDATE expenses SET mode = 'cash', bank_account_id = NULL, payment_method_id = (SELECT id FROM payment_methods WHERE code = 'cash' LIMIT 1) WHERE id = ?", [$r['id']]);
            elseif ($op[3] === null) q('DELETE FROM expenses WHERE id = ?', [$r['id']]);
            else q('UPDATE expenses SET amount = ? WHERE id = ?', [$op[3], $r['id']]);
        }
        db()->commit();
        $mark($key, ($do === $key . '_cash' ? 'moved to cash: ' : 'done: ') . json_encode(array_column($rows, 1), JSON_UNESCAPED_UNICODE));
        flash('Done.'); redirect('bank_fixes.php');
    }
    if ($do === 'interest' && empty($done['interest'])) {
        if (is_period_locked('2026-11-01')) { flash(period_lock_message(), 'error'); redirect('bank_fixes.php'); }
        q("INSERT INTO money_transfers (txn_type, amount, adjust_dir, to_bank_id, txn_date, notes, status, created_by, counter) VALUES ('bank_adjust', 219, 'add', ?, '2026-11-01', 'Bank interest (statement 01-11-2026)', 'done', ?, 'income')", [$bankId, $u['id']]);
        $mark('interest', 'bank interest ₹219 added'); flash('Bank interest ₹219 added.');
    }
    foreach (['playstore' => ['2026-11-16', 12377.09, 12493.75], 'petrol' => ['2026-11-06', 552, 522]] as $k => [$d, $from, $to]) {
        if ($do !== $k || !empty($done[$k])) continue;
        $e = $findExp($d, $from);
        if (count($e) !== 1) { flash('That expense was not found exactly once - fix it on the Expenses page.', 'error'); redirect('bank_fixes.php'); }
        if (is_period_locked($e[0]['exp_date'])) { flash(period_lock_message(), 'error'); redirect('bank_fixes.php'); }
        q('UPDATE expenses SET amount = ? WHERE id = ?', [$to, $e[0]['id']]);
        $mark($k, "expense #{$e[0]['id']} {$e[0]['category']} ₹$from -> ₹$to"); flash("Expense changed to ₹" . money($to) . '.');
    }
    // a bank line with no entry: the owner says what it was
    if ($do === 'add_exp' || $do === 'add_income') {
        $key = 'line_' . preg_replace('/\W/', '', (string)post('key'));
        $d = (string)post('date'); $amt = round((float)post('amount'), 2);
        if (!empty($done[$key]) || $amt <= 0 || !preg_match('/^2026-11-\d\d$/', $d)) redirect('bank_fixes.php');
        if (is_period_locked($d)) { flash(period_lock_message(), 'error'); redirect('bank_fixes.php'); }
        if ($do === 'add_exp') {
            $cat = in_array(post('category'), expense_categories(), true) ? post('category') : 'Business Miscellaneous';
            [$code, [$pmId, $bId]] = $bankPm();
            q('INSERT INTO expenses (exp_date, category, amount, mode, bank_account_id, payment_method_id, notes, location_id, created_by) VALUES (?,?,?,?,?,?,?,?,?)',
              [$d, $cat, $amt, $code, $bId ?: $bankId, $pmId, 'From bank statement: ' . post('narr'), (int)$u['location_id'] ?: 1, $u['id']]);
            $mark($key, "expense $cat ₹$amt on $d");
        } else {
            q("INSERT INTO money_transfers (txn_type, amount, adjust_dir, to_bank_id, txn_date, notes, status, created_by, counter) VALUES ('bank_adjust', ?, 'add', ?, ?, ?, 'done', ?, 'income')",
              [$amt, $bankId, $d, 'From bank statement: ' . post('narr'), $u['id']]);
            $mark($key, "other income ₹$amt on $d");
        }
        flash('Added ₹' . money($amt) . '.');
    }
    if ($do === 'checked') { $mark('chk_' . preg_replace('/\W/', '', (string)post('key')), 'marked as checked'); }
    redirect('bank_fixes.php');
}

// bank lines with no entry in the books (from the comparison) - the owner says what each was
$bankOnly = [
    ['in19', '2026-11-19', 1271, 'nilsumaniya (UPI in)'], ['in30', '2026-11-30', 4400, 'bharthiraja51 (UPI in) - "Hari om pujariji ₹2,200" is in the books that day'],
    ['out23', '2026-11-23', 500, '9409340572 (UPI out)'], ['out09', '2026-11-09', 40, 'vyapar.17292 (UPI out)'],
    ['out10a', '2026-11-10', 175, 'gpay-1220421 (UPI out)'], ['out10b', '2026-11-10', 115, 'gpay-1220421 (UPI out)'],
    ['out26a', '2026-11-26', 20, 'gpay-1125836 (UPI out)'], ['out26b', '2026-11-26', 20, 'gpay-1220421 (UPI out)'],
    ['inrz16', '2026-11-16', 96.66, 'Razorpay payout - a ₹99 online payment after fee; no receipt for it in the books'],
    ['inrz25', '2026-11-25', 1.73, 'Razorpay paid ₹96.61 + ₹2.12 = ₹98.73; the books have ₹97 (INV-26-27-00479)'],
    ['inrz26', '2026-11-26', 193.32, 'Razorpay paid ₹22,805.96 = Ravi Baraiya ₹22,612.64 + ₹96.66 + ₹96.66; these two ₹96.66 have no receipt'],
    ['in05', '2026-11-05', 1, 'IMPS from Reliance (account check)'], ['in09', '2026-11-09', 2, 'Google (payment check)'],
];
// a line the books already have (entered by hand on the Expenses / Payment-In pages) shows as done
$have = [];
foreach (all("SELECT exp_date d, amount a FROM expenses WHERE bank_account_id = ? AND exp_date LIKE '2026-11-%'", [$bankId]) as $r) $have['out|' . $r['d'] . '|' . (float)$r['a']][] = 1;
foreach (all("SELECT pay_date d, amount a FROM payments WHERE direction = 'in' AND bank_account_id = ? AND pay_date LIKE '2026-11-%' UNION ALL SELECT txn_date, amount FROM money_transfers WHERE txn_type = 'bank_adjust' AND adjust_dir = 'add' AND to_bank_id = ? AND txn_date LIKE '2026-11-%'", [$bankId, $bankId]) as $r) $have['in|' . $r['d'] . '|' . (float)$r['a']][] = 1;
// entries in the books that no bank line explains - only a person knows; open and check
$softOnly = [
    ['vraj', '01-11 Receipt - Vraj Hospital ₹4,450', 'Not in the November statement. ₹4,450 − ₹4,231 (opening short) = ₹219, so it most likely came into the bank in October. Send the October statement to confirm before changing it.', 'payments.php'],
    ['walk1100', '28-11 Receipt - Walk-in ₹1,100 and 26-11 Cash withdrawn ₹1,100', 'INV-26-27-00488 also has ₹1,100 on 28-11; no withdrawal on the statement. The two cancel out, so the bank balance is right either way. If the receipt was written twice, delete both together.', 'payments.php'],
    ['oct', 'Opening balance on 01-11: books ₹22,555.41, bank ₹26,786.41 (₹4,231 short)', 'From October or before - send the October statement and the October Bank Ledger CSV.', 'cash_bank.php'],
];
$page_title = 'Bank check — November 2026';
include __DIR__ . '/includes/header.php';
?>
<style>.bfx{display:flex;flex-wrap:wrap;gap:8px 12px;justify-content:space-between;align-items:center;padding:10px 0;border-bottom:1px solid var(--border,#e5e7eb)}.bfx-m{flex:1 1 260px;min-width:0}.bfx>div:last-child{display:flex;flex-wrap:wrap;gap:6px;align-items:center}</style>
<div class="card">
  <h2>🏦 Bank check — November 2026</h2>
  <p class="muted">Statement: Bank of Baroda ...41902 · opening ₹26,786.41 · closing <b>₹2,31,611.90</b> (212 lines, every balance checked). The books showed ₹2,28,180.90 on 30-11.</p>
  <form method="get" style="display:flex;gap:8px;align-items:end;flex-wrap:wrap"><div><label>Bank account in the books</label>
    <select name="bank" onchange="this.form.submit()"><?php foreach ($banks as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)$b['id'] === $bankId ? 'selected' : '' ?>><?= e($b['account_name'] . ' · ' . $b['bank_name'] . ' ' . $b['account_number']) ?></option><?php endforeach; ?></select></div>
    <a class="btn btn-outline" href="bank_import.php?bank=<?= $bankId ?>">📄 See the statement matched line by line</a></form>
  <?php if (!empty($done['stmt_' . $bankId])): ?><p class="muted" style="margin-top:8px">✅ Statement loaded into the bank statement check (<?= e($done['stmt_' . $bankId]) ?>).</p><?php endif; ?>
</div>

<div class="card"><h3>1. Clear from the statement — press to fix</h3>
  <?php foreach ($fixes as $k => [$t, $why]): ?>
  <div class="bfx"><div class="bfx-m"><b><?= e($t) ?></b><div class="muted" style="font-size:13px"><?= e($why) ?></div></div>
    <div><?php if (!empty($done[$k])): ?><span class="badge badge-ok">✓ Done</span><div class="muted" style="font-size:12px"><?= e($done[$k]) ?></div>
    <?php else: ?><form method="post" onsubmit="return confirm('Apply this change to the books?')"><?= csrf_field() ?><input type="hidden" name="do" value="<?= $k ?>"><input type="hidden" name="bank" value="<?= $bankId ?>"><button class="btn btn-sm">Apply</button></form><?php endif; ?></div></div>
  <?php endforeach; ?>
  <?php foreach ($more as $k => [$t, $why]): ?>
  <div class="bfx"><div class="bfx-m"><b><?= e($t) ?></b><div class="muted" style="font-size:13px"><?= e($why) ?></div></div>
    <div><?php if (!empty($done[$k])): ?><span class="badge badge-ok">✓ Done</span>
    <?php else: ?><form method="post" onsubmit="return confirm('Apply this change to the books?')"><?= csrf_field() ?><input type="hidden" name="bank" value="<?= $bankId ?>"><button class="btn btn-sm" name="do" value="<?= $k ?>"><?= $k === 'own' ? 'Same spends - remove' : 'Apply' ?></button><?php if ($k === 'own'): ?> <button class="btn btn-sm btn-outline" name="do" value="own_cash">Paid in cash</button><?php endif; ?></form><?php endif; ?></div></div>
  <?php endforeach; ?>
</div>

<div class="card"><h3>2. In the bank, not in the books — say what it was</h3>
  <?php foreach ($bankOnly as [$k, $d, $amt, $narr]): $key = 'line_' . $k; $in = strpos($k, 'in') === 0; $hk = ($in ? 'in|' : 'out|') . $d . '|' . (float)$amt;
    if (empty($done[$key]) && !empty($have[$hk])) { array_pop($have[$hk]); $done[$key] = 'already in the books'; } ?>
  <div class="bfx"><div class="bfx-m"><b><?= dmy($d) ?> · <?= $in ? '+' : '−' ?>₹<?= money($amt) ?></b><div class="muted" style="font-size:13px"><?= e($narr) ?></div></div>
    <div><?php if (!empty($done[$key])): ?><span class="badge badge-ok">✓ <?= e($done[$key]) ?></span>
    <?php elseif ($in): ?>
      <a class="btn btn-sm" href="payments.php?action=new&dir=in">Payment-In from a party</a>
      <form method="post" style="display:inline" onsubmit="return confirm('Add ₹<?= money($amt) ?> as other income?')"><?= csrf_field() ?><input type="hidden" name="do" value="add_income"><input type="hidden" name="key" value="<?= $k ?>"><input type="hidden" name="date" value="<?= $d ?>"><input type="hidden" name="amount" value="<?= $amt ?>"><input type="hidden" name="narr" value="<?= e($narr) ?>"><button class="btn btn-sm btn-outline">Other income</button></form>
    <?php else: ?>
      <form method="post" style="display:flex;gap:6px" onsubmit="return confirm('Add ₹<?= money($amt) ?> as a bank expense?')"><?= csrf_field() ?><input type="hidden" name="do" value="add_exp"><input type="hidden" name="key" value="<?= $k ?>"><input type="hidden" name="date" value="<?= $d ?>"><input type="hidden" name="amount" value="<?= $amt ?>"><input type="hidden" name="narr" value="<?= e($narr) ?>">
        <select name="category" style="max-width:190px"><?php foreach (expense_categories() as $c): ?><option <?= $c === 'Business Miscellaneous' ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?></select><button class="btn btn-sm">Add expense</button></form>
    <?php endif; ?></div></div>
  <?php endforeach; ?>
</div>

<div class="card"><h3>3. In the books, not in the bank — please check</h3>
  <?php foreach ($softOnly as [$k, $t, $why, $link]): ?>
  <div class="bfx"><div class="bfx-m"><b><?= e($t) ?></b><div class="muted" style="font-size:13px"><?= e($why) ?></div></div>
    <div><a class="btn btn-sm btn-outline" href="<?= e($link) ?>">Open</a>
    <?php if (!empty($done['chk_' . $k])): ?><span class="badge badge-ok">✓ checked</span><?php else: ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="do" value="checked"><input type="hidden" name="key" value="<?= $k ?>"><button class="btn btn-sm btn-outline">Mark checked</button></form><?php endif; ?></div></div>
  <?php endforeach; ?>
</div>
<?php include __DIR__ . '/includes/footer.php';
