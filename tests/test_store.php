<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); die('CLI only'); }
// ============================================================================
//  ONLINE STORE (28-11-2026 redesign) - the order products are shown in comes
//  from real sales, never from how many pieces are lying on the shelf; the
//  admin's pin wins; search forgives a typo and knows other words; nothing
//  shown to a customer is invented (no discount without a real MRP, no
//  sample "customer" reviews, no buying price in the public index).
// ============================================================================
require_once __DIR__ . '/../includes/store_ui.php';
require_once __DIR__ . '/../includes/sale_save.php';
t_group('Online store: smart product order');
$u = row('SELECT u.*, l.name location_name FROM users u JOIN locations l ON l.id = u.location_id ORDER BY u.id LIMIT 1'); $u['perms'] = ['*'];
$loc = (int)$u['location_id'];
$co = (int)val('SELECT id FROM companies ORDER BY id LIMIT 1');
$mk = function ($name, $price, $photo = 'uploads/x.jpg', $stock = 0, $extra = []) use ($loc) {
    q("INSERT INTO items (name, brand, model, selling_price, purchase_price, tax_rate, is_active, item_type, show_on_website, photo) VALUES (?, 'ST', '', ?, ?, 0, 1, 'product', 1, ?)",
      [$name, $price, round($price * .7, 2), $photo]);
    $id = (int)val('SELECT MAX(id) FROM items');
    if ($stock) adjust_stock($id, $loc, $stock, 'opening', null, 't');
    foreach ($extra as $k => $v) q("UPDATE items SET `$k` = ? WHERE id = ?", [$v, $id]);
    return $id;
};
$sold = $mk('ST Zeta HDMI Cable 1.5m', 150, 'uploads/a.jpg', 3);
$pile = $mk('ST Alpha Old Speaker', 900, 'uploads/b.jpg', 400);   // a big pile nobody buys
$nophoto = $mk('ST Beta Router', 1200, '', 5);
$sell = function ($id, $qty, $mobile) use ($u, $co, $loc) {
    $_POST = ['company_id' => $co, 'location_id' => $loc, 'sale_date' => today(), 'payment_mode' => 'cash', 'paid' => 0, 'customer_name' => 'ST', 'customer_mobile' => $mobile,
              'row_n' => [1], 'item_id' => [$id], 'qty' => [$qty], 'price' => [150], 'tax_rate' => [0]];
    sale_save_form($u); $_POST = [];
};
$sell($sold, 1, '9000000001'); $sell($sold, 1, '9000000002'); $sell($sold, 1, '9000000001');
$mine = array_values(array_filter(store_items(), fn($i) => in_array((int)$i['id'], [$sold, $pile, $nophoto], true)));
$order = array_map(fn($i) => (int)$i['id'], store_sort($mine));
t_eq('the product customers keep buying comes before a big pile nobody buys', array_search($sold, $order) < array_search($pile, $order), true);
t_eq('a product without a photo goes to the back', end($order), $nophoto);
q('UPDATE items SET web_priority = 1 WHERE id = ?', [$pile]);
$mine = array_map(fn($i) => (int)$i['id'] === $pile ? ['web_priority' => 1] + $i : $i, $mine);
t_eq('the admin\'s 📌 pin always comes first', (int)store_sort($mine)[0]['id'], $pile);
t_eq('no photo or no price = not pushed in the home page rows', [store_promotable(['selling_price' => 100, 'photo' => '', 'item_type' => 'product']), store_promotable(['selling_price' => 0, 'photo' => 'a.jpg', 'item_type' => 'product'])], [false, false]);

t_group('Online store: search');
$cam = ['name' => 'CP PLUS 2.4MP Dual Light Bullet CCTV Camera (CP-URC-TC24PL3C)', 'brand' => 'CP Plus', 'model' => 'CP-URC-TC24PL3C', 'barcode' => '8901', 'cat_name' => 'HD Camera', 'variant' => ''];
$kb = ['name' => 'HP KM260 Wireless Keyboard and Mouse Combo', 'brand' => 'HP', 'model' => 'KM260', 'barcode' => '', 'cat_name' => 'Keyboard', 'variant' => ''];
$hit = fn($q) => array_map(fn($x) => $x['model'], store_search([$cam, $kb], $q));
t_eq('a typo still finds it ("keybord", "camra")', [$hit('keybord'), $hit('camra')], [['KM260'], ['CP-URC-TC24PL3C']]);
t_eq('other words for the same thing ("security camera", "wireless mouse")', [$hit('security camera'), $hit('wireless mouse')], [['CP-URC-TC24PL3C'], ['KM260']]);
t_eq('Gujarati words work too (કેમેરા, માઉસ)', [$hit('કેમેરા'), $hit('માઉસ')], [['CP-URC-TC24PL3C'], ['KM260']]);
t_eq('the model number / SKU finds it, in any word order', [$hit('tc24pl3c'), $hit('8901'), $hit('combo hp')], [['CP-URC-TC24PL3C'], ['CP-URC-TC24PL3C'], ['KM260']]);
t_eq('an unrelated word finds nothing', $hit('toner'), []);

