<?php
// Inbound Razorpay webhook. Subscribe "payment_link.paid" (bills) and
// "order.paid" (online store orders) to this URL under
// Razorpay Dashboard > Settings > Webhooks (using the secret configured in
// Settings > Invoice) so a bill auto-marks paid the moment a customer
// actually pays through the online payment link - previously the app only
// ever generated the link and had no way to learn whether it was paid (see
// razorpay_payment_link() in includes/helpers.php), so staff had to
// remember to record the payment manually.
require_once __DIR__ . '/includes/init.php';

$raw = file_get_contents('php://input');
$sig = $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '';
$secret = setting('razorpay_webhook_secret');

// Always answer 200 quickly (once the signature is valid) so Razorpay
// doesn't keep retrying over something on our end; a bad/missing signature
// is rejected outright since it can't be trusted either way.
http_response_code(200);
header('Content-Type: text/plain');

if (!$secret || !$sig || !hash_equals(hash_hmac('sha256', $raw, $secret), $sig)) {
    log_activity('razorpay_webhook_reject', $secret ? 'bad signature' : 'webhook secret not configured');
    if (function_exists('app_error')) app_error('razorpay', $secret ? 'webhook rejected: bad signature' : 'webhook rejected: secret not configured', 'razorpay_webhook.php');
    exit('ignored');
}

$data = json_decode($raw, true);
$event = $data['event'] ?? '';
// An order from the online store, paid on the site (includes/store_order.php)
if ($event === 'order.paid' || $event === 'payment.captured') {
    require_once __DIR__ . '/includes/store_order.php';
    $pay = (array)($data['payload']['payment']['entity'] ?? []);
    $res = store_rzp_paid($pay);
    if ($res === 'ok' && strlen($wa = wa_normalize_number(setting('wa_shop_number'))) >= 12) {
        $o = row('SELECT * FROM web_orders WHERE rzp_order_id = ?', [(string)$pay['order_id']]);
        try { send_whatsapp($wa, "💳 *Paid online* — {$o['order_no']}\n₹" . money($o['paid_amount']) . " from {$o['customer_name']} ({$o['mobile']})\nRazorpay: {$o['rzp_payment_id']}"
            . ($o['status'] === 'cancelled' ? "\n⚠️ This order was CANCELLED - refund it in Razorpay." : '')); } catch (Throwable $e) {}
    }
    exit($res);
}
if ($event !== 'payment_link.paid') exit('ignored (event: ' . $event . ')');

$linkId = $data['payload']['payment_link']['entity']['id'] ?? '';
// A shop paying for its plan (the owner's own Razorpay, the owner's address)
$refId = (string)($data['payload']['payment_link']['entity']['reference_id'] ?? '');
if (strncmp($refId, 'PLT-', 4) === 0 && !tenant_active()) {
    $res = platform_payment_paid($refId, (string)($data['payload']['payment']['entity']['id'] ?? ''),
                                 (float)($data['payload']['payment']['entity']['amount'] ?? 0));
    // AK Earn: only the delivery that really marked it paid reports it
    if ($res === 'ok') ak_earn_plan_paid($refId);
    exit($res);
}
$payId = $data['payload']['payment']['entity']['id'] ?? '';
$payAmountPaise = (float)($data['payload']['payment']['entity']['amount'] ?? 0);
if (!$linkId || !$payId) exit('malformed payload');

$sale = row('SELECT * FROM sales WHERE razorpay_link_id = ? AND is_cancelled = 0', [$linkId]);
if (!$sale) { log_activity('razorpay_webhook_nomatch', $linkId); exit('no matching sale'); }

// Idempotency: Razorpay retries webhooks on any non-2xx/timeout, so a retry
// of an already-applied event must not double-credit the payment.
$already = row("SELECT id FROM payments WHERE ref_type = 'sale' AND ref_id = ? AND notes LIKE ?", [$sale['id'], '%' . $payId . '%']);
if ($already) exit('already processed');

$amt = min($payAmountPaise / 100, $sale['total'] - $sale['paid']);
if ($amt > 0.009) {
    q('UPDATE sales SET paid = paid + ?, status = ? WHERE id = ?',
      [$amt, payment_status($sale['total'], $sale['paid'] + $amt), $sale['id']]);
    q("INSERT INTO payments (party_id, direction, amount, mode, ref_type, ref_id, pay_date, notes, created_by) VALUES (?,?,?,?,?,?,?,?,?)",
      [$sale['party_id'] ?: null, 'in', $amt, 'online', 'sale', $sale['id'], today(), 'Razorpay auto-reconciled (' . $payId . ')', $sale['created_by']]);
    log_activity('razorpay_webhook_paid', $sale['invoice_no'] . ' amount ' . $amt);
    fire_webhook('payment.recorded', ['sale_id' => $sale['id'], 'invoice_no' => $sale['invoice_no'], 'amount' => $amt, 'source' => 'razorpay']);
}
echo 'ok';
