<?php
// Conversion tracking for the online store: which product was viewed, put in
// the cart, checked out and ordered - told to Google Analytics 4, Google Ads
// and Meta (Facebook / Instagram), each only when its ID is saved in
// Settings → Online Store Design, and only after the visitor accepts cookies.
//
// The browser part is in assets/store.js. This file gives a page its events
// (window.AKC.ev) and sends Meta the order once more from the server
// (Conversions API) with the same event id, so Meta counts it once even when
// a phone blocks the browser part.
//
// No name, phone number or address is ever in a browser event.

/** The IDs as they may be used; '' = that one is off. Google Ads needs both its ID and its label. */
function store_track_ids() {
    $ads = preg_match('/^AW-\d{6,15}$/', (string)setting('gads_conv_id')) && preg_match('/^[A-Za-z0-9_-]{4,60}$/', (string)setting('gads_conv_label'));
    return ['ga' => (string)setting('ga4_id'),
            'aw' => $ads ? (string)setting('gads_conv_id') : '', 'al' => $ads ? (string)setting('gads_conv_label') : '',
            'px' => preg_match('/^\d{10,20}$/', (string)setting('meta_pixel_id')) ? (string)setting('meta_pixel_id') : ''];
}

/** What the owner pasted in the settings form → [settings to save, [what was wrong]]. An empty box switches that one off. */
function store_track_clean(array $in) {
    $s = ['meta_pixel_id' => trim((string)($in['meta_pixel_id'] ?? '')), 'gads_conv_id' => strtoupper(trim((string)($in['gads_conv_id'] ?? ''))),
          'gads_conv_label' => trim((string)($in['gads_conv_label'] ?? ''))];
    $bad = [];
    // Google shows the two joined, "AW-123456789/AbCdEf": that may be pasted in the ID box as it is
    if (preg_match('#^\s*(?:AW-)?(\d+)\s*/\s*([A-Za-z0-9_-]+)\s*$#i', (string)($in['gads_conv_id'] ?? ''), $m)) { $s['gads_conv_id'] = 'AW-' . $m[1]; $s['gads_conv_label'] = $m[2]; }
    if (preg_match('/^\d{6,15}$/', $s['gads_conv_id'])) $s['gads_conv_id'] = 'AW-' . $s['gads_conv_id'];
    if ($s['meta_pixel_id'] !== '' && !preg_match('/^\d{10,20}$/', $s['meta_pixel_id'])) { $s['meta_pixel_id'] = ''; $bad[] = 'The Meta Pixel ID is only numbers (about 15-16 of them) — it was not saved.'; }
    if ($s['gads_conv_id'] !== '' && !preg_match('/^AW-\d{6,15}$/', $s['gads_conv_id'])) { $s['gads_conv_id'] = ''; $bad[] = 'The Google Ads conversion ID looks like AW-123456789 — it was not saved.'; }
    if ($s['gads_conv_label'] !== '' && !preg_match('/^[A-Za-z0-9_-]{4,60}$/', $s['gads_conv_label'])) { $s['gads_conv_label'] = ''; $bad[] = 'The Google Ads conversion label has only letters, numbers, - and _ — it was not saved.'; }
    if (($s['gads_conv_id'] === '') !== ($s['gads_conv_label'] === '') && !$bad) $bad[] = 'Google Ads needs both the conversion ID and the label — it stays off until both are filled.';
    $tok = trim((string)($in['meta_capi_token'] ?? ''));   // empty = the saved one is kept
    if ($tok !== '') { if (preg_match('/^[A-Za-z0-9_|.-]{30,600}$/', $tok)) $s['meta_capi_token'] = $tok; else $bad[] = 'The Meta access token was not saved — copy the whole token, without spaces.'; }
    if (!empty($in['meta_capi_clear'])) $s['meta_capi_token'] = '';
    return [$s, $bad];
}

/** One product of an event. The id is the one in the Google / Meta catalog feed (catalog_feed.php): "AK" + item id. */
function store_track_item($it, $price, $qty = 1) {
    $o = ['id' => 'AK' . (int)$it['id'], 'n' => (string)$it['name'], 'p' => round((float)$price, 2), 'q' => (int)$qty];
    if (trim((string)($it['brand'] ?? '')) !== '') $o['b'] = trim((string)$it['brand']);
    if (trim((string)($it['cat_name'] ?? '')) !== '') $o['c'] = trim((string)$it['cat_name']);
    return $o;
}

/** Give the page an event to send when it opens (called before store_end); without arguments: all of them. */
function store_track_event($name = null, array $items = [], $value = 0, array $more = []) {
    static $ev = [];
    if ($name !== null) $ev[] = ['e' => $name, 'v' => round((float)$value, 2), 'i' => array_values($items)] + $more;
    return $ev;
}

/** Login, addresses, order list: pages with personal data carry no tracking at all ($set = true marks this page). */
function store_track_private($set = null) { static $p = false; if ($set !== null) $p = (bool)$set; return $p; }

/** The id one order has in every report: the same in the browser and on the server. */
function store_track_order_key($orderId) { return 'order-' . (int)$orderId; }

// ------------------------------------------------ Meta Conversions API ---

function store_capi_ready() { return store_track_ids()['px'] !== '' && (string)setting('meta_capi_token') !== ''; }