t_group('Online store: nothing invented');
t_eq('specs are read from the product name only', array_column(store_specs($cam), 1), ['2.4MP', 'Color Night']);
t_eq('a plain name gives no specs', store_specs(['name' => 'BNC PIN']), []);
t_eq('no MRP = no discount shown', store_mrp(['mrp' => null], 1599), [0, 0]);
t_eq('an MRP the shop typed above the price shows the real saving', store_mrp(['mrp' => 1999], 1599), [1999.0, 20]);
t_eq('an MRP at or below the price shows nothing', store_mrp(['mrp' => 1599], 1599), [0, 0]);
$idx = store_index(array_values(array_filter(store_items(), fn($i) => (int)$i['id'] === $sold)));
t_ok('the public search index carries no buying price or stock count', $idx && !array_intersect(array_keys($idx[0]), ['purchase_price', 'cost', 'qty', 'b2b_price']));
$catSrc = file_get_contents(__DIR__ . '/../catalog.php');
t_ok('no sample "customer" testimonials are written into the store', strpos($catSrc, 'Ramesh, Dwarka|') === false && strpos($catSrc, 'Hiren (hotel)') === false);
t_ok('home page reviews come only from approved customer reviews', strpos($catSrc, "FROM product_reviews r JOIN items i ON i.id = r.item_id\n                      WHERE r.status = 'approved'") !== false);
t_ok('the old "&amp;" banner text (shown as "&amp;" on the page) is gone', strpos($catSrc, 'computer &amp; CCTV shop') === false);
$pSrc = file_get_contents(__DIR__ . '/../product.php');
t_ok('product schema: out of stock is never marked in stock (it is BackOrder: ordered in for the buyer)', strpos($pSrc, "'availability' => \$sk === 'out' ? 'https://schema.org/BackOrder' : 'https://schema.org/InStock'") !== false);
t_ok('orders are still re-priced from the database, not the browser', strpos($catSrc, "// re-price from DB (never trust browser prices)") !== false);

t_group('Online store: conversion tracking (Google Analytics, Google Ads, Meta)');
$keep = ['ga4_id' => setting('ga4_id'), 'meta_pixel_id' => setting('meta_pixel_id'), 'gads_conv_id' => setting('gads_conv_id'), 'gads_conv_label' => setting('gads_conv_label'), 'meta_capi_token' => setting('meta_capi_token')];
foreach ($keep as $k => $v) set_setting($k, '');
t_eq('nothing saved = every one is off', [store_track_ids(), store_capi_ready()], [['ga' => '', 'aw' => '', 'al' => '', 'px' => ''], false]);
[$cl, $bad] = store_track_clean(['meta_pixel_id' => ' 123456789012345 ', 'gads_conv_id' => 'aw-123456789', 'gads_conv_label' => 'AbC-D_efG', 'meta_capi_token' => 'EAA' . str_repeat('x', 60)]);
t_eq('good IDs are kept (spaces and small letters are fine)', [$cl['meta_pixel_id'], $cl['gads_conv_id'], $cl['gads_conv_label'], strlen($cl['meta_capi_token']), $bad], ['123456789012345', 'AW-123456789', 'AbC-D_efG', 63, []]);
[$cl, $bad] = store_track_clean(['gads_conv_id' => 'AW-123456789/AbC-D_efG', 'gads_conv_label' => '']);
t_eq('Google\'s joined "AW-…/label" may be pasted in the ID box', [$cl['gads_conv_id'], $cl['gads_conv_label'], $bad], ['AW-123456789', 'AbC-D_efG', []]);
[$cl, $bad] = store_track_clean(['meta_pixel_id' => '<script>1', 'gads_conv_id' => 'G-ABC123', 'gads_conv_label' => 'a b', 'meta_capi_token' => 'short']);
t_eq('wrong ones are not saved, each with its own message; the saved token stays', [$cl, count($bad)], [['meta_pixel_id' => '', 'gads_conv_id' => '', 'gads_conv_label' => ''], 4]);
t_eq('an empty token box keeps the saved token; the tick box removes it', [array_key_exists('meta_capi_token', store_track_clean([])[0]), store_track_clean(['meta_capi_clear' => '1'])[0]['meta_capi_token']], [false, '']);
t_ok('Google Ads with only one of its two boxes says so', count(store_track_clean(['gads_conv_id' => 'AW-123456789'])[1]) === 1);
set_setting('gads_conv_id', 'AW-123456789');
t_eq('...and stays off', store_track_ids()['aw'], '');
set_setting('gads_conv_label', 'AbC-D_efG'); set_setting('meta_pixel_id', '123456789012345'); set_setting('meta_capi_token', 'EAASECRETTOKENSECRETTOKENSECRETTOKEN');
t_ok('the Meta token is stored encrypted like the other secrets', is_secret_setting('meta_capi_token') && strpos((string)val("SELECT value FROM settings WHERE name = 'meta_capi_token'"), 'EAASECRET') === false && setting('meta_capi_token') === 'EAASECRETTOKENSECRETTOKENSECRETTOKEN');
$ti = [store_track_item(['id' => 487, 'name' => 'Cam', 'brand' => 'CP', 'cat_name' => 'IP Camera'], 1450.5, 2), store_track_item(['id' => 9, 'name' => 'Pin'], 10)];
t_eq('the product id is the one in the catalog feed ("AK" + item id)', [$ti[0]['id'], strpos(file_get_contents(__DIR__ . '/../catalog_feed.php'), "<g:id>AK' . (int)\$it['id']") !== false], ['AK487', true]);
$pl = store_capi_payload(37, 'WEB-00037', $ti, 2911, '+91 98123 45678', ' Buyer@Example.COM ', 'Browser/1'); $ev = $pl['data'][0];
t_eq('Purchase from the server: same event id as the browser, INR, value, products', [$ev['event_name'], $ev['event_id'], $ev['action_source'], $ev['custom_data']['currency'], $ev['custom_data']['value'], $ev['custom_data']['content_type'], $ev['custom_data']['content_ids'], $ev['custom_data']['num_items']],
     ['Purchase', store_track_order_key(37), 'website', 'INR', 2911.0, 'product', ['AK487', 'AK9'], 3]);
