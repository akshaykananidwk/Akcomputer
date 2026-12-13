<?php
// 🏦 Bank check - Bank of Baroda ...41902, October and November 2026. The owner's
// statements were compared line by line with the Bank Ledger. This page:
//  - loads the statement lines into Bank statement check (bank_lines - the
//    statement itself, not an accounting entry), and
//  - lists every difference found. A change to the books happens ONLY when the
//    owner presses its button (each one logged with the old rows, period lock
//    respected); what needs a person's knowledge is shown with a link.
require_once __DIR__ . '/includes/init.php';
require_perm('cashbank.adjust');
if (!is_full_admin()) { flash('Only the admin can use the bank check.', 'error'); redirect('cash_bank.php'); }
$u = current_user();
$m = in_array($mm = (string)(post('m') ?: get('m')), ['2026-10', '2026-11', '2026-12'], true) ? $mm : '2026-12';
$monthName = ['2026-10' => 'October', '2026-11' => 'November', '2026-12' => 'December'][$m];
$self = 'bank_fixes.php?m=' . $m;

$banks = all("SELECT * FROM bank_accounts WHERE is_active = 1 AND account_type <> 'credit_card'" . bank_hide_sql() . ' ORDER BY is_default DESC, id');
$bankId = (int)(post('bank') ?: get('bank'));
if (!$bankId) foreach ($banks as $b) if (preg_match('/41902$/', preg_replace('/\D/', '', (string)$b['account_number']))) { $bankId = (int)$b['id']; break; }
if (!$bankId && $banks) $bankId = (int)$banks[0]['id'];
$bank = $bankId ? row('SELECT * FROM bank_accounts WHERE id = ?', [$bankId]) : null;
$done = json_decode((string)setting('bank_fix_nov2026'), true) ?: [];
$mark = function ($k, $what) use (&$done) { $done[$k] = date('Y-m-d H:i') . ' · ' . $what; set_setting('bank_fix_nov2026', json_encode($done)); log_activity('bank_fix_nov2026', "$k: $what"); };
$bankPm = function () use ($bankId) { $code = (string)val("SELECT code FROM payment_methods WHERE type = 'bank' ORDER BY bank_account_id = ? DESC, code = 'bank' DESC, id LIMIT 1", [$bankId]) ?: 'bank'; return [$code, resolve_payment_target($code, $bankId)]; };
$cat0 = in_array('Owner Drawings / Personal', expense_categories(), true) ? 'Owner Drawings / Personal' : 'Business Miscellaneous';

// the statements go into Bank statement check (same rows a CSV upload makes) - once each
foreach (['stmt_' => ['nov2026', '2026-11', 'nov26-'], 'stmt10_' => ['oct2026', '2026-10', 'oct26-'], 'stmt12_' => ['dec2026', '2026-12', 'dec26-']] as $sk => [$file, $ym, $tag]) {
    if (!$bank || !empty($done[$sk . $bankId])) continue;
    $n = 0;
    foreach (require __DIR__ . "/includes/bank_stmt_$file.php" as $i => [$d, $amt, $desc]) {
        $date = sprintf('%s-%02d', $ym, $d);
        $n += q('INSERT IGNORE INTO bank_lines (bank_account_id, line_date, description, amount, ref, fingerprint) VALUES (?,?,?,?,?,?)',
                [$bankId, $date, $desc, $amt, '', sha1($bankId . '|' . $date . '|' . $amt . '|' . $desc . '|' . $tag . ($sk === 'stmt_' ? $n : $i))])->rowCount();
    }
    $mark($sk . $bankId, "$n statement lines loaded");
}

