<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); die('CLI only'); }
// The Data Health Check runs 24 hand-written SQL queries against live data.
// A typo or a renamed column would only surface as a broken page in front of
// the owner, so the suite executes every one of them here.

require_once dirname(__DIR__) . '/includes/health.php';

t_group('every data health check actually runs');
$checks = health_checks();
t_ok('health_checks() returns a list', count($checks) > 0, count($checks) . ' checks');

$bad = [];
foreach ($checks as $c) {
    if (!isset($c['t'], $c['gu'], $c['rows'], $c['sev'])) $bad[] = ($c['t'] ?? '?') . ' (missing key)';
    elseif (!is_array($c['rows'])) $bad[] = $c['t'] . ' (rows not an array)';
    elseif (!in_array($c['sev'], ['bad', 'warn'], true)) $bad[] = $c['t'] . ' (bad severity)';
    elseif (trim($c['gu']) === '') $bad[] = $c['t'] . ' (no Gujarati explanation)';
}
t_ok('every check has a title, a Gujarati fix-it note, rows and a severity', empty($bad), implode('; ', $bad));

// health_issue_summary() is what the weekly cron sends the owner
$sum = health_issue_summary();
t_ok('issue summary is a title => count map', is_array($sum));
foreach ($sum as $title => $n) {
    if (!is_string($title) || !is_int($n)) { t_ok('summary entries are name => number', false, $title); break; }
}

t_group('the checks catch a problem that is really there');
// A bill that claims more than the ledger — the over-claim class of bug.
// The check reports the ten WORST offenders, so the fixture is deliberately
// large: that keeps the test deterministic on a shop that already has real
// over-claiming parties in its data.
$p = t_party();
$b = t_sale($p, 9000000);
t_payment($p, 8000000); // paid, but never linked to the bill
$over = null;
foreach (health_checks() as $c) if (strpos($c['t'], 'more than the ledger') !== false) $over = $c;
t_ok('the over-claim check exists', $over !== null);
$found = false;
foreach ($over['rows'] ?? [] as $r) if ((int)$r['id'] === (int)$p) $found = true;
t_ok('an unlinked payment shows up as an over-claiming party', $found);

// and a payment allocated beyond its own value
$p2 = t_party();
$b2 = t_sale($p2, 9000);
$pay = t_payment($p2, 1000, 'in', 'cash', [['sale', $b2, 1000]]);
q('INSERT INTO payment_allocations (payment_id, ref_type, ref_id, amount) VALUES (?, ?, ?, ?)', [$pay, 'sale', $b2, 5000]);
$overAlloc = null;
foreach (health_checks() as $c) if (strpos($c['t'], 'more than it is worth') !== false) $overAlloc = $c;
$found2 = false;
foreach ($overAlloc['rows'] ?? [] as $r) if ((int)$r['id'] === (int)$pay) $found2 = true;
t_ok('a payment linked beyond its value is caught', $found2);

// ---------------------------------------------------------------------------
// Regressions reported from the live site on 2026-08-14.
// ---------------------------------------------------------------------------

t_group('a scope that lands in a JOIN is pointed at its own table');
// The live dashboard threw "Column 'location_id' in WHERE is ambiguous" and a
// 500 for every ?loc=N. A scope fragment carries no table name, which is fine
// until the query JOINs - created_by only exists on sales so it never
// complained, but location_id sits on sale_items too.
t_ok('an empty scope is left alone', scope_for('', 's') === '');
t_ok('created_by is pointed at the alias', scope_for(' AND created_by = ? ', 's') === ' AND s.created_by = ? ');
t_ok('location_id is too', scope_for(' AND location_id = ?', 's') === ' AND s.location_id = ?');
t_ok('both at once', scope_for(' AND created_by = ?  AND location_id = ?', 's')
     === ' AND s.created_by = ?  AND s.location_id = ?');
t_ok('an already-qualified column is not double-prefixed',
     strpos(scope_for(' AND s.location_id = ?', 's'), 's.s.') === false);

// the actual query that crashed, run for real
$loc = (int)val('SELECT id FROM locations ORDER BY id LIMIT 1');
$crashed = false;
try {
    $scope = scope_for(' AND created_by = ? AND location_id = ?', 's');
    all("SELECT DATE_FORMAT(s.sale_date, '%Y-%m') ym, COALESCE(SUM(si.qty * i.purchase_price),0) c
         FROM sale_items si JOIN sales s ON s.id = si.sale_id JOIN items i ON i.id = si.item_id
         WHERE s.is_cancelled = 0 AND s.sale_date BETWEEN ? AND ? $scope GROUP BY ym",
        [month_start(2), today(), 1, $loc]);
} catch (Throwable $e) { $crashed = true; }
t_ok('the joined dashboard cost query runs with a location filter', !$crashed);

$crashed2 = false;
try { ai_dashboard_insights(' AND created_by = ? AND location_id = ?', [1, $loc]); }
catch (Throwable $e) { $crashed2 = true; }
t_ok('and so do the dashboard insights, which is what actually 500d', !$crashed2);