t_eq('phone and e-mail go only as SHA-256 (91 + number; small letters, no spaces)', [$ev['user_data']['ph'][0], $ev['user_data']['em'][0]], [hash('sha256', '919812345678'), hash('sha256', 'buyer@example.com')]);
t_eq('...and nothing else about the customer: no name, address or IP', array_keys($ev['user_data']), ['ph', 'em', 'client_user_agent']);
t_ok('...the plain number and e-mail are nowhere in what is sent', !preg_match('/98123|12345678|example\.com/i', str_replace(base_url(''), '', json_encode($pl))));
$sent = [];
t_ok('sent to the pixel with the token; Meta\'s "1 received" = done', store_capi_send($pl, function ($u, $b) use (&$sent) { $sent = [$u, json_decode($b, true)]; return [200, '{"events_received":1}']; }) === true
     && preg_match('#/123456789012345/events$#', $sent[0]) && $sent[1]['access_token'] === setting('meta_capi_token'));
$lg = error_log_path(); $l0 = is_file($lg) ? file_get_contents($lg) : null;
t_eq('a refusal or a dead line is only logged, never thrown', [store_capi_send($pl, fn() => [400, '{"error":{"message":"bad token EAASECRETTOKENSECRETTOKENSECRETTOKEN"}}']), store_capi_send($pl, function () { throw new Exception('no network'); })], [false, false]);
clearstatcache(); $l1 = substr((string)file_get_contents($lg), strlen((string)$l0));
t_ok('...the log names the order, not the token or the customer', substr_count($l1, 'order-37 not sent') === 2 && strpos($l1, 'EAASECRET') === false && strpos($l1, '98123') === false, $l1);
if ($l0 === null) @unlink($lg); else file_put_contents($lg, $l0);
set_setting('meta_capi_token', '');
$called = false; store_capi_send($pl, function () use (&$called) { $called = true; return [200, '']; });
t_eq('no token saved = no call at all', [$called, store_capi_queue($pl)], [false, false]);
t_ok('the server call needs the visitor\'s "Accept", and starts only after the order is saved', strpos($catSrc = file_get_contents(__DIR__ . '/../catalog.php'), "if (post('ads_ok') === '1') store_capi_queue(") !== false && strpos($catSrc, 'store_capi_queue(') > strpos($catSrc, 'INSERT INTO web_orders'));
t_ok('the order page is opened by a redirect (a reload cannot order again) and reports the order only the first time', strpos($catSrc, "redirect('catalog.php?placed=1');") !== false && strpos($catSrc, "if (\$orderNew) store_track_event('purchase'") !== false && strpos($catSrc, "unset(\$_SESSION['akc_placed']['new']);") !== false);
$jsSrc = file_get_contents(__DIR__ . '/../assets/store.js');
t_ok('each step has its Google and Meta name', strpos($jsSrc, "{ view_item: 'ViewContent', add_to_cart: 'AddToCart', begin_checkout: 'InitiateCheckout', purchase: 'Purchase', generate_lead: 'Contact', search: 'Search' }") !== false);
t_ok('the browser purchase carries the order\'s event id for Meta, and the order number for Google', strpos($jsSrc, '{ eventID: ev.id }') !== false && substr_count($jsSrc, 'transaction_id') === 2);
$w0 = strpos($jsSrc, 'function waOrder()'); $w1 = strpos($jsSrc, "track('generate_lead', cartItems()", $w0);
t_ok('"Order on WhatsApp" reports the products only, never the message with the name and address', $w1 > $w0 && !preg_match('/track\([^;]*(msg|customer_name|mobile|address)/', $jsSrc));
ob_start(); store_tail('home'); $tl = ob_get_clean();
t_ok('the page gets the IDs from Settings (no ID is written in the code: other shops use the same files)', strpos($tl, '"px":"123456789012345"') !== false && strpos($tl, '"aw":"AW-123456789"') !== false && !preg_match('/AW-\d{6}|G-[A-Z0-9]{6}/', $jsSrc));
store_track_event('view_item', [$ti[0]], 1450.5); store_track_private(true); ob_start(); store_tail('home'); $tp = ob_get_clean(); store_track_private(false);
t_ok('account pages (login, address, orders) carry no events and no tracking', strpos($tp, '"ev":[]') !== false && strpos($tp, '"priv":true') !== false && strpos($jsSrc, 'if (A.priv) return;') !== false);
store_track_private(true); ob_start(); store_head('T', 'D', ''); $hp = ob_get_clean(); store_track_private(false); ob_start(); store_head('T', 'D', ''); $hn = ob_get_clean();
t_ok('...and their address is not passed on to the next page', strpos($hp, '<meta name="referrer" content="origin">') !== false && strpos($hn, 'name="referrer"') === false);
t_ok('the value reported is the products\' own, the courier charge goes in its own field', strpos($catSrc, "\$placed['total'] - (\$placed['ship_charge'] ?? 0)") !== false && strpos($catSrc, '$tracked, $goods, $mobile') !== false && strpos($jsSrc, 'g.shipping = ev.ship') !== false);
foreach ($keep as $k => $v) set_setting($k, $v);

