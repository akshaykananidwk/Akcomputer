<?php
// Renders the table/cards for whichever report tab ($r) is selected, using
// $from/$to/$fCompany/$fParty/$fStatus already set by the caller. Split out
// of reports.php so report_pdf.php can reuse the exact same rendering code
// (captured via output buffering) instead of a second, drift-prone copy.

// Line cost for profit reports (needs sale_items si + items i in the query):
// a product falls back to its current purchase price when no cost was
// captured at sale time, but a SERVICE line's cost is ONLY what was entered
// on that bill - a one-off outside-repair purchase must never become the
// standing "cost" of every future bill of that service item.
// profit_cost_sql() moved to includes/money.php (unchanged) so the dashboard
// can use the same verified cost formula without loading this whole file.

// ---------------- business report (P&L) ----------------
if ($r === 'business' && can('reports.profit')) {
    // The profit block is the SAME double-entry P&L as Accounting → Profit &
    // Loss (includes/ledger.php): sales without GST, returns at their cost,
    // household spending as drawings. It used to be worked out here on its own
    // and showed a different profit from the P&L for the same dates.
    $pl = ledger_pl($from, $to);
    $purch = (float)val('SELECT COALESCE(SUM(total),0) FROM purchases WHERE is_cancelled = 0 AND purchase_date BETWEEN ? AND ?', [$from, $to]);
    $purchRet = (float)val('SELECT COALESCE(SUM(total),0) FROM purchase_returns WHERE return_date BETWEEN ? AND ?', [$from, $to]);
    $svc = (float)val('SELECT COALESCE(SUM(service_charge),0) FROM tasks WHERE status = "completed" AND DATE(end_time) BETWEEN ? AND ?', [$from, $to]);
    $repairIncome = (float)val('SELECT COALESCE(SUM(final_charge - outsource_cost),0) FROM repairs WHERE status = "delivered" AND delivered_date BETWEEN ? AND ?', [$from, $to]);
    $discGiven = (float)val('SELECT COALESCE(SUM(discount + loyalty_discount),0) FROM sales WHERE is_cancelled = 0 AND sale_date BETWEEN ? AND ?', [$from, $to])
               + (float)val('SELECT COALESCE(SUM(si.line_disc),0) FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE s.is_cancelled = 0 AND s.sale_date BETWEEN ? AND ?', [$from, $to]);
    $recv = (float)val("SELECT COALESCE(SUM(total - paid),0) FROM sales WHERE status <> 'paid' AND is_cancelled = 0");
    $paybl = (float)val("SELECT COALESCE(SUM(total - paid),0) FROM purchases WHERE status <> 'paid' AND is_cancelled = 0");
    $stockVal = stock_value();

    echo ledger_three_cards($pl, 'reports.php?r=profit_loss&from=' . urlencode($from) . '&to=' . urlencode($to));

    echo '<div class="card"><h2>Profit & Loss (' . dmy($from) . ' → ' . dmy($to) . ')</h2>';
    echo '<div class="table-wrap" style="box-shadow:none"><table class="table-sm"><tbody>';
    $rows = [
        ['Sales (without GST)', $pl['sales'], ''], ['Less: Sales Returns', -$pl['returns'], ''],
        ['Net Sales', $pl['net_sales'], 'B'],
        ['Less: Cost of goods sold', -$pl['cogs'], ''],
        ['Gross Profit', $pl['gross'], 'B'],
        ['Add: Other income', $pl['other_total'], ''],
        ['Less: Business expenses', -$pl['expense_total'], ''],
        ['BUSINESS NET PROFIT', $pl['net'], 'B'],
        ['Less: Household / personal', -$pl['drawings'], ''],
        [strtoupper(ledger_final_label()), $pl['final'], 'B'],
    ];
    foreach ($rows as $x) {
        if ($x[2] !== 'B' && abs($x[1]) < 0.005 && $x[0] === 'Add: Other income') continue;
        $b = $x[2] === 'B';
        echo '<tr' . ($b ? ' style="border-top:2px solid var(--text)"' : '') . '><td>' . ($b ? '<strong>' : '') . e($x[0]) . ($b ? '</strong>' : '') .
             '</td><td class="num" style="color:' . ($x[1] < 0 ? 'var(--bad)' : 'inherit') . '">' . ($b ? '<strong>' : '') .
             money($x[1]) . ($b ? '</strong>' : '') . '</td></tr>';
    }
    echo '</tbody></table></div>';
    echo '<p class="muted">The same figures as Accounting → Profit &amp; Loss.</p>';
    if ($svc + $repairIncome > 0.009)
        echo '<p class="muted">⚠️ Not in the books: repair jobs delivered (charge − outsource cost) ₹' . money($repairIncome) . ' and task service charges ₹' . money($svc) . '. A job card records no money - make a sale bill for the charge so it reaches the P&amp;L, cash and the customer\'s ledger.</p>';
    echo '</div>';

    echo '<div class="grid-stats">';
    echo '<div class="stat"><div class="stat-label">Purchases (period)</div><div class="stat-value">₹' . money($purch - $purchRet) . '</div></div>';
    echo '<div class="stat s-warn"><div class="stat-label">Discount Given (period)</div><div class="stat-value">₹' . money($discGiven) . '</div></div>';
    echo '<div class="stat s-ok"><div class="stat-label">To Receive</div><div class="stat-value">₹' . money($recv) . '</div></div>';
    echo '<div class="stat s-bad"><div class="stat-label">To Pay</div><div class="stat-value">₹' . money($paybl) . '</div></div>';
    echo '<div class="stat"><div class="stat-label">Stock Value (today)</div><div class="stat-value">₹' . money($stockVal) . '</div></div>';
    echo '</div>';
}

// ---------------- all transactions (one combined statement + PDF) ----------
// Every kind of transaction in the chosen period as ONE chronological
// statement: sales bills, purchase bills, payments in/out, expenses and
// returns - with tick-boxes deciding which record types go in, so the same
// screen (and its PDF export) can be a full statement or e.g. just
// "sales + payments in" for a month.
if ($r === 'all_txn') {
    $typesAll = [
        'sale' => '🧾 Sales Bills', 'purchase' => '📦 Purchase Bills',
        'payin' => '💰 Payment In', 'payout' => '💸 Payment Out',
        'expense' => '🧾 Expenses',
        'sreturn' => '↩️ Sales Return', 'preturn' => '↪️ Purchase Return',
    ];
    if (!can('expenses.view')) unset($typesAll['expense']);
    $selTypes = array_values(array_intersect(explode(',', get('types') !== '' ? get('types') : implode(',', array_keys($typesAll))), array_keys($typesAll)));
    if (!$selTypes) $selTypes = array_keys($typesAll);

    if (empty($reportPdf)) {
        echo '<div class="card"><form method="get" class="filterbar" style="align-items:center">';
        echo '<input type="hidden" name="r" value="all_txn"><input type="hidden" name="from" value="' . e($from) . '"><input type="hidden" name="to" value="' . e($to) . '">';
        echo '<div style="flex-basis:100%"><label>Which records to include</label></div>';
        foreach ($typesAll as $k => $lbl) {
            echo '<label class="check-inline" style="margin-right:10px"><input type="checkbox" name="tt[]" value="' . $k . '"' . (in_array($k, $selTypes, true) ? ' checked' : '') . ' onchange="document.getElementById(\'txnTypes\').value=Array.from(document.querySelectorAll(\'input[name=&quot;tt[]&quot;]:checked\')).map(function(c){return c.value}).join(\',\')"> ' . $lbl . '</label>';
        }
        echo '<input type="hidden" name="types" id="txnTypes" value="' . e(implode(',', $selTypes)) . '">';
        echo '<button class="btn btn-sm" type="submit">Apply</button>';
        echo '</form><p class="muted" style="margin:6px 0 0">Pick a month in Period above → press ⬇ PDF and this whole statement comes out as one PDF.</p></div>';
    }

    $rows = [];
    if (in_array('sale', $selTypes, true)) {
        foreach (all("SELECT s.sale_date d, s.created_at ct, s.invoice_no no, COALESCE(p.name, NULLIF(s.customer_name,''), 'Walk-in') who, s.total amt, s.paid, s.payment_mode mode, s.is_cancelled FROM sales s LEFT JOIN parties p ON p.id = s.party_id WHERE s.sale_date BETWEEN ? AND ?", [$from, $to]) as $x)
            $rows[] = ['d' => $x['d'], 'ct' => $x['ct'], 'type' => 'Sale', 'no' => $x['no'], 'who' => $x['who'] . ($x['is_cancelled'] ? ' [CANCELLED]' : ''), 'mode' => $x['mode'], 'bill' => $x['is_cancelled'] ? 0 : $x['amt'], 'in' => 0, 'out' => 0, 'cancel' => $x['is_cancelled'], 'adj' => 0];
    }
    if (in_array('purchase', $selTypes, true)) {
        foreach (all("SELECT pu.purchase_date d, pu.created_at ct, pu.bill_no no, COALESCE(p.name,'-') who, pu.total amt, pu.is_cancelled FROM purchases pu LEFT JOIN parties p ON p.id = pu.party_id WHERE pu.purchase_date BETWEEN ? AND ?", [$from, $to]) as $x)
            $rows[] = ['d' => $x['d'], 'ct' => $x['ct'], 'type' => 'Purchase', 'no' => $x['no'], 'who' => $x['who'] . ($x['is_cancelled'] ? ' [CANCELLED]' : ''), 'mode' => '', 'bill' => $x['is_cancelled'] ? 0 : $x['amt'], 'in' => 0, 'out' => 0, 'cancel' => $x['is_cancelled'], 'adj' => 0];
    }
    if (in_array('payin', $selTypes, true)) {
        foreach (all("SELECT py.pay_date d, py.created_at ct, py.amount amt, py.mode, py.ref_type, py.ref_id, COALESCE(p.name,'Walk-in') who, py.notes FROM payments py LEFT JOIN parties p ON p.id = py.party_id WHERE py.direction = 'in' AND ' . money_cash_only_sql('py.mode') . ' AND py.pay_date BETWEEN ? AND ?", [$from, $to]) as $x)
            $rows[] = ['d' => $x['d'], 'ct' => $x['ct'], 'type' => 'Payment In', 'no' => $x['notes'] ?: '-', 'who' => $x['who'], 'mode' => $x['mode'], 'bill' => 0, 'in' => $x['amt'], 'out' => 0, 'cancel' => 0, 'adj' => stripos((string)$x['notes'], 'adjusted on edit') !== false ? 1 : 0];
    }
    if (in_array('payout', $selTypes, true)) {
        foreach (all("SELECT py.pay_date d, py.created_at ct, py.amount amt, py.mode, py.ref_type, COALESCE(p.name,'-') who, py.notes FROM payments py LEFT JOIN parties p ON p.id = py.party_id WHERE py.direction = 'out' AND ' . money_cash_only_sql('py.mode') . ' AND py.pay_date BETWEEN ? AND ?", [$from, $to]) as $x)
            $rows[] = ['d' => $x['d'], 'ct' => $x['ct'], 'type' => $x['ref_type'] === 'sales_return' ? 'Refund' : 'Payment Out', 'no' => $x['notes'] ?: '-', 'who' => $x['who'], 'mode' => $x['mode'], 'bill' => 0, 'in' => 0, 'out' => $x['amt'], 'cancel' => 0, 'adj' => stripos((string)$x['notes'], 'adjusted on edit') !== false ? 1 : 0];
    }
    if (in_array('expense', $selTypes, true) && can('expenses.view')) {
        $expScope2 = is_full_admin() ? '' : ' AND e.created_by = ' . (int)current_user()['id'];
        foreach (all("SELECT e.exp_date d, e.created_at ct, e.category, e.amount amt, e.mode, e.notes, u2.name by_name FROM expenses e JOIN users u2 ON u2.id = e.created_by WHERE e.exp_date BETWEEN ? AND ? $expScope2", [$from, $to]) as $x)
            $rows[] = ['d' => $x['d'], 'ct' => $x['ct'], 'type' => 'Expense', 'no' => $x['category'], 'who' => trim(($x['notes'] ? $x['notes'] . ' · ' : '') . 'by ' . $x['by_name']), 'mode' => $x['mode'], 'bill' => 0, 'in' => 0, 'out' => $x['amt'], 'cancel' => 0, 'adj' => 0];
    }
    if (in_array('sreturn', $selTypes, true)) {
        foreach (all("SELECT sr.return_date d, sr.created_at ct, sr.return_no no, COALESCE(p.name, NULLIF(sr.customer_name,''), 'Walk-in') who, sr.total amt, sr.refund_mode mode FROM sales_returns sr LEFT JOIN parties p ON p.id = sr.party_id WHERE sr.return_date BETWEEN ? AND ?", [$from, $to]) as $x)
            $rows[] = ['d' => $x['d'], 'ct' => $x['ct'], 'type' => 'Sales Return', 'no' => $x['no'], 'who' => $x['who'], 'mode' => $x['mode'], 'bill' => $x['amt'], 'in' => 0, 'out' => 0, 'cancel' => 0, 'adj' => 0];
    }
    if (in_array('preturn', $selTypes, true)) {
        foreach (all("SELECT pr.return_date d, pr.created_at ct, pr.return_no no, COALESCE(p.name,'-') who, pr.total amt, pr.refund_mode mode FROM purchase_returns pr LEFT JOIN parties p ON p.id = pr.party_id WHERE pr.return_date BETWEEN ? AND ?", [$from, $to]) as $x)
            $rows[] = ['d' => $x['d'], 'ct' => $x['ct'], 'type' => 'Purchase Return', 'no' => $x['no'], 'who' => $x['who'], 'mode' => $x['mode'], 'bill' => $x['amt'], 'in' => 0, 'out' => 0, 'cancel' => 0, 'adj' => 0];
    }
    usort($rows, fn($a, $b) => strcmp($a['d'] . $a['ct'], $b['d'] . $b['ct']));

    // one summary card per included type (screen only; the PDF gets the table)
    if (empty($reportPdf)) {
        $sums = [];
        foreach ($rows as $x) { $sums[$x['type']]['n'] = ($sums[$x['type']]['n'] ?? 0) + 1; $sums[$x['type']]['a'] = ($sums[$x['type']]['a'] ?? 0) + ($x['cancel'] ? 0 : ($x['bill'] ?: $x['in'] ?: $x['out'])); }
        echo '<div class="grid-stats">';
        echo '<div class="stat"><div class="stat-label">📚 Transactions</div><div class="stat-value">' . count($rows) . '</div></div>';
        foreach ($sums as $t => $s) echo '<div class="stat"><div class="stat-label">' . e($t) . ' (' . $s['n'] . ')</div><div class="stat-value">₹' . money($s['a']) . '</div></div>';
        echo '</div>';
    }

    // Bill ₹ = the document's value (sale/purchase bill, return note - may be
    // on credit, no money moved yet). Money In/Out = actual money that moved
    // (collections, supplier payments, expenses, refunds). Keeping them in
    // separate columns means a bill and its own collection never double-count
    // in one total. "(edit adj.)" rows are the automatic reverse+repost pairs
    // a bill edit creates - real ledger entries that net out, shown faded.
    $tIn = array_sum(array_map(fn($x) => $x['in'], $rows));
    $tOut = array_sum(array_map(fn($x) => $x['out'], $rows));
    echo '<div class="table-wrap"><table><thead><tr><th data-w="9">Date</th><th data-w="12">Type</th><th data-w="15">Doc / Category</th><th data-w="26">Party / Details</th><th data-w="8">Mode</th><th class="num" data-w="10">Bill ₹</th><th class="num" data-w="10">Money In ₹</th><th class="num" data-w="10">Money Out ₹</th></tr></thead><tbody>';
    foreach ($rows as $x) {
        $fade = $x['cancel'] || $x['adj'];
        echo '<tr' . ($fade ? ' style="opacity:.55"' : '') . '><td>' . dmy($x['d']) . '</td><td>' . e($x['type']) . ($x['adj'] ? ' <small class="muted">(edit adj.)</small>' : '') . '</td><td>' . e($x['no']) . '</td><td>' . e($x['who']) . '</td><td>' . e($x['mode']) . '</td><td class="num">' . ($x['bill'] ? money($x['bill']) : '') . '</td><td class="num">' . ($x['in'] ? money($x['in']) : '') . '</td><td class="num">' . ($x['out'] ? money($x['out']) : '') . '</td></tr>';
    }
    if (!$rows) echo '<tr><td colspan="8" class="muted">No transactions of the selected types in this period.</td></tr>';
    if ($rows) echo '<tr><td colspan="5"><strong>Total (' . count($rows) . ' transactions)</strong></td><td class="num"></td><td class="num"><strong>' . money($tIn) . '</strong></td><td class="num"><strong>' . money($tOut) . '</strong></td></tr>';
    echo '</tbody></table></div>';
    echo '<p class="muted">Note: <strong>Bill ₹</strong> = the billed amount (may be on credit — the money may not have come in yet) · <strong>Money In/Out</strong> = money that actually came in or went out (collections, payments, expenses). So a bill and its collection are not counted twice. Overview "(edit adj.)" lines = the automatic balancing entries made when a bill is edited (they cancel each other out). Cancelled bills are listed but not counted.</p>';
}

