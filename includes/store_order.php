<?php
// An online store order: what it costs with the courier, and paying for it on
// the site with Razorpay. Used by catalog.php, the cart sheet, web_orders.php
// and razorpay_webhook.php.
//
// The browser is never believed: prices and the courier charge are worked out
// here, and an order becomes "paid" only when Razorpay's signed webhook says so.

const STORE_PAY_ONLINE = 'Pay online (card, UPI, net banking)';

/** [courier charge, total] for goods worth $goods. Home delivery pays the charge once per order, except to a free PIN code
 *  (Settings → Online Store); shop pickup is free. A PIN that is missing or not in the free list pays. */
function store_order_money($goods, $fulfil, $pin = '') {
    $goods = round((float)$goods, 2);
    $ship = $goods > 0 && $fulfil !== 'Shop pickup' && store_ship_india() && !in_array((string)$pin, store_free_pins(), true) ? (float)store_ship_charge() : 0.0;
    return [$ship, round($goods + $ship, 2)];
}

/** The delivery line of an order: [label, 'Free' or the amount]. ['', ''] = pickup, or an order from before the charge existed. */
function store_ship_line(array $o) {
    $pin = (string)($o['pincode'] ?? '');
    if ((float)($o['ship_charge'] ?? 0) > 0) return ['Courier charge' . ($pin !== '' ? " (PIN $pin)" : ''), '₹' . money($o['ship_charge'])];
    return $pin !== '' ? ["Delivery (PIN $pin)", 'Free'] : ['', ''];
}

/** Delivery or pickup, and the PIN code, of an order from the mobile app. App 4.3 sends both; an older one sends only an address, so
 *  the PIN is looked for in it - never the town's name: Delhi has a Dwarka too. No address at all = nothing to courier. */
function store_app_delivery(array $b) {
    $addr = trim((string)($b['address'] ?? ''));
    $pin = preg_replace('/\D/', '', (string)($b['pincode'] ?? ''));
    if (!preg_match('/^[1-9]\d{5}$/', $pin)) $pin = preg_match_all('/(?<!\d)[1-9]\d{2}\s?\d{3}(?!\d)/', $addr, $m) ? preg_replace('/\s/', '', end($m[0])) : '';
    $pick = isset($b['fulfil']) ? $b['fulfil'] === 'Shop pickup' : $addr === '';
    return [$pick ? 'Shop pickup' : 'Home delivery', $pick ? '' : $pin];
}

/** Is this column in web_orders yet? (between Update and Migrate the store must keep taking orders) */
function store_order_has($col) {
    static $cols = null;
    if ($cols === null) $cols = array_column(all('SHOW COLUMNS FROM web_orders'), 'Field');
    return in_array($col, $cols, true);
}

/** Write the newer columns of an order just saved; the ones not migrated yet are left out. */
function store_order_extra($id, array $vals) {
    $vals = array_filter($vals, fn($v, $k) => $v !== null && $v !== '' && store_order_has($k), ARRAY_FILTER_USE_BOTH);
    if ($vals) q('UPDATE web_orders SET ' . implode(' = ?, ', array_keys($vals)) . ' = ? WHERE id = ?', array_merge(array_values($vals), [$id]));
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
    [$sl, $sa] = store_ship_line($o);
    if ($sl !== '') $h .= str_replace('₹0.00</b>', "$sa</b>", $line($sl, $o['ship_charge']));
    [$k, $t] = store_order_paid_line($o);
    return $h . '<div class="tot"><span>Total</span><span>₹' . money($o['total']) . '</span></div>' . ($k ? '<p class="note ' . ($k === 'ok' ? 'ok' : 'info') . '">' . e($t) . '</p>' : '');
}

/** Online payment is offered only when it can also be confirmed: both keys AND the webhook secret are saved (Settings → Invoice / Bill). */
function store_rzp_ready() {
    return setting('razorpay_key_id') != '' && setting('razorpay_key_secret') != '' && setting('razorpay_webhook_secret') != '' && store_order_has('paid_at');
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
    if (!store_order_has('paid_at')) return 'ignored';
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

/** A website order as a new bill for sales.php to show: [bill, lines, names left out]. Only the boxes are filled; nothing is written.
 *  The prices are the order's own (what the customer saw), and the delivery charge goes in the bill's Shipping box. */
function store_order_bill(array $o, $companyId, $locationId) {
    $lines = []; $out = [];
    foreach (json_decode((string)$o['items_json'], true) ?: [] as $l) {
        $it = row('SELECT id, name, tax_rate, item_type, serial_tracked, purchase_price FROM items WHERE id = ? AND is_active = 1', [(int)($l['id'] ?? 0)]);
        if (!$it) { $out[] = (string)($l['name'] ?? '?'); continue; }
        $lines[] = ['item_id' => $it['id'], 'name' => $it['name'], 'qty' => (float)($l['qty'] ?? 1), 'price' => (float)($l['price'] ?? 0), 'tax_rate' => $it['tax_rate'],
                    'serial_tracked' => $it['serial_tracked'], 'item_type' => $it['item_type'], 'cost_price' => $it['purchase_price'], 'serials' => null, 'custom_data' => null];
    }
    $p = party_by_mobile($o['mobile']);
    $addr = in_array((string)$o['address'], ['', 'Shop pickup'], true) ? '' : (string)$o['address'];
    return [['company_id' => $companyId, 'location_id' => $locationId, 'price_type' => 'retail', 'credit_days' => 0, 'due_date' => '',
             'party_id' => $p && $p['is_active'] ? (int)$p['id'] : 0, 'customer_name' => $o['customer_name'], 'customer_mobile' => $o['mobile'], 'sale_date' => today(),
             'discount_type' => 'amount', 'discount' => 0, 'discount_pct' => 0, 'shipping' => (float)($o['ship_charge'] ?? 0),
             'delivery_address' => mb_substr($addr, 0, 250), 'notes' => 'Website order ' . $o['order_no']], $lines, $out];
}

/** Bills already made from website orders: ['WEB-00070' => ['id', 'invoice_no']], by the order number in the bill's note. */
function store_order_bills() {
    $by = [];
    foreach (all("SELECT id, invoice_no, notes FROM sales WHERE is_cancelled = 0 AND notes LIKE '%Website order %' ORDER BY id") as $s)
        if (preg_match_all('/Website order ([A-Z0-9\/-]+)/', $s['notes'], $m)) foreach ($m[1] as $no) $by[$no] = $s;
    return $by;
}
