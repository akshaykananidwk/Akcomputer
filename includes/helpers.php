<?php
// Common helpers

function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function redirect($url) { header('Location: ' . $url); exit; }

function post($key, $default = '') { return isset($_POST[$key]) ? (is_string($_POST[$key]) ? trim($_POST[$key]) : $_POST[$key]) : $default; }
function get($key, $default = '') { return isset($_GET[$key]) ? (is_string($_GET[$key]) ? trim($_GET[$key]) : $_GET[$key]) : $default; }

/** An amount for the screen, in the Indian way: 12,34,567.00 (lakh and crore commas). Display only. */
function money($n) {
    $n = round((float)$n, 2);
    [$int, $dec] = explode('.', number_format(abs($n), 2, '.', ''));
    if (strlen($int) > 3) $int = preg_replace('/\B(?=(\d{2})+$)/', ',', substr($int, 0, -3)) . ',' . substr($int, -3);
    return ($n < 0 ? '-' : '') . $int . '.' . $dec;
}

function today() { return date('Y-m-d'); }

function dmy($date) {
    if (!$date || $date === '0000-00-00') return '-';
    return date('d-m-Y', strtotime($date));
}
function dmyt($dt) {
    if (!$dt) return '-';
    return date('d-m-Y h:i A', strtotime($dt));
}

/**
 * Month arithmetic that survives the 29th, 30th and 31st.
 *
 * PHP's strtotime('-1 month') means "the same day number, one month back", so
 * on 31 August it lands on 31 July, and '-2 months' lands on 1 July, because
 * 31 June does not exist and rolls forward. Ask for six months that way and on
 * a month-end day you get "Mar, May, May, Jul, Jul, Aug" - two months counted
 * twice and two missing entirely.
 *
 * That was live on four days of every month: the dashboard's six-month trend
 * lost April and June, and "sales last month vs the month before" compared
 * July with July and always reported no change.
 *
 * Anchoring to the FIRST of the month first makes the arithmetic exact,
 * because the 1st exists in every month.
 *
 * month_start(0) = this month's 1st, month_start(1) = last month's 1st.
 */
function month_start($back = 0, $from = null) {
    $base = $from ? date('Y-m-01', strtotime($from)) : date('Y-m-01');
    $back = (int)$back;
    return $back === 0 ? $base : date('Y-m-01', strtotime($base . sprintf(' %+d months', -$back)));   // -1 = next month; '--1 months' went back
}
/** Last day of that month. */
function month_end($back = 0, $from = null) { return date('Y-m-t', strtotime(month_start($back, $from))); }
/** Its "YYYY-MM" key. */
function month_key($back = 0, $from = null) { return date('Y-m', strtotime(month_start($back, $from))); }

/**
 * Move a real date forward or back by whole months, CLAMPING the day instead
 * of letting it roll over into the next month.
 *
 * Same trap as above, and it costs money here: an AMC billed monthly from the
 * 31st advanced to "31 February", which PHP turns into 3 March - so February
 * was never billed at all and every later bill drifted a day or two further.
 * Clamping gives 31 Jan -> 28 Feb -> 28 Mar: no month is ever skipped. The
 * day settles a few days earlier once and then stays put, which is the right
 * trade - a bill two days early beats a month never billed at all.
 */
function month_add($date, $months) {
    $t = strtotime($date);
    if ($t === false) return $date;
    $day = (int)date('d', $t);
    $firstOfTarget = date('Y-m-01', strtotime(date('Y-m-01', $t) . ' ' . ($months >= 0 ? '+' : '-') . abs((int)$months) . ' months'));
    $lastDay = (int)date('t', strtotime($firstOfTarget));
    return date('Y-m-', strtotime($firstOfTarget)) . str_pad((string)min($day, $lastDay), 2, '0', STR_PAD_LEFT);
}

function days_between($from, $to = null) {
    if (!$from) return null;
    $to = $to ?: today();
    return (int) floor((strtotime($to) - strtotime($from)) / 86400);
}

// ---------- Flash messages ----------
function flash($msg, $type = 'success', $undo = null) {
    $_SESSION['flash'][] = ['msg' => $msg, 'type' => $type, 'undo' => $undo];
}

/**
 * ↩ Undo for a delete that touches no money: the deleted rows are kept in the
 * session for ten minutes and put back exactly (same ids) by undo.php. Only
 * the tables listed in undo.php can come back this way.
 * $sets = [table => [row, row...]]. Returns the token for flash().
 */
function undo_keep($label, array $sets) {
    $tok = bin2hex(random_bytes(8));
    $_SESSION['undo'] = ['t' => $tok, 'at' => time(), 'label' => $label, 'sets' => $sets, 'uid' => current_user()['id'] ?? 0];
    // ...and in the recycle bin for 30 days, for the owner (recycle.php)
    try { q('INSERT INTO recycle_bin (label, sets, user_id) VALUES (?,?,?)', [mb_substr($label, 0, 120), json_encode($sets, JSON_UNESCAPED_UNICODE), current_user()['id'] ?? null]); } catch (Exception $e) { /* before v89 */ }
    return $tok;
}

/** The tables a deleted record may come back into - only ones that carry no money. */
function recycle_tables() { return ['items', 'parked_bills', 'follow_ups', 'reminders', 'reminder_recipients']; }

/** Put deleted rows back exactly (same ids), all or nothing. Returns '' or what went wrong. */
function recycle_restore(array $sets) {
    foreach (array_keys($sets) as $t) if (!in_array($t, recycle_tables(), true)) return 'This cannot be brought back.';
    $pdo = db(); $own = !$pdo->inTransaction();
    $own ? $pdo->beginTransaction() : $pdo->exec('SAVEPOINT recycle_restore');
    try {
        foreach ($sets as $table => $rows) foreach ($rows as $r) {
            $cols = array_keys($r);
            foreach ($cols as $c) if (!preg_match('/^\w+$/', $c)) throw new Exception('This cannot be brought back.');
            q("INSERT INTO `$table` (`" . implode('`,`', $cols) . '`) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')', array_values($r));
        }
        $own ? $pdo->commit() : $pdo->exec('RELEASE SAVEPOINT recycle_restore');
        return '';
    } catch (Exception $e) { $own ? $pdo->rollBack() : $pdo->exec('ROLLBACK TO SAVEPOINT recycle_restore'); return plain_error($e); }
}
function get_flashes() {
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

// ---------- CSRF ----------
function csrf_token() {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}
function csrf_field() {
    return '<input type="hidden" name="csrf" value="' . csrf_token() . '">';
}
function csrf_check() {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        // api.php (Bearer-token REST/mobile API) and razorpay_webhook.php
        // (HMAC-signature-verified inbound webhook) authenticate every
        // request their own way and have no browser session/CSRF token to
        // check against - both are genuinely different trust boundaries
        // from the rest of this cookie-session-based app.
        $exempt = ['api.php', 'razorpay_webhook.php', 'wa_webhook.php', 'telegram_webhook.php',
                   'voice_answer.php', 'voice_webhook.php', 'voice_gather.php', 'voice_in.php', 'voice_talk.php',
                   'upi_hook.php'];   // the shop phone's SMS forwarder: checks its own secret key
        if (in_array(basename($_SERVER['SCRIPT_NAME'] ?? ''), $exempt, true)) return;
        if (!hash_equals(csrf_token(), (string)post('csrf'))) {
            http_response_code(400);
            die('Invalid request (CSRF). Go back and try again.');
        }
    }
}

// ---------- Settings ----------
// Third-party credentials are encrypted at rest (AES-256 via the same
// vault_encrypt/vault_decrypt pair the site-credential vault uses), so a
// database dump - including the nightly backup - never carries a usable
// live key. Encryption and decryption happen INSIDE setting()/set_setting(),
// which is why no call site changed: every existing setting('meta_wa_token')
// keeps returning the plain token. Values stored before this change stay
// readable and are upgraded in place by secrets_encrypt_existing().
const SECRET_PREFIX = 'enc:v1:';

function secret_setting_keys() {
    return ['meta_wa_token', 'razorpay_key_secret', 'razorpay_webhook_secret', 'gemini_api_key',
            'gemini_api_key_paid', 'wa_api_key', 'tg_bot_token', 'ocr_api_key', 'google_cse_key',
            'smtp_pass', 'wa_session_id', 'backup_passphrase', 'vobiz_auth_token', 'vobiz_webhook_secret', 'cpanel_token',
            'portal_secret', 'gdrive_client_secret', 'gdrive_refresh_token', 'shiprocket_password', 'shiprocket_token', 'imap_pass', 'upi_hook_secret', 'feeds_token', 'ak_earn_site_secret', 'turnstile_secret', 'meta_capi_token'];
}
function is_secret_setting($name) { return in_array($name, secret_setting_keys(), true); }

/** The town the shop is in: its setting, else its first location's city;
 *  the owner's own shop falls back to Dwarka, another shop to nothing. */
function shop_city() {
    static $c = null;
    if ($c === null) {
        $c = trim((string)setting('shop_city', ''));
        if ($c === '') { try { $c = trim((string)val('SELECT city FROM locations ORDER BY id LIMIT 1')); } catch (Exception $e) { $c = ''; } }
        if ($c === '' && !(function_exists('tenant_active') && tenant_active())) $c = 'Dwarka';
    }
    return $c;
}
/** Google site-verification codes (Merchant Center / Search Console), as saved in Settings → Online Store. */
function site_verify_codes() {
    $out = [];
    foreach (preg_split('/[\s,]+/', (string)setting('google_site_verification', '')) as $c) if (preg_match('/^[A-Za-z0-9_-]{20,100}$/', $c)) $out[] = $c;
    return array_slice(array_unique($out), 0, 5);
}
/** Courier delivery to all of India (Settings → Online Store): on/off, the charge per order, the return days. */
function store_ship_india() { return setting('store_ship_india', '0') === '1'; }
function store_ship_charge() { return max(0, round((float)setting('store_ship_charge', '0'), 2)); }
/** PIN codes with free home delivery (Settings → Online Store). The owner's own shop starts with Dwarka, 361335; another shop on the platform with none. */
function store_free_pins($text = null) {
    preg_match_all('/(?<!\d)[1-9]\d{5}(?!\d)/', (string)($text ?? setting('store_free_pins', function_exists('tenant_active') && tenant_active() ? '' : '361335')), $m);
    return array_slice(array_values(array_unique($m[0])), 0, 100);
}
/** The charge in words: "Rs 99.00 per order, free for PIN code 361335". */
function store_ship_rule() {
    if (($ch = store_ship_charge()) <= 0) return 'free delivery';
    $free = store_free_pins();
    return 'Rs ' . money($ch) . ' per order' . ($free ? ', free for PIN code' . (count($free) > 1 ? 's ' : ' ') . implode(', ', $free) : '');
}
function store_return_days() { return max(0, min(90, (int)setting('store_return_days', '0'))); }
/** Opening hours as typed in Settings ("Mo-Sa 09:00-20:00; Su 10:00-13:00"). The owner's own
 *  shop starts with the hours its other sites (akdwk.in, akcomputerindia.in) publish. */
function store_hours_raw() {
    $h = trim((string)setting('store_hours', ''));
    return $h !== '' ? $h : (function_exists('tenant_active') && tenant_active() ? '' : 'Mo-Sa 09:00-20:00');
}
/** [[days[], open, close], ...] read from store_hours_raw(). */
function store_hours_rules() {
    $all = ['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su']; $out = [];
    foreach (array_filter(array_map('trim', explode(';', store_hours_raw()))) as $rule) {
        if (!preg_match('/^([A-Za-z,-]+)\s+(\d{2}:\d{2})-(\d{2}:\d{2})$/', $rule, $m)) continue;
        $days = [];
        foreach (explode(',', $m[1]) as $part) {
            $ab = explode('-', $part); $i = array_search($ab[0], $all, true); $j = array_search($ab[1] ?? $ab[0], $all, true);
            if ($i === false || $j === false) continue;
            for ($k = $i; ; $k = ($k + 1) % 7) { $days[] = $all[$k]; if ($k === $j) break; }
        }
        if ($days) $out[] = [array_values(array_unique($days)), $m[2], $m[3]];
    }
    return $out;
}
/** "Monday to Saturday, 9:00 AM - 8:00 PM" for people. */
function store_hours_text() {
    $names = ['Mo' => 'Monday', 'Tu' => 'Tuesday', 'We' => 'Wednesday', 'Th' => 'Thursday', 'Fr' => 'Friday', 'Sa' => 'Saturday', 'Su' => 'Sunday'];
    $t = fn($x) => date('g:i A', strtotime($x));
    $parts = [];
    foreach (store_hours_rules() as [$d, $o, $c]) {
        $parts[] = (count($d) > 2 ? $names[$d[0]] . ' to ' . $names[end($d)] : implode(' and ', array_map(fn($x) => $names[$x], $d))) . ', ' . $t($o) . ' – ' . $t($c);
    }
    return implode('; ', $parts);
}
/** The shop's PIN code: Settings, else the one written in its address. */
function store_pincode() {
    $p = trim((string)setting('store_pincode', ''));
    if ($p !== '') return $p;
    try { $a = (string)val('SELECT address FROM companies WHERE is_active = 1 ORDER BY id LIMIT 1'); } catch (Exception $e) { $a = ''; }
    if (preg_match('/(?<!\d)[1-9]\d{5}(?!\d)/', $a, $m)) return $m[0];
    return function_exists('tenant_active') && tenant_active() ? '' : '361335';
}
/** A phone number written for Google: "+919978123146". */
function phone_e164($ph) {
    $d = preg_replace('/\D/', '', (string)$ph);
    if (strlen($d) === 11 && $d[0] === '0') $d = substr($d, 1);
    if (strlen($d) === 10) return '+91' . $d;
    if (strlen($d) === 12 && strpos($d, '91') === 0) return '+' . $d;
    return $d !== '' ? '+' . ltrim($d, '+') : '';
}
/** One sentence on where the shop delivers, for the product page, the FAQ and the policy page. */
function store_delivery_line($city = null) {
    $city = $city ?: (shop_city() ?: 'our town');
    if (!store_ship_india()) return "We deliver in $city and nearby, or keep it ready for pickup at the shop.";
    return 'We deliver all over India by courier (' . (store_ship_charge() > 0 ? 'courier charge ' : '') . store_ship_rule()
         . "), deliver locally in $city, or keep it ready for pickup at the shop.";
}
/** "Dwarka, Gujarat" - the town and state, for pages and messages. */
function shop_place() {
    $state = trim((string)setting('shop_state', function_exists('tenant_active') && tenant_active() ? '' : 'Gujarat'));
    return trim(shop_city() . ($state !== '' ? ', ' . $state : ''), ', ');
}
/** "We deal in" on the bill: the owner's own list, a setting (comma separated),
 *  or another shop's first categories. At most six words. */
function bill_deal_in() {
    $s = trim((string)setting('bill_deal_in', ''));
    if ($s !== '') return array_slice(array_values(array_filter(array_map('trim', explode(',', $s)))), 0, 6);
    if (!(function_exists('tenant_active') && tenant_active())) return ['Computers', 'Laptops', 'Accessories', 'CCTV', 'Networking', 'AMC'];
    try { return array_slice(array_column(all('SELECT name FROM categories ORDER BY id LIMIT 6'), 'name'), 0, 6); } catch (Exception $e) { return []; }
}
/** The name in the round stamp on the bill. */
function bill_stamp_name() {
    $s = trim((string)setting('bill_stamp_name', ''));
    if ($s !== '') return mb_strtoupper($s);
    if (!(function_exists('tenant_active') && tenant_active())) return 'AK COMPUTER';
    return mb_strtoupper(mb_substr((string)setting('app_name', ''), 0, 18));
}
/** The small "Powered by" line under another shop's bills and store - none
 *  for the owner's own shop, none on a white-label plan that switched it off. */
function powered_by_line() {
    if (!(function_exists('tenant_active') && tenant_active())) return '';
    if (setting('hide_powered_by', '0') === '1' && function_exists('tenant_plan') && !empty(tenant_plan()['white_label'])) return '';
    return (string)(pval("SELECT value FROM settings WHERE name = 'platform_powered_by'") ?? 'Powered by AK Computer');
}

/** What the shop is, in a few words, for AI prompts and descriptions. */
function shop_trade() {
    $t = trim((string)setting('shop_trade', ''));
    if ($t !== '') return $t;
    $type = setting('business_type', function_exists('tenant_active') && tenant_active() ? 'general' : 'computer');
    if (function_exists('business_packs') || is_file(__DIR__ . '/business_packs.php')) {
        require_once __DIR__ . '/business_packs.php';
        if ($type === 'computer') return 'computer & CCTV shop';
        $p = business_packs()[$type] ?? null;
        if ($p && $type !== 'general') return strtolower($p[1]);
    }
    return 'shop';
}

function setting($name, $default = '', $poke = null) {
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        foreach (all('SELECT name, value FROM settings') as $r) {
            $v = $r['value'];
            if (is_string($v) && strncmp($v, SECRET_PREFIX, strlen(SECRET_PREFIX)) === 0) {
                $v = vault_decrypt(substr($v, strlen(SECRET_PREFIX)));
            }
            $cache[$r['name']] = $v;
        }
    }
    // set_setting() calls this to keep the in-request cache honest - without
    // it, a value written and re-read in the same request returns the stale
    // one, which silently defeated the dashboard result cache.
    if ($poke !== null) { $cache[$name] = $poke; return $poke; }
    return array_key_exists($name, $cache) ? $cache[$name] : $default;
}
function set_setting($name, $value) {
    $stored = (string)$value;
    if (is_secret_setting($name) && $stored !== '') {
        $enc = vault_encrypt($stored);
        if ($enc !== '') $stored = SECRET_PREFIX . $enc; // openssl missing -> store as before rather than lose the key
    }
    q('INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)', [$name, $stored]);
    setting($name, '', (string)$value); // keep the in-request cache in step (plaintext side)
}

/** Encrypt a backup blob in the SAME "AKENC1" container the manual
 *  Settings download and its decrypt tool already use, so one file format
 *  and one decrypt path serve both. Returns the raw encrypted bytes. */
