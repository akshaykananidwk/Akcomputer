<?php
// Daily expenses (rent, tea, transport, salary...) - feeds cashbook & P/L
require_once __DIR__ . '/includes/init.php';
require_perm('expenses.view');
$u = current_user();

// Staff may change or delete an expense only on the day they saved it - from
// midnight on it is closed (amount, note, category, everything). The admin can
// always correct it.
$canChange = fn($e) => is_full_admin() || ($e && substr((string)$e['created_at'], 0, 10) === today());
$closedMsg = 'This expense was saved on an earlier day — after midnight only the admin can change or delete it.';
// after Save / Delete the same filter opens again, so a bank can be filled in one entry after another
$backTo = function (array $more = []) {
    parse_str((string)post('back'), $b);
    $b = array_filter(array_intersect_key($b, array_flip(['from', 'to', 'staff', 'src'])), 'is_string');
    return 'expenses.php' . ($b ? '?' . http_build_query($b + $more) : '');
};

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'save') {
    $eid = (int)post('id');
    require_perm($eid ? 'expenses.edit' : 'expenses.add');
    // staff cannot move an expense to another day: new ones are today's,
    // an edit keeps the date it was saved with. Only the admin changes dates.
    if (!is_full_admin()) $_POST['exp_date'] = $eid ? (string)val('SELECT exp_date FROM expenses WHERE id = ?', [$eid]) : today();
    if (is_period_locked(post('exp_date', today()))) { flash(period_lock_message(), 'error'); redirect('expenses.php'); }
    $amt = (float)post('amount');
    // the bank dropdown is hidden for cash-type modes but still posts a
    // value - resolve_payment_target() keeps a cash expense from carrying
    // a stray bank id into the bank ledger (same guard as on bills)
    [$pmId, $bankId] = resolve_payment_target(post('mode', 'cash'), (int)post('bank_account_id'));
    if ($amt > 0 && $eid) {
        $old = row('SELECT * FROM expenses WHERE id = ?', [$eid]);
        if (!$old) { flash('Expense not found.', 'error'); redirect('expenses.php'); }
        if (!is_full_admin() && (int)$old['created_by'] !== (int)$u['id']) { flash('You can only edit your own expenses.', 'error'); redirect('expenses.php'); }
        if (!$canChange($old)) { flash($closedMsg, 'error'); redirect('expenses.php'); }
        if (is_period_locked($old['exp_date'])) { flash(period_lock_message(), 'error'); redirect('expenses.php'); }
        q('UPDATE expenses SET exp_date=?, category=?, amount=?, mode=?, bank_account_id=?, payment_method_id=?, notes=? WHERE id=?',
          [post('exp_date', today()), post('category', 'General'), $amt, post('mode', 'cash'), $bankId, $pmId, post('notes'), $eid]);
        log_activity('expense_edit', $old['category'] . ' ' . $old['amount'] . ' -> ' . post('category') . ' ' . $amt);
        flash('Expense updated.');
    } elseif ($amt > 0) {
        $res = expense_save_form($u);
        if ($res['pending']) { flash('₹' . money($amt) . ' expense sent for approval — it goes into the books once an admin approves.', 'info'); redirect('expenses.php'); }
        flash('Expense saved' . (post('exp_date', today()) !== today() ? ' for ' . dmy(post('exp_date')) : '') . '.');
        foreach ($res['over'] as $msg) flash($msg, 'error');
    }
    redirect($backTo($eid ? [] : ['d' => (string)post('exp_date')]));
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'delete') {
    require_perm('expenses.delete');
    $exp = row('SELECT * FROM expenses WHERE id = ?', [(int)post('id')]);
    if ($exp && !is_full_admin() && (int)$exp['created_by'] !== (int)$u['id']) { flash('You can only delete your own expenses.', 'error'); redirect('expenses.php'); }
    if ($exp && !$canChange($exp)) { flash($closedMsg, 'error'); redirect('expenses.php'); }
    if ($exp && is_period_locked($exp['exp_date'])) { flash(period_lock_message(), 'error'); redirect('expenses.php'); }
    q('DELETE FROM expenses WHERE id = ?', [(int)post('id')]);
    flash('Expense deleted.');
    redirect($backTo());
}