// November, first round: one button each
$fixes = $m !== '2026-11' ? [] : [
    'interest' => ['➕ Bank interest ₹219 (01-11) is not in the books', 'The statement shows "Int.Pd" ₹219.00 on 01-11. It is added as other income on the bank.'],
    'playstore' => ['✏️ 16-11 "Software & AI" ₹12,377.09 → ₹12,493.75', 'The bank paid Play Store ₹12,493.75 that day (₹116.66 more than written).'],
    'petrol' => ['✏️ 06-11 "Petrol & Vehicle" ₹552 → ₹522', 'No ₹552 left the bank; ₹522 was paid on 05-11 to the same pump as the ₹660 entry. Most likely 522 was typed as 552.'],
];
$findExp = function ($date, $amt) use ($bankId) {
    return all('SELECT * FROM expenses WHERE exp_date BETWEEN DATE_SUB(?, INTERVAL 1 DAY) AND DATE_ADD(?, INTERVAL 1 DAY) AND ABS(amount - ?) < 0.005 AND (bank_account_id = ? OR mode <> \'cash\')', [$date, $date, $amt, $bankId]);
};
// fixes made of several rows: every row must be found exactly once, all change
// together, and the old rows are kept in the log as proof. Ops:
//  exp  date amt  newAmt|null(delete)   (the "_cash" button moves it to Cash instead)
//  adj  date amt  dir  (delete)         pay  date amt dir [field => value]
//  b2b  date amt  newAmt (bank-to-bank sent from this bank)
//  newexp date amt category note        newinc date amt note
$cashPm = val("SELECT id FROM payment_methods WHERE code = 'cash' LIMIT 1") ?: null;
$more = ['2026-11' => [
    'fb' => ['✏️ 12-11 Marketing ₹440.80 → ₹448.40, and remove "Balance adjusted −₹7.60" (14-11)', 'Facebook Ads took ₹448.40 from the bank on 11-11. The −₹7.60 adjustment was covering that gap. Bank balance does not change.',
             [['exp', '2026-11-12', 440.80, 448.40], ['adj', '2026-11-14', 7.60, 'reduce']]],
    'adj3' => ['🗑️ Remove 3 balance adjustments: +₹31 (06-11), +₹2.21 (25-11), −₹307.16 (25-11)', 'No bank line is behind them; they only hid differences that are now fixed line by line.',
             [['adj', '2026-11-06', 31, 'add'], ['adj', '2026-11-25', 2.21, 'add'], ['adj', '2026-11-25', 307.16, 'reduce']]],
    'walk' => ['🔁 28-11 Receipt "Walk-in" ₹1,100 → Cash, and remove "Balance adjusted −₹1,100" (29-11)', 'The bank got ₹1,100 once on 28-11 (INV-26-27-00488). The second Walk-in ₹1,100 never reached the bank, and the −₹1,100 on 29-11 was cancelling it. If that receipt was written twice, delete it on the Payments page instead of moving it.',
             [['pay', '2026-11-28', 1100, 'in', ['mode' => 'cash', 'bank_account_id' => null, 'payment_method_id' => $cashPm], 'noref'], ['adj', '2026-11-29', 1100, 'reduce']]],
    'own' => ['❓ 11-11 Owner Drawings ₹288 + Personal Misc ₹60', 'No bank line for these. The ₹40 (09-11) + ₹175 + ₹115 (10-11) UPI payments are now in the books. If ₹288/₹60 are the same spends → remove them. If they were paid in cash → move them to Cash.',
             [['exp', '2026-11-11', 288, null], ['exp', '2026-11-11', 60, null]], true],
], '2026-10' => [
    'o_vraj' => ['📅 Vraj Hospital ₹4,450: date 01-11 → 31-10', 'The bank got ₹4,450 from skanani175 on 31-10 (October statement). In the books it is on 01-11, which made October ₹4,450 short and November ₹4,450 over.',
             [['pay', '2026-11-01', 4450, 'in', ['pay_date' => '2026-10-31']]]],
    'o_ashok15' => ['✏️ 15-10 Transfer to ASHOK D KANANI ₹30,691.81 → ₹30,693.81', 'The bank sent ₹30,693.81 that day (₹2 more than written).',
             [['b2b', '2026-10-15', 30691.81, 30693.81]]],
    'o_round' => ['✏️ 24-10 Way2web ₹5,168.40 → ₹5,168 and System Solution ₹63,614.40 → ₹63,614', 'The bank paid the round amounts. After this, each supplier shows ₹0.40 still due - true, and easy to settle as a discount.',
             [['pay', '2026-10-24', 5168.40, 'out', ['amount' => 5168]], ['pay', '2026-10-24', 63614.40, 'out', ['amount' => 63614]]]],
    'o_net' => ['🔁 07-10 Internet ₹1,027.82 → ₹706.82, and remove "Balance adjusted +₹320.80 - Nathi malta" (25-10)', 'Airtel took ₹706.82 on 06-10. ₹1,027.82 − ₹706.82 = ₹321; the +₹320.80 adjustment was covering it (20 paise left).',
             [['exp', '2026-10-07', 1027.82, 706.82], ['adj', '2026-10-25', 320.80, 'add']]],
    'o_adj51' => ['🔁 30-10 "Balance adjusted −₹51.44" → the two real lines', 'That day the bank paid ₹70 (vyapar.17787) and got ₹18.56 from Razorpay: ₹70 − ₹18.56 = ₹51.44. Same balance, now readable.',
             [['adj', '2026-10-30', 51.44, 'reduce'], ['newexp', '2026-10-30', 70, $cat0, 'vyapar.17787 (UPI out)'], ['newinc', '2026-10-30', 18.56, 'Razorpay payout']]],
    'o_rest390' => ['➕ The last ₹390: "Balance adjusted +₹390" on 31-10 (asked for by the owner on 12-12-2026)', 'Left after every line was matched: 17-10 ₹45,760 written vs ₹47,900 received from 7567194808 (−₹2,140), ₹2,000 paid to 9427772317 (+₹2,000), ₹250 from mdhussainpropatro (−₹250). Once those three are known, delete this and enter them properly.',
             [['newadj', '2026-10-31', 390, 'add', 'Bank check Oct 2026: 17-10 ₹2,140, ₹2,000 to 9427772317, ₹250 mdhussainpropatro - not yet explained']]],
    'o_wd' => ['✂️ 16-10 Cash withdrawn ₹2,500 → ₹500 on 14-10 + ₹2,000 on 16-10', 'The bank shows two ATM withdrawals (bobncr1): ₹500 on 14-10 and ₹2,000 on 16-10. Same total, right days.',
             [['split', '2026-10-16', 2500, 'bank_to_cash', 2000, '2026-10-14']]],
    'o_atm' => ['➕ 16-10 failed ATM ₹2,000 (hdfcatm) and its return on 19-10', 'The bank took ₹2,000 on 16-10 and gave it back on 19-10 (NFS reversal). Two matching entries, so each day\'s balance equals the bank\'s; the total does not change.',
             [['newadj', '2026-10-16', 2000, 'reduce', 'Failed ATM withdrawal hdfcatm (returned 19-10)'], ['newadj', '2026-10-19', 2000, 'add', 'NFS reversal of the failed ATM of 16-10']]],
    'o_rest_days' => ['📅 The ₹390 adjustment on its real days: +₹250 on 07-10 and +₹140 on 17-10 (press after the ₹390 one)', 'The ₹250 came in on 07-10 (mdhussainpropatro); on 17-10 ₹2,140 was short and ₹2,000 paid to 9427772317, net ₹140. Moving the ₹390 there makes every day of October equal the bank. Total does not change.',
             [['adj', '2026-10-31', 390, 'add'], ['newadj', '2026-10-07', 250, 'add', 'Bank check Oct 2026: ₹250 from mdhussainpropatro - not yet explained'], ['newadj', '2026-10-17', 140, 'add', 'Bank check Oct 2026: 17-10 ₹2,140 short less ₹2,000 to 9427772317 - not yet explained']]],
    'o_adj716' => ['🗑️ Remove "Balance adjusted −₹716" (16-10)', 'No bank line is behind it. The small UPI payments below are what really left the bank.',
             [['adj', '2026-10-16', 716, 'reduce']]],
    'o_s21a' => ['❓ 21-10 Owner Drawings ₹130', 'No bank line for it.', [['exp', '2026-10-21', 130, null]], true],
    'o_s21b' => ['❓ 21-10 Owner Drawings ₹145', 'No bank line for it.', [['exp', '2026-10-21', 145, null]], true],
    'o_s23a' => ['❓ 23-10 Owner Drawings ₹155', 'No bank line for it.', [['exp', '2026-10-23', 155, null]], true],
    'o_s23b' => ['❓ 23-10 Food & Meals ₹180', 'No bank line for it (the other ₹180 that day is in the bank).', [['exp', '2026-10-23', 180, null, 'Food & Meals']], true],
    'o_s25' => ['❓ 25-10 Owner Drawings ₹475', 'No bank line for it.', [['exp', '2026-10-25', 475, null]], true],
    'o_s27' => ['❓ 27-10 Personal Miscellaneous ₹527.16', 'No bank line for it.', [['exp', '2026-10-27', 527.16, null]], true],
    'o_s30' => ['❓ 30-10 Personal Miscellaneous ₹755', 'No bank line for it.', [['exp', '2026-10-30', 755, null]], true],
    'o_s31' => ['❓ 31-10 Food & Meals ₹150', 'No bank line for it.', [['exp', '2026-10-31', 150, null]], true],
], '2026-12' => [
    'd_dep' => ['✏️ 11-12 Cash deposited ₹15,000 → ₹10,000', 'The bank got two AEPS cash deposits of ₹5,000 on 11-12. The third ₹5,000 that day is Vishnu Trivedi\'s own UPI, already in the books as his receipt. So ₹5,000 more is still in cash.',
             [['mt', '2026-12-11', 15000, 'cash_to_bank', 10000]]],
    'd_way' => ['✏️ 04-12 Way2web ₹29,010 → ₹29,187, and remove "Balance adjusted −₹112" (04-12)', 'The bank sent Way2web ₹29,187 (₹177 more). The −₹112 adjustment and the ₹65 "Tea & Water" below were covering it.',
             [['pay', '2026-12-04', 29010, 'out', ['amount' => 29187]], ['adj', '2026-12-04', 112, 'reduce']]],
    'd_adj626' => ['🔁 10-12 "Balance adjusted −₹625.90" → the two real lines of 08-12', 'The bank paid ₹350.90 (mobile recharge) and ₹265 (gpay-1126193) on 08-12 = ₹615.90, ₹10 less than the adjustment.',
             [['adj', '2026-12-10', 625.90, 'reduce'], ['newexp', '2026-12-08', 350.90, 'Home Mobile & DTH', 'gpayrecharge2 (mobile recharge)'], ['newexp', '2026-12-08', 265, 'Home Groceries', 'gpay-1126193 (UPI out)']]],
    'd_corat' => ['🔁 12-12 "Balance adjusted +₹1,250 - Corat" → the two NEFTs of 11-12', 'The bank got ₹500 + ₹750 from Samagra Shiksha (Gogjsparsh) by NEFT on 11-12. Same balance, right day. (If it pays a bill, delete these and use Payment-In.)',
             [['adj', '2026-12-12', 1250, 'add'], ['newinc', '2026-12-11', 500, 'NEFT Samagra Shiksha (Gogjsparsh)'], ['newinc', '2026-12-11', 750, 'NEFT Samagra Shiksha (Gogjsparsh)']]],
    'd_t65' => ['❓ 04-12 Tea & Water ₹65', 'No bank line for it - most likely the rest of Way2web\'s ₹177.', [['exp', '2026-12-04', 65, null, 'Tea & Water']], true],
    'd_m410' => ['❓ 04-12 Personal Miscellaneous ₹410', 'No bank line for it.', [['exp', '2026-12-04', 410, null]], true],
    'd_t40' => ['❓ 02-12 Tea & Water ₹40', 'No bank line for it.', [['exp', '2026-12-02', 40, null]], true],
    'd_f90' => ['❓ 09-12 Food & Meals ₹90', 'No bank line for it.', [['exp', '2026-12-09', 90, null]], true],
]][$m];
$findAdj = function ($date, $amt, $dir) use ($bankId) {
    return all("SELECT * FROM money_transfers WHERE txn_type = 'bank_adjust' AND to_bank_id = ? AND txn_date = ? AND adjust_dir = ? AND ABS(amount - ?) < 0.005", [$bankId, $date, $dir, $amt]);
};
$find = function ($op) use ($findExp, $findAdj, $bankId) {
    switch ($op[0]) {
        case 'exp': $f = array_values(array_filter($findExp($op[1], $op[2]), fn($e) => $e['exp_date'] === $op[1] && (!isset($op[4]) || $e['category'] === $op[4])));
                    return isset($op[4]) ? array_slice($f, 0, 1) : $f;   // with a category: identical twins, either one will do
        case 'adj': return $findAdj($op[1], $op[2], $op[3]);
        case 'pay': return all('SELECT * FROM payments WHERE pay_date = ? AND ABS(amount - ?) < 0.005 AND direction = ? AND bank_account_id = ?' . (($op[5] ?? '') === 'noref' ? ' AND COALESCE(ref_id, 0) = 0' : ''), [$op[1], $op[2], $op[3], $bankId]);
        case 'split': return all("SELECT * FROM money_transfers WHERE txn_type = ? AND status = 'done' AND (to_bank_id = ? OR from_bank_id = ?) AND txn_date = ? AND ABS(amount - ?) < 0.005", [$op[3], $bankId, $bankId, $op[1], $op[2]]);
        case 'mt': return all("SELECT * FROM money_transfers WHERE txn_type = ? AND status = 'done' AND (to_bank_id = ? OR from_bank_id = ?) AND txn_date = ? AND ABS(amount - ?) < 0.005", [$op[3], $bankId, $bankId, $op[1], $op[2]]);
        case 'b2b': return all("SELECT * FROM money_transfers WHERE txn_type = 'bank_to_bank' AND status = 'done' AND from_bank_id = ? AND txn_date = ? AND ABS(amount - ?) < 0.005", [$bankId, $op[1], $op[2]]);
    }
    return [['id' => 0]];   // newexp / newinc / newadj: nothing to find
};
// a bank line with no entry: an expense or other income on this bank
$addLine = function ($kind, $d, $amt, $note, $cat = null) use ($bankId, $bankPm, $u) {
    if ($kind === 'exp') {
        [$code, [$pmId, $bId]] = $bankPm();
        q('INSERT INTO expenses (exp_date, category, amount, mode, bank_account_id, payment_method_id, notes, location_id, created_by) VALUES (?,?,?,?,?,?,?,?,?)',
          [$d, $cat, $amt, $code, $bId ?: $bankId, $pmId, 'From bank statement: ' . $note, (int)$u['location_id'] ?: 1, $u['id']]);
    } else {
        q("INSERT INTO money_transfers (txn_type, amount, adjust_dir, to_bank_id, txn_date, notes, status, created_by, counter) VALUES ('bank_adjust', ?, 'add', ?, ?, ?, 'done', ?, 'income')",
          [$amt, $bankId, $d, 'From bank statement: ' . $note, $u['id']]);
    }
};

