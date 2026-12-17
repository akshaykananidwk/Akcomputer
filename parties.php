<?php
// Parties (customers / suppliers) with credit days & ledger balance
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/voice.php';   // voice_call_button()
require_once __DIR__ . '/includes/voice_bridge.php';   // voice_bridge_button()
require_once __DIR__ . '/includes/paylink.php';   // linking an advance to a bill
require_perm('parties.view');

$action = get('action', 'list');
$id = (int)get('id');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'save') {
    require_perm($id ? 'parties.edit' : 'parties.add');
    // Every party works on both sides (can be sold to AND purchased from) -
    // no more customer/supplier/service-center type to pick, and a party
    // always stays active (deactivation only ever happens automatically,
    // from Delete, when it still has old transactions to preserve).
    $data = [post('name'), 'both', post('mobile'), post('email'), post('gstin'),
             post('address'), post('city'), post('dob') ?: null, post('anniversary') ?: null,
             (int)post('credit_days'), (float)post('opening_balance'),
             max(0, (float)post('credit_limit')), max(0, (float)post('interest_pct'))];
    if ($id) {
        q('UPDATE parties SET name=?, type=?, mobile=?, email=?, gstin=?, address=?, city=?, dob=?, anniversary=?, credit_days=?, opening_balance=?, credit_limit=?, interest_pct=?, is_active=1 WHERE id=?',
          array_merge($data, [$id]));
        flash('Party updated.');
    } else {
        // Duplicate-party guard: the same mobile number almost always means
        // the party already exists (typed under a slightly different name) -
        // two ledgers for one person splits their balance. Block unless the
        // "create anyway" box is ticked.
        $mob10 = substr(preg_replace('/\D/', '', post('mobile')), -10);
        if (strlen($mob10) === 10 && !post('force_dupe')) {
            $dupe = row("SELECT id, name FROM parties WHERE is_active = 1 AND RIGHT(REPLACE(REPLACE(mobile,' ',''),'-',''),10) = ? LIMIT 1", [$mob10]);
            if ($dupe) {
                flash('⚠️ A party with this mobile number already exists: "' . $dupe['name'] . '". Make the entry in that ledger, or if you really want a new one, in the form "Create a new party despite the same number" Tick them and save again.', 'error');
                redirect('parties.php?action=new');
            }
        }
        q('INSERT INTO parties (name, type, mobile, email, gstin, address, city, dob, anniversary, credit_days, opening_balance, credit_limit, interest_pct, is_active) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,1)', $data);
        flash('Party added.');
    }
    log_activity('party_save', post('name'));
    redirect('parties.php');
}

// One tap: the party's WHOLE ledger as a statement PDF on their WhatsApp
// a due bill with no party (typed name only): one press puts it on a party, with its own payments
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'walkin_to_party' && can('sales.edit') && can('parties.add')) {
    $sv = row('SELECT * FROM sales WHERE id = ? AND party_id IS NULL AND is_cancelled = 0', [(int)post('sid')]);
    if (!$sv) { flash('That bill already has a party.', 'error'); redirect('parties.php?bal=get'); }
    if (is_period_locked($sv['sale_date'])) { flash(period_lock_message(), 'error'); redirect('parties.php?bal=get'); }
    $pid = (strlen(mobile10($sv['customer_mobile'])) === 10 && ($pm = party_by_mobile($sv['customer_mobile']))) ? (int)$pm['id'] : party_for_name($sv['customer_name']);
    if (!$pid) { flash('The bill has no customer name - open it and pick the party.', 'error'); redirect('sales.php?action=edit&id=' . $sv['id']); }
    q('UPDATE sales SET party_id = ? WHERE id = ?', [$pid, $sv['id']]);
    $mv = q("UPDATE payments SET party_id = ? WHERE ref_type = 'sale' AND ref_id = ? AND party_id IS NULL", [$pid, $sv['id']])->rowCount();
    log_activity('walkin_to_party', "{$sv['invoice_no']} -> party #$pid ($mv payment(s) with it)");
    flash($sv['invoice_no'] . ' is now on ' . val('SELECT name FROM parties WHERE id = ?', [$pid]) . '\'s ledger.');
    redirect('parties.php?bal=get');
}