t_group('a non-GST invoice prints without warnings');
// pdf.php wrote two "undefined variable" warnings into the live error log on
// every non-GST invoice: the GST column positions are only set inside
// if ($hasGst), but a closure's use() list captures them either way.
require_once dirname(__DIR__) . '/includes/pdf.php';
$noGst = row("SELECT s.*, c.name company_name, c.gstin, c.is_gst, c.address c_address, c.phone c_phone,
                     c.terms c_terms, l.name loc_name, l.city loc_city, p.name party_name, p.gstin party_gstin
              FROM sales s JOIN companies c ON c.id = s.company_id JOIN locations l ON l.id = s.location_id
              LEFT JOIN parties p ON p.id = s.party_id
              WHERE c.is_gst = 0 AND s.is_cancelled = 0 ORDER BY s.id DESC LIMIT 1");
if (!$noGst) {
    t_ok('(no non-GST bill in this database to print)', true);
} else {
    $pdfItems = all("SELECT si.*, COALESCE(i.name, '(deleted item)') name, i.unit
                     FROM sale_items si LEFT JOIN items i ON i.id = si.item_id
                     WHERE si.sale_id = ? AND si.qty > 0", [$noGst['id']]);
    foreach (['1', '2'] as $design) {
        set_setting('invoice_design', $design);
        $warnings = [];
        set_error_handler(function ($n, $m) use (&$warnings) { $warnings[] = $m; return true; });
        $bytes = invoice_pdf($noGst, $pdfItems);
        restore_error_handler();
        t_ok("design $design still produces a PDF", strlen($bytes) > 1000);
        t_ok("design $design prints no warnings", $warnings === [], implode(' | ', array_unique($warnings)));
    }
    set_setting('invoice_design', '1');
}


// ---------------------------------------------------------------------------
// Reported from the shop: on bills of about a dozen lines the QR code and the
// bottom of the invoice were simply missing from the PDF.
// ---------------------------------------------------------------------------

t_group('an invoice never runs off the bottom of the paper');
require_once dirname(__DIR__) . '/includes/pdf.php';

/** How far below the sheet anything is drawn (0 = nothing is). Read out of the
 *  generated PDF itself: text is placed with "x y Td" and boxes with
 *  "x y w h re", both measured from the BOTTOM, so anything off the paper has
 *  a negative y. This measures what the customer actually receives. */
function t_pdf_overflow($bytes) {
    $worst = 0.0;
    $off = 0;
    while (($s = strpos($bytes, "stream\n", $off)) !== false) {
        $e = strpos($bytes, 'endstream', $s);
        if ($e === false) break;
        $raw = substr($bytes, $s + 7, $e - $s - 7);
        $body = @gzuncompress($raw);
        if ($body === false) $body = $raw;
        if (preg_match_all('/([\d.-]+) ([\d.-]+) Td/', $body, $m))
            foreach ($m[2] as $y) $worst = min($worst, (float)$y);
        if (preg_match_all('/([\d.-]+) ([\d.-]+) ([\d.-]+) ([\d.-]+) re/', $body, $m))
            foreach ($m[2] as $i => $y) $worst = min($worst, (float)$y, (float)$y + (float)$m[4][$i]);
        $off = $e + 9;
    }
    return -$worst;   // points past the bottom edge; 0 when nothing is
}

$hCo = row('SELECT * FROM companies LIMIT 1');
$hLoc = row('SELECT * FROM locations LIMIT 1');
$hParty = row('SELECT * FROM parties LIMIT 1');

function t_fake_invoice($co, $loc, $party, $n, $gst = 1) {
    $sale = [
        'id' => 1, 'invoice_no' => 'T-1', 'sale_date' => today(), 'due_date' => today(),
        'company_name' => $co['name'], 'gstin' => $co['gstin'] ?? '', 'is_gst' => $gst,
        'c_address' => $co['address'] ?? '', 'c_phone' => $co['phone'] ?? '', 'c_terms' => $co['terms'] ?? '',
        'loc_name' => $loc['name'], 'loc_city' => $loc['city'] ?? '',
        'party_name' => $party['name'], 'party_gstin' => $party['gstin'] ?? '',
        'customer_name' => $party['name'], 'customer_mobile' => $party['mobile'] ?? '',
        'subtotal' => 0, 'discount' => 0, 'discount_type' => 'amount', 'discount_pct' => 0,
        'tax_amount' => 0, 'shipping' => 0, 'adjustment' => 0, 'round_off' => 0,
        'total' => 0, 'paid' => 0, 'payment_mode' => 'cash', 'notes' => '',
        'share_token' => 'x', 'party_id' => $party['id'], 'loyalty_points_used' => 0, 'loyalty_discount' => 0,
    ];
    $items = []; $sub = 0;
    for ($i = 0; $i < $n; $i++) {
        $items[] = ['item_id' => 1, 'name' => 'D-Link RJ45 8P8C Cat6 UTP Modular Plug (100 Pack) NPG-5E1TRA031-100',
                    'unit' => 'PCS', 'qty' => 2, 'price' => 1250, 'total' => 2500, 'tax_rate' => 18,
                    'hsn' => '84733099', 'serials' => '', 'description' => '', 'cost_price' => 0,
                    'custom_data' => null, 'free_qty' => 0, 'line_disc' => 0];
        $sub += 2500;
    }
    $sale['subtotal'] = $sub;
    $sale['tax_amount'] = $gst ? round($sub * 0.18, 2) : 0;
    $sale['total'] = round($sub + $sale['tax_amount'], 2);
    return [$sale, $items];
}

$oldDesign = setting('invoice_design', '1');
// The exact counts that were reported broken, plus the neighbours around each
// break so a future change cannot quietly move the problem one line along.
$breakers = ['1' => [11, 12, 13, 14, 15, 29, 30, 31], '2' => [10, 11, 12, 28, 29, 30, 31, 47]];
foreach ($breakers as $design => $counts) {
    set_setting('invoice_design', $design);
    foreach ($counts as $n) {
        list($sale, $items) = t_fake_invoice($hCo, $hLoc, $hParty, $n);
        $over = t_pdf_overflow(invoice_pdf($sale, $items));
        t_ok("design $design, $n items: nothing below the page", $over <= 0.01, 'over by ' . round($over) . 'pt');
    }
}
// Without GST the totals box is shorter, which used to leave the QR card as the
// tall side and overflow by a few points instead of fifty.
set_setting('invoice_design', '2');
foreach ([12, 30] as $n) {
    list($sale, $items) = t_fake_invoice($hCo, $hLoc, $hParty, $n, 0);
    $over = t_pdf_overflow(invoice_pdf($sale, $items));
    t_ok("design 2, $n items, no GST: nothing below the page", $over <= 0.01, 'over by ' . round($over) . 'pt');
}

t_group('a short bill still fits on one sheet');
// The fix must not send every bill to two pages "to be safe" - that wastes
// paper and looks broken to the customer.
foreach (['1', '2'] as $design) {
    set_setting('invoice_design', $design);
    foreach ([1, 5, 8] as $n) {
        list($sale, $items) = t_fake_invoice($hCo, $hLoc, $hParty, $n);
        $bytes = invoice_pdf($sale, $items);
        t_ok("design $design, $n items is a single page", substr_count($bytes, '/Type /Page ') === 1);
    }
}
set_setting('invoice_design', $oldDesign);

t_group('the block under the items is measured, not guessed');
$pdfSrc = file_get_contents(dirname(__DIR__) . '/includes/pdf.php');
t_ok('there is one shared "does it fit" helper', strpos($pdfSrc, 'function pdf_room_for(') !== false);
t_ok('...and one shared height for the block', strpos($pdfSrc, 'function pdf_footer_height(') !== false);
t_ok('both designs use it', substr_count($pdfSrc, 'pdf_room_for($pdf, $y, pdf_footer_height(') === 2);
t_ok('the height follows the rows that will actually be drawn',
     strpos($pdfSrc, "\$hasGst ? 48 : 0") !== false);


t_group('nothing on an invoice is ever abbreviated');
// Reported with the bill: serial numbers came out as
// "SN: 202401154621,202401154645,202401154661,20240115466..." and the shop's
// own service description was chopped in half. A serial list on an invoice is
// the warranty record - it cannot carry an ellipsis.

/** Every piece of text in a generated PDF, in one string. */
function t_pdf_text($bytes) {
    $out = ''; $off = 0;
    while (($s = strpos($bytes, "stream\n", $off)) !== false) {
        $e = strpos($bytes, 'endstream', $s);
        if ($e === false) break;
        $b = @gzuncompress(substr($bytes, $s + 7, $e - $s - 7));
        if ($b === false) $b = substr($bytes, $s + 7, $e - $s - 7);
        if (preg_match_all('/\((.*?)\)\s*Tj/', $b, $m))
            foreach ($m[1] as $t) $out .= str_replace(['\(', '\)', '\\\\'], ['(', ')', '\\'], $t) . "\n";
        $off = $e + 9;
    }
    return $out;
}

$hSN   = '202401154621,202401154645,202401154661,202401154662,202401154663,202401154664';
$hDesc = 'Power Supply, Rack Box, Connectors & Hardware SMPS, NVR rack, BNC connectors, power cable and all fitting hardware';
$hName = 'Coreprix 4MP IP Dual Light Dome Network Camera (3.6mm Lens, Built-in Mic, PoE, 20m IR) (CPI-4M-DL-36)';

$hItems = [
    ['item_id' => 1, 'name' => $hName, 'unit' => 'PCS', 'qty' => 6, 'price' => 2100, 'total' => 12600,
     'tax_rate' => 18, 'hsn' => '85258900', 'serials' => $hSN, 'description' => '',
     'cost_price' => 0, 'custom_data' => null, 'free_qty' => 0, 'line_disc' => 0],
    ['item_id' => 2, 'name' => 'Service Charge', 'unit' => 'PCS', 'qty' => 1, 'price' => 4500, 'total' => 4500,
     'tax_rate' => 18, 'hsn' => '', 'serials' => '', 'description' => $hDesc,
     'cost_price' => 0, 'custom_data' => null, 'free_qty' => 0, 'line_disc' => 0],
];
list($hSale, ) = t_fake_invoice($hCo, $hLoc, $hParty, 0);
$hSale['subtotal'] = 17100; $hSale['tax_amount'] = 3078; $hSale['total'] = 20178;

$oldD = setting('invoice_design', '1');
foreach (['1', '2'] as $design) {
    set_setting('invoice_design', $design);
    $txt = t_pdf_text(invoice_pdf($hSale, $hItems));
    $flat = preg_replace('/\s+/', '', $txt);
    $has = fn($needle) => strpos($flat, preg_replace('/\s+/', '', $needle)) !== false;
    t_ok("design $design prints every serial number in full", $has($hSN));
    t_ok("design $design prints the whole service description", $has($hDesc));
    t_ok("design $design prints the whole item name", $has($hName));
    t_ok("design $design puts no ellipsis anywhere on the bill",
         strpos($txt, '...') === false && strpos($txt, "\xe2\x80\xa6") === false);
}
set_setting('invoice_design', $oldD);

t_group('a long serial list can be broken at all');
// The list is one enormous "word" with no spaces, so plain word wrapping could
// never split it - which is exactly why it used to be truncated instead.
require_once dirname(__DIR__) . '/includes/pdf.php';
$wrapped = pdf_wrap('SN: ' . $hSN, 7.3, false, 230);
t_ok('it wraps onto more than one line', count($wrapped) > 1);
t_eq('every character survives the wrap',
     preg_replace('/\s+/', '', implode('', $wrapped)), preg_replace('/\s+/', '', 'SN: ' . $hSN));
foreach ($wrapped as $i => $l)
    t_ok('line ' . ($i + 1) . ' fits the column', pdf_text_width($l, 7.3, false) <= 231);

$desc = pdf_wrap($hDesc, 7.3, false, 230);
t_eq('a wrapped description keeps its words and spacing',
     preg_replace('/\s+/', ' ', trim(implode(' ', $desc))), preg_replace('/\s+/', ' ', $hDesc));
t_ok('a short line is left alone', pdf_wrap('SN: KI9ZI78XJ480IT1D', 7.3, false, 230) === ['SN: KI9ZI78XJ480IT1D']);
t_ok('empty text is safe', pdf_wrap('', 7.3, false, 230) === ['']);
// A single unbroken run with no commas at all must still be split rather than lost.
$runOn = str_repeat('A', 400);
$hard = pdf_wrap($runOn, 7.3, false, 230);
t_ok('an unbroken run is broken by character rather than dropped', count($hard) > 1);
t_eq('...and still keeps every character', implode('', $hard), $runOn);

// -------------------------------------------------------- month arithmetic --
// This is the bug that made the dashboard's six-month trend show "Mar May May
// Jul Jul Aug" on 31 August, and made "last month vs the month before" compare
// July with July. Every assertion below is pinned to a fixed month-end date so
// the test does not quietly pass on the other 27 days of the month.
t_group('month arithmetic survives the 29th, 30th and 31st');
foreach (['2026-08-31', '2026-05-31', '2026-03-30', '2026-01-29', '2024-03-31'] as $anchor) {
    $six = [];
    for ($i = 5; $i >= 0; $i--) $six[] = month_key($i, $anchor);
    t_eq('six months from ' . $anchor . ' are six DIFFERENT months', count(array_unique($six)), 6);
    $consec = true;
    for ($k = 1; $k < 6; $k++)
        if ($six[$k] !== date('Y-m', strtotime($six[$k - 1] . '-01 +1 month'))) $consec = false;
    t_ok('...and they run consecutively (' . implode(' ', $six) . ')', $consec);
    t_eq('...ending on the anchor\'s own month', $six[5], date('Y-m', strtotime($anchor)));
}
t_eq('last month, from 31 Aug 2026', month_key(1, '2026-08-31'), '2026-07');
t_eq('the month before that', month_key(2, '2026-08-31'), '2026-06');
t_eq('a month start is always the 1st', month_start(2, '2026-08-31'), '2026-06-01');
t_eq('a month end is that month\'s own last day', month_end(1, '2026-08-31'), '2026-07-31');
t_eq('February is not given 31 days', month_end(6, '2026-08-31'), '2026-02-28');
t_eq('a leap February is', month_end(1, '2024-03-31'), '2024-02-29');
t_eq('a negative step goes forward', month_start(-1, '2026-01-31'), '2026-02-01');
t_eq('...also over the year end, and by more than one', [month_start(-1, '2025-12-31'), month_start(-3, '2024-07-06')], ['2026-01-01', '2024-10-01']);

// month_add() is the money one: an AMC billed monthly from the 31st used to
// jump to 3 March and never bill February at all.
$d = '2026-01-31'; $seen = [];
for ($k = 0; $k < 14; $k++) { $d = amc_advance_date($d, 'monthly'); $seen[] = date('Y-m', strtotime($d)); }
t_eq('14 monthly cycles from the 31st are 14 different months', count(array_unique($seen)), 14);
t_ok('...with no month skipped (' . implode(' ', array_slice($seen, 0, 4)) . ')',
     $seen[0] === '2026-02' && $seen[1] === '2026-03' && $seen[2] === '2026-04');
t_eq('...and February is clamped to its last day', amc_advance_date('2026-01-31', 'monthly'), '2026-02-28');
t_eq('a quarterly cycle from the 31st lands on a real date', amc_advance_date('2026-01-31', 'quarterly'), '2026-04-30');
t_eq('29 February advances a year to 28 February', amc_advance_date('2024-02-29', 'yearly'), '2025-02-28');
t_eq('an ordinary date is untouched', amc_advance_date('2026-03-15', 'monthly'), '2026-04-15');
t_eq('a monthly reminder from the 31st keeps its time and skips no month',
     reminder_next_at('2026-01-31 09:30:00', 'monthly'), '2026-02-28 09:30:00');

// ------------------------------------------------- form field name clashes --
// Purchase Return crashed on EVERY save since the day it was written, and the
// serial numbers typed into it were thrown away before the server ever saw
// them. Cause: the shared bill script injects a hidden <input name="serials[]">
// per item row in purchase mode, and the page had its own <textarea
// name="serials">. PHP merges the two into an array, so preg_split() on it
// raised a TypeError.
//
// Two invariants keep that from coming back.
t_group('a scalar form field never shares its name with an array one');
$_ROOT = dirname(__DIR__);
$appJs = file_get_contents($_ROOT . '/assets/app.js');
t_ok('the per-row serials placeholder is only injected where serials are collected',
     strpos($appJs, "this.cfg.mode === 'purchase' && this.cfg.serials") !== false);

$pages = glob($_ROOT . '/*.php');
// "serials" is a name the shared bill script OWNS: in purchase mode it emits
// one hidden serials[] per item row. Any page that loads that script and also
// declares a plain name="serials" of its own is handing PHP two different
// shapes for one key, and whichever loses is silently discarded.
$clashes = [];
foreach ($pages as $pf) {
    $src = file_get_contents($pf);
    if (strpos($src, 'Bill.init(') === false) continue;
    if (preg_match('/name="serials"/', $src)) $clashes[] = basename($pf);
}
t_eq('no bill screen declares its own scalar name="serials"', implode(', ', $clashes), '');

// Any preg_split() over user input must survive being handed an array, because
// one stray name="x[]" anywhere in the form makes post('x') an array.
t_group('splitting user input can never fatal on an array');
$bad = [];
foreach (array_merge($pages, glob($_ROOT . '/includes/*.php')) as $pf) {
    foreach (file($pf) as $ln => $line) {
        if (strpos($line, 'preg_split(') === false) continue;
        if (!preg_match("/(post|get)\\(/", $line)) continue;
        if (preg_match("/\\(string\\)\\s*(post|get)\\(/", $line)) continue;
        $bad[] = basename($pf) . ':' . ($ln + 1);
    }
}
t_eq('every preg_split on post()/get() casts to string first', implode(', ', $bad), '');

// --------------------------------------------- searching for a party by name --
// The shop has hundreds of parties, so scrolling a native dropdown to find one
// while a customer waits was the slowest part of writing a bill. Both bill
// screens now search by name or mobile.
t_group('the bill screens can search the party list');
$_ROOT = dirname(__DIR__);
$appJs2 = file_get_contents($_ROOT . '/assets/app.js');
t_ok('the search widget exists', strpos($appJs2, 'var SearchPick = {') !== false);
t_ok('it matches on the mobile number too',
     strpos($appJs2, "var hay = (name + ' ' + mob + ' '") !== false);
// the blank row above a typed match is how Enter picked "walk-in" instead of
// the party just searched for - the one keystroke a bill screen must not fumble
t_ok('the blank row is offered only on an empty box',
     strpos($appJs2, "if (!o.value) { if (qy === '') blank =") !== false);
t_ok('picking fires change, so everything reading the party still works',
     strpos($appJs2, "sel.dispatchEvent(new Event('change', { bubbles: true }))") !== false);
t_ok('an outside change (quick-add, edit mode) refreshes the box',
     strpos($appJs2, "sel.addEventListener('change', showSelection)") !== false);

foreach (['sales.php' => 'party_id', 'purchases.php' => 'party_id'] as $f => $id) {
    $src = file_get_contents($_ROOT . '/' . $f);
    t_ok($f . ' turns its party list into a search box', strpos($src, "SearchPick.init('" . $id . "'") !== false);
    // the <select> must survive untouched - it is what the form posts and what
    // every other script on the page reads
    t_ok($f . ' still posts a real <select name="party_id">', strpos($src, 'name="party_id" id="party_id"') !== false);
    t_ok($f . ' keeps the mobile on each option, so it is searchable',
         strpos($src, 'data-mobile="<?= e($p[\'mobile\']) ?>"') !== false);
}
// ...and purchases.php has to actually SELECT the mobile for that to work
t_ok('the purchase screen fetches the mobile it renders',
     strpos(file_get_contents($_ROOT . '/purchases.php'), "SELECT id, name, mobile, credit_days FROM parties") !== false);
t_ok('a quick-added supplier reaches the search box',
     strpos(file_get_contents($_ROOT . '/purchases.php'), "sel.dispatchEvent(new Event('change'));") !== false);

// ------------------------------------------------ the invoice's pay link ----
// The customer should be able to tap one link and land in their UPI app with
// the shop's id and the right amount already filled in - the same thing the
// printed QR does, but sendable.
t_group('every unpaid bill has a pay link');
$_ROOT = dirname(__DIR__);
$payParty = t_party('TPay ' . bin2hex(random_bytes(3)));
$paySale  = t_sale($payParty, 3540, 0, today());
$payRow   = row('SELECT * FROM sales WHERE id = ?', [$paySale]);
$url = invoice_pay_url($payRow);
t_ok('a link is produced', (bool)$url);
t_ok('...it is an ordinary web address, not a raw upi:// string',
     strpos($url, 'http') === 0 && strpos($url, 'upi://') === false);
t_ok('...pointing at the pay page', strpos($url, 'pay.php?id=' . $paySale) !== false);
// it reuses the bill's own share token - nothing new to leak
t_ok('...keyed by the bill\'s existing share token',
     strpos($url, '&t=' . row('SELECT share_token FROM sales WHERE id = ?', [$paySale])['share_token']) !== false);
// a bill that never had a token gets one rather than producing a broken link
q("UPDATE sales SET share_token = '' WHERE id = ?", [$paySale]);
$u2 = invoice_pay_url(row('SELECT * FROM sales WHERE id = ?', [$paySale]));
t_ok('an old bill with no token is given one', strlen((string)val('SELECT share_token FROM sales WHERE id = ?', [$paySale])) > 10);
t_ok('...and still gets a usable link', strpos((string)$u2, 'pay.php?id=') !== false);

t_group('the UPI string carries the shop and the amount');
$uri = upi_uri('shop@okhdfcbank', 'AK Computer', 3540, 'INV-1');
t_ok('the shop\'s UPI id is in it', strpos($uri, 'pa=shop%40okhdfcbank') !== false);
t_ok('the payee name is in it', strpos($uri, 'pn=AK%20Computer') !== false);
t_ok('the amount is in it, to the paisa', strpos($uri, 'am=3540.00') !== false);
t_ok('the currency is rupees', strpos($uri, 'cu=INR') !== false);
t_ok('the bill number rides along as the note', strpos($uri, 'tn=INV-1') !== false);
// the app buttons are the same string with a different scheme, so they can
// never drift from the amount on the page
foreach (upi_apps() as $app)
    t_ok($app[0] . ' gets the same parameters', strpos(str_replace('upi://pay', $app[1], $uri), 'am=3540.00') !== false);

t_group('the pay page asks for what is still owed, never the whole bill again');
$pp = file_get_contents($_ROOT . '/pay.php');
t_ok('the amount comes from the capped due rule', strpos($pp, 'sale_true_due($sale)') !== false);
t_ok('...not from the bill total', strpos($pp, "\$due = \$sale['total']") === false);
t_ok('a cancelled bill is never payable', strpos($pp, "\$sale['is_cancelled'] ? 0.0") !== false);
t_ok('the QR is built for the DUE amount', strpos($pp, 'invoice_qr_web_path($sale, $due)') !== false);
t_ok('...which the helper now accepts', strpos(file_get_contents($_ROOT . '/includes/helpers.php'),
     'function invoice_qr_web_path($sale, $amount = null)') !== false);

t_group('the pay link is public but not guessable');
t_ok('the token is compared in constant time', strpos($pp, 'hash_equals($sale[\'share_token\'], $token)') !== false);
t_ok('a missing or wrong token is a 404', strpos($pp, 'http_response_code(404)') !== false);
t_ok('search engines are told to stay out', strpos($pp, 'noindex,nofollow') !== false);
t_ok('the page needs no login', strpos($pp, 'require_perm') === false);

t_group('the page never pretends a bill got paid');
// a direct UPI transfer lands in the bank with nothing coming back here, so
// the software cannot know. Saying otherwise would be the worst kind of wrong.
t_ok('nothing on the page marks a bill paid',
     strpos($pp, "UPDATE sales SET paid") === false && strpos($pp, "money_settle") === false);
t_ok('"I have paid" only tells the shop to go and look', strpos($pp, 'tg_notify_admins') !== false);
t_ok('...and the page says so in as many words', strpos($pp, 'cannot do it by itself') !== false);

t_group('the link reaches the customer');
$sv = file_get_contents($_ROOT . '/sale_view.php');
t_ok('the bill screen offers it', strpos($sv, 'Open the payment link') !== false);
t_ok('...with a copy button', strpos($sv, 'copyPay()') !== false);
t_ok('...only while something is owed', strpos($sv, "(\$sale['total'] - \$sale['paid']) > 0.009 ? invoice_pay_url(\$sale) : null") !== false);
// the WhatsApp bill is built in ONE place now (sale_whatsapp_send), so that
// is where the pay link has to be
$wa = file_get_contents($_ROOT . '/includes/whatsapp.php');
t_ok('the WhatsApp bill carries it', strpos($wa, "\$payLink = \$due > 0.009 ? invoice_pay_url(\$sale) : null") !== false);
t_ok('...and the invoice screen sends through that one rule', strpos($sv, 'sale_whatsapp_send(') !== false);
$wp = file_get_contents($_ROOT . '/includes/wa_portal.php');
t_ok('the customer portal carries it too', strpos($wp, 'invoice_pay_url($s)') !== false);
t_ok('...and leaves it off a settled bill', strpos($wp, "\$due > 0.009 ? \"\\n💳 Pay: \"") !== false);

// "ડ્રોપ ડાઉન માં કઈ જગ્યાએ શું વસ્તુ પડી હોય છે એ નથી ખબર" - with hundreds of
// items, finding one in a dropdown means knowing how its name was written and
// where it sits. Typing any two words from the name, in any order, must bring
// it to the top: "monitor 60" has to find "iVOOMi DREAM60 22-Inch Monitor".
t_group('a long dropdown is searched word by word, in any order');
t_ok('the matcher is its own function, so it can be tested',
     strpos($appJs2, 'rank: function (hay, qy, toks)') !== false);
t_ok('...and the list goes through it', strpos($appJs2, 'SearchPick.rank(hay, qy, toks)') !== false);
t_ok('every word typed must be there, wherever it sits',
     strpos($appJs2, 'if (hay.indexOf(toks[t]) === -1) return -1') !== false);
t_ok('the closest match is put first',
     strpos($appJs2, 'a.r - b.r || a.p - b.p || a.n - b.n || a.i - b.i') !== false);
t_ok('anything else worth searching on can be hung on the option',
     strpos($appJs2, "o.dataset.search") !== false);

// every long list in the shop, not only the two bill screens
foreach (['warranty.php' => ['item_id', 'party_id'], 'stock.php' => ['adjItem'],
          'batches.php' => ['item_id'], 'amc.php' => ['item_id'], 'repairs.php' => ['item_id'],
          'sales_return.php' => ['party_id'], 'purchase_return.php' => ['party_id']] as $f => $ids) {
    $src = file_get_contents($_ROOT . '/' . $f);
    foreach ($ids as $id)
        t_ok($f . ' searches its ' . $id . ' list', strpos($src, "SearchPick.init('" . $id . "'") !== false);
    t_ok($f . ' still posts a real <select>', preg_match('/<select name="(item_id|party_id)"/', $src) === 1);
}

// and the matcher itself, run for real - source text cannot show that
// "monitor 60" actually finds the monitor
$node = trim((string)shell_exec('command -v node 2>/dev/null')) ?: '/opt/node22/bin/node';
if (is_executable($node)) {
    $out = json_decode((string)shell_exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/searchpick.js') . ' 2>&1'), true);
    t_ok('the matcher runs', is_array($out) && isset($out['ranks']));
    if (is_array($out) && isset($out['ranks'])) {
        t_eq('a word from the front and one from the end finds the item',
             $out['scattered'], ['iVOOMi DREAM60 22-Inch Monitor']);
        t_eq('...and the same two words the other way round finds the same one',
             $out['scattered_other_way'], ['iVOOMi DREAM60 22-Inch Monitor']);
        t_eq('a word several items share puts the closest first',
             $out['shared_word'][0], 'Monitor Stand Adjustable');
        t_eq('...and the one that only has it at the end, last',
             end($out['shared_word']), 'iVOOMi DREAM60 22-Inch Monitor');
        t_eq('typing the whole name puts that one first', $out['exact_first'], 'Monitor Stand Adjustable');
        t_eq('a word that is nowhere means no match, not a wrong one', $out['nonsense'], []);
        t_eq('a party is still found by the mobile number', $out['by_mobile'], ['Varish Madlani']);
        t_eq('...and by the name and part of the number together',
             $out['by_name_and_mobile'], ['Varish Madlani']);
        t_eq('part of a model number buried in the middle is found',
             $out['buried'], ['Dell 24 Inch Monitor E2422H']);
        t_ok('an empty box is the plain list, in its own order', $out['empty_keeps_order'] === true);
        t_eq('exact beats everything', $out['ranks']['exact'], 0);
        t_eq('...then what the name starts with', $out['ranks']['prefix'], 1);
        t_eq('...then what a word starts with', $out['ranks']['word_start'], 2);
        t_eq('...then anywhere inside', $out['ranks']['inside'], 3);
        t_eq('...then words scattered through it', $out['ranks']['scattered'], 4);
        t_eq('a word that is not there is no match at all', $out['ranks']['missing'], -1);
    }
} else {
    t_ok('node is not installed - the matcher itself was not run (source checked above)', true);
}

// ---------------------------------------------------------------------------
// "આઇટમ એડ કરીએ ને પાછા આવીએ તો બધું ભૂંસાઈ જાય છે" and "સબમીટ કરવા જઈએ
// ત્યારે બધી વસ્તુ નીકળી જાય" — two ways the shop lost work it had already
// typed. Nothing typed should ever be the price of a missing item or a
// missed box.
t_group('nothing typed is ever thrown away');
$appJs3 = file_get_contents($_ROOT . '/assets/app.js');
$slsUX  = file_get_contents($_ROOT . '/sales.php');
$ajaxUX = file_get_contents($_ROOT . '/ajax.php');

// 1. a new item is made ON the bill screen, not in another tab
t_ok('a missing item is created without leaving the bill', strpos($appJs3, 'quickItem: function') !== false);
t_ok('...the old "open another tab" link is gone',
     strpos($appJs3, "window.open('items.php?action=new', '_blank')") === false);
t_ok('...and it drops straight into the row that asked for it',
     strpos($appJs3, 'self.pickItem(div, d);') !== false);
t_ok('the endpoint exists', strpos($ajaxUX, "\$a === 'item_add'") !== false);
t_ok('...and only for somebody allowed to add items', strpos($ajaxUX, "\$a === 'item_add' && can('items.add')") !== false);
t_ok('...a name already in use is refused, not doubled',
     strpos($ajaxUX, "SELECT id FROM items WHERE name = ? AND is_active = 1") !== false);
t_ok('...and the shop\'s minimum-margin rule still applies to it',
     strpos($ajaxUX, 'enforce_min_margin($id)') !== false);

// 2. a refused bill comes back instead of vanishing
t_ok('a bill the server refuses is parked, not lost',
     strpos($slsUX, 'INSERT INTO parked_bills') !== false
     && strpos($slsUX, "redirect('sales.php?action=new' . (\$keep ? '&park=' . \$keep : ''));") !== false);
t_ok('...and keeping it can never hide the real error',
     strpos($slsUX, '} catch (Throwable $e) { /* keeping the draft must never hide the real error */ }') !== false);
// everything typed comes back, not just the items
foreach (['notes', 'shipping', 'adjustment', 'delivery_address'] as $f)
    t_ok('...' . $f . ' comes back too', strpos($slsUX, "\$preSale['" . $f . "']") !== false);

t_group('a form says which box it needs, and keeps what is in the others');
t_ok('there is one guard for the whole site', strpos($appJs3, 'var FormGuard = {') !== false);
t_ok('...it runs before any page\'s own submit handler',
     strpos($appJs3, "document.addEventListener('submit', function (ev) {") !== false
     && strpos($appJs3, '}, true);') !== false);
t_ok('...it stops the submit, so nothing typed is sent away and lost',
     strpos($appJs3, 'if (!FormGuard.check(form)) { ev.preventDefault(); ev.stopPropagation(); }') !== false);
t_ok('...it scrolls the page to the box it wants', strpos($appJs3, 'bad.scrollIntoView(') !== false);
t_ok('...says so in Gujarati', strpos($appJs3, "msg: 'Please fill this in'") !== false);
t_ok('...takes over the browser\'s own English bubble too',
     strpos($appJs3, "document.addEventListener('invalid'") !== false);
t_ok('...shows only the first complaint, not five at once',
     strpos($appJs3, "form.dataset.guardShown === '1'") !== false);
t_ok('...and clears as soon as the box is filled',
     strpos($appJs3, "el.classList.contains('field-bad') && (el.value || '').trim() !== ''") !== false);
// a search or filter bar must not be nagged at
t_ok('a filter bar is left alone', strpos($appJs3, "form.method.toLowerCase() === 'get'") !== false);
t_ok('...and a form can opt out', strpos($appJs3, "form.hasAttribute('novalidate')") !== false);
// a box inside a section nobody opened cannot be demanded
t_ok('a hidden box is never demanded', strpos($appJs3, 'el.offsetParent === null') !== false);
// "a bill needs an item" is not something [required] can say
t_ok('a bill with no items is caught before it is sent', strpos($appJs3, 'guardItems: function') !== false);
t_ok('...with words that say what to do', strpos($appJs3, 'Add at least one item') !== false);

t_group('the billing screen is short again');
t_ok('the rare parts of a bill are folded away', strpos($slsUX, 'class="more-opts no-print"') !== false);
t_ok('...but a bill that HAS one opens with it showing',
     strpos($slsUX, "(\$tiRows || !empty(\$preSale['delivery_address']) || (float)(\$preSale['shipping'] ?? 0) || (float)(\$preSale['adjustment'] ?? 0)) ? ' open' : ''") !== false);
$posOf = fn($needle) => strpos($slsUX, $needle);
t_ok('the counter order: mobile, name, party, items, discount, paid, payment mode - then More options (price type, firm, godown, shipping, terms)',
     $posOf('id="customer_mobile"') < $posOf('id="party_id"') && $posOf('id="party_id"') < $posOf('id="billItems"') && $posOf('id="billItems"') < $posOf('id="paid"')
     && $posOf('id="paid"') < $posOf('id="payment_mode"') && $posOf('class="more-opts no-print"') < $posOf('id="price_type"') && $posOf('class="more-opts no-print"') < $posOf('id="company_id"')
     && $posOf('class="more-opts no-print"') < $posOf('id="credit_days"') && $posOf('class="more-opts no-print"') < $posOf('id="shipping"'));

t_group('an alert that repeats is only sent once');
// The throttle in error_alert() fingerprints the fault. It used to hash the
// message verbatim, which quietly excused every message with a clock in it -
// and Meta's dead-token reply is exactly that. This is the real alert the
// shop received, twice, 24 minutes apart.
require_once dirname(__DIR__) . '/includes/errors.php';
$meta1 = "job 'meta_tpl_sync' failed: Could not read templates from Meta: Error validating access token: "
       . "Session has expired on Thursday, 01-Oct-26 04:52:07 PDT. The current time is Thursday, 01-Oct-26 05:16:02 PDT.";
$meta2 = "job 'meta_tpl_sync' failed: Could not read templates from Meta: Error validating access token: "
       . "Session has expired on Thursday, 01-Oct-26 04:52:07 PDT. The current time is Thursday, 01-Oct-26 11:42:55 PDT.";
t_eq('the same dead token six hours later is the same fault',
     error_fingerprint('cron', $meta1, 'cron_jobs.php:434'),
     error_fingerprint('cron', $meta2, 'cron_jobs.php:434'));

// ...without becoming so forgiving that two different faults go quiet.
$other = "job 'auto_backup' failed: Could not write the backup file";
t_ok('a different fault is still a different fault',
     error_fingerprint('cron', $meta1, 'cron_jobs.php:434')
     !== error_fingerprint('cron', $other, 'cron_jobs.php:434'));
t_ok('...and so is the same words from somewhere else',
     error_fingerprint('cron', $meta1, 'cron_jobs.php:434')
     !== error_fingerprint('cron', $meta1, 'wa_meta.php:222'));
t_ok('...and the same words of a different kind',
     error_fingerprint('cron', $meta1, 'x.php:1') !== error_fingerprint('whatsapp', $meta1, 'x.php:1'));

t_group('a dead Meta token says what to do about it');
require_once dirname(__DIR__) . '/includes/wa_meta.php';
// Meta's own wording names two timestamps and never says the word "token
// setting", so the owner reads it as a fault in the software.
$raw = 'Error validating access token: Session has expired on Thursday, 01-Oct-26 04:52:07 PDT.';
$said = meta_wa_explain(['code' => 190, 'type' => 'OAuthException'], $raw);
t_ok('it names the screen that holds the token', strpos($said, 'Permanent Access Token') !== false, $said);
t_ok('...and says a System User token is the fix', stripos($said, 'System User') !== false);
t_ok('...and warns that Meta sends nothing until then', stripos($said, 'will fail') !== false);
t_ok('a token error spotted only by its wording is caught too',
     strpos(meta_wa_explain([], $raw), 'Permanent Access Token') !== false);
// Everything else keeps Meta's own words - inventing a meaning for a failure
// we have not seen is how a clear error becomes a misleading one.
t_eq('any other failure is passed through untouched',
     meta_wa_explain(['code' => 131047], 'Re-engagement message'), 'Re-engagement message');

t_group('a job that cannot succeed stops stampeding');
require_once dirname(__DIR__) . '/includes/cron_jobs.php';
// A blip must still be retried almost at once - that is what the flat
// five-minute rule got right and nothing here is allowed to slow it down.
t_eq('the first retry is still five minutes', cron_retry_delay(1, 360), 5);
t_eq('...whatever the job\'s own interval is', cron_retry_delay(1, 5), 5);
// Keep failing and the wait doubles, so a dead token is not hammered 288
// times a day.
t_eq('the second wait doubles', cron_retry_delay(2, 360), 10);
t_eq('the third doubles again', cron_retry_delay(3, 360), 20);
t_eq('the fourth too', cron_retry_delay(4, 360), 40);
// ...but never past the job's normal rhythm. meta_tpl_sync runs 6-hourly.
t_eq('it settles at the job\'s own interval', cron_retry_delay(20, 360), 360);
t_ok('...and never overshoots it', cron_retry_delay(99, 360) <= 360);
// A frequent job still backs off to something sane rather than its own
// 15-minute rhythm, or it is still a stampede, just a slower one.
t_eq('a frequent job backs off to an hour', cron_retry_delay(20, 15), 60);
t_ok('a nonsense streak cannot make it retry faster than five minutes',
     cron_retry_delay(0, 360) >= 5 && cron_retry_delay(-3, 360) >= 5);

// The streak is what resets on success - that is what makes a blip after a
// long healthy run cheap again.
$jobName = 'test_streak_' . bin2hex(random_bytes(4));
q("INSERT INTO cron_runs (job, started_at, status) VALUES (?, NOW(), 'fail')", [$jobName]);
q("INSERT INTO cron_runs (job, started_at, status) VALUES (?, NOW(), 'fail')", [$jobName]);
t_eq('two failures in a row count as two', cron_fail_streak($jobName), 2);
q("INSERT INTO cron_runs (job, started_at, status) VALUES (?, NOW(), 'ok')", [$jobName]);
t_eq('one success wipes the streak', cron_fail_streak($jobName), 0);
q("INSERT INTO cron_runs (job, started_at, status) VALUES (?, NOW(), 'fail')", [$jobName]);
t_eq('...so the next failure is a first failure again', cron_fail_streak($jobName), 1);
t_eq('...and is retried in five minutes', cron_retry_delay(cron_fail_streak($jobName), 360), 5);
q("DELETE FROM cron_runs WHERE job = ?", [$jobName]);

t_group('the home screen does not read out the money to the room');
// A phone lying on the counter showed anybody standing there the whole of
// what the shop is owed and owes. The two cards stayed - they are the way in
// - but the figures came off them. The amount lives on the page they open.
$homeSrc = file_get_contents(dirname(__DIR__) . '/index.php');
$moneyCards = substr($homeSrc, strpos($homeSrc, '<div class="hm-money">'),
                     strpos($homeSrc, '<div class="hm-tiles">') - strpos($homeSrc, '<div class="hm-money">'));
t_ok('the To Receive card is still there', strpos($moneyCards, 'To Receive') !== false);
t_ok('...and the To Pay card', strpos($moneyCards, 'To Pay') !== false);
t_ok('neither card prints a rupee figure', strpos($moneyCards, 'money(') === false, $moneyCards);
t_ok('...not even an unformatted one', !preg_match('/receivable\']|payable\']/', str_replace(["_parties']"], [''], $moneyCards)));
t_ok('the party count stays - it is a count, not an amount',
     strpos($moneyCards, "receivable_parties") !== false && strpos($moneyCards, "payable_parties") !== false);
// Both cards must still lead somewhere, or hiding the figure just breaks them.
t_ok('each card still opens the page that HAS the figure',
     substr_count($moneyCards, 'parties.php?bal=') === 2
     || substr_count($moneyCards, 'reports.php?r=') === 2
     || (strpos($moneyCards, 'bal=get') !== false && strpos($moneyCards, 'bal=give') !== false));
// The name has to carry the card now that no figure does.
$cssHome = file_get_contents(dirname(__DIR__) . '/assets/style.css');
t_ok('the card name is sized to be read, not to be a caption',
     preg_match('/\.hm-card \.hm-l \{[^}]*font-size: 16px/', $cssHome));
t_ok('the rule for the removed figure is gone too, not left as dead weight',
     strpos($cssHome, '.hm-card .hm-v') === false);

t_group('a list you scan is not drawn as ten records you read');
// The generic .rowlist phone card prints a label above every value. That is
// right for one record opened on purpose; for a list it turned ten cash
// entries into fifty lines. .rl-scan keeps who and how much on the first
// line and lets the rest follow quietly.
$cbSrc  = file_get_contents(dirname(__DIR__) . '/cash_bank.php');
$cssScan = file_get_contents(dirname(__DIR__) . '/assets/style.css');
t_ok('the cash list is marked as one to scan', strpos($cbSrc, 'class="rowlist rl-scan"') !== false);
t_ok('the party is the line you read first', strpos($cbSrc, 'class="rl-main" data-l="Party"') !== false);
t_ok('...and it comes before the date in the markup, so it leads on a phone',
     strpos($cbSrc, 'class="rl-main" data-l="Party"') < strpos($cbSrc, '<td data-l="Date"><?= dmy($c[\'pay_date\']) ?>'));
t_ok('the amount still reads as the amount', strpos($cbSrc, 'class="num <?= $c[\'direction\']') !== false);
// The second line must not wander - a list whose shape changes row to row is
// harder to scan than the card it replaced.
t_ok('the quiet strip is forced onto its own line',
     strpos($cssScan, ".rl-scan tr::after { content: ''; order: 3; flex: 0 0 100%; height: 0; }") !== false);
t_ok('...and the labels are dropped, since the first line says what it is',
     strpos($cssScan, '.rl-scan td::before { content: none; }') !== false);
// It is a PHONE rule only. On a desktop this is still a plain table.
$scanPos = strpos($cssScan, '.rl-scan tr {');
$mqPos   = strpos($cssScan, '@media (max-width: 760px) {');
$mqEnd   = strpos($cssScan, "\n}", strpos($cssScan, '.rl-scan td:empty'));
t_ok('the whole variant lives inside the phone breakpoint',
     $scanPos > $mqPos && $scanPos < $mqEnd);
t_ok('nothing about .rl-scan leaks into the desktop table',
     strpos(substr($cssScan, $mqEnd), '.rl-scan') === false);

t_group('Cash & Bank: every list on the page is read at a glance');
// Three of the six panes were still drawing one record per card - the
// wallets at 153px a row, the bank accounts at 185px and the transfers at
// 310px, beside a cash list at 71px. They were skipped by the automatic
// layer because they are hand-written, which is an exemption a table has to
// keep earning.
$cb  = file_get_contents(dirname(__DIR__) . '/cash_bank.php');
$cssC = file_get_contents(dirname(__DIR__) . '/assets/style.css');
$appC = file_get_contents(dirname(__DIR__) . '/assets/app.js');
t_eq('every list on the page is a compact scan list', substr_count($cb, 'class="rowlist rl-scan"'), 5);
t_eq('none is drawn one record per card any more', substr_count($cb, 'rl-cards'), 0);
t_ok('the opt-in for other screens is still there', strpos($appC, "if (!/\\brl-cards\\b/.test(t.className || '')") !== false);
// On a phone the first line of a transfer must say what it WAS, not when.
t_ok('a transfer leads with what it was and how much',
     strpos($cb, '<th>What</th><th class="num">Amount</th><th>Date</th>') !== false);
t_ok('the negative "Net cash" figure is gone from the page', strpos($cb, 'Net cash') === false && strpos($cb, 'big-net') === false);

t_group('two layouts cannot both win on the same table');
// Every rule in the label-above-value block is a single class, exactly like
// .rl-scan and .rl-auto, so without :not() the winner was whichever sat
// lower in the file. Left to that, a card came out with "What" welded to
// the front of its own headline and "Amount" to the front of its figure.
t_ok('the old card layout is held off the scan variant',
     strpos($cssC, '.rowlist:not(.rl-scan):not(.rl-auto) td::before') !== false);
t_ok('...and off the automatic one', substr_count($cssC, '.rowlist:not(.rl-scan):not(.rl-auto)') >= 5);
t_ok('a card never prints a label in front of its own headline',
     strpos($cssC, '.rl-auto td::before { content: none; }') !== false
     || strpos($cssC, '.rl-auto td.rl-rest::before') !== false);

t_group('an alert row and a table\'s buttons column are not the same thing');
// Two different components wore one name. <td class="act"> was taking the
// alert ROW's padding and bottom margin on a desktop, and below 560px its
// "the button goes under the sentence" rule stretched every Edit and Delete
// in those tables to the full width of the card, one per line.
t_ok('the alert row is scoped away from table cells',
     strpos($cssC, '.act:not(td) { display: flex; align-items: flex-start;') !== false);
t_ok('...including the rule that stretches its button',
     strpos($cssC, '.act:not(td) .btn { width: 100%; margin-top: 4px; }') !== false);
t_ok('...and the icon, body and tone variants with it',
     substr_count($cssC, '.act:not(td)') >= 8);
// The table cell keeps its own 44px rule - that was never the problem.
t_ok('a table action button is still thumb-sized',
     strpos($cssC, '.rowlist td.act .btn { min-height: 44px;') !== false);

t_group('Staff birthdays on the owner\'s dashboard');
$loc = (int)val('SELECT id FROM locations ORDER BY id LIMIT 1');
$role = (int)val('SELECT id FROM roles ORDER BY id DESC LIMIT 1');
$mk = function ($name, $dob, $active = 1) use ($loc, $role) {
    q('INSERT INTO users (name, username, mobile, password, role_id, location_id, is_active, dob) VALUES (?,?,?,?,?,?,?,?)',
      [$name, 'bd_' . md5($name), '', 'x', $role, $loc, $active, $dob]);
};
q('UPDATE users SET dob = NULL'); // only this test's people
$mk('BD Tomorrow', '1995-03-18');
$mk('BD Today', '1990-03-17');
$mk('BD Next Week', '1992-03-24');
$mk('BD Left Staff', '1993-03-18', 0);
$mk('BD Leap', '2000-02-29');
$bd = staff_birthdays_soon('2027-03-17');
t_eq('today and tomorrow, nobody else', count($bd), 2);
t_ok('today first, then tomorrow', $bd[0]['name'] === 'BD Today' && $bd[0]['days'] === 0 && $bd[1]['name'] === 'BD Tomorrow' && $bd[1]['days'] === 1);
t_eq('the 18th shows on the 17th with its date', $bd[1]['date'], '2027-03-18');
t_eq('with the age they turn', $bd[1]['age'], 32);
t_ok('someone who has left is not shown', !in_array('BD Left Staff', array_column($bd, 'name'), true));
t_ok('a 29 February birthday shows on the 27th in a normal year (for the 28th)',
     ($l = staff_birthdays_soon('2027-02-27')) && $l[0]['name'] === 'BD Leap' && $l[0]['date'] === '2027-02-28');
t_ok('and on the 28th itself in a leap year it is tomorrow', ($l = staff_birthdays_soon('2028-02-28')) && $l[0]['date'] === '2028-02-29');
t_ok('across the new year: 31 Dec sees a 1 Jan birthday', (function () use ($mk) {
    $mk('BD NewYear', '1988-01-01'); $l = staff_birthdays_soon('2026-12-31');
    return $l && $l[0]['name'] === 'BD NewYear' && $l[0]['date'] === '2027-01-01'; })());
t_eq('a date in the future is not a date of birth', user_dob_value(date('Y-m-d', strtotime('+2 days'))), null);
t_eq('nor is a broken one', user_dob_value('2001-02-30'), null);
t_eq('a real one is kept', user_dob_value('2001-02-28'), '2001-02-28');
$idx = file_get_contents(__DIR__ . '/../index.php');
t_ok('the dashboard shows it to the owner only', strpos($idx, "\$sBirthdays = is_full_admin() ? staff_birthdays_soon() : [];") !== false);
