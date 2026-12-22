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
t_ok('product schema: out of stock is never marked in stock', strpos($pSrc, "'availability' => \$sk === 'out' ? 'https://schema.org/BackOrder' : 'https://schema.org/InStock'") !== false);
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
t_ok('the order page is opened by a redirect (a reload cannot order again) and reports the order only the first time', strpos($catSrc, "redirect('catalog.php?placed=1');") !== false && strpos($catSrc, "if (\$orderNew) store_track_event('purchase'") !== false && strpos($catSrc, "\$_SESSION['akc_placed'] = ['no' => \$orderOk];") !== false);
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
foreach ($keep as $k => $v) set_setting($k, $v);