function backup_encrypt($sql, $passphrase) {
    $salt = random_bytes(16);
    $iv = random_bytes(16);
    $key = hash_pbkdf2('sha256', $passphrase, $salt, 100000, 32, true);
    $cipher = openssl_encrypt($sql, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
    return $cipher === false ? '' : "AKENC1" . $salt . $iv . $cipher;
}

/** One-time upgrade of secrets already sitting in the table as plaintext.
 *  Idempotent and cheap (skips anything already encrypted); called by the
 *  migration runner and by the cron housekeeping job. */
function secrets_encrypt_existing() {
    $n = 0;
    foreach (secret_setting_keys() as $k) {
        try {
            $raw = val('SELECT value FROM settings WHERE name = ?', [$k]);
            if ($raw === null || $raw === '' ) continue;
            if (strncmp($raw, SECRET_PREFIX, strlen(SECRET_PREFIX)) === 0) continue; // already done
            $enc = vault_encrypt($raw);
            if ($enc === '') continue;
            q('UPDATE settings SET value = ? WHERE name = ?', [SECRET_PREFIX . $enc, $k]);
            $n++;
        } catch (Exception $e) { /* never block a page over this */ }
    }
    return $n;
}

// ---------- Per-user preferences (theme, dashboard layout, etc.) ----------
function user_pref($user_id, $key, $default = null) {
    $v = val('SELECT pref_value FROM user_preferences WHERE user_id = ? AND pref_key = ?', [$user_id, $key]);
    return $v === null ? $default : $v;
}
function set_user_pref($user_id, $key, $value) {
    q('INSERT INTO user_preferences (user_id, pref_key, pref_value) VALUES (?,?,?)
       ON DUPLICATE KEY UPDATE pref_value = VALUES(pref_value)', [$user_id, $key, $value]);
}

// ---------- Saved filters (per user, per page) ----------
// $page is a short stable key (e.g. "sales", "parties", "reports_cashbook")
// distinguishing where a saved filter applies - it's stored alongside the
// filter so a "Daily Sales" saved view never shows up on "Cashbook".
function render_saved_filters($user_id, $page) {
    $filters = all('SELECT * FROM saved_filters WHERE user_id = ? AND page = ? ORDER BY id DESC', [$user_id, $page]);
    ob_start();
    ?>
    <div class="saved-filters no-print">
      <?php foreach ($filters as $f): ?>
      <span class="saved-filter-chip">
        <a href="?<?= e($f['query_string']) ?>"><?= e($f['name']) ?></a>
        <button type="button" class="saved-filter-del" data-id="<?= (int)$f['id'] ?>" title="Delete this saved filter">×</button>
      </span>
      <?php endforeach; ?>
      <button type="button" class="btn btn-sm btn-outline" onclick="saveCurrentFilter(<?= json_encode($page, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>)">💾 Save current filter</button>
    </div>
    <?php
    return ob_get_clean();
}

// ---------- Activity log ----------
function log_activity($action, $details = '') {
    $uid = $_SESSION['user_id'] ?? null;
    q('INSERT INTO activity_log (user_id, action, details, ip_address, user_agent) VALUES (?, ?, ?, ?, ?)',
      [$uid, $action, mb_substr($details, 0, 500), function_exists('client_ip') ? client_ip() : '', function_exists('client_user_agent') ? client_user_agent() : '']);
}

// ---------- Document numbers ----------
function doc_no($prefix, $id) {
    return $prefix . '-' . str_pad($id, 5, '0', STR_PAD_LEFT);
}

// ---------- Stock helpers (always use inside a transaction for documents) ----------
/** $unit_cost is optional - when given on a positive delta, a FIFO/weighted-
 *  average cost layer is recorded (stock_layer_consume() reads it back on a
 *  negative delta). Every existing call site keeps working unchanged since
 *  this is purely additive; the Stock Report/COGS only start using it once
 *  Settings > Inventory has costing_method switched off "current". */
/** Longest text each item field can hold (install/upgrade_v95.sql). */
function item_text_limits() {
    return ['name' => [255, 'Item name'], 'brand' => [120, 'Brand'], 'model' => [120, 'Model'],
            'unit' => [20, 'Unit'], 'hsn' => [20, 'HSN code'], 'barcode' => [64, 'Barcode']];
}

function adjust_stock($item_id, $location_id, $delta, $ref_type, $ref_id = null, $note = '', $unit_cost = null) {
    // The goods have to land on a real shelf. Every screen works out the
    // location as "the one on the form, else the user's own" - and an admin
    // with no location of their own makes that 0. A stock row at location 0
    // still counts in every total, so nothing looks wrong, but it shows up in
    // no location-wise view and the serials that came with it can be picked
    // on no screen: the item says "1 in stock" and the bill says "none here".
    $location_id = stock_home_location($location_id, $item_id);
    q('INSERT INTO stock (item_id, location_id, qty) VALUES (?, ?, ?)
       ON DUPLICATE KEY UPDATE qty = qty + VALUES(qty)', [$item_id, $location_id, $delta]);
    q('INSERT INTO stock_ledger (item_id, location_id, change_qty, ref_type, ref_id, note, created_by)
       VALUES (?, ?, ?, ?, ?, ?, ?)',
      [$item_id, $location_id, $delta, $ref_type, $ref_id, $note, $_SESSION['user_id'] ?? null]);
    if ($delta > 0 && $unit_cost !== null) {
        stock_layer_add($item_id, $location_id, $delta, $unit_cost, $ref_type, $ref_id);
    }
}

/**
 * Who may accept this handover.
 *
 * ONE rule, used by both the POST handler and the screen that draws the OTP
 * box. They disagreed before: the handler let the staff member accept an
 * "issue", but the screen only ever drew the box for someone with
 * handover.accept - so the staff member the stock was issued TO opened the
 * page, was told "accept this from your My Stock page", and found no way to
 * type the OTP anywhere on it. Reported from the shop floor as
 * "OTP enter karva no option j nay avto".
 *
 * An issue is still acceptable ONLY by the staff member it is for. That is the
 * whole point of the OTP - it proves the person physically took the goods -
 * and no admin permission overrides it.
 */
function handover_can_accept(array $h, $u = null) {
    $cur = current_user();
    $u = $u ?: $cur;
    if (!$u || ($h['status'] ?? '') !== 'pending') return false;
    // can() always answers for the LOGGED-IN user, so a permission may only be
    // granted when $u IS that user. Asked about somebody else, this falls back
    // to the identity check alone rather than handing them a permission nobody
    // verified - conservative on purpose.
    $isCurrent = $cur && (int)$cur['id'] === (int)$u['id'];
    if (($h['type'] ?? '') === 'issue') {
        // The staff member it was issued to, obviously. And ALSO whoever holds
        // handover.accept - the owner asked for this twice from the shop floor:
        // the staff member had the OTP on WhatsApp and could not, or would not,
        // open their own screen, and the stock sat in limbo counting nowhere.
        //
        // This is not a bypass. The correct OTP is still required, and it only
        // ever went to the staff member's phone - so the owner has to have it
        // read out to them, which is exactly the proof the OTP exists to give.
        // What changes is only WHO may type it in. accepted_by records the
        // person who did, so the trail still says what really happened.
        return (int)$h['staff_id'] === (int)$u['id'] || ($isCurrent && can('handover.accept'));
    }
    return $isCurrent && can('handover.accept');   // returns and transfers are accepted at the shop
}

/** Is this person accepting on someone else's behalf? Used to say so on the
 *  screen and to mark it in the activity log. */
function handover_accepting_for_other(array $h, $u = null) {
    $u = $u ?: current_user();
    return $u && ($h['type'] ?? '') === 'issue' && (int)$h['staff_id'] !== (int)$u['id'];
}

/**
 * What the PUBLIC website should say about one product's availability.
 *
 * Every product card used to read "✔ In stock" whatever the shelf held,
 * including items that ran out months ago - so a customer who came in for one
 * was told something untrue by our own website. This is the one place that
 * decides, so the catalogue grid and the product page can never disagree.
 *
 * Returns [class, text, note]. Services have no shelf and never claim a
 * quantity. An item that is OUT says so whether or not quantities are shown -
 * that half is honesty, not a display preference.
 */
function web_stock_line($it, array $stockMap, $showQty = true) {
    if (($it['item_type'] ?? '') === 'service') return ['svc', '🛠️ Service', ''];
    $q = (float)($stockMap[(int)$it['id']] ?? 0);
    if ($q <= 0) return ['out', '✖ Out of stock', 'We can order it for you'];
    $n = rtrim(rtrim(number_format($q, 2), '0'), '.');
    $unit = trim((string)($it['unit'] ?? ''));
    return ['in', $showQty ? '✔ ' . $n . ' ' . ($unit !== '' ? $unit : 'Qty') . ' in stock' : '✔ In stock', ''];
}

/** Stock for every item in ONE query - the website lists hundreds of products
 *  and must never ask per card. */
function web_stock_map() {
    $out = [];
    foreach (all('SELECT item_id, SUM(qty) q FROM stock GROUP BY item_id') as $s)
        $out[(int)$s['item_id']] = (float)$s['q'];
    return $out;
}

/** Does the shop want exact quantities on its public pages? The owner asked
 *  for them, so this defaults ON - but it is a public page, competitors
 *  included, so it can be turned off in Settings without touching code. */
function web_show_qty() { return setting('store_show_qty', '1') === '1'; }

/**
 * Stock that has left one place and not yet arrived anywhere - the items on
 * pending handovers.
 *
 * A handover removes stock from the source the moment it is created, and only
 * adds it to the destination when the OTP is accepted. In between, the goods
 * count in NEITHER place, which is correct (they cannot be sold twice) but was
 * completely invisible: the shop showed 0, the godown showed nothing, and the
 * only honest answer - "it is on HO-00015, waiting to be accepted" - appeared
 * on no screen at all.
 */
function stock_in_transit($item_id = null) {
    $where = $item_id ? ' AND hi.item_id = ' . (int)$item_id : '';
    return all("SELECT h.id, h.handover_no, h.type, h.created_at, hi.item_id, hi.qty,
                       i.name item_name, l.name from_loc, tl.name to_loc, us.name staff_name
                FROM handover_items hi
                JOIN handovers h ON h.id = hi.handover_id AND h.status = 'pending'
                JOIN items i ON i.id = hi.item_id
                LEFT JOIN locations l ON l.id = h.location_id
                LEFT JOIN locations tl ON tl.id = h.to_location_id
                LEFT JOIN users us ON us.id = h.staff_id
                WHERE 1 $where
                ORDER BY h.id DESC");
}

/** Where a transit row is headed, in the owner's words. */
function transit_destination(array $t) {
    if ($t['type'] === 'issue') return trim((string)$t['staff_name']) !== '' ? $t['staff_name'] : 'Staff';
    if ($t['type'] === 'transfer') return trim((string)$t['to_loc']) !== '' ? $t['to_loc'] : 'Other location';
    return trim((string)$t['from_loc']) !== '' ? $t['from_loc'] : 'Shop';
}

function adjust_staff_stock($user_id, $item_id, $delta, $ref_type, $ref_id = null, $note = '') {
    q('INSERT INTO staff_stock (user_id, item_id, qty) VALUES (?, ?, ?)
       ON DUPLICATE KEY UPDATE qty = qty + VALUES(qty)', [$user_id, $item_id, $delta]);
    q('INSERT INTO stock_ledger (item_id, user_id, change_qty, ref_type, ref_id, note, created_by)
       VALUES (?, ?, ?, ?, ?, ?, ?)',
      [$item_id, $user_id, $delta, $ref_type, $ref_id, $note, $_SESSION['user_id'] ?? null]);
}

/** Cache-busting version for a file in assets/ - the file's own mtime, so
 *  every "Settings > Update" automatically forces phones to fetch the new
 *  CSS/JS instead of serving a stale 7-day-cached copy (that stale cache is
 *  how a fixed bug kept LOOKING broken on the owner's phone). */
/** Is this page open inside the shop's own Android app? (its WebView says so
 *  in the user agent). Used only to lend the page the app's printer, voice
 *  typing and file saving - never to decide what someone may see or do. */
function in_phone_app() { return strpos((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 'AKShopApp/') !== false; }

function asset_v($file) {
    static $c = [];
    if (!isset($c[$file])) { $v = @filemtime(__DIR__ . '/../assets/' . $file); $c[$file] = $v ?: 1; }
    return $c[$file];
}

/** sale_items.location_id ships in migrate v45 - detect it so billing keeps
 *  working on the live site between "Update" (new code) and "Migrate". */
function sale_line_loc_ready() {
    static $ok = null;
    if ($ok === null) { try { q('SELECT location_id FROM sale_items LIMIT 1'); $ok = true; } catch (Exception $e) { $ok = false; } }
    return $ok;
}

function stock_qty($item_id, $location_id) {
    return (float) (val('SELECT qty FROM stock WHERE item_id = ? AND location_id = ?', [$item_id, $location_id]) ?? 0);
}
function staff_stock_qty($user_id, $item_id) {
    return (float) (val('SELECT qty FROM staff_stock WHERE user_id = ? AND item_id = ?', [$user_id, $item_id]) ?? 0);
}

// ---------- FIFO / weighted-average cost layers (additive, opt-in) ----------
function stock_layer_add($item_id, $location_id, $qty, $unit_cost, $ref_type = '', $ref_id = null) {
    q('INSERT INTO stock_cost_layers (item_id, location_id, qty_remaining, unit_cost, ref_type, ref_id) VALUES (?,?,?,?,?,?)',
      [$item_id, $location_id, $qty, $unit_cost, $ref_type, $ref_id]);
}
/** Consumes $qty worth of layers (oldest first) for one item/location and
 *  returns the blended unit cost of what was actually consumed - null if no
 *  layers exist yet (caller should fall back to items.purchase_price, same
 *  as before this feature existed). For costing_method='weighted_avg' the
 *  blended cost is effectively the pool average anyway since every
 *  remaining layer is consumed proportionally in id order. */
function stock_layer_consume($item_id, $location_id, $qty) {
    $layers = all('SELECT * FROM stock_cost_layers WHERE item_id = ? AND location_id = ? AND qty_remaining > 0 ORDER BY id ASC', [$item_id, $location_id]);
    if (!$layers) return null;
    $remaining = $qty;
    $costTotal = 0;
    $qtyTaken = 0;
    foreach ($layers as $l) {
        if ($remaining <= 0) break;
        $take = min($remaining, (float)$l['qty_remaining']);
        q('UPDATE stock_cost_layers SET qty_remaining = qty_remaining - ? WHERE id = ?', [$take, $l['id']]);
        $costTotal += $take * (float)$l['unit_cost'];
        $qtyTaken += $take;
        $remaining -= $take;
    }
    if ($qtyTaken <= 0) return null;
    // whatever couldn't be covered by layers (oversold beyond tracked stock)
    // is priced at the last known layer cost, so the average stays sane
    if ($remaining > 0) $costTotal += $remaining * (float)end($layers)['unit_cost'];
    return $costTotal / $qty;
}
/** Current inventory value from remaining cost layers for one item, across
 *  every location (or one, if given) - used by the FIFO/WA valuation view. */
function stock_layer_value($item_id, $location_id = null) {
    $sql = 'SELECT COALESCE(SUM(qty_remaining * unit_cost),0) FROM stock_cost_layers WHERE item_id = ? AND qty_remaining > 0';
    $params = [$item_id];
    if ($location_id) { $sql .= ' AND location_id = ?'; $params[] = $location_id; }
    return (float)val($sql, $params);
}

// Stock reservations were removed (unused for this shop) - available = on-hand.
function stock_available_qty($item_id, $location_id) {
    return stock_qty($item_id, $location_id);
}

// ---------- Low stock (shared by the header bell, the Low Stock report and
// reorder suggestions - one query instead of three near-duplicates) ----------
function low_stock_items($location_id = null) {
    if ($location_id) {
        return all("SELECT i.*, COALESCE(s.qty,0) q,
                     (SELECT pt.name FROM purchases pu JOIN purchase_items pi2 ON pi2.purchase_id = pu.id
                      JOIN parties pt ON pt.id = pu.party_id WHERE pi2.item_id = i.id AND pu.is_cancelled = 0
                      ORDER BY pu.purchase_date DESC, pu.id DESC LIMIT 1) last_supplier
                     FROM items i LEFT JOIN stock s ON s.item_id = i.id AND s.location_id = ?
                     WHERE i.is_active = 1 AND i.item_type <> 'service' AND i.min_stock > 0
                     HAVING q < i.min_stock ORDER BY q", [$location_id]);
    }
    return all("SELECT i.*, COALESCE(SUM(s.qty),0) q,
                (SELECT pt.name FROM purchases pu JOIN purchase_items pi2 ON pi2.purchase_id = pu.id
                 JOIN parties pt ON pt.id = pu.party_id WHERE pi2.item_id = i.id AND pu.is_cancelled = 0
                 ORDER BY pu.purchase_date DESC, pu.id DESC LIMIT 1) last_supplier
                FROM items i LEFT JOIN stock s ON s.item_id = i.id
                WHERE i.is_active = 1 AND i.item_type <> 'service' AND i.min_stock > 0 GROUP BY i.id HAVING q < i.min_stock ORDER BY q");
}

// ---------- OTP ----------
function create_otp($purpose, $target, $minutes = 10) {
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    q('UPDATE otp_codes SET used = 1 WHERE purpose = ? AND target = ? AND used = 0', [$purpose, $target]);
    q('INSERT INTO otp_codes (purpose, target, code, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ? MINUTE))',
      [$purpose, $target, $code, $minutes]);
    return $code;
}
function verify_otp($purpose, $target, $code) {
    // look up the active (unused, unexpired) code for this purpose/target
    // regardless of whether $code matches yet, so wrong tries can be
    // counted against it and it gets locked out after too many guesses
    $r = row('SELECT * FROM otp_codes WHERE purpose = ? AND target = ? AND used = 0 AND expires_at > NOW()
              ORDER BY id DESC LIMIT 1', [$purpose, $target]);
    if (!$r || (int)$r['attempts'] >= 5) return false;
    if (!hash_equals($r['code'], trim((string)$code))) {
        q('UPDATE otp_codes SET attempts = attempts + 1 WHERE id = ?', [$r['id']]);
        return false;
    }
    q('UPDATE otp_codes SET used = 1 WHERE id = ?', [$r['id']]);
    return true;
}

// ---------- Amount in words (Indian system) ----------
/** "Fifty Eight Thousand Five Hundred Rupees Only". Worked in whole paise so
 *  no float can shift a rupee, and read back before it is returned: if the
 *  words do not say the same amount as the figure (reported on a printed bill,
 *  21-11-2026: Rs 58,500.00 printed as "Seven Hundred Seventy Six Rupees"),
 *  the bill shows the amount in figures instead and the mismatch is logged -
 *  a customer is never handed words that disagree with the total. */
function amount_in_words($num) {
    if (is_string($num)) $num = str_replace([',', ' ', '₹', 'Rs'], '', $num);   // "58,500.00" is 58500, not 58
    $p = (int)round(round((float)$num, 2) * 100);
    $words = amount_words_build(intdiv(abs($p), 100), abs($p) % 100);
    if (amount_words_value($words) !== abs($p)) {
        error_log('amount_in_words mismatch: ' . var_export($num, true) . ' -> ' . $words);
        return 'Rupees ' . money(abs($p) / 100) . ' Only';
    }
    return $words;
}

function amount_words_build($rupees, $paise) {
    if ($rupees === 0 && $paise === 0) return 'Zero Rupees Only';
    $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve',
             'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
    $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
    $two = fn($n) => $n < 20 ? $ones[$n] : trim($tens[intdiv($n, 10)] . ' ' . $ones[$n % 10]);
    $out = '';
    $n = $rupees;
    if ($n >= 10000000) { $out .= preg_replace('/ Rupees Only$/', '', amount_words_build(intdiv($n, 10000000), 0)) . ' Crore '; $n %= 10000000; }   // 100 crore and up read as "One Hundred Crore"
    if ($n >= 100000) { $out .= $two(intdiv($n, 100000)) . ' Lakh '; $n %= 100000; }
    if ($n >= 1000) { $out .= $two(intdiv($n, 1000)) . ' Thousand '; $n %= 1000; }
    if ($n >= 100) { $out .= $ones[intdiv($n, 100)] . ' Hundred '; $n %= 100; }
    if ($n > 0) $out .= $two($n) . ' ';
    $out = trim(($rupees === 0 ? 'Zero' : trim($out)) . ' Rupees');
    if ($paise > 0) $out .= ' and ' . $two($paise) . ' Paise';
    return trim($out) . ' Only';
}

/** The words read back as paise (58,500.00 -> 5850000), or -1 if unreadable. */
function amount_words_value($words) {
    static $v = null;
    if ($v === null) {
        $v = ['zero' => 0, 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9,
              'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16,
              'seventeen' => 17, 'eighteen' => 18, 'nineteen' => 19, 'twenty' => 20, 'thirty' => 30, 'forty' => 40, 'fifty' => 50,
              'sixty' => 60, 'seventy' => 70, 'eighty' => 80, 'ninety' => 90];
    }
    $read = function ($part) use ($v) {
        $total = 0; $cur = 0;
        foreach (preg_split('/\s+/', strtolower(trim($part)), -1, PREG_SPLIT_NO_EMPTY) as $w) {
            if (isset($v[$w])) $cur += $v[$w];
            elseif ($w === 'hundred') $cur *= 100;
            elseif ($w === 'thousand') { $total += $cur * 1000; $cur = 0; }
            elseif ($w === 'lakh') { $total += $cur * 100000; $cur = 0; }
            elseif ($w === 'crore') { $total = ($total + $cur) * 10000000; $cur = 0; }
            else return -1;
        }
        return $total + $cur;
    };
    if (!preg_match('/^(.*) Rupees(?: and (.+) Paise)? Only$/', trim((string)$words), $m)) return -1;
    $r = $read($m[1]); $pz = isset($m[2]) ? $read($m[2]) : 0;
    return ($r < 0 || $pz < 0) ? -1 : $r * 100 + $pz;
}

// ---------- Party running-account balance ----------
// party_balance(), party_balance_expr(), opening_due() and sale_true_due()
// now live in includes/money.php together with the settlement rules they
// belong with. They are unchanged; see that file for the full explanation.

// ---------- Staff cash wallets & internal money movements ----------
/** How much CASH one staff member is holding right now. Every cash payment
 *  row carries created_by, so the shop's cash naturally partitions by who
 *  collected/spent it; money_transfers moves it between wallets / to-from
 *  the bank / adjusts it. Only status='done' transfers count - a pending
 *  staff handover (waiting for the receiver's OTP) moves nothing yet. */
function staff_cash($userId) {
    $uid = (int)$userId;
    return (float)val("SELECT
        COALESCE((SELECT SUM(amount) FROM payments WHERE mode='cash' AND direction='in' AND created_by=$uid),0)
      - COALESCE((SELECT SUM(amount) FROM payments WHERE mode='cash' AND direction='out' AND created_by=$uid),0)
      - COALESCE((SELECT SUM(amount) FROM expenses WHERE mode='cash' AND created_by=$uid),0)
      + COALESCE((SELECT SUM(amount) FROM money_transfers WHERE status='done' AND to_user_id=$uid AND txn_type IN ('staff_transfer','bank_to_cash')),0)
      - COALESCE((SELECT SUM(amount) FROM money_transfers WHERE status='done' AND from_user_id=$uid AND txn_type IN ('staff_transfer','cash_to_bank')),0)
      + COALESCE((SELECT SUM(amount) FROM money_transfers WHERE status='done' AND from_user_id=$uid AND txn_type='cash_adjust' AND adjust_dir='add'),0)
      - COALESCE((SELECT SUM(amount) FROM money_transfers WHERE status='done' AND from_user_id=$uid AND txn_type='cash_adjust' AND adjust_dir='reduce'),0)");
}

/** Cash in hand across the whole shop (all wallets together) at the END of
 *  $date - or right now when $date is null.
 *
 *  One formula, used both for "what is in the drawer today" and for "what
 *  should have been in the drawer the night we closed on the 3rd". Writing
 *  the second one separately is how the day-close figure and the Cash & Bank
 *  page would come to disagree. */
function cash_in_hand_upto($date = null) {
    $pay = $exp = $mt = '';
    $args = [];
    if ($date) {
        $pay = ' AND pay_date <= ?'; $exp = ' AND exp_date <= ?'; $mt = ' AND txn_date <= ?';
        $args = array_fill(0, 7, $date);   // one for each sub-select below, in order
    }
    return (float)val("SELECT
        COALESCE((SELECT SUM(amount) FROM payments WHERE mode='cash' AND direction='in' $pay),0)
      - COALESCE((SELECT SUM(amount) FROM payments WHERE mode='cash' AND direction='out' $pay),0)
      - COALESCE((SELECT SUM(amount) FROM expenses WHERE mode='cash' $exp),0)
      - COALESCE((SELECT SUM(amount) FROM money_transfers WHERE status='done' AND txn_type='cash_to_bank' $mt),0)
      + COALESCE((SELECT SUM(amount) FROM money_transfers WHERE status='done' AND txn_type='bank_to_cash' $mt),0)
      + COALESCE((SELECT SUM(amount) FROM money_transfers WHERE status='done' AND txn_type='cash_adjust' AND adjust_dir='add' $mt),0)
      - COALESCE((SELECT SUM(amount) FROM money_transfers WHERE status='done' AND txn_type='cash_adjust' AND adjust_dir='reduce' $mt),0)", $args);
}

/** Total cash in hand across the whole shop, right now. */
function total_cash_in_hand() { return cash_in_hand_upto(null); }

/** ONE DAY'S CASH, the way it is counted at closing time.
 *
 *  Opening is not stored anywhere and is not yesterday's counted note - it is
 *  worked out BACKWARDS from the closing figure, so the day always adds up:
 *
 *      opening + received - paid out - expenses - sent to bank
 *              + drawn from bank ± corrections  =  expected
 *
 *  by construction. Storing an opening separately is how a day-book comes to
 *  disagree with the Cash & Bank page after one edited entry. */
function day_close_figures($date) {
    $date = $date ?: today();
    $one = function ($sql, $args) { return (float)val($sql, $args); };
    $f = [
        'date'     => $date,
        'in'       => $one("SELECT COALESCE(SUM(amount),0) FROM payments WHERE mode='cash' AND direction='in' AND pay_date = ?", [$date]),
        'out'      => $one("SELECT COALESCE(SUM(amount),0) FROM payments WHERE mode='cash' AND direction='out' AND pay_date = ?", [$date]),
        'expense'  => $one("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE mode='cash' AND exp_date = ?", [$date]),
        'to_bank'  => $one("SELECT COALESCE(SUM(amount),0) FROM money_transfers WHERE status='done' AND txn_type='cash_to_bank' AND txn_date = ?", [$date]),
        'from_bank'=> $one("SELECT COALESCE(SUM(amount),0) FROM money_transfers WHERE status='done' AND txn_type='bank_to_cash' AND txn_date = ?", [$date]),
        'adj_add'  => $one("SELECT COALESCE(SUM(amount),0) FROM money_transfers WHERE status='done' AND txn_type='cash_adjust' AND adjust_dir='add' AND txn_date = ?", [$date]),
        'adj_less' => $one("SELECT COALESCE(SUM(amount),0) FROM money_transfers WHERE status='done' AND txn_type='cash_adjust' AND adjust_dir='reduce' AND txn_date = ?", [$date]),
    ];
    $f['expected'] = money_r(cash_in_hand_upto($date));
    $f['moved'] = money_r($f['in'] - $f['out'] - $f['expense'] - $f['to_bank'] + $f['from_bank'] + $f['adj_add'] - $f['adj_less']);
    $f['opening'] = money_r($f['expected'] - $f['moved']);
    return $f;
}

/** The note/coin counting slip. One list, used by the counting form and by
 *  anything that prints a past count back. */
function cash_denominations() { return [500, 200, 100, 50, 20, 10, 5, 2, 1]; }

/** What was counted, from the stored "500x4,100x7" string. Returns
 *  [value => count] for the notes that were actually there. */
function cash_denom_parse($s) {
    $out = [];
    foreach (explode(',', (string)$s) as $bit) {
        if (strpos($bit, 'x') === false) continue;
        list($v, $n) = explode('x', $bit, 2);
        if ((int)$v > 0 && (int)$n > 0) $out[(int)$v] = (int)$n;
    }
    return $out;
}

/** Credit cards and admin-only accounts are seen by the main admin alone.
 *  Add to any bank-account list a person picks from or reads. $neverCards:
 *  for defaults (invoice QR, POS, auto-picked bank) a card is never chosen. */
function bank_hide_sql($neverCards = false, $alias = '', $isAdmin = null) {
    $a = $alias !== '' ? $alias . '.' : '';
    $sql = $neverCards ? " AND {$a}account_type <> 'credit_card'" : '';
    $isAdmin = $isAdmin ?? (current_user() && is_full_admin());
    if (!$isAdmin) $sql .= " AND {$a}admin_only = 0 AND {$a}account_type <> 'credit_card'";
    return $sql;
}

/** SQL list of the credit-card account ids, for sums that must leave them out. */
function bank_card_ids_sql() {
    return "(SELECT id FROM bank_accounts WHERE account_type = 'credit_card')";
}

/** One bank account's live balance, transfers and adjustments included.
 *  For a credit card it is minus what is owed on the card. */
function bank_account_balance($bankId) {
    $bid = (int)$bankId;
    return (float)val("SELECT b.opening_balance
      + COALESCE((SELECT SUM(amount) FROM payments WHERE bank_account_id=b.id AND direction='in'),0)
      - COALESCE((SELECT SUM(amount) FROM payments WHERE bank_account_id=b.id AND direction='out'),0)
      - COALESCE((SELECT SUM(amount) FROM expenses WHERE bank_account_id=b.id),0)
      + COALESCE((SELECT SUM(amount) FROM money_transfers WHERE status='done' AND to_bank_id=b.id AND txn_type IN ('cash_to_bank','bank_to_bank')),0)
      - COALESCE((SELECT SUM(amount) FROM money_transfers WHERE status='done' AND from_bank_id=b.id AND txn_type IN ('bank_to_cash','bank_to_bank')),0)
      + COALESCE((SELECT SUM(amount) FROM money_transfers WHERE status='done' AND to_bank_id=b.id AND txn_type='bank_adjust' AND adjust_dir='add'),0)
      - COALESCE((SELECT SUM(amount) FROM money_transfers WHERE status='done' AND to_bank_id=b.id AND txn_type='bank_adjust' AND adjust_dir='reduce'),0)
      FROM bank_accounts b WHERE b.id = ?", [$bid]);
}

/** Everything that took money OUT of one bank account between two dates -
 *  expenses, payments to parties, cash withdrawn / transfers - newest first, in
 *  the shape of the expense list, so it can be checked against the bank's own
 *  statement. The same entries bank_account_balance() takes off. */
function bank_out_rows($bankId, $from, $to, $limit = 0) {
    $b = (int)$bankId;
    return all("SELECT z.*, u.name by_name FROM (
        SELECT 'expense' kind, id, exp_date, category, amount, mode, bank_account_id, notes, created_by, created_at, NULL ref_type, NULL ref_id, NULL party_id
          FROM expenses WHERE bank_account_id = $b AND exp_date BETWEEN ? AND ?
        UNION ALL
        SELECT 'payment', p.id, p.pay_date, IF(pt.name IS NULL, 'Payment out', CONCAT('Paid to ', pt.name)), p.amount, p.mode, p.bank_account_id, p.notes, p.created_by, p.created_at, p.ref_type, p.ref_id, p.party_id
          FROM payments p LEFT JOIN parties pt ON pt.id = p.party_id
         WHERE p.bank_account_id = $b AND p.direction = 'out' AND p.pay_date BETWEEN ? AND ?
        UNION ALL
        SELECT 'transfer', t.id, t.txn_date, CASE t.txn_type WHEN 'bank_to_cash' THEN 'Cash withdrawn' WHEN 'bank_to_bank' THEN CONCAT('Transfer to ', COALESCE(tb.account_name, 'bank')) ELSE 'Balance adjusted (less)' END,
               t.amount, 'transfer', $b, t.notes, t.created_by, t.created_at, NULL, NULL, NULL
          FROM money_transfers t LEFT JOIN bank_accounts tb ON tb.id = t.to_bank_id
         WHERE t.status = 'done' AND t.txn_date BETWEEN ? AND ?
           AND ((t.from_bank_id = $b AND t.txn_type IN ('bank_to_cash','bank_to_bank')) OR (t.to_bank_id = $b AND t.txn_type = 'bank_adjust' AND t.adjust_dir = 'reduce'))
      ) z LEFT JOIN users u ON u.id = z.created_by ORDER BY z.exp_date DESC, z.created_at DESC, z.id DESC" . ($limit ? ' LIMIT ' . (int)$limit : ''),
      [$from, $to, $from, $to, $from, $to]);
}

/** Unpaid amount on walk-in bills (no party attached) - can't be collected
 *  via Payment-In (there's no party to pick); shown separately so totals
 *  stay honest instead of silently disagreeing across pages. */
/** The name printed on a bill: the party's CURRENT name when the bill has a
 *  party (so renaming or merging a party fixes all its bills), else the name
 *  typed on the walk-in bill. */
function bill_name(array $sale) {
    return (!empty($sale['party_id']) && !empty($sale['party_name']) ? $sale['party_name'] : '') ?: ($sale['customer_name'] ?? '') ?: 'Walk-in Customer';
}

/** The bill's own note, small at the very bottom (the shop's reference, not the customer's name). */
function bill_foot_note(array $sale) {
    $n = trim(preg_replace('/\s+/', ' ', (string)($sale['notes'] ?? '')));
    return $n === '' ? '' : '  |  ' . mb_substr($n, 0, 70);
}

function walkin_due() {
    return (float)val("SELECT COALESCE(SUM(total - paid), 0) FROM sales WHERE party_id IS NULL AND status <> 'paid' AND is_cancelled = 0");
}

// ---------- Reports: shared Firm/Party/Status filter builder ----------
// Used by both reports.php and report_pdf.php (via includes/report_body.php)
// so every sales/purchase-family report tab applies the same filters
// consistently instead of each query reinventing it.
function report_extra_where($alias, $fCompany, $fParty, $fStatus, $fUser = 0) {
    $where = ''; $params = [];
    if ($fCompany) { $where .= " AND $alias.company_id = ?"; $params[] = $fCompany; }
    if ($fParty) { $where .= " AND $alias.party_id = ?"; $params[] = $fParty; }
    if ($fUser) { $where .= " AND $alias.created_by = ?"; $params[] = $fUser; }
    // Status: 'paid' / 'partial' / 'due' map straight to the status column;
    // 'cancelled' and 'overdue' are derived (Vyapar-style) so the Reports
    // filter can offer the same choices the app owner expects.
    // A cancelled bill is shown only when asked for: the Daily, Purchase and
    // Vendor reports used to add cancelled bills into their sales / spend.
    $where .= " AND $alias.is_cancelled = " . ($fStatus === 'cancelled' ? 1 : 0);
    if ($fStatus === 'overdue') {
        $where .= " AND $alias.status <> 'paid' AND $alias.due_date IS NOT NULL AND $alias.due_date < CURDATE()";
    } elseif ($fStatus && $fStatus !== 'cancelled') {
        $where .= " AND $alias.status = ?"; $params[] = $fStatus;
    }
    return [$where, $params];
}

// ---------- Reminder module ----------
/** Emoji shown for each reminder category (falls back to the bell). */
function reminder_category_icon($cat) {
    return ['general' => '🔔', 'computer' => '💻', 'cctv' => '📹', 'staff' => '🧑‍🔧',
            'customer' => '👤', 'payment' => '💰', 'delivery' => '📦'][$cat] ?? '🔔';
}

/** Builds the WhatsApp text for one reminder (optionally greeting a recipient). */
function reminder_message($rem, $recipientName = '') {
    $shop = setting('app_name', 'AK Computer');
    $lines = ['🔔 *Reminder* — ' . $shop, ''];
    if (trim((string)$recipientName) !== '') $lines[] = 'Hello ' . trim($recipientName) . ',';
    $lines[] = '*' . $rem['title'] . '*';
    if (trim((string)$rem['notes']) !== '') { $lines[] = ''; $lines[] = $rem['notes']; }
    $lines[] = '';
    $lines[] = '📅 ' . dmy(substr($rem['remind_at'], 0, 10)) . '   🕒 ' . date('h:i A', strtotime($rem['remind_at']));
    return implode("\n", $lines);
}

/** Next fire time for a recurring reminder (null for a one-time reminder). */
function reminder_next_at($current, $freq) {
    $t = strtotime($current);
    if ($freq === 'daily') return date('Y-m-d H:i:s', strtotime('+1 day', $t));
    if ($freq === 'weekly') return date('Y-m-d H:i:s', strtotime('+7 days', $t));
    // month_add() so a reminder set for the 31st does not skip February
    if ($freq === 'monthly') return month_add(date('Y-m-d', $t), 1) . date(' H:i:s', $t);
    return null;
}

/** Sends one reminder to all its recipients now, then either advances a
 *  recurring reminder to its next slot or marks a one-time one as sent.
 *  Returns [sentCount, failedCount]. */
function reminder_fire($rem) {
    $recips = all('SELECT * FROM reminder_recipients WHERE reminder_id = ?', [$rem['id']]);
    $sent = 0; $failed = 0;
    foreach ($recips as $rc) {
        if (trim((string)$rc['mobile']) === '') continue;
        if (send_whatsapp($rc['mobile'], reminder_message($rem, (string)$rc['name']))) $sent++;
        else $failed++;
        usleep(300000); // gentle on the WhatsApp API
    }
    $next = reminder_next_at($rem['remind_at'], $rem['repeat_freq']);
    if ($rem['repeat_freq'] !== 'once' && $next
        && (empty($rem['repeat_until']) || $next <= $rem['repeat_until'] . ' 23:59:59')) {
        q('UPDATE reminders SET last_sent_at = NOW(), send_count = send_count + 1, remind_at = ?, status = "pending" WHERE id = ?',
          [$next, $rem['id']]);
    } else {
        q('UPDATE reminders SET last_sent_at = NOW(), send_count = send_count + 1, status = "sent" WHERE id = ?', [$rem['id']]);
    }
    return [$sent, $failed];
}

// ---------- Loyalty points ----------
/** Adds (or, with a negative $points, deducts) loyalty points for a party
 *  and logs the change. The parties.loyalty_points column is a running
 *  cache kept in sync here, same pattern as stock's qty + stock_ledger. */
function loyalty_add($party_id, $points, $reason, $ref_type = '', $ref_id = null) {
    if (!$party_id || !$points) return;
    q('UPDATE parties SET loyalty_points = GREATEST(0, loyalty_points + ?) WHERE id = ?', [$points, $party_id]);
    q('INSERT INTO loyalty_ledger (party_id, points, reason, ref_type, ref_id, created_by) VALUES (?,?,?,?,?,?)',
      [$party_id, $points, $reason, $ref_type, $ref_id, $_SESSION['user_id'] ?? null]);
}

// ---------- Post-job feedback request ----------
/** Creates (or reuses, if already sent for this job) a feedback row and
 *  returns its public rating-page URL. */
function feedback_link($ref_type, $ref_id, $customer_name, $mobile) {
    $existing = row('SELECT token FROM feedback WHERE ref_type = ? AND ref_id = ?', [$ref_type, $ref_id]);
    if ($existing) return base_url('feedback.php?token=' . $existing['token']);
    $token = bin2hex(random_bytes(16));
    q('INSERT INTO feedback (ref_type, ref_id, token, customer_name, mobile) VALUES (?,?,?,?,?)',
      [$ref_type, $ref_id, $token, $customer_name, $mobile]);
    return base_url('feedback.php?token=' . $token);
}

// ---------- Bank accounts / payment methods / QR ----------
function default_bank_account() {
    static $b = false;
    if ($b === false) $b = row('SELECT * FROM bank_accounts WHERE is_active = 1' . bank_hide_sql(true) . ' ORDER BY is_default DESC, id LIMIT 1');
    return $b;
}
function active_payment_methods() {
    static $l = null;
    if ($l === null) $l = all('SELECT * FROM payment_methods WHERE is_active = 1 ORDER BY sort_order, id');
    return $l;
}
// ---------- Public website (catalog.php / product.php) ----------
/** Dealer price: the selling price reduced by a web account's discount % -
 *  the ONE place this maths lives, used for display AND order pricing so the
 *  browser is never trusted with it. */
function dealer_price($selling, $pct) {
    return $pct > 0 ? round((float)$selling * (1 - $pct / 100), 2) : (float)$selling;
}
/** Emoji for a category name - purely cosmetic, keyword-matched. */
function cat_icon($name) {
    $n = mb_strtolower((string)$name);
    foreach (['cctv' => '📹', 'camera' => '📹', 'laptop' => '💻', 'computer' => '🖥️', 'desktop' => '🖥️', 'monitor' => '🖥️',
              'printer' => '🖨️', 'cable' => '🔌', 'wire' => '🔌', 'power' => '🔌', 'ups' => '🔋', 'battery' => '🔋',
              'storage' => '💾', 'hdd' => '💾', 'ssd' => '💾', 'pen' => '💾', 'memory' => '💾', 'ram' => '💾',
              'network' => '📡', 'router' => '📡', 'wifi' => '📡', 'keyboard' => '⌨️', 'mouse' => '🖱️',
              'speaker' => '🔊', 'audio' => '🔊', 'headphone' => '🎧', 'cctv accessories' => '📹', 'service' => '🛠️'] as $k => $ico) {
        if (strpos($n, $k) !== false) return $ico;
    }
    return '📦';
}
/** Counts one row per visitor per day (guests only; staff browsing the shop's
 *  own site would inflate the numbers). The hash holds no personal data. */
function site_visit_track($page = '', $staff = null) {
    if ($staff ?? current_user()) return;   // staff are never counted ($staff = false only in the tests)
    // a page load alone no longer counts as a visitor: scrapers rotate their address on
    // every request and pretend to be a browser (120,000 "visitors" a day). People are
    // counted by the browser itself (visit.php, sent by store.js after 2 seconds on the
    // page); here only a day total of page loads is kept: robots by name, the rest unconfirmed
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || isset($_GET['index']) || isset($_GET['do'])
        || !empty($_SERVER['HTTP_X_REQUESTED_WITH']) || preg_match('/prefetch|prerender/i', ($_SERVER['HTTP_SEC_PURPOSE'] ?? '') . ($_SERVER['HTTP_PURPOSE'] ?? ''))
        || in_array($_SERVER['HTTP_SEC_FETCH_DEST'] ?? 'document', ['empty', 'script', 'image', 'style'], true)) return;
    $row = site_visit_is_bot((string)($_SERVER['HTTP_USER_AGENT'] ?? '')) ? 'x:all' : 'u:all';
    try { q('INSERT INTO site_visits (visit_date, visitor_hash, views) VALUES (CURDATE(), ?, 1) ON DUPLICATE KEY UPDATE views = views + 1', [$row]); }
    catch (Exception $e) { /* table not migrated yet - never break the public site */ }
}
/** One page seen by a person, reported by their browser (visit.php). $vid = the browser's own random id. */
function site_visit_record($vid, $staff = null) {
    if ($staff ?? current_user()) return false;
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    if (site_visit_is_bot($ua)) return false;
    $vid = preg_match('/^[a-f0-9]{16,40}$/', (string)$vid) ? $vid : (($_SERVER['REMOTE_ADDR'] ?? '') . '|' . $ua);
    try { q('INSERT INTO site_visits (visit_date, visitor_hash, views) VALUES (CURDATE(), ?, 1) ON DUPLICATE KEY UPDATE views = views + 1', [substr(sha1('v|' . $vid), 0, 38)]); return true; }
    catch (Exception $e) { return false; }
}
/** The day's token the page hands to its browser, so visit.php only takes reports from our own pages. */
function site_visit_token($day = null) {
    $k = setting('visit_secret'); if ($k === '') { $k = bin2hex(random_bytes(16)); set_setting('visit_secret', $k); }
    return substr(hash_hmac('sha256', $day ?? date('Y-m-d'), $k), 0, 20);
}

/** A robot, not a person: search engines, link previews (WhatsApp, Facebook), uptime monitors, scripts, headless browsers. */
function site_visit_is_bot($ua) {
    return trim($ua) === '' || (bool)preg_match('/bot\b|bot\/|crawl|spider|slurp|mediapartners|bingpreview|facebookexternalhit|facebot|whatsapp|telegram|twitterbot|linkedin|skype|discord|pinterest|'
        . 'headless|lighthouse|pagespeed|gtmetrix|pingdom|uptime|monitor|statuscake|curl|wget|python|java\/|go-http|okhttp|axios|node-fetch|httpclient|libwww|scrapy|semrush|ahrefs|mj12|dotbot|petal|yandex|baidu|sogou|bytespider|gptbot|claude|ccbot|amazonbot|applebot|duckduck|linkcheck|validator|preview/i', $ua);
}
/** SQL: only visits by people (robots are stored with an "x:" mark). */
function site_visits_people() { return " AND visitor_hash NOT LIKE 'x:%' AND visitor_hash NOT LIKE 'u:%' AND views <= 300"; }   // no person opens 300+ pages in a day: that is a script with a browser's name

/** Resolve a posted payment_mode code to [payment_method_id|null, bank_account_id|null].
 *  The bank id is kept ONLY for bank-type modes (falling back to the default
 *  account when none was picked). This guard matters: the bank <select> also
 *  submits when hidden behind a cash mode, and bank balances sum payments by
 *  bank_account_id alone — a cash payment carrying a stray bank id would
 *  silently drain the bank ledger. */
function resolve_payment_target($modeCode, $postedBankId) {
    $pm = row('SELECT id, type FROM payment_methods WHERE code = ?', [$modeCode]);
    $pmId = $pm ? (int)$pm['id'] : null;
    $bank = null;
    if ($pm && $pm['type'] === 'bank') {
        $bank = (int)$postedBankId;
        // an account this person may not see (the admin's credit card) is never taken from a form
        if ($bank && !val('SELECT id FROM bank_accounts WHERE id = ?' . bank_hide_sql(), [$bank])) $bank = 0;
        $bank = $bank ?: ((int)val('SELECT id FROM bank_accounts WHERE is_active = 1' . bank_hide_sql(true) . ' ORDER BY is_default DESC, id LIMIT 1') ?: null);
    }
    return [$pmId, $bank];
}
function upi_uri($vpa, $payee, $amount, $note) {
    return 'upi://pay?pa=' . rawurlencode($vpa) . '&pn=' . rawurlencode($payee) .
           '&am=' . number_format((float)$amount, 2, '.', '') . '&cu=INR&tn=' . rawurlencode($note);
}
/** Fetch (and cache) a QR PNG for arbitrary data via a public QR API. Returns a local file path or null. */
function qr_png_path($data) {
    if (!$data) return null;
    $dir = up_dir('qrcache');
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $path = $dir . '/' . md5($data) . '.png';
    if (is_file($path) && filesize($path) > 0) return $path;
    if (!function_exists('curl_init')) return null;
    $url = 'https://api.qrserver.com/v1/create-qr-code/?size=220x220&margin=8&data=' . urlencode($data);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_SSL_VERIFYPEER => true]);
    $png = curl_exec($ch);
    $ok = $png !== false && curl_getinfo($ch, CURLINFO_HTTP_CODE) == 200 && substr($png, 1, 3) === 'PNG';
    curl_close($ch);
    if (!$ok) return null;
    file_put_contents($path, $png);
    return $path;
}
/** Relative web path (for <img src>) of the QR for this sale, or null if
 *  unavailable. $amount defaults to the bill total; the pay page passes what
 *  is actually still OWED, so a part-paid bill does not ask for it twice. */
function invoice_qr_web_path($sale, $amount = null) {
    $bank = default_bank_account();
    if (!$bank || !$bank['upi_id']) return null;
    $p = qr_png_path(upi_uri($bank['upi_id'], $bank['account_name'], $amount ?? $sale['total'], $sale['invoice_no']));
    if (!$p) return null;
    return up_rel('qrcache') . '/' . basename($p);
}

/** The customer's own pay link for one bill.
 *
 *  An https:// page of ours, not a raw upi:// string. A upi:// link pasted
 *  into WhatsApp is not tappable on most phones - WhatsApp only turns http(s)
 *  into links - so the thing that gets sent has to be a normal web address
 *  that then fires the UPI intent from a button. The page also carries the QR
 *  and the UPI id as text, for a customer reading it on a desktop.
 *
 *  It reuses the bill's existing share_token, so it is the same unguessable
 *  key the public bill view and PDF already use - one link per bill, nothing
 *  new to leak. */
function invoice_pay_url($sale) {
    if (empty($sale['id'])) return null;
    $tok = $sale['share_token'] ?? null;
    if (!$tok) {   // a bill from before tokens existed - mint one now
        $tok = share_token();
        q('UPDATE sales SET share_token = ? WHERE id = ?', [$tok, $sale['id']]);
    }
    return base_url('pay.php?id=' . (int)$sale['id'] . '&t=' . $tok);
}

/** The UPI apps worth offering their own button, because some phones never
 *  show a chooser for a bare upi:// intent. Each takes the same parameters. */
function upi_apps() {
    return [
        ['Google Pay', 'tez://upi/pay'],
        ['PhonePe',    'phonepe://pay'],
        ['Paytm',      'paytmmp://pay'],
    ];
}

// ---------- Item custom fields: print visibility ----------
// Each custom field (Settings > Transaction) is either customer-facing
// (bill view, print, PDF, WhatsApp copy) or internal-only (staff screen
// only). Labels missing from the table (deleted fields on old bills, or
// the DB not yet migrated) stay customer-facing like before.
function custom_fields_print_map() {
    static $map = null;
    if ($map === null) {
        $map = [];
        try {
            foreach (all('SELECT label, show_on_print FROM item_custom_fields') as $f) $map[$f['label']] = (int)$f['show_on_print'];
        } catch (Exception $e) {}
    }
    return $map;
}
function custom_field_printable($label) {
    $m = custom_fields_print_map();
    return !isset($m[$label]) || $m[$label] === 1;
}

// ---------- Telegram (management bot) outbound ----------
function tg_call($method, array $params, $isMultipart = false) {
    $token = setting('tg_bot_token', '');
    if ($token === '') return null;
    $ch = curl_init('https://api.telegram.org/bot' . $token . '/' . $method);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_POSTFIELDS => $isMultipart ? $params : http_build_query($params), CURLOPT_SSL_VERIFYPEER => true]);
    $r = curl_exec($ch);
    curl_close($ch);
    return json_decode((string)$r, true);
}
/** Telegram chat ids of every ACTIVE full-admin who has linked Telegram.
 *  Empty array (never an exception) before migrate v38 runs. */
function tg_admin_chats() {
    try {
        return array_column(all("SELECT u.telegram_chat_id FROM users u JOIN roles r ON r.id = u.role_id
            WHERE u.is_active = 1 AND u.telegram_chat_id IS NOT NULL AND u.telegram_chat_id <> ''
              AND r.permissions LIKE '%\"*\"%'"), 'telegram_chat_id');
    } catch (Exception $e) { return []; }
}
function tg_notify_admins($text) {
    $n = 0;
    foreach (tg_admin_chats() as $chat) {
        $r = tg_call('sendMessage', ['chat_id' => $chat, 'text' => $text]);
        if ($r['ok'] ?? false) $n++;
    }
    return $n;
}

// ---------- Full database dump (same bytes the Settings > Backup button
// downloads; also gzipped + sent to the admin's Telegram by the daily cron) ----------
function db_backup_sql() {
    $pdo = db();
    ob_start();
    echo "-- AK Computer backup " . date('Y-m-d H:i:s') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n";
    $tables = array_column($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM), 0);
    foreach ($tables as $t) {
        $create = $pdo->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM);
        echo "DROP TABLE IF EXISTS `$t`;\n" . $create[1] . ";\n\n";
        $rs = $pdo->query("SELECT * FROM `$t`");
        while ($rowD = $rs->fetch(PDO::FETCH_NUM)) {
            $vals = array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), $rowD);
            echo "INSERT INTO `$t` VALUES (" . implode(',', $vals) . ");\n";
        }
        echo "\n";
    }
    echo "SET FOREIGN_KEY_CHECKS=1;\n";
    return ob_get_clean();
}

// ---------- Default profit margin ----------
// Every product must earn at least this % over its purchase price. An item's
// own margin_pct (> 0) overrides it - that's the deliberate escape hatch for
// items priced differently. 0 in Settings switches the rule off.
function default_margin_pct() {
    return (float)setting('default_margin_pct', '30');
}
/** Lift an item's selling price to at least purchase price + margin.
 *  Explicit per-item margin recalculates exactly (old behaviour); the
 *  default margin only ever RAISES a price, never lowers one the owner
 *  set higher. Services and zero-cost items are left alone. */
/**
 * Units on a purchase bill that have NO serial number recorded, per item:
 * [item_id => count]. A bill saved before the item was switched to "serial
 * tracked" has none at all; editing it used to demand every serial again,
 * so the bill could never be saved for any other change. Those units may
 * stay without one; anything new on the bill still needs its serial.
 */
function purchase_untracked_units($pid) {
    $out = [];
    foreach (all("SELECT pi.item_id, SUM(pi.qty) q,
                         (SELECT COUNT(*) FROM item_serials s WHERE s.purchase_id = pi.purchase_id AND s.item_id = pi.item_id) sn
                  FROM purchase_items pi JOIN items i ON i.id = pi.item_id
                  WHERE pi.purchase_id = ? AND i.serial_tracked = 1 GROUP BY pi.item_id", [(int)$pid]) as $r) {
        $gap = (int)round((float)$r['q']) - (int)$r['sn'];
        if ($gap > 0) $out[(int)$r['item_id']] = $gap;
    }
    return $out;
}

function enforce_min_margin($itemId) {
    $it = row("SELECT purchase_price, selling_price, margin_pct, item_type FROM items WHERE id = ?", [$itemId]);
    if (!$it || $it['item_type'] === 'service' || (float)$it['purchase_price'] <= 0) return;
    if ((float)$it['margin_pct'] > 0) {
        q('UPDATE items SET selling_price = ROUND(purchase_price * (1 + margin_pct / 100), 2) WHERE id = ?', [$itemId]);
    } elseif (default_margin_pct() > 0) {
        $minSell = round((float)$it['purchase_price'] * (1 + default_margin_pct() / 100), 2);
        if ((float)$it['selling_price'] < $minSell) {
            q('UPDATE items SET selling_price = ? WHERE id = ?', [$minSell, $itemId]);
        }
    }
}

// ---------- Site credential vault (DVR/NVR passwords etc, encrypted at rest) ----------
function vault_encrypt($plain) {
    if ($plain === '' || $plain === null) return '';
    $key = hash('sha256', 'site_vault|' . APP_SECRET, true);
    $iv = random_bytes(16);
    $cipher = openssl_encrypt($plain, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
    return $cipher === false ? '' : base64_encode($iv . $cipher);
}
function vault_decrypt($enc) {
    if ($enc === '' || $enc === null) return '';
    $raw = base64_decode($enc, true);
    if ($raw === false || strlen($raw) < 17) return '';
    $key = hash('sha256', 'site_vault|' . APP_SECRET, true);
    $plain = openssl_decrypt(substr($raw, 16), 'aes-256-cbc', $key, OPENSSL_RAW_DATA, substr($raw, 0, 16));
    return $plain === false ? '' : $plain;
}

// ---------- Online payment link (Razorpay Payment Links API) ----------
// $saleId (optional): when given, the Razorpay payment-link id is saved on
// that sale row so razorpay_webhook.php can later match the "payment_link.paid"
// event back to this exact bill and auto-mark it paid - without it, the app
// had no way to learn a customer had actually paid via the link.
function razorpay_payment_link($amount, $description, $customerName = '', $customerMobile = '', $referenceId = '', $saleId = null) {
    $keyId = setting('razorpay_key_id'); $keySecret = setting('razorpay_key_secret');
    if (!$keyId || !$keySecret || $amount <= 0 || !function_exists('curl_init')) return null;
    $payload = [
        'amount' => (int)round($amount * 100),
        'currency' => 'INR',
        'description' => mb_substr($description, 0, 250),
        'customer' => array_filter(['name' => $customerName, 'contact' => $customerMobile]),
        'notify' => ['sms' => false, 'email' => false],
        'reference_id' => $referenceId,
    ];
    $ch = curl_init('https://api.razorpay.com/v1/payment_links');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 15,
        CURLOPT_USERPWD => $keyId . ':' . $keySecret,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload),
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($resp === false || $code >= 300) return null;
    $data = json_decode($resp, true);
    if ($saleId && !empty($data['id'])) {
        q('UPDATE sales SET razorpay_link_id = ? WHERE id = ?', [$data['id'], $saleId]);
    }
    return $data['short_url'] ?? null;
}

// ---------- Expense categories ----------

/** The shop's expense categories, grouped for the dropdown.
 *
 *  One list, in one place. It used to be a line in expenses.php, which is fine
 *  until a report or the AI suggester needs to know the same thing.
 *
 *  THE HOME GROUP IS NOT A WARNING. In this shop the household runs off the
 *  same money, and the owner wants it recorded here with everything else -
 *  what went home, what the home light bill was, all of it. So home spending
 *  is a normal expense, counted in every total like any other.
 *
 *  It is only kept as its own GROUP so the two questions can both be answered:
 *  "what did the shop spend" and "what went home". Neither figure is hidden
 *  and neither is taken away from the other. */
function expense_category_groups() {
    return [
        'Business spending' => [
            'Office Rent', 'Salary & Wages', 'Staff Advance',
            'Petrol & Vehicle', 'Vehicle Repair', 'Courier & Transport',
            'Internet & Telecom', 'Hosting & Domain', 'Electricity',
            'Tea & Water', 'Food & Meals', 'Office Stationery',
            'Computer Repair/Maintenance', 'Office Maintenance',
            'Office Equipment & Furniture', 'Marketing & Advertising',
            'Software & AI', 'Bank Charges & Interest', 'Payment Gateway Charges',
            'EMI / Loan', 'GST & Government', 'Business Travel',
            'Customer/Staff Expense', 'Business Miscellaneous',
        ],
        'Household / personal' => [
            'Money Given Home', 'Home Rent', 'Home Electricity',
            'Home Gas & Water', 'Home Groceries', 'Home Mobile & DTH',
            'School & Children', 'Medical / Personal', 'Insurance / LIC',
            'Personal Vehicle & Petrol', 'Home Shopping & Clothes',
            'Home Repair & Maintenance', 'Functions & Weddings',
            'Gifts & Family', 'Owner Drawings / Personal', 'Personal Miscellaneous',
        ],
    ];
}

/** The name of the home group, so nothing has to repeat the Gujarati string. */
function expense_home_group() { return 'Household / personal'; }

/** Flat list, for anything that just needs the names. */
function expense_categories() {
    $out = [];
    foreach (expense_category_groups() as $list) foreach ($list as $c) $out[] = $c;
    return $out;
}

/** Did this money go to the house rather than the shop? Reports use it to
 *  show the two SIDE BY SIDE - never to drop one of them. */
function expense_is_home($cat) {
    $g = expense_category_groups();
    return in_array($cat, $g[expense_home_group()], true);
}

/** Household spending inside a date range, as its own figure. */
function expense_home_total($from, $to) {
    $g = expense_category_groups();
    $names = $g[expense_home_group()];
    $in = implode(',', array_fill(0, count($names), '?'));
    return (float)val("SELECT COALESCE(SUM(amount),0) FROM expenses
                       WHERE exp_date BETWEEN ? AND ? AND category IN ($in)",
                      array_merge([$from, $to], $names));
}

/** Month by month, what went to the shop and what went home - the answer to
 *  "ઘરે આ મહિને કેટલા ગયા". Oldest first. */
function expense_home_by_month($from, $to) {
    $g = expense_category_groups();
    $names = $g[expense_home_group()];
    $in = implode(',', array_fill(0, count($names), '?'));
    return all("SELECT DATE_FORMAT(exp_date, '%Y-%m') ym,
                       COALESCE(SUM(IF(category IN ($in), amount, 0)), 0) home,
                       COALESCE(SUM(IF(category IN ($in), 0, amount)), 0) shop,
                       COALESCE(SUM(amount), 0) total
                FROM expenses WHERE exp_date BETWEEN ? AND ?
                GROUP BY ym ORDER BY ym",
               array_merge($names, $names, [$from, $to]));
}

// ---------- Serial numbers ----------

/** Serial statuses a piece can be in while it is genuinely somewhere else:
 *  sold to a customer, out with a staff member, or away on a warranty claim.
 *  Putting one of these back on the shelf is a real correction, not a tidy-up,
 *  so callers report it rather than doing it quietly. */
function serial_live_statuses() { return ['sold', 'with_staff', 'claim']; }

/** Which shelf a piece of stock sits on - used for the stock row and for
 *  the serials that go with it.
 *
 *  A serial row carries ONE location, and every screen that offers serials to
 *  pick - billing, purchase return, handover, transfer - asks for the serials
 *  AT the location being worked at. So a serial left with location 0, NULL, or
 *  a location that has since been deleted is in stock and un-pickable at the
 *  same time: the item page counts it and shows it "In stock", while the
 *  pickers all say "આ લોકેશનમાં આ આઇટમનો કોઈ Serial in stock નથી". The stock
 *  figure and the serial list then disagree with no way to fix it from the
 *  screens, because nothing can pick what nothing can see.
 *
 *  The location asked for is used whenever it is a real one. Otherwise the
 *  piece goes where this item's stock already sits (the biggest pile first),
 *  and failing that to the first active location - the shop's own counter. */
function stock_home_location($prefer = 0, $itemId = 0) {
    // adjust_stock() calls this for every line of every bill, so the usual
    // answer - "yes, that location is real" - is remembered for the request
    static $real = [];
    $prefer = (int)$prefer;
    if ($prefer > 0) {
        if (!isset($real[$prefer])) $real[$prefer] = (bool)val('SELECT id FROM locations WHERE id = ?', [$prefer]);
        if ($real[$prefer]) return $prefer;
    }
    return (int)(val('SELECT st.location_id FROM stock st JOIN locations l ON l.id = st.location_id
                      WHERE st.item_id = ? ORDER BY st.qty DESC LIMIT 1', [(int)$itemId])
        ?: val('SELECT id FROM locations WHERE is_active = 1 ORDER BY id LIMIT 1'));
}

/** Puts ONE serial number into stock, whatever state it is in now.
 *
 *  uk_serial is UNIQUE on (item_id, serial_no) with no status in it, so a
 *  serial that exists in ANY status already has a row. Checking only for
 *  status='in_stock' and then inserting - which the repair screen used to do -
 *  hit that key and crashed the whole page with a duplicate-entry error.
 *  Every other screen that takes serials looks the row up without a status
 *  filter and revives it; this is that same rule, in one place.
 *
 *  The location is always resolved through stock_home_location(), so no
 *  caller can leave a piece in stock with no shelf to be found on - several
 *  of them work out the location from whatever the paperwork happens to
 *  carry, and that can come out as 0.
 *
 *  Returns 'added' (there was no such serial), 'already' (nothing to do) or
 *  'restored' (a row existed in another state and was brought back), with the
 *  state it came from. */
/** The other direction: a serial LEAVES the shelf onto a bill.
 *
 *  Three callers now - the billing screen, bill-edit, and the phone app
 *  through api.php - and they must agree exactly, because this decides
 *  whether a customer can be handed a camera that is already on somebody
 *  else's invoice. The rule, in one place:
 *
 *    in stock            -> sold to this bill
 *    already on THIS     -> sold to this bill (a price-only edit re-posts
 *      bill                 its own serials and must not fail on them)
 *    not known at all    -> created, sold to this bill. Advance billing is
 *                           normal here: the goods are handed over today and
 *                           the vendor's bill turns up next week. The
 *                           purchase entry reconciles it later.
 *    sold/returned/      -> refused. This is the one that matters.
 *      claimed elsewhere
 *
 *  Warranty runs from the date of the BILL, not from today, so a backdated
 *  bill does not quietly give the customer extra cover.
 */
function serial_sell($itemId, $serialNo, $saleId, $saleDate, $warrantyMonths = 0) {
    $itemId = (int)$itemId;
    $serialNo = trim((string)$serialNo);
    $saleId = (int)$saleId;
    if ($itemId <= 0 || $serialNo === '') return 'skipped';
    $warrantyMonths = (int)$warrantyMonths;
    $expiry = $warrantyMonths > 0
        ? date('Y-m-d', strtotime(($saleDate ?: today()) . ' +' . $warrantyMonths . ' months'))
        : null;
    $srow = row('SELECT id, status, sale_id FROM item_serials WHERE item_id = ? AND serial_no = ?', [$itemId, $serialNo]);
    if ($srow) {
        $onThisBill = ($srow['status'] === 'sold' && (int)$srow['sale_id'] === $saleId);
        if ($srow['status'] !== 'in_stock' && !$onThisBill) {
            throw new Exception("Serial $serialNo has already been sold or returned on another bill, so it can't be added here.");
        }
        q("UPDATE item_serials SET status='sold', sale_id=?, location_id=NULL, warranty_expiry=? WHERE id=?",
          [$saleId, $expiry, $srow['id']]);
        return $onThisBill ? 'rebound' : 'sold';
    }
    q("INSERT INTO item_serials (item_id, serial_no, status, sale_id, location_id, warranty_expiry, warranty_months)
       VALUES (?,?,'sold',?,NULL,?,?)", [$itemId, $serialNo, $saleId, $expiry, $warrantyMonths]);
    return 'created';
}

function serial_put_in_stock($itemId, $serialNo, $locId, $warrantyMonths = null) {
    $itemId = (int)$itemId;
    $serialNo = trim((string)$serialNo);
    if ($itemId <= 0 || $serialNo === '') return ['result' => 'skipped', 'from' => ''];
    $srow = row('SELECT id, status, location_id FROM item_serials WHERE item_id = ? AND serial_no = ?', [$itemId, $serialNo]);
    $locId = stock_home_location($locId, $itemId);
    if ($srow && $srow['status'] === 'in_stock') {
        // Already here - but possibly on no shelf at all, or on one that has
        // since been deleted. Give it a real one, or it stays invisible to
        // every screen that picks serials by location. A piece at a location
        // that does exist is left alone: that is where it physically is, not
        // a mistake to tidy up.
        $cur = (int)$srow['location_id'];
        if ($locId && ($cur === 0 || !val('SELECT id FROM locations WHERE id = ?', [$cur])))
            q('UPDATE item_serials SET location_id = ? WHERE id = ?', [$locId, $srow['id']]);
        return ['result' => 'already', 'from' => 'in_stock'];
    }
    if ($srow) {
        // sale_id and user_id are cleared: the piece is on our shelf now, so it
        // is not with a customer and not with a staff member
        q("UPDATE item_serials SET status = 'in_stock', location_id = ?, sale_id = NULL, user_id = NULL WHERE id = ?",
          [$locId, $srow['id']]);
        return ['result' => 'restored', 'from' => $srow['status']];
    }
    if ($warrantyMonths === null)
        $warrantyMonths = (int)val('SELECT warranty_months FROM items WHERE id = ?', [$itemId]);
    q("INSERT INTO item_serials (item_id, serial_no, location_id, status, warranty_months) VALUES (?,?,?,'in_stock',?)",
      [$itemId, $serialNo, $locId, (int)$warrantyMonths]);
    return ['result' => 'added', 'from' => ''];
}

/** The whole life of one piece of hardware, oldest first.
 *
 *  A serial that has been replaced twice is three rows in item_serials with
 *  nothing obvious joining them. This walks the chain from its root, so a
 *  lookup on the NEWEST serial can still show the original purchase, the
 *  original bill, and the date the warranty actually started - the one fact
 *  that decides whether a claim is still good.
 *
 *  It follows root_serial_id when it is set and falls back to walking
 *  replaced_by_id, so serials replaced before v62 still join up. */
function serial_chain($serialNo) {
    $start = row('SELECT * FROM item_serials WHERE serial_no = ? ORDER BY id DESC LIMIT 1', [$serialNo]);
    if (!$start) return [];

    // find the root: the stored one, else walk backwards through replaced_by
    $root = null;
    if (!empty($start['root_serial_id'])) $root = row('SELECT * FROM item_serials WHERE id = ?', [$start['root_serial_id']]);
    if (!$root) {
        $root = $start;
        for ($i = 0; $i < 20; $i++) {   // a bounded walk: a chain is never long, and a cycle must not hang the page
            $prev = row('SELECT * FROM item_serials WHERE replaced_by_id = ?', [$root['id']]);
            if (!$prev || (int)$prev['id'] === (int)$root['id']) break;
            $root = $prev;
        }
    }

    $chain = []; $seen = [];
    $node = $root;
    for ($i = 0; $i < 20 && $node; $i++) {
        if (isset($seen[$node['id']])) break;
        $seen[$node['id']] = true;
        // the claim that ENDED this link (the one where it was sent and replaced)
        $node['claim'] = row("SELECT claim_no, status, sent_date, back_date, warranty_mode, replacement_serial
                              FROM warranty_claims WHERE serial_no = ? ORDER BY id DESC LIMIT 1", [$node['serial_no']]);
        $node['item_name'] = val('SELECT name FROM items WHERE id = ?', [$node['item_id']]);
        $chain[] = $node;
        $node = empty($node['replaced_by_id']) ? null : row('SELECT * FROM item_serials WHERE id = ?', [$node['replaced_by_id']]);
    }
    return $chain;
}

/** The date this piece's warranty really started - the ROOT serial's sale (or
 *  purchase) date, not the replacement's. A replacement usually carries on the
 *  original warranty, so the original date is what has to be quoted. */
function serial_warranty_origin($serialNo) {
    $chain = serial_chain($serialNo);
    if (!$chain) return null;
    $root = $chain[0];
    $sale = $root['sale_id'] ? row('SELECT invoice_no, sale_date, customer_name FROM sales WHERE id = ?', [$root['sale_id']]) : null;
    return [
        'root_serial'  => $root['serial_no'],
        'links'        => count($chain),
        'sale_date'    => $sale['sale_date'] ?? null,
        'invoice_no'   => $sale['invoice_no'] ?? null,
        'customer'     => $sale['customer_name'] ?? null,
        'expiry'       => $chain[count($chain) - 1]['warranty_expiry'] ?: ($root['warranty_expiry'] ?: null),
        'months'       => (int)($root['warranty_months'] ?? 0),
    ];
}

/** The shop's OWN unit is going to the company. Take it off the shelf.
 *
 *  A piece sitting at the company is not sellable, and leaving it counted is
 *  what the trade calls phantom inventory: the screen says one is available,
 *  the shelf is empty, and somebody promises it to a customer. The standard
 *  handling is "in transit, not available" until it comes back, which is what
 *  the 'claim' status is for.
 *
 *  A customer's unit is not touched - it was never the shop's stock. */
function warranty_send_out(array $claim) {
    if (!empty($claim['stock_out'])) return '';            // already off the shelf
    $sn = trim((string)($claim['serial_no'] ?? ''));
    if ($sn === '') return '';
    $s = row('SELECT * FROM item_serials WHERE serial_no = ? ORDER BY id DESC LIMIT 1', [$sn]);
    if (!$s || $s['status'] !== 'in_stock') return '';      // sold, or not ours - nothing to remove
    $loc = (int)$s['location_id'] ?: (int)($claim['location_id'] ?? 0);
    q("UPDATE item_serials SET status = 'claim', claim_id = ? WHERE id = ?", [$claim['id'] ?? null, $s['id']]);
    adjust_stock((int)$s['item_id'], $loc, -1, 'warranty_out', $claim['id'] ?? null,
                 'Sent to the company on claim ' . ($claim['claim_no'] ?? ''));
    q('UPDATE warranty_claims SET stock_out = 1 WHERE id = ?', [$claim['id'] ?? 0]);
    return 'Serial ' . $sn . ' Sent to the company — taken out of sale stock.';
}

/** The SAME piece came back repaired (no replacement). Put it back on the
 *  shelf - but only if this claim is what took it off. */
function warranty_take_back(array $claim) {
    if (empty($claim['stock_out'])) return '';
    $sn = trim((string)($claim['serial_no'] ?? ''));
    if ($sn === '') return '';
    $s = row('SELECT * FROM item_serials WHERE serial_no = ? ORDER BY id DESC LIMIT 1', [$sn]);
    if (!$s || $s['status'] !== 'claim') return '';
    $loc = (int)$s['location_id'] ?: (int)($claim['location_id'] ?? 0);
    serial_put_in_stock((int)$s['item_id'], $sn, $loc);
    q("UPDATE item_serials SET claim_id = NULL WHERE id = ?", [$s['id']]);
    adjust_stock((int)$s['item_id'], $loc, 1, 'warranty_back', $claim['id'] ?? null,
                 'Repaired and returned on claim ' . ($claim['claim_no'] ?? ''));
    q('UPDATE warranty_claims SET stock_out = 0 WHERE id = ?', [$claim['id'] ?? 0]);
    return 'Serial ' . $sn . ' Repaired and back in stock.';
}

/** A warranty claim that came back as MONEY instead of a part.
 *
 *  The company often cannot send the same thing back, so it knocks the amount
 *  off what the shop owes it. That is a credit against the supplier, and it
 *  has to land on real purchase bills - oldest first, or on the bill the owner
 *  names - exactly the way a purchase return's credit does.
 *
 *  It posts ONE payments row (direction 'out', mode 'credit_note') and
 *  allocates it. The payment row is what keeps the party ledger honest: the
 *  supplier is owed that much less, and because 'credit_note' is one of
 *  money_noncash_modes() it never appears as cash leaving a drawer or a bank.
 *
 *  Changing the amount later re-does it from scratch - the old credit is taken
 *  back off the bills it settled, bill by bill, before the new one is applied.
 *  Returns a line for the screen, or '' when there was nothing to do. */
function warranty_apply_credit(array $claim, $amount, $preferBillId = 0, $userId = null) {
    $amount = money_r($amount);
    $party = (int)($claim['party_id'] ?? 0);
    $claimId = (int)($claim['id'] ?? 0);

    // whatever an earlier save of this claim settled comes off first
    $had = warranty_reverse_credit($claim);

    if ($amount <= MONEY_EPS) {
        q('UPDATE warranty_claims SET credit_amount = 0, credit_bill_id = NULL, credit_payment_id = NULL WHERE id = ?', [$claimId]);
        return $had ? 'Warranty credit removed — the bills are outstanding again.' : '';
    }
    if (!$party) return 'Choose a Company / Supplier first to record a credit.';

    $when = $claim['back_date'] ?: ($claim['received_date'] ?: today());
    q("INSERT INTO payments (party_id, direction, amount, mode, ref_type, ref_id, pay_date, notes, created_by)
       VALUES (?, 'out', ?, 'credit_note', 'warranty', ?, ?, ?, ?)",
      [$party, $amount, $claimId, $when,
       'Warranty credit note - claim ' . ($claim['claim_no'] ?? '') . ' (serial ' . ($claim['serial_no'] ?? '') . ')',
       $userId ?: ($_SESSION['user_id'] ?? null)]);
    $payId = insert_id();

    // the bill the owner named settles first, then the rest oldest-first -
    // picking one never means losing the remainder
    $done = [];
    $left = $amount;
    $preferBillId = (int)$preferBillId;
    if ($preferBillId) {
        $use = money_settle_bill($preferBillId, $party, 'out', $left);
        if ($use > MONEY_EPS) {
            $b = row('SELECT bill_no FROM purchases WHERE id = ?', [$preferBillId]);
            $done[] = ['ref_id' => $preferBillId, 'amount' => $use, 'label' => ($b['bill_no'] ?? '#' . $preferBillId)];
            $left -= $use;
        }
    }
    foreach (money_settle_oldest_first($party, 'out', $left, $preferBillId ? [$preferBillId] : []) as $t) {
        $done[] = ['ref_id' => $t['ref_id'], 'amount' => $t['amount'], 'label' => $t['label']];
        $left -= $t['amount'];
    }
    foreach ($done as $t)
        q("INSERT INTO payment_allocations (payment_id, ref_type, ref_id, amount) VALUES (?, 'purchase', ?, ?)",
          [$payId, $t['ref_id'], $t['amount']]);

    q('UPDATE warranty_claims SET credit_amount = ?, credit_bill_id = ?, credit_payment_id = ? WHERE id = ?',
      [$amount, $preferBillId ?: null, $payId, $claimId]);

    if (!$done) return 'Warranty credit Rs ' . money($amount) . ' credited to the supplier account — none of their bills are outstanding right now.';
    $bits = [];
    foreach ($done as $t) $bits[] = $t['label'] . ' ₹' . money($t['amount']);
    $msg = 'Warranty credit Rs ' . money($amount) . ' Credited: ' . implode(', ', $bits) . '.';
    if ($left > MONEY_EPS) $msg .= ' the remaining Rs ' . money($left) . ' left as credit in the supplier account.';
    return $msg;
}

/** Takes a warranty credit back off the bills it settled and removes its
 *  payment row. Uses the amounts actually applied, never a recalculation -
 *  a later payment may have touched the same bill since. */
function warranty_reverse_credit(array $claim) {
    $payId = (int)($claim['credit_payment_id'] ?? 0);
    if (!$payId) return 0;
    $n = 0;
    foreach (all('SELECT ref_type, ref_id, amount FROM payment_allocations WHERE payment_id = ?', [$payId]) as $a) {
        money_reverse_bill_paid($a['ref_type'], (int)$a['ref_id'], (float)$a['amount']);
        $n++;
    }
    q('DELETE FROM payment_allocations WHERE payment_id = ?', [$payId]);
    q('DELETE FROM payments WHERE id = ?', [$payId]);
    q('UPDATE warranty_claims SET credit_payment_id = NULL WHERE id = ?', [(int)($claim['id'] ?? 0)]);
    return $n;
}

/** A warranty claim came back with a REPLACEMENT serial. Put the books right.
 *
 *  What was broken: the replacement serial was written into item_serials with
 *  no location and no stock movement at all. So a unit physically arrived in
 *  the shop, the serial book said "in stock", and the quantity book never
 *  heard about it - exactly the mismatch the Serial Repair screen exists to
 *  clean up afterwards.
 *
 *  Whose unit it was decides everything, and there are only two answers:
 *
 *  - THE CUSTOMER'S. The claim names a customer, or the old serial is already
 *    sold. The replacement belongs to them and they are coming to collect it,
 *    so it is recorded as sold against the same bill and does NOT enter
 *    sellable stock. Putting it there would let it be sold to somebody else
 *    while the owner is still holding it for the first customer.
 *
 *  - THE SHOP'S OWN. No customer on the claim and the old serial was not sold.
 *    The replacement is ours, so it goes into stock properly: the serial at a
 *    real location AND the quantity.
 *
 *  For a shop unit the faulty one leaves at the same time, so a piece that was
 *  still counted on the shelf is taken off it. One good unit before, one good
 *  unit after - and if the faulty one had already been taken out by hand, or
 *  by warranty_send_out() when the claim was posted, only the replacement is
 *  added. Either way the count ends up right, which is the whole point.
 *
 *  THE CHAIN. The new serial records which one it replaced and which serial
 *  the chain started from, so a lookup on a replacement still reaches the
 *  original purchase and the original bill however many times it is replaced.
 *
 *  THE WARRANTY DATE. Both practices exist in the trade, so the claim says
 *  which one was used: 'continue' (the default) carries the ORIGINAL expiry
 *  across - the warranty runs from the first purchase, not from the swap -
 *  and 'fresh' gives the replacement its own period from the day it came
 *  back. Guessing either way silently is how a valid claim gets refused.
 *
 *  Returns a plain-language line for the screen, or '' when there was nothing
 *  to do. */
function warranty_apply_replacement(array $claim, $origSn, $repl, $fallbackLoc = null) {
    $repl = trim((string)$repl);
    $origSn = trim((string)$origSn);
    if ($repl === '' || $repl === $origSn) return '';

    $old = $origSn === '' ? null
        : row('SELECT * FROM item_serials WHERE serial_no = ? ORDER BY id DESC LIMIT 1', [$origSn]);
    $itemId = (int)($old['item_id'] ?? $claim['item_id'] ?? 0);
    if (!$itemId) return '';   // nothing to attach the replacement to

    // already recorded (the claim was saved twice) - never write it again
    if (row('SELECT id FROM item_serials WHERE item_id = ? AND serial_no = ?', [$itemId, $repl])) return '';

    // Whose piece is it?
    //
    // NOT party_id. On a warranty claim that field is the COMPANY / SUPPLIER
    // the item was sent to - the form says so - and filling it in is the
    // normal thing to do. Reading it as "there is a customer" meant the shop's
    // own replacement came back marked sold to a customer who did not exist
    // and never reached the stock, which is the very complaint this was
    // supposed to fix. The tests missed it because their fixtures left the
    // supplier blank.
    //
    // NOT the 'claim' status either - warranty_send_out() puts the shop's own
    // stock into 'claim' while it is away.
    //
    // A customer is a customer's NAME or NUMBER on the claim, or a serial that
    // carries the bill it was sold on.
    $hasCustomer = trim((string)($claim['customer_name'] ?? '')) !== ''
                || trim((string)($claim['customer_mobile'] ?? '')) !== '';
    $wasSold = $old && ($old['status'] === 'sold' || !empty($old['sale_id']));
    $forCustomer = $hasCustomer || $wasSold;

    // the shelf the faulty one came off, else the claim's, else the caller's -
    // resolved, because all three can be empty and a replacement that lands on
    // no shelf can be sold by nobody
    $locId = stock_home_location((int)($old['location_id'] ?? 0) ?: (int)($claim['location_id'] ?? 0) ?: (int)$fallbackLoc, $itemId);

    // which warranty date the replacement carries - see the note above
    list($months, $expiry) = warranty_replacement_dates($claim, $old);
    $rootId = $old ? ((int)($old['root_serial_id'] ?? 0) ?: (int)$old['id']) : null;

    if ($forCustomer) {
        q("INSERT INTO item_serials (item_id, serial_no, status, purchase_id, sale_id, warranty_months, warranty_expiry, root_serial_id)
           VALUES (?,?,'sold',?,?,?,?,?)",
          [$itemId, $repl, $old['purchase_id'] ?? null, $old['sale_id'] ?? null, $months, $expiry, $rootId]);
        $newId = insert_id();
        if ($old) q("UPDATE item_serials SET status = 'replaced', replaced_by_id = ?, claim_id = NULL WHERE id = ?", [$newId, $old['id']]);
        return 'Serial ' . $repl . ' recorded in the customer name (old ' . $origSn . ' replaced). '
             . 'This belongs to the customer, so it was not added to stock.'
             . ($expiry ? ' Warranty ' . dmy($expiry) . ' so far.' : '');
    }

    // the shop's own piece: the faulty one leaves the shelf, the good one lands.
    // If the claim already took it off when it was SENT, do not take it twice.
    if ($old && $old['status'] === 'in_stock' && empty($claim['stock_out'])) {
        adjust_stock($itemId, (int)$old['location_id'] ?: $locId, -1, 'warranty_replace', $claim['id'] ?? null,
                     'Faulty ' . $origSn . ' sent for warranty replacement');
    }

    $r = serial_put_in_stock($itemId, $repl, $locId, $months);
    $newId = (int)val('SELECT id FROM item_serials WHERE item_id = ? AND serial_no = ?', [$itemId, $repl]);
    q('UPDATE item_serials SET warranty_months = ?, warranty_expiry = ?, root_serial_id = ? WHERE id = ?',
      [$months, $expiry, $rootId, $newId]);
    if ($old) q("UPDATE item_serials SET status = 'replaced', replaced_by_id = ?, claim_id = NULL WHERE id = ?", [$newId, $old['id']]);
    if ($r['result'] !== 'already')
        adjust_stock($itemId, $locId, 1, 'warranty_replace', $claim['id'] ?? null,
                     'Replacement ' . $repl . ' received from the company');
    if (!empty($claim['id'])) q('UPDATE warranty_claims SET stock_out = 0 WHERE id = ?', [$claim['id']]);
    return 'Serial ' . $repl . ' Added back to stock'
         . ($origSn !== '' ? ' (old ' . $origSn . ' replaced)' : '') . '.'
         . ($expiry ? ' Warranty ' . dmy($expiry) . ' so far.' : '');
}

/** How long the replacement is covered for. 'continue' (the default) keeps the
 *  ORIGINAL expiry so the warranty still runs from the first purchase;
 *  'fresh' starts a new period from the day the piece came back. Returns
 *  [months, expiry-date-or-null]. */
function warranty_replacement_dates(array $claim, $old) {
    $mode = ($claim['warranty_mode'] ?? 'continue') === 'fresh' ? 'fresh' : 'continue';
    if ($mode === 'fresh') {
        $months = (int)($claim['fresh_months'] ?? 0);
        $from = $claim['back_date'] ?: today();
        return [$months, $months > 0 ? month_add($from, $months) : null];
    }
    return [(int)($old['warranty_months'] ?? 0), $old['warranty_expiry'] ?? null];
}

// ---------- Document numbers: one series per firm, per financial year ----------

/** The Indian financial year a date falls in, as "26-27" (April to March).
 *  April 2026 and March 2027 are both 26-27; April 2027 starts 27-28. */
function fin_year_code($date = null) {
    $ts = strtotime($date ?: today());
    $y = (int)date('Y', $ts);
    $start = (int)date('n', $ts) >= 4 ? $y : $y - 1;
    return substr((string)$start, 2) . '-' . substr((string)($start + 1), 2);
}

/** The next bill number for this firm and this financial year.
 *
 *  Bill numbers used to be built from the sale's own row id, so they never
 *  restarted - the 252nd bill the shop ever wrote was 00252 whether that was
 *  in its first year or its fifth - and the year printed in the number came
 *  from the day the bill was SAVED, so a bill dated in March and entered in
 *  April carried the wrong year.
 *
 *  Now each firm counts from 1 again each financial year. The counter row is
 *  read with FOR UPDATE, so two people billing in the same second get two
 *  different numbers instead of both reading "14" and both writing 15.
 *
 *  MUST be called inside a transaction - the lock is only held to the end of
 *  one, and the number must not be handed out unless the bill really saves. */
function doc_next_no($companyId, $date, $prefix, $docType = 'sale') {
    $companyId = (int)$companyId;
    $fy = fin_year_code($date);
    q("INSERT INTO doc_counters (company_id, doc_type, fy, seq) VALUES (?,?,?,0)
       ON DUPLICATE KEY UPDATE seq = seq", [$companyId, $docType, $fy]);
    $row = row('SELECT id, seq FROM doc_counters WHERE company_id = ? AND doc_type = ? AND fy = ? FOR UPDATE',
               [$companyId, $docType, $fy]);
    $seq = (int)($row['seq'] ?? 0) + 1;
    q('UPDATE doc_counters SET seq = ? WHERE id = ?', [$seq, (int)$row['id']]);
    return $prefix . '-' . $fy . '-' . str_pad((string)$seq, 5, '0', STR_PAD_LEFT);
}

// ---------- Kits / combo items ----------

/** The parts a kit is made of, or [] for an ordinary item.
 *
 *  A kit ("4 કેમેરાનું સેટ") is sold as one line but leaves the shelf as its
 *  parts. The kit itself is never stocked, so selling one must take the parts
 *  down instead - every screen that moves stock for a sale asks this first. */
function kit_parts($itemId) {
    return all('SELECT kp.part_item_id, kp.qty, i.name, i.item_type
                FROM item_kit_parts kp JOIN items i ON i.id = kp.part_item_id
                WHERE kp.kit_item_id = ? ORDER BY i.name', [(int)$itemId]);
}

/** true when this item is sold as a kit. */
function is_kit($itemId) { return (int)val('SELECT COUNT(*) FROM item_kit_parts WHERE kit_item_id = ?', [(int)$itemId]) > 0; }

/** Move a kit's parts, not the kit: $sign is -1 when selling, +1 when the
 *  bill is cancelled or deleted. One place, so the two directions can never
 *  drift apart and leave a kit's parts half returned. */
function kit_move_stock($itemId, $locId, $qty, $sign, $refType, $refId, $note = '') {
    foreach (kit_parts($itemId) as $p) {
        if ($p['item_type'] === 'service') continue;
        adjust_stock((int)$p['part_item_id'], $locId, $sign * $qty * (float)$p['qty'], $refType, $refId, $note);
    }
}

// ---------- Billing counter: split payment, trade-in ----------

/** The one or two ways the customer paid this bill, read off the form.
 *
 *  ₹5,000 bill settled with ₹2,000 cash and ₹3,000 UPI is two payment rows,
 *  not one - the cash book and the bank book each have to see their own
 *  share, or "Cash in Hand" is wrong by ₹3,000 the moment the bill is saved.
 *
 *  Whatever is typed, the two lines together can never exceed the bill: the
 *  second line is trimmed to what is left, and 'credit' means nothing was
 *  paid at all. */
function sale_payment_lines($total) {
    $total = max(0.0, (float)$total);
    if (post('payment_mode') === 'credit') return [];
    $out = [];
    $left = $total;
    foreach ([['payment_mode', 'paid', 'bank_account_id'], ['payment_mode2', 'paid2', 'bank_account_id2']] as $f) {
        $mode = trim((string)post($f[0]));
        $amt = round((float)post($f[1]), 2);
        if ($mode === '' || $mode === 'credit' || $amt <= 0.009 || $left <= 0.009) continue;
        $amt = min($amt, $left);
        list($pmId, $bankId) = resolve_payment_target($mode, post($f[2]));
        $out[] = ['mode' => $mode, 'amount' => $amt, 'pm_id' => $pmId, 'bank_id' => $bankId];
        $left = money_r($left - $amt);
    }
    return $out;
}

/** The old parts taken in against this bill, read off the form.
 *
 *  Each one needs a name at the very least - a value with nothing said about
 *  what it was for is money off a bill with no reason recorded, and that is
 *  exactly what an auditor asks about. A row with no value and no name is
 *  simply an empty box on the form and is skipped. */
function sale_trade_in_rows() {
    $out = [];
    foreach ((array)post('ti_descr', []) as $i => $descr) {
        $descr = trim((string)$descr);
        $value = round((float)(post('ti_value', [])[$i] ?? 0), 2);
        $qty = max(1.0, (float)(post('ti_qty', [])[$i] ?? 1));
        $itemId = (int)(post('ti_item_id', [])[$i] ?? 0);
        if ($descr === '' && $value <= 0.009) continue;
        if ($descr === '') $descr = 'Old stock';
        $out[] = ['item_id' => $itemId ?: null, 'descr' => mb_substr($descr, 0, 160),
                  'serial_no' => trim((string)(post('ti_serial', [])[$i] ?? '')) ?: null,
                  'qty' => $qty, 'value' => max(0.0, $value)];
    }
    return $out;
}

/** Write this bill's trade-ins and put what came in onto the shelf.
 *
 *  Only a row pointing at a real item moves stock - "જૂની બેટરી" typed as
 *  free text is worth money off the bill but is not something the shop
 *  stocks, so it is recorded and left alone. */
function sale_trade_in_save($saleId, array $rows, $locId, $invoiceNo = '') {
    foreach ($rows as $t) {
        q('INSERT INTO trade_ins (sale_id, item_id, descr, serial_no, qty, value, location_id) VALUES (?,?,?,?,?,?,?)',
          [(int)$saleId, $t['item_id'], $t['descr'], $t['serial_no'], $t['qty'], $t['value'], $locId]);
        if ($t['item_id']) {
            adjust_stock((int)$t['item_id'], $locId, (float)$t['qty'], 'trade_in', (int)$saleId,
                         'Exchange on ' . ($invoiceNo ?: '#' . $saleId), $t['value'] / max(1, (float)$t['qty']));
            if ($t['serial_no']) serial_put_in_stock((int)$t['item_id'], $t['serial_no'], $locId);
        }
    }
}

/** Take back what a trade-in put on the shelf, when its bill is deleted or
 *  cancelled. Stock only - the rows stay until the bill itself goes. */
function sale_trade_in_reverse($saleId) {
    foreach (all('SELECT * FROM trade_ins WHERE sale_id = ?', [(int)$saleId]) as $t) {
        if (!$t['item_id']) continue;
        adjust_stock((int)$t['item_id'], (int)$t['location_id'], -(float)$t['qty'], 'trade_in_reverse', (int)$saleId,
                     'Bill cancelled - exchange taken back');
    }
}

/** A half-made bill, in the same shape a saved bill is read back in.
 *
 *  A customer walks off in the middle of a bill and the next one is already
 *  at the counter. The form as it stands is put aside - items, prices, party,
 *  the exchange, the lot - and picked up again later. It is NOT a sale: no
 *  number is taken, no stock moves, nothing reaches the ledger.
 *
 *  It is written in the same shape sales/sale_items come back in, so the bill
 *  form has ONE way of filling itself in, whether from a saved bill, a copy
 *  of one, or this. */
function sale_park_payload() {
    $items = [];
    foreach ((array)post('item_id', []) as $i => $iid) {
        $iid = (int)$iid;
        $qty = (float)(post('qty', [])[$i] ?? 0);
        if (!$iid || $qty <= 0) continue;
        $it = row('SELECT name, serial_tracked, item_type FROM items WHERE id = ?', [$iid]);
        if (!$it) continue;
        $items[] = [
            'item_id' => $iid, 'name' => $it['name'], 'qty' => $qty,
            'free_qty' => (float)(post('free_qty', [])[$i] ?? 0),
            'price' => (float)(post('price', [])[$i] ?? 0),
            'tax_rate' => (float)(post('tax_rate', [])[$i] ?? 0),
            'line_disc_val' => (float)(post('ldisc', [])[$i] ?? 0),
            'line_disc_type' => (post('ldisc_t', [])[$i] ?? 'amount') === 'percent' ? 'percent' : 'amount',
            'serials' => null,        // serials are picked again when it is resumed - the shelf may have moved
            'serial_tracked' => (int)$it['serial_tracked'],
            'item_type' => $it['item_type'],
            'description' => (string)(post('description', [])[$i] ?? ''),
            'location_id' => (int)(post('line_loc', [])[$i] ?? 0),
            'cost_price' => (float)(post('line_cost', [])[$i] ?? 0),
            'custom_data' => null,
            'staff_id' => (int)(post('line_staff', [])[$i] ?? 0),
        ];
    }
    $sale = [];
    foreach (['company_id', 'location_id', 'price_type', 'credit_days', 'due_date', 'party_id',
              'customer_name', 'customer_mobile', 'sale_date', 'discount_type', 'shipping',
              'adjustment', 'notes', 'delivery_address'] as $k) $sale[$k] = post($k);
    $sale['discount'] = (float)post('discount_val');
    $sale['discount_pct'] = post('discount_type') === 'percent' ? (float)post('discount_val') : 0;
    $sale['paid'] = 0;
    $sale['payment_mode'] = post('payment_mode', 'cash');
    $sale['round_off'] = 0;
    $sale['total'] = 0;
    return ['sale' => $sale, 'items' => $items, 'trade_ins' => sale_trade_in_rows()];
}

// ---------- Collection: the reminder ladder ----------

/** The steps a reminder goes up as a bill gets older.
 *
 *  One flat "you owe money" message every few days teaches a customer to
 *  ignore it. The trade's own practice is a ladder: a polite nudge first, a
 *  firm one when it is properly late, and then stop typing and pick up the
 *  phone. The last step deliberately sends NOTHING - it puts a call on the
 *  owner's list, because by then a message is not what is needed.
 *
 *  Days are counted from the bill's own date, the same as the Aging report. */
function dunning_steps() {
    return [
        ['days' => (int)setting('dun_soft_days', '7'),  'tone' => 'soft',  'label' => '🙏 Gentle reminder',  'call' => false],
        ['days' => (int)setting('dun_firm_days', '15'), 'tone' => 'firm',  'label' => '⚠️ Firm reminder',  'call' => false],
        ['days' => (int)setting('dun_call_days', '30'), 'tone' => 'call',  'label' => '📞 Call',  'call' => true],
    ];
}

/** Which step a debt this old has reached, or null when it is too early for
 *  any reminder at all. */
function dunning_step($lateDays) {
    $out = null;
    foreach (dunning_steps() as $s) if ((int)$lateDays >= $s['days']) $out = $s;
    return $out;
}

/** The wording for one step. Kept as ordinary settings so the owner can
 *  change the tone without anybody touching the code. */
function dunning_message($tone, array $vars) {
    $def = [
        'soft' => "🙏 {shop}\nHello {customer},\nYour payment of Rs {amount} has been due for {days} days.\nPlease settle it when you can. Thank you!",
        'firm' => "⚠️ {shop}\n{customer},\nYour payment of Rs {amount} has been due for {days} days.\nPlease settle it this week.\nIf there is any difficulty, do tell us — we can work it out.",
        'call' => "📞 {shop}\n{customer},\nYour payment of Rs {amount} has been due for {days} days. We will call you.",
    ];
    $tpl = setting('dun_msg_' . $tone, $def[$tone] ?? $def['soft']);
    foreach ($vars as $k => $v) $tpl = str_replace('{' . $k . '}', (string)$v, $tpl);
    return $tpl;
}

// ---------- Interest on late payment ----------

/** What a party is charged for paying late, per year. Their own rate when
 *  one is set, else the shop's default. 0 anywhere means no interest. */
function interest_rate_for($party) {
    $own = (float)(is_array($party) ? ($party['interest_pct'] ?? 0) : $party);
    return $own > 0 ? $own : (float)setting('late_interest_pct', '0');
}

/** Interest owed on one overdue amount, simple, day by day.
 *  ₹10,000 at 18% a year, 45 days late = 10000 x 18/100 x 45/365 = ₹221.92 */
function interest_amount($principal, $ratePct, $lateDays) {
    $principal = (float)$principal; $ratePct = (float)$ratePct; $lateDays = (int)$lateDays;
    if ($principal <= 0 || $ratePct <= 0 || $lateDays <= 0) return 0.0;
    return money_r($principal * $ratePct / 100 * $lateDays / 365);
}

/** Interest a party currently owes across all their late bills - worked out,
 *  never charged on its own. Charging it raises a real bill (see
 *  interest_charge_bill), because a debt the customer can be shown and can
 *  dispute has to exist as a document, not as a number that appeared in a
 *  balance. */
function interest_due_for_party($partyId, $asOf = null) {
    $asOf = $asOf ?: today();
    $p = row('SELECT * FROM parties WHERE id = ?', [(int)$partyId]);
    if (!$p) return ['rate' => 0.0, 'amount' => 0.0, 'bills' => []];
    $rate = interest_rate_for($p);
    if ($rate <= 0) return ['rate' => 0.0, 'amount' => 0.0, 'bills' => []];
    $grace = max(0, (int)setting('late_interest_grace_days', '0'));
    $out = []; $total = 0.0;
    foreach (money_due_bills($partyId, 'in', '*') as $b) {
        $due = sale_true_due($b);
        if ($due <= 0.009) continue;
        $from = $b['due_date'] ?: $b['sale_date'];
        $late = (int)days_between($from, $asOf) - $grace;
        $amt = interest_amount($due, $rate, $late);
        if ($amt <= 0.009) continue;
        $out[] = ['invoice_no' => $b['invoice_no'], 'due' => $due, 'days' => $late, 'interest' => $amt];
        $total += $amt;
    }
    return ['rate' => $rate, 'amount' => money_r($total), 'bills' => $out];
}

/** Charge a party the interest they owe, as a real bill.
 *
 *  Interest is NOT quietly added to a balance. A customer must be able to be
 *  shown the thing they are being asked to pay, and to argue with it - so it
 *  is raised as an ordinary invoice with one service line, which prints,
 *  goes on WhatsApp, and can be cancelled like any other bill if the owner
 *  decides to let it go.
 *
 *  No stock, no serials, no payment: a service line and nothing else. */
function interest_charge_bill($partyId, $amount, $note = '') {
    $amount = money_r($amount);
    $party = row('SELECT * FROM parties WHERE id = ?', [(int)$partyId]);
    if (!$party || $amount <= 0.009) return 0;
    $company = row('SELECT * FROM companies ORDER BY id LIMIT 1');
    if (!$company) return 0;

    // one standing service item for interest, made the first time it is needed
    $item = row("SELECT * FROM items WHERE name = 'Interest / late fee' LIMIT 1");
    if (!$item) {
        q("INSERT INTO items (name, selling_price, purchase_price, is_active, item_type, show_on_website)
           VALUES ('Interest / late fee', 0, 0, 1, 'service', 0)");
        $item = row('SELECT * FROM items WHERE id = ?', [insert_id()]);
    }
    $loc = stock_home_location(0, (int)$item['id']);
    $date = today();
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        q('INSERT INTO sales (company_id, party_id, customer_name, customer_mobile, location_id, sale_date,
           price_type, credit_days, subtotal, discount, tax_amount, shipping, adjustment, round_off, total,
           paid, payment_mode, status, notes, created_by, share_token)
           VALUES (?,?,?,?,?,?, ?,0,?,0,0,0,0,0,?, 0,?,?,?,?,?)',
          [$company['id'], (int)$partyId, $party['name'], $party['mobile'], $loc, $date,
           'retail', $amount, $amount, 'credit', 'due',
           trim('Interest on late payment ' . $note),
           $_SESSION['user_id'] ?? (int)val('SELECT id FROM users ORDER BY id LIMIT 1'), share_token()]);
        $saleId = insert_id();
        $invoiceNo = doc_next_no($company['id'], $date, $company['invoice_prefix']);
        q('UPDATE sales SET invoice_no = ? WHERE id = ?', [$invoiceNo, $saleId]);
        q('INSERT INTO sale_items (sale_id, item_id, qty, price, cost_price, tax_rate, total, description)
           VALUES (?,?,1,?,0,0,?,?)',
          [$saleId, (int)$item['id'], $amount, $amount, trim('Interest ' . $note)]);
        if ($own) $pdo->commit();
        log_activity('interest_charge', $party['name'] . ' ₹' . money($amount) . ' ' . $invoiceNo);
        return $saleId;
    } catch (Exception $e) {
        if ($own) $pdo->rollBack();
        throw $e;
    }
}

// ---------- Credit limit ----------

/** How this party stands against the limit set for them.
 *  'over' is what the NEXT bill of $adding would push them past by. */
function credit_limit_state($partyId, $adding = 0) {
    $p = row('SELECT id, name, credit_limit FROM parties WHERE id = ?', [(int)$partyId]);
    if (!$p) return null;
    $limit = (float)$p['credit_limit'];
    // The shop's real exposure is the NET. Money it owes this party can
    // settle their bill, so counting the sale side alone refused a new bill
    // to somebody who, on balance, owed the shop nothing.
    $owed = money_chase_due(party_balance_side((int)$partyId, 'in'), party_balance((int)$partyId));
    $after = money_r($owed + (float)$adding);
    return ['limit' => $limit, 'owed' => money_r($owed), 'after' => $after,
            'set' => $limit > 0.009, 'over' => $limit > 0.009 && $after > $limit + 0.009,
            'excess' => $limit > 0.009 ? max(0.0, money_r($after - $limit)) : 0.0];
}

// ---------- Advance / deposit held for a party ----------

/** Money taken before there was anything to bill it against. It is not a
 *  separate pot - a party's ledger simply nets to their side of zero - so
 *  this is the SAME balance every other screen shows, read from the side it
 *  falls on. The day a bill is raised, the oldest-first settlement rule puts
 *  it against that bill on its own. */
function party_advance($partyId) {
    // they are owed by us on the purchase side = we are holding their money,
    // but only as far as the NET agrees - see money_advance_held()
    return money_advance_held(party_balance_side((int)$partyId, 'out'), party_balance((int)$partyId));
}

/** Every party currently holding an advance with the shop. */
function parties_with_advance($limit = 100) {
    // Through the one shared SQL expression, for the same reason the collection
    // queue needs both sides: a party whose sides cancel out is holding nothing
    // with the shop.
    return all('SELECT p.id, p.name, p.mobile, '
               . money_chase_expr(party_balance_side_expr('p', 'out'), party_balance_expr('p'), 'out') . ' adv
               FROM parties p WHERE p.is_active = 1
               HAVING adv > 0.009 ORDER BY adv DESC LIMIT ' . (int)$limit);
}

// ---------- Instalments ----------

/** A bill's instalment plan with what is really paid on each.
 *
 *  The instalments are a SCHEDULE - dates and amounts. What has been paid is
 *  the bill's own figure, spread over them oldest-first, so there is exactly
 *  one answer to "how much has this bill been paid" and an instalment can
 *  never claim a rupee the bill does not have. */
function installment_plan($saleId) {
    $sale = row('SELECT * FROM sales WHERE id = ?', [(int)$saleId]);
    if (!$sale) return [];
    $rows = all('SELECT * FROM installments WHERE sale_id = ? ORDER BY seq', [(int)$saleId]);
    if (!$rows) return [];
    $paidLeft = max(0.0, (float)$sale['total'] - sale_true_due($sale));
    $out = [];
    foreach ($rows as $r) {
        $amt = (float)$r['amount'];
        $paid = min($amt, $paidLeft);
        $paidLeft = money_r($paidLeft - $paid);
        $pending = money_r($amt - $paid);
        $out[] = $r + ['paid' => money_r($paid), 'pending' => $pending,
                       'state' => $pending <= 0.009 ? 'paid' : ($r['due_date'] < today() ? 'late' : 'due')];
    }
    return $out;
}

/** Lay a bill out in equal instalments, starting one gap after the bill.
 *  Rounding goes on the FIRST instalment, never the last - a customer's
 *  final payment being ₹0.03 odd is how a plan ends in an argument. */
function installment_create($saleId, $count, $gapDays = 30, $startDate = null) {
    $sale = row('SELECT * FROM sales WHERE id = ?', [(int)$saleId]);
    $count = (int)$count;
    if (!$sale || $count < 2) return 0;
    q('DELETE FROM installments WHERE sale_id = ?', [(int)$saleId]);
    $total = money_r((float)$sale['total']);
    $each = money_r(floor($total / $count * 100) / 100);
    $first = money_r($total - $each * ($count - 1));
    $start = $startDate ?: $sale['sale_date'];
    for ($i = 1; $i <= $count; $i++) {
        q('INSERT INTO installments (sale_id, party_id, seq, due_date, amount, created_by) VALUES (?,?,?,?,?,?)',
          [(int)$saleId, $sale['party_id'], $i,
           date('Y-m-d', strtotime($start . ' +' . ($i * max(1, (int)$gapDays)) . ' days')),
           $i === 1 ? $first : $each, $_SESSION['user_id'] ?? null]);
    }
    return $count;
}

// ---------- Cheques ----------

function cheque_statuses() { return ['in_hand' => 'on hand', 'deposited' => 'Deposited in the bank', 'cleared' => 'passed', 'bounced' => 'Bounced', 'cancelled' => 'Cancelled']; }

/** Record a cheque against a payment. The payment row is the money; this is
 *  the piece of paper, which can still bounce. */
function cheque_add(array $c) {
    q('INSERT INTO cheques (direction, party_id, payment_id, cheque_no, bank_name, cheque_date, amount,
       status, bank_account_id, notes, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
      // Every OPTIONAL field defaults here. Without that, a caller who leaves
      // one out - which is the normal case for a cash-counter cheque with no
      // bank account picked - writes a PHP warning on every single call. The
      // cheque still saved correctly, so nobody noticed until the error log
      // was 159 lines of the same line, and a log that full is a log nobody
      // reads when something real goes wrong.
      //
      // cheque_no and amount stay undefaulted on purpose: a cheque with
      // neither is a mistake in the calling code, and should say so.
      [$c['direction'] ?? 'in', ($c['party_id'] ?? null) ?: null, ($c['payment_id'] ?? null) ?: null,
       trim((string)$c['cheque_no']), trim((string)($c['bank_name'] ?? '')) ?: null,
       ($c['cheque_date'] ?? null) ?: today(), (float)$c['amount'], $c['status'] ?? 'in_hand',
       ($c['bank_account_id'] ?? null) ?: null, trim((string)($c['notes'] ?? '')) ?: null,
       $_SESSION['user_id'] ?? null]);
    return insert_id();
}

/** Cheques that should be in the bank by now but are still sitting in the
 *  drawer - the money the shop already counted as received and has not. */
function cheques_due($onOrBefore = null) {
    return all("SELECT c.*, p.name party_name FROM cheques c LEFT JOIN parties p ON p.id = c.party_id
                WHERE c.status = 'in_hand' AND c.cheque_date <= ? ORDER BY c.cheque_date, c.id",
               [$onOrBefore ?: today()]);
}

// ---------- Bank / UPI charges ----------

/** What the bank quietly took out of a payment. It is a real cost of doing
 *  business, so it is written as an ordinary expense in the category the
 *  reports already group under - not hidden inside the payment amount, where
 *  nobody would ever see how much a year it adds up to. */
function bank_charge_post($amount, $date, $bankAccountId, $mode, $note = '') {
    $amount = money_r($amount);
    if ($amount <= 0.009) return 0;
    $cat = in_array($mode, ['upi', 'card', 'razorpay'], true) ? 'Payment Gateway Charges' : 'Bank Charges & Interest';
    q('INSERT INTO expenses (exp_date, category, amount, mode, bank_account_id, notes, location_id, created_by)
       VALUES (?,?,?,?,?,?,?,?)',
      [$date ?: today(), $cat, $amount, 'bank', $bankAccountId ?: null,
       trim('Bank/UPI charges ' . $note), current_user()['location_id'] ?? null, $_SESSION['user_id'] ?? null]);
    return insert_id();
}

// ---------- Collection reminders ----------

/** Send ONE payment reminder on WhatsApp: the same wording, the same picture
 *  and the same template wherever it is sent from - the Aging report's single
 *  send, its bulk send, or the party's own ledger page.
 *
 *  It was written out three times before, and the copies had already drifted:
 *  only the bulk one told the provider it was a reminder (wa_context), so the
 *  other two went out on the generic template once the 24-hour window had
 *  closed. Returns true when it went.
 *
 *  Logging is left to the caller: one send logs one line, a bulk run logs a
 *  single summary. */
function collection_reminder_send($mobile, $amount, $pname = '') {
    require_once __DIR__ . '/billimage.php';
    $mobile = trim((string)$mobile);
    $amount = (float)$amount;
    if ($mobile === '' || $amount <= 0.009) return false;

    $shop = setting('app_name', 'AK Computer');
    $dir = up_dir('reminders');
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $name = 'reminder_' . preg_replace('/\D/', '', $mobile) . '_' . substr(md5(microtime() . $pname), 0, 6) . '.jpg';
    file_put_contents($dir . '/' . $name, reminder_image_jpg($shop, $amount));

    wa_context(['kind' => 'reminder']);
    $msg = wa_template('aging_reminder', ['amount' => money($amount), 'shop' => $shop, 'customer' => $pname]);
    return send_whatsapp($mobile, $msg, base_url(up_rel('reminders') . '/' . $name));
}

// ---------- Misc ----------
function share_token() { return bin2hex(random_bytes(16)); }

// payment_status() moved to includes/money.php (unchanged).

// ---------- AMC / recurring billing ----------
function amc_advance_date($date, $cycle) {
    // whole months, with the day clamped - see month_add(). A contract billed
    // monthly from the 31st used to jump 31 Jan -> 3 Mar and skip February.
    $map = ['monthly' => 1, 'quarterly' => 3, 'half_yearly' => 6, 'yearly' => 12];
    return month_add($date, $map[$cycle] ?? 12);
}

/** Auto-create a sale invoice for one AMC billing cycle. Returns
 *  ['sale_id'=>, 'invoice_no'=>, 'total'=>] on success, null on failure. */
function amc_generate_invoice($contract) {
    $item = row('SELECT * FROM items WHERE id = ?', [$contract['item_id']]);
    $company = row('SELECT * FROM companies WHERE id = ?', [$contract['company_id']]);
    $party = row('SELECT * FROM parties WHERE id = ?', [$contract['party_id']]);
    if (!$item || !$company || !$party) return null;
    $tr = $company['is_gst'] ? (float)$item['tax_rate'] : 0;
    $subtotal = (float)$contract['amount'];
    $tax = round($subtotal * $tr / 100, 2);
    $total = $subtotal + $tax;
    $today = today();
    $credit_days = (int)$party['credit_days'];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        q('INSERT INTO sales (company_id, party_id, customer_name, customer_mobile, location_id, sale_date, price_type,
           credit_days, due_date, subtotal, tax_amount, total, paid, payment_mode, status, notes, created_by, share_token, amc_contract_id)
           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
          [$company['id'], $party['id'], $party['name'], $party['mobile'], $contract['location_id'], $today, 'retail',
           $credit_days, $credit_days ? date('Y-m-d', strtotime("$today +$credit_days days")) : null,
           $subtotal, $tax, $total, 0, 'credit', 'due', 'AMC renewal: ' . $contract['title'], $contract['created_by'], share_token(), $contract['id']]);
        $sale_id = insert_id();
        $invoice_no = $company['invoice_prefix'] . '-' . date('y') . '-' . str_pad($sale_id, 5, '0', STR_PAD_LEFT);
        q('UPDATE sales SET invoice_no = ? WHERE id = ?', [$invoice_no, $sale_id]);
        q('INSERT INTO sale_items (sale_id, item_id, qty, price, cost_price, tax_rate, total) VALUES (?,?,?,?,?,?,?)',
          [$sale_id, $item['id'], 1, $subtotal, 0, $tr, $subtotal]);
        $pdo->commit();
        return ['sale_id' => $sale_id, 'invoice_no' => $invoice_no, 'total' => $total];
    } catch (Exception $e) {
        $pdo->rollBack();
        return null;
    }
}

function status_badge($status) {
    $map = [
        'paid' => 'ok', 'accepted' => 'ok', 'completed' => 'ok', 'delivered' => 'ok', 'received_back' => 'ok', 'converted' => 'ok',
        'due' => 'bad', 'cancelled' => 'bad', 'rejected' => 'bad', 'returned_unrepaired' => 'bad',
        'partial' => 'warn', 'pending' => 'warn', 'sent' => 'warn', 'outsourced' => 'warn', 'started' => 'warn', 'in_progress' => 'warn',
        'received' => 'info', 'assigned' => 'info', 'open' => 'info', 'in_stock' => 'ok', 'with_staff' => 'warn', 'sold' => 'info', 'claim' => 'warn',
        'won' => 'ok', 'lost' => 'bad', 'resolved' => 'ok', 'closed' => 'info', 'done' => 'ok',
        'low' => 'info', 'medium' => 'warn', 'high' => 'warn', 'urgent' => 'bad',
    ];
    $cls = $map[$status] ?? 'info';
    return '<span class="badge badge-' . $cls . '">' . e(str_replace('_', ' ', $status)) . '</span>';
}

// ---------- Scheduled reports (WhatsApp text digest, processed by cron.php) ----------
/** Builds the WhatsApp message body for one report_schedules row. Kept
 *  intentionally short (a text summary, not the full report) since this is
 *  meant to be read on a phone, not a replacement for opening the report. */
function report_schedule_build_message($s) {
    $shop = setting('app_name', 'AK Computer');
    $locJoin = $s['location_id'] ? ' AND s.location_id = ' . (int)$s['location_id'] : '';
    $today = today();
    switch ($s['report_key']) {
        case 'day_full':
            require_once __DIR__ . '/day_report.php';
            return day_report_message($today, $s['location_id'] ?: null);
        case 'daily':
            $t = row("SELECT COUNT(*) c, COALESCE(SUM(total),0) tot FROM sales WHERE is_cancelled = 0 AND sale_date = ?$locJoin", [$today]);
            $y = row("SELECT COUNT(*) c, COALESCE(SUM(total),0) tot FROM sales WHERE is_cancelled = 0 AND sale_date = DATE_SUB(?, INTERVAL 1 DAY)$locJoin", [$today]);
            return "*$shop* - Daily Sales ({$today})\nToday: *₹" . money($t['tot']) . "* ({$t['c']} bills)\nYesterday: ₹" . money($y['tot']) . " ({$y['c']} bills)";
        case 'business':
            $mStart = date('Y-m-01');
            $rev = (float)val("SELECT COALESCE(SUM(total),0) FROM sales WHERE is_cancelled = 0 AND sale_date BETWEEN ? AND ?$locJoin", [$mStart, $today]);
            $exp = (float)val("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE exp_date BETWEEN ? AND ?" . ($s['location_id'] ? ' AND location_id = ' . (int)$s['location_id'] : ''), [$mStart, $today]);
            // same cost rule as the on-screen Business Report, so the digest
            // that lands on WhatsApp cannot quote a different profit
            $cost = (float)val("SELECT COALESCE(SUM(" . profit_cost_sql() . "),0) FROM sale_items si JOIN sales s ON s.id = si.sale_id JOIN items i ON i.id = si.item_id
                                 WHERE s.is_cancelled = 0 AND s.sale_date BETWEEN ? AND ?$locJoin", [$mStart, $today]);
            return "*$shop* - Business Report (month to date)\nRevenue: ₹" . money($rev) . "\nExpenses: ₹" . money($exp) . "\nEst. Gross Profit: *₹" . money($rev - $cost - $exp) . "*";
        case 'branch_staff':
            $top = row("SELECT l.name, COALESCE(SUM(s.total),0) rev FROM locations l LEFT JOIN sales s ON s.location_id = l.id AND s.is_cancelled = 0 AND s.sale_date BETWEEN ? AND ?
                        WHERE l.is_active = 1 GROUP BY l.id ORDER BY rev DESC LIMIT 1", [date('Y-m-01'), $today]);
            $topStaff = row("SELECT u2.name, COALESCE(SUM(s.total),0) rev FROM users u2 LEFT JOIN sales s ON s.created_by = u2.id AND s.is_cancelled = 0 AND s.sale_date BETWEEN ? AND ?
                              WHERE u2.is_active = 1 GROUP BY u2.id ORDER BY rev DESC LIMIT 1", [date('Y-m-01'), $today]);
            return "*$shop* - Branch/Staff Leaders (month to date)\nTop branch: *" . ($top['name'] ?? '-') . "* (₹" . money($top['rev'] ?? 0) . ")\nTop staff: *" . ($topStaff['name'] ?? '-') . "* (₹" . money($topStaff['rev'] ?? 0) . ")\nSee full report in Reports > Branch/Staff Comparison.";
        case 'low':
            $items = low_stock_items($s['location_id'] ?: null);
            $names = array_slice(array_column($items, 'name'), 0, 5);
            return "*$shop* - Low Stock Alert\n" . count($items) . " item(s) below minimum" . ($names ? ":\n- " . implode("\n- ", $names) : '.') . (count($items) > 5 ? "\n...and " . (count($items) - 5) . ' more' : '');
        default:
            return "*$shop* - Scheduled report \"" . $s['name'] . '"';
    }
}

// ---------- Charts (hand-rolled inline SVG - no charting library in this
// project). Same visual idiom as the dashboard's original sales chart,
// pulled out into reusable helpers so trend/comparison reports don't each
// reimplement the SVG math. Both return a ready-to-echo HTML string. ----------
/** $data = [['label'=>..., 'val'=>...], ...]. Line + filled-area chart. */
function svg_line_chart($data, $color = '#1a56db') {
    if (!$data) return '<p class="muted">No data.</p>';
    $w = 600; $h = 220; $padL = 10; $padR = 10; $padT = 24; $padB = 34;
    $maxVal = max(1, max(array_column($data, 'val')));
    $iw = ($w - $padL - $padR) / (count($data) - 1 ?: 1);
    $pts = [];
    foreach ($data as $ci => $cv) {
        $x = $padL + $ci * $iw;
        $y = $padT + ($h - $padT - $padB) * (1 - $cv['val'] / $maxVal);
        $pts[] = [$x, $y, $cv];
    }
    $poly = implode(' ', array_map(fn($p) => round($p[0], 1) . ',' . round($p[1], 1), $pts));
    $area = "$padL," . ($h - $padB) . " $poly " . round(end($pts)[0], 1) . ',' . ($h - $padB);
    $rgb = sscanf($color, '#%02x%02x%02x');
    $fill = 'rgba(' . $rgb[0] . ',' . $rgb[1] . ',' . $rgb[2] . ',.12)';
    $fmt = fn($v) => $v >= 100000 ? round($v / 100000, 1) . 'L' : ($v >= 1000 ? round($v / 1000, 1) . 'k' : round($v));
    $out = '<div class="chart-wrap"><svg viewBox="0 0 600 220" preserveAspectRatio="xMidYMid meet">';
    $out .= '<polygon points="' . e($area) . '" fill="' . e($fill) . '"/>';
    $out .= '<polyline points="' . e($poly) . '" fill="none" stroke="' . e($color) . '" stroke-width="3" stroke-linejoin="round" stroke-linecap="round"/>';
    foreach ($pts as $p) {
        $out .= '<circle cx="' . round($p[0], 1) . '" cy="' . round($p[1], 1) . '" r="4.5" fill="' . e($color) . '"/>';
        $out .= '<text x="' . round($p[0], 1) . '" y="' . ($h - 12) . '" text-anchor="middle" font-size="13" fill="#64748b">' . e($p[2]['label']) . '</text>';
        if ($p[2]['val'] > 0) $out .= '<text x="' . round($p[0], 1) . '" y="' . (round($p[1], 1) - 10) . '" text-anchor="middle" font-size="11" fill="#334155">' . e($fmt($p[2]['val'])) . '</text>';
    }
    $out .= '</svg></div>';
    return $out;
}
/** $data = [['label'=>..., 'val'=>...], ...]. Horizontal bar chart - reads
 *  top-to-bottom, works well for a ranked comparison (branches, staff,
 *  top products) without needing to rotate axis labels. */
function svg_bar_chart($data, $color = '#1a56db') {
    if (!$data) return '<p class="muted">No data.</p>';
    $rowH = 32; $padL = 140; $padR = 70; $w = 600; $h = count($data) * $rowH + 16;
    $maxVal = max(1, max(array_column($data, 'val')));
    $barMaxW = $w - $padL - $padR;
    $fmt = fn($v) => $v >= 100000 ? round($v / 100000, 1) . 'L' : ($v >= 1000 ? round($v / 1000, 1) . 'k' : round($v, 1));
    $out = '<div class="chart-wrap"><svg viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="xMidYMid meet">';
    foreach ($data as $i => $d) {
        $y = $i * $rowH + 8;
        $bw = $maxVal > 0 ? $barMaxW * ($d['val'] / $maxVal) : 0;
        $out .= '<text x="' . ($padL - 10) . '" y="' . ($y + 16) . '" text-anchor="end" font-size="12" fill="#334155">' . e(mb_substr($d['label'], 0, 18)) . '</text>';
        $out .= '<rect x="' . $padL . '" y="' . $y . '" width="' . max(2, round($bw, 1)) . '" height="20" rx="4" fill="' . e($color) . '"/>';
        $out .= '<text x="' . ($padL + $bw + 8) . '" y="' . ($y + 16) . '" font-size="12" fill="#334155">' . e($fmt($d['val'])) . '</text>';
    }
    $out .= '</svg></div>';
    return $out;
}

/** Usage meter for Cost Analytics: one row per API call/message. Tolerant of
 *  the table not existing yet (pre-migrate v49) - never breaks the caller.
 *  gemini: units = tokens (in/out) · whatsapp: units_out = 1 message ·
 *  future services (sms/email/ocr/maps/...) just pass a new $service. */
function api_usage_log($service, $provider = '', $in = 0, $out = 0) {
    try {
        q('INSERT INTO api_usage (service, provider, units_in, units_out) VALUES (?,?,?,?)',
          [mb_substr($service, 0, 20), mb_substr($provider, 0, 60), (int)$in, (int)$out]);
    } catch (Exception $e) { /* metering must never block work */ }
}

/**
 * What went wrong, in words a shop person understands. Our own messages
 * ("Not enough stock...") pass through as they are; a database error is
 * turned into what it means and what to do. The full error still goes to
 * the error log, so nothing is hidden from whoever fixes it.
 */
function plain_error(Throwable $e) {
    $m = $e->getMessage();
    if (!($e instanceof PDOException) && strpos($m, 'SQLSTATE') === false) return $m;
    error_log('plain_error: ' . $m);
    $map = [
        'Duplicate entry'          => 'This is already there — the same name or number exists. Use a different one.',
        'foreign key constraint'   => 'This is used somewhere else (a bill, a payment…), so it cannot be removed. You can mark it inactive instead.',
        'Lock wait timeout'        => 'Someone else was saving at the same moment. Nothing was lost — please press Save again.',
        'Deadlock'                 => 'Someone else was saving at the same moment. Nothing was lost — please press Save again.',
        'Data too long'            => 'Some text is too long. Please shorten it and save again.',
        'Out of range'             => 'A number is too big. Please check the amounts and quantities.',
        'Incorrect date'           => 'A date is not right. Please pick it again from the calendar.',
        'cannot be null'           => 'Something required is empty. Please fill every box marked *.',
        "doesn't exist"            => 'This part needs an update. Ask the admin to open Settings → Update → Migrate.',
        'Unknown column'           => 'This part needs an update. Ask the admin to open Settings → Update → Migrate.',
        'gone away'                => 'The connection dropped for a moment. Nothing was saved — please try again.',
    ];
    foreach ($map as $needle => $say) if (stripos($m, $needle) !== false) return $say;
    return 'It could not be saved. Nothing was changed — please try again, and tell the admin if it keeps happening.';
}


/** A key only this shop knows, made once, kept encrypted - signs the links handed to suppliers etc. */
function portal_secret() {
    $k = (string)setting('portal_secret', '');
    if ($k === '') { $k = bin2hex(random_bytes(24)); set_setting('portal_secret', $k); }
    return $k;
}
/** The signature on a link for one thing ("supplier", 12). A changed id or a guessed link fails. */
function portal_sig($kind, $id) { return substr(hash_hmac('sha256', $kind . ':' . $id, portal_secret()), 0, 24); }
function portal_ok($kind, $id, $sig) { return is_string($sig) && hash_equals(portal_sig($kind, $id), $sig); }
/** The supplier's own page: their bills, what was paid, purchase orders. */
function supplier_portal_url($partyId) { return base_url('supplier.php?p=' . (int)$partyId . '&s=' . portal_sig('supplier', (int)$partyId)); }

/** Write down a customer's yes/no to messages, with where it came from - so "who agreed, when, how" can always be shown. */
function consent_record($partyId, $kind, $given, $source) {
    try {
        $u = current_user();
        q('INSERT INTO consent_log (party_id, kind, given, source, by_user) VALUES (?,?,?,?,?)',
          [(int)$partyId, $kind === 'collection' ? 'collection' : 'marketing', $given ? 1 : 0, mb_substr((string)$source, 0, 40), $u['id'] ?? null]);
    } catch (Exception $e) { /* before v89 */ }
}

/** The 10-digit Indian mobile inside however it was typed: "+91 90999 61124",
 *  "090999 61124", "91-9099961124" and "9099961124" are all 9099961124.
 *  Anything shorter than 10 digits comes back as its digits, unchanged. */
function mobile10($m) {
    $d = preg_replace('/\D/', '', (string)$m);
    return strlen($d) > 10 ? substr($d, -10) : $d;
}

/** The party already saved under this mobile, however either was typed.
 *  Active parties first, then the one with the most bills. null if none. */
/** A credit bill typed with only a NAME (no mobile, no party picked) used to stay a
 *  "walk-in" bill - its due then showed on no party and never under You'll Get.
 *  The same name finds that party again (one match only), else a new party is made. */
function party_for_name($name) {
    $n = trim(preg_replace('/\s+/', ' ', (string)$name));
    if ($n === '' || preg_match('/^walk[\s-]*in/i', $n)) return null;
    $hit = all('SELECT id, is_active FROM parties WHERE LOWER(TRIM(name)) = LOWER(?) ORDER BY is_active DESC, id LIMIT 2', [$n]);
    if (count($hit) === 1) {
        if (!(int)$hit[0]['is_active']) q('UPDATE parties SET is_active = 1 WHERE id = ?', [(int)$hit[0]['id']]);
        return (int)$hit[0]['id'];
    }
    if (count($hit) > 1) return (int)$hit[0]['id'];   // several with this name: the active, oldest one
    q("INSERT INTO parties (name, type, mobile, credit_days, opening_balance, is_active) VALUES (?, 'customer', '', 0, 0, 1)", [mb_substr($n, 0, 120)]);
    return (int)insert_id();
}

function party_by_mobile($m) {
    $m10 = mobile10($m);
    if (strlen($m10) !== 10) return null;
    return row("SELECT p.* FROM parties p
                WHERE RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(p.mobile,' ',''),'-',''),'+',''),'(',''),')',''),10) = ?
                ORDER BY p.is_active DESC, (SELECT COUNT(*) FROM sales s WHERE s.party_id = p.id) DESC, p.id
                LIMIT 1", [$m10]);
}

/** A customer's mobile for the screen: in full for staff who may see contacts
 *  (permission "parties.contact"), otherwise 98•••••210. */
function show_mobile($m) {
    $m = (string)$m;
    if ($m === '' || (function_exists('can') && can('parties.contact'))) return $m;
    $d = preg_replace('/\D/', '', $m);
    return strlen($d) < 6 ? '•••' : substr($d, 0, 2) . str_repeat('•', max(1, strlen($d) - 5)) . substr($d, -3);
}
/** A tel: link when the number may be seen, else just the masked number. */
function mobile_link($m, $label = null) {
    if ((string)$m === '') return '';
    return can('parties.contact') ? '<a href="tel:' . e($m) . '">' . ($label ?? e($m)) . '</a>' : e(show_mobile($m));
}


/** Did the owner's one-time code come with this bill change? (one bill, 15 minutes, 5 tries, used once) */
function edit_code_ok($saleId, $code) {
    $c = $_SESSION['edit_code'] ?? null;
    if (!$c || (int)$c['sale'] !== (int)$saleId || time() > $c['until'] || $c['tries'] >= 5 || !preg_match('/^\d{6}$/', (string)$code)) return false;
    $_SESSION['edit_code']['tries']++;
    if (!password_verify((string)$code, $c['hash'])) return false;
    unset($_SESSION['edit_code']);
    log_activity('edit_code_used', 'sale ' . (int)$saleId);
    return true;
}


/** The login someone typed: their username, or the e-mail saved on their account. */
function login_find_user($typed) {
    $t = trim((string)$typed);
    if ($t === '') return null;
    $u = row('SELECT * FROM users WHERE username = ? AND is_active = 1', [$t]);
    if (!$u && strpos($t, '@') !== false) {
        try { $u = row('SELECT * FROM users WHERE email = ? AND is_active = 1', [mb_strtolower($t)]); } catch (Exception $e) { $u = null; }   // before v90
    }
    return $u ?: null;
}

/** Make a password-reset link for one login: 30 minutes, used once; only its hash is kept. */
function password_reset_link($userId) {
    $tok = bin2hex(random_bytes(32));
    q('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL', [(int)$userId]);   // only the newest link works
    q('INSERT INTO password_resets (user_id, token_hash, expires_at, ip) VALUES (?,?,DATE_ADD(NOW(), INTERVAL 30 MINUTE),?)', [(int)$userId, hash('sha256', $tok), client_ip()]);
    return base_url('reset_password.php?t=' . $tok);
}
/** The login a reset link belongs to, while it is still valid. */
function password_reset_user($tok) {
    if (!preg_match('/^[a-f0-9]{64}$/', (string)$tok)) return null;
    return row('SELECT r.id reset_id, u.* FROM password_resets r JOIN users u ON u.id = r.user_id AND u.is_active = 1
                WHERE r.token_hash = ? AND r.used_at IS NULL AND r.expires_at > NOW()', [hash('sha256', $tok)]);
}
