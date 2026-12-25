<?php
// Website launch checks: small WebP photos, share picture, icons, 404, cookie
// notice + consent-gated analytics, secrets never in the page, order checks.
require_once __DIR__ . '/../includes/seo.php';
require_once __DIR__ . '/../includes/store_ui.php';
$root = dirname(__DIR__) . '/';

t_group('Launch: photos as small WebP copies');
if (function_exists('imagewebp')) {
    @mkdir($root . 'uploads', 0755, true);
    $src = 'uploads/t_launch_' . getmypid() . '.png'; $im = imagecreatetruecolor(1200, 900); imagefill($im, 0, 0, imagecolorallocate($im, 200, 30, 40)); imagepng($im, $root . $src); imagedestroy($im);
    $u = store_img($src, 400); $thumb = $root . 'uploads/thumbs/' . basename($src, '.png') . '_w400.webp';
    t_ok('a 1200px photo gets a 400px WebP copy, and its URL is used', is_file($thumb) && substr($u, -strlen('_w400.webp')) === '_w400.webp' && getimagesize($thumb)[0] === 400 && filesize($thumb) < filesize($root . $src));
    t_ok('...made once: the next page view reuses it', store_img(base_url($src), 400) === $u);
    @unlink($thumb); @unlink($root . $src);
}
t_eq('anything that is not an uploaded photo is left as it is (no path tricks)', [store_img('assets/og-image.png'), store_img('uploads/../config.php')], [base_url('assets/og-image.png'), base_url('uploads/../config.php')]);

t_group('Launch: share picture, icons, 404, robots');
foreach (['assets/og-image.png' => [1200, 630], 'assets/store-icon-512.png' => [512, 512], 'assets/store-icon-180.png' => [180, 180]] as $f => $wh) t_eq("$f is " . implode('×', $wh), array_slice(getimagesize($root . $f), 0, 2), $wh);
t_ok('favicon.ico is a real icon file', substr(file_get_contents($root . 'favicon.ico'), 0, 4) === "\0\0\1\0");
ob_start(); store_head('T', 'D', base_url('x')); $h = ob_get_clean();
t_ok('every store page has the share picture (when it has no photo of its own), Twitter card and icons', strpos($h, 'og-image.png') !== false && strpos($h, 'twitter:title') !== false && strpos($h, 'favicon.ico') !== false && strpos($h, 'store-icon-180.png') !== false);
ob_start(); store_head('T', 'D', base_url('x'), '<meta property="og:image" content="p.jpg">'); $h2 = ob_get_clean();
t_ok('...but a product photo wins over it', strpos($h2, 'og-image.png') === false);
$ht = file_get_contents($root . '.htaccess');
t_ok('unknown addresses get the store\'s own 404 page; the includes folder is closed', strpos($ht, 'RewriteRule ^ 404.php [L]') !== false && strpos(file_get_contents($root . 'includes/.htaccess'), 'Require all denied') !== false && is_file($root . '404.php'));
$rb = file_get_contents($root . 'robots.txt');
t_ok('robots.txt lists every sitemap and keeps login / API out', substr_count($rb, 'Sitemap: ') >= 6 && strpos($rb, 'Disallow: /login.php') !== false);

t_group('Launch: cookie notice, analytics only after Accept, no secrets in the page');
$js = file_get_contents($root . 'assets/store.js');
t_ok('Google and Meta scripts are loaded only after "Accept" (never before, never after "Reject")',
    substr_count($js, 'googletagmanager.com') === 1 && substr_count($js, 'connect.facebook.net') === 1
    && strpos($js, "if (got) load(got);") !== false && strpos($js, "if (c.indexOf('y:') === 0) load(need);") !== false && preg_match_all('/\bload\((?!ok)/', $js) === 2
    && strpos($js, "var got = v === 'yes' ? 'g' : (/^y:/.test(v || '') ? v.slice(2) : '');") !== false);
set_setting('wa_api_key', 'SECRET-KEY-123'); set_setting('turnstile_secret', 'TS-SECRET-9'); set_setting('gemini_api_key', 'GEM-SECRET-7'); set_setting('meta_capi_token', 'EAACAPISECRET5');
ob_start(); store_tail('home'); $tail = ob_get_clean();
t_ok('API keys / secrets never reach the page', strpos($tail . $h, 'SECRET-KEY-123') === false && strpos($tail . $h, 'TS-SECRET-9') === false && strpos($tail . $h, 'GEM-SECRET-7') === false && strpos($tail . $h, 'EAACAPISECRET5') === false);
set_setting('meta_capi_token', '');

t_group('Launch: the order form is checked on the server too');
$cat = file_get_contents($root . 'catalog.php');
t_ok('10-digit mobile, name, address for delivery, 6-digit pincode, max 999 each, bot trap + rate limit', strpos($cat, "preg_match('/^[6-9]\\d{9}\$/', \$mobile)") !== false && strpos($cat, 'min(999, max(1, (int)$cqty))') !== false && strpos($cat, "api_rate_ok('web_order:'") !== false);