t_group('Online store: the courier charge is added on the server, once per order');
$keepS = []; foreach (['store_ship_india', 'store_ship_charge', 'store_free_pins', 'razorpay_key_id', 'razorpay_key_secret', 'razorpay_webhook_secret'] as $k) $keepS[$k] = setting($k);
set_setting('store_ship_india', '1'); set_setting('store_ship_charge', '99'); set_setting('store_free_pins', '361335');
t_eq('home delivery: 1,450.50 + 99 = 1,549.50', store_order_money(1450.50, 'Home delivery'), [99.0, 1549.5]);
t_eq('shop pickup is free', store_order_money(1450.50, 'Shop pickup'), [0.0, 1450.5]);
t_eq('once per order, however many products', store_order_money(3 * 14.08 + 2 * 999, 'Home delivery'), [99.0, 2139.24]);
t_eq('paise add up without a stray fraction (0.1 + 0.2)', store_order_money(0.1 + 0.2, 'Home delivery'), [99.0, 99.3]);
t_eq('anything that is not pickup counts as delivery (a changed form cannot skip the charge)', store_order_money(100, 'free please'), [99.0, 199.0]);
t_eq('nothing in the order = no charge', store_order_money(0, 'Home delivery'), [0.0, 0.0]);
set_setting('store_ship_charge', '49.50');
t_eq('the charge is the one in Settings, paise too', store_order_money(100, 'Home delivery'), [49.5, 149.5]);
set_setting('store_ship_charge', '0');
t_eq('charge 0 = free delivery', store_order_money(100, 'Home delivery'), [0.0, 100.0]);
set_setting('store_ship_charge', '99'); set_setting('store_ship_india', '0');
t_eq('all-India delivery off = no charge, as before', store_order_money(100, 'Home delivery'), [0.0, 100.0]);
set_setting('store_ship_india', '1');
$catSrc = file_get_contents(__DIR__ . '/../catalog.php');
t_ok('the order is saved with the server\'s total and charge; nothing about money is read from the form', strpos($catSrc, '[$ship, $total] = store_order_money($goods, $fulfil, $pin);') < strpos($catSrc, 'INSERT INTO web_orders') && strpos($catSrc, 'store_order_extra($oid, $deliv + store_src());') !== false && !preg_match("/post\('(ship|total|price|ship_charge)'/", $catSrc));
t_ok('the shop\'s WhatsApp message has the courier line; a referral partner earns on the products only', strpos($catSrc, '$itemsTxt .= "$sl = $sa\\n";') !== false && strpos($catSrc, '$comm = round($goods *') !== false);
t_eq('AK Earn hears the amount of the products, not the courier', ak_earn_web_order(['id' => 1, 'order_no' => 'WEB-1', 'total' => 1549.5, 'ship_charge' => 99, 'items_json' => '[]', 'customer_name' => 'A', 'mobile' => '9812345678'])['amount'], 1450.5);
ob_start(); store_cart_sheet(); $cs = ob_get_clean(); ob_start(); store_tail('home'); $tl = ob_get_clean();
t_ok('the cart shows products, courier charge and total as separate lines', strpos($cs, 'data-ship-rows') !== false && strpos($cs, 'data-ship-amt') !== false && strpos($tl, '"ship":99') !== false);
$jsS = file_get_contents(__DIR__ . '/../assets/store.js');
t_ok('"Order on WhatsApp" writes the courier charge and the total with it', strpos($jsS, "'\\nCourier charge: ' + money(shipNow())") !== false && strpos($jsS, "money(tot + (shipNow() || 0))") !== false);

