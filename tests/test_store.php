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
t_ok('product schema: out of stock is never marked in stock', strpos($pSrc, "'availability' => \$sk === 'out' ? 'https://schema.org/OutOfStock' : 'https://schema.org/InStock'") !== false);
t_ok('orders are still re-priced from the database, not the browser', strpos($catSrc, "// re-price from DB (never trust browser prices)") !== false);

t_group('Online store: the courier charge is added on the server, once per order');
$keepS = []; foreach (['store_ship_india', 'store_ship_charge', 'razorpay_key_id', 'razorpay_key_secret', 'razorpay_webhook_secret'] as $k) $keepS[$k] = setting($k);
set_setting('store_ship_india', '1'); set_setting('store_ship_charge', '99');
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
t_ok('the order is saved with the server\'s total and charge; nothing about money is read from the form', strpos($catSrc, '[$ship, $total] = store_order_money($goods, $fulfil);') < strpos($catSrc, 'INSERT INTO web_orders') && strpos($catSrc, "SET ship_charge = ? WHERE id = ?', [\$ship, \$oid]") !== false && !preg_match("/post\('(ship|total|price|ship_charge)'/", $catSrc));
t_ok('the shop\'s WhatsApp message has the courier line; a referral partner earns on the products only', strpos($catSrc, "'Courier charge = ₹' . money(\$ship)") !== false && strpos($catSrc, '$comm = round($goods *') !== false);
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
t_ok('all-India on: shop in the town, delivers all over India; off: as before', strpos($catSrc, "\$allIndia ? \"Technology Store in \$heroCity,\" : 'Your Trusted'") !== false && strpos($catSrc, "'Delivering All Over India'") !== false && strpos($catSrc, "'All India delivery<br>by courier' : 'Fast delivery<br>in '") !== false);
