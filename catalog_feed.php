<?php
// Meta (Facebook/Instagram/WhatsApp) catalog feed - CSV in Commerce Manager's
// data-feed format, listing every website-enabled item. Paste this URL into
// Meta Commerce Manager > Data Sources > Scheduled Feed and the WhatsApp
// Business / FB / Instagram catalog stays in sync with the shop automatically.
// Secured by ?key= (shown in Settings > WhatsApp) since it must be reachable
// by Meta's fetcher without a login.
require_once __DIR__ . '/includes/init.php';

if (setting('catalog_feed_key', '') === '') set_setting('catalog_feed_key', bin2hex(random_bytes(10)));
if (!hash_equals(setting('catalog_feed_key'), (string)get('key'))) {
    http_response_code(403);
    die('Invalid key. Copy the feed URL from Settings.');
}

$items = all("SELECT i.*, c.name cat_name FROM items i LEFT JOIN categories c ON c.id = i.category_id
              WHERE i.is_active = 1 AND i.show_on_website = 1 AND i.selling_price > 0 ORDER BY i.id");

// ---------- Google Merchant Center (?format=google): RSS 2.0 with the g: fields ----------
if (get('format') === 'google') {
    require_once __DIR__ . '/includes/seo.php';
    require_once __DIR__ . '/includes/google_feed.php';
    require_once __DIR__ . '/includes/store_ui.php'; require_once __DIR__ . '/includes/item_content.php';
    $x = fn($s) => htmlspecialchars(preg_replace('/[^\P{C}\n\t]/u', '', (string)$s), ENT_XML1 | ENT_QUOTES, 'UTF-8');   // no control characters: one bad byte fails the whole feed
    $parents = [];
    try { foreach (all('SELECT c.name child, pc.name parent FROM categories c JOIN categories pc ON pc.id = c.parent_id') as $r) $parents[$r['child']] = $r['parent']; } catch (Exception $e) {}
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/xml; charset=UTF-8');
    header('X-Robots-Tag: noindex');
    $app = setting('app_name', 'AK Computer');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0"><channel>'
       . '<title>' . $x($app) . '</title><link>' . $x(base_url('') . '/') . '</link><description>' . $x($app . ' products') . '</description>' . "\n";
    foreach ($items as $it) {
        if ($it['item_type'] === 'service' || trim((string)$it['photo']) === '') continue;   // Google needs a real product with a picture
        $stockQ = (float)(val('SELECT SUM(qty) FROM stock WHERE item_id = ?', [$it['id']]) ?? 0);
        $desc = trim(preg_replace('/\s+/', ' ', strip_tags((string)($it['description'] ?? ''))));
        if (preg_match('/^\S{0,40}$/', $desc)) $desc = trim(preg_replace('/\s+/', ' ', strip_tags(ic_description($it)))) ?: $it['name'];   // a stock code is not a description
        $cat = (string)($it['cat_name'] ?? '');
        $brand = store_brand($it); $mpn = store_mpn($it); $gtin = gtin_valid($it['barcode']); $gcat = google_category_id($cat, $it['name']);
        echo '<item><g:id>AK' . (int)$it['id'] . '</g:id><g:title>' . $x(mb_substr($it['name'], 0, 150)) . '</g:title>'
           . '<g:description>' . $x(mb_substr($desc, 0, 4900)) . '</g:description><g:link>' . $x(seo_product_url($it)) . '</g:link>'
           . '<g:image_link>' . $x(preg_match('~^https?://~', $it['photo']) ? $it['photo'] : base_url(ltrim($it['photo'], '/'))) . '</g:image_link>'
           . '<g:availability>' . ($stockQ > 0 ? 'in_stock' : 'backorder') . '</g:availability>'   // the page says BackOrder: we order it in
           . '<g:price>' . number_format((float)$it['selling_price'], 2, '.', '') . ' INR</g:price><g:condition>' . google_condition($it['name']) . '</g:condition>'
           . ($brand !== '' ? '<g:brand>' . $x($brand) . '</g:brand>' : '')
           . ($gtin !== '' ? '<g:gtin>' . $gtin . '</g:gtin>' : '')
           . ($mpn !== '' ? '<g:mpn>' . $x(mb_substr($mpn, 0, 70)) . '</g:mpn>' : '')
           . ($brand . $gtin . $mpn === '' ? '<g:identifier_exists>no</g:identifier_exists>' : '')   // "no" on a branded product gets it disapproved
           . ($gcat !== '' ? '<g:google_product_category>' . $gcat . '</g:google_product_category>' : '')
           . ($cat !== '' ? '<g:product_type>' . $x((isset($parents[$cat]) ? $parents[$cat] . ' > ' : '') . $cat) . '</g:product_type>' : '')
           . (store_ship_india() ? '<g:shipping><g:country>IN</g:country><g:service>Courier</g:service><g:price>' . number_format(store_ship_charge(), 2, '.', '') . ' INR</g:price></g:shipping>' : '')
           . '</item>' . "\n";
    }
    echo '</channel></rss>';
    exit;
}

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: inline; filename="catalog_feed.csv"');
$out = fopen('php://output', 'w');
fputs($out, "\xEF\xBB\xBF"); // BOM so Excel/Meta read UTF-8 (Gujarati names) right
fputcsv($out, ['id', 'title', 'description', 'availability', 'condition', 'price', 'link', 'image_link', 'brand', 'product_type']);
foreach ($items as $it) {
    $stockQ = $it['item_type'] === 'service' ? 1 : (float)(val('SELECT SUM(qty) FROM stock WHERE item_id = ?', [$it['id']]) ?? 0);
    fputcsv($out, [
        'AK' . $it['id'],
        mb_substr($it['name'], 0, 150),
        mb_substr(trim(($it['brand'] ? $it['brand'] . ' ' : '') . ($it['model'] ? $it['model'] . '. ' : '') . strip_tags((string)($it['description'] ?? ''))) ?: $it['name'], 0, 4900),
        $stockQ > 0 ? 'in stock' : 'out of stock',
        'new',
        number_format((float)$it['selling_price'], 2, '.', '') . ' INR', // Meta rejects thousands separators
        base_url('product.php?id=' . $it['id']),
        $it['photo'] ? (preg_match('~^https?://~', $it['photo']) ? $it['photo'] : base_url(ltrim($it['photo'], '/'))) : '',
        $it['brand'] ?: setting('app_name', 'AK Computer'),
        $it['cat_name'] ?: 'Electronics',
    ]);
}
fclose($out);
