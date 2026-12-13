<?php
// Invoice view / print / WhatsApp send. Public access via ?token= (customer link).
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/voice.php';   // voice_call_button()
require_once __DIR__ . '/includes/voice_bridge.php';   // voice_bridge_button()

$id = (int)get('id');
$token = get('token');
$sale = $id ? row('SELECT s.*, c.name company_name, c.gstin, c.is_gst, c.address c_address, c.phone c_phone, c.terms c_terms, c.logo c_logo,
                   l.name loc_name, l.city loc_city, u2.name staff_name, p.name party_name, p.gstin party_gstin, p.address party_address, p.email party_email
                   FROM sales s
                   JOIN companies c ON c.id = s.company_id
                   JOIN locations l ON l.id = s.location_id
                   JOIN users u2 ON u2.id = s.created_by
                   LEFT JOIN parties p ON p.id = s.party_id
                   WHERE s.id = ?', [$id]) : null;
if (!$sale) die('Invoice not found.');

$public = ($token && hash_equals($sale['share_token'], $token));
if (!$public) {
    require_perm('sales.view');
    if (!can('sales.all') && $sale['created_by'] != current_user()['id']) {
        die('Access denied.');
    }
}
// the doctor's prescription is health data: only staff who may see this bill, never by a public link
if (get('rx') && !$public && !empty($sale['prescription'])) {
    $f = up_dir('prescriptions') . '/' . basename($sale['prescription']);
    if (!is_file($f)) die('Not found.');
    $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
    header('Content-Type: ' . (['pdf' => 'application/pdf', 'png' => 'image/png', 'webp' => 'image/webp'][$ext] ?? 'image/jpeg'));
    header('X-Content-Type-Options: nosniff'); header('Cache-Control: private, no-store');
    readfile($f); exit;
}

$items = all("SELECT si.*, COALESCE(i.name, '(deleted item)') name, i.unit, i.hsn FROM sale_items si LEFT JOIN items i ON i.id = si.item_id WHERE si.sale_id = ? AND si.qty > 0", [$id]);

// ---------- હપ્તા: lay a big bill out in parts ----------
// The plan is dates and amounts only. What has been PAID is read from the
// bill itself and spread over the instalments oldest-first, so an instalment
// can never claim a rupee the bill has not received.
if (!$public && $_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'inst_make' && can('payments.add')) {
    $n = (int)post('inst_count');
    $gap = max(1, (int)post('inst_gap'));
    if ($n < 2 || $n > 60) {
        flash('Keep instalments between 2 and 60.', 'error');
    } else {
        installment_create($id, $n, $gap, post('inst_start') ?: $sale['sale_date']);
        log_activity('installments', $sale['invoice_no'] . " x$n");
        flash($n . ' Instalments created — the customer is reminded automatically on each date.');
    }
    redirect('sale_view.php?id=' . $id);
}
if (!$public && $_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'inst_clear' && can('payments.add')) {
    q('DELETE FROM installments WHERE sale_id = ?', [$id]);
    flash('Instalment plan deleted.');
    redirect('sale_view.php?id=' . $id);
}

// ---------- the customer signs for the goods ----------
// Drawn with a finger on the phone or tablet at the counter and kept with the
// bill, so "I never took delivery" has an answer. It is stored as a picture
// file, not in the row: a data URL in the database would be read back on
// every list query that touches sales.
if (!$public && $_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'signature' && can('sales.edit')) {
    $data = (string)post('sig');
    if (!preg_match('#^data:image/png;base64,([A-Za-z0-9+/=]+)$#', $data, $m)) {
        flash('The signature did not come through — please try again.', 'error');
        redirect('sale_view.php?id=' . $id);
    }
    $png = base64_decode($m[1], true);
    // a signature is a few KB; anything much larger is not a signature
    if ($png === false || strlen($png) > 400000 || substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n") {
        flash('The signature did not come through — please try again.', 'error');
        redirect('sale_view.php?id=' . $id);
    }
    $dir = up_dir('signatures');
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $name = 'sig_' . $id . '_' . substr(md5(microtime()), 0, 6) . '.png';
    file_put_contents($dir . '/' . $name, $png);
    if (!empty($sale['signature']) && is_file($dir . '/' . basename($sale['signature']))) unlink($dir . '/' . basename($sale['signature']));
    q('UPDATE sales SET signature = ? WHERE id = ?', [$name, $id]);
    log_activity('sale_signature', $sale['invoice_no']);
    flash('Signature saved.');
    redirect('sale_view.php?id=' . $id);
}
if (!$public && $_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'signature_clear' && can('sales.edit')) {
    $f = up_dir('signatures') . '/' . basename((string)$sale['signature']);
    if ($sale['signature'] && is_file($f)) unlink($f);
    q('UPDATE sales SET signature = NULL WHERE id = ?', [$id]);
    flash('Signature cleared.');
    redirect('sale_view.php?id=' . $id);
}

// ---------- WhatsApp send ----------
// 📧 the bill as a PDF by e-mail; a new address is kept on the party for next time
if (!$public && $_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'email_bill') {
    $to = mb_strtolower(trim((string)post('to')));
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) { flash('Write a correct e-mail address.', 'error'); redirect('sale_view.php?id=' . $id); }
    if (!api_rate_ok('billmail:' . current_user()['id'], 30, 3600)) { flash('Too many e-mails just now. Wait a little.', 'error'); redirect('sale_view.php?id=' . $id); }
    $ok = sale_email_send($id, $to);
    if ($ok && $sale['party_id'] && empty($sale['party_email'])) { try { q("UPDATE parties SET email = ? WHERE id = ? AND (email IS NULL OR email = '')", [$to, $sale['party_id']]); } catch (Exception $e) {} }
    log_activity('bill_email', $sale['invoice_no'] . ' -> ' . $to . ($ok ? '' : ' FAILED'));
    flash($ok ? "Bill sent to $to." : 'The e-mail did not go: ' . mail_last_error(), $ok ? 'success' : 'error');
    redirect('sale_view.php?id=' . $id);
}
if (!$public && $_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'whatsapp') {
    // one rule, two callers: this button and the phone app (api.php?r=whatsapp)
    $res = sale_whatsapp_send($id, post('mobile'));
    if ($res['ok']) {
        flash('Bill (PDF) sent on WhatsApp to ' . $res['mobile']);
    } else {
        // the exact PDF URL that was handed to the gateway, so it can be
        // pasted into a browser to check it is reachable from outside
        flash('WhatsApp send failed. ' . $res['error'] . ' | PDF URL: ' . $res['pdf'], 'error');
    }
    redirect('sale_view.php?id=' . $id);
}