t_group('Online store: paying online - "paid" only from Razorpay\'s signed webhook');
$mkO = function ($total, $ship) { q("INSERT INTO web_orders (customer_name, mobile, address, notes, items_json, total, ship_charge) VALUES ('Pay Test','9812345678','x',?,?,?,?)", ['Home delivery · Pay: ' . STORE_PAY_ONLINE, json_encode([['id' => 1, 'name' => 'Cam', 'qty' => 1, 'price' => $total - $ship, 'total' => $total - $ship]]), $total, $ship]); $i = insert_id(); q('UPDATE web_orders SET order_no = ? WHERE id = ?', [doc_no('WEB', $i), $i]); return $i; };
$getO = fn($i) => row('SELECT * FROM web_orders WHERE id = ?', [$i]);
foreach (['razorpay_key_id' => 'rzp_test_1', 'razorpay_key_secret' => 'sec'] as $k => $v) set_setting($k, $v); set_setting('razorpay_webhook_secret', '');
ob_start(); store_cart_sheet(); $c0 = ob_get_clean(); set_setting('razorpay_webhook_secret', 'whsec'); ob_start(); store_cart_sheet(); $c1 = ob_get_clean();
t_eq('offered next to UPI and cash only when the webhook secret is saved too (else a payment could never be confirmed)', [strpos($c0, STORE_PAY_ONLINE) !== false, strpos($c1, '<option>' . STORE_PAY_ONLINE . '</option>') !== false, strpos($c1, '<option>UPI</option>') !== false, strpos($c1, '<option>Cash on delivery / at shop</option>') !== false], [false, true, true, true]);
$oid = $mkO(1549.5, 99); $reqs = []; $okHttp = function ($b) use (&$reqs) { $reqs[] = json_decode($b, true); return [200, '{"id":"order_T1"}']; };
t_eq('Razorpay is asked for the saved total in paise, courier included', [store_rzp_order($getO($oid), $okHttp), $reqs[0]['amount'], $reqs[0]['currency'], strlen($reqs[0]['receipt']) <= 40], [['order_T1', ''], 154950, 'INR', true]);
t_eq('a second tap uses the same Razorpay order (nobody pays twice)', [store_rzp_order($getO($oid), $okHttp)[0], count($reqs)], ['order_T1', 1]);
$oid2 = $mkO(500, 0); $n = 0;
t_eq('an account that refuses the capture field is asked again without it', [store_rzp_order($getO($oid2), function ($b) use (&$n) { return ++$n === 1 ? [400, '{}'] : [200, json_encode(['id' => isset(json_decode($b, true)['payment']) ? 'bad' : 'order_T2'])]; })[0], $n], ['order_T2', 2]);
$lg = error_log_path(); $l0 = is_file($lg) ? file_get_contents($lg) : null;
$oid3 = $mkO(700, 0); [$r3, $e3] = store_rzp_order($getO($oid3), fn() => [500, 'down']);
t_ok('Razorpay down: the order stays saved and the customer is told', $r3 === '' && strpos($e3, 'Your order is saved') !== false && $getO($oid3)['rzp_order_id'] === null);
t_eq('opening the payment does not mark anything paid', [$getO($oid)['paid_at'], store_order_paid_line($getO($oid))[0]], [null, 'wait']);
$pm = ['id' => 'pay_1', 'order_id' => 'order_T1', 'amount' => 154950, 'currency' => 'INR', 'status' => 'captured'];
t_eq('only authorised, not received yet = not paid', [store_rzp_paid(['status' => 'authorized', 'captured' => true] + $pm), $getO($oid)['paid_at']], ['not a received payment', null]);
t_eq('less money, or another currency = not paid', [store_rzp_paid(['amount' => 145050] + $pm), store_rzp_paid(['currency' => 'USD'] + $pm), $getO($oid)['paid_at']], ['amount does not match', 'amount does not match', null]);
t_eq('a payment of something else touches no order', store_rzp_paid(['order_id' => 'order_other'] + $pm), 'no matching web order');
t_eq('the right payment marks it paid, with the amount and Razorpay\'s id', [store_rzp_paid($pm), (float)$getO($oid)['paid_amount'], $getO($oid)['rzp_payment_id'], $getO($oid)['paid_at'] !== null, $getO($oid)['status']], ['ok', 1549.5, 'pay_1', true, 'new']);
t_eq('the same message again (Razorpay repeats them) changes nothing', store_rzp_paid($pm), 'already processed');
t_eq('a paid order cannot be opened for payment again', store_rzp_order($getO($oid), $okHttp)[0], '');
t_ok('the customer\'s page shows products, courier charge, total and "Paid online"', preg_match('/Cam × 1.*1,450\.50.*Courier charge.*99.*Total.*1,549\.50.*Paid online/s', strip_tags(store_order_lines_html($getO($oid)))) === 1);
if ($l0 === null) @unlink($lg); else file_put_contents($lg, $l0);
$whS = file_get_contents(__DIR__ . '/../razorpay_webhook.php'); $all = ''; foreach (glob(__DIR__ . '/../{*,includes/*}.php', GLOB_BRACE) as $f) if (!strpos($f, 'store_order.php')) $all .= file_get_contents($f);
t_ok('the signature is checked before the order is looked at, and no other page can mark an order paid', strpos($whS, 'hash_hmac(') < strpos($whS, 'store_rzp_paid(') && substr_count($all, 'store_rzp_paid(') === 1 && !preg_match('/web_orders SET[^"\']*paid_at/', $all));
t_ok('the site\'s headers let Razorpay\'s window take a payment, and nobody else', strpos(file_get_contents(__DIR__ . '/../.htaccess'), 'payment=(self \\"https://api.razorpay.com\\" \\"https://checkout.razorpay.com\\")') !== false);
foreach ($keepS as $k => $v) set_setting($k, $v);

