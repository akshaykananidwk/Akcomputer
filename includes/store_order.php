<?php
// An online store order: what it costs with the courier, and paying for it on
// the site with Razorpay. Used by catalog.php, the cart sheet, web_orders.php
// and razorpay_webhook.php.
//
// The browser is never believed: prices and the courier charge are worked out
// here, and an order becomes "paid" only when Razorpay's signed webhook says so.

const STORE_PAY_ONLINE = 'Pay online (card, UPI, net banking)';

/** [courier charge, total] for goods worth $goods. Home delivery pays the courier charge once per order; shop pickup is free. */
function store_order_money($goods, $fulfil) {
    $goods = round((float)$goods, 2);
    $ship = $goods > 0 && $fulfil !== 'Shop pickup' && store_ship_india() ? (float)store_ship_charge() : 0.0;
    return [$ship, round($goods + $ship, 2)];
}

/** Are the v108 columns there? (between Update and Migrate the store must keep taking orders) */
function store_order_v108() {
    static $ok = null;
    if ($ok === null) { try { q('SELECT ship_charge, rzp_order_id, paid_at FROM web_orders LIMIT 1'); $ok = true; } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

/** The payment line of an order: ['ok'|'wait'|'', text]. '' = not an online payment. */
function store_order_paid_line(array $o) {
    if (!empty($o['paid_at'])) return ['ok', 'Paid online ₹' . money($o['paid_amount']) . ' · ' . dmyt($o['paid_at'])];
    if (!empty($o['rzp_order_id']) || strpos((string)($o['notes'] ?? ''), STORE_PAY_ONLINE) !== false) return ['wait', 'Online payment not received yet'];
    return ['', ''];
}

/** The products, the courier charge, the total and the payment of an order, for the customer's pages. */
function store_order_lines_html(array $o) {
    $line = fn($l, $amt) => '<div class="cl" style="grid-template-columns:1fr auto;padding:8px 0"><span class="n">' . e($l) . '</span><b>₹' . money($amt) . '</b></div>';
    $h = '';
    foreach (json_decode((string)$o['items_json'], true) ?: [] as $i) $h .= $line(($i['name'] ?? '') . ' × ' . (int)($i['qty'] ?? 1), $i['total'] ?? (float)($i['price'] ?? 0) * (int)($i['qty'] ?? 1));
    if ((float)($o['ship_charge'] ?? 0) > 0) $h .= $line('Courier charge', $o['ship_charge']);
    [$k, $t] = store_order_paid_line($o);
    return $h . '<div class="tot"><span>Total</span><span>₹' . money($o['total']) . '</span></div>' . ($k ? '<p class="note ' . ($k === 'ok' ? 'ok' : 'info') . '">' . e($t) . '</p>' : '');
}

/** Online payment is offered only when it can also be confirmed: both keys AND the webhook secret are saved (Settings → Invoice / Bill). */
function store_rzp_ready() {
    return setting('razorpay_key_id') != '' && setting('razorpay_key_secret') != '' && setting('razorpay_webhook_secret') != '' && store_order_v108();
}

/** The Razorpay order for a saved web order, made once. Returns [razorpay order id or '', error]. $http replaces the network in the tests. */
function store_rzp_order(array $o, $http = null) {
    if (!store_rzp_ready() || $o['status'] === 'cancelled' || !empty($o['paid_at']) || (float)$o['total'] < 1) return ['', 'This order cannot be paid online.'];
    if (!empty($o['rzp_order_id'])) return [$o['rzp_order_id'], ''];   // the same one again: Razorpay lets it be tried until it is paid, and only once
    $http = $http ?: function ($body) {
        $ch = curl_init((defined('RAZORPAY_API_URL') ? RAZORPAY_API_URL : 'https://api.razorpay.com/v1') . '/orders');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 12, CURLOPT_USERPWD => setting('razorpay_key_id') . ':' . setting('razorpay_key_secret'),
                                CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => $body]);
        $r = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        return [$code, (string)$r];
    };
    $req = ['amount' => (int)round($o['total'] * 100), 'currency' => 'INR', 'receipt' => $o['order_no'] . '-' . time(),   // a receipt may be used only once
            'notes' => ['web_order' => $o['order_no']]];
    // ask for the money to be taken at once; an account that does not accept the field uses its Dashboard capture setting
    [$code, $res] = $http(json_encode($req + ['payment' => ['capture' => 'automatic']]));
    if ($code === 400) [$code, $res] = $http(json_encode($req));
    $j = json_decode($res, true);
    if ($code < 200 || $code >= 300 || empty($j['id'])) {
        app_error('razorpay', 'online payment for ' . $o['order_no'] . " could not be opened (HTTP $code) " . mb_substr((string)($j['error']['description'] ?? ''), 0, 200), 'store_order.php', false);
        return ['', 'Online payment could not be opened just now. Your order is saved — try again, or pay when we call you.'];
    }
    q('UPDATE web_orders SET rzp_order_id = ? WHERE id = ? AND rzp_order_id IS NULL', [$j['id'], $o['id']]);
    return [(string)val('SELECT rzp_order_id FROM web_orders WHERE id = ?', [$o['id']]), ''];   // two taps at once: both get the one that was kept
}

/** The payment in a webhook whose signature razorpay_webhook.php has checked: mark its order paid, once. Nothing else in the app does this. */
function store_rzp_paid(array $p) {
    if (!store_order_v108()) return 'ignored';
    if (($p['status'] ?? '') !== 'captured' || empty($p['id']) || empty($p['order_id'])) return 'not a received payment';
    $o = row('SELECT * FROM web_orders WHERE rzp_order_id = ?', [(string)$p['order_id']]);
    if (!$o) return 'no matching web order';   // a bill's payment link also sends these events
    if (($p['currency'] ?? '') !== 'INR' || (int)($p['amount'] ?? 0) < (int)round($o['total'] * 100)) {
        app_error('razorpay', $o['order_no'] . ' was NOT marked paid: Razorpay ' . $p['id'] . ' is for ' . ((int)($p['amount'] ?? 0) / 100) . ' ' . ($p['currency'] ?? '') . ', the order is Rs ' . $o['total'], 'razorpay_webhook.php');
        return 'amount does not match';
    }
    if (!q('UPDATE web_orders SET paid_at = NOW(), paid_amount = ?, rzp_payment_id = ? WHERE id = ? AND paid_at IS NULL', [$p['amount'] / 100, (string)$p['id'], $o['id']])->rowCount()) return 'already processed';
    log_activity('web_order_paid', $o['order_no'] . ' Rs ' . ($p['amount'] / 100) . ' ' . $p['id']);
    return 'ok';
}