/** The Purchase event as Meta wants it. Phone and e-mail go as SHA-256 only; no name, no address, no IP. */
function store_capi_payload($orderId, $orderNo, array $items, $value, $mobile, $email = '', $agent = '') {
    $ud = [];
    $m = substr(preg_replace('/\D/', '', (string)$mobile), -10);
    if (strlen($m) === 10) $ud['ph'] = [hash('sha256', '91' . $m)];                       // country code + number, digits only
    $em = strtolower(trim((string)$email));
    if (filter_var($em, FILTER_VALIDATE_EMAIL)) $ud['em'] = [hash('sha256', $em)];
    if ($agent !== '') $ud['client_user_agent'] = mb_substr($agent, 0, 500);              // the browser's name: Meta requires it for a website event, and as it is
    return ['data' => [[
        'event_name' => 'Purchase', 'event_time' => time(), 'event_id' => store_track_order_key($orderId), 'action_source' => 'website',
        'event_source_url' => base_url('catalog.php'), 'user_data' => $ud,
        'custom_data' => ['currency' => 'INR', 'value' => round((float)$value, 2), 'order_id' => (string)$orderNo, 'content_type' => 'product',
            'content_ids' => array_column($items, 'id'), 'num_items' => array_sum(array_column($items, 'q')),
            'contents' => array_map(fn($i) => ['id' => $i['id'], 'quantity' => $i['q'], 'item_price' => $i['p']], $items)],
    ]]];
}

/** Send it after the customer has their page (at shutdown), so an order never waits for Meta. */
function store_capi_queue(array $payload) {
    if (!store_capi_ready()) return false;
    register_shutdown_function(function () use ($payload) {
        if (PHP_SAPI !== 'cli') {
            if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();              // the next page must not wait for the session
            if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();         // PHP-FPM
            elseif (function_exists('litespeed_finish_request')) @litespeed_finish_request(); // LiteSpeed (cPanel)
            else {                                                                            // Apache module: close the answer ourselves
                if (!headers_sent()) { header('Content-Length: ' . (int)ob_get_length()); header('Connection: close'); }
                while (ob_get_level()) @ob_end_flush();
                @flush();
            }
            @ignore_user_abort(true);
        }
        store_capi_send($payload);
    });
    return true;
}

/** The call itself. A failure is written to the error log and that is all. $http replaces the network in the tests. */
function store_capi_send(array $payload, $http = null) {
    try {
        if (!store_capi_ready()) return false;
        $url = (defined('META_GRAPH_URL') ? META_GRAPH_URL : 'https://graph.facebook.com/v25.0') . '/' . store_track_ids()['px'] . '/events';
        $http = $http ?: function ($url, $body) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                                    CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 8, CURLOPT_SSL_VERIFYPEER => true]);
            $r = curl_exec($ch);
            $out = [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), $r === false ? curl_error($ch) : (string)$r];
            curl_close($ch);
            return $out;
        };
        [$code, $res] = $http($url, json_encode($payload + ['access_token' => (string)setting('meta_capi_token')], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $j = json_decode((string)$res, true);
        if ($code >= 200 && $code < 300 && (int)($j['events_received'] ?? 0) > 0) return true;
        $why = is_array($j) ? (string)($j['error']['message'] ?? 'no event received') : (string)$res;
    } catch (Throwable $e) { $code = 0; $why = $e->getMessage(); }
    try {
        $why = str_replace((string)setting('meta_capi_token'), '***', $why);
        app_error('meta_capi', 'Meta Conversions API: ' . ($payload['data'][0]['event_id'] ?? '') . " not sent (HTTP $code) " . mb_substr($why, 0, 200), 'store_track.php', false);
    } catch (Throwable $e) { /* tracking never breaks an order */ }
    return false;
}

/** The ad or link this visitor came by, for the order record: the newest click's utm_source / utm_medium / utm_campaign / gclid / fbclid.
 *  Kept for the visit in the session. Only after "Accept" on the cookie notice does store.js also keep it on the device for 30 days
 *  (cookie akc_src), so an order placed some days after the click still shows its ad. */
const STORE_SRC = ['utm_source' => 100, 'utm_medium' => 100, 'utm_campaign' => 150, 'gclid' => 255, 'fbclid' => 512];
function store_src_clean($in) {
    $out = [];
    foreach (STORE_SRC as $k => $max) {
        $v = is_array($in) && is_string($in[$k] ?? null) ? $in[$k] : '';
        if ($k === 'gclid' || $k === 'fbclid') $v = preg_match('/^[\w.~-]{1,' . $max . '}$/', $v) ? $v : '';   // a cut-off click id is of no use
        else $v = mb_substr(trim((string)preg_replace('/[<>\p{C}]/u', '', $v)), 0, $max);
        if ($v !== '') $out[$k] = $v;
    }
    return $out;
}
function store_src() {
    if ($new = store_src_clean($_GET)) $_SESSION['akc_src'] = $new;
    elseif (empty($_SESSION['akc_src']) && !empty($_COOKIE['akc_src'])) $_SESSION['akc_src'] = store_src_clean(json_decode((string)$_COOKIE['akc_src'], true));
    return $_SESSION['akc_src'] ?? [];
}