t_group('Google Merchant feed: category, GTIN, condition');
require_once __DIR__ . '/../includes/google_feed.php';
t_eq('real barcodes pass (EAN-13, UPC-12, EAN-8, 14 digits, with spaces)', [gtin_valid('8901030865275') !== '' || gtin_valid('4006381333931') !== '', gtin_valid('4006381333931'), gtin_valid('036000291452'), gtin_valid('96385074'), gtin_valid('4006381 333931')], [true, '4006381333931', '036000291452', '96385074', '4006381333931']);
t_eq('others are left out: short, wrong check digit, in-shop (2…), coupon (99…), zeros, text', array_map('gtin_valid', ['123456', '4006381333932', '2000000000008', '9900000000004', '0000000000000', 'AK-487', '']), array_fill(0, 7, ''));
t_eq('Google\'s category follows the shop\'s category; the name decides where the category is mixed', [google_category_id('IP Camera', 'CP PLUS 2MP Bullet Camera'), google_category_id('IP Camera', 'RJ45 Waterproof Cap for Outdoor IP Camera Cable'), google_category_id('Branded Laptop', 'Lenovo L470'), google_category_id('Desktop Switch', 'TP-Link TL-SG108E Metal Casing'), google_category_id('Television', 'Android TV Stick 4K'), google_category_id('USB Wifi Adapter | Receiver', 'ABC WiFi Adapter')], [362, 5937, 328, 2455, 5276, 290]);
t_eq('nothing fits = left empty, never guessed', google_category_id('Utility', 'Money Bank Wooden'), '');
t_eq('used and refurbished are not sent as new', [google_condition('HP LaserJet M1005 (Old)'), google_condition('Dell Laptop Refurbished'), google_condition('Gold Series HDMI')], ['used', 'refurbished', 'new']);
$cfS = file_get_contents(__DIR__ . '/../catalog_feed.php');
t_ok('"no identifier" is said only when there is no brand, model or barcode', strpos($cfS, "\$brand . \$gtin . \$mpn === '' ? '<g:identifier_exists>no") !== false);

t_group('Online store: home page says where the shop is and where it delivers');
t_ok('all-India on: shop in the town, delivers all over India; off: as before', strpos($catSrc, "\$allIndia ? 'Technology Store in ' . shop_place() . ',' : 'Your Trusted'") !== false && strpos($catSrc, "'Delivering All Over India'") !== false && strpos($catSrc, "'All India delivery<br>by courier' : 'Fast delivery<br>in '") !== false);