// a bill shown "Due" while the party's money for it already came in, as an advance not tied to any bill:
// one press ties that money to this bill (oldest payment first), the same as Payments → Link
// a bill whose own linked payments already cover more than its "paid" figure says (the figure went
// stale on an old edit): one press sets paid from those payments. The ledger does not change.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'fix_paid' && can('sales.edit')) {
    $pb = paylink_bill('sale', (int)post('sid'));
    if (!$pb || $pb['bill']['is_cancelled']) { flash('Bill not found.', 'error'); redirect('parties.php?bal=get'); }
    $b = $pb['bill']; $new = min(money_r($b['total']), money_r($pb['linked']));
    if ($new <= money_r($b['paid']) + 0.009) { flash('Its payments do not cover more than it already shows.', 'error'); redirect('parties.php?bal=get'); }
    if (is_period_locked($b['sale_date'])) { flash(period_lock_message(), 'error'); redirect('parties.php?bal=get'); }
    q('UPDATE sales SET paid = ?, status = ? WHERE id = ?', [$new, payment_status($b['total'], $new), $b['id']]);
    log_activity('sale_paid_fixed', "{$b['invoice_no']} paid ₹{$b['paid']} -> ₹$new (its linked payments)");
    flash($b['invoice_no'] . ': paid set to ₹' . money($new) . ' from its own payments.');
    redirect('parties.php?bal=get');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'link_advance' && can('payments.add')) {
    $pb = paylink_bill('sale', (int)post('sid'));
    $left = $pb ? money_r($pb['bill']['total'] - $pb['bill']['paid']) : 0; $done = 0.0;
    if ($pb && $left > 0.009 && $pb['free_total'] > 0.009) {
        db()->beginTransaction();
        try {
            foreach ($pb['free'] as $f) {
                $take = min(money_r($f['amount'] - $f['linked']), money_r($left - $done));
                if ($take > 0.009) $done += paylink_link((int)$f['id'], (int)$pb['bill']['id'], $take);
                if ($left - $done <= 0.009) break;
            }
            db()->commit();
            flash('₹' . money($done) . ' of the money already received is now on ' . $pb['bill']['invoice_no'] . '.');
        } catch (PaylinkRefused $e) { db()->rollBack(); flash($e->getMessage(), 'error'); }
    } else flash('No free money of this party to put on that bill - open its ledger.', 'error');
    redirect('parties.php?bal=get');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'statement_wa') {
    require_perm('parties.view');
    require_once __DIR__ . '/includes/pdf.php';
    $spid = (int)post('id');
    $sp = row('SELECT * FROM parties WHERE id = ?', [$spid]);
    if (!$sp || !$sp['mobile']) { flash('Party not found or has no mobile number.', 'error'); redirect('parties.php'); }
    $ent = [];
    foreach (all('SELECT invoice_no ref, sale_date d, total amt FROM sales WHERE party_id = ? AND is_cancelled = 0', [$spid]) as $r)
        $ent[] = ['date' => $r['d'], 'desc' => 'Sale ' . $r['ref'], 'dr' => $r['amt'], 'cr' => 0];
    foreach (all('SELECT id, bill_no ref, purchase_date d, total amt FROM purchases WHERE party_id = ? AND is_cancelled = 0', [$spid]) as $r)
        $ent[] = ['date' => $r['d'], 'desc' => 'Purchase ' . ($r['ref'] ?: '#' . $r['id']), 'dr' => 0, 'cr' => $r['amt']];
    foreach (all('SELECT direction, mode, amount, pay_date, notes FROM payments WHERE party_id = ?', [$spid]) as $r)
        $ent[] = ['date' => $r['pay_date'], 'desc' => ($r['direction'] === 'in' ? 'Payment received' : 'Payment made') . ' (' . $r['mode'] . ')',
                  'dr' => $r['direction'] === 'out' ? $r['amount'] : 0, 'cr' => $r['direction'] === 'in' ? $r['amount'] : 0];
    foreach (all('SELECT return_no, return_date d, total amt FROM sales_returns WHERE party_id = ?', [$spid]) as $r)
        $ent[] = ['date' => $r['d'], 'desc' => 'Sales Return ' . $r['return_no'], 'dr' => 0, 'cr' => $r['amt']];
    foreach (all('SELECT return_no, return_date d, total amt FROM purchase_returns WHERE party_id = ?', [$spid]) as $r)
        $ent[] = ['date' => $r['d'], 'desc' => 'Purchase Return ' . $r['return_no'], 'dr' => $r['amt'], 'cr' => 0];
    usort($ent, fn($a, $b) => strcmp($a['date'], $b['date']));
    $bytes = party_statement_pdf($sp, $ent, (float)$sp['opening_balance']);
    $dir = up_dir('statements');
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $fn = 'statement_' . $spid . '_' . substr(md5(microtime()), 0, 8) . '.pdf';
    file_put_contents($dir . '/' . $fn, $bytes);
    $balNow = (float)$sp['opening_balance'] + array_sum(array_map(fn($e2) => $e2['dr'] - $e2['cr'], $ent));
    $msg = "🙏 *" . setting('app_name', 'AK Computer') . "*\n\n" . $sp['name'] . ", your account statement is in this PDF.\n"
         . ($balNow > 0.009 ? "Amount due: *Rs " . money($balNow) . "*" : ($balNow < -0.009 ? "Your credit: Rs " . money(abs($balNow)) : "Account settled ✔"))
         . "\n\nThank you! 🙏";
    if (send_whatsapp($sp['mobile'], $msg, base_url(up_rel('statements') . '/' . $fn))) {
        log_activity('party_statement_wa', $sp['name']);
        flash('Statement (PDF) sent on WhatsApp to: ' . show_mobile($sp['mobile']));
    } else {
        flash('WhatsApp send failed. ' . whatsapp_last_error(), 'error');
    }
    redirect('parties.php?action=ledger&id=' . $spid);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'delete') {
    require_perm('parties.delete');
    $pid = (int)post('id');
    $bal = party_balance($pid);
    if (abs($bal) > 0.009) {
        flash('This party has ₹' . money(abs($bal)) . ' (' . ($bal > 0 ? 'receivable' : 'payable') . ') outstanding - settle the balance first, then it can be deleted/made inactive (otherwise that amount would stop showing up anywhere).', 'error');
        redirect('parties.php');
    }
    $tx = (int)val('SELECT (SELECT COUNT(*) FROM sales WHERE party_id=?) + (SELECT COUNT(*) FROM purchases WHERE party_id=?) + (SELECT COUNT(*) FROM payments WHERE party_id=?)', [$pid,$pid,$pid]);
    if ($tx > 0) {
        q('UPDATE parties SET is_active = 0 WHERE id = ?', [$pid]);
        flash('This party has transactions, so it was made INACTIVE instead of deleted (ledger preserved).', 'info');
    } else {
        q('DELETE FROM parties WHERE id = ?', [$pid]);
        flash('Party deleted.');
    }
    redirect('parties.php');
}

$terms = all('SELECT * FROM credit_terms ORDER BY days');