// ---------------- data health check (admin) ----------------
// One-click integrity audit of the live data: every check is a read-only
// query for a situation that should NEVER happen (cash carrying a bank id,
// a serial sold twice, bill totals that don't add up...). Green = clean.
// Built so the owner can self-diagnose the moment "કંઈક ખોટું લાગે છે".
if ($r === 'health' && is_full_admin()) {
    require_once __DIR__ . '/health.php';
    $checks = health_checks();
    $problems = count(array_filter($checks, fn($c) => count($c['rows']) > 0));
    if (empty($reportPdf)) {
        echo '<div class="grid-stats">';
        echo '<div class="stat ' . ($problems ? 's-bad' : 's-ok') . '"><div class="stat-label">🩺 Health</div><div class="stat-value">' . ($problems ? $problems . ' issue(s)' : 'All good ✔') . '</div></div>';
        echo '<div class="stat"><div class="stat-label">Checks run</div><div class="stat-value">' . count($checks) . '</div></div>';
        echo '</div>';
    }
    foreach ($checks as $c) {
        $n = count($c['rows']);
        echo '<div class="card">';
        echo '<h3>' . ($n ? ($c['sev'] === 'warn' ? '🟡' : '🔴') : '✅') . ' ' . e($c['t']) . ($n ? ' — ' . $n . ($n === 10 ? '+' : '') : '') . '</h3>';
        if ($n) {
            echo '<p class="muted">' . e($c['gu']) . '</p>';
            if (strpos($c['gu'], 'serial_fix.php') !== false && empty($reportPdf)) {
                echo '<p><a class="btn btn-sm" href="serial_fix.php">🔧 Open Serial / Stock Repair</a></p>';
            }
            echo '<div class="table-wrap"><table><thead><tr><th>ID</th><th>Doc / Name</th><th>Date</th><th class="num">Amount</th><th class="num">Expected</th></tr></thead><tbody>';
            foreach ($c['rows'] as $x) {
                echo '<tr><td>' . (isset($x['id']) ? (int)$x['id'] : '—') . '</td><td>' . e($x['no'] ?? $x['who'] ?? '-') . (isset($x['no'], $x['who']) ? ' · ' . e($x['who']) : '') . '</td><td>' . e(isset($x['d']) ? dmy($x['d']) : '-') . '</td><td class="num">' . (isset($x['amount']) ? money($x['amount']) : (isset($x['total']) ? money($x['total']) : '-')) . '</td><td class="num">' . (isset($x['expect']) ? money($x['expect']) : (isset($x['paid']) ? 'paid ' . money($x['paid']) : '-')) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div>';
    }
    echo '<p class="muted">Every check only reads — nothing is changed. Make a habit of opening this page once a week; all ✅ means the books are clean.</p>';
}

// ---------------- daily sales ----------------
if ($r === 'daily') {
    list($ew, $ep) = report_extra_where('sales', $fCompany, $fParty, $fStatus, $fUser);
    // Vyapar-style summary cards (No. of Txns / Total Sale / Balance Due).
    // These are <div> cards so they only appear on screen, never in the
    // table-only PDF export - so a plain ₹ here is fine.
    $summ = row("SELECT COUNT(*) txns, COALESCE(SUM(total),0) total, COALESCE(SUM(total - paid),0) due,
                 COALESCE(SUM(discount + loyalty_discount),0)
                 + COALESCE((SELECT SUM(si.line_disc) FROM sale_items si JOIN sales s2 ON s2.id = si.sale_id
                             WHERE s2.is_cancelled = 0 AND s2.sale_date BETWEEN ? AND ?), 0) disc
                 FROM sales WHERE sale_date BETWEEN ? AND ? $ew", array_merge([$from, $to, $from, $to], $ep));
    if (empty($reportPdf)) {
        echo '<div class="grid-stats mb">';
        echo '<div class="stat"><div class="stat-label">🧾 No. of Txns</div><div class="stat-value">' . (int)$summ['txns'] . '</div></div>';
        echo '<div class="stat"><div class="stat-label">💰 Total Sale</div><div class="stat-value">₹' . money($summ['total']) . '</div></div>';
        echo '<div class="stat s-warn"><div class="stat-label">🏷️ Discount Given</div><div class="stat-value">₹' . money($summ['disc']) . '</div></div>';
        echo '<div class="stat s-ok"><div class="stat-label">⏳ Balance Due</div><div class="stat-value">₹' . money($summ['due']) . '</div></div>';
        echo '</div>';
    }
    $rows = all("SELECT sale_date d, COUNT(*) bills, SUM(total) total, SUM(paid) paid FROM sales
                 WHERE sale_date BETWEEN ? AND ? $ew GROUP BY sale_date ORDER BY sale_date DESC", array_merge([$from, $to], $ep));
    echo '<div class="table-wrap"><table><thead><tr><th>Date</th><th class="num">Bills</th><th class="num">Sales ₹</th><th class="num">Collected ₹</th><th class="num">Credit ₹</th></tr></thead><tbody>';
    $tT = $tP = 0;
    foreach ($rows as $x) {
        $tT += $x['total']; $tP += $x['paid'];
        echo '<tr><td>' . dmy($x['d']) . '</td><td class="num">' . $x['bills'] . '</td><td class="num">' . money($x['total']) .
             '</td><td class="num">' . money($x['paid']) . '</td><td class="num">' . money($x['total'] - $x['paid']) . '</td></tr>';
    }
    echo '<tr><td><strong>Total</strong></td><td></td><td class="num"><strong>' . money($tT) . '</strong></td><td class="num"><strong>' . money($tP) . '</strong></td><td class="num"><strong>' . money($tT - $tP) . '</strong></td></tr>';
    echo '</tbody></table></div>';
}

// ---------------- item-wise sales ----------------
if ($r === 'sales') {
    list($ew, $ep) = report_extra_where('s', $fCompany, $fParty, $fStatus, $fUser);
    $rows = all("SELECT i.name, SUM(si.qty) qty, SUM(si.total) amount FROM sale_items si
                 JOIN sales s ON s.id = si.sale_id JOIN items i ON i.id = si.item_id
                 WHERE s.is_cancelled = 0 AND s.sale_date BETWEEN ? AND ? $ew GROUP BY si.item_id ORDER BY amount DESC", array_merge([$from, $to], $ep));
    echo '<div class="table-wrap"><table><thead><tr><th>Item</th><th class="num">Qty sold</th><th class="num">Amount ₹</th></tr></thead><tbody>';
    foreach ($rows as $x) echo '<tr><td>' . e($x['name']) . '</td><td class="num">' . (float)$x['qty'] . '</td><td class="num">' . money($x['amount']) . '</td></tr>';
    echo '<tr><td><strong>Total</strong></td><td></td><td class="num"><strong>' . money(array_sum(array_column($rows, 'amount'))) . '</strong></td></tr></tbody></table></div>';
}

// ---------------- purchase ----------------
if ($r === 'purchase') {
    list($ew, $ep) = report_extra_where('p', $fCompany, $fParty, $fStatus, $fUser);
    $rows = all("SELECT pt.name, COUNT(*) bills, SUM(p.total) total, SUM(p.paid) paid FROM purchases p
                 JOIN parties pt ON pt.id = p.party_id
                 WHERE p.purchase_date BETWEEN ? AND ? $ew GROUP BY p.party_id ORDER BY total DESC", array_merge([$from, $to], $ep));
    echo '<div class="table-wrap"><table><thead><tr><th>Supplier</th><th class="num">Bills</th><th class="num">Total ₹</th><th class="num">Paid ₹</th><th class="num">Due ₹</th></tr></thead><tbody>';
    foreach ($rows as $x) echo '<tr><td>' . e($x['name']) . '</td><td class="num">' . $x['bills'] . '</td><td class="num">' . money($x['total']) . '</td><td class="num">' . money($x['paid']) . '</td><td class="num">' . money($x['total'] - $x['paid']) . '</td></tr>';
    echo '</tbody></table></div>';
}

// ---------------- vendor performance ----------------
if ($r === 'vendor_perf') {
    list($ew, $ep) = report_extra_where('p', $fCompany, $fParty, $fStatus, $fUser);
    $rows = all("SELECT pt.id, pt.name,
                 COUNT(p.id) bills, COALESCE(SUM(p.total),0) spend,
                 COALESCE((SELECT SUM(pr.total) FROM purchase_returns pr WHERE pr.party_id = pt.id AND pr.return_date BETWEEN ? AND ?),0) returns,
                 MAX(p.purchase_date) last_purchase
                 FROM parties pt JOIN purchases p ON p.party_id = pt.id
                 WHERE p.purchase_date BETWEEN ? AND ? $ew
                 GROUP BY pt.id ORDER BY spend DESC", array_merge([$from, $to, $from, $to], $ep));
    echo '<div class="table-wrap"><table><thead><tr><th>Supplier</th><th class="num">Bills</th><th class="num">Total Spend ₹</th><th class="num">Avg Bill ₹</th><th class="num">Returns ₹</th><th class="num">Return %</th><th>Last Purchase</th></tr></thead><tbody>';
    foreach ($rows as $x) {
        $avg = $x['bills'] > 0 ? $x['spend'] / $x['bills'] : 0;
        $retPct = $x['spend'] > 0 ? $x['returns'] / $x['spend'] * 100 : 0;
        echo '<tr><td>' . e($x['name']) . '</td><td class="num">' . $x['bills'] . '</td><td class="num">' . money($x['spend']) . '</td>'
           . '<td class="num">' . money($avg) . '</td><td class="num">' . money($x['returns']) . '</td>'
           . '<td class="num">' . number_format($retPct, 1) . '%</td><td>' . dmy($x['last_purchase']) . '</td></tr>';
    }
    if (!$rows) echo '<tr><td colspan="7" class="muted">No purchases in this period.</td></tr>';
    echo '</tbody></table></div>';
}

// ---------------- GST (company-wise) ----------------
if ($r === 'gst' && can('reports.gst')) {
    list($ew, $ep) = report_extra_where('sales', 0, $fParty, $fStatus, $fUser); // company handled by the loop itself
    foreach (all('SELECT * FROM companies WHERE is_active = 1' . ($fCompany ? ' AND id = ' . (int)$fCompany : '')) as $co) {
        $s = row("SELECT COUNT(*) bills, COALESCE(SUM(subtotal - discount),0) taxable, COALESCE(SUM(tax_amount),0) tax, COALESCE(SUM(total),0) total
                  FROM sales WHERE is_cancelled = 0 AND company_id = ? AND sale_date BETWEEN ? AND ? $ew", array_merge([$co['id'], $from, $to], $ep));
        echo '<div class="card"><h2>' . e($co['name']) . ($co['is_gst'] ? ' <span class="badge badge-ok">GST</span> ' . e($co['gstin']) : ' <span class="badge badge-info">Non-GST</span>') . '</h2>';
        echo '<div class="grid-stats">';
        echo '<div class="stat"><div class="stat-label">Bills</div><div class="stat-value">' . $s['bills'] . '</div></div>';
        echo '<div class="stat"><div class="stat-label">Taxable value</div><div class="stat-value">₹' . money($s['taxable']) . '</div></div>';
        echo '<div class="stat"><div class="stat-label">GST collected</div><div class="stat-value">₹' . money($s['tax']) . '</div></div>';
        echo '<div class="stat"><div class="stat-label">Invoice total</div><div class="stat-value">₹' . money($s['total']) . '</div></div>';
        echo '</div>';
        if ($co['is_gst']) {
            $slabs = all('SELECT si.tax_rate, SUM(si.total) taxable, SUM(si.total * si.tax_rate / 100) tax
                          FROM sale_items si JOIN sales s ON s.id = si.sale_id
                          WHERE s.is_cancelled = 0 AND s.company_id = ? AND s.sale_date BETWEEN ? AND ? GROUP BY si.tax_rate ORDER BY si.tax_rate', [$co['id'], $from, $to]);
            echo '<div class="table-wrap" style="box-shadow:none"><table class="table-sm"><thead><tr><th>GST slab</th><th class="num">Taxable ₹</th><th class="num">CGST ₹</th><th class="num">SGST ₹</th><th class="num">Total tax ₹</th></tr></thead><tbody>';
            foreach ($slabs as $sl) {
                echo '<tr><td>' . (float)$sl['tax_rate'] . '%</td><td class="num">' . money($sl['taxable']) . '</td><td class="num">' . money($sl['tax'] / 2) . '</td><td class="num">' . money($sl['tax'] / 2) . '</td><td class="num">' . money($sl['tax']) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div>';
    }
}

// ---------------- profit ----------------
if ($r === 'profit' && can('reports.profit')) {
    list($ew, $ep) = report_extra_where('s', $fCompany, $fParty, $fStatus, $fUser);
    $rows = all("SELECT i.name, SUM(si.qty) qty, SUM(si.total) revenue, SUM(" . profit_cost_sql() . ") cost
                 FROM sale_items si JOIN sales s ON s.id = si.sale_id JOIN items i ON i.id = si.item_id
                 WHERE s.is_cancelled = 0 AND s.sale_date BETWEEN ? AND ? $ew GROUP BY si.item_id ORDER BY (SUM(si.total) - SUM(" . profit_cost_sql() . ")) DESC", array_merge([$from, $to], $ep));
    $rev = array_sum(array_column($rows, 'revenue'));
    $cost = array_sum(array_column($rows, 'cost'));
    $svc = (float)val('SELECT COALESCE(SUM(service_charge),0) FROM tasks WHERE status = "completed" AND DATE(end_time) BETWEEN ? AND ?', [$from, $to]);
    $repairProfit = (float)val('SELECT COALESCE(SUM(final_charge - outsource_cost),0) FROM repairs WHERE status = "delivered" AND delivered_date BETWEEN ? AND ?', [$from, $to]);
    echo '<div class="grid-stats">';
    echo '<div class="stat"><div class="stat-label">Revenue</div><div class="stat-value">₹' . money($rev) . '</div></div>';
    echo '<div class="stat"><div class="stat-label">Est. item cost</div><div class="stat-value">₹' . money($cost) . '</div></div>';
    echo '<div class="stat s-ok"><div class="stat-label">Gross item profit</div><div class="stat-value">₹' . money($rev - $cost) . '</div></div>';
    echo '<div class="stat s-ok"><div class="stat-label">Service + Repair profit</div><div class="stat-value">₹' . money($svc + $repairProfit) . '</div></div>';
    echo '</div>';
    if ($rows) {
        echo '<div class="card"><h3>Top 10 products by profit</h3>';
        echo svg_bar_chart(array_map(fn($x) => ['label' => $x['name'], 'val' => (float)($x['revenue'] - $x['cost'])], array_slice($rows, 0, 10)), '#16a34a');
        echo '</div>';
    }
    echo '<div class="table-wrap"><table><thead><tr><th>Item</th><th class="num">Qty</th><th class="num">Revenue ₹</th><th class="num">Cost ₹</th><th class="num">Profit ₹</th><th class="num">Margin %</th></tr></thead><tbody>';
    foreach ($rows as $x) {
        $p = $x['revenue'] - $x['cost'];
        $margin = $x['revenue'] > 0 ? $p / $x['revenue'] * 100 : 0;
        echo '<tr><td>' . e($x['name']) . '</td><td class="num">' . (float)$x['qty'] . '</td><td class="num">' . money($x['revenue']) . '</td><td class="num">' . money($x['cost']) . '</td><td class="num">' . money($p) . '</td><td class="num">' . round($margin, 1) . '%</td></tr>';
    }
    echo '</tbody></table></div>';
    echo '<p class="muted">Product-wise profit - cost = current item purchase price × qty (estimate).</p>';
}

// ---------------- branch / staff comparison ----------------
if ($r === 'branch_staff' && can('reports.profit')) {
    $branchRows = all("SELECT l.name, COUNT(s.id) bills, COALESCE(SUM(s.total),0) revenue,
                        COALESCE((SELECT SUM(" . profit_cost_sql() . ") FROM sale_items si JOIN items i ON i.id = si.item_id WHERE si.sale_id IN
                                  (SELECT id FROM sales s2 WHERE s2.location_id = l.id AND s2.is_cancelled = 0 AND s2.sale_date BETWEEN ? AND ?)),0) cost
                        FROM locations l LEFT JOIN sales s ON s.location_id = l.id AND s.is_cancelled = 0 AND s.sale_date BETWEEN ? AND ?
                        WHERE l.is_active = 1 GROUP BY l.id ORDER BY revenue DESC", [$from, $to, $from, $to]);
    $staffRows = all("SELECT u2.name, COUNT(s.id) bills, COALESCE(SUM(s.total),0) revenue,
                       COALESCE((SELECT SUM(" . profit_cost_sql() . ") FROM sale_items si JOIN items i ON i.id = si.item_id WHERE si.sale_id IN
                                 (SELECT id FROM sales s2 WHERE s2.created_by = u2.id AND s2.is_cancelled = 0 AND s2.sale_date BETWEEN ? AND ?)),0) cost,
                       COALESCE((SELECT SUM(amount) FROM payments WHERE created_by = u2.id AND direction = 'in' AND ' . money_cash_only_sql() . ' AND pay_date BETWEEN ? AND ?),0) collected
                       FROM users u2 LEFT JOIN sales s ON s.created_by = u2.id AND s.is_cancelled = 0 AND s.sale_date BETWEEN ? AND ?
                       WHERE u2.is_active = 1 GROUP BY u2.id HAVING bills > 0 OR collected > 0 ORDER BY revenue DESC", [$from, $to, $from, $to, $from, $to]);

    echo '<div class="card"><h3>🏬 By Branch</h3>';
    echo svg_bar_chart(array_map(fn($x) => ['label' => $x['name'], 'val' => (float)$x['revenue']], $branchRows));
    echo '<div class="table-wrap"><table><thead><tr><th>Branch</th><th class="num">Bills</th><th class="num">Revenue ₹</th><th class="num">Est. Cost ₹</th><th class="num">Profit ₹</th><th class="num">Avg Bill ₹</th></tr></thead><tbody>';
    foreach ($branchRows as $x) {
        $profit = $x['revenue'] - $x['cost'];
        $avg = $x['bills'] ? $x['revenue'] / $x['bills'] : 0;
        echo '<tr><td>' . e($x['name']) . '</td><td class="num">' . $x['bills'] . '</td><td class="num">' . money($x['revenue']) . '</td>'
           . '<td class="num">' . money($x['cost']) . '</td><td class="num">' . money($profit) . '</td><td class="num">' . money($avg) . '</td></tr>';
    }
    if (!$branchRows) echo '<tr><td colspan="6" class="muted">No active locations.</td></tr>';
    echo '</tbody></table></div></div>';

    echo '<div class="card"><h3>🧑‍💼 By Staff</h3>';
    echo svg_bar_chart(array_map(fn($x) => ['label' => $x['name'], 'val' => (float)$x['revenue']], $staffRows));
    echo '<div class="table-wrap"><table><thead><tr><th>Staff</th><th class="num">Bills</th><th class="num">Revenue ₹</th><th class="num">Profit ₹</th><th class="num">Avg Bill ₹</th><th class="num">Collected ₹</th></tr></thead><tbody>';
    foreach ($staffRows as $x) {
        $profit = $x['revenue'] - $x['cost'];
        $avg = $x['bills'] ? $x['revenue'] / $x['bills'] : 0;
        echo '<tr><td>' . e($x['name']) . '</td><td class="num">' . $x['bills'] . '</td><td class="num">' . money($x['revenue']) . '</td>'
           . '<td class="num">' . money($profit) . '</td><td class="num">' . money($avg) . '</td><td class="num">' . money($x['collected']) . '</td></tr>';
    }
    if (!$staffRows) echo '<tr><td colspan="6" class="muted">No sales/collections by staff in this period.</td></tr>';
    echo '</tbody></table></div></div>';
}

// ---------------- party-wise sales ----------------
// ---------------- party-wise profit ----------------
// "Which customer actually made me money this year" - so the owner knows who
// to look after at Diwali, and roughly how much is worth spending on them.
if ($r === 'party_profit' && can('reports.profit')) {
    list($ew, $ep) = report_extra_where('s', $fCompany, $fParty, $fStatus, $fUser);
    $rows = party_profit($from, $to, $ew, $ep, 500);
    $giftPct = (float)setting('gift_pct', 2);

    $tRev = array_sum(array_column($rows, 'revenue'));
    $tCon = array_sum(array_column($rows, 'contribution'));
    $tDisc = array_sum(array_column($rows, 'discount'));
    $tGift = 0.0;
    foreach ($rows as $x) $tGift += party_gift_budget($x['contribution']);

    echo '<div class="flash flash-info" style="margin-bottom:10px">'
       . '<b>This is the margin contributed, not net profit.</b> The item cost has been taken out of the selling price, '
       . 'and the discount given on the bill has also been taken off. But <b>Shop costs such as rent, salaries and electricity are NOT taken out of this</b> — '
       . 'Those costs cannot be split per customer, and splitting them by guesswork would be wrong.</div>';

    echo '<div class="grid-stats">';
    echo '<div class="stat"><div class="stat-label">Customer</div><div class="stat-value">' . count($rows) . '</div></div>';
    echo '<div class="stat"><div class="stat-label">Sales</div><div class="stat-value">₹' . money($tRev) . '</div></div>';
    echo '<div class="stat s-ok"><div class="stat-label">Margin contributed</div><div class="stat-value">₹' . money($tCon) . '</div></div>';
    echo '<div class="stat' . ($tDisc > 0 ? ' s-warn' : '') . '"><div class="stat-label">given away in discount</div><div class="stat-value">₹' . money($tDisc) . '</div></div>';
    echo '</div>';

    if ($rows) {
        echo '<div class="card"><h3>🏅 The 10 customers who earned you the most</h3>';
        echo svg_bar_chart(array_map(fn($x) => ['label' => $x['name'], 'val' => (float)$x['contribution']],
                                     array_slice($rows, 0, 10)), '#16a34a');
        echo '</div>';
    }

    echo '<div class="card"><h3>🎁 Festival gift suggestions</h3>'
       . '<p class="muted" style="margin-top:0;font-size:13px">earned from each customer <b>' . $giftPct . '%</b> '
       . 'of it (the percentage can be changed in Settings → Invoice). '
       . 'No gift is suggested for someone who brought no profit — a gift is a thank-you, not an apology.<br>'
       . 'Total suggested budget: <b>₹' . money($tGift) . '</b>. '
       . '<b>What to give</b> Open the customer name for that — what they buy most is written there.</p></div>';

    echo '<div class="table-wrap"><table><thead><tr>'
       . '<th>#</th><th>Customer</th><th class="num">Bill</th><th class="num">Sales Rs </th>'
       . '<th class="num">Item cost Rs </th><th class="num">Discount Rs </th>'
       . '<th class="num">Margin contributed Rs </th><th class="num">%</th><th class="num">🎁 Gift budget Rs </th>'
       . '</tr></thead><tbody>';
    $n = 0;
    foreach ($rows as $x) {
        $n++;
        $gift = party_gift_budget($x['contribution']);
        $nm = e($x['name']);
        if ($x['party_id']) $nm = '<a href="customer.php?id=' . (int)$x['party_id'] . '">' . $nm . '</a>';
        $medal = $n <= 3 ? ['🥇', '🥈', '🥉'][$n - 1] . ' ' : '';
        echo '<tr>'
           . '<td class="num muted">' . $medal . $n . '</td>'
           . '<td>' . $nm . ($x['city'] ? ' <span class="muted" style="font-size:12px">' . e($x['city']) . '</span>' : '') . '</td>'
           . '<td class="num muted">' . (int)$x['bills'] . '</td>'
           . '<td class="num">' . money($x['revenue']) . '</td>'
           . '<td class="num muted">' . money($x['cost']) . '</td>'
           . '<td class="num' . ($x['discount'] > 0 ? '" style="color:var(--warn,#b45309)' : ' muted') . '">' . ($x['discount'] > 0 ? money($x['discount']) : '·') . '</td>'
           . '<td class="num"><b style="color:' . ($x['contribution'] >= 0 ? 'var(--good,#15803d)' : 'var(--bad,#b91c1c)') . '">' . money($x['contribution']) . '</b></td>'
           . '<td class="num">' . $x['pct'] . '%</td>'
           . '<td class="num">' . ($gift > 0 ? '₹' . money($gift) : '<span class="muted">·</span>') . '</td>'
           . '</tr>';
    }
    echo '</tbody></table></div>';
    if (!$rows) echo '<p class="muted">No sales in this period.</p>';
}

if ($r === 'party_sales') {
    list($ew, $ep) = report_extra_where('s', $fCompany, $fParty, $fStatus, $fUser);
    $rows = all("SELECT COALESCE(p.name, CONCAT(s.customer_name, ' (walk-in)'), 'Walk-in') pname,
                 COUNT(*) bills, SUM(s.total) total, SUM(s.paid) paid
                 FROM sales s LEFT JOIN parties p ON p.id = s.party_id
                 WHERE s.is_cancelled = 0 AND s.sale_date BETWEEN ? AND ? $ew
                 GROUP BY COALESCE(CONCAT('p', s.party_id), s.customer_name) ORDER BY total DESC", array_merge([$from, $to], $ep));
    echo '<div class="table-wrap"><table><thead><tr><th>Customer / Party</th><th class="num">Bills</th><th class="num">Total ₹</th><th class="num">Paid ₹</th><th class="num">Due ₹</th></tr></thead><tbody>';
    foreach ($rows as $x) echo '<tr><td>' . e($x['pname']) . '</td><td class="num">' . $x['bills'] . '</td><td class="num">' . money($x['total']) . '</td><td class="num">' . money($x['paid']) . '</td><td class="num">' . money($x['total'] - $x['paid']) . '</td></tr>';
    echo '</tbody></table></div>';
}

// ---------------- purchase dues calendar (as of today, ignores from/to) ----------------
// Every unpaid/partial purchase bill listed by its due date (bill date +
// credit days), grouped into weeks with a subtotal per week - so the owner
// knows exactly how much money to gather for each week's supplier payments.
if ($r === 'payables') {
    $ewD = ''; $epD = [];
    if ($fCompany) { $ewD .= ' AND pu.company_id = ?'; $epD[] = $fCompany; }
    if ($fParty) { $ewD .= ' AND pu.party_id = ?'; $epD[] = $fParty; }
    $rows = all("SELECT pu.id, pu.bill_no, pu.purchase_date, pu.due_date, pu.total, pu.paid,
                 COALESCE(pa.name, 'No party') pname, COALESCE(pu.due_date, pu.purchase_date) eff_due
                 FROM purchases pu LEFT JOIN parties pa ON pa.id = pu.party_id
                 WHERE pu.is_cancelled = 0 AND pu.total - pu.paid > 0.009 $ewD
                 ORDER BY eff_due, pu.id", $epD);
    $today = today();
    // bucket: overdue first, then one bucket per calendar week (Mon-Sun)
    $groups = [];
    $sumOverdue = 0; $sumThisWeek = 0; $sumNextWeek = 0; $sumAll = 0;
    // month-wise: what has to be paid in each calendar month. Anything
    // already overdue has to be paid now, so it counts in THIS month.
    $months = [];
    $thisMon = date('Y-m-d', strtotime('monday this week'));
    $nextMon = date('Y-m-d', strtotime($thisMon . ' +7 days'));
    $afterNext = date('Y-m-d', strtotime($thisMon . ' +14 days'));
    foreach ($rows as $x) {
        $due = $x['eff_due'];
        $owe = $x['total'] - $x['paid'];
        $sumAll += $owe;
        if ($due < $today) { $key = 'overdue'; $sumOverdue += $owe; }
        else {
            $key = date('Y-m-d', strtotime($due . ' monday this week'));
            if ($key === $thisMon) $sumThisWeek += $owe;
            elseif ($key === $nextMon) $sumNextWeek += $owe;
        }
        $groups[$key][] = $x;
        $mk = substr(max($due, $today), 0, 7);
        $months[$mk]['sum'] = ($months[$mk]['sum'] ?? 0) + $owe;
        $months[$mk]['n'] = ($months[$mk]['n'] ?? 0) + 1;
    }
    $thisMonth = $months[substr($today, 0, 7)]['sum'] ?? 0;
    echo '<div class="grid-stats">';
    echo '<div class="stat ' . ($sumOverdue > 0.009 ? 's-bad' : '') . '"><div class="stat-label">Overdue</div><div class="stat-value">₹' . money($sumOverdue) . '</div></div>';
    echo '<div class="stat"><div class="stat-label">This Week</div><div class="stat-value">₹' . money($sumThisWeek) . '</div></div>';
    echo '<div class="stat"><div class="stat-label">Next Week</div><div class="stat-value">₹' . money($sumNextWeek) . '</div></div>';
    echo '<div class="stat s-warn"><div class="stat-label">This Month (with overdue)</div><div class="stat-value">₹' . money($thisMonth) . '</div></div>';
    echo '<div class="stat"><div class="stat-label">Total Payable</div><div class="stat-value">₹' . money($sumAll) . '</div></div>';
    echo '</div>';
    // can we pay everyone? money in the bank + cash in hand - all purchase dues
    // (only for those who may see the shop's whole cash & bank)
    if (can('cashbank.viewall')) {
        $bankBal = 0;
        foreach (all("SELECT id FROM bank_accounts WHERE is_active = 1 AND account_type <> 'credit_card'" . bank_hide_sql()) as $bk) $bankBal += bank_account_balance($bk['id']);
        $cashBal = total_cash_in_hand();
        $left = $bankBal + $cashBal - $sumAll;
        echo '<div class="grid-stats">';
        echo '<div class="stat"><div class="stat-label">🏦 Bank Balance</div><div class="stat-value">₹' . money($bankBal) . '</div></div>';
        echo '<div class="stat"><div class="stat-label">💵 Cash in Hand</div><div class="stat-value">₹' . money($cashBal) . '</div></div>';
        echo '<div class="stat"><div class="stat-label">➖ Total Payable</div><div class="stat-value">₹' . money($sumAll) . '</div></div>';
        echo '<div class="stat ' . ($left < -0.009 ? 's-bad' : 's-good') . '"><div class="stat-label">= Bank + Cash − Payable</div><div class="stat-value">' . ($left < -0.009 ? '−₹' . money(-$left) : '₹' . money($left)) . '</div>'
           . '<div class="muted" style="font-size:12px">' . ($left < -0.009 ? 'Short by this much to pay every bill today' : 'Left after paying every purchase bill') . '</div></div>';
        echo '</div>';
        if ($fCompany || $fParty) echo '<p class="muted" style="font-size:12.5px;margin:-6px 0 10px">Bank and cash are the whole shop\'s; the payable is for the filter you chose.</p>';
    }
    // rl-scan: on a phone each bill is two short lines - party and amount to
    // pay, then the due date and bill no. Bill / Paid stay on the desktop.
    echo '<div class="table-wrap"><table class="rowlist rl-scan"><thead><tr><th>Due Date</th><th>Party</th><th>Bill No</th><th class="num">Bill ₹</th><th class="num">Paid ₹</th><th class="num">To pay ₹</th></tr></thead><tbody>';
    if (!$groups) echo '<tr><td colspan="6" class="muted">🎉 No purchase bills outstanding - everything is settled.</td></tr>';
    foreach ($groups as $key => $list) {
        if ($key === 'overdue') {
            $label = '🔴 Overdue';
        } else {
            $wEnd = date('Y-m-d', strtotime($key . ' +6 days'));
            $label = '📅 ' . dmy($key) . ' - ' . dmy($wEnd);
            if ($key === $thisMon) $label .= ' (this week)';
            elseif ($key === $nextMon) $label .= ' (next week)';
        }
        echo '<tr class="rl-grp"><td colspan="6" class="rl-main" style="background:var(--bg);font-weight:700">' . e($label) . '</td></tr>';
        $sub = 0;
        foreach ($list as $x) {
            $owe = $x['total'] - $x['paid'];
            $sub += $owe;
            echo '<tr><td>' . dmy($x['eff_due']) . ($key === 'overdue' ? ' <span class="badge badge-bad">overdue</span>' : '') . '</td>'
               . '<td class="rl-main"><a href="purchase_view.php?id=' . (int)$x['id'] . '">' . e($x['pname']) . '</a></td>'
               . '<td>' . e($x['bill_no'] ?: ('#' . $x['id'])) . '</td>'
               . '<td class="num hide-phone">' . money($x['total']) . '</td><td class="num hide-phone">' . money($x['paid']) . '</td>'
               . '<td class="num"><strong>' . money($owe) . '</strong></td></tr>';
        }
        echo '<tr class="rl-sub"><td></td><td colspan="4" class="rl-main" style="font-weight:700">Total (' . count($list) . (count($list) === 1 ? ' bill' : ' bills') . ')</td>'
           . '<td class="num" style="font-weight:800">₹' . money($sub) . '</td></tr>';
    }
    echo '</tbody></table></div>';
    if ($months) {
        ksort($months);
        echo '<h3 style="margin:18px 0 8px">📆 Month-wise total</h3>';
        echo '<div class="table-wrap"><table class="rowlist rl-scan"><thead><tr><th>Month</th><th>Bills</th><th class="num">To pay ₹</th></tr></thead><tbody>';
        foreach ($months as $mk => $m) {
            $isNow = $mk === substr($today, 0, 7);
            echo '<tr><td class="rl-main">' . date('F Y', strtotime($mk . '-01')) . ($isNow ? ' <span class="badge badge-warn">this month, with overdue</span>' : '') . '</td>'
               . '<td>' . (int)$m['n'] . ' bill' . ($m['n'] == 1 ? '' : 's') . '</td>'
               . '<td class="num"><strong>₹' . money($m['sum']) . '</strong></td></tr>';
        }
        echo '<tr class="rl-sub"><td class="rl-main" style="font-weight:800">Total payable</td><td>' . count($rows) . ' bills</td>'
           . '<td class="num" style="font-weight:800">₹' . money($sumAll) . '</td></tr>';
        echo '</tbody></table></div>';
    }
    echo '<p class="muted no-print" style="margin-top:8px">Due date = bill date + the party credit days. With no credit days set, the bill date itself is used. Month-wise: an overdue bill counts in the current month, because it is to be paid now.</p>';
}

// ---------------- aging / collection (as of today, ignores from/to) ----------------
if ($r === 'aging') {
    $isPdf = !empty($reportPdf);
    // the whole "who owes what, and how old is it" rule lives in
    // aging_rows() (includes/money.php); this file only draws it
    $agg = aging_rows($fCompany, $fParty);

    $tot = ['b1' => 0, 'b2' => 0, 'b3' => 0, 'b4' => 0, 'total' => 0];
    foreach ($agg as $x) foreach (['b1', 'b2', 'b3', 'b4', 'total'] as $k) $tot[$k] += $x[$k];
    $overdue = $tot['b2'] + $tot['b3'] + $tot['b4'];   // anything more than 30 days old

    // ---- summary stat cards (Total Parties / Total Due / Overdue) ----
    echo '<div class="grid-stats mb">';
    echo '<div class="stat"><div class="stat-label">👥 Total Parties</div><div class="stat-value">' . count($agg) . '</div></div>';
    echo '<div class="stat"><div class="stat-label">📄 Total Due</div><div class="stat-value">₹' . money($tot['total']) . '</div></div>';
    echo '<div class="stat s-bad"><div class="stat-label">⚠️ Overdue (30+ days)</div><div class="stat-value">₹' . money($overdue) . '</div></div>';
    echo '</div>';
    echo '<p class="muted mb">As of today — counted from the BILL date, not the due date. An old opening balance is included too, aged from the day the party was created. The date filter above does not apply here.</p>';

    // ---- the table (wrapped in a bulk-send form on screen) ----
    $canWa = !$isPdf && can('payments.view');
    // Loaded here, not left to the including page: this same file is drawn by
    // reports.php, the PDF writer and the spreadsheet writer, and the call
    // button must not quietly vanish depending on which one drew it.
    if ($canWa) require_once __DIR__ . '/voice.php';
    if ($canWa) echo '<form method="post" id="agingForm">' . csrf_field()
        . '<input type="hidden" name="do" value="preview_aging_bulk">'
        . '<input type="hidden" name="back" value="reports.php?r=aging">';
    echo '<div class="table-wrap"><table class="aging-table"><thead><tr>';
    if ($canWa) echo '<th style="width:26px"><input type="checkbox" title="Select all" onclick="document.querySelectorAll(\'.agchk\').forEach(c=>{if(!c.disabled)c.checked=this.checked})"></th>';
    // data-w hints give the PDF export a wide party column (name + phone +
    // address all live there) and slimmer amount columns, instead of the equal
    // split that used to squeeze the party name and cut it off.
    echo '<th data-w="34">Customer / Party</th><th class="num" data-w="13">0-30 days</th><th class="num" data-w="13">31-60 days</th><th class="num" data-w="13">61-90 days</th><th class="num" data-w="13">90+ days</th><th class="num" data-w="14">Total Due ' . ($isPdf ? 'INR' : '₹') . '</th>';
    echo '</tr></thead><tbody>';

    $cur = $isPdf ? 'INR ' : '₹';
    $bcell = function ($v, $cls) use ($cur) {
        return '<td class="num ' . $cls . '">' . $cur . money($v) . '</td>';
    };
    $cols = $canWa ? 7 : 6;
    foreach ($agg as $x) {
        echo '<tr>';
        // Everything a reminder needs (mobile | amount | name) rides ON the
        // checkbox value, so ONLY ticked rows submit - and each ticked row's
        // amount/name always stays glued to its own mobile. (Separate hidden
        // amount[]/pname[] inputs submitted for every row, ticked or not, which
        // misaligned the arrays and sent one party's dues to another.)
        // The party id rides along as a fourth part so the same tick can also
        // place a CALL, which needs the customer (ledger, do-not-call, cooldown)
        // and not just a phone number. A walk-in has no id and is message-only.
        if ($canWa) echo '<td><input type="checkbox" class="agchk" data-pid="' . (int)$x['party_id'] . '" name="rem[]" value="'
            . e($x['mobile'] . '|' . $x['total'] . '|' . $x['pname'] . '|' . (int)$x['party_id']) . '"'
            . ($x['mobile'] ? '' : ' disabled title="No mobile number"') . '></td>';
        echo '<td><strong>' . e($x['pname']) . '</strong>';
        if ($isPdf) {
            // The PDF renderer flattens a cell to one line, so emoji icons turn
            // into "?" and long text is clipped. Emit plain, icon-free text
            // instead: "Name  Ph 98xxxx, City".
            $bits = [];
            if ($x['mobile']) $bits[] = 'Ph ' . $x['mobile'];
            if ($x['addr']) $bits[] = $x['addr'];
            if ($bits) echo '  ' . e(implode(', ', $bits));
        } else {
            if ($x['mobile']) echo '<div class="muted list-row-sub">📞 ' . e($x['mobile']) . '</div>';
            if ($x['addr']) echo '<div class="muted list-row-sub">📍 ' . e($x['addr']) . '</div>';
        }
        echo '</td>';
        echo $bcell($x['b1'], 'ag-b1') . $bcell($x['b2'], 'ag-b2') . $bcell($x['b3'], 'ag-b3') . $bcell($x['b4'], 'ag-b4');
        echo '<td class="num"><strong>' . $cur . money($x['total']) . '</strong></td>';
        echo '</tr>';
    }
    if (!$agg) echo '<tr><td colspan="' . $cols . '" class="muted">All clear 🎉</td></tr>';
    // total row
    if ($agg) {
        echo '<tr class="ag-total"><td' . ($canWa ? ' colspan="2"' : '') . '><strong>Total</strong></td>';
        echo '<td class="num"><strong>' . $cur . money($tot['b1']) . '</strong></td><td class="num"><strong>' . $cur . money($tot['b2']) . '</strong></td>';
        echo '<td class="num"><strong>' . $cur . money($tot['b3']) . '</strong></td><td class="num"><strong>' . $cur . money($tot['b4']) . '</strong></td>';
        echo '<td class="num"><strong>' . $cur . money($tot['total']) . '</strong></td></tr>';
    }
    echo '</tbody></table></div>';

    // ---- colour legend ----
    echo '<div class="aging-legend no-print"><span><i class="ag-dot ag-b1"></i>0-30 Days</span><span><i class="ag-dot ag-b2"></i>31-60 Days</span><span><i class="ag-dot ag-b3"></i>61-90 Days</span><span><i class="ag-dot ag-b4"></i>90+ Days</span></div>';

    if ($canWa) {
        // goes to the preview screen first - who, what and how much it costs -
        // rather than firing messages straight off a confirm() box
        echo '<div class="page-actions no-print mt"><button class="btn btn-wa" type="submit">📲 Send reminder to selected</button>';
        // Ringing them is the other half of chasing money, and this report is
        // where the owner is actually looking when they decide to chase. It
        // posts the ticked parties to the collection screen's own preview, so
        // there is one place that decides who may be called and what is said.
        // formaction sends the very same ticked list to the collection screen's
        // preview instead - one place decides who may be rung and what is said.
        if (can('payments.add') && voice_enabled())
            echo ' <button class="btn btn-success" type="submit" formaction="collection.php"'
               . ' name="call_selected" value="1">📞 Call the selected</button>';
        echo '</div>';
        echo '</form>';
    }
}

// ---------------- stock report (qty + value, location-wise) ----------------
if ($r === 'stockval' && can('reports.profit')) {
    $locs = all('SELECT * FROM locations WHERE is_active = 1 ORDER BY name');
    $stockMap = [];
    foreach (all('SELECT * FROM stock') as $s) $stockMap[$s['item_id']][$s['location_id']] = (float)$s['qty'];
    $staffHeld = [];
    foreach (all('SELECT item_id, SUM(qty) q FROM staff_stock GROUP BY item_id') as $s) $staffHeld[$s['item_id']] = (float)$s['q'];
    // An item switched off does not give its stock away, and the total below
    // counts it (see stock_value()), so it has to be listed or the rows and
    // the total disagree. Switched-off items appear only while they still
    // carry stock, so the list does not fill up with dead rows.
    $items = all("SELECT i.* FROM items i WHERE i.item_type <> 'service'
                  AND (i.is_active = 1 OR EXISTS (SELECT 1 FROM " . stock_qty_sql() . " sq
                       WHERE sq.item_id = i.id AND ABS(sq.q) > 0.0001))
                  ORDER BY i.name");
    $grandQty = 0; $grandVal = 0; $grandSale = 0;
    // "hide zero" per the owner: rows with 0 everywhere clutter the count and
    // the totals page during stock checking - one tap hides them
    $hideZero = get('hide_zero') === '1';
    if (empty($reportPdf)) {
        $qsBase = $_GET; unset($qsBase['hide_zero']);
        $qs = http_build_query($qsBase);
        echo '<p class="no-print" style="margin-bottom:8px"><a class="btn btn-sm ' . ($hideZero ? '' : 'btn-outline') . '" href="reports.php?' . e($qs) . ($hideZero ? '' : '&hide_zero=1') . '">'
           . ($hideZero ? '✅ Hiding zero-stock items — show all' : 'Hide zero-stock items') . '</a></p>';
    }
    echo '<div class="table-wrap"><table><thead><tr><th>Item</th>';
    foreach ($locs as $l) echo '<th class="num">' . e($l['code']) . '</th>';
    echo '<th class="num">Staff</th><th class="num">Total Qty</th><th class="num">Value (purchase) ₹</th><th class="num">Value (selling) ₹</th></tr></thead><tbody>';
    foreach ($items as $it) {
        $rowQty = $staffHeld[$it['id']] ?? 0;
        foreach ($locs as $l) $rowQty += $stockMap[$it['id']][$l['id']] ?? 0;
        if ($hideZero && abs($rowQty) < 0.0001) continue;
        $rowQty = $staffHeld[$it['id']] ?? 0;
        echo '<tr><td>' . e($it['name']) . (empty($it['is_active']) ? ' <span class="badge badge-warn">Closed</span>' : '') . '</td>';
        foreach ($locs as $l) {
            $qv = $stockMap[$it['id']][$l['id']] ?? 0;
            $rowQty += $qv;
            echo '<td class="num">' . ($qv ?: '·') . '</td>';
        }
        $val = $rowQty * (float)$it['purchase_price'];
        $sval = $rowQty * (float)$it['selling_price'];
        $grandQty += $rowQty; $grandVal += $val; $grandSale += $sval;
        echo '<td class="num">' . (($staffHeld[$it['id']] ?? 0) ?: '·') . '</td>';
        echo '<td class="num"><strong>' . $rowQty . '</strong> ' . e($it['unit']) . '</td>';
        echo '<td class="num">' . money($val) . '</td><td class="num">' . money($sval) . '</td></tr>';
    }
    echo '</tbody></table></div>';
    echo '<div class="grid-stats">';
    echo '<div class="stat"><div class="stat-label">Total Stock Investment (at purchase price)</div><div class="stat-value">₹' . money($grandVal) . '</div></div>';
    echo '<div class="stat s-ok"><div class="stat-label">Stock Market Value (at selling price)</div><div class="stat-value">₹' . money($grandSale) . '</div></div>';
    echo '<div class="stat"><div class="stat-label">Potential Profit on Stock</div><div class="stat-value">₹' . money($grandSale - $grandVal) . '</div></div>';
    echo '</div>';

    // FIFO/weighted-average valuation - only meaningful once Settings >
    // Inventory has costing_method switched on and some purchases have
    // happened since (older stock has no cost layers, see Settings note).
    $costMethod = setting('costing_method', 'current');
    if ($costMethod !== 'current') {
        $layerRows = all("SELECT i.name, i.unit, SUM(l.qty_remaining) q, SUM(l.qty_remaining * l.unit_cost) val
                           FROM stock_cost_layers l JOIN items i ON i.id = l.item_id
                           WHERE l.qty_remaining > 0 GROUP BY l.item_id HAVING q > 0 ORDER BY val DESC");
        $layerTotal = array_sum(array_column($layerRows, 'val'));
        echo '<div class="card mt"><h3>📐 ' . ($costMethod === 'fifo' ? 'FIFO' : 'Weighted-Average') . ' Cost Valuation</h3>';
        echo '<p class="muted mb">Based on actual recorded purchase cost layers (Settings &gt; Inventory) rather than the current purchase price above - more accurate once enough purchases have been logged since this was switched on.</p>';
        echo '<div class="table-wrap"><table><thead><tr><th>Item</th><th class="num">Qty</th><th class="num">Value ₹</th></tr></thead><tbody>';
        foreach ($layerRows as $lr) echo '<tr><td>' . e($lr['name']) . '</td><td class="num">' . (float)$lr['q'] . ' ' . e($lr['unit']) . '</td><td class="num">₹' . money($lr['val']) . '</td></tr>';
        if (!$layerRows) echo '<tr><td colspan="3" class="muted">No cost layers recorded yet - they build up as new purchases come in.</td></tr>';
        echo '<tr style="font-weight:600;border-top:2px solid var(--text)"><td colspan="2">Total</td><td class="num">₹' . money($layerTotal) . '</td></tr>';
        echo '</tbody></table></div></div>';
    }
}

// ---------------- cashbook (day-wise in/out) ----------------
if ($r === 'cashbook') {
    $in = [];
    // Contra/Settle entries net a party's sales due against their purchase
    // due, and 'discount' rows waive a balance as settlement discount - in
    // both cases no real cash or bank movement happens, so neither may ever
    // show up as actual cash flow here.
    // Every collection - party bills, walk-in bills, quick-pay, Razorpay -
    // posts a payments row, so this ONE source covers all money-in. (The old
    // extra "Walk-in sales collection" line summed sales.paid on top of the
    // walk-in payments rows and double-counted every walk-in collection.)
    foreach (all("SELECT pay_date d, SUM(amount) a, mode, (party_id IS NULL) walkin FROM payments WHERE direction='in' AND ' . money_cash_only_sql() . ' AND pay_date BETWEEN ? AND ? GROUP BY pay_date, mode, (party_id IS NULL)", [$from, $to]) as $x)
        $in[] = ['d' => $x['d'], 'desc' => ($x['walkin'] ? 'Walk-in collection (' : 'Party receipt (') . $x['mode'] . ')', 'in' => $x['a'], 'out' => 0];
    foreach (all("SELECT pay_date d, SUM(amount) a, mode, (ref_type = 'sales_return') refund FROM payments WHERE direction='out' AND ' . money_cash_only_sql() . ' AND pay_date BETWEEN ? AND ? GROUP BY pay_date, mode, (ref_type = 'sales_return')", [$from, $to]) as $x)
        $in[] = ['d' => $x['d'], 'desc' => ($x['refund'] ? 'Customer refund (' : 'Supplier payment (') . $x['mode'] . ')', 'in' => 0, 'out' => $x['a']];
    if (can('expenses.view')) {
        foreach (all("SELECT exp_date d, SUM(amount) a FROM expenses WHERE exp_date BETWEEN ? AND ? GROUP BY exp_date", [$from, $to]) as $x)
            $in[] = ['d' => $x['d'], 'desc' => 'Expenses', 'in' => 0, 'out' => $x['a']];
    }
    usort($in, fn($a, $b) => strcmp($a['d'], $b['d']));
    // opening balance = everything before the From date, so last month's
    // closing money carries into this month's Running automatically
    $openingCb = (float)val("SELECT COALESCE(SUM(CASE WHEN direction='in' THEN amount ELSE -amount END),0)
                             FROM payments WHERE ' . money_cash_only_sql() . ' AND pay_date < ?", [$from]);
    if (can('expenses.view')) $openingCb -= (float)val("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE exp_date < ?", [$from]);
    // running total in date order, shown newest-first (today's rows on top)
    $bal = $openingCb;
    foreach ($in as &$x) { $bal += $x['in'] - $x['out']; $x['bal'] = $bal; }
    unset($x);
    $in = array_reverse($in);
    echo '<div class="table-wrap"><table><thead><tr><th>Date</th><th>Description</th><th class="num">In ₹</th><th class="num">Out ₹</th><th class="num">Running</th></tr></thead><tbody>';
    foreach ($in as $x) {
        echo '<tr><td>' . dmy($x['d']) . '</td><td>' . e($x['desc']) . '</td><td class="num">' . ($x['in'] ? money($x['in']) : '') . '</td><td class="num">' . ($x['out'] ? money($x['out']) : '') . '</td><td class="num">' . money($x['bal']) . '</td></tr>';
    }
    echo '<tr style="background:var(--card-alt);font-weight:700"><td>' . dmy($from) . '</td><td>🏦 Opening Balance (before ' . dmy($from) . ')</td><td class="num"></td><td class="num"></td><td class="num">' . money($openingCb) . '</td></tr>';
    echo '</tbody></table></div>';
    echo '<p class="muted">Note: collection on sales bills with a party is counted under "Party receipt"; walk-in is separate.</p>';
}

// ---------------- bank account ledger (Vyapar-style passbook) ----------------
// Every payment-in/out and expense already carries a bank_account_id - this
// just filters to one account, adds an opening balance carried forward from
// before $from, and enriches each row with the actual invoice/bill number
// and customer/party/category name so it reads like a real bank statement
// instead of a raw payments dump.
if ($r === 'bank_ledger' && can('payments.view')) {
    $bank = $bankId ? row('SELECT * FROM bank_accounts WHERE id = ?' . bank_hide_sql(), [$bankId]) : null;
    if (!$bank) {
        echo '<p class="muted">First add a bank account from Settings &gt; Bank Accounts.</p>';
    } else {
        $openingBal = (float)val("SELECT b.opening_balance
            + COALESCE((SELECT SUM(amount) FROM payments WHERE bank_account_id=? AND direction='in' AND pay_date < ?),0)
            - COALESCE((SELECT SUM(amount) FROM payments WHERE bank_account_id=? AND direction='out' AND pay_date < ?),0)
            - COALESCE((SELECT SUM(amount) FROM expenses WHERE bank_account_id=? AND exp_date < ?),0)
            + COALESCE((SELECT SUM(amount) FROM money_transfers WHERE status='done' AND to_bank_id=? AND txn_type IN ('cash_to_bank','bank_to_bank') AND txn_date < ?),0)
            - COALESCE((SELECT SUM(amount) FROM money_transfers WHERE status='done' AND from_bank_id=? AND txn_type IN ('bank_to_cash','bank_to_bank') AND txn_date < ?),0)
            + COALESCE((SELECT SUM(amount) FROM money_transfers WHERE status='done' AND to_bank_id=? AND txn_type='bank_adjust' AND adjust_dir='add' AND txn_date < ?),0)
            - COALESCE((SELECT SUM(amount) FROM money_transfers WHERE status='done' AND to_bank_id=? AND txn_type='bank_adjust' AND adjust_dir='reduce' AND txn_date < ?),0)
            FROM bank_accounts b WHERE b.id=?", [$bankId, $from, $bankId, $from, $bankId, $from, $bankId, $from, $bankId, $from, $bankId, $from, $bankId, $from, $bankId]);

        $rows = [];
        $pays = all("SELECT p.*, pt.name party_name FROM payments p LEFT JOIN parties pt ON pt.id = p.party_id
                     WHERE p.bank_account_id = ? AND p.pay_date BETWEEN ? AND ? ORDER BY p.pay_date, p.id", [$bankId, $from, $to]);
        foreach ($pays as $p) {
            $refNo = '-'; $link = null;
            if ($p['ref_type'] === 'sale' && $p['ref_id']) {
                $refNo = val('SELECT invoice_no FROM sales WHERE id = ?', [$p['ref_id']]) ?: '-';
                $link = 'sale_view.php?id=' . (int)$p['ref_id'];
            } elseif ($p['ref_type'] === 'purchase' && $p['ref_id']) {
                $refNo = val("SELECT IF(bill_no = '', CONCAT('#', id), bill_no) FROM purchases WHERE id = ?", [$p['ref_id']]) ?: '-';
                $link = 'purchase_view.php?id=' . (int)$p['ref_id'];
            } elseif ($p['party_id']) {
                $link = 'parties.php?action=ledger&id=' . (int)$p['party_id'];
            }
            $rows[] = ['sort' => $p['pay_date'] . '-' . str_pad($p['id'], 8, '0', STR_PAD_LEFT),
                       'date' => $p['pay_date'], 'type' => $p['direction'] === 'in' ? 'Receipt' : 'Payment',
                       'ref' => $refNo, 'name' => $p['party_name'] ?: 'Walk-in', 'mode' => $p['mode'], 'link' => $link,
                       'in' => $p['direction'] === 'in' ? (float)$p['amount'] : 0, 'out' => $p['direction'] === 'out' ? (float)$p['amount'] : 0];
        }
        foreach (all('SELECT * FROM expenses WHERE bank_account_id = ? AND exp_date BETWEEN ? AND ? ORDER BY exp_date, id', [$bankId, $from, $to]) as $x) {
            $rows[] = ['sort' => $x['exp_date'] . '-9' . str_pad($x['id'], 8, '0', STR_PAD_LEFT),
                       'date' => $x['exp_date'], 'type' => 'Expense', 'ref' => '-', 'name' => $x['category'], 'mode' => $x['mode'],
                       'link' => (can('expenses.view') ? 'expenses.php?from=' . $x['exp_date'] . '&to=' . $x['exp_date'] : null),
                       'in' => 0, 'out' => (float)$x['amount']];
        }
        // internal money movements touching this account (deposits, withdrawals,
        // bank-to-bank, balance adjustments) - so the passbook matches reality
        foreach (all("SELECT mt.*, fb.account_name from_bank, tb.account_name to_bank FROM money_transfers mt
                      LEFT JOIN bank_accounts fb ON fb.id = mt.from_bank_id LEFT JOIN bank_accounts tb ON tb.id = mt.to_bank_id
                      WHERE mt.status='done' AND (mt.from_bank_id = ? OR mt.to_bank_id = ?) AND mt.txn_date BETWEEN ? AND ?
                      ORDER BY mt.txn_date, mt.id", [$bankId, $bankId, $from, $to]) as $t) {
            $isIn = ((int)$t['to_bank_id'] === (int)$bankId && in_array($t['txn_type'], ['cash_to_bank', 'bank_to_bank'], true))
                 || ($t['txn_type'] === 'bank_adjust' && $t['adjust_dir'] === 'add');
            $label = ['cash_to_bank' => 'Cash deposited', 'bank_to_cash' => 'Cash withdrawn',
                      'bank_to_bank' => ((int)$t['from_bank_id'] === (int)$bankId ? 'Transfer to ' . $t['to_bank'] : 'Transfer from ' . $t['from_bank']),
                      'bank_adjust' => ($t['adjust_dir'] === 'add' ? 'Balance adjusted (add)' : 'Balance adjusted (reduce)')][$t['txn_type']] ?? $t['txn_type'];
            $rows[] = ['sort' => $t['txn_date'] . '-5' . str_pad($t['id'], 8, '0', STR_PAD_LEFT),
                       'date' => $t['txn_date'], 'type' => $label, 'ref' => '-', 'name' => $t['notes'] ?: '-', 'mode' => 'transfer',
                       'link' => 'cash_bank.php', 'in' => $isIn ? (float)$t['amount'] : 0, 'out' => $isIn ? 0 : (float)$t['amount']];
        }
        usort($rows, fn($a, $b) => strcmp($a['sort'], $b['sort']));

        // Running balance is computed in true date order, but the passbook is
        // SHOWN newest-first: the closing balance sits at the very top, then
        // today's entries, down to the oldest and finally the opening balance -
        // so the fresh activity never needs scrolling for.
        $bal = $openingBal; $totalIn = 0; $totalOut = 0;
        foreach ($rows as &$x) {
            $bal += $x['in'] - $x['out'];
            $totalIn += $x['in']; $totalOut += $x['out'];
            $x['bal'] = $bal;
        }
        unset($x);
        $rows = array_reverse($rows);
        echo '<h3>' . e($bank['account_name']) . ' - ' . e($bank['bank_name']) . ($bank['account_number'] ? ' (A/C: ' . e($bank['account_number']) . ')' : '') . '</h3>';
        // 3 columns (Description+date combined, signed Amount, running Balance)
        // instead of 8 - reads as a clean passbook-style list on screen, while
        // staying a real <table> so report_pdf.php's DOMDocument-to-PDF
        // converter and the CSV exporter (both of which only understand
        // <table> markup) keep working unchanged.
        echo '<div class="table-wrap list-style-table"><table><thead><tr><th data-w="54">Description</th><th class="num" data-w="23">Amount ₹</th><th class="num" data-w="23">Balance ₹</th></tr></thead><tbody>';
        echo '<tr><td><strong>Balance now</strong> <span class="list-row-sub muted">' . dmy($to) . ' · this period: ' . ($totalIn - $totalOut >= 0 ? '+' : '-') . '₹' . money(abs($totalIn - $totalOut)) . '</span></td><td class="num"></td><td class="num"><strong>₹' . money($bal) . '</strong></td></tr>';
        foreach ($rows as $x) {
            $amt = $x['in'] ?: -$x['out'];
            $descBits = [$x['type']];
            if ($x['ref'] !== '-') $descBits[] = $x['ref'];
            if ($x['name'] && $x['name'] !== '-') $descBits[] = $x['name'];
            $descText = e(implode(' - ', $descBits));
            $descHtml = !empty($x['link']) ? '<a href="' . e($x['link']) . '">' . $descText . '</a>' : $descText;
            echo '<tr><td><strong>' . $descHtml . '</strong> <span class="list-row-sub muted">' . dmy($x['date']) . ' · ' . e(ucfirst($x['mode'])) . '</span></td>'
               . '<td class="num" style="color:' . ($amt >= 0 ? 'var(--ok)' : 'var(--bad)') . '"><strong>' . ($amt >= 0 ? '+' : '-') . '₹' . money(abs($amt)) . '</strong></td>'
               . '<td class="num">₹' . money($x['bal']) . '</td></tr>';
        }
        if (!$rows) echo '<tr><td colspan="3" class="muted">No transactions in this period.</td></tr>';
        echo '<tr><td><strong>Opening Balance</strong> <span class="list-row-sub muted">before ' . dmy($from) . '</span></td><td class="num"></td><td class="num"><strong>₹' . money($openingBal) . '</strong></td></tr>';
        echo '</tbody></table></div>';
    }
}

// ---------------- expense report ----------------
if ($r === 'expense' && can('expenses.view')) {
    // staff privacy: only the full admin sees the whole shop's expenses
    $expScope = is_full_admin() ? '' : ' AND created_by = ' . (int)current_user()['id'];
    $rows = all("SELECT category, COUNT(*) cnt, SUM(amount) total FROM expenses WHERE exp_date BETWEEN ? AND ? $expScope GROUP BY category ORDER BY total DESC", [$from, $to]);
    // shop and home listed apart, because "where did the money go" and "how
    // much went home" are two different questions the owner asks of one screen
    $shopRows = array_values(array_filter($rows, fn($x) => !expense_is_home($x['category'])));
    $homeRows = array_values(array_filter($rows, fn($x) => expense_is_home($x['category'])));
    $shopSum = array_sum(array_column($shopRows, 'total'));
    $homeSum = array_sum(array_column($homeRows, 'total'));

    echo '<div class="table-wrap"><table><thead><tr><th>Category</th><th class="num">Entries</th><th class="num">Total ₹</th></tr></thead><tbody>';
    echo '<tr style="font-weight:600"><td colspan="3">🏪 Business spending</td></tr>';
    foreach ($shopRows as $x) echo '<tr><td style="padding-left:20px">' . e($x['category']) . '</td><td class="num">' . $x['cnt'] . '</td><td class="num">' . money($x['total']) . '</td></tr>';
    if (!$shopRows) echo '<tr><td colspan="3" class="muted" style="padding-left:20px">—</td></tr>';
    echo '<tr style="font-weight:600;border-top:1px solid var(--border,#ddd)"><td>Business total</td><td></td><td class="num">' . money($shopSum) . '</td></tr>';

    echo '<tr style="font-weight:600"><td colspan="3" style="padding-top:10px">🏠 Household / personal</td></tr>';
    foreach ($homeRows as $x) echo '<tr><td style="padding-left:20px">' . e($x['category']) . '</td><td class="num">' . $x['cnt'] . '</td><td class="num">' . money($x['total']) . '</td></tr>';
    if (!$homeRows) echo '<tr><td colspan="3" class="muted" style="padding-left:20px">—</td></tr>';
    echo '<tr style="font-weight:600;border-top:1px solid var(--border,#ddd)"><td>Household total</td><td></td><td class="num">' . money($homeSum) . '</td></tr>';

    echo '<tr style="font-weight:700;border-top:2px solid var(--text)"><td>Grand total</td><td></td><td class="num">' . money($shopSum + $homeSum) . '</td></tr>';
    echo '</tbody></table></div>';

    // ...and month by month, so "ઘરે આ મહિને કેટલા ગયા" is one glance
    $byMonth = expense_home_by_month($from, $to);
    if (count($byMonth) > 1 || $homeSum > 0.009) {
        echo '<div class="card mt"><h3>📅 By month — business and household</h3>';
        echo '<div class="table-wrap"><table><thead><tr><th>Month</th><th class="num">🏪 Business</th><th class="num">🏠 Household</th><th class="num">Total</th></tr></thead><tbody>';
        foreach ($byMonth as $mm)
            echo '<tr><td>' . date('M Y', strtotime($mm['ym'] . '-01')) . '</td>'
               . '<td class="num">' . money($mm['shop']) . '</td>'
               . '<td class="num">' . money($mm['home']) . '</td>'
               . '<td class="num">' . money($mm['total']) . '</td></tr>';
        echo '<tr style="font-weight:700;border-top:2px solid var(--text)"><td>Total</td>'
           . '<td class="num">' . money(array_sum(array_column($byMonth, 'shop'))) . '</td>'
           . '<td class="num">' . money(array_sum(array_column($byMonth, 'home'))) . '</td>'
           . '<td class="num">' . money(array_sum(array_column($byMonth, 'total'))) . '</td></tr>';
        echo '</tbody></table></div></div>';
    }
}

// ---------------- bill-wise profit ----------------
if ($r === 'bill_profit' && can('reports.profit')) {
    list($ew, $ep) = report_extra_where('s', $fCompany, $fParty, $fStatus, $fUser);
    $rows = all("SELECT s.id, s.invoice_no, s.sale_date, s.customer_name, s.total,
                 s.discount, s.loyalty_discount, s.adjustment, s.round_off,
                 SUM(si.total) rev, COALESCE(SUM(si.line_disc),0) ldisc,
                 SUM(" . profit_cost_sql() . ") cost
                 FROM sales s JOIN sale_items si ON si.sale_id = s.id JOIN items i ON i.id = si.item_id
                 WHERE s.is_cancelled = 0 AND s.sale_date BETWEEN ? AND ? $ew GROUP BY s.id ORDER BY s.id DESC", array_merge([$from, $to], $ep));
    // Profit is what actually stays in the pocket: item margin MINUS the
    // discount given on the bill (incl. loyalty points), +/- adjustment and
    // round-off. GST is excluded from both sides. Earlier the discount was
    // ignored, so a discounted bill showed more profit than it really made.
    $tp = 0; $td = 0; $tb = 0;
    $body = '';
    foreach ($rows as $x) {
        // si.total (rev) is already net of per-item line discounts, so only
        // the bill-level ones reduce netRev here; the Discount column shows
        // everything given (line + bill + loyalty).
        $billDisc = (float)$x['discount'] + (float)$x['loyalty_discount'];
        $disc = $billDisc + (float)$x['ldisc'];
        $netRev = (float)$x['rev'] - $billDisc + (float)$x['adjustment'] + (float)$x['round_off'];
        $pf = $netRev - (float)$x['cost'];
        $tp += $pf; $td += $disc; $tb += (float)$x['total'];
        $mg = $netRev > 0 ? round($pf / $netRev * 100, 1) : 0;
        $body .= '<tr><td><a href="sale_view.php?id=' . $x['id'] . '">' . e($x['invoice_no']) . '</a></td><td>' . dmy($x['sale_date']) . '</td><td>' . e($x['customer_name'] ?: 'Walk-in') . '</td><td class="num">' . money($x['total']) . '</td><td class="num">' . money($x['cost']) . '</td><td class="num">' . ($disc > 0 ? money($disc) : '-') . '</td><td class="num" style="color:' . ($pf >= 0 ? 'var(--ok)' : 'var(--bad)') . '">' . money($pf) . '</td><td class="num">' . $mg . '%</td></tr>';
    }
    if (empty($reportPdf)) {
        echo '<div class="grid-stats mb">';
        echo '<div class="stat"><div class="stat-label">🧾 Bills</div><div class="stat-value">' . count($rows) . '</div></div>';
        echo '<div class="stat"><div class="stat-label">💰 Total Bill</div><div class="stat-value">₹' . money($tb) . '</div></div>';
        echo '<div class="stat s-warn"><div class="stat-label">🏷️ Discount Given</div><div class="stat-value">₹' . money($td) . '</div></div>';
        echo '<div class="stat ' . ($tp >= 0 ? 's-ok' : 's-bad') . '"><div class="stat-label">📈 Net Profit</div><div class="stat-value">₹' . money($tp) . '</div></div>';
        echo '</div>';
    }
    echo '<div class="table-wrap"><table><thead><tr><th>Invoice</th><th>Date</th><th>Customer</th><th class="num">Bill ₹</th><th class="num">Cost ₹</th><th class="num">Discount ₹</th><th class="num">Profit ₹</th><th class="num">Margin %</th></tr></thead><tbody>';
    echo $body;
    echo '<tr><td colspan="5"><strong>Total</strong></td><td class="num"><strong>' . money($td) . '</strong></td><td class="num"><strong>' . money($tp) . '</strong></td><td></td></tr>';
    echo '</tbody></table></div>';
    echo '<p class="muted">Profit = items (sale − cost) − discount − loyalty points ± adjustment/round-off. GST is not counted as profit. Cost = the purchase price at the time of the bill; for old bills, the current purchase price is used.</p>';
}

// ---------------- sold on the day (by when the item was put on a bill) ----------------
if ($r === 'sold_on_day' && can('reports.profit')) {
    require_once __DIR__ . '/sold_on_day.php';
    list($ew, $ep) = report_extra_where('s', $fCompany, $fParty, $fStatus, $fUser);
    $sod = sold_on_day_rows($from, $to, $ew, $ep);
    $days = sold_on_day_totals($sod);
    $tR = array_sum(array_column($days, 'rev')); $tC = array_sum(array_column($days, 'cost')); $tL = array_sum(array_column($days, 'late'));
    if (empty($reportPdf)) {
        echo '<div class="grid-stats mb">';
        echo '<div class="stat"><div class="stat-label">💰 Sold in this period</div><div class="stat-value">₹' . money($tR) . '</div></div>';
        echo '<div class="stat ' . ($tR - $tC >= 0 ? 's-ok' : 's-bad') . '"><div class="stat-label">📈 Profit</div><div class="stat-value">₹' . money($tR - $tC) . '</div></div>';
        echo '<div class="stat s-warn"><div class="stat-label">➕ Added to older bills</div><div class="stat-value">₹' . money($tL) . '</div></div>';
        echo '</div>';
    }
    echo '<div class="table-wrap"><table><thead><tr><th>Day</th><th class="num">Bills</th><th class="num">Pieces</th><th class="num">Sold ₹</th><th class="num">Cost ₹</th><th class="num">Profit ₹</th><th class="num">of it on older bills ₹</th></tr></thead><tbody>';
    foreach ($days as $d => $x) {
        $pf = $x['rev'] - $x['cost'];
        echo '<tr><td><a href="reports.php?r=sold_on_day&from=' . e($d) . '&to=' . e($d) . '">' . dmy($d) . '</a></td><td class="num">' . count($x['bills']) . '</td><td class="num">' . (float)round($x['units'], 2)
           . '</td><td class="num">' . money($x['rev']) . '</td><td class="num">' . money($x['cost']) . '</td><td class="num" style="color:' . ($pf >= 0 ? 'var(--ok)' : 'var(--bad)') . '">' . money($pf)
           . '</td><td class="num">' . ($x['late'] ? money($x['late']) : '-') . '</td></tr>';
    }
    echo '<tr><td><strong>Total</strong></td><td></td><td></td><td class="num"><strong>' . money($tR) . '</strong></td><td class="num"><strong>' . money($tC) . '</strong></td><td class="num"><strong>' . money($tR - $tC) . '</strong></td><td class="num"><strong>' . money($tL) . '</strong></td></tr>';
    echo '</tbody></table></div>';
    // one day picked: every item behind that day's number
    if ($from === $to && $sod) {
        echo '<h3 class="mt">What was sold on ' . dmy($from) . '</h3><div class="table-wrap"><table><thead><tr><th>Bill</th><th>Bill date</th><th>Customer</th><th>Item</th><th class="num">Pieces</th><th class="num">Sold ₹</th><th class="num">Profit ₹</th></tr></thead><tbody>';
        foreach ($sod as $x) echo '<tr><td><a href="sale_view.php?id=' . $x['sale_id'] . '">' . e($x['invoice_no']) . '</a></td><td>' . dmy($x['sale_date']) . ($x['sale_date'] < $x['d'] ? ' <span class="badge badge-warn">added later</span>' : '')
           . '</td><td>' . e($x['customer'] ?: 'Walk-in') . '</td><td>' . e($x['item']) . '</td><td class="num">' . (float)round($x['units'], 2) . '</td><td class="num">' . money($x['rev']) . '</td><td class="num">' . money($x['rev'] - $x['cost']) . '</td></tr>';
        echo '</tbody></table></div>';
    }
    echo '<p class="muted">Counted on the day each item was really put on a bill — an item added on the 10th to a bill dated the 1st is the 10th\'s sale. A piece taken off a bill shows as minus on that day.'
       . ' Value is the bill\'s price less its share of the bill discount; GST is not counted. Services count on the day the bill was entered. The Daily Sales report still goes by the bill date.</p>';
}

// ---------------- website visitors (daily unique) ----------------
if ($r === 'web_visits') {
    // people only; robots (Google, link previews, monitors) are counted apart and shown below
    $rows = all('SELECT visit_date d, COUNT(*) uniq_visitors, SUM(views) views FROM site_visits
                 WHERE visit_date BETWEEN ? AND ?' . site_visits_people() . ' GROUP BY visit_date ORDER BY visit_date DESC', [$from, $to]);
    $bots = row("SELECT COUNT(*) u, COALESCE(SUM(views),0) v FROM site_visits WHERE visit_date BETWEEN ? AND ? AND (visitor_hash LIKE 'x:%' OR views > 300)", [$from, $to]);
    $tu = array_sum(array_column($rows, 'uniq_visitors')); $tv = array_sum(array_column($rows, 'views'));
    if (empty($reportPdf)) {
        echo '<div class="grid-stats mb">';
        echo '<div class="stat"><div class="stat-label">👥 Unique Visitors (period)</div><div class="stat-value">' . $tu . '</div></div>';
        echo '<div class="stat"><div class="stat-label">👀 Page Views</div><div class="stat-value">' . $tv . '</div></div>';
        $today = row('SELECT COUNT(*) u, COALESCE(SUM(views),0) v FROM site_visits WHERE visit_date = CURDATE()' . site_visits_people());
        echo '<div class="stat s-ok"><div class="stat-label">📅 Today</div><div class="stat-value">' . (int)$today['u'] . ' <span style="font-size:13px;font-weight:500">visitors</span></div></div>';
        echo '</div>';
        if ($rows && function_exists('svg_line_chart')) {
            $cd = array_reverse(array_map(fn($x) => ['label' => date('d/m', strtotime($x['d'])), 'val' => (int)$x['uniq_visitors']], array_slice($rows, 0, 14)));
            echo '<div class="card"><h3>Unique visitors per day</h3>' . svg_line_chart($cd, '#4f46e5') . '</div>';
        }
    }
    echo '<div class="table-wrap"><table><thead><tr><th>Date</th><th class="num">Unique Visitors</th><th class="num">Page Views</th></tr></thead><tbody>';
    foreach ($rows as $x) echo '<tr><td>' . dmy($x['d']) . '</td><td class="num">' . (int)$x['uniq_visitors'] . '</td><td class="num">' . (int)$x['views'] . '</td></tr>';
    if (!$rows) echo '<tr><td colspan="3" class="muted">No visits recorded in this period yet. (Counting starts once this update is live; staff logins are not counted.)</td></tr>';
    echo '</tbody></table></div>';
    echo '<p class="muted" style="font-size:12.5px">Robots not counted above (Google and other search engines, WhatsApp / Facebook link previews, monitors, and any "visitor" opening 300+ pages in a day): ' . (int)$bots['u'] . ' robot visitors, ' . (int)$bots['v'] . ' page loads.'
       . ' A page view is one page opened by a person (searches and background loads are not counted).'
       . (setting('visits_clean_from') !== '' ? ' Days before ' . dmy(setting('visits_clean_from')) . ' were counted the old way, with robots and background loads inside, so they look much bigger.' : '') . '</p>';
}

// ---------------- staff stock ----------------
if ($r === 'staff') {
    $rows = all('SELECT u2.name staff, i.name item, ss.qty, i.unit FROM staff_stock ss
                 JOIN users u2 ON u2.id = ss.user_id JOIN items i ON i.id = ss.item_id
                 WHERE ss.qty > 0 ORDER BY u2.name, i.name');
    echo '<div class="table-wrap"><table><thead><tr><th>Staff</th><th>Item</th><th class="num">Qty held</th></tr></thead><tbody>';
    foreach ($rows as $x) echo '<tr><td>' . e($x['staff']) . '</td><td>' . e($x['item']) . '</td><td class="num">' . (float)$x['qty'] . ' ' . e($x['unit']) . '</td></tr>';
    if (!$rows) echo '<tr><td colspan="3" class="muted">No stock with staff.</td></tr>';
    echo '</tbody></table></div>';
    $used = all('SELECT u2.name staff, i.name item, SUM(tm.qty) qty FROM task_materials tm
                 JOIN tasks t ON t.id = tm.task_id JOIN users u2 ON u2.id = t.assigned_to JOIN items i ON i.id = tm.item_id
                 WHERE DATE(t.end_time) BETWEEN ? AND ? GROUP BY t.assigned_to, tm.item_id ORDER BY u2.name', [$from, $to]);
    echo '<div class="card"><h2>Material used on tasks (period)</h2><div class="table-wrap" style="box-shadow:none"><table class="table-sm"><thead><tr><th>Staff</th><th>Item</th><th class="num">Used</th></tr></thead><tbody>';
    foreach ($used as $x) echo '<tr><td>' . e($x['staff']) . '</td><td>' . e($x['item']) . '</td><td class="num">' . (float)$x['qty'] . '</td></tr>';
    echo '</tbody></table></div></div>';
}

// ---------------- repair party TAT ----------------
if ($r === 'repair_tat') {
    $rows = all('SELECT pt.name party, COUNT(*) jobs,
                 AVG(DATEDIFF(COALESCE(r.received_back_date, CURDATE()), r.sent_date)) avg_days,
                 MAX(DATEDIFF(COALESCE(r.received_back_date, CURDATE()), r.sent_date)) max_days,
                 SUM(r.received_back_date IS NULL) still_out
                 FROM repairs r JOIN parties pt ON pt.id = r.outsource_party_id
                 WHERE r.sent_date IS NOT NULL AND r.sent_date BETWEEN ? AND ?
                 GROUP BY r.outsource_party_id ORDER BY avg_days DESC', [$from, $to]);
    echo '<div class="card"><p class="muted">How many days each repairing party takes — analysis of outsourced jobs.</p></div>';
    echo '<div class="table-wrap"><table><thead><tr><th>Repair party</th><th class="num">Jobs</th><th class="num">Avg days</th><th class="num">Max days</th><th class="num">Still with them</th></tr></thead><tbody>';
    foreach ($rows as $x) echo '<tr><td>' . e($x['party']) . '</td><td class="num">' . $x['jobs'] . '</td><td class="num">' . round($x['avg_days'], 1) . '</td><td class="num">' . $x['max_days'] . '</td><td class="num">' . $x['still_out'] . '</td></tr>';
    if (!$rows) echo '<tr><td colspan="5" class="muted">No outsourced jobs in this period.</td></tr>';
    echo '</tbody></table></div>';
}

// ---------------- warranty company TAT ----------------
if ($r === 'warranty_tat') {
    $rows = all('SELECT pt.name company, COUNT(*) claims,
                 AVG(DATEDIFF(COALESCE(w.back_date, CURDATE()), w.sent_date)) avg_days,
                 MAX(DATEDIFF(COALESCE(w.back_date, CURDATE()), w.sent_date)) max_days,
                 SUM(w.back_date IS NULL AND w.status = "sent") pending
                 FROM warranty_claims w JOIN parties pt ON pt.id = w.party_id
                 WHERE w.sent_date IS NOT NULL AND w.sent_date BETWEEN ? AND ?
                 GROUP BY w.party_id ORDER BY avg_days DESC', [$from, $to]);
    echo '<div class="card"><p class="muted">How long each company takes on warranty claims — days from sent to back.</p></div>';
    echo '<div class="table-wrap"><table><thead><tr><th>Company</th><th class="num">Claims</th><th class="num">Avg days</th><th class="num">Max days</th><th class="num">Pending</th></tr></thead><tbody>';
    foreach ($rows as $x) echo '<tr><td>' . e($x['company']) . '</td><td class="num">' . $x['claims'] . '</td><td class="num">' . round($x['avg_days'], 1) . '</td><td class="num">' . $x['max_days'] . '</td><td class="num">' . $x['pending'] . '</td></tr>';
    if (!$rows) echo '<tr><td colspan="5" class="muted">No claims sent in this period.</td></tr>';
    echo '</tbody></table></div>';
}

// ---------------- technician SLA / performance ----------------
if ($r === 'tech_sla') {
    $rows = all("SELECT u2.name staff, COUNT(*) jobs,
                 AVG(TIMESTAMPDIFF(MINUTE, t.start_time, t.end_time)) avg_min,
                 SUM(t.scheduled_date IS NOT NULL AND DATE(t.end_time) <= t.scheduled_date) on_time,
                 SUM(t.scheduled_date IS NOT NULL) has_schedule,
                 SUM(t.service_charge + t.material_total) revenue
                 FROM tasks t JOIN users u2 ON u2.id = t.assigned_to
                 WHERE t.status = 'completed' AND DATE(t.end_time) BETWEEN ? AND ?
                 GROUP BY t.assigned_to ORDER BY jobs DESC", [$from, $to]);
    echo '<div class="card"><p class="muted">On-time % per technician, based on field task/installation job completion time vs. scheduled date.</p></div>';
    echo '<div class="table-wrap"><table><thead><tr><th>Technician</th><th class="num">Jobs Completed</th><th class="num">Avg Duration</th><th class="num">On-Time %</th><th class="num">Revenue ₹</th></tr></thead><tbody>';
    foreach ($rows as $x) {
        $avgMin = $x['avg_min'] !== null ? round($x['avg_min']) : null;
        $pct = $x['has_schedule'] > 0 ? round($x['on_time'] / $x['has_schedule'] * 100) : null;
        $pctCls = $pct === null ? '' : ($pct >= 80 ? 'badge-ok' : ($pct >= 50 ? 'badge-warn' : 'badge-bad'));
        echo '<tr><td>' . e($x['staff']) . '</td><td class="num">' . $x['jobs'] . '</td>'
           . '<td class="num">' . ($avgMin !== null ? ($avgMin >= 60 ? round($avgMin / 60, 1) . ' hr' : $avgMin . ' min') : '-') . '</td>'
           . '<td class="num">' . ($pct !== null ? '<span class="badge ' . $pctCls . '">' . $pct . '%</span>' : '-') . '</td>'
           . '<td class="num">₹' . money($x['revenue']) . '</td></tr>';
    }
    if (!$rows) echo '<tr><td colspan="5" class="muted">No completed tasks in this period.</td></tr>';
    echo '</tbody></table></div>';
}

// ---------------- AI sales forecast (weighted moving average) ----------------
// Not a real ML model (no server-side ML stack on shared hosting) - a
// weighted moving average over the last 3 full calendar months, weighted
// 1:2:3 toward the most recent month, is a standard, well-understood
// forecasting technique and good enough to guide "how much should I
// reorder" without needing an external service or GPU.
if ($r === 'forecast') {
    $m3Start = date('Y-m-01', strtotime('first day of -3 months'));
    $curMonthStart = date('Y-m-01');
    $monthly = all("SELECT si.item_id, DATE_FORMAT(s.sale_date, '%Y-%m') ym, SUM(si.qty) qty
                     FROM sale_items si JOIN sales s ON s.id = si.sale_id
                     WHERE s.is_cancelled = 0 AND s.sale_date >= ? AND s.sale_date < ?
                     GROUP BY si.item_id, ym", [$m3Start, $curMonthStart]);
    $byItem = [];
    foreach ($monthly as $m) $byItem[$m['item_id']][$m['ym']] = (float)$m['qty'];
    $months = [];
    for ($i = 3; $i >= 1; $i--) $months[] = month_key($i);

    $items = all('SELECT i.*, COALESCE((SELECT SUM(qty) FROM stock WHERE item_id = i.id),0) stock
                  FROM items i WHERE i.is_active = 1 AND i.item_type = "product" ORDER BY i.name');
    $forecastRows = [];
    foreach ($items as $it) {
        $m = $byItem[$it['id']] ?? [];
        $q1 = $m[$months[0]] ?? 0; $q2 = $m[$months[1]] ?? 0; $q3 = $m[$months[2]] ?? 0;
        if ($q1 == 0 && $q2 == 0 && $q3 == 0) continue; // never sold recently - nothing to forecast
        $forecast = ($q1 * 1 + $q2 * 2 + $q3 * 3) / 6;
        $trend = $q3 > $q2 && $q2 > $q1 ? 'up' : ($q3 < $q2 && $q2 < $q1 ? 'down' : 'flat');
        $suggest = max(0, ceil($forecast - (float)$it['stock']));
        $forecastRows[] = ['it' => $it, 'q1' => $q1, 'q2' => $q2, 'q3' => $q3, 'forecast' => $forecast, 'trend' => $trend, 'suggest' => $suggest];
    }
    usort($forecastRows, fn($a, $b) => $b['forecast'] <=> $a['forecast']);
    $trendIcon = ['up' => '📈', 'down' => '📉', 'flat' => '➡️'];
    echo '<p class="muted mb">Estimate for next month based on the last 3 months\' sales (weighted average, recent months weighted higher) - not true AI/ML, but useful for trend + reorder guidance.</p>';
    echo '<div class="table-wrap"><table><thead><tr><th>Item</th><th class="num">' . $months[0] . '</th><th class="num">' . $months[1] . '</th><th class="num">' . $months[2] . '</th><th class="num">Forecast (next month)</th><th>Trend</th><th class="num">Current Stock</th><th class="num">Suggested Reorder</th></tr></thead><tbody>';
    foreach ($forecastRows as $fr) {
        echo '<tr><td>' . e($fr['it']['name']) . '</td><td class="num">' . $fr['q1'] . '</td><td class="num">' . $fr['q2'] . '</td><td class="num">' . $fr['q3'] . '</td>'
           . '<td class="num"><strong>' . number_format($fr['forecast'], 1) . '</strong> ' . e($fr['it']['unit']) . '</td>'
           . '<td>' . $trendIcon[$fr['trend']] . '</td><td class="num">' . (float)$fr['it']['stock'] . '</td>'
           . '<td class="num">' . ($fr['suggest'] > 0 ? '<strong>' . $fr['suggest'] . '</strong>' : '<span class="muted">-</span>') . '</td></tr>';
    }
    if (!$forecastRows) echo '<tr><td colspan="8" class="muted">No sales data in the last 3 months.</td></tr>';
    echo '</tbody></table></div>';
}

// ---------------- low stock / auto purchase suggestion ----------------
if ($r === 'low') {
    $rows = low_stock_items($stockLoc ?: null);
    $canReorder = can('purchases.add') && $rows;
    echo '<p class="muted mb">' . ($stockLoc ? 'Showing stock at the selected location only.' : 'Showing stock summed across every location - pick one location above for a location-specific reorder list.') . '</p>';
    if ($canReorder) echo '<p class="muted mb">Select item(s) and press "🛒 Create Purchase for Selected" below - the New Purchase form opens with item/qty pre-filled, you just need to pick the party.</p>';
    echo '<div class="table-wrap"><table><thead><tr>' . ($canReorder ? '<th></th>' : '') . '<th>Item</th><th class="num">In stock</th><th class="num">Min level</th><th class="num">To order</th><th>Last Supplier</th></tr></thead><tbody>';
    foreach ($rows as $x) {
        $toOrder = max((float)$x['min_stock'] * 2 - (float)$x['q'], (float)$x['min_stock']);
        echo '<tr>';
        if ($canReorder) echo '<td><input type="checkbox" class="reorder-cb" data-id="' . $x['id'] . '" data-name="' . e($x['name']) . '" data-qty="' . $toOrder . '" data-tax="' . (float)$x['tax_rate'] . '" data-price="' . (float)$x['purchase_price'] . '"></td>';
        echo '<td>' . e($x['name']) . '</td><td class="num">' . (float)$x['q'] . '</td><td class="num">' . (float)$x['min_stock'] . '</td>'
           . '<td class="num"><strong>' . $toOrder . ' ' . e($x['unit']) . '</strong></td>'
           . '<td>' . ($x['last_supplier'] ? e($x['last_supplier']) : '<span class="muted">-</span>') . '</td></tr>';
    }
    if (!$rows) echo '<tr><td colspan="5" class="muted">Nothing below minimum. 🎉</td></tr>';
    echo '</tbody></table></div>';
    if ($canReorder) {
        echo '<button type="button" class="btn mt" onclick="buildReorder()">🛒 Create Purchase for Selected</button>';
        echo '<script>
        function buildReorder() {
          var items = [];
          document.querySelectorAll(".reorder-cb:checked").forEach(function (cb) {
            items.push({id: cb.dataset.id, name: cb.dataset.name, qty: cb.dataset.qty, tax: cb.dataset.tax, price: cb.dataset.price});
          });
          if (!items.length) { alert("Select at least one item."); return; }
          sessionStorage.setItem("reorderItems", JSON.stringify(items));
          location = "purchases.php?action=new&reorder=1";
        }
        </script>';
    }
}

// ---------------- purchase recommendations (demand-driven) ----------------
// Complements the Low Stock tab above (which only flags items already
// below their fixed min_stock line) - this flags items trending toward
// running out based on actual sales velocity (weighted_forecast() over the
// last 6 months), even ones that haven't crossed min_stock yet.
if ($r === 'purchase_reco') {
    $recos = purchase_recommendations(6);
    $canReorder = can('purchases.add') && $recos;
    echo '<p class="muted mb">Suggested purchase quantities based on each item\'s sales trend over the last 6 months (not just a fixed minimum-stock line) - covers items that are about to run low even if they haven\'t crossed their Low Stock threshold yet.</p>';
    if ($canReorder) echo '<p class="muted mb">Select item(s) and press "🛒 Create Purchase for Selected" below - the New Purchase form opens with item/qty pre-filled, you just need to pick the party.</p>';
    echo '<div class="table-wrap"><table><thead><tr>' . ($canReorder ? '<th></th>' : '') . '<th>Item</th><th class="num">In stock</th><th class="num">Forecast (next month)</th><th>Trend</th><th class="num">Suggested Order</th><th class="num">Est. Cost</th></tr></thead><tbody>';
    $trendIcon = ['up' => '📈', 'down' => '📉', 'flat' => '➡️'];
    foreach ($recos as $x) {
        echo '<tr>';
        if ($canReorder) echo '<td><input type="checkbox" class="reorder-cb" data-id="' . $x['item_id'] . '" data-name="' . e($x['name']) . '" data-qty="' . $x['suggest_qty'] . '" data-tax="' . $x['tax_rate'] . '" data-price="' . $x['purchase_price'] . '"></td>';
        echo '<td>' . e($x['name']) . '</td><td class="num">' . $x['stock'] . '</td>'
           . '<td class="num">' . number_format($x['forecast'], 1) . ' ' . e($x['unit']) . '</td>'
           . '<td>' . $trendIcon[$x['trend']] . '</td>'
           . '<td class="num"><strong>' . $x['suggest_qty'] . '</strong></td>'
           . '<td class="num">₹' . money($x['est_cost']) . '</td></tr>';
    }
    if (!$recos) echo '<tr><td colspan="6" class="muted">No items trending toward running out. 🎉</td></tr>';
    echo '</tbody></table></div>';
    if ($canReorder) {
        echo '<button type="button" class="btn mt" onclick="buildReorder()">🛒 Create Purchase for Selected</button>';
        echo '<script>
        function buildReorder() {
          var items = [];
          document.querySelectorAll(".reorder-cb:checked").forEach(function (cb) {
            items.push({id: cb.dataset.id, name: cb.dataset.name, qty: cb.dataset.qty, tax: cb.dataset.tax, price: cb.dataset.price});
          });
          if (!items.length) { alert("Select at least one item."); return; }
          sessionStorage.setItem("reorderItems", JSON.stringify(items));
          location = "purchases.php?action=new&reorder=1";
        }
        </script>';
    }
}

// ---------------- stock that is not moving, and what to ask for it -------
//
// The owner's own words: "this stock has been sitting three months and has
// not gone; I will take whatever price I can get." So this is not a list of
// items - it is a list of MONEY, biggest first, with a price to ask against
// each one and the profit or loss at that price said out loud.
//
// Everything here comes from dead_stock_rows() / clearance_price() in
// purchase_intel.php, the same rules the dashboard card uses. This screen
// works nothing out for itself.
if ($r === 'dead_stock' && can('reports.profit')) {
    $deadDays = (int)get('dead_days') ?: dead_stock_days();
    $rows = dead_stock_rows($deadDays, $stockLoc);
    $tot = dead_stock_totals($rows);

    echo '<form method="get" class="filterbar"><input type="hidden" name="r" value="dead_stock">'
       . '<input type="hidden" name="from" value="' . e($from) . '"><input type="hidden" name="to" value="' . e($to) . '">'
       . '<input type="hidden" name="stock_loc" value="' . $stockLoc . '">'
       . '<div><label>Sitting for at least (days)</label><input type="number" name="dead_days" value="' . $deadDays . '"></div>'
       . '<button class="btn btn-sm" type="submit">Apply</button>'
       . ' <a class="btn btn-sm btn-outline no-print" href="?r=dead_stock&dead_days=90&stock_loc=' . $stockLoc . '">3 months</a>'
       . ' <a class="btn btn-sm btn-outline no-print" href="?r=dead_stock&dead_days=180&stock_loc=' . $stockLoc . '">6 months</a>'
       . ' <a class="btn btn-sm btn-outline no-print" href="?r=dead_stock&dead_days=365&stock_loc=' . $stockLoc . '">1 year</a>'
       . '</form>';

    echo '<div class="grid-stats">'
       . '<div class="stat s-bad"><div class="stat-label">Money stuck on the shelf</div><div class="stat-value">₹' . money($tot['tied_up']) . '</div></div>'
       . '<div class="stat s-good"><div class="stat-label">Comes back if you clear it all</div><div class="stat-value">₹' . money($tot['cash_back']) . '</div></div>'
       . '<div class="stat ' . ($tot['result'] < -0.009 ? 's-bad' : 's-good') . '"><div class="stat-label">'
       . ($tot['result'] < -0.009 ? 'Loss at those prices' : 'Profit at those prices') . '</div>'
       . '<div class="stat-value">₹' . money(abs($tot['result'])) . '</div></div>'
       . '<div class="stat"><div class="stat-label">Items</div><div class="stat-value">' . $tot['items'] . '</div></div>'
       . '</div>';

    if ($rows) {
        echo '<p class="muted" style="margin:0 0 10px">'
           . 'Sitting ' . $deadDays . '+ days, biggest money first. <b>Ask</b> is worked out from how long it has '
           . 'been sitting: under 6 months cost + 5%, 6 to 12 months cost, over a year cost − 15% — and never above '
           . 'the price you already ask. <b>At that price</b> says what you make or lose, per unit and in total, '
           . 'so nothing is hidden. Of these, ' . $tot['never_sold'] . ' ' . ($tot['never_sold'] == 1 ? 'has' : 'have')
           . ' never sold once and ' . $tot['over_year'] . ' ' . ($tot['over_year'] == 1 ? 'has' : 'have')
           . ' been sitting over a year.</p>';
    }

    echo '<div class="table-wrap"><table><thead><tr><th>Item</th><th class="num">In stock</th>'
       . '<th class="num">Sitting</th><th>Last sold</th><th class="num">Cost</th><th class="num">Price now</th>'
       . '<th class="num">Money stuck</th><th class="num">Ask</th><th class="num">At that price</th>'
       . '<th class="num">Cash back</th></tr></thead><tbody>';
    foreach ($rows as $x) {
        $res = $x['result_total'];
        echo '<tr><td><a href="item_view.php?id=' . $x['id'] . '">' . e($x['name']) . '</a>'
           . ($x['sitting_days'] >= 365 ? ' <span class="badge badge-bad">over a year</span>' : '') . '</td>'
           . '<td class="num">' . (float)$x['qty'] . ' ' . e($x['unit']) . '</td>'
           . '<td class="num">' . $x['sitting_days'] . 'd</td>'
           . '<td>' . ($x['never_sold']
                ? '<span class="badge badge-warn">never sold</span>'
                : dmy($x['last_sale'])) . '</td>'
           . '<td class="num">₹' . money($x['cost']) . '</td>'
           . '<td class="num">₹' . money($x['selling']) . '</td>'
           . '<td class="num"><b>₹' . money($x['tied_up']) . '</b></td>'
           . '<td class="num"><b>₹' . money($x['ask']) . '</b>'
           . '<div class="muted" style="font-size:11px">' . ($x['ask_off_cost_pct'] == 0 ? 'at cost'
                : 'cost ' . ($x['ask_off_cost_pct'] > 0 ? '+' : '−') . abs($x['ask_off_cost_pct']) . '%') . '</div></td>'
           . '<td class="num" style="color:var(--' . ($res < -0.009 ? 'danger' : 'success') . ')">'
           . ($res < -0.009 ? '− ₹' : '+ ₹') . money(abs($res))
           . '<div class="muted" style="font-size:11px">₹' . money(abs($x['result_per_unit'])) . '/' . e($x['unit']) . '</div></td>'
           . '<td class="num">₹' . money($x['cash_back']) . '</td></tr>';
    }
    if (!$rows) echo '<tr><td colspan="10" class="muted">Nothing has been sitting that long. 🎉</td></tr>';
    echo '</tbody></table></div>';

    if ($rows) {
        echo '<p class="muted no-print" style="font-size:12.5px">'
           . 'Nothing here changes a price by itself. Open an item to change what you ask for it — and note that '
           . 'entering a fresh purchase of the same item raises its price back to the minimum margin, which is '
           . 'right when you have bought it again.</p>';
    }
}

// ---------------- activity log (who did what, when) ----------------
if ($r === 'activity' && can('users.view')) {
    $logUser = (int)get('log_user');
    $logQ = trim(get('log_q'));
    $where = ['DATE(al.created_at) BETWEEN ? AND ?'];
    $params = [$from, $to];
    if ($logUser) { $where[] = 'al.user_id = ?'; $params[] = $logUser; }
    if ($logQ !== '') { $where[] = '(al.action LIKE ? OR al.details LIKE ?)'; $params[] = "%$logQ%"; $params[] = "%$logQ%"; }
    $logs = all("SELECT al.*, u2.name user_name FROM activity_log al LEFT JOIN users u2 ON u2.id = al.user_id
                 WHERE " . implode(' AND ', $where) . " ORDER BY al.id DESC LIMIT 300", $params);
    $staffAll = all('SELECT id, name FROM users ORDER BY name');
    echo '<form method="get" class="filterbar"><input type="hidden" name="r" value="activity"><input type="hidden" name="from" value="' . e($from) . '"><input type="hidden" name="to" value="' . e($to) . '">';
    echo '<div><label>Staff</label><select name="log_user"><option value="">All</option>';
    foreach ($staffAll as $s) echo '<option value="' . $s['id'] . '" ' . ($logUser == $s['id'] ? 'selected' : '') . '>' . e($s['name']) . '</option>';
    echo '</select></div>';
    echo '<div><label>Search (action/details)</label><input type="text" name="log_q" value="' . e($logQ) . '"></div>';
    echo '<button class="btn btn-sm" type="submit">Filter</button></form>';
    echo '<p class="muted mb">Last 300 records (' . e($from) . ' to ' . e($to) . ').</p>';
    echo '<div class="table-wrap"><table><thead><tr><th>Date/Time</th><th>Staff</th><th>Action</th><th>Details</th><th>IP</th></tr></thead><tbody>';
    foreach ($logs as $l) {
        echo '<tr><td>' . dmyt($l['created_at']) . '</td><td>' . e($l['user_name'] ?: 'System') . '</td>'
           . '<td><code style="font-size:12px">' . e($l['action']) . '</code></td><td>' . e($l['details']) . '</td>'
           . '<td class="muted" style="font-size:12px">' . e($l['ip_address'] ?? '') . '</td></tr>';
    }
    if (!$logs) echo '<tr><td colspan="5" class="muted">Nothing found.</td></tr>';
    echo '</tbody></table></div>';
}

// ---------------- login history (every attempt, success or failure) ----------------
if ($r === 'login_history' && can('users.view')) {
    $lhUser = (int)get('log_user');
    $where = ['DATE(lh.created_at) BETWEEN ? AND ?'];
    $params = [$from, $to];
    if ($lhUser) { $where[] = 'lh.user_id = ?'; $params[] = $lhUser; }
    $logins = all("SELECT lh.*, u2.name user_name FROM login_history lh LEFT JOIN users u2 ON u2.id = lh.user_id
                   WHERE " . implode(' AND ', $where) . " ORDER BY lh.id DESC LIMIT 300", $params);
    $staffAll2 = all('SELECT id, name FROM users ORDER BY name');
    $failCount = count(array_filter($logins, fn($l) => !$l['success']));
    echo '<form method="get" class="filterbar"><input type="hidden" name="r" value="login_history"><input type="hidden" name="from" value="' . e($from) . '"><input type="hidden" name="to" value="' . e($to) . '">';
    echo '<div><label>Staff</label><select name="log_user"><option value="">All</option>';
    foreach ($staffAll2 as $s) echo '<option value="' . $s['id'] . '" ' . ($lhUser == $s['id'] ? 'selected' : '') . '>' . e($s['name']) . '</option>';
    echo '</select></div><button class="btn btn-sm" type="submit">Filter</button></form>';
    echo '<div class="grid-stats"><div class="stat"><div class="stat-label">Attempts shown</div><div class="stat-value">' . count($logins) . '</div></div>'
       . '<div class="stat ' . ($failCount > 0 ? 's-bad' : 's-ok') . '"><div class="stat-label">Failed attempts</div><div class="stat-value">' . $failCount . '</div></div></div>';
    echo '<div class="table-wrap"><table><thead><tr><th>Date/Time</th><th>Username tried</th><th>Staff</th><th>Result</th><th>Reason</th><th>IP</th><th>Device</th></tr></thead><tbody>';
    foreach ($logins as $l) {
        echo '<tr><td>' . dmyt($l['created_at']) . '</td><td>' . e($l['username_attempted']) . '</td><td>' . e($l['user_name'] ?: '-') . '</td>'
           . '<td>' . ($l['success'] ? '<span class="badge badge-ok">success</span>' : '<span class="badge badge-bad">failed</span>') . '</td>'
           . '<td>' . e($l['reason']) . '</td><td class="muted" style="font-size:12px">' . e($l['ip_address']) . '</td>'
           . '<td class="muted" style="font-size:12px">' . e(mb_substr($l['user_agent'], 0, 50)) . '</td></tr>';
    }
    if (!$logins) echo '<tr><td colspan="7" class="muted">Nothing found.</td></tr>';
    echo '</tbody></table></div>';
}

// ---------------- custom report builder ----------------
if ($r === 'custom' && can('reports.builder')) {
    $sources = custom_report_sources();
    $cSource = get('source') ?: 'sales';
    if (!isset($sources[$cSource])) $cSource = 'sales';
    $cColumns = (array)get('columns', array_keys($sources[$cSource]['columns']));
    $cGroupBy = get('group_by');
    $cSortBy = get('sort_by');
    $savedReports = all('SELECT cr.*, u2.name staff_name FROM custom_reports cr JOIN users u2 ON u2.id = cr.created_by ORDER BY cr.name');

    if ($savedReports) {
        echo '<div class="card"><h3>💾 Saved reports</h3>';
        foreach ($savedReports as $sr) {
            $cols = implode('&', array_map(fn($c) => 'columns[]=' . urlencode($c), json_decode($sr['columns_json'], true) ?: []));
            $link = "reports.php?r=custom&source={$sr['source']}&$cols&group_by={$sr['group_by']}&sort_by={$sr['sort_by']}&from=$from&to=$to";
            echo '<span style="display:inline-flex;align-items:center;gap:6px;margin:2px 8px 2px 0">'
               . '<a class="btn btn-sm btn-outline" href="' . e($link) . '">' . e($sr['name']) . '</a>'
               . '<form method="post" action="reports.php" style="display:inline" onsubmit="return confirm(\'Delete this saved report?\')">' . csrf_field()
               . '<input type="hidden" name="do" value="delete_custom_report"><input type="hidden" name="id" value="' . $sr['id'] . '">'
               . '<button class="btn btn-sm btn-outline btn-danger no-print" type="submit" title="Delete">✕</button></form></span>';
        }
        echo '</div>';
    }

    echo '<div class="card"><h3>🧩 Build a report</h3>';
    echo '<form method="get">';
    echo '<input type="hidden" name="r" value="custom"><input type="hidden" name="from" value="' . e($from) . '"><input type="hidden" name="to" value="' . e($to) . '">';
    echo '<div class="form-row cols-3">';
    echo '<div><label>Data source</label><select name="source" onchange="this.form.submit()">';
    foreach ($sources as $sk => $sv) echo '<option value="' . $sk . '" ' . ($cSource === $sk ? 'selected' : '') . '>' . e($sv['label']) . '</option>';
    echo '</select></div>';
    echo '<div><label>Group by</label><select name="group_by"><option value="">No grouping (list every row)</option>';
    foreach ($sources[$cSource]['group_cols'] as $gk => $ge) echo '<option value="' . $gk . '" ' . ($cGroupBy === $gk ? 'selected' : '') . '>' . e(ucfirst($gk)) . '</option>';
    echo '</select></div>';
    echo '<div><label>Sort by (list mode)</label><select name="sort_by"><option value="">Date (default)</option>';
    foreach ($sources[$cSource]['columns'] as $ck => $cv) echo '<option value="' . $ck . '" ' . ($cSortBy === $ck ? 'selected' : '') . '>' . e($cv['label']) . '</option>';
    echo '</select></div>';
    echo '</div>';
    echo '<div class="field"><label>Columns</label><div style="display:flex;flex-wrap:wrap;gap:10px">';
    foreach ($sources[$cSource]['columns'] as $ck => $cv) {
        echo '<label class="check-inline"><input type="checkbox" name="columns[]" value="' . $ck . '" ' . (in_array($ck, $cColumns, true) ? 'checked' : '') . '> ' . e($cv['label']) . '</label>';
    }
    echo '</div></div>';
    echo '<button class="btn btn-sm mt" type="submit">Run Report</button>';
    echo '</form>';
    if (can('reports.builder')) {
        echo '<form method="post" action="reports.php" class="filterbar mt">' . csrf_field();
        echo '<input type="hidden" name="do" value="save_custom_report"><input type="hidden" name="source" value="' . e($cSource) . '">';
        foreach ($cColumns as $cc) echo '<input type="hidden" name="columns[]" value="' . e($cc) . '">';
        echo '<input type="hidden" name="group_by" value="' . e($cGroupBy) . '"><input type="hidden" name="sort_by" value="' . e($cSortBy) . '">';
        echo '<div><label>Save this as</label><input type="text" name="name" placeholder="e.g. Monthly sales by branch" required></div>';
        echo '<button class="btn btn-sm btn-outline" type="submit">💾 Save Report</button></form>';
    }
    echo '</div>';

    [$cRows, $cCols, $cGrouped] = custom_report_run($cSource, $cColumns, $cGroupBy, $cSortBy, $from, $to);
    echo '<div class="table-wrap"><table><thead><tr>';
    foreach ($cCols as $key => $meta) echo '<th' . (($meta['type'] ?? '') === 'num' ? ' class="num"' : '') . '>' . e($meta['label']) . '</th>';
    echo '</tr></thead><tbody>';
    foreach ($cRows as $row) {
        echo '<tr>';
        foreach ($cCols as $key => $meta) {
            $val = $key === 'grp' ? $row['grp_val'] : ($row[$key] ?? '');
            $isNum = ($meta['type'] ?? '') === 'num';
            echo '<td' . ($isNum ? ' class="num"' : '') . '>' . ($isNum ? money((float)$val) : e((string)$val)) . '</td>';
        }
        echo '</tr>';
    }
    if (!$cRows) echo '<tr><td colspan="' . max(1, count($cCols)) . '" class="muted">No data for this selection.</td></tr>';
    echo '</tbody></table></div>';
    if (!$cGrouped) echo '<p class="muted">Showing up to 500 rows, most recent first.</p>';
}

// ---------------- General Ledger (one account, transaction-level) ----------------
// Every report below reads the same double-entry postings (includes/ledger.php),
// so the ledger, Trial Balance, P&L and Balance Sheet cannot disagree.
if ($r === 'general_ledger' && can('reports.accounting')) {
    $glAcc = coa_get($glAccount);
    if (!$glAcc) {
        echo '<p class="muted">No Chart of Accounts yet - add one from <a href="accounts.php">Chart of Accounts</a> first.</p>';
    } else {
        $openTo = date('Y-m-d', strtotime($from . ' -1 day'));
        $opening = coa_balance_asof($glAcc, $openTo);
        $glRows = ledger_gl_rows($glAcc['code'], $from, $to);
        echo '<div class="card"><h2>' . e($glAcc['code']) . ' - ' . e($glAcc['name']) . ' <span class="muted" style="font-size:13px;font-weight:normal">(' . ucfirst($glAcc['type']) . ')</span></h2>';
        if (in_array($glAcc['code'], ['1200', '2000'], true))
            echo '<p class="muted">Every party\'s entries. Each party is netted on its own: those who owe you make Receivable, those you owe make Payable - see each party\'s ledger for one party.</p>';
        echo '<div class="table-wrap"><table><thead><tr><th>Date</th><th>Description</th><th class="num">Debit</th><th class="num">Credit</th><th class="num">Balance</th></tr></thead><tbody>';
        $bal = in_array($glAcc['code'], ['1200', '2000'], true) ? (float)val("SELECT COALESCE(SUM(dr - cr), 0) FROM " . ledger_sql() . " x WHERE (acct = 'P' OR acct = ?) AND d <= ?", [$glAcc['code'], $openTo]) : $opening;
        // the balance is worked out oldest-first, then shown newest-first:
        // closing on top, today's lines next, the opening at the bottom
        $openBal = $bal; $totDr = 0; $totCr = 0;
        foreach ($glRows as &$row) { $bal += $row['debit'] - $row['credit']; $row['bal'] = $bal; $totDr += $row['debit']; $totCr += $row['credit']; }
        unset($row);
        $drcr = fn($v) => '₹' . money(abs($v)) . ' ' . ($v < 0 ? 'Cr' : 'Dr');
        echo '<tr style="font-weight:600;border-bottom:2px solid var(--text)"><td colspan="2">Closing balance (' . dmy($to) . ') · period total</td><td class="num">₹' . money($totDr) . '</td><td class="num">₹' . money($totCr) . '</td>'
           . '<td class="num">' . $drcr($bal) . '</td></tr>';
        foreach (array_reverse($glRows) as $row) {
            echo '<tr><td>' . dmy($row['date']) . '</td><td>' . ($row['link'] ? '<a href="' . e($row['link']) . '">' . e($row['desc']) . '</a>' : e($row['desc'])) . '</td>'
               . '<td class="num">' . ($row['debit'] ? '₹' . money($row['debit']) : '') . '</td>'
               . '<td class="num">' . ($row['credit'] ? '₹' . money($row['credit']) : '') . '</td>'
               . '<td class="num">' . $drcr($row['bal']) . '</td></tr>';
        }
        if (!$glRows) echo '<tr><td colspan="5" class="muted">No transactions in this period.</td></tr>';
        echo '<tr style="font-weight:600;background:var(--card-alt,rgba(0,0,0,.03))"><td colspan="4">Opening Balance (' . dmy($from) . ')</td><td class="num">' . $drcr($openBal) . '</td></tr>';
        echo '</tbody></table></div></div>';
    }
}

// ---------------- Trial Balance (every account, as of "To" date) ----------------
if ($r === 'trial_balance' && can('reports.accounting')) {
    $ids = array_column(all('SELECT id, code FROM chart_of_accounts'), 'id', 'code');
    $totDr = 0; $totCr = 0;
    echo '<div class="card"><h2>Trial Balance (as of ' . dmy($to) . ')</h2>';
    echo '<div class="table-wrap"><table><thead><tr><th>Code</th><th>Account</th><th>Type</th><th class="num">Debit</th><th class="num">Credit</th></tr></thead><tbody>';
    foreach (ledger_trial_balance($to) as $a) {
        $totDr += $a['dr']; $totCr += $a['cr'];
        $name = isset($ids[$a['code']]) ? '<a href="reports.php?r=general_ledger&gl_account=' . $ids[$a['code']] . '&from=' . e($from) . '&to=' . e($to) . '">' . e($a['name']) . '</a>' : e($a['name']);
        echo '<tr><td>' . e($a['code']) . '</td><td>' . $name . '</td><td>' . ucfirst($a['type']) . '</td>'
           . '<td class="num">' . ($a['dr'] ? '₹' . money($a['dr']) : '') . '</td><td class="num">' . ($a['cr'] ? '₹' . money($a['cr']) : '') . '</td></tr>';
    }
    echo '<tr style="font-weight:600;border-top:2px solid var(--text)"><td colspan="3">Total</td><td class="num">₹' . money($totDr) . '</td><td class="num">₹' . money($totCr) . '</td></tr>';
    echo '</tbody></table></div>';
    if (abs($totDr - $totCr) > 0.01) {
        echo '<p class="flash flash-error mt">Debit and credit differ by ₹' . money(abs($totDr - $totCr)) . '. Every entry the software makes posts both sides, so this can only come from a manual journal entry whose debit ≠ credit - <a href="accounting_check.php">🩺 Accounting check</a> names it.</p>';
    } else {
        echo '<p class="muted mt">✅ Debit = Credit. Every sale, purchase, return, payment, expense, transfer, adjustment and opening balance is posted on both sides.</p>';
    }
    echo '</div>';
}

// ---------------- Balance Sheet (Assets = Liabilities + Equity, as of "To" date) ----------------
if ($r === 'balance_sheet' && can('reports.accounting')) {
    $tb = ledger_trial_balance($to);
    $profit = ledger_net_profit('0001-01-01', $to);
    $sec = ['asset' => [], 'liability' => [], 'equity' => []];
    foreach ($tb as $a) if (isset($sec[$a['type']])) $sec[$a['type']][] = $a + ['v' => $a['type'] === 'asset' ? $a['dr'] - $a['cr'] : $a['cr'] - $a['dr']];
    $sec['equity'][] = ['code' => 'P&L', 'name' => 'Profit & Loss to date (all years)', 'v' => $profit];
    $tot = array_map(fn($rows) => round(array_sum(array_column($rows, 'v')), 2), $sec);

    echo '<div class="card"><h2>Balance Sheet (as of ' . dmy($to) . ')</h2>';
    echo '<div class="table-wrap"><table><thead><tr><th>Account</th><th class="num">Amount</th></tr></thead><tbody>';
    foreach (['asset' => 'Assets', 'liability' => 'Liabilities', 'equity' => 'Capital &amp; equity'] as $k => $label) {
        echo '<tr style="font-weight:600"><td colspan="2">' . $label . '</td></tr>';
        foreach ($sec[$k] as $a) echo '<tr><td style="padding-left:20px">' . e($a['name']) . '</td><td class="num">₹' . money($a['v']) . '</td></tr>';
        echo '<tr style="font-weight:600;border-top:1px solid var(--border,#ddd)"><td>Total ' . strtolower(strip_tags($label)) . '</td><td class="num">₹' . money($tot[$k]) . '</td></tr>';
        if ($k === 'liability') echo '<tr style="font-weight:700;background:var(--bg,#f6f8fb)"><td>Net Worth <span class="muted" style="font-weight:normal">(assets − liabilities)</span></td><td class="num">₹' . money($tot['asset'] - $tot['liability']) . '</td></tr>';
    }
    echo '<tr style="font-weight:700;border-top:2px solid var(--text)"><td>Total Liabilities + Equity</td><td class="num">₹' . money($tot['liability'] + $tot['equity']) . '</td></tr>';
    echo '</tbody></table></div>';
    $gap = round($tot['asset'] - $tot['liability'] - $tot['equity'], 2);
    echo abs($gap) > 0.01
        ? '<p class="flash flash-error mt">Assets and Liabilities + Equity differ by ₹' . money($gap) . ' - only an unbalanced manual journal can do this; <a href="accounting_check.php">🩺 Accounting check</a> names it.</p>'
        : '<p class="muted mt">✅ Assets = Liabilities + Equity.</p>';
    $st = ledger_stock_check();
    if (abs($st['diff']) > 0.5 && $to >= today())
        echo '<p class="muted">📦 Stock in the books ₹' . money($st['book']) . ' (opening + purchases − cost of sales ± corrections). The shelf today at today\'s purchase prices is worth ₹' . money($st['shelf']) . ' - ₹' . money($st['diff']) . ' apart, because prices changed after buying, freight / discount sit in the bill cost, or old stock moved without a record. <a href="accounting_check.php#stock">Details</a>.</p>';
    echo '</div>';
}

// ---------------- Profit & Loss, double entry (period) ----------------
if ($r === 'profit_loss' && can('reports.accounting')) {
    // Three figures, each counted once: what the business made, what went home,
    // and what is left after both - the one the owner reads first.
    $pl = ledger_pl($from, $to);
    echo ledger_three_cards($pl);
    $names = ledger_accounts();
    $line = fn($label, $v, $minus = false, $pad = false) => '<tr><td' . ($pad ? ' style="padding-left:20px"' : '') . '>' . $label . '</td><td class="num"' . ($minus ? ' style="color:var(--bad)"' : '') . '>' . ($minus ? '−' : '') . '₹' . money($v) . '</td></tr>';
    $bold = fn($label, $v, $top = '1px solid var(--border,#ddd)') => '<tr style="font-weight:600;border-top:' . $top . '"><td>' . $label . '</td><td class="num"' . ($v < -0.004 ? ' style="color:var(--bad)"' : '') . '>' . ($v < -0.004 ? '−₹' . money(-$v) : '₹' . money($v)) . '</td></tr>';
    echo '<div class="card"><h2>Profit &amp; Loss (' . dmy($from) . ' &rarr; ' . dmy($to) . ')</h2>';
    echo '<div class="table-wrap"><table><tbody>';
    echo $line('Sales (without GST)', $pl['sales']);
    if ($pl['returns']) echo $line('Less: Sales returns (without GST)', $pl['returns'], true);
    echo $bold('Net sales', $pl['net_sales']);
    echo $line('Less: Cost of goods sold <span class="muted">(cost of what was sold, less the cost of goods returned)</span>', $pl['cogs'], true);
    echo $bold('Gross Profit', $pl['gross']);
    foreach ($pl['other_income'] as $code => $v) echo $line('Add: ' . e($names[$code][0] ?? $code), $v, false, true);
    foreach ($pl['expenses'] as $cat => $v) echo $line('Less: ' . e($cat), $v, true, true);
    echo $bold('Total business expenses', $pl['expense_total']);
    echo $bold('🏪 BUSINESS NET PROFIT' . ($pl['net'] < -0.004 ? ' <span style="color:var(--bad)">(LOSS)</span>' : ''), $pl['net'], '2px solid var(--text)');
    echo '<tr><td colspan="2" style="padding-top:14px;font-weight:600">🏠 Household / personal (ઘરખર્ચ)</td></tr>';
    foreach ($pl['household'] as $cat => $v) echo $line('Less: ' . e($cat), $v, true, true);
    if (!$pl['household']) echo '<tr><td style="padding-left:20px" class="muted">None in this period</td><td class="num">₹0.00</td></tr>';
    echo $bold('Total household / personal', $pl['drawings']);
    echo $bold('✅ ' . e(strtoupper(ledger_final_label())) . ($pl['final'] < -0.004 ? ' <span style="color:var(--bad)">(LOSS)</span>' : ''), $pl['final'], '3px double var(--text)');
    echo '</tbody></table></div>';
    echo '<p class="muted mt">Each cost is taken off once. Purchases go into stock and become a cost only when the goods are sold (cost of goods sold). '
       . 'GST collected (₹' . money($pl['gst']) . ' net in this period) belongs to the government and is not income. '
       . 'A loan EMI\'s interest is an expense; its principal pays the loan back and is not. A staff advance becomes salary when it is recovered from pay. '
       . 'Household spending is not a business expense, so it is taken off only in the last line.</p>';
    echo '</div>';
}

if ($r === 'photo_log' && can('users.view')) {
    // 📸 Photo Upload Log: the photo-upload boy's work diary. Every item
    // photo upload is logged (activity_log action=item_photo, details
    // "itemId|itemName"); this shows per-staff daily counts, each upload
    // with the minutes it took (gap from the SAME person's previous upload
    // that day - gaps over 60 min count as a break, not photo time), and
    // the average minutes-per-photo.
    $prRows = all("SELECT a.created_at, a.details, a.user_id, u2.name staff FROM activity_log a
                   LEFT JOIN users u2 ON u2.id = a.user_id
                   WHERE a.action = 'item_photo' AND DATE(a.created_at) BETWEEN ? AND ?
                   ORDER BY a.user_id, a.created_at", [$from, $to]);
    $prIds = [];
    foreach ($prRows as $x) $prIds[] = (int)explode('|', $x['details'], 2)[0];
    $prPhotos = [];
    if ($prIds) {
        foreach (all('SELECT id, photo FROM items WHERE id IN (' . implode(',', array_unique(array_map('intval', $prIds))) . ')') as $it) $prPhotos[(int)$it['id']] = $it['photo'];
    }
    $byUser = []; $dailyC = []; $uNames = [];
    foreach ($prRows as $x) {
        $uid = (int)$x['user_id'];
        $uNames[$uid] = $x['staff'] ?: ('User #' . $uid);
        $d = date('Y-m-d', strtotime($x['created_at']));
        $dailyC[$d][$uid] = ($dailyC[$d][$uid] ?? 0) + 1;
        $prev = $byUser[$uid]['last'] ?? null;
        $gap = ($prev && date('Y-m-d', strtotime($prev)) === $d) ? round((strtotime($x['created_at']) - strtotime($prev)) / 60, 1) : null;
        [$iid, $iname] = array_pad(explode('|', $x['details'], 2), 2, '');
        $byUser[$uid]['rows'][] = ['t' => $x['created_at'], 'iid' => (int)$iid, 'name' => $iname, 'gap' => $gap];
        $byUser[$uid]['last'] = $x['created_at'];
    }

    if (!$prRows) {
        echo '<div class="card"><h3>📸 Photo Upload Log</h3><p class="muted">No photo uploads were recorded in this period. (From now on every product-photo upload is recorded here automatically.)</p></div>';
    } else {
        // ---- per-staff summary ----
        echo '<div class="card"><h3>📸 Photo Upload Log <span class="muted" style="font-size:13px;font-weight:normal">(' . dmy($from) . ' → ' . dmy($to) . ')</span></h3>';
        echo '<div class="table-wrap" style="box-shadow:none"><table class="table-sm"><thead><tr><th>Staff</th><th class="num">Total photos</th><th class="num">days</th><th class="num">Average photos/day</th><th class="num">Average minutes/photo</th></tr></thead><tbody>';
        foreach ($byUser as $uid => $bu) {
            $n = count($bu['rows']);
            $days = [];
            $gaps = [];
            foreach ($bu['rows'] as $rw) {
                $days[date('Y-m-d', strtotime($rw['t']))] = 1;
                if ($rw['gap'] !== null && $rw['gap'] <= 60) $gaps[] = $rw['gap'];
            }
            $avgGap = $gaps ? round(array_sum($gaps) / count($gaps), 1) : null;
            echo '<tr><td>' . e($uNames[$uid]) . '</td><td class="num"><strong>' . $n . '</strong></td><td class="num">' . count($days) . '</td>'
               . '<td class="num">' . round($n / max(1, count($days)), 1) . '</td>'
               . '<td class="num">' . ($avgGap !== null ? '<strong>' . $avgGap . '</strong> min' : '<span class="muted">—</span>') . '</td></tr>';
        }
        echo '</tbody></table></div>';
        echo '<p class="muted" style="font-size:12.5px">⏱ Minutes/photo = the time from that persons previous photo to this one (a gap over 60 minutes counts as a break and is left out of the average).</p></div>';

        // ---- daily counts ----
        krsort($dailyC);
        echo '<div class="card"><h3>📅 Photos per day</h3><div class="table-wrap" style="box-shadow:none"><table class="table-sm"><thead><tr><th>Date</th>';
        foreach ($uNames as $nm) echo '<th class="num">' . e($nm) . '</th>';
        echo '<th class="num">Total</th></tr></thead><tbody>';
        foreach ($dailyC as $d => $per) {
            echo '<tr><td>' . dmy($d) . '</td>';
            $tot = 0;
            foreach ($uNames as $uid => $nm) { $c = $per[$uid] ?? 0; $tot += $c; echo '<td class="num">' . ($c ?: '<span class="muted">-</span>') . '</td>'; }
            echo '<td class="num"><strong>' . $tot . '</strong></td></tr>';
        }
        echo '</tbody></table></div></div>';

        // ---- detail log per staff: name, photo, time, minutes ----
        foreach ($byUser as $uid => $bu) {
            $rows2 = array_reverse($bu['rows']); // newest first
            echo '<div class="card"><h3>🧑 ' . e($uNames[$uid]) . ' — photo by photo</h3>';
            echo '<div class="table-wrap" style="box-shadow:none"><table class="table-sm"><thead><tr><th>Time</th><th>Product</th><th class="num">⏱ How many minutes</th></tr></thead><tbody>';
            $shown = 0;
            foreach ($rows2 as $rw) {
                if (++$shown > 300) { echo '<tr><td colspan="3" class="muted">…(older ' . (count($rows2) - 300) . ' more)</td></tr>'; break; }
                $ph = $prPhotos[$rw['iid']] ?? '';
                echo '<tr><td style="white-space:nowrap">' . dmyt($rw['t']) . '</td>'
                   . '<td>' . ($ph ? '<img src="' . e($ph) . '" style="width:34px;height:34px;object-fit:cover;border-radius:6px;vertical-align:middle;margin-right:6px">' : '')
                   . '<a href="items.php?action=edit&id=' . $rw['iid'] . '">' . e($rw['name']) . '</a></td>'
                   . '<td class="num">' . ($rw['gap'] === null ? '<span class="muted">first (of that day)</span>'
                        : ($rw['gap'] > 60 ? '<span class="muted">' . $rw['gap'] . ' min (after a break)</span>' : '<strong>' . $rw['gap'] . '</strong> min')) . '</td></tr>';
            }
            echo '</tbody></table></div></div>';
        }
    }
}
