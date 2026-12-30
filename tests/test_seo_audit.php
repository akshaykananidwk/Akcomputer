<?php
// SEO audit (25 Dec 2026) fixes: one set of shop facts everywhere, one return rule,
// no Rs 0 prices in Google, services marked up as services, one address per page.
require_once __DIR__ . '/../includes/seo.php';
require_once __DIR__ . '/../includes/store_ui.php';
require_once __DIR__ . '/../includes/blog.php';

t_group('SEO audit: shop facts are the same everywhere');
$oldH = setting('store_hours', '');
set_setting('store_hours', 'Mo-Sa 09:00-20:00; Su 10:00-13:00');
t_eq('hours are read into rules', store_hours_rules(), [[['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'], '09:00', '20:00'], [['Su'], '10:00', '13:00']]);
t_eq('...and written for people', store_hours_text(), 'Monday to Saturday, 9:00 AM – 8:00 PM; Sunday, 10:00 AM – 1:00 PM');
$node = seo_store_node();
t_ok('the store block has one @id, the root url and both kinds of hours', $node['@id'] === base_url('') . '/#store' && $node['url'] === base_url('') . '/' && count($node['openingHoursSpecification']) === 2);
set_setting('store_hours', $oldH);
t_eq('phone numbers go to Google as +91', [phone_e164('09978123146'), phone_e164('99781 23146'), phone_e164('+91 99781 23146')], ['+919978123146', '+919978123146', '+919978123146']);
t_ok('the store block gives a PIN code and a map link', store_pincode() !== '' || tenant_active());
t_ok('seller, provider, author and publisher point at the store id', strpos(file_get_contents(__DIR__ . '/../product.php'), "'seller' => ['@id' => seo_store_id()]") !== false && strpos(file_get_contents(__DIR__ . '/../blog.php'), "'publisher' => seo_store_ref()") !== false);

t_group('SEO audit: one return rule, no Rs 0 in Google, services as services');
$ps = file_get_contents(__DIR__ . '/../product.php');
t_ok('product markup takes the return days from Settings, not a fixed 2', strpos($ps, "'merchantReturnDays' => \$rd") !== false && strpos($ps, "'merchantReturnDays' => 2") === false);
t_ok('a non-returnable kind says MerchantReturnNotPermitted', strpos($ps, 'MerchantReturnNotPermitted') !== false && store_no_return(['name' => '88A Black Toner Cartridge', 'cat_name' => '']) && !store_no_return(['name' => 'CP PLUS Camera', 'cat_name' => 'HD Camera']));
t_ok('a Rs 0 product has no offer and stays out of the index', strpos($ps, "if (\$priced) {") !== false && strpos($ps, "\$priced && !\$isSvc ? '' : 'noindex, follow'") !== false);
t_eq('labour charges and repairs are services', [store_is_service(['name' => 'Camera Fiting charge', 'cat_name' => 'Installation & AMC']), store_is_service(['name' => 'Service Charge', 'cat_name' => 'Repair & Service']), store_is_service(['name' => 'CP PLUS 2MP Camera', 'cat_name' => 'HD Camera'])], [true, true, false]);
t_ok('Terms say the same return days as the policy page', strpos(file_get_contents(__DIR__ . '/../terms.php'), 'store_return_days()') !== false);

t_group('SEO audit: one address per page');
t_ok('a main category links to its /c/ page', strpos(store_group_url('Laptop'), '/c/laptop') !== false);
$cs = file_get_contents(__DIR__ . '/../catalog.php');
t_ok('bare catalog.php / index.php and plain category filters are moved for good (301)', substr_count($cs, ', true, 301); exit;') >= 2);
t_ok('a noindexed filter view has no canonical to another page', strpos($cs, "if (\$robots !== '') \$canon = '';") !== false);
t_ok('a wrong product slug is moved to the real one', strpos($ps, "header('Location: ' . seo_product_url(\$it)") !== false);
$sm = file_get_contents(__DIR__ . '/../sitemap.php');
t_ok('sitemaps carry no priority / changefreq and no "today" lastmod', strpos($sm, "<priority>' .") === false && strpos($sm, '</priority>') === false && strpos($sm, "date('Y-m-d') . '</lastmod>") === false);
t_ok('automatic buying guides stay out of the index unless the owner turns them on', strpos(file_get_contents(__DIR__ . '/../blog.php'), "\$blogIdx ? '' : 'noindex, follow'") !== false);
t_ok('the DVR tip no longer says 1TB is 2-3 weeks', strpos(file_get_contents(__DIR__ . '/../includes/blog.php'), '2-3 weeks') === false);