if ($action === 'new' || $action === 'edit') {
    require_perm($action === 'new' ? 'parties.add' : 'parties.edit');
    $p = $id ? row('SELECT * FROM parties WHERE id = ?', [$id]) : null;
    $page_title = $p ? 'Edit Party' : 'New Party';
    include __DIR__ . '/includes/header.php';
    ?>
    <div class="card">
      <h2><?= $page_title ?></h2>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="do" value="save">
        <div class="form-row cols-2">
          <div><label>Name *</label><input type="text" name="name" value="<?= e($p['name'] ?? '') ?>" required></div>
          <div><label>Mobile (WhatsApp)</label><input type="tel" name="mobile" value="<?= e($p['mobile'] ?? '') ?>"></div>
        </div>
        <?php if (empty($p['id'])): ?>
        <label class="check-inline"><input type="checkbox" name="force_dupe" value="1"> Create a new party even though one has this mobile number (not normally needed)</label>
        <?php endif; ?>
        <div class="form-row cols-2">
          <div><label>Email</label><input type="email" name="email" value="<?= e($p['email'] ?? '') ?>"></div>
          <div><label>GSTIN</label><input type="text" name="gstin" value="<?= e($p['gstin'] ?? '') ?>"></div>
        </div>
        <div class="form-row cols-2">
          <div><label>Address</label><input type="text" name="address" value="<?= e($p['address'] ?? '') ?>"></div>
          <div><label>City</label><input type="text" name="city" value="<?= e($p['city'] ?? '') ?>"></div>
        </div>
        <div class="form-row cols-2">
          <div><label>Birthday <span class="muted" style="font-weight:normal">(automatic WhatsApp wish every year)</span></label><input type="date" name="dob" value="<?= e($p['dob'] ?? '') ?>"></div>
          <div><label>Anniversary</label><input type="date" name="anniversary" value="<?= e($p['anniversary'] ?? '') ?>"></div>
        </div>
        <div class="form-row cols-2">
          <div><label>Credit term</label>
            <select name="credit_days">
              <?php foreach ($terms as $t): ?>
              <option value="<?= $t['days'] ?>" <?= (int)($p['credit_days'] ?? 0) === (int)$t['days'] ? 'selected' : '' ?>><?= e($t['label']) ?></option>
              <?php endforeach; ?>
            </select></div>
          <div><label>Opening balance (+ receivable / - payable)</label><input type="number" step="any" name="opening_balance" value="<?= e($p['opening_balance'] ?? '0') ?>"></div>
          <div><label>Credit limit (Rs)</label>
            <input type="number" step="any" min="0" name="credit_limit" value="<?= e($p['credit_limit'] ?? '0') ?>">
            <p class="muted mt" style="font-size:.8em">A warning appears while billing if dues go above this. 0 = no limit.</p></div>
          <div><label>Interest if they pay late (% per year)</label>
            <input type="number" step="any" min="0" name="interest_pct" value="<?= e($p['interest_pct'] ?? '0') ?>">
            <p class="muted mt" style="font-size:.8em">Leave 0 to use the default rate from Settings.</p></div>
        </div>
        <button class="btn" type="submit">Save Party</button>
        <a class="btn btn-muted" href="parties.php">Cancel</a>
      </form>
    </div>
    <?php
    include __DIR__ . '/includes/footer.php';
    exit;
}

// ---------- send ledger on WhatsApp ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'wa_ledger') {
    $p = row('SELECT * FROM parties WHERE id = ?', [(int)post('id')]);
    $mobile = post('mobile') ?: ($p['mobile'] ?? '');
    if ($p && $mobile) {
        $lines = post('lines');
        $bal = (float)post('balance');
        $balTxt = ($bal >= 0 ? '₹' . money($bal) . ' receivable' : '₹' . money(-$bal) . ' payable');
        $ok = send_whatsapp($mobile, wa_template('ledger', ['party' => $p['name'], 'lines' => $lines, 'balance' => $balTxt]));
        flash($ok ? 'Ledger sent on WhatsApp.' : ('WhatsApp send failed. ' . whatsapp_last_error()), $ok ? 'success' : 'error');
    } else {
        flash('No mobile number.', 'error');
    }
    redirect('parties.php?action=ledger&id=' . (int)post('id'));
}

// વ્યાજ વસૂલો — raise the interest as a real bill the customer can be shown.
// The amount is worked out here from their own late bills, never taken from
// the form: a page open since the morning must not charge yesterday's figure.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'charge_interest' && can('sales.add')) {
    $pid = (int)post('id');
    $info = interest_due_for_party($pid);
    if ($info['amount'] <= 0.009) {
        flash('There is no interest to charge right now.', 'error');
    } else {
        try {
            $sid = interest_charge_bill($pid, $info['amount'],
                '(' . count($info['bills']) . ' bill, ' . (0 + $info['rate']) . '% per year)');
            flash($sid ? '₹' . money($info['amount']) . ' interest bill created.' : 'The bill was not created.', $sid ? 'success' : 'error');
        } catch (Exception $e) {
            flash('Error: ' . plain_error($e), 'error');
        }
    }
    redirect('parties.php?action=ledger&id=' . $pid);
}

// Payment reminder straight off the party's own ledger - the same message the
// Aging / Collection report sends. The amount is NOT taken from the form: it
// is worked out here from the ledger, so a stale page open since this morning
// can never ask a customer for money they have already paid.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'collection_reminder' && can('payments.view')) {
    $pid = (int)post('id');
    $p = row('SELECT * FROM parties WHERE id = ?', [$pid]);
    $mobile = trim((string)(post('mobile') ?: ($p['mobile'] ?? '')));
    // What it is fair to ASK for, not the sale side alone. A party whose two
    // sides cancel out owes the shop nothing, and must not be messaged for
    // the gross figure on their bills.
    $due = $p ? money_chase_due(party_balance_side($pid, 'in'), party_balance($pid)) : 0.0;
    if (!$p || !$mobile) {
        flash('No mobile number.', 'error');
    } elseif ($due <= 0.009) {
        flash('Nothing is owed by this party — no reminder was sent.', 'error');
    } elseif (collection_reminder_send($mobile, $due, $p['name'])) {
        log_activity('aging_reminder_whatsapp', $p['name'] . ' ' . $mobile . ' ₹' . money($due) . ' (ledger)');
        flash('₹' . money($due) . ' reminder ' . show_mobile($mobile) . ' sent on WhatsApp.');
    } else {
        flash('WhatsApp was not sent. ' . whatsapp_last_error(), 'error');
    }
    redirect('parties.php?action=ledger&id=' . $pid);
}

