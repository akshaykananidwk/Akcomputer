<?php
// Public category landing page (/c/{slug}) - server-rendered so Google can
// crawl a real "CCTV Camera in Dwarka" page with all products linked, unlike
// the JS-filtered catalog. One page per category with live products.
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/seo.php';

$app_name = setting('app_name', 'AK Computer');
$slug = seo_slug(get('s'));
$cat = null;
foreach (seo_cats() as $c) if ($slug !== '' && seo_slug($c['name']) === $slug) { $cat = $c; break; }
require_once __DIR__ . '/includes/store_ui.php';
if (!$cat && $slug !== '') {
    // a main category (Laptop, Storage, Security ...): one page for everything under it
    $items = store_items(); $group = null;
    foreach ($items as $i) if (seo_slug(store_group($i)) === $slug) { $group = store_group($i); break; }
    if ($group !== null) {
        site_visit_track('category');
        store_landing('group', $group, array_values(array_filter($items, fn($i) => store_group($i) === $group)), seo_cat_url($group));
        exit;
    }
    // a category that was renamed or merged: its old address goes to the closest live one, for good (301)
    $live = [];
    foreach ($items as $i) { $n = (string)($i['cat_name'] ?? ''); if ($n === '') continue; $live[$n] = ['name' => $n, 'parent' => store_group($i) === $n ? '' : store_group($i), 'n' => ($live[$n]['n'] ?? 0) + 1]; }
    $to = seo_cat_closest($slug, array_values($live));
    $src = http_build_query(store_src_clean($_GET));   // an ad's click id must arrive with the visitor
    if ($to !== '') { header('Location: ' . $to . ($src !== '' ? (strpos($to, '?') === false ? '?' : '&') . $src : ''), true, 301); exit; }
}
if (!$cat) store_404('Category');

site_visit_track('category');

// same look as the rest of the store; products in the smart order
store_landing('cat', $cat['name'], array_values(array_filter(store_items(), fn($i) => $i['cat_name'] === $cat['name'])), seo_cat_url($cat['name']));
