<?php
// IndexNow: tells Bing (and Yandex, Seznam, Naver) which shop pages exist or changed, so they are
// crawled within hours instead of weeks. Google does not use IndexNow; for Google the sitemap and
// Search Console stay the way. The key is public by design: /<key>.txt answers with it (indexnow.php).

function indexnow_key() {
    $k = (string)setting('indexnow_key', '');
    if (!preg_match('/^[a-f0-9]{32}$/', $k)) { $k = bin2hex(random_bytes(16)); set_setting('indexnow_key', $k); }
    return $k;
}

/** The public pages worth crawling: home, services, guides, categories with 2+ products, priced products. */
function indexnow_urls() {
    require_once __DIR__ . '/seo.php'; require_once __DIR__ . '/store_ui.php';
    $u = [base_url('') . '/', base_url('services.php'), base_url('about.php'), base_url('catalog.php?view=cats'), base_url('catalog.php?view=brands')];
    foreach (seo_services() as $slug => $sv) $u[] = seo_service_url($slug);
    $cnt = [];
    foreach (store_items() as $it) {
        if ((float)$it['selling_price'] <= 0 || store_is_service($it)) continue;
        $u[] = seo_product_url($it);
        foreach (array_unique([(string)($it['cat_name'] ?? ''), store_group($it)]) as $n) if ($n !== '') $cnt[$n] = ($cnt[$n] ?? 0) + 1;
    }
    foreach ($cnt as $n => $c) if ($c >= 2 && seo_slug($n) !== '') $u[] = seo_cat_url($n);
    return array_slice(array_values(array_unique($u)), 0, 10000);
}

/** Send the list; returns the HTTP status (200/202 = accepted) or 0. Never throws. */
function indexnow_submit(array $urls) {
    $base = base_url('');
    $host = (string)parse_url($base, PHP_URL_HOST);
    if (!$urls || !function_exists('curl_init') || strpos($base, 'https://') !== 0 || $host === '' || preg_match('/^(localhost|127\.|10\.|192\.168\.)|\.test$|\.local$/', $host)) return 0;
    $key = indexnow_key();
    $body = json_encode(['host' => $host, 'key' => $key, 'keyLocation' => $base . '/' . $key . '.txt', 'urlList' => array_values($urls)], JSON_UNESCAPED_SLASHES);
    $ch = curl_init('https://api.indexnow.org/indexnow');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8']]);
    curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return $code;
}

/** After an update (Migrate): send every page once, at most every 12 hours. */
function indexnow_after_update() {
    if (time() - (int)setting('indexnow_last', '0') < 12 * 3600) return;
    set_setting('indexnow_last', (string)time());
    try {
        $urls = indexnow_urls(); $code = indexnow_submit($urls);
        if ($code) log_activity('indexnow', count($urls) . ' pages sent, answer ' . $code);
    } catch (Throwable $e) { log_activity('indexnow_failed', $e->getMessage()); }
}