// ---------- standalone payment link (for copy/SMS/email) ----------
if (!$public && $_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'paylink') {
    $due = $sale['total'] - $sale['paid'];
    $link = $due > 0.009 ? razorpay_payment_link($due, 'Invoice ' . $sale['invoice_no'], $sale['customer_name'], $sale['customer_mobile'], $sale['invoice_no'], $id) : null;
    if ($link) {
        flash('Payment Link: ' . $link . ' (copy it)');
    } else {
        flash('Could not create the link - check the Razorpay Key ID/Secret in Settings, or the bill is already fully paid.', 'error');
    }
    redirect('sale_view.php?id=' . $id);
}

// ---------- Google review invite ----------
// Sends the shop's Google review link directly to the customer's WhatsApp
// (Settings > Google Review Link) - no external review-service API needed.
if (!$public && $_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'review') {
    $reviewLink = setting('google_review_link');
    $mob = post('mobile') ?: $sale['customer_mobile'];
    if ($reviewLink && $mob) {
        $msg = wa_template('review', [
            'shop' => $sale['company_name'], 'customer' => $sale['customer_name'] ?: 'Customer', 'link' => $reviewLink,
        ]);
        $ok = send_whatsapp($mob, $msg);
        flash($ok ? '⭐ Review link sent on WhatsApp.' : ('WhatsApp send failed. ' . whatsapp_last_error()), $ok ? 'success' : 'error');
    } else { flash('Missing the Google Review Link (Settings) or mobile number.', 'error'); }
    redirect('sale_view.php?id=' . $id);
}