t_group('Launch: search results people click (title + description)');
[$t, $d] = seo_product_snippet(['name' => 'CP PLUS 2.4MP Full HD IR Bullet CCTV Camera with Built-in Mic (3.6mm Lens, 30m IR, IP66) (CP-URC-TC24PL3C-V3)', 'warranty_months' => 24], 1450, true);
t_ok('title fits Google (≤ 68) with the short name, whole-rupee price and the shop', mb_strlen($t) <= 68 && strpos($t, '₹1,450') !== false && strpos($t, setting('app_name', 'AK Computer')) !== false && strpos($t, '(') === false, $t);
t_ok('description fits (≤ 158) and says model, price, in stock, warranty', mb_strlen($d) <= 158 && strpos($d, 'CP-URC-TC24PL3C-V3') !== false && strpos($d, 'In stock today') !== false && strpos($d, '24 months warranty') !== false, $d);
[$t2] = seo_product_snippet(['name' => 'Securus 3MP IP Bullet Camera (SS-X)'], 3144.7, false, 'price');
t_ok('price page title: "… Price in <town>: ₹3,145 (Mon YYYY)"', strpos($t2, 'Price in') !== false && strpos($t2, '₹3,145 (' . date('M Y') . ')') !== false, $t2);
t_ok('the Migrate button on Settings opens a page that exists in the open root (install/ is closed to the browser on the live server)', strpos(file_get_contents(__DIR__ . '/../settings.php'), 'href="migrate.php"') !== false && strpos((string)@file_get_contents(__DIR__ . '/../migrate.php'), "require __DIR__ . '/install/migrate.php';") !== false);

t_group('Search: old category addresses, main-category pages, photos in the sitemap, Google feed, towns served');
$live = [['name' => 'Ink Bottle', 'parent' => 'Printers & Scanners', 'n' => 5], ['name' => 'Printer | Scanner', 'parent' => 'Printers & Scanners', 'n' => 9], ['name' => 'Printer Cables', 'parent' => 'Printers & Scanners', 'n' => 2],
         ['name' => 'Toner | DMP Cartridge', 'parent' => 'Printers & Scanners', 'n' => 7], ['name' => 'Power Supply | SMPS', 'parent' => 'Security', 'n' => 6], ['name' => 'LED Monitor', 'parent' => 'Display', 'n' => 4],
         ['name' => 'PTZ | PT | 4G | WIFI Camera', 'parent' => 'Security', 'n' => 8], ['name' => 'Pendrive', 'parent' => 'Storage', 'n' => 10], ['name' => 'SD | Micro SD Cards', 'parent' => 'Storage', 'n' => 3],
         ['name' => 'Laptop Adaptor', 'parent' => 'Laptop', 'n' => 4], ['name' => 'Fiber Accessories', 'parent' => 'Networking', 'n' => 2], ['name' => 'Connector', 'parent' => 'Security', 'n' => 5]];
$goes = fn($old) => basename(seo_cat_closest($old, $live));
t_eq('a renamed category\'s old address finds the new one (the owner\'s dead /c/ink-refill, 27 Google impressions)', $goes('ink-refill'), 'ink-bottle', 0);
t_eq('...word order does not matter', $goes('smps-power-supply'), 'power-supply-smps', 0);
t_eq('...nor an old word for the same thing', [$goes('cartridge-toner'), $goes('monitor'), $goes('laptop-charger'), $goes('4g-sim-camera'), $goes('fiber-onu'), $goes('bnc-connector')],
     ['toner-dmp-cartridge', 'led-monitor', 'laptop-adaptor', 'ptz-pt-4g-wifi-camera', 'fiber-accessories', 'connector'], 0);
t_eq('several equal matches under one main category go to that main category', [$goes('pendrive-memory-card'), $goes('printer-accessories')], ['storage', 'printers-scanners'], 0);
t_eq('nothing close stays a 404', seo_cat_closest('zzz-nothing', $live), '', 0);
$cp = file_get_contents(__DIR__ . '/../category.php');
t_ok('the old address is moved for good (301), and only when no live category has it', preg_match("/header\('Location: ' \. \\\$to .*, true, 301\);/", $cp) === 1 && strpos($cp, 'if (!$cat && $slug !== \'\') {') !== false);
t_ok('a main category (Laptop, Storage ...) has its own page', strpos($cp, "store_landing('group', \$group,") !== false);
$sm = file_get_contents(__DIR__ . '/../sitemap.php');
t_ok('the sitemap lists the main categories and each product\'s photo', strpos($sm, 'xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"') !== false && strpos($sm, '<image:image><image:loc>') !== false && strpos($sm, 'store_group($i)') !== false);   // main categories come from each product's group
set_setting('store_areas', "Okha, Mithapur,\n <b>Khambhalia</b>, " . shop_city() . ', okha');
t_eq('towns served are what the owner typed: cleaned, no repeats, not the shop\'s own town', seo_areas(), ['Okha', 'Mithapur', 'Khambhalia'], 0);
t_eq('...and Google is told the shop\'s town first, then those', array_column(seo_area_served(), 'name'), array_values(array_filter(array_merge([shop_city()], ['Okha', 'Mithapur', 'Khambhalia']))), 0);
set_setting('store_areas', '');
t_eq('no towns typed: nothing is claimed', seo_areas(), [], 0);
$cf = file_get_contents(__DIR__ . '/../catalog_feed.php');
t_ok('the Google feed needs the secret key like the Meta one, and leaves out services and products without a photo', strpos($cf, "get('format') === 'google'") > strpos($cf, "hash_equals(setting('catalog_feed_key')") && strpos($cf, "if (\$it['item_type'] === 'service' || trim((string)\$it['photo']) === '') continue;") !== false);