$from = get('from', date('Y-m-01'));
$to = get('to', today());
// Privacy: only the full admin sees the whole shop's expenses. Everyone
// else - manager included - is locked to their OWN entries: the list, the
// totals, the staff dropdown, and edit/delete all stay within self.
$seeAllExp = is_full_admin();
// staff-wise view: filter to one staff member's expenses (whose pocket/wallet
// the money left), so the owner's own spend and each staff's spend stay apart
$fStaff = $seeAllExp ? (int)get('staff') : (int)$u['id'];
$staffWhere = $fStaff ? ' AND e.created_by = ' . $fStaff : '';
$pms = active_payment_methods();
$banks = all('SELECT * FROM bank_accounts WHERE is_active = 1' . bank_hide_sql() . " ORDER BY account_type = 'credit_card', is_default DESC, account_name");
$bankName = array_column($banks, 'account_name', 'id');
// where the money left from: 'cash' (no bank) or one bank account's id
$src = get('src') === 'cash' ? 'cash' : (isset($bankName[(int)get('src')]) ? (string)(int)get('src') : '');
$bankId = (int)$src;
if ($src !== '') $staffWhere .= $bankId ? " AND e.bank_account_id = $bankId" : ' AND e.bank_account_id IS NULL';
$bankView = $bankId && $seeAllExp && !$fStaff;   // the owner sees everything that left the bank, to check it against the bank's own list
$back = http_build_query(array_filter(array_intersect_key($_GET, array_flip(['from', 'to', 'staff', 'src'])), 'is_string'));
$rows = $bankView ? bank_out_rows($bankId, $from, $to) : all("SELECT e.*, 'expense' kind, u2.name by_name, l.name loc_name FROM expenses e
             JOIN users u2 ON u2.id = e.created_by JOIN locations l ON l.id = e.location_id
             WHERE e.exp_date BETWEEN ? AND ? $staffWhere ORDER BY e.exp_date DESC, e.id DESC", [$from, $to]);
$staffAll = all('SELECT id, name FROM users WHERE is_active = 1 ORDER BY name');
// the shop's own list, shared with the reports and the note-to-category
// suggester - see expense_category_groups() in helpers.php
$catGroups = expense_category_groups();
$cats = expense_categories();
$edit = (int)get('edit') && can('expenses.edit') ? row('SELECT * FROM expenses WHERE id = ?', [(int)get('edit')]) : null;
if ($edit && !$seeAllExp && (int)$edit['created_by'] !== (int)$u['id']) $edit = null; // never open someone else's expense
if ($edit && !$canChange($edit)) { flash($closedMsg, 'error'); $edit = null; }
// an older entry whose category is no longer on the list stays editable
if ($edit && $edit['category'] && !in_array($edit['category'], $cats, true)) {
    $cats[] = $edit['category'];
    $catGroups['Older notes'] = [$edit['category']];
}
// a bank is picked in the filter: the form is ready for that bank (the way it was last paid from), on the date just used
$new = [];
if ($bankId && !$edit) {
    $bankModes = array_column(array_filter($pms, fn($pm) => $pm['type'] === 'bank' && $pm['code'] !== 'credit'), 'code');
    $lastMode = (string)val('SELECT mode FROM expenses WHERE bank_account_id = ? ORDER BY id DESC LIMIT 1', [$bankId]);
    $new = ['mode' => in_array($lastMode, $bankModes, true) ? $lastMode : (in_array('bank', $bankModes, true) ? 'bank' : ($bankModes[0] ?? '')), 'bank_account_id' => $bankId,
            'exp_date' => preg_match('/^\d{4}-\d\d-\d\d$/', (string)get('d')) ? get('d') : today()];
}
$form = $edit ?: $new;
$page_title = 'Expenses';
include __DIR__ . '/includes/header.php';
ob_start();   // the add form: on top as always, but under the bank's summary when a bank is picked
?>
<?php if (can('expenses.add') || $edit):
    // when editing, show the bank picker right away if the saved mode is a
    // bank-type one (the onchange only fires on user interaction)
    $editModeType = '';
    if ($form) foreach ($pms as $pm) if ($pm['code'] === $form['mode']) $editModeType = $pm['type'];
?>
<div class="card">
  <h2><?= $edit ? '✏️ Edit expense (' . dmy($edit['exp_date']) . ' · ₹' . money($edit['amount']) . ')' : 'Add expense' . ($bankId ? ' from ' . e($bankName[$bankId]) : '') ?></h2>
  <form method="post" class="filterbar">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="save">
    <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
    <input type="hidden" name="back" value="<?= e($back) ?>">
    <?php if (is_full_admin()): ?>
    <div><label>Date</label><input type="date" name="exp_date" value="<?= e($form['exp_date'] ?? today()) ?>"></div>
    <?php else: ?>
    <div><label>Date</label><input type="text" value="<?= e(dmy($edit['exp_date'] ?? today())) ?>" readonly title="Only the admin can change the date" style="background:var(--bg,#f3f4f6)"></div>
    <?php endif; ?>
    <div><label>Category</label><select name="category" id="exp_category">
      <?php if (!$edit): ?><option value="">— from the note —</option><?php endif; ?>
      <?php foreach ($catGroups as $grp => $list): ?>
        <optgroup label="<?= e($grp) ?>">
        <?php foreach ($list as $c): ?><option <?= ($edit['category'] ?? '') === $c ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?>
        </optgroup>
      <?php endforeach; ?>
    </select></div>
    <div><label>Amount ₹</label><input type="number" step="any" name="amount" id="exp_amount" required value="<?= $edit ? 0 + $edit['amount'] : '' ?>"></div>
    <div><label>Mode</label><select name="mode" id="exp_mode" onchange="document.getElementById('exp_bank').style.display=this.selectedOptions[0].dataset.type==='bank'?'':'none'">
      <?php foreach ($pms as $pm): if ($pm['code'] === 'credit') continue; ?><option value="<?= e($pm['code']) ?>" data-type="<?= e($pm['type']) ?>" <?= ($form['mode'] ?? '') === $pm['code'] ? 'selected' : '' ?>><?= e($pm['name']) ?></option><?php endforeach; ?>
    </select></div>
    <div id="exp_bank" style="<?= $editModeType === 'bank' ? '' : 'display:none' ?>"><label>Bank Account</label>
      <select name="bank_account_id"><?php foreach ($banks as $b): ?><option value="<?= $b['id'] ?>" <?= (int)($form['bank_account_id'] ?? 0) === (int)$b['id'] ? 'selected' : '' ?>><?= e($b['account_name']) ?></option><?php endforeach; ?></select></div>
    <div><label>Notes <span class="muted" style="font-weight:normal" id="exp_ai_hint">(category picked automatically as you type)</span></label><input type="text" name="notes" id="exp_notes" value="<?= e($edit['notes'] ?? '') ?>"></div>
    <?php if ($bankId && !$edit): ?><div id="exp_dup" class="flash flash-warn" style="display:none;margin:0"></div><?php endif; ?>
    <button class="btn btn-sm" type="submit"><?= $edit ? 'Update' : 'Save' ?></button>
    <?php if ($edit): ?><a class="btn btn-sm btn-muted" href="expenses.php<?= $back !== '' ? '?' . e($back) : '' ?>">Cancel</a><?php endif; ?>
  </form>
</div>
<script>
(function () {
  var notes = document.getElementById('exp_notes'), cat = document.getElementById('exp_category');
  if (!notes || !cat) return;
  var catTouched = false, t = null;
  cat.addEventListener('change', function () { catTouched = true; });
  notes.addEventListener('input', function () {
    clearTimeout(t);
    var text = notes.value.trim();
    if (!text || catTouched) return;
    t = setTimeout(function () {
      fetch('ajax.php?a=suggest_category&text=' + encodeURIComponent(text)).then(function (r) { return r.json(); }).then(function (d) {
        if (!d.category || catTouched) return;
        for (var i = 0; i < cat.options.length; i++) {
          if (cat.options[i].value === d.category) { cat.selectedIndex = i; break; }
        }
        var h = document.getElementById('exp_ai_hint');
        if (h) h.textContent = (d.by === 'ai' ? '🤖 AI picked: ' : '✓ Picked: ') + d.category + ' — change it if wrong';
      });
    }, 700);
  });
})();
</script>
<?php if ($bankId && !$edit): // the amount being typed is already in the list: say so before it is written twice ?>
<script>
(function () {
  var a = document.getElementById('exp_amount'), box = document.getElementById('exp_dup');
  var have = <?= json_encode(array_map(fn($x) => [round((float)$x['amount'], 2), dmy($x['exp_date']) . ' · ' . $x['category']], $rows), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
  a.addEventListener('input', function () {
    var v = parseFloat(a.value), hit = have.filter(function (x) { return x[0] === v; });
    box.style.display = hit.length ? '' : 'none';
    box.textContent = hit.length ? '⚠️ ₹' + v + ' is already in the list: ' + hit.slice(0, 3).map(function (x) { return x[1]; }).join(', ') + '. Save only if this is another one.' : '';
  });
})();
</script>
<?php endif; ?>
<?php endif; ?>
<?php $addForm = ob_get_clean(); if (!$bankId || $edit) echo $addForm; ?>
<?php if (is_full_admin() && !$bankId): ?><p class="no-print"><a class="btn btn-sm btn-outline" href="expense_fix.php">🤖 Fix wrong categories in old expenses</a></p><?php endif; ?>
<form method="get" class="filterbar">
  <div><label>From</label><input type="date" name="from" value="<?= e($from) ?>"></div>
  <div><label>To</label><input type="date" name="to" value="<?= e($to) ?>"></div>
  <?php if ($banks): ?>
  <div><label>Bank / Cash</label>
    <select name="src" id="exp_src" onchange="this.form.submit()">
      <option value="">All (cash + bank)</option>
      <option value="cash" <?= $src === 'cash' ? 'selected' : '' ?>>💵 Cash only</option>
      <?php foreach ($banks as $b): ?><option value="<?= $b['id'] ?>" <?= $bankId === (int)$b['id'] ? 'selected' : '' ?>><?= $b['account_type'] === 'credit_card' ? '💳' : '🏦' ?> <?= e($b['account_name']) ?></option><?php endforeach; ?>
    </select></div>
  <?php endif; ?>
  <?php if ($seeAllExp): ?>
  <div><label>Staff</label>
    <select name="staff">
      <option value="0">All staff</option>
      <?php foreach ($staffAll as $s): ?><option value="<?= $s['id'] ?>" <?= $fStaff == $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?>
    </select></div>
  <?php endif; ?>
  <button class="btn btn-sm" type="submit">Filter</button>
</form>
<?php if ($bankView):
    $sum = ['expense' => 0, 'payment' => 0, 'transfer' => 0]; foreach ($rows as $x) $sum[$x['kind']] += (float)$x['amount'];
    $last = bank_out_rows($bankId, '2000-01-01', today(), 1)[0] ?? null; ?>
<div class="card" id="bankSum">
  <h2>🏦 <?= e($bankName[$bankId]) ?></h2>
  <p class="muted" style="margin:0">Money out, <?= dmy($from) ?> to <?= dmy($to) ?></p>
  <p style="font-size:28px;font-weight:800;margin:2px 0;color:var(--bad)">₹<?= money(array_sum($sum)) ?></p>
  <p class="muted" style="margin:0 0 10px"><?= count($rows) ?> entries — Expenses ₹<?= money($sum['expense']) ?> · Paid to parties ₹<?= money($sum['payment']) ?> · Transfer / withdrawn ₹<?= money($sum['transfer']) ?></p>
  <?php if ($last): ?><p style="margin:0 0 6px"><b>Last entry here:</b> <?= dmy($last['exp_date']) ?> · ₹<?= money($last['amount']) ?> · <?= e($last['category']) ?><?= trim((string)$last['notes']) !== '' ? ' (' . e($last['notes']) . ')' : '' ?></p><?php endif; ?>
  <p style="margin:0 0 6px"><b>Balance here now:</b> ₹<?= money(bank_account_balance($bankId)) ?></p>
  <p class="muted" style="margin:0"><?= $last ? 'Now look in your bank app: what came after this last entry is still to be written below.' : 'Nothing has gone out of this account yet.' ?>
    Money given to a party goes in <a href="payments.php?action=new&amp;dir=out">Payment Out</a>. <a href="reports.php?r=bank_ledger&amp;bank_id=<?= $bankId ?>">Full ledger</a></p>
</div>
<?php endif; ?>
<?php if ($bankId && !$edit) echo $addForm; ?>
<?php if ($fStaff): $sn = array_values(array_filter($staffAll, fn($s) => $s['id'] == $fStaff))[0]['name'] ?? ''; ?>
<div class="mb"><span class="vyf-chip">Staff: <?= e($sn) ?> — ₹<?= money(array_sum(array_column($rows, 'amount'))) ?> spent</span></div>
<?php endif; ?>
<?php
// shop and home side by side - both counted, neither taken off the other
$bizTot = 0; $homeTot = 0;
foreach ($rows as $rw) { if ($rw['kind'] !== 'expense') continue; if (expense_is_home($rw['category'])) $homeTot += (float)$rw['amount']; else $bizTot += (float)$rw['amount']; }
?>
<div class="list-count"><?= count($rows) ?> entries · Total ₹<?= money(array_sum(array_column($rows, 'amount'))) ?>
  <?php if ($homeTot > 0.009): ?>
    <span class="muted"> — 🏪 Business Rs <?= money($bizTot) ?> · 🏠 Household Rs <?= money($homeTot) ?></span>
  <?php endif; ?>
</div>
<div class="table-wrap">
<!-- rl-scan: on a phone, category and amount on the first line, date ·
     mode · who as a small strip, then the note with small Edit / ✕ -->
<table class="rowlist rl-scan">
  <thead><tr><th>Category</th><th class="num">Amount</th><th>Date</th><th>Mode</th><th>By</th><th>Notes</th><th></th></tr></thead>
  <tbody><?php foreach ($rows as $x): ?>
    <tr>
      <td class="rl-main"><?= e($x['category']) ?></td>
      <td class="num">₹<?= money($x['amount']) ?></td>
      <td><?= dmy($x['exp_date']) ?></td>
      <td><?= e(ucfirst((string)$x['mode'])) ?><?= !$bankId && isset($bankName[$x['bank_account_id']]) ? ' · ' . e($bankName[$x['bank_account_id']]) : '' ?></td>
      <td><?= e($x['by_name']) ?></td>
      <td class="rl-note"><?= e($x['notes']) ?></td>
      <td class="rl-act" style="white-space:nowrap"><?php if ($x['kind'] !== 'expense'): // a payment or a transfer: changed on its own page
        $open = $x['kind'] === 'transfer' ? 'cash_bank.php' : ($x['ref_id'] && $x['ref_type'] === 'purchase' ? 'purchase_view.php?id=' . (int)$x['ref_id'] : ($x['ref_id'] && $x['ref_type'] === 'sale' ? 'sale_view.php?id=' . (int)$x['ref_id'] : ($x['party_id'] ? 'parties.php?action=ledger&id=' . (int)$x['party_id'] : 'payments.php'))); ?>
        <a class="btn btn-sm btn-outline" href="<?= e($open) ?>">Open</a>
      <?php elseif (!$canChange($x)): ?><span class="muted" title="<?= e($closedMsg) ?>">🔒</span><?php else: ?><?php if (can('expenses.edit')): ?>
        <a class="btn btn-sm btn-outline" href="expenses.php?edit=<?= $x['id'] ?><?= $back !== '' ? '&amp;' . e($back) : '' ?>">✏️ Edit</a><?php endif; ?>
        <?php if (can('expenses.delete')): ?>
        <form method="post" style="display:inline" onsubmit="return confirm('Delete?')"><?= csrf_field() ?>
        <input type="hidden" name="do" value="delete"><input type="hidden" name="id" value="<?= $x['id'] ?>"><input type="hidden" name="back" value="<?= e($back) ?>">
        <button class="btn btn-sm btn-danger" type="submit">✕</button></form><?php endif; ?><?php endif; ?></td>
    </tr>
  <?php endforeach; if (!$rows): ?><tr><td colspan="7" class="muted">No expenses in this period.</td></tr><?php endif; ?></tbody>
</table>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