// ---------- record payment ----------
// money received WITH this bill but filed under another party (bills edited to a new party
// before this was fixed): shown here, moved only when someone presses the button
$strayPays = (!$public && $sale && $sale['party_id']) ? all("SELECT p.id, p.amount, p.pay_date, p.party_id, COALESCE(pt.name, 'Walk-in (no party)') pname FROM payments p LEFT JOIN parties pt ON pt.id = p.party_id
    WHERE p.ref_type = 'sale' AND p.ref_id = ? AND p.direction = 'in' AND NOT (p.party_id <=> ?)", [$id, $sale['party_id']]) : [];
if (!$public && $strayPays && $_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'pay_follow' && can('sales.edit') && can('payments.add')) {
    foreach ($strayPays as $sp) if ((int)$sp['id'] === (int)post('pid')) {
        if (is_period_locked($sp['pay_date'])) { flash(period_lock_message(), 'error'); redirect('sale_view.php?id=' . $id); }
        q('UPDATE payments SET party_id = ? WHERE id = ?', [$sale['party_id'], $sp['id']]);
        log_activity('payment_party_follow_bill', $sale['invoice_no'] . ': payment #' . $sp['id'] . ' ₹' . money($sp['amount']) . ' moved from ' . $sp['pname'] . ' to party #' . (int)$sale['party_id'] . ' by hand');
        flash('₹' . money($sp['amount']) . ' is now in this party\'s ledger.');
    }
    redirect('sale_view.php?id=' . $id);
}
if (!$public && $_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'pay' && can('payments.add')) {
    // A cancelled invoice has no collectible due - without this guard a
    // posted payment bumped its paid AND hit the ledger, drifting the books.
    if ($sale['is_cancelled']) { flash('This invoice is cancelled - no payment can be recorded on it.', 'error'); redirect('sale_view.php?id=' . $id); }
    if (is_period_locked(today())) { flash(period_lock_message(), 'error'); redirect('sale_view.php?id=' . $id); }
    $amt = min((float)post('amount'), $sale['total'] - $sale['paid']);
    if ($amt > 0) {
        q('UPDATE sales SET paid = paid + ?, status = ? WHERE id = ?',
          [$amt, payment_status($sale['total'], $sale['paid'] + $amt), $id]);
        // cash-type modes must not carry the hidden bank dropdown's id -
        // that stray id used to land cash receipts in the Bank Ledger
        [$pmId, $payBankId] = resolve_payment_target(post('mode', 'cash'), (int)post('bank_account_id'));
        q('INSERT INTO payments (party_id, direction, amount, mode, bank_account_id, payment_method_id, ref_type, ref_id, pay_date, notes, created_by)
           VALUES (?,?,?,?,?,?,?,?,?,?,?)',
          [$sale['party_id'] ?: null, 'in', $amt, post('mode', 'cash'), $payBankId,
           $pmId, 'sale', $id, today(), 'Against ' . $sale['invoice_no'], current_user()['id']]);
        fire_webhook('payment.recorded', ['sale_id' => $id, 'invoice_no' => $sale['invoice_no'], 'amount' => $amt, 'direction' => 'in', 'mode' => post('mode', 'cash')]);
        flash('Payment of Rs ' . money($amt) . ' recorded.');
    }
    redirect('sale_view.php?id=' . $id);
}

// per-line stock locations (godown vs shop) + any pending edit approval
$locNames = [];
try { foreach (all('SELECT id, name FROM locations') as $l) $locNames[(int)$l['id']] = $l['name']; } catch (Exception $e) {}
$pendEditReq = null;
if (!$public) {
    try { $pendEditReq = row("SELECT er.*, u2.name requester FROM edit_requests er JOIN users u2 ON u2.id = er.requested_by
                              WHERE er.doc_type = 'sale' AND er.doc_id = ? AND er.status = 'pending'", [$id]); } catch (Exception $e) {}
}

$page_title = 'Invoice ' . $sale['invoice_no'];
include __DIR__ . '/includes/header.php';
if ($pendEditReq) {
    echo '<div class="flash flash-info no-print">⏳ ' . e($pendEditReq['requester']) . ' changes are waiting for admin approval (' . dmyt($pendEditReq['created_at']) . ').'
       . (is_full_admin() ? ' <a href="approvals.php">Review →</a>' : '') . '</div>';
}
$due = $sale['is_cancelled'] ? 0 : $sale['total'] - $sale['paid'];
?>
<?php if ($sale['is_cancelled']): ?><div class="flash flash-error">🚫 This INVOICE is CANCELLED.</div><?php endif; ?>
<?php if (!$public): ?>
<?php $plType = 'sale'; $plId = $id; include __DIR__ . '/includes/paylink_bill_card.php'; ?>
<?php if (($sale['total'] - $sale['paid']) > 0.009): ?>
<script>
function copyPay() {
  var u = <?= json_encode(invoice_pay_url($sale)) ?>;
  if (navigator.clipboard) navigator.clipboard.writeText(u).then(function () { alert('Link copied:\n' + u); }, function () { window.prompt('Copy this link:', u); });
  else window.prompt('Copy this link:', u);
}
</script>
<?php endif; ?>
<?php if ($strayPays): ?>
<div class="flash flash-error no-print">⚠️ This bill is paid, but its payment is in <b>another ledger</b> - so <?= e($sale['customer_name'] ?: 'this party') ?>'s ledger shows it as still owed. This happens when a bill is changed to a new party after it was paid.
  <?php foreach ($strayPays as $sp): ?>
  <form method="post" style="margin-top:8px;display:flex;gap:8px;align-items:center;flex-wrap:wrap"><?= csrf_field() ?><input type="hidden" name="do" value="pay_follow"><input type="hidden" name="pid" value="<?= (int)$sp['id'] ?>">
    <span>₹<?= money($sp['amount']) ?> · <?= dmy($sp['pay_date']) ?> · now in: <b><?= e($sp['pname']) ?></b></span>
    <?php if (can('sales.edit') && can('payments.add')): ?><button class="btn btn-sm" type="submit" onclick="return confirm('Move this ₹<?= money($sp['amount']) ?> payment to this bill\'s party?')">Move it to this bill's party</button><?php endif; ?>
  </form>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<div class="page-actions no-print">
  <a class="btn" href="sale_pdf.php?id=<?= $id ?>" target="_blank" rel="noopener">🖨️ Print / PDF</a>
  <?php $payUrl = ($sale['total'] - $sale['paid']) > 0.009 ? invoice_pay_url($sale) : null; ?>
  <?php if ($payUrl): ?>
    <a class="btn btn-outline" href="<?= e($payUrl) ?>" target="_blank" rel="noopener">💳 Open the payment link</a>
    <button class="btn btn-outline" type="button" onclick="copyPay()">🔗 Copy the link</button>
  <?php endif; ?>
  <form method="post" style="display:inline-flex;gap:6px">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="whatsapp">
    <input type="tel" name="mobile" value="<?= e($sale['customer_mobile']) ?>" placeholder="WhatsApp no." style="width:150px">
    <button class="btn btn-wa" type="submit">📲 Send WhatsApp</button>
  </form>
  <?php /* A walk-in sale has no customer record, so there is no ledger to read
           out and no do-not-call flag to respect - the button draws nothing.
           The figure on it is what this customer owes ALTOGETHER, which is
           what the call says; it is shown again on the confirm screen before
           anybody is dialled. */ ?>
  <?= voice_call_button($sale['party_id'] ?? 0, 'sale_view.php?id=' . $id, false) ?>
  <?= voice_bridge_button($sale['party_id'] ?? 0, 'sale_view.php?id=' . $id, false) ?>
  <?php if (setting('google_review_link') && $sale['customer_mobile']): ?>
  <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="do" value="review">
    <button class="btn btn-outline" type="submit">⭐ Review Invite</button></form>
  <?php endif; ?>
  <?php if (setting('razorpay_key_id') && $due > 0.009): ?>
  <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="do" value="paylink">
    <button class="btn btn-outline" type="submit">🔗 Payment Link</button></form>
  <?php endif; ?>
  <a class="btn btn-outline" href="sales.php">← Back</a>
  <?php if (can('sales.edit') && !$sale['is_cancelled']): ?>
  <a class="btn btn-outline" href="sales.php?action=edit&id=<?= $id ?>">✏️ Edit</a>
  <?php if (can('sales.add')): ?><a class="btn btn-outline" href="sales.php?action=new&copy=<?= $id ?>" title="A new bill with the same party and items">🧬 Duplicate</a><?php endif; ?>
  <?php endif; ?>
  <?php if (can('sales.delete')): ?>
  <?php if (!$sale['is_cancelled']): ?>
  <form method="post" action="sales.php" onsubmit="return confirm('Cancel this invoice? (Record stays, stock is restored)')" style="display:inline">
    <?= csrf_field() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="mode" value="cancel"><input type="hidden" name="id" value="<?= $id ?>">
    <button class="btn btn-muted" type="submit">🚫 Cancel Invoice</button>
  </form>
  <?php endif; ?>
  <form method="post" action="sales.php" onsubmit="return confirm('DELETE completely? The record will be gone too!')" style="display:inline">
    <?= csrf_field() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="mode" value="delete"><input type="hidden" name="id" value="<?= $id ?>">
    <button class="btn btn-danger" type="submit">Delete</button>
  </form>
  <?php endif; ?>
</div>
<?php if ($due > 0.009 && can('payments.add')):
  $pms = active_payment_methods();
  $banks = all('SELECT * FROM bank_accounts WHERE is_active = 1' . bank_hide_sql() . " ORDER BY account_type = 'credit_card', is_default DESC, account_name"); ?>
<div class="card no-print">
  <h3>Record payment (due Rs <?= money($due) ?>)</h3>
  <form method="post" class="filterbar">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="pay">
    <div><input type="number" step="any" name="amount" value="<?= 0 + $due ?>" max="<?= 0 + $due ?>"></div>
    <div><select name="mode" id="pv_mode" onchange="document.getElementById('pv_bank').style.display=this.selectedOptions[0].dataset.type==='bank'?'':'none'">
      <?php foreach ($pms as $pm): ?><option value="<?= e($pm['code']) ?>" data-id="<?= $pm['id'] ?>" data-type="<?= e($pm['type']) ?>"><?= e($pm['name']) ?></option><?php endforeach; ?>
    </select></div>
    <div id="pv_bank" style="<?= ($pms[0]['type'] ?? '') === 'bank' ? '' : 'display:none' ?>">
      <select name="bank_account_id"><?php foreach ($banks as $b): ?><option value="<?= $b['id'] ?>"><?= e($b['account_name']) ?></option><?php endforeach; ?></select>
    </div>
    <button class="btn btn-success btn-sm" type="submit">Receive</button>
  </form>
</div>
<?php endif; endif; ?>

<?php
// The customer opening their own bill link sees the plan too - read only.
// It is their payment schedule; hiding it helps nobody pay on time.
$planPub = $public ? installment_plan($id) : [];
if ($planPub): ?>
<div class="card">
  <h3>📆 Your instalments</h3>
  <div class="table-wrap" style="box-shadow:none">
    <table class="table-sm">
      <thead><tr><th>Instalment</th><th>Date</th><th class="num">Amount</th><th class="num">Due</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($planPub as $ins): ?>
        <tr>
          <td><?= (int)$ins['seq'] ?></td><td><?= dmy($ins['due_date']) ?></td>
          <td class="num">₹<?= money($ins['amount']) ?></td>
          <td class="num">₹<?= money($ins['pending']) ?></td>
          <td><span class="badge <?= $ins['state'] === 'paid' ? 'badge-ok' : ($ins['state'] === 'late' ? 'badge-bad' : 'badge-info') ?>">
            <?= $ins['state'] === 'paid' ? 'filled' : ($ins['state'] === 'late' ? 'Late' : 'Due') ?></span></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<?php if (!$public && can('payments.add') && !$sale['is_cancelled']): $plan = installment_plan($id); ?>
<div class="card no-print">
  <h3>📆 Instalments</h3>
  <?php if ($plan): ?>
    <div class="table-wrap" style="box-shadow:none">
      <table class="table-sm">
        <thead><tr><th>Instalment</th><th>Date</th><th class="num">Amount</th><th class="num">filled</th><th class="num">Due</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($plan as $ins): ?>
          <tr>
            <td><?= (int)$ins['seq'] ?></td>
            <td><?= dmy($ins['due_date']) ?></td>
            <td class="num">₹<?= money($ins['amount']) ?></td>
            <td class="num">₹<?= money($ins['paid']) ?></td>
            <td class="num">₹<?= money($ins['pending']) ?></td>
            <td><span class="badge <?= $ins['state'] === 'paid' ? 'badge-ok' : ($ins['state'] === 'late' ? 'badge-bad' : 'badge-info') ?>">
              <?= $ins['state'] === 'paid' ? 'filled' : ($ins['state'] === 'late' ? 'Late' : 'Due') ?></span></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <form method="post" style="margin-top:8px" onsubmit="return confirm('Delete the instalment plan?')">
      <?= csrf_field() ?><input type="hidden" name="do" value="inst_clear">
      <button class="btn btn-sm btn-muted" type="submit">Delete the plan</button>
    </form>
  <?php else: ?>
    <p class="muted">Set up instalments when a big bill is to be collected in parts. The customer is reminded automatically on each instalment date.</p>
    <form method="post" class="form-row cols-4">
      <?= csrf_field() ?><input type="hidden" name="do" value="inst_make">
      <div><label>How many instalments</label><input type="number" min="2" max="60" name="inst_count" value="3" required></div>
      <div><label>Every how many days</label><input type="number" min="1" name="inst_gap" value="30" required></div>
      <div><label>Count from when</label><input type="date" name="inst_start" value="<?= e($sale['sale_date']) ?>"></div>
      <div style="align-self:end"><button class="btn btn-sm" type="submit">Create instalments</button></div>
    </form>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if (!$public && can('sales.edit')): ?>
<div class="card no-print">
  <h3>✍️ Customer signature</h3>
  <?php if (!empty($sale['signature']) && is_file(up_dir('signatures') . '/' . basename($sale['signature']))): ?>
    <img src="<?= e(base_url(up_rel('signatures') . '/' . $sale['signature'])) ?>" alt="signature"
         style="max-width:320px;border:1px solid var(--line);border-radius:8px;background:#fff">
    <form method="post" onsubmit="return confirm('Clear the signature?')" style="margin-top:8px">
      <?= csrf_field() ?><input type="hidden" name="do" value="signature_clear">
      <button class="btn btn-sm btn-muted" type="submit">Clear / redo the signature</button>
    </form>
  <?php else: ?>
    <p class="muted">The person collecting signs here with a finger — it is saved with the bill and appears on the print.</p>
    <canvas id="sigPad" width="600" height="180"
            style="border:1px dashed var(--line);border-radius:8px;background:#fff;touch-action:none;max-width:100%"></canvas>
    <form method="post" id="sigForm" style="margin-top:8px">
      <?= csrf_field() ?><input type="hidden" name="do" value="signature"><input type="hidden" name="sig" id="sigData">
      <button class="btn btn-sm" type="submit">Save the signature</button>
      <button class="btn btn-sm btn-outline" type="button" onclick="sigClear()">Clear</button>
    </form>
    <script>
    (function () {
      var c = document.getElementById('sigPad'), ctx = c.getContext('2d'), drawing = false, used = false;
      ctx.lineWidth = 2.2; ctx.lineCap = 'round'; ctx.strokeStyle = '#16202c';
      function pos(ev) {
        var r = c.getBoundingClientRect(), t = ev.touches ? ev.touches[0] : ev;
        // the canvas is drawn at 600px but shown narrower on a phone, so the
        // touch point has to be scaled or the line lands away from the finger
        return { x: (t.clientX - r.left) * (c.width / r.width), y: (t.clientY - r.top) * (c.height / r.height) };
      }
      function start(ev) { ev.preventDefault(); drawing = true; used = true; var p = pos(ev); ctx.beginPath(); ctx.moveTo(p.x, p.y); }
      function move(ev) { if (!drawing) return; ev.preventDefault(); var p = pos(ev); ctx.lineTo(p.x, p.y); ctx.stroke(); }
      function end() { drawing = false; }
      ['mousedown', 'touchstart'].forEach(function (e) { c.addEventListener(e, start, { passive: false }); });
      ['mousemove', 'touchmove'].forEach(function (e) { c.addEventListener(e, move, { passive: false }); });
      ['mouseup', 'mouseleave', 'touchend', 'touchcancel'].forEach(function (e) { c.addEventListener(e, end); });
      window.sigClear = function () { ctx.clearRect(0, 0, c.width, c.height); used = false; };
      document.getElementById('sigForm').addEventListener('submit', function (ev) {
        if (!used) { ev.preventDefault(); alert('Please sign first.'); return; }
        document.getElementById('sigData').value = c.toDataURL('image/png');
      });
    })();
    </script>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if (setting('invoice_design', '1') === '2'): include __DIR__ . '/includes/invoice_card_d2.php'; else: ?>
<div class="no-tr inv-paper card inv-bill">
  <div class="inv-topbar"></div>
  <div class="inv-head2">
    <div class="inv-firm2">
      <?php if (!empty($sale['c_logo'])): ?><img src="<?= e($sale['c_logo']) ?>" alt="" style="max-height:50px;margin-bottom:6px"><br><?php else: ?>
      <div class="inv-logo"><span class="ak">AK</span><span class="computer">COMPUTER</span></div>
      <div class="inv-tagline">Smart Solutions, Better Future</div>
      <?php endif; ?>
      <div class="inv-contact"><?= e(trim(($sale['c_address'] ?? '') . ' ' . $sale['loc_name'] . ', ' . $sale['loc_city'])) ?></div>
      <?php if ($sale['c_phone']): ?><div class="inv-contact"><?= e($sale['c_phone']) ?></div><?php endif; ?>
      <?php if ($sale['is_gst'] && $sale['gstin']): ?><div class="inv-contact">GSTIN: <?= e($sale['gstin']) ?></div><?php endif; ?>
    </div>
    <div class="inv-box2">
      <div class="inv-box-title"><?= biz_on('gst_composition') ? 'BILL OF SUPPLY' : ($sale['is_gst'] ? 'TAX INVOICE' : 'INVOICE') ?></div>
      <div class="inv-box-rule"></div>
      <div class="inv-box-row"><span><?= e(bl('Invoice No.')) ?></span><span>: <?= e($sale['invoice_no']) ?></span></div>
      <div class="inv-box-row"><span><?= e(bl('Date')) ?></span><span>: <?= dmy($sale['sale_date']) ?></span></div>
      <?php if (setting('add_time_transactions', '1') === '1' && $sale['created_at']): ?>
      <div class="inv-box-row"><span><?= e(bl('Time')) ?></span><span>: <?= date('h:i A', strtotime($sale['created_at'])) ?></span></div>
      <?php endif; ?>
      <?php if ($sale['due_date']): ?><div class="inv-box-row"><span><?= e(bl('Due')) ?></span><span>: <?= dmy($sale['due_date']) ?></span></div><?php endif; ?>
      <div class="inv-seal">THANK YOU<br>FOR YOUR<br>BUSINESS</div>
    </div>
  </div>
  <?php if (biz_on('gst_composition')): ?><div style="font-size:11px;margin-top:8px">Composition taxable person, not eligible to collect tax on supplies.</div><?php endif; ?>
  <div class="mb" style="margin-top:26px">
    <div class="inv-billto-pill">BILL TO:</div>
    <div class="inv-billto-name"><?= e(bill_name($sale)) ?></div>
    <?php if ($sale['customer_mobile']): ?><div class="inv-contact"><?= e($sale['customer_mobile']) ?></div><?php endif; ?>
    <?php if (trim((string)$sale['notes']) !== ''): ?><div class="inv-contact"><strong>Note:</strong> <?= e($sale['notes']) ?></div><?php endif; ?>
    <?= $sale['party_gstin'] ? '<div class="muted">GSTIN: ' . e($sale['party_gstin']) . '</div>' : '' ?>
    <?= $sale['party_address'] ? '<div class="muted">' . e($sale['party_address']) . '</div>' : '' ?>
    <?php if (!empty($sale['delivery_address'])): ?>
    <div class="mt"><strong>DELIVER TO:</strong> <?= e($sale['delivery_address']) ?></div>
    <?php endif; ?>
  </div>
  <div class="table-wrap" style="box-shadow:none">
    <table class="inv-table inv-table2">
      <thead><tr><th>#</th><th><?= e(bl('Item Description')) ?></th><?php if ($sale['is_gst']): ?><th>HSN</th><?php endif; ?><th class="num"><?= e(bl('Qty')) ?></th><th class="num"><?= e(bl('Rate')) ?></th><?php if ($sale['is_gst']): ?><th class="num">GST%</th><?php endif; ?><th class="num"><?= e(bl('Amount')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($items as $n => $it): ?>
        <tr>
          <td><?= $n + 1 ?></td>
          <td><?= e($it['name']) ?><?= $it['serials'] ? '<br><small>SN: ' . e($it['serials']) . '</small>' : '' ?>
            <?php $liLoc = (int)($it['location_id'] ?? 0);
                  if ($liLoc && $liLoc !== (int)$sale['location_id'] && isset($locNames[$liLoc])): // line came from the other godown - staff-screen note, never printed ?>
            <br><small class="muted no-print">📍 Stock: <?= e($locNames[$liLoc]) ?></small><?php endif; ?>
            <?php if (!empty($it['description'])): ?><br><small class="muted"><?= e($it['description']) ?></small><?php endif; ?>
            <?php if (!empty($it['custom_data'])): $cd = json_decode($it['custom_data'], true) ?: [];
                  foreach ($cd as $cfLabel => $cfVal): if (trim((string)$cfVal) === '') continue;
                      $cfPub = custom_field_printable($cfLabel); // internal-only points: staff screen only, never printed ?>
            <br><small class="muted<?= $cfPub ? '' : ' no-print' ?>"><?= $cfPub ? '' : '🔒 ' ?><?= e($cfLabel) ?>: <?= e($cfVal) ?></small>
            <?php endforeach; endif; ?>
          </td>
          <?php if ($sale['is_gst']): ?><td><?= e($it['hsn']) ?></td><?php endif; ?>
          <td class="num"><?= (float)$it['qty'] ?><?= !empty($it['free_qty']) && $it['free_qty'] > 0 ? ' <span class="badge badge-ok">+' . (float)$it['free_qty'] . ' free</span>' : '' ?> <?= e($it['unit']) ?></td>
          <td class="num"><?= money($it['price']) ?></td>
          <?php if ($sale['is_gst']): ?><td class="num"><?= (float)$it['tax_rate'] ?>%</td><?php endif; ?>
          <td class="num"><?= money($it['total']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php $bankAcc = default_bank_account(); $qrWeb = invoice_qr_web_path($sale); ?>
  <div class="inv-pay-totals">
    <div class="inv-pay-block">
      <?php if ($bankAcc): ?>
      <div class="inv-pay-pill">PAY VIA BANK TRANSFER:</div>
      <div class="inv-bank-box">
        <div><span>A/C Name</span><strong><?= e($bankAcc['account_name']) ?></strong></div>
        <div><span>A/C No.</span><strong><?= e($bankAcc['account_number']) ?></strong></div>
        <div><span>IFSC Code</span><strong><?= e($bankAcc['ifsc']) ?></strong></div>
        <?php if ($bankAcc['branch']): ?><div><span>Branch</span><strong><?= e($bankAcc['branch']) ?></strong></div><?php endif; ?>
      </div>
      <?php endif; ?>
      <?php if ($qrWeb): ?>
      <div class="inv-qr-row">
        <div><div class="inv-scan-label">Scan & Pay</div><img src="<?= e($qrWeb) ?>" alt="Scan to pay"></div>
        <div>
          <div class="inv-thankyou">Thank You!</div>
          <div class="inv-thankyou-note">We truly appreciate your business and look forward to serving you again.</div>
        </div>
      </div>
      <?php endif; ?>
    </div>
    <div class="inv-totals-block">
      <div class="inv-t-line"><span><?= e(bl('Subtotal')) ?></span><span>Rs <?= money($sale['subtotal']) ?></span></div>
      <?php if ($sale['discount'] > 0):
          $dLabel = (!empty($sale['discount_type']) && $sale['discount_type'] === 'percent' && $sale['discount_pct'] > 0)
              ? 'Discount (' . rtrim(rtrim(number_format($sale['discount_pct'], 2), '0'), '.') . '%)' : 'Discount'; ?>
      <div class="inv-t-line"><span><?= e($dLabel) ?></span><span>- Rs <?= money($sale['discount']) ?></span></div>
      <?php endif; ?>
      <?php if ($sale['is_gst']): ?>
      <div class="inv-t-line"><span>CGST</span><span>Rs <?= money($sale['tax_amount'] / 2) ?></span></div>
      <div class="inv-t-line"><span>SGST</span><span>Rs <?= money($sale['tax_amount'] / 2) ?></span></div>
      <?php endif; ?>
      <?php if ($sale['shipping'] > 0): ?>
      <div class="inv-t-line"><span><?= e(bl('Shipping')) ?></span><span>Rs <?= money($sale['shipping']) ?></span></div>
      <?php endif; ?>
      <?php if (!empty($sale['loyalty_points_used']) && $sale['loyalty_points_used'] > 0): ?>
      <div class="inv-t-line"><span>⭐ Points Discount</span><span>- Rs <?= money($sale['loyalty_discount']) ?></span></div>
      <?php endif; ?>
      <?php if (!empty($sale['adjustment']) && abs($sale['adjustment']) > 0.009): ?>
      <div class="inv-t-line"><span><?= e(bl('Adjustment')) ?></span><span><?= $sale['adjustment'] > 0 ? '' : '- ' ?>Rs <?= money(abs($sale['adjustment'])) ?></span></div>
      <?php endif; ?>
      <?php if (!empty($sale['round_off']) && abs($sale['round_off']) > 0.004): ?>
      <div class="inv-t-line"><span><?= e(bl('Round Off')) ?></span><span><?= $sale['round_off'] > 0 ? '' : '- ' ?>Rs <?= money(abs($sale['round_off'])) ?></span></div>
      <?php endif; ?>
      <div class="inv-total-bar"><span><?= e(bl('TOTAL')) ?></span><span>Rs <?= money($sale['total']) ?></span></div>
      <div class="inv-t-line"><span><?= e(bl('Paid')) ?> (<?= e(strtoupper($sale['payment_mode'])) ?>)</span><span>Rs <?= money($sale['paid']) ?></span></div>
      <?php if ($due > 0.009): ?>
      <div class="inv-balance-bar"><span><?= e(bl('BALANCE DUE')) ?></span><span>Rs <?= money($due) ?></span></div>
      <?php else: ?>
      <div class="inv-paid-bar"><?= e(bl('PAID IN FULL')) ?></div>
      <?php endif; ?>
      <div class="inv-words" style="font-size:11px;color:#555;margin-top:4px"><?= e(amount_in_words($sale['total'])) ?></div>
    </div>
  </div>

  <?php if ($sale['is_gst'] && $sale['tax_amount'] > 0):
      $slabs = [];
      foreach ($items as $it) {
          $tr = (float)$it['tax_rate'];
          if (!isset($slabs[$tr])) $slabs[$tr] = 0;
          $slabs[$tr] += (float)$it['total'];
      }
      ksort($slabs); ?>
  <div class="table-wrap mt" style="box-shadow:none">
    <table class="table-sm inv-table">
      <thead><tr><th>GST Slab</th><th class="num">Taxable (Rs)</th><th class="num">CGST</th><th class="num">SGST</th><th class="num">Total Tax (Rs)</th></tr></thead>
      <tbody><?php foreach ($slabs as $tr => $tv): if ($tr <= 0) continue; $tx = $tv * $tr / 100; ?>
        <tr><td><?= $tr ?>%</td><td class="num"><?= money($tv) ?></td>
        <td class="num"><?= ($tr / 2) ?>% = <?= money($tx / 2) ?></td>
        <td class="num"><?= ($tr / 2) ?>% = <?= money($tx / 2) ?></td>
        <td class="num"><?= money($tx) ?></td></tr>
      <?php endforeach; ?></tbody>
    </table>
  </div>
  <?php endif; ?>

  <?php if ($sale['c_terms']): ?><p class="muted mt" style="font-size:11.5px"><strong>Terms & Conditions:</strong><br><?= nl2br(e($sale['c_terms'])) ?></p><?php endif; ?>

  <div class="inv-sig-row2">
    <div class="inv-sig-line"><?php $sigFile = !empty($sale['signature']) ? up_dir('signatures') . '/' . basename($sale['signature']) : '';
                if ($sigFile && is_file($sigFile)): ?><img src="<?= e(base_url(up_rel('signatures') . '/' . $sale['signature'])) ?>" alt="" style="max-height:52px;display:block;margin:0 auto 2px"><?php endif; ?>Receiver's Signature</div>
    <div class="inv-stamp"><div class="inv-stamp-text"><?= e(bill_stamp_name()) ?><br>* THANK YOU *<br><?= e(strtoupper($sale['loc_city'])) ?></div></div>
    <div class="inv-sig-line">For <?= e($sale['company_name']) ?><br><?= e(bl('Authorised Signatory')) ?></div>
  </div>
  <div class="inv-footer-bar">
    <div>
      <strong>Stay Connected</strong>
      <div class="inv-social-icons"><span>f</span><span>IG</span><span>W</span><span>YT</span></div>
    </div>
    <?php if ($sale['c_phone']): ?><div style="text-align:center"><strong>For Support</strong><?= e($sale['c_phone']) ?></div><?php endif; ?>
    <?php if (bill_deal_in()): ?><div style="text-align:right"><strong>We Deal In:</strong><?= e(implode(' . ', bill_deal_in())) ?></div><?php endif; ?>
  </div>
  <div class="inv-bottom-strip">This is a computer generated invoice.<?= powered_by_line() !== '' ? ' · ' . e(powered_by_line()) : '' ?></div>
  <p class="muted mt" style="font-size:11px">Billed by: <?= e($sale['staff_name']) ?></p>
  <?php if (!$public): ?><div class="no-print" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin:8px 0"><button type="button" class="btn btn-sm btn-outline" data-say="<?= e(say_text('bill', $sale['invoice_no'], $sale['total'], $sale['paid'], max(0, $due))) ?>">🔊 Read aloud</button>
    <a class="btn btn-sm btn-outline" href="receipt.php?id=<?= (int)$sale['id'] ?>">🧾 Small receipt / Bluetooth</a>
    <form method="post" style="display:inline-flex;gap:4px" class="no-print"><?= csrf_field() ?><input type="hidden" name="do" value="email_bill">
      <input type="email" name="to" placeholder="customer@email" value="<?= e($sale['party_email'] ?? '') ?>" style="max-width:190px;padding:4px 8px" required><button class="btn btn-sm btn-outline">📧 E-mail bill</button></form>
    <?php if (setting('shiprocket_email', '') !== '' && !$sale['is_cancelled']): ?><a class="btn btn-sm btn-outline" href="shipping.php?sale=<?= (int)$sale['id'] ?>">📦 Ship by courier</a><?php endif; ?></div>
  <?php if (can('deliveries.assign') && !$sale['is_cancelled']):
      try { $dlv = row('SELECT d.status, us.name FROM deliveries d LEFT JOIN users us ON us.id = d.assigned_to WHERE d.sale_id = ? ORDER BY d.id DESC LIMIT 1', [$sale['id']]); } catch (Exception $e) { $dlv = null; } ?>
  <form method="post" action="delivery.php" class="no-print" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin:6px 0"><?= csrf_field() ?><input type="hidden" name="do" value="assign"><input type="hidden" name="sale_id" value="<?= (int)$sale['id'] ?>">
    🚚 <?= $dlv ? 'Delivery: <b>' . e($dlv['status']) . '</b>' . ($dlv['name'] ? ' (' . e($dlv['name']) . ')' : '') . ' · ' : '' ?>
    <select name="assigned_to"><?php foreach (all('SELECT id, name FROM users WHERE is_active = 1 ORDER BY name') as $dl): ?><option value="<?= (int)$dl['id'] ?>"><?= e($dl['name']) ?></option><?php endforeach; ?></select>
    <input type="text" name="address" placeholder="Address" value="<?= e($sale['delivery_address'] ?? '') ?>" style="max-width:220px">
    <button class="btn btn-sm btn-outline" type="submit"><?= $dlv ? 'Send again' : 'Send for delivery' ?></button></form>
  <?php endif; endif; ?>
  <?php if (!empty($sale['prescription']) && !$public): ?><p class="no-print"><a class="btn btn-sm btn-outline" target="_blank" href="sale_view.php?id=<?= (int)$sale['id'] ?>&amp;rx=1">📄 Prescription</a></p><?php endif; ?>
</div>
<?php endif; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>