t_group('Online store: free home delivery by PIN code (website and app, one rule)');
$keepS = []; foreach (['store_ship_india', 'store_ship_charge', 'store_free_pins'] as $k) $keepS[$k] = setting($k);
q("DELETE FROM settings WHERE name = 'store_free_pins'");
t_ok('nobody has saved it yet: Dwarka 361335 is free, and only for the owner\'s own shop', strpos(file_get_contents(__DIR__ . '/../includes/helpers.php'), "setting('store_free_pins', function_exists('tenant_active') && tenant_active() ? '' : '361335')") !== false);
set_setting('store_ship_india', '1'); set_setting('store_ship_charge', '99'); set_setting('store_free_pins', '361335');
t_eq('Dwarka: free; Rajkot, Okha and Delhi pay 99', [store_order_money(1000, 'Home delivery', '361335'), store_order_money(1000, 'Home delivery', '360001')[1], store_order_money(1000, 'Home delivery', '361350')[1], store_order_money(1000, 'Home delivery', '110075')[1]], [[0.0, 1000.0], 1099.0, 1099.0, 1099.0]);
t_eq('no PIN code, or a trick around it, pays', [store_order_money(1000, 'Home delivery', '')[0], store_order_money(1000, 'Home delivery', ' 361335')[0], store_order_money(1000, 'Home delivery', '3613350')[0]], [99.0, 99.0, 99.0]);
t_eq('the box in Settings: commas, spaces or lines; wrong ones and doubles are dropped', [store_free_pins("361335, 361350\n360001;361335 12345 0361335 1234567"), store_free_pins('')], [['361335', '361350', '360001'], []]);
set_setting('store_free_pins', '361335, 361350');
t_eq('a PIN code added in Settings is free at once', store_order_money(1000, 'Home delivery', '361350')[0], 0.0);
set_setting('store_free_pins', '');
t_eq('an empty box = nobody is free (it does not fall back to Dwarka)', store_order_money(1000, 'Home delivery', '361335')[0], 99.0);
set_setting('store_free_pins', '361335');
t_eq('the delivery line of an order: charge, free, and nothing for pickup or an old order', [store_ship_line(['ship_charge' => 99, 'pincode' => '360001']), store_ship_line(['ship_charge' => 0, 'pincode' => '361335']), store_ship_line(['ship_charge' => 0, 'pincode' => null])], [['Courier charge (PIN 360001)', '₹99.00'], ['Delivery (PIN 361335)', 'Free'], ['', '']]);
t_ok('the customer sees "Free" for Dwarka', preg_match('/Delivery \(PIN 361335\)\s*Free.*Total/s', strip_tags(store_order_lines_html(['items_json' => '[]', 'total' => 500, 'ship_charge' => 0, 'pincode' => '361335']))) === 1);
t_eq('the app: a new one sends the PIN code and the choice', [store_app_delivery(['fulfil' => 'Home delivery', 'pincode' => '360 001', 'address' => 'X']), store_app_delivery(['fulfil' => 'Shop pickup', 'pincode' => '360001', 'address' => ''])], [['Home delivery', '360001'], ['Shop pickup', '']]);
t_eq('...an older one: the PIN is read from the address, never the town\'s name (Delhi has a Dwarka too)', [store_app_delivery(['address' => 'Temple road, Dwarka 361335']), store_app_delivery(['address' => 'Dwarka - 361 335']), store_app_delivery(['address' => 'Sector 10, Dwarka, Delhi']), store_app_delivery(['address' => 'Call 9812345678'])], [['Home delivery', '361335'], ['Home delivery', '361335'], ['Home delivery', ''], ['Home delivery', '']]);
t_eq('...no address at all: nothing to courier, so no charge', store_order_money(500, ...store_app_delivery(['address' => ' ']))[0], 0.0);
$apiS = file_get_contents(__DIR__ . '/../api.php');
t_ok('a customer from another town does not find "Dwarka" already written in the address', strpos(file_get_contents(__DIR__ . '/../includes/store_ui.php'), "store_ship_india() ? '' : shop_city()") !== false);
t_ok('the app\'s order is priced by the same function, and the app is told the rule to show it', strpos($apiS, '[$ship, $total] = store_order_money($goods, $fulfil, $pin);') !== false && strpos($apiS, "'free_pins' => store_free_pins()") !== false && !preg_match("/\\\$b\['(ship|ship_charge|total|price)'\]/", $apiS));
t_ok('product page, FAQ and policy say the same rule', strpos(store_delivery_line('Dwarka'), 'courier charge Rs 99.00 per order, free for PIN code 361335') !== false && strpos(file_get_contents(__DIR__ . '/../shipping_policy.php'), "'Home delivery is free for PIN code'") !== false);
foreach ($keepS as $k => $v) set_setting($k, $v);

t_group('Website order -> new bill: filled in, not saved');
q("INSERT INTO items (name, selling_price, tax_rate, is_active, show_on_website) VALUES ('T-Bill Camera', 1450.50, 18, 1, 1)"); $bi = insert_id();
q("INSERT INTO parties (name, type, mobile, is_active) VALUES ('T-Bill Party', 'customer', '+91 98111 22233', 1)"); $bp = insert_id();
$cnt = fn() => [(int)val('SELECT COUNT(*) FROM sales'), (int)val('SELECT COUNT(*) FROM stock_ledger'), (int)val('SELECT COUNT(*) FROM payments')]; $c0 = $cnt();
$wo = ['order_no' => 'WEB-T7', 'customer_name' => 'Ramesh', 'mobile' => '9811122233', 'address' => '12 Street, Rajkot, 360001', 'ship_charge' => 99, 'total' => 3000,
       'items_json' => json_encode([['id' => $bi, 'name' => 'T-Bill Camera', 'qty' => 2, 'price' => 1450.50, 'total' => 2901], ['id' => 99999999, 'name' => 'Gone item', 'qty' => 1, 'price' => 5]])];
[$bs, $bl, $bo] = store_order_bill($wo, 1, 1);
t_eq('customer, saved party (by mobile), address and the order number', [$bs['customer_name'], $bs['customer_mobile'], $bs['party_id'], $bs['delivery_address'], $bs['notes']], ['Ramesh', '9811122233', $bp, '12 Street, Rajkot, 360001', 'Website order WEB-T7']);
t_eq('items at the price the customer saw, the courier charge in Shipping: the bill comes to the order\'s total', [count($bl), $bl[0]['price'], $bl[0]['qty'] * $bl[0]['price'] + $bs['shipping']], [1, 1450.5, 3000.0]);
t_eq('an item that is gone from Items is named, not dropped in silence', $bo, ['Gone item']);
t_eq('nothing was written: no bill, stock movement or payment', $cnt(), $c0);
$salS = file_get_contents(__DIR__ . '/../sales.php');
t_ok('it needs the right to see website orders, and the bill page only fills the form', strpos($salS, "(int)get('web_order') && can('weborders.view')") !== false && strpos($salS, "post('web_order')") === false);
t_eq('pickup leaves the delivery address empty', store_order_bill(['address' => 'Shop pickup', 'items_json' => '[]'] + $wo, 1, 1)[0]['delivery_address'], '');

