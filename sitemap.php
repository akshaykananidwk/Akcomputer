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

function sm_url($loc, $freq, $prio, $lastmod = '', $image = '', $caption = '') {
    echo '<url><loc>' . e($loc) . '</loc>'
       . ($lastmod ? '<lastmod>' . e(date('Y-m-d', strtotime($lastmod))) . '</lastmod>' : '')
       . '<changefreq>' . $freq . '</changefreq><priority>' . $prio . '</priority>'
       . ($image !== '' ? '<image:image><image:loc>' . e($image) . '</image:loc>' . ($caption !== '' ? '<image:title>' . e($caption) . '</image:title>' : '') . '</image:image>' : '')
       . '</url>' . "\n";
}

$part = get('part');
$parts = ['main', 'categories', 'brands', 'products', 'blog'];   // price pages now point to the product page (canonical); sitemap-prices.xml stays valid but empty

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";

// ---------- /sitemap.xml = the index of all five ----------
if ($part === '' || !in_array($part, $parts, true)) {
    echo '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    foreach ($parts as $p) {
        echo '<sitemap><loc>' . e(base_url('sitemap-' . $p . '.xml')) . '</loc><lastmod>' . date('Y-m-d') . '</lastmod></sitemap>' . "\n";
    }
    echo '</sitemapindex>';
    exit;
}

echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";

if ($part === 'main') {
    sm_url(base_url('') . '/', 'daily', '1.0', today());
    sm_url(base_url('services.php'), 'weekly', '0.8');
    foreach (seo_services() as $slug => $sv) sm_url(seo_service_url($slug), 'monthly', '0.8');
    sm_url(base_url('privacy.php'), 'monthly', '0.3');
    sm_url(base_url('terms.php'), 'monthly', '0.3');
    sm_url(base_url('shipping_policy.php'), 'monthly', '0.3');
    sm_url(base_url('referral.php'), 'monthly', '0.3');
}

if ($part === 'categories') {
    $seen = [];
    foreach (seo_cats() as $c) if (seo_slug($c['name']) !== '') { $seen[seo_slug($c['name'])] = 1; sm_url(seo_cat_url($c['name']), 'daily', '0.9', today()); }
    // the main categories (Laptop, Storage, Security ...) have their own page too
    require_once __DIR__ . '/includes/store_ui.php';
    foreach (store_groups(store_items()) as $g) { $gs = seo_slug($g['name']); if ($gs !== '' && empty($seen[$gs])) { $seen[$gs] = 1; sm_url(seo_cat_url($g['name']), 'daily', '0.9', today()); } }
}

if ($part === 'brands') {
    foreach (seo_brands() as $b) if (seo_slug($b['name']) !== '') sm_url(seo_brand_url($b['name']), 'weekly', '0.8');
}

if ($part === 'blog') {
    require_once __DIR__ . '/includes/blog.php';
    sm_url(blog_index_url(), 'weekly', '0.6', today());
    require_once __DIR__ . '/includes/guides.php';
    foreach (guides() as $gs => $gg) sm_url(guide_url($gs), 'monthly', '0.7', '2026-12-21');
    foreach (all("SELECT id, name, updated_at FROM items WHERE is_active = 1 AND show_on_website = 1 AND item_type <> 'service' ORDER BY id") as $it) sm_url(blog_url($it), 'monthly', '0.6', $it['updated_at']);
}

if ($part === 'prices') { echo '</urlset>'; exit; }
if ($part === 'products') {
    // each product with its photo, so the photos can be found in Google Images as well
    $items = all('SELECT id, name, brand, model, photo, created_at, updated_at FROM items WHERE is_active = 1 AND show_on_website = 1 ORDER BY id');
    foreach ($items as $it) sm_url(seo_product_url($it), 'weekly', '0.8', $it['updated_at'] ?: $it['created_at'], trim((string)$it['photo']) !== '' ? base_url($it['photo']) : '', (string)$it['name']);
}

echo '</urlset>';