if ($action === 'ledger' && $id) {
    $p = row('SELECT * FROM parties WHERE id = ?', [$id]);
    if (!$p) { flash('Party not found', 'error'); redirect('parties.php'); }
    // Every ledger row carries a 'link' to its own detail page (where Edit /
    // Delete live) so you can tap any transaction straight from the ledger -
    // like the party screen in Vyapar.
    $entries = [];
    foreach (all('SELECT id, invoice_no ref, sale_date d, total amt, paid FROM sales WHERE party_id = ? AND is_cancelled = 0', [$id]) as $r)
        $entries[] = ['date' => $r['d'], 'desc' => 'Sale ' . $r['ref'], 'dr' => $r['amt'], 'cr' => 0,
                      'link' => 'sale_view.php?id=' . $r['id'], 'sub' => $r['amt'] - $r['paid'] > 0.009 ? 'Balance ₹' . money($r['amt'] - $r['paid']) : 'Paid'];
    foreach (all('SELECT id, bill_no ref, purchase_date d, total amt, paid FROM purchases WHERE party_id = ? AND is_cancelled = 0', [$id]) as $r)
        $entries[] = ['date' => $r['d'], 'desc' => 'Purchase ' . ($r['ref'] ?: '#' . $r['id']), 'dr' => 0, 'cr' => $r['amt'],
                      'link' => 'purchase_view.php?id=' . $r['id'], 'sub' => $r['amt'] - $r['paid'] > 0.009 ? 'Balance ₹' . money($r['amt'] - $r['paid']) : 'Paid'];
    // each payment with how much of it is on bills (🟢🟡🔴🔵), and a tap opens its link screen
    foreach (all('SELECT p.*, ' . paylink_linked_sql('p') . ' linked, ' . paylink_status_sql('p') . ' st FROM payments p WHERE p.party_id = ?', [$id]) as $r)
        $entries[] = ['date' => $r['pay_date'], 'desc' => ($r['direction'] === 'in' ? 'Received' : 'Paid') . ' (' . $r['mode'] . ') ' . $r['notes'],
                      'dr' => $r['direction'] === 'out' ? $r['amount'] : 0, 'cr' => $r['direction'] === 'in' ? $r['amount'] : 0,
                      'link' => 'payments.php?action=' . ($r['st'] === 'na' ? 'view' : 'link') . '&id=' . $r['id'], 'sub' => 'Receipt P-' . str_pad($r['id'], 5, '0', STR_PAD_LEFT),
                      'chip' => paylink_chip($r['st'], $r['amount'] - $r['linked'])];
    foreach (all('SELECT id, return_no, return_date d, total amt FROM sales_returns WHERE party_id = ?', [$id]) as $r)
        $entries[] = ['date' => $r['d'], 'desc' => 'Sales Return ' . $r['return_no'], 'dr' => 0, 'cr' => $r['amt'],
                      'link' => 'sales_return.php', 'sub' => ''];
    foreach (all('SELECT id, return_no, return_date d, total amt FROM purchase_returns WHERE party_id = ?', [$id]) as $r)
        $entries[] = ['date' => $r['d'], 'desc' => 'Purchase Return ' . $r['return_no'], 'dr' => $r['amt'], 'cr' => 0,
                      'link' => 'purchase_return.php', 'sub' => ''];
    usort($entries, fn($a, $b) => strcmp($a['date'], $b['date']));

    // ---- visit timeline: everything else linked to this customer, across
    // service/CRM modules, computed on the fly (no separate table to keep
    // in sync - same "aggregate the real tables" approach as the ledger above) ----
    $timeline = [];
    if (can('repairs.view')) foreach (all('SELECT job_no, device_type, brand_model, status, received_date FROM repairs WHERE party_id = ?', [$id]) as $r)
        $timeline[] = ['date' => $r['received_date'], 'icon' => '🔧', 'desc' => 'Repair job ' . $r['job_no'] . ' - ' . trim($r['device_type'] . ' ' . $r['brand_model']), 'status' => $r['status'], 'link' => null];
    if (can('tasks.view')) foreach (all('SELECT task_no, description, status, scheduled_date FROM tasks WHERE party_id = ?', [$id]) as $t)
        $timeline[] = ['date' => $t['scheduled_date'], 'icon' => '🛠️', 'desc' => 'Field task ' . $t['task_no'] . ' - ' . mb_substr($t['description'], 0, 60), 'status' => $t['status'], 'link' => null];
    if (can('warranty.view')) foreach (all('SELECT claim_no, issue, status, received_date FROM warranty_claims WHERE party_id = ?', [$id]) as $w)
        $timeline[] = ['date' => $w['received_date'], 'icon' => '🛡️', 'desc' => 'Warranty claim ' . $w['claim_no'] . ' - ' . mb_substr($w['issue'], 0, 60), 'status' => $w['status'], 'link' => null];
    if (can('tickets.view')) foreach (all('SELECT id, ticket_no, subject, status, created_at FROM tickets WHERE party_id = ?', [$id]) as $tk)
        $timeline[] = ['date' => $tk['created_at'], 'icon' => '🎫', 'desc' => 'Ticket ' . $tk['ticket_no'] . ' - ' . $tk['subject'], 'status' => $tk['status'], 'link' => 'tickets.php?action=view&id=' . $tk['id']];
    if (can('leads.view')) foreach (all('SELECT id, lead_no, interest, status, created_at FROM leads WHERE party_id = ?', [$id]) as $ld)
        $timeline[] = ['date' => $ld['created_at'], 'icon' => '🎯', 'desc' => 'Lead ' . $ld['lead_no'] . ' - ' . ($ld['interest'] ?: 'converted'), 'status' => $ld['status'], 'link' => 'leads.php?action=view&id=' . $ld['id']];
    if (can('followups.view')) foreach (all('SELECT title, status, due_date FROM follow_ups WHERE party_id = ?', [$id]) as $fu)
        $timeline[] = ['date' => $fu['due_date'], 'icon' => '⏰', 'desc' => 'Follow-up - ' . $fu['title'], 'status' => $fu['status'], 'link' => 'follow_ups.php'];
    usort($timeline, fn($a, $b) => strcmp($b['date'], $a['date']));

    $bal = (float)$p['opening_balance'];
    $openingBal = $bal;
    $page_title = 'Ledger: ' . $p['name'];
    include __DIR__ . '/includes/header.php';
    ?>
    <div class="card">
      <h2 style="margin:0 0 10px"><?= e($p['name']) ?></h2>
      <?php // money in, money out and a new bill first - the things done on this screen every day,
            // so a party with a long ledger never needs a scroll to the bottom for them ?>
      <div class="led-main no-print">
        <?php if (can('payments.add')): ?>
        <a class="btn btn-success" href="payments.php?action=new&dir=in&party=<?= $p['id'] ?>">⬇ Receive Payment</a>
        <a class="btn btn-danger" href="payments.php?action=new&dir=out&party=<?= $p['id'] ?>">⬆ Pay</a>
        <?php endif; ?>
        <?php if (can('sales.add')): ?><a class="btn btn-outline" href="sales.php?action=new&party=<?= $p['id'] ?>">🧾 New Sale</a><?php endif; ?>
        <?php if (can('purchases.add')): ?><a class="btn btn-outline" href="purchases.php?action=new&party=<?= $p['id'] ?>">📦 New Purchase</a><?php endif; ?>
      </div>
      <div class="led-more no-print">
          <?php
          // Reminder is offered only when there is really something to ask
          // for - a party who owes nothing must never get one by accident
          // What it is fair to ask them for, not the sale side alone: a party
          // whose two sides cancel out was being offered a "Reminder ₹16,504"
          // button on the very screen that said the shop is holding ₹16,504
          // of theirs. money_chase_due() is the one rule for that.
          $remDue = can('payments.view')
              ? money_chase_due(party_balance_side($p['id'], 'in'), party_balance($p['id'])) : 0.0;
          if ($p['mobile'] && $remDue > 0.009): ?>
          <form method="post" style="display:inline" onsubmit="return confirm('₹<?= money($remDue) ?> payment reminder <?= e(show_mobile($p['mobile'])) ?> Send it to')">
            <?= csrf_field() ?><input type="hidden" name="do" value="collection_reminder"><input type="hidden" name="id" value="<?= $p['id'] ?>">
            <button class="btn btn-sm btn-wa" type="submit">🔔 Reminder ₹<?= money($remDue) ?></button>
          </form>
          <?php endif; ?>
          <?php /* Ringing them is the other half of chasing money, and this is
                    the screen the owner is on when they decide to chase. The
                    button leads to the one confirm screen that applies the
                    rules and plays the recording - nothing is dialled here. */ ?>
          <?= voice_call_button($p['id'], 'parties.php?action=ledger&id=' . $p['id']) ?>
          <?= voice_bridge_button($p['id'], 'parties.php?action=ledger&id=' . $p['id']) ?>
          <?php if ($p['mobile']): ?>
          <form method="post" style="display:inline" onsubmit="return confirm('Full statement (PDF) <?= e(show_mobile($p['mobile'])) ?> Send on WhatsApp to')">
            <?= csrf_field() ?><input type="hidden" name="do" value="statement_wa"><input type="hidden" name="id" value="<?= $p['id'] ?>">
            <button class="btn btn-sm btn-wa" type="submit">📲 Statement</button>
          </form>
          <?php endif; ?>
          <details class="led-menu"><summary class="btn btn-sm btn-outline">⋯ More</summary>
            <div>
              <a class="btn btn-sm btn-outline" href="customer.php?id=<?= $p['id'] ?>">👤 Customer 360</a>
              <?php if (can('parties.edit')): ?><a class="btn btn-sm btn-outline" href="parties.php?action=edit&id=<?= $p['id'] ?>">✏️ Edit</a><?php endif; ?>
              <?php if (is_full_admin() && can('parties.edit')): ?><a class="btn btn-sm btn-outline" href="party_merge.php?keep=<?= (int)$p['id'] ?>">🔀 Merge a duplicate into this</a><?php endif; ?>
              <?php if (can('parties.delete')): ?><form method="post" style="display:inline" onsubmit="return confirm('Delete this party? If it has transactions, it will just be made inactive.')"><?= csrf_field() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="id" value="<?= $p['id'] ?>"><button class="btn btn-sm btn-danger" type="submit">✕ Delete</button></form><?php endif; ?>
            </div>
          </details>
      </div>
      <p class="muted">Credit: <?= (int)$p['credit_days'] ?> days · <?= e(show_mobile($p['mobile'])) ?> <?= $p['gstin'] ? '| GSTIN: ' . e($p['gstin']) : '' ?><?= setting('loyalty_enabled') === '1' ? ' | ⭐ ' . (int)$p['loyalty_points'] . ' points' : '' ?></p>
      <?php
      // three things about this party that are easy to forget and expensive
      // to forget: money of theirs we are holding, how far past their limit
      // they are, and what their late bills have been quietly earning
      $advHeld = party_advance($id);
      $clim = credit_limit_state($id);
      $intr = can('sales.view') ? interest_due_for_party($id) : ['amount' => 0.0, 'rate' => 0, 'bills' => []];
      ?>
      <?php if ($advHeld > 0.009): ?>
        <p class="flash flash-info" style="margin:6px 0">💰 <strong>₹<?= money($advHeld) ?></strong> of this party's money is held with us (advance) — it goes against their next bill.</p>
      <?php endif; ?>
      <?php if ($clim && $clim['set']): ?>
        <p class="<?= $clim['over'] ? 'flash flash-error' : 'muted' ?>" style="margin:6px 0">
          Credit limit Rs <?= money($clim['limit']) ?> · currently due Rs <?= money($clim['owed']) ?>
          <?= $clim['over'] ? ' — ₹' . money($clim['excess']) . ' has been exceeded.' : '' ?></p>
      <?php endif; ?>
      <?php if ($intr['amount'] > 0.009): ?>
        <div class="flash flash-info no-print" style="margin:6px 0">
          ⏳ Interest on late payment so far <strong>₹<?= money($intr['amount']) ?></strong>
          (<?= count($intr['bills']) ?> on the bill, <?= 0 + $intr['rate'] ?>% per year)
          <?php if (can('sales.add')): ?>
          <form method="post" style="display:inline" onsubmit="return confirm('₹<?= money($intr['amount']) ?> Create the interest bill?')">
            <?= csrf_field() ?><input type="hidden" name="do" value="charge_interest"><input type="hidden" name="id" value="<?= $id ?>">
            <button class="btn btn-sm btn-outline" type="submit">Create the interest bill</button>
          </form>
          <?php endif; ?>
        </div>
      <?php endif; ?>
      <?php if (can('sites.view')): $siteCount = (int)val('SELECT COUNT(*) FROM sites WHERE party_id = ?', [$id]); ?>
      <p class="mt no-print"><a class="btn btn-sm btn-outline" href="sites.php?party_id=<?= $id ?>">🌐 Sites (<?= $siteCount ?>)</a></p>
      <?php endif; ?>
      <?php
      // closing balance shown up-front (computed once here from the same
      // running total the list below builds, so the two never disagree)
      $closingBal = $bal;
      foreach ($entries as $en) $closingBal += $en['dr'] - $en['cr'];
      ?>
      <div class="mt" style="font-size:28px;font-weight:800;color:<?= $closingBal >= 0 ? 'var(--ok)' : 'var(--bad)' ?>">
        ₹<?= money(abs($closingBal)) ?>
        <span class="muted" style="font-size:13px;font-weight:400"><?= $closingBal >= 0 ? '(to receive)' : '(to pay)' ?></span>
      </div>
    </div>
    <?php
    // A LEDGER is a record of money moving. A line worth nothing moved no
    // money, and a hundred-per-cent discounted bill makes exactly such a
    // line - correct, and completely uninteresting. Fifty of them in a row
    // buried the entries that mattered.
    //
    // They are hidden, not deleted: the bill is still a real document and is
    // still in the Purchases and Sales lists, and one click brings them back
    // here. The running balance is untouched either way, because adding
    // nothing to it changes nothing.
    $zeroN = 0;
    foreach ($entries as $en) if (abs((float)$en['dr']) < 0.005 && abs((float)$en['cr']) < 0.005) $zeroN++;
    $showZero = get('z') === '1';
    ?>
    <?php $plFreeP = row("SELECT COUNT(*) n, COALESCE(SUM(p.amount - " . paylink_linked_sql('p') . "),0) amt, SUM(" . paylink_status_sql('p') . " = 'advance') adv
                         FROM payments p WHERE p.party_id = ? AND " . paylink_status_sql('p') . " IN ('unlinked','partial','advance')", [$id]);
    if ((int)$plFreeP['n']): ?>
    <div class="card" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
      <div style="flex:1">🔗 <b><?= (int)$plFreeP['n'] ?></b> payment<?= $plFreeP['n'] > 1 ? 's' : '' ?> of this party have <b>₹<?= money($plFreeP['amt']) ?></b> not on any bill<?= $plFreeP['adv'] ? ' (' . (int)$plFreeP['adv'] . ' kept as advance 🔵)' : '' ?>.
        <div class="muted" style="font-size:13px">The balance above already counts them; linking only says which bill they paid.</div></div>
      <a class="btn btn-sm" href="payments.php?ls=free&party=<?= $id ?>#recent">See them</a>
    </div>
    <?php endif; ?>
    <div class="card list-card">
      <?php // newest on top, the opening balance at the (oldest) bottom
      foreach (array_reverse($entries) as $en): $bal += $en['dr'] - $en['cr'];
            $isZero = abs((float)$en['dr']) < 0.005 && abs((float)$en['cr']) < 0.005;
            if ($isZero && !$showZero) continue; ?>
      <a class="list-row" href="<?= e($en['link']) ?>">
        <div class="list-row-main"><strong><?= e($en['desc']) ?></strong><div class="muted list-row-sub"><?= dmy($en['date']) ?><?= $en['sub'] ? ' · ' . e($en['sub']) : '' ?> <?= $en['chip'] ?? '' ?></div></div>
        <div class="list-row-val">
          <?php if ($en['dr'] > 0): ?><span class="bal-get">+₹<?= money($en['dr']) ?></span>
          <?php else: ?><span class="bal-give">-₹<?= money($en['cr']) ?></span><?php endif; ?>
          <span class="muted" style="font-size:15px;margin-left:6px">›</span>
        </div>
      </a>
      <?php endforeach; ?>
      <?php if ($zeroN): ?>
      <div class="list-row" style="cursor:default">
        <div class="list-row-main">
          <span class="muted" style="font-size:12.5px">
            <?= $showZero ? 'Showing ' . $zeroN . ' zero-value entry(s) — fully discounted or free, no money moved.'
                          : $zeroN . ' zero-value entry(s) hidden — fully discounted or free, no money moved.' ?>
          </span>
        </div>
        <div class="list-row-val">
          <a class="btn btn-sm btn-outline" href="parties.php?action=ledger&id=<?= $id ?><?= $showZero ? '' : '&z=1' ?>">
            <?= $showZero ? 'Hide them' : 'Show them' ?></a>
        </div>
      </div>
      <?php endif; ?>
      <div class="list-row" style="cursor:default;background:var(--card-alt)">
        <div class="list-row-main"><strong>Opening Balance</strong><div class="muted list-row-sub">before the first entry</div></div>
        <div class="list-row-val"><span class="muted">₹<?= money($openingBal) ?></span></div>
      </div>
    </div>
    <?php if ($timeline): ?>
    <div class="card">
      <h3>🕓 Visit Timeline</h3>
      <?php foreach ($timeline as $tl): ?>
      <div class="list-row" style="cursor:default">
        <div class="list-row-main"><?= $tl['icon'] ?> <?= e($tl['desc']) ?><div class="muted list-row-sub"><?= dmy($tl['date']) ?></div></div>
        <div class="list-row-val">
          <?= status_badge($tl['status']) ?>
          <?php if ($tl['link']): ?><br><a class="muted" style="font-size:12px" href="<?= e($tl['link']) ?>">Open</a><?php endif; ?>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <div class="card no-print">
      <div class="page-actions" style="margin:0">
        <?php if (can('payments.add')): ?>
        <?php
        $saleDue = (float)val("SELECT COALESCE(SUM(total - paid),0) FROM sales WHERE party_id = ? AND status <> 'paid' AND is_cancelled = 0", [$id]);
        $purchDue = (float)val("SELECT COALESCE(SUM(total - paid),0) FROM purchases WHERE party_id = ? AND status <> 'paid'", [$id]);
        if ($saleDue > 0.009 && $purchDue > 0.009): ?>
        <a class="btn btn-outline" href="payments.php?action=contra&party=<?= $p['id'] ?>" title="They owe you ₹<?= money($saleDue) ?>, you owe them ₹<?= money($purchDue) ?> - settle directly, no cash needed">🔄 Contra / Settle</a>
        <?php endif; ?>
        <?php endif; ?>
        <button class="btn btn-outline" onclick="window.print()">🖨️ Print</button>
        <form method="post" style="display:inline-flex;gap:6px">
          <?= csrf_field() ?>
          <input type="hidden" name="do" value="wa_ledger">
          <input type="hidden" name="id" value="<?= $p['id'] ?>">
          <input type="hidden" name="balance" value="<?= $bal ?>">
          <?php
          // last 10 entries as text lines for WhatsApp
          $waLines = '';
          foreach (array_slice($entries, -10) as $en) {
              $waLines .= dmy($en['date']) . ' ' . $en['desc'] . ': ' .
                          ($en['dr'] ? '₹' . money($en['dr']) . ' (bill)' : '₹' . money($en['cr']) . ' (paid)') . "\n";
          }
          ?>
          <input type="hidden" name="lines" value="<?= e(trim($waLines)) ?>">
          <input type="tel" name="mobile" value="<?= e($p['mobile']) ?>" placeholder="WhatsApp no." style="width:140px">
          <button class="btn btn-wa" type="submit">📲 Ledger WhatsApp</button>
        </form>
      </div>
    </div>
    <?php
    include __DIR__ . '/includes/footer.php';
    exit;
}

// ---- list (with live balance: + = you'll get, - = you'll give) ----
// Inactive parties are hidden UNLESS they still carry a balance - a party
// deactivated while money was still due/payable must never quietly
// disappear from view (that money would then show nowhere at all).
$balExprList = party_balance_expr('p');
// Each side on its own as well as the net. A party the shop both sells to and
// buys from owes and is owed at the same time: netting them showed one figure
// and hid the other, and the To Receive / To Pay totals then disagreed with
// the bills underneath them. They only cancel once a contra is recorded.
// the two raw term totals, combined per row by money_sides_from_terms() - the
// same rule the dashboard uses, and far cheaper than asking for both sides and
// the net as three separate correlated expressions
$parties = all("SELECT p.*, " . party_side_terms_expr('p', 'in') . " AS in_terms,
    " . party_side_terms_expr('p', 'out') . " AS out_terms
    FROM parties p HAVING p.is_active = 1 OR ABS(in_terms - out_terms) > 0.009 ORDER BY p.name");
foreach ($parties as &$pRow) $pRow = array_merge($pRow, money_sides_from_terms($pRow['in_terms'], $pRow['out_terms']), ['balance' => money_r($pRow['in_terms'] - $pRow['out_terms'])]);
unset($pRow);
// The row shows the party's NET position, because that is the one number the
// owner acts on. Showing both sides put two big figures on one line and, when
// they cancelled exactly, a red "You'll Give" against a party who is square -
// a debt on screen that does not exist. The two sides are still computed (the
// bill-level caps need them, and a party live on both gets a marker below),
// they are just not the headline.
$totGet = 0; $totGive = 0;
foreach ($parties as $p) {
    if ($p['balance'] > 0.009) $totGet += $p['balance'];
    elseif ($p['balance'] < -0.009) $totGive += -$p['balance'];
}

// Dashboard "To Receive" / "To Pay" drill-down: ?bal=get shows only parties
// owed to us, ?bal=give shows only parties we owe, each sortable so the
// biggest amount can be found first instead of scrolling the whole list.
$balFilter = get('bal');
$sortBy = get('sort', 'name');
if ($balFilter === 'get') $parties = array_values(array_filter($parties, fn($p) => $p['balance'] > 0.009));
elseif ($balFilter === 'give') $parties = array_values(array_filter($parties, fn($p) => $p['balance'] < -0.009));

// Customer-segment drill-down from the dashboard cards (?seg=vip, at_risk, …).
// One grouped pass classifies everybody, so this costs a couple of queries
// rather than one per party. The reason each customer is in the segment is
// carried through to the row, because "At Risk" means nothing on its own.
$segFilter = get('seg');
$segWhy = [];
$segNames = ['vip' => 'VIP customers', 'high_value' => 'Big customers', 'regular' => 'Regular customers',
             'new' => 'New customers', 'at_risk' => 'Customers slipping away', 'inactive' => 'Customers who have stopped',
             'overdue' => 'Overdue customers', 'credit_risk' => 'Customers who are a credit risk'];
if ($segFilter && isset($segNames[$segFilter])) {
    $segRows = cust_segment_rows();
    $keep = [];
    foreach ($segRows as $pid => $r) {
        if (isset($r['segments'][$segFilter])) { $keep[$pid] = true; $segWhy[$pid] = $r['segments'][$segFilter]; }
    }
    $parties = array_values(array_filter($parties, fn($p) => isset($keep[(int)$p['id']])));
} else {
    $segFilter = '';
}
if ($sortBy === 'amount') usort($parties, fn($a, $b) => abs($b['balance']) <=> abs($a['balance']));
else usort($parties, fn($a, $b) => strcasecmp($a['name'], $b['name']));

$page_title = $segFilter ? $segNames[$segFilter]
            : ($balFilter === 'get' ? 'Parties to Receive From' : ($balFilter === 'give' ? 'Parties to Pay' : 'Parties'));
include __DIR__ . '/includes/header.php';
?>
<div class="duo-cards">
  <a class="duo-card duo-get" href="parties.php?bal=get"><div class="duo-label">You'll Get</div><div class="duo-value">₹ <?= money($totGet) ?></div></a>
  <a class="duo-card duo-give" href="parties.php?bal=give"><div class="duo-label">You'll Give</div><div class="duo-value">₹ <?= money($totGive) ?></div></a>
</div>
<?php if ($balFilter || $segFilter): ?>
<div class="page-actions no-print" style="justify-content:space-between">
  <h2 style="margin:0"><?= e($page_title) ?></h2>
  <a class="btn btn-sm btn-outline" href="parties.php">✕ Clear filter</a>
</div>
<?php endif; ?>
<div class="page-actions">
  <?php if (can('parties.add') && !$balFilter): ?><a class="btn" href="parties.php?action=new">+ New Party</a><?php endif; ?>
  <?php if (is_full_admin() && can('parties.edit') && !$balFilter): ?><a class="btn btn-outline" href="party_merge.php">🔀 Merge duplicates</a><?php endif; ?>
  <select class="btn btn-outline" style="cursor:pointer;margin-left:auto" onchange="var u=new URL(location.href);u.searchParams.set('sort',this.value);location.href=u;">
    <option value="name" <?= $sortBy === 'name' ? 'selected' : '' ?>>Sort: Name-wise</option>
    <option value="amount" <?= $sortBy === 'amount' ? 'selected' : '' ?>>Sort: Amount-wise</option>
  </select>
</div>
<div class="searchbox"><input type="text" id="pFilter" placeholder="🔍 Search parties..."></div>
<?php if ($balFilter === 'get'):
    // due bills this list cannot show: no party at all, or a party whose advance covers them
    $netOf = []; foreach ($parties as $p) $netOf[(int)$p['id']] = $p['balance'];
    $hidden = all("SELECT s.id, s.invoice_no, s.sale_date, s.customer_name, s.customer_mobile, s.party_id, ROUND(s.total - s.paid, 2) due, p.name pname
                   FROM sales s LEFT JOIN parties p ON p.id = s.party_id
                   WHERE s.is_cancelled = 0 AND s.total - s.paid > 0.009 ORDER BY s.sale_date DESC, s.id DESC LIMIT 300");
    $hidden = array_values(array_filter($hidden, fn($h) => !$h['party_id'] || !isset($netOf[(int)$h['party_id']])));
    if ($hidden): $hp = []; $hf = []; $hl = [];
        foreach ($hidden as $h) if ($h['party_id']) {
            if (!isset($hp[$h['party_id']])) $hp[$h['party_id']] = party_balance($h['party_id']);
            $pbx = paylink_bill('sale', $h['id']);
            $hf[$h['id']] = $pbx['free_total'] ?? 0;
            $hl[$h['id']] = $pbx ? min(money_r($pbx['bill']['total']), money_r($pbx['linked'])) - money_r($pbx['bill']['paid']) : 0;   // its own payments cover more than "paid" says
        } ?>
<div class="card" style="border-left:4px solid #d97706">
  <h3 style="margin-top:0">⚠️ <?= count($hidden) ?> unpaid bill<?= count($hidden) > 1 ? 's' : '' ?> not in this list (₹<?= money(array_sum(array_column($hidden, 'due'))) ?>)</h3>
  <p class="muted" style="font-size:13px">A bill made with only a name (no mobile, no party picked) has no ledger, so it is not counted above. Press <b>Put on a party</b> to move it to that customer's ledger (the same name is found again, or a party is made). A bill whose party already paid for it, without the payment being tied to the bill, shows <b>Link payment</b>: press it and the bill shows Paid. Nothing is counted twice either way - the party's balance stays the same.</p>
  <?php foreach ($hidden as $h): ?>
  <div class="list-row" style="cursor:default;flex-wrap:wrap;gap:8px">
    <div class="list-row-main"><a href="sale_view.php?id=<?= (int)$h['id'] ?>"><strong><?= e($h['invoice_no']) ?></strong></a> · <?= dmy($h['sale_date']) ?> · <?= e($h['pname'] ?: ($h['customer_name'] ?: 'Walk-in')) ?>
      <div class="muted list-row-sub"><?= !$h['party_id'] ? 'No party - not on any ledger'
          : (($hl[$h['id']] ?? 0) > 0.009 ? 'Paid already: the payments linked to this bill cover it, but the bill still says ₹' . money($h['due']) . ' due (left from an old edit). Press Correct paid.'
          : (($hf[$h['id']] ?? 0) > 0.009 ? 'Paid already: ₹' . money($hf[$h['id']]) . ' received from them is not tied to any bill. Link it, and this bill shows Paid.'
          : 'Party balance is ₹' . money($hp[$h['party_id']]) . ' - their ledger is square, but this bill is not marked paid. Open the ledger to see which entry covers it.')) ?></div></div>
    <div style="display:flex;gap:8px;align-items:center"><b style="color:#b91c1c">₹<?= money($h['due']) ?></b>
      <?php if (!$h['party_id'] && can('sales.edit') && can('parties.add')): ?><form method="post" onsubmit="return confirm('Put this bill on <?= e(addslashes($h['customer_name'] ?: 'a party')) ?>\'s ledger?')"><?= csrf_field() ?><input type="hidden" name="do" value="walkin_to_party"><input type="hidden" name="sid" value="<?= (int)$h['id'] ?>"><button class="btn btn-sm">Put on a party</button></form>
      <?php elseif ($h['party_id'] && ($hl[$h['id']] ?? 0) > 0.009 && can('sales.edit')): ?><form method="post" onsubmit="return confirm('Set the paid figure of <?= e($h['invoice_no']) ?> from its own payments?')"><?= csrf_field() ?><input type="hidden" name="do" value="fix_paid"><input type="hidden" name="sid" value="<?= (int)$h['id'] ?>"><button class="btn btn-sm">Correct paid</button></form>
      <a class="btn btn-sm btn-outline" href="parties.php?action=ledger&id=<?= (int)$h['party_id'] ?>">Ledger</a>
      <?php elseif ($h['party_id'] && ($hf[$h['id']] ?? 0) > 0.009 && can('payments.add')): ?><form method="post" onsubmit="return confirm('Put the money already received on <?= e($h['invoice_no']) ?>?')"><?= csrf_field() ?><input type="hidden" name="do" value="link_advance"><input type="hidden" name="sid" value="<?= (int)$h['id'] ?>"><button class="btn btn-sm">Link payment</button></form>
      <a class="btn btn-sm btn-outline" href="parties.php?action=ledger&id=<?= (int)$h['party_id'] ?>">Ledger</a>
      <?php elseif ($h['party_id']): ?><a class="btn btn-sm btn-outline" href="parties.php?action=ledger&id=<?= (int)$h['party_id'] ?>">Ledger</a><?php endif; ?></div>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; endif; ?>
<div class="list-count"><?= count($parties) ?> parties</div>
<div class="card list-card" id="pList">
  <?php foreach ($parties as $p): ?>
  <a href="parties.php?action=ledger&id=<?= $p['id'] ?>" class="list-row" data-search="<?= e(mb_strtolower($p['name'] . ' ' . $p['mobile'] . ' ' . $p['city'])) ?>">
    <div class="list-row-main">
      <strong><?= e($p['name']) ?></strong><?= !$p['is_active'] ? ' <span class="badge badge-bad">INACTIVE</span>' : '' ?>
      <div class="muted list-row-sub"><?= e(trim($p['mobile'] . ($p['city'] ? ' · ' . $p['city'] : ''))) ?: '&nbsp;' ?></div>
      <?php if ($segFilter && isset($segWhy[(int)$p['id']])): ?>
      <div class="muted list-row-sub" style="font-size:11px"><?= e($segWhy[(int)$p['id']]) ?></div>
      <?php endif; ?>
    </div>
    <div class="list-row-val">
      <?php if ($p['balance'] > 0.009): ?>
        <span class="bal-get">₹<?= money($p['balance']) ?><span class="bal-sub">You'll Get</span></span>
      <?php elseif ($p['balance'] < -0.009): ?>
        <span class="bal-give">₹<?= money(-$p['balance']) ?><span class="bal-sub">You'll Give</span></span>
      <?php else: ?>
        <span class="muted">₹0.00</span>
      <?php endif; ?>
      <?php // a party with bills running on BOTH sides is worth flagging - the
            // net hides that there is something to settle - but as a quiet
            // marker, not a second amount competing with the first
      if ($p['recv_due'] > 0.009 && $p['pay_due'] > 0.009): ?>
        <span class="bal-sub" title="Sale side ₹<?= money($p['recv_due']) ?> · Purchase side ₹<?= money($p['pay_due']) ?>">↔ both sides</span>
      <?php endif; ?>
    </div>
  </a>
  <?php endforeach; ?>
  <?php if (!$parties): ?><p class="muted" style="padding:14px 4px">No parties yet.</p><?php endif; ?>
</div>
<script>
document.getElementById('pFilter').addEventListener('input', function () {
  var q = this.value.trim().toLowerCase();
  document.querySelectorAll('#pList .list-row').forEach(function (row) {
    row.style.display = row.dataset.search.indexOf(q) > -1 ? '' : 'none';
  });
});
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