t_group('Website order: which ad or link it came by');
$keepSes = $_SESSION['akc_src'] ?? null; $keepG = $_GET; $keepC = $_COOKIE; unset($_SESSION['akc_src'], $_COOKIE['akc_src']);
$_GET = ['utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'New Year CCTV', 'gclid' => 'Cj0KCQ-ab_1', 'other' => 'x'];
t_eq('the five are kept from the address, nothing else', store_src(), ['utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'New Year CCTV', 'gclid' => 'Cj0KCQ-ab_1']);
$_GET = ['id' => '5'];
t_eq('...still known on the next pages', store_src()['gclid'], 'Cj0KCQ-ab_1');
$_GET = ['fbclid' => 'IwAR0abc'];
t_eq('a newer click replaces the older one whole (no mixing of two ads)', store_src(), ['fbclid' => 'IwAR0abc']);
unset($_SESSION['akc_src']); $_GET = []; $_COOKIE['akc_src'] = json_encode(['utm_source' => 'facebook', 'evil' => '1']);
t_eq('back after some days: read from the device\'s cookie, cleaned again', store_src(), ['utm_source' => 'facebook']);
t_eq('rubbish does no harm: script tags, arrays, over-long click ids, a broken cookie', [store_src_clean(['utm_source' => '</script><b>x', 'utm_medium' => ['a'], 'gclid' => str_repeat('a', 300), 'fbclid' => 'a"b']), store_src_clean('x'), mb_strlen(store_src_clean(['utm_campaign' => str_repeat('અ', 400)])['utm_campaign'])], [['utm_source' => '/scriptbx'], [], 150]);
$_SESSION['akc_src'] = ['utm_source' => '</script><script>alert(1)</script>']; ob_start(); store_tail('home'); $tl = ob_get_clean();
t_ok('it can never break out of the page\'s script', strpos($tl, '<script>alert(1)') === false);
q("INSERT INTO web_orders (customer_name, mobile, items_json, total) VALUES ('Src', '9812345678', '[]', 1)"); $so = insert_id();
store_order_extra($so, ['ship_charge' => 0.0, 'pincode' => '', 'utm_source' => 'google', 'gclid' => 'abc', 'not_a_column' => 1]); $sr = row('SELECT * FROM web_orders WHERE id = ?', [$so]);
t_eq('saved on the order; a column that is not migrated yet is skipped, not an error', [$sr['utm_source'], $sr['gclid'], $sr['fbclid'], $sr['pincode']], ['google', 'abc', null, null]);
t_ok('an old category address keeps the ad\'s click id when it sends the visitor on', strpos(file_get_contents(__DIR__ . '/../category.php'), 'http_build_query(store_src_clean($_GET))') !== false);
t_ok('kept on the device only after "Accept"', ($pA = strpos($jsS, "'akc_src='")) > strpos($jsS, 'function load(ok)') && $pA < strpos($jsS, 'if (A.priv) return;'));
$_GET = $keepG; $_COOKIE = $keepC; if ($keepSes === null) unset($_SESSION['akc_src']); else $_SESSION['akc_src'] = $keepSes;

t_group('Items -> Products to Fix');
$dir = __DIR__ . '/../uploads'; $mk = function ($n, $w, $h) use ($dir) { $im = imagecreatetruecolor($w, $h); imagepng($im, "$dir/$n"); return "uploads/$n"; };
$pB = $mk('t_fix_big.png', 500, 500); $pS = $mk('t_fix_small.png', 900, 499); file_put_contents("$dir/t_fix_bad.png", 'x');
t_eq('photo: 500 x 500 is fine; 900 x 499, none, broken and missing are not', [photo_fault($pB), photo_fault($pS), photo_fault(''), photo_fault('uploads/t_fix_bad.png') !== '', photo_fault('uploads/nope.png') !== ''], ['', '900 × 499 pixels', 'No photo', true, true]);
$it = fn($id, $p, $pr, $b) => ['id' => $id, 'name' => "P$id", 'photo' => $p, 'selling_price' => $pr, 'barcode' => $b];
$fx = product_faults([$it(1, $pB, 10, '4006381333931'), $it(2, $pS, 0, ''), $it(3, $pB, 5, '123456'), $it(4, $pB, 5, '4006381333932'), $it(5, $pB, 5, 'AK000005')]);
t_eq('each product is in the lists it belongs to, wrong barcodes before missing ones', [array_map(fn($x) => $x[0]['id'], $fx['photo']), array_map(fn($x) => $x[0]['id'], $fx['price']), array_map(fn($x) => $x[0]['id'], $fx['barcode'])], [[2], [2], [3, 4, 5, 2]]);
t_eq('the same real barcode on two products is wrong on both', count(product_faults([$it(1, $pB, 1, '4006381333931'), $it(2, $pB, 1, '4006381 333931')])['barcode']), 2);
foreach (['t_fix_big.png', 't_fix_small.png', 't_fix_bad.png'] as $f) @unlink("$dir/$f");
$pcS = file_get_contents(__DIR__ . '/../products_check.php');
t_ok('the page needs the right to edit items, and changes nothing itself', strpos($pcS, "require_perm('items.edit');") !== false && !preg_match('/\bq\(|UPDATE|INSERT|DELETE/', $pcS));