t_group('SEO audit run 2: brand, part number, returns, accessories');
t_eq('no maker known = no brand (never the shop); a maker in the name is found', [store_brand(['name' => 'Mouse Pad Plain', 'brand' => '']), store_brand(['name' => 'LAPCARE UPS Battery 12V 7Ah', 'brand' => '']), store_brand(['name' => 'X', 'brand' => 'Dahua'])], ['', 'LAPCARE', 'Dahua']);
t_eq('part numbers only from the Model field, never a series or chip name', array_map(fn($m) => store_mpn(['model' => $m]), ['3200U', 'L470', 'B1', 'RTL8192EU', 'UTP INDORE', 'CP-UVR-0401E1V-I', '4ZB79A']), ['', '', '', '', '', 'CP-UVR-0401E1V-I', '4ZB79A']);
t_eq('an ink-tank printer can be returned; ink, toner and cut cable cannot', array_map(fn($n) => store_no_return(['name' => $n, 'cat_name' => '']), ['Canon PIXMA G2012 All-in-One Ink Tank Printer', 'Canon GI-790 Black Ink Bottle', '88A Toner Cartridge', 'Voltaic Copper Cable (MTR)', 'HDMI Cable 1.5M']), [false, true, true, true, false]);
t_ok('product markup never falls back to the shop name as brand', strpos($ps, "?: \$c['app']];") === false && strpos($ps, 'store_brand($it)') !== false);
t_ok('labour charges are noindexed and show no courier or return text', strpos($ps, "if (\$isSvc): ?>    <details") !== false);
$bs = file_get_contents(__DIR__ . '/../blog.php');
t_ok('automatic per-product guides go to the product page (301) while they are switched off', strpos($bs, "if (!\$blogIdx && \$_SERVER['REQUEST_METHOD'] === 'GET') { header('Location: ' . seo_product_url(\$it), true, 301); exit; }") !== false);
$su = file_get_contents(__DIR__ . '/../includes/store_ui.php');
t_ok('a filtered category view has noindex and no canonical', strpos($su, "store_head(\$title, \$desc, \$f !== '' || \$thin ? '' : \$canonical") !== false);
t_ok('service titles fit in 60 characters', max(array_map(fn($s) => mb_strlen($s['title']), seo_services())) <= 60);

t_group('Shop facts from the owner (filled in once, own shop only)');
$sf = file_get_contents(__DIR__ . '/../includes/shop_facts.php');
t_ok('filled once, never on a tenant shop, only into empty settings', strpos($sf, "if (setting('shop_facts_v1') === '1') return;") !== false && strpos($sf, 'tenant_active()') !== false && strpos($sf, "if (\$cur === '' || in_array(\$cur, \$alsoReplace, true))") !== false);
t_ok('runs after every Migrate', strpos(file_get_contents(__DIR__ . '/../includes/dbmigrate.php'), 'shop_facts_once();') !== false);
t_ok('the website GSTIN is used only when the company has none', strpos(file_get_contents(__DIR__ . '/../includes/seo.php'), "trim((string)(\$r['gstin'] ?? '')) === '' && (\$g = trim((string)setting('store_gstin', '')))") !== false);

t_group('Search Console (26 Dec): titles keep what the product is; old addresses move');
t_eq('the name ends at what the product is, not in the middle of it', [seo_short_name('RockLight Gabbar S834 50W Wireless Bluetooth Speaker with Wireless Mic Offering Crystal Clear Sound (S834)'), seo_short_name('Crucial 8GB DDR4 2666MHz Desktop RAM UDIMM 1.2V CL19 (CT8G4DFS8266.M8FE)'), seo_short_name('Ugreen Multifunction Network Crimping Tool for RJ45 RJ12 RJ11 Connectors 8P 6P SK5 Blades')],
     ['RockLight Gabbar S834 Wireless Bluetooth Speaker', 'Crucial 8GB DDR4 2666MHz Desktop RAM', 'Ugreen Multifunction Network Crimping Tool']);
t_ok('product.php?id= moves for good to the /p/ address, keeping ad parameters', strpos(file_get_contents(__DIR__ . '/../product.php'), "preg_match('#/product\\.php$#'") !== false);

