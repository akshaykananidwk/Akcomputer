<?php
// XML sitemaps for search engines. /sitemap.xml is a sitemap INDEX pointing
// at 5 small section sitemaps - each one can also be submitted separately in
// Google Search Console, so if one section ever has a problem the rest still
// index fine:
//   /sitemap-main.xml        home, services, static pages
//   /sitemap-categories.xml  category pages
//   /sitemap-brands.xml      brand pages
//   /sitemap-products.xml    one URL per product
//   /sitemap-prices.xml      the "price" SEO page per product
//   /sitemap-blog.xml        the buying guide (blog post) per product
// (all rewritten to sitemap.php?part=... in .htaccess)
//
// Hardened for finicky crawlers: any buffered output (a stray BOM, a PHP
// notice from some other include on the host) is discarded before the XML
// declaration - Google rejects the whole file over a single leading byte.
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/seo.php';

ini_set('display_errors', '0');
while (ob_get_level()) ob_end_clean();
header('Content-Type: application/xml; charset=UTF-8');
header('X-Robots-Tag: noindex'); // the sitemap file itself shouldn't be indexed as a page

// <changefreq> and <priority> are ignored by Google, so they are left out; <lastmod> is only written
// when it is a real change date (the newest product change behind the page), never "today".
function sm_url($loc, $freq = '', $prio = '', $lastmod = '', $image = '', $caption = '') {
    echo '<url><loc>' . e($loc) . '</loc>'
       . ($lastmod ? '<lastmod>' . e(date('Y-m-d', strtotime($lastmod))) . '</lastmod>' : '')
       . ($image !== '' ? '<image:image><image:loc>' . e($image) . '</image:loc>' . ($caption !== '' ? '<image:title>' . e($caption) . '</image:title>' : '') . '</image:image>' : '')
       . '</url>' . "\n";
}
/** Newest change among the website's products, optionally of one category / brand. */
function sm_mod($where = '', $args = []) {
    try { return (string)val("SELECT MAX(COALESCE(i.updated_at, i.created_at)) FROM items i LEFT JOIN categories c ON c.id = i.category_id LEFT JOIN categories pc ON pc.id = c.parent_id
                              WHERE i.is_active = 1 AND i.show_on_website = 1 AND i.selling_price > 0" . ($where ? " AND $where" : ''), $args); } catch (Exception $e) { return ''; }
}
$part = get('part');
$parts = ['main', 'categories', 'brands', 'products', 'blog'];   // price pages now point to the product page (canonical); sitemap-prices.xml stays valid but empty

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";

// ---------- /sitemap.xml = the index of all five ----------
if ($part === '' || !in_array($part, $parts, true)) {
    echo '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    foreach ($parts as $p) {
        $lm = sm_mod();
        echo '<sitemap><loc>' . e(base_url('sitemap-' . $p . '.xml')) . '</loc>' . ($lm ? '<lastmod>' . date('Y-m-d', strtotime($lm)) . '</lastmod>' : '') . '</sitemap>' . "\n";
    }
    echo '</sitemapindex>';
    exit;
}

echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";

if ($part === 'main') {
    $pol = date('Y-m-d', filemtime(__DIR__ . '/shipping_policy.php'));
    sm_url(base_url('') . '/', '', '', sm_mod());
    sm_url(base_url('catalog.php?view=all'), '', '', sm_mod());
    sm_url(base_url('about.php'), '', '', date('Y-m-d', filemtime(__DIR__ . '/about.php')));
    sm_url(base_url('services.php'), '', '', date('Y-m-d', filemtime(__DIR__ . '/includes/seo.php')));
    foreach (seo_services() as $slug => $sv) sm_url(seo_service_url($slug), '', '', date('Y-m-d', filemtime(__DIR__ . '/includes/seo.php')));
    sm_url(base_url('privacy.php'), '', '', date('Y-m-d', filemtime(__DIR__ . '/privacy.php')));
    sm_url(base_url('terms.php'), '', '', date('Y-m-d', filemtime(__DIR__ . '/terms.php')));
    sm_url(base_url('shipping_policy.php'), '', '', $pol);
    sm_url(base_url('referral.php'), '', '', date('Y-m-d', filemtime(__DIR__ . '/referral.php')));
}

if ($part === 'categories') {
    // only pages that have at least one priced product (a Rs 0 or service-only category stays out)
    $seen = [];
    require_once __DIR__ . '/includes/store_ui.php';
    $items = array_values(array_filter(store_items(), fn($i) => (float)$i['selling_price'] > 0 && !store_is_service($i)));
    $mod = [];
    foreach ($items as $i) {
        $t = (string)($i['updated_at'] ?: $i['created_at']);
        foreach ([(string)($i['cat_name'] ?? ''), store_group($i)] as $n) if ($n !== '' && ($mod[$n] ?? '') < $t) $mod[$n] = $t;
    }
    foreach ($mod as $n => $t) { $sl = seo_slug($n); if ($sl !== '' && empty($seen[$sl])) { $seen[$sl] = 1; sm_url(seo_cat_url($n), '', '', $t); } }
}

if ($part === 'brands') {
    foreach (seo_brands() as $b) if (seo_slug($b['name']) !== '') sm_url(seo_brand_url($b['name']), '', '', sm_mod('i.brand = ?', [$b['name']]));
}

if ($part === 'blog') {
    require_once __DIR__ . '/includes/blog.php';
    sm_url(blog_index_url());
    require_once __DIR__ . '/includes/guides.php';
    foreach (guides() as $gs => $gg) sm_url(guide_url($gs), '', '', '2026-12-21');
    // the automatic per-product guides only when the owner lets Google index them (Settings -> Online Store)
    if (setting('store_blog_index', '0') === '1') {
        $seenB = [];
        foreach (all("SELECT id, name, updated_at FROM items WHERE is_active = 1 AND show_on_website = 1 AND item_type <> 'service' AND selling_price > 0 ORDER BY id") as $it) {
            $k = blog_short($it['name']); if (isset($seenB[$k])) continue; $seenB[$k] = 1;
            sm_url(blog_url($it), '', '', $it['updated_at']);
        }
    }
}

if ($part === 'prices') { echo '</urlset>'; exit; }
if ($part === 'products') {
    // each product with its photo, so the photos can be found in Google Images as well
    $items = all('SELECT id, name, brand, model, photo, created_at, updated_at FROM items WHERE is_active = 1 AND show_on_website = 1 AND selling_price > 0 ORDER BY id');
    foreach ($items as $it) sm_url(seo_product_url($it), '', '', $it['updated_at'] ?: $it['created_at'], trim((string)$it['photo']) !== '' ? base_url($it['photo']) : '', (string)$it['name']);
}

echo '</urlset>';