// bank lines with no entry in the books (from the comparison) - the owner says what each was
$bankOnly = ['2026-11' => [
    ['in19', '2026-11-19', 1271, 'nilsumaniya (UPI in)'], ['in30', '2026-11-30', 4400, 'bharthiraja51 (UPI in) - "Hari om pujariji ₹2,200" is in the books that day'],
    ['out23', '2026-11-23', 500, '9409340572 (UPI out)'], ['out09', '2026-11-09', 40, 'vyapar.17292 (UPI out)'],
    ['out10a', '2026-11-10', 175, 'gpay-1220421 (UPI out)'], ['out10b', '2026-11-10', 115, 'gpay-1220421 (UPI out)'],
    ['out26a', '2026-11-26', 20, 'gpay-1125836 (UPI out)'], ['out26b', '2026-11-26', 20, 'gpay-1220421 (UPI out)'],
    ['inrz16', '2026-11-16', 96.66, 'Razorpay payout - a ₹99 online payment after fee; no receipt for it in the books'],
    ['inrz25', '2026-11-25', 1.73, 'Razorpay paid ₹96.61 + ₹2.12 = ₹98.73; the books have ₹97 (INV-26-27-00479)'],
    ['inrz26', '2026-11-26', 193.32, 'Razorpay paid ₹22,805.96 = Ravi Baraiya ₹22,612.64 + ₹96.66 + ₹96.66; these two ₹96.66 have no receipt'],
    ['in05', '2026-11-05', 1, 'IMPS from Reliance (account check)'], ['in09', '2026-11-09', 2, 'Google (payment check)'],
], '2026-10' => []][$m];
if ($m === '2026-10') {   // the October UPI lines nobody typed in (₹2,000 on 17-10 and ₹250 on 07-10 are left unticked: ask first)
    foreach ([[2, 50, 'gpay-1126305'], [5, 75, 'gpay-1220421'], [5, 310, '9712449112'], [6, 80, 'paytm.s2b7r2n'], [6, 60, 'ladhaniavesh'],
              [11, 50, 'ladhaniavesh'], [11, 60, 'bharatpe'], [12, 70, 'gpay-1220557'], [13, 130, 'vyapar.17569'], [13, 100, '9909066108'], [13, 90, 'gpay-1220529'],
              [14, 180, '7069226626'], [14, 70, 'gpay-1220421'], [14, 50, 'gpay-1220529'], [14, 294, 'gpay-1220882'], [14, 20, 'gpay-1220557'],
              [17, 140, 'q947627292'], [17, 2000, '9427772317'], [17, 45, 'paytm.s31x6me'], [18, 100, 'paytm.s19dlw8'], [19, 20, 'gpay-1219902'], [19, 50, 'gpay-1219902'],
              [21, 10, 'gpay-1220557'], [21, 30, 'gpay-1124434'], [21, 75, 'gpay-1219521'], [21, 55, 'gpay-1219521'],
              [22, 50, 'paytm.s18rlit'], [22, 60, '9979740979'], [22, 50, 'gpay-1219521'], [23, 50, 'gpay-1220421'], [23, 55, 'gpay-1219521'],
              [24, 55, 'gpay-1219521'], [24, 50, 'gpay-1219521'], [24, 200, 'vyapar.17876'], [24, 70, 'gpay-1220556'], [24, 60, 'q182122427'],
              [26, 50, 'paytm.s1ctfn6'], [26, 20, 'gpay-1220421'], [26, 55, '9725210128'], [26, 50, 'cnr 3419...'],
              [28, 50, '9979740979'], [28, 75, 'gpay-1219902'], [28, 20, 'gpay-1219521'], [28, 20, 'gpay-1219521'], [28, 30, 'gpay-1220421'],
              [29, 500, 'sadbhavnavrudha'], [29, 40, 'gpay-1220421'], [30, 20, '9909808355'], [31, 50, 'gpay-1220421']] as $i => [$d, $a, $n])
        $bankOnly[] = ['oout' . $i, sprintf('2026-10-%02d', $d), $a, "$n (UPI out)", $a < 1000];
    foreach ([[6, 2, 'Play Store refund'], [7, 2, 'Google Workspace (payment check)'], [7, 250, 'mdhussainpropatro - a customer? then use Payment-In'],
              [23, 1, 'IMPS API Banking payout'], [27, 47.84, 'Razorpay payout']] as $i => [$d, $a, $n])
        $bankOnly[] = ['oin' . $i, sprintf('2026-10-%02d', $d), $a, $n, $a !== 250];
}
if ($m === '2026-12') {
    foreach ([[3, 100, '7366946656'], [3, 50, '8282823135'], [3, 150, '8282823135'], [3, 310, 'gpay-1126193'], [12, 1, 'akshaykananidwk-6 (₹1 account check)']] as $i => [$d, $a, $n])
        $bankOnly[] = ['dout' . $i, sprintf('2026-12-%02d', $d), $a, "$n (UPI out)", true];
}
$lineKind = fn($k) => preg_match('/^[od]?in/', $k) ? 'in' : 'out';
// entries the books have on another day than the bank: one button per month moves them to the bank's day
$dateRows = (require __DIR__ . '/includes/bank_dates_2026.php')[$m] ?? [];
$findDated = function ($bd, $amt, $label) use ($bankId) {
    if (preg_match('/^Expense - (.+)$/', $label, $x))
        return ['expenses', 'exp_date', row('SELECT * FROM expenses WHERE exp_date = ? AND ABS(amount - ?) < 0.005 AND category = ? AND bank_account_id = ? ORDER BY id LIMIT 1', [$bd, $amt, $x[1], $bankId])];
    if (preg_match('/^(Receipt|Payment) - /', $label, $x))
        return ['payments', 'pay_date', row('SELECT * FROM payments WHERE pay_date = ? AND ABS(amount - ?) < 0.005 AND direction = ? AND bank_account_id = ? ORDER BY id LIMIT 1', [$bd, $amt, $x[1] === 'Receipt' ? 'in' : 'out', $bankId])];
    $tt = ['Cash withdrawn' => ['bank_to_cash', 'from_bank_id'], 'Cash deposited' => ['cash_to_bank', 'to_bank_id']][$label] ?? null;
    return $tt ? ['money_transfers', 'txn_date', row("SELECT * FROM money_transfers WHERE txn_type = ? AND {$tt[1]} = ? AND txn_date = ? AND ABS(amount - ?) < 0.005 AND status = 'done' ORDER BY id LIMIT 1", [$tt[0], $bankId, $bd, $amt])] : [null, null, null];
};

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $bank) {
    $do = (string)post('do');
    $key = preg_replace('/_cash$/', '', $do);
    if (isset($more[$key]) && empty($done[$key])) {
        $rows = [];
        foreach ($more[$key][2] as $op) {
            $f = $find($op);
            $dates = [$op[1]]; if ($op[0] === 'pay' && isset($op[4]['pay_date'])) $dates[] = $op[4]['pay_date']; if ($op[0] === 'split') $dates[] = $op[5];
            $locked = array_filter($dates, 'is_period_locked');
            if (count($f) !== 1 || $locked) { flash('₹' . money($op[2]) . ' on ' . dmy($op[1]) . (count($f) !== 1 ? ' was not found exactly once' : ' is in a locked period') . ' - nothing was changed. Fix it by hand.', 'error'); redirect($self); }
            $rows[] = [$op, $f[0]];
        }
        db()->beginTransaction();
        foreach ($rows as [$op, $r]) {
            if ($op[0] === 'adj') q('DELETE FROM money_transfers WHERE id = ?', [$r['id']]);
            elseif ($op[0] === 'split') {   // keep part of it on its day, the rest becomes a copy on the bank's other day
                q('UPDATE money_transfers SET amount = ? WHERE id = ?', [$op[4], $r['id']]);
                $c = $r; unset($c['id'], $c['created_at']); $c['amount'] = round($op[2] - $op[4], 2); $c['txn_date'] = $op[5];
                q('INSERT INTO money_transfers (' . implode(', ', array_keys($c)) . ') VALUES (' . implode(',', array_fill(0, count($c), '?')) . ')', array_values($c));
            }
            elseif ($op[0] === 'mt') q('UPDATE money_transfers SET amount = ? WHERE id = ?', [$op[4], $r['id']]);
            elseif ($op[0] === 'b2b') q('UPDATE money_transfers SET amount = ? WHERE id = ?', [$op[3], $r['id']]);
            elseif ($op[0] === 'pay') { $set = $op[4]; q('UPDATE payments SET ' . implode(', ', array_map(fn($c) => "$c = ?", array_keys($set))) . ' WHERE id = ?', [...array_values($set), $r['id']]); }
            elseif ($op[0] === 'newexp') $addLine('exp', $op[1], $op[2], $op[4], $op[3]);
            elseif ($op[0] === 'newinc') $addLine('in', $op[1], $op[2], $op[3]);
            elseif ($op[0] === 'newadj') q("INSERT INTO money_transfers (txn_type, amount, adjust_dir, to_bank_id, txn_date, notes, status, created_by) VALUES ('bank_adjust', ?, ?, ?, ?, ?, 'done', ?)", [$op[2], $op[3], $bankId, $op[1], $op[4], $u['id']]);
            elseif ($do === $key . '_cash') q("UPDATE expenses SET mode = 'cash', bank_account_id = NULL, payment_method_id = (SELECT id FROM payment_methods WHERE code = 'cash' LIMIT 1) WHERE id = ?", [$r['id']]);
            elseif ($op[3] === null) q('DELETE FROM expenses WHERE id = ?', [$r['id']]);
            else q('UPDATE expenses SET amount = ? WHERE id = ?', [$op[3], $r['id']]);
        }
        db()->commit();
        $mark($key, ($do === $key . '_cash' ? 'moved to cash: ' : 'done: ') . json_encode(array_column($rows, 1), JSON_UNESCAPED_UNICODE));
        flash('Done.'); redirect($self);
    }
    if ($do === 'interest' && empty($done['interest'])) {
        if (is_period_locked('2026-11-01')) { flash(period_lock_message(), 'error'); redirect($self); }
        q("INSERT INTO money_transfers (txn_type, amount, adjust_dir, to_bank_id, txn_date, notes, status, created_by, counter) VALUES ('bank_adjust', 219, 'add', ?, '2026-11-01', 'Bank interest (statement 01-11-2026)', 'done', ?, 'income')", [$bankId, $u['id']]);
        $mark('interest', 'bank interest ₹219 added'); flash('Bank interest ₹219 added.');
    }
    foreach (['playstore' => ['2026-11-16', 12377.09, 12493.75], 'petrol' => ['2026-11-06', 552, 522]] as $k => [$d, $from, $to]) {
        if ($do !== $k || !empty($done[$k])) continue;
        $e = $findExp($d, $from);
        if (count($e) !== 1) { flash('That expense was not found exactly once - fix it on the Expenses page.', 'error'); redirect($self); }
        if (is_period_locked($e[0]['exp_date'])) { flash(period_lock_message(), 'error'); redirect($self); }
        q('UPDATE expenses SET amount = ? WHERE id = ?', [$to, $e[0]['id']]);
        $mark($k, "expense #{$e[0]['id']} {$e[0]['category']} ₹$from -> ₹$to"); flash("Expense changed to ₹" . money($to) . '.');
    }
    // bank lines with no entry: one at a time (November) or the ticked ones together (October);
    // the line, date and amount always come from the list above, never from the form
    if (in_array($do, ['add_exp', 'add_income', 'add_ticked'], true)) {
        $pick = $do === 'add_ticked' ? (array)post('lines') : [(string)post('key')];
        $cats = (array)post('cat'); $n = 0; $sum = 0;
        foreach ($bankOnly as [$k, $d, $amt, $narr]) {
            if (!in_array($k, $pick, true) || !empty($done['line_' . $k]) || is_period_locked($d)) continue;
            $kind = $lineKind($k);
            $cat = $cats[$k] ?? post('category');
            $cat = in_array($cat, expense_categories(), true) ? $cat : 'Business Miscellaneous';
            $addLine($kind === 'out' ? 'exp' : 'in', $d, $amt, $narr, $cat);
            $mark('line_' . $k, $kind === 'out' ? "expense $cat ₹$amt on $d" : "other income ₹$amt on $d");
            $n++; $sum += $kind === 'out' ? -$amt : $amt;
        }
        flash($n ? "Added $n line(s), net ₹" . money($sum) . '.' : 'Nothing added (already in, or a locked period).', $n ? 'success' : 'error');
    }
    if ($do === 'dates' && empty($done['dates_' . $m])) {
        $moved = []; $skipped = 0;
        foreach ($dateRows as [$bd, $nd, $amt, $label]) {
            $from = sprintf('%s-%02d', $m, $bd); $to = sprintf('%s-%02d', $m, $nd);
            [$tbl, $col, $r] = $findDated($from, $amt, $label);
            if (!$r || is_period_locked($from) || is_period_locked($to)) { $skipped++; continue; }
            q("UPDATE $tbl SET $col = ? WHERE id = ?", [$to, $r['id']]);
            $moved[] = "$tbl#{$r['id']} $label ₹$amt $from→$to";
        }
        $mark('dates_' . $m, count($moved) . ' moved, ' . $skipped . ' not found: ' . implode('; ', $moved));
        flash(count($moved) . ' entries moved to the bank\'s day' . ($skipped ? " ($skipped not found - already moved, changed or in a locked period)" : '') . '.');
    }
    if ($do === 'checked') { $mark('chk_' . preg_replace('/\W/', '', (string)post('key')), 'marked as checked'); }
    redirect($self);
}