t_group('Fourth audit (26 Dec): returns, brand, part number, prices, out of stock');
t_eq('cut-to-length is the MTR unit; a 1.5 m ready-made cable and a USB hub are returnable', [store_no_return(['name' => 'Voltaic 3+1 CCTV Copper Cable (VC020)', 'unit' => 'MTR']), store_no_return(['name' => 'ABC 2K HDMI Cable (1.5 Meter, High-Speed)', 'unit' => 'PCS']), store_no_return(['name' => 'Data Cables 4 Port USB 2.0 Hub (1.2 Meter Cable)', 'unit' => 'PCS'])], [true, false, false]);
t_eq('a compatible toner has no maker brand', store_brand(['name' => 'Compatible H-W1660A Black Laser Toner', 'brand' => 'HP']), '');
t_eq('the part number in the name brackets is the mpn when the Model field is empty', [store_mpn(['name' => 'CP PLUS 4 Channel DVR (CP-UVR-0401E1V-I)', 'model' => '']), store_mpn(['name' => 'Dell Mouse (WM118)', 'model' => '']), store_mpn(['name' => 'Compatible Toner (H-W1660A)', 'model' => ''])], ['CP-UVR-0401E1V-I', '', '']);
t_ok('an out-of-stock product page has no Buy Now', substr_count(file_get_contents(__DIR__ . '/../product.php'), "<?php if (\$sk !== 'out'): ?><button class=\"btn alt\" type=\"button\" data-buy") === 2);
t_ok('descriptions end at a full sentence', seo_cut_sentence(str_repeat('Good camera for the shop. ', 30), 120) === trim(str_repeat('Good camera for the shop. ', 4)));
t_ok('a share.google short link is not used for Directions', strpos(file_get_contents(__DIR__ . '/../includes/seo.php'), "share\\.google|g\\.co|g\\.page") !== false);

t_group('Search Console (27 Dec): Merchant feed agrees with the page; IndexNow for Bing');
$feedSrc = file_get_contents(__DIR__ . '/../catalog_feed.php');
t_ok('the Google feed uses the page brand and part number, and backorder when not in stock', strpos($feedSrc, '$brand = store_brand($it); $mpn = store_mpn($it); $gtin') !== false && strpos($feedSrc, "'in_stock' : 'backorder'") !== false);
require_once __DIR__ . '/../includes/indexnow.php';
t_ok('IndexNow key is 32 hex and never sent from a local address', preg_match('/^[a-f0-9]{32}$/', indexnow_key()) === 1 && indexnow_submit(['http://127.0.0.1/']) === 0);
t_ok('the key file is served at /<key>.txt', strpos(file_get_contents(__DIR__ . '/../.htaccess'), 'RewriteRule ^([a-f0-9]{32})\.txt$ indexnow.php?k=$1') !== false);

t_group('Merchant listings report (28 Dec): every Offer complete');
$pSrc2 = file_get_contents(__DIR__ . '/../product.php');
t_ok('the price page carries no second, thinner Product markup', strpos(file_get_contents(__DIR__ . '/../price.php'), "'@type' => 'Product'") === false);
t_ok('the offer has validFrom, and the return window says how (in store) and the fee (free)', strpos($pSrc2, "'validFrom' =>") !== false && strpos($pSrc2, "'returnFees' => 'https://schema.org/FreeReturn'") !== false && strpos($pSrc2, "https://schema.org/ReturnInStore") !== false);
t_ok('no Product markup without a photo', strpos($pSrc2, "if (\$ld && empty(\$ld['image'])) \$ld = null;") !== false);
t_ok('the shop itself states its return policy', strpos(file_get_contents(__DIR__ . '/../includes/seo.php'), "\$node['hasMerchantReturnPolicy']") !== false);

t_group('Search Console (29 Dec): price pages move to the product; long names keep what it is');
t_ok('a price page 301s to its product page', strpos(file_get_contents(__DIR__ . '/../price.php'), "header('Location: ' . seo_product_url(\$it)") !== false);
t_eq('a long camera name keeps "Camera" and the maker', seo_short_name('DAICHI Warrior Dual Linkage 4G Solar-Powered PTZ CCTV Camera (Dual Lens, SIM Support)', 48), 'DAICHI Warrior Dual Linkage 4G Solar CCTV Camera');
t_eq('a keyboard and mouse combo stays a combo', seo_short_name('iVoomi Zoox White Wireless Keyboard Mouse Combo Dual Mode 2.4GHz Bluetooth Scissor Switches (IV-109)', 48), 'iVoomi Zoox White Wireless Keyboard Mouse Combo');

t_group('Bill edit: lowering Paid is money given back - asked first');
$sSrc = file_get_contents(__DIR__ . '/../sales.php');
t_ok('the edit form remembers what was already received', strpos($sSrc, 'data-was="<?= 0 + $editSale[\'paid\'] ?>"') !== false);
t_ok('saving a lower paid amount asks before booking a cash out', strpos($sSrc, 'will be entered as money PAID BACK to the customer (Cash Out)') !== false);