// a line the books already have (entered by hand on the Expenses / Payment-In pages) shows as done
$have = [];
foreach (all("SELECT exp_date d, amount a FROM expenses WHERE bank_account_id = ? AND exp_date LIKE ?", [$bankId, "$m-%"]) as $r) $have['out|' . $r['d'] . '|' . (float)$r['a']][] = 1;
foreach (all("SELECT pay_date d, amount a FROM payments WHERE direction = 'in' AND bank_account_id = ? AND pay_date LIKE ? UNION ALL SELECT txn_date, amount FROM money_transfers WHERE txn_type = 'bank_adjust' AND adjust_dir = 'add' AND to_bank_id = ? AND txn_date LIKE ?", [$bankId, "$m-%", $bankId, "$m-%"]) as $r) $have['in|' . $r['d'] . '|' . (float)$r['a']][] = 1;
if ($m !== '2026-11') $have = [];   // October: the comparison already left out every line the books have (same amounts repeat a lot)
// entries in the books that no bank line explains - only a person knows; open and check
$softOnly = ['2026-11' => [
    ['cw1100', '26-11 Cash withdrawn ₹1,100', 'The bank paid ₹500 + ₹600 to 7567194808 that day - the same ₹1,100 left the bank. Nothing to change.', 'cash_bank.php'],
], '2026-10' => [
    ['ashok17', '17-10 Transfer from ASHOK D KANANI ₹45,760 · Payment Hitesh bhai Samani −₹7,900 · 18-10 Receipt Hitesh ₹7,900', 'The bank got ₹40,000 (17-10) and ₹7,900 (18-10), both from 7567194808, and paid nobody ₹7,900. Books: +₹45,760 − ₹7,900 + ₹7,900 = ₹45,760; bank: ₹47,900. ₹2,140 is missing - tell me who 7567194808 is and what the ₹45,760 was.', 'cash_bank.php'],
    ['atm16', '16-10 ATM ₹2,000 (hdfcatm) and 19-10 ₹2,000 back (NFS reversal)', 'A failed ATM withdrawal that came back. Nothing to enter.', 'cash_bank.php'],
], '2026-12' => [
    ['tech9', '09-12 Payment Techshop mumbai ₹21,000', 'The bank paid it in two parts the same day (₹19,300 + ₹1,700). Nothing to change.', 'payments.php'],
]][$m];
$page_title = 'Bank check — ' . $monthName . ' 2026';
include __DIR__ . '/includes/header.php';
?>
<style>.bfx{display:flex;flex-wrap:wrap;gap:8px 12px;justify-content:space-between;align-items:center;padding:10px 0;border-bottom:1px solid var(--border,#e5e7eb)}.bfx-m{flex:1 1 260px;min-width:0}.bfx>div:last-child{display:flex;flex-wrap:wrap;gap:6px;align-items:center}</style>
<div class="card">
  <h2>🏦 <?= e($page_title) ?></h2>
  <div style="display:flex;gap:6px;margin:6px 0 10px"><a class="btn btn-sm <?= $m === '2026-10' ? '' : 'btn-outline' ?>" href="bank_fixes.php?m=2026-10">October</a><a class="btn btn-sm <?= $m === '2026-11' ? '' : 'btn-outline' ?>" href="bank_fixes.php?m=2026-11">November</a><a class="btn btn-sm <?= $m === '2026-12' ? '' : 'btn-outline' ?>" href="bank_fixes.php?m=2026-12">December</a></div>
  <?php if ($m === '2026-10'): ?>
  <p class="muted">Statement: Bank of Baroda ...41902 · opening ₹11,866.00 (same in the books) · closing <b>₹26,786.41</b> (231 lines, every balance checked). The books showed ₹22,555.41 on 31-10. With every button below pressed, only ₹390 is left (17-10 ₹2,140, ₹2,000 and ₹250 - see below).</p>
  <?php elseif ($m === '2026-12'): ?>
  <p class="muted">Statement: Bank of Baroda ...41902 · opening ₹2,31,611.90 (same in the books) · <b>₹1,61,624.62</b> on 12-12 (65 lines, every balance checked). The books showed ₹1,66,685.62 - ₹5,061 more. With every button below pressed, they match to the paisa.</p>
  <?php else: ?>
  <p class="muted">Statement: Bank of Baroda ...41902 · opening ₹26,786.41 · closing <b>₹2,31,611.90</b> (212 lines, every balance checked). The books showed ₹2,28,180.90 on 30-11.</p>
  <?php endif; ?>
  <form method="get" style="display:flex;gap:8px;align-items:end;flex-wrap:wrap"><input type="hidden" name="m" value="<?= $m ?>"><div><label>Bank account in the books</label>
    <select name="bank" onchange="this.form.submit()"><?php foreach ($banks as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)$b['id'] === $bankId ? 'selected' : '' ?>><?= e($b['account_name'] . ' · ' . $b['bank_name'] . ' ' . $b['account_number']) ?></option><?php endforeach; ?></select></div>
    <a class="btn btn-outline" href="bank_import.php?bank=<?= $bankId ?>">📄 See the statement matched line by line</a></form>
</div>

<div class="card"><h3>1. Clear from the statement — press to fix</h3>
  <?php foreach ($fixes as $k => [$t, $why]): ?>
  <div class="bfx"><div class="bfx-m"><b><?= e($t) ?></b><div class="muted" style="font-size:13px"><?= e($why) ?></div></div>
    <div><?php if (!empty($done[$k])): ?><span class="badge badge-ok">✓ Done</span><div class="muted" style="font-size:12px"><?= e($done[$k]) ?></div>
    <?php else: ?><form method="post" onsubmit="return confirm('Apply this change to the books?')"><?= csrf_field() ?><input type="hidden" name="do" value="<?= $k ?>"><input type="hidden" name="m" value="<?= $m ?>"><input type="hidden" name="bank" value="<?= $bankId ?>"><button class="btn btn-sm">Apply</button></form><?php endif; ?></div></div>
  <?php endforeach; ?>
  <?php foreach ($more as $k => $f): [$t, $why] = $f; $choice = !empty($f[3]); ?>
  <div class="bfx"><div class="bfx-m"><b><?= e($t) ?></b><div class="muted" style="font-size:13px"><?= e($why) ?><?= $choice && $m !== '2026-11' ? ' Same spend as one of the UPI lines below → remove. Paid in cash → move to Cash.' : '' ?></div></div>
    <div><?php if (!empty($done[$k])): ?><span class="badge badge-ok">✓ <?= strpos($done[$k], 'moved to cash') ? 'Moved to cash' : 'Done' ?></span>
    <?php else: ?><form method="post" onsubmit="return confirm('Apply this change to the books?')"><?= csrf_field() ?><input type="hidden" name="m" value="<?= $m ?>"><input type="hidden" name="bank" value="<?= $bankId ?>"><button class="btn btn-sm" name="do" value="<?= $k ?>"><?= $choice ? 'Same spend - remove' : 'Apply' ?></button><?php if ($choice): ?> <button class="btn btn-sm btn-outline" name="do" value="<?= $k ?>_cash">Paid in cash</button><?php endif; ?></form><?php endif; ?></div></div>
  <?php endforeach; ?>
</div>

<div class="card"><h3>2. In the bank, not in the books — say what it was</h3>
  <?php if ($m !== '2026-11'): ?>
  <form method="post" onsubmit="return confirm('Add the ticked lines to the books?')"><?= csrf_field() ?><input type="hidden" name="do" value="add_ticked"><input type="hidden" name="m" value="<?= $m ?>"><input type="hidden" name="bank" value="<?= $bankId ?>">
  <p class="muted" style="font-size:13px">Small UPI payments that are in the bank but were never typed in. Ticked ones are added as bank expenses (pick the category) or other income. Untick any that is already in the books under another date.</p>
  <?php foreach ($bankOnly as [$k, $d, $amt, $narr, $tick]): $in = $lineKind($k) === 'in'; ?>
  <div class="bfx"><div class="bfx-m"><label style="display:flex;gap:8px;align-items:flex-start;font-weight:400">
      <?php if (empty($done['line_' . $k])): ?><input type="checkbox" name="lines[]" value="<?= $k ?>" <?= $tick ? 'checked' : '' ?>><?php endif; ?>
      <span><b><?= dmy($d) ?> · <?= $in ? '+' : '−' ?>₹<?= money($amt) ?></b> <span class="muted" style="font-size:13px"><?= e($narr) ?></span></span></label></div>
    <div><?php if (!empty($done['line_' . $k])): ?><span class="badge badge-ok">✓ Added</span>
    <?php elseif ($in): ?><span class="muted" style="font-size:13px">Other income</span>
    <?php else: ?><select name="cat[<?= $k ?>]" style="max-width:200px"><?php foreach (expense_categories() as $c): ?><option <?= $c === $cat0 ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?></select><?php endif; ?></div></div>
  <?php endforeach; ?>
  <div style="margin-top:10px"><button class="btn">Add ticked lines</button></div></form>
  <?php else: foreach ($bankOnly as [$k, $d, $amt, $narr]): $key = 'line_' . $k; $in = $lineKind($k) === 'in'; $hk = ($in ? 'in|' : 'out|') . $d . '|' . (float)$amt;
    if (empty($done[$key]) && !empty($have[$hk])) { array_pop($have[$hk]); $done[$key] = 'already in the books'; } ?>
  <div class="bfx"><div class="bfx-m"><b><?= dmy($d) ?> · <?= $in ? '+' : '−' ?>₹<?= money($amt) ?></b><div class="muted" style="font-size:13px"><?= e($narr) ?></div></div>
    <div><?php if (!empty($done[$key])): ?><span class="badge badge-ok">✓ <?= e($done[$key]) ?></span>
    <?php elseif ($in): ?>
      <a class="btn btn-sm" href="payments.php?action=new&dir=in">Payment-In from a party</a>
      <form method="post" style="display:inline" onsubmit="return confirm('Add ₹<?= money($amt) ?> as other income?')"><?= csrf_field() ?><input type="hidden" name="do" value="add_income"><input type="hidden" name="m" value="<?= $m ?>"><input type="hidden" name="key" value="<?= $k ?>"><button class="btn btn-sm btn-outline">Other income</button></form>
    <?php else: ?>
      <form method="post" style="display:flex;gap:6px" onsubmit="return confirm('Add ₹<?= money($amt) ?> as a bank expense?')"><?= csrf_field() ?><input type="hidden" name="do" value="add_exp"><input type="hidden" name="m" value="<?= $m ?>"><input type="hidden" name="key" value="<?= $k ?>">
        <select name="category" style="max-width:190px"><?php foreach (expense_categories() as $c): ?><option <?= $c === 'Business Miscellaneous' ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?></select><button class="btn btn-sm">Add expense</button></form>
    <?php endif; ?></div></div>
  <?php endforeach; endif; ?>
</div>

<?php if ($dateRows): ?>
<div class="card"><h3>📅 Same day as the bank</h3>
  <p class="muted" style="font-size:13px">These <?= count($dateRows) ?> entries are right, but written a few days before or after the day the bank shows (late-night UPI, cheque clearing, typed next morning). One press moves each to the bank's day, so the Bank Ledger matches the statement day by day too. Amounts do not change. Press it after the fixes above.</p>
  <div class="table-wrap"><table><thead><tr><th>Entry</th><th class="num">₹</th><th>Books</th><th>Bank</th></tr></thead><tbody>
  <?php foreach ($dateRows as [$bd, $nd, $amt, $label, $narr]): ?><tr><td><?= e($label) ?> <span class="muted" style="font-size:12px"><?= e($narr) ?></span></td><td class="num"><?= money($amt) ?></td><td><?= sprintf('%02d', $bd) ?></td><td><b><?= sprintf('%02d', $nd) ?></b></td></tr><?php endforeach; ?>
  </tbody></table></div>
  <div style="margin-top:10px"><?php if (!empty($done['dates_' . $m])): ?><span class="badge badge-ok">✓ <?= e(strtok($done['dates_' . $m], ':')) ?></span>
  <?php else: ?><form method="post" onsubmit="return confirm('Move these entries to the bank\'s day?')"><?= csrf_field() ?><input type="hidden" name="do" value="dates"><input type="hidden" name="m" value="<?= $m ?>"><input type="hidden" name="bank" value="<?= $bankId ?>"><button class="btn">Move all to the bank's day</button></form><?php endif; ?></div>
</div>
<?php endif; ?>

<div class="card"><h3>3. Please check</h3>
  <?php foreach ($softOnly as [$k, $t, $why, $link]): ?>
  <div class="bfx"><div class="bfx-m"><b><?= e($t) ?></b><div class="muted" style="font-size:13px"><?= e($why) ?></div></div>
    <div><a class="btn btn-sm btn-outline" href="<?= e($link) ?>">Open</a>
    <?php if (!empty($done['chk_' . $k])): ?><span class="badge badge-ok">✓ checked</span><?php else: ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="do" value="checked"><input type="hidden" name="m" value="<?= $m ?>"><input type="hidden" name="key" value="<?= $k ?>"><button class="btn btn-sm btn-outline">Mark checked</button></form><?php endif; ?></div></div>
  <?php endforeach; ?>
</div>
<?php include __DIR__ . '/includes/footer.php';
