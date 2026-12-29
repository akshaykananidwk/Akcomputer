<?php
// SEO layer for the public storefront.
//
// Every product gets THREE indexable pages, each targeting a different
// search intent, plus category / brand / service landing pages:
//   /p/{id}/{slug}       product.php  - buy page ("hikvision 2mp dome camera")
//   /price/{id}/{slug}   price.php    - price page ("... price", "... price in dwarka")
//   /c/{slug}            category.php - category landing ("cctv camera dwarka")
//   /b/{slug}            brand.php    - brand landing ("hikvision dealer dwarka")
//   /s/{slug}            services.php - service landing ("cctv installation dwarka")
// The pretty URLs are rewritten in .htaccess; the plain ?id= URLs keep
// working and canonical-tag to the pretty one, so nothing ever breaks.

function seo_slug($s) {
    $s = strtolower(trim((string)$s));
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return trim(preg_replace('/-+/', '-', $s), '-');
}

function seo_product_url($it) {
    return base_url('p/' . (int)$it['id'] . '/' . (seo_slug($it['name'] . ' ' . ($it['brand'] ?? '') . ' ' . ($it['model'] ?? '')) ?: 'product'));
}

function seo_price_url($it) {
    return base_url('price/' . (int)$it['id'] . '/' . (seo_slug($it['name']) ?: 'product') . '-price');
}

function seo_cat_url($name)   { $s = seo_slug($name);  return $s ? base_url('c/' . $s) : base_url('catalog.php'); }
function seo_brand_url($name) { $s = seo_slug($name);  return $s ? base_url('b/' . $s) : base_url('catalog.php'); }
function seo_service_url($slug) { return base_url('s/' . $slug); }
/** The store's home: the site root for visitors (staff see their dashboard there, so they keep catalog.php). */
function store_home_url() { return current_user() ? base_url('catalog.php') : base_url('') . '/'; }

/** Default company (address/phone) for LocalBusiness markup + footer. */
function seo_company() {
    static $co = false;
    if ($co === false) { try { $co = row('SELECT * FROM companies WHERE is_active = 1 ORDER BY id LIMIT 1'); } catch (Exception $e) { $co = null; } }
    $r = $co ?: ['name' => setting('app_name', 'AK Computer'), 'address' => shop_place(), 'phone' => '', 'email' => ''];
    if (trim((string)($r['gstin'] ?? '')) === '' && ($g = trim((string)setting('store_gstin', ''))) !== '') $r['gstin'] = $g;   // Settings -> Shop facts
    return $r;
}

/** Website categories (only ones that actually have live products). */
/** The words of a category address that carry meaning ("printer-accessories" -> printer). */
function seo_cat_words($slug) {
    $syn = ['charger' => 'adaptor', 'adapter' => 'adaptor', 'refill' => 'bottle', 'drive' => 'disk', 'memory' => 'ram', 'card' => 'sd', 'cam' => 'camera', 'cartridge' => 'toner', 'onu' => 'fiber'];
    $out = [];
    foreach (explode('-', seo_slug($slug)) as $w) {
        if (strlen($w) > 3) $w = preg_replace('/s$/', '', $w);
        if ($w === '' || in_array($w, ['and', 'the', 'for', 'with', 'other', 'accessorie', 'accessory'], true)) continue;
        $out[$syn[$w] ?? $w] = 1;
    }
    return array_keys($out);
}

/** A category address that no longer exists (renamed or merged): the live category that
 *  shares the most words with it, or the main category when several of its own tie.
 *  Returns the URL to send the visitor (and Google) to, or '' when nothing is close.
 *  $cats: [['name' =>, 'parent' =>, 'n' =>], ...] */
function seo_cat_closest($slug, array $cats) {
    $want = seo_cat_words($slug); if (!$want) return '';
    $best = 0; $hits = [];
    foreach ($cats as $c) {
        $score = count(array_intersect($want, seo_cat_words($c['name'])));
        if ($score > $best) { $best = $score; $hits = [$c]; } elseif ($score && $score === $best) $hits[] = $c;
    }
    if (!$hits) return '';
    $parents = array_unique(array_map(fn($h) => (string)$h['parent'], $hits));
    if (count($hits) > 1 && count($parents) === 1 && $parents[0] !== '' && seo_slug($parents[0]) !== '') return seo_cat_url($parents[0]);
    usort($hits, fn($a, $b) => $b['n'] <=> $a['n']);
    return seo_cat_url($hits[0]['name']);
}

function seo_cats() {
    static $c = null;
    if ($c === null) $c = all('SELECT c.name, COUNT(*) n, MIN(i.selling_price) pmin, MAX(i.selling_price) pmax
                               FROM items i JOIN categories c ON c.id = i.category_id
                               WHERE i.is_active = 1 AND i.show_on_website = 1
                               GROUP BY c.id, c.name ORDER BY c.name');
    return $c;
}

/** Website brands (free-text items.brand, deduped). */
function seo_brands() {
    static $b = null;
    if ($b === null) $b = all("SELECT brand name, COUNT(*) n FROM items
                               WHERE is_active = 1 AND show_on_website = 1 AND brand <> ''
                               GROUP BY brand ORDER BY n DESC, brand");
    return $b;
}

function seo_jsonld($data) {
    return '<script type="application/ld+json">' .
           json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '</script>' . "\n";
}

/** BreadcrumbList markup: pass [['Store', url], ['CCTV', url], ['Product']] */
function seo_breadcrumbs($crumbs) {
    $items = [];
    foreach ($crumbs as $i => $c) {
        $li = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $c[0]];
        if (!empty($c[1])) $li['item'] = $c[1];
        $items[] = $li;
    }
    return seo_jsonld(['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $items]);
}

/** The nearby towns the shop really serves, as the owner typed them (Settings → store). */
function seo_areas() {
    $city = mb_strtolower(trim((string)shop_city()));
    $out = [];
    foreach (preg_split('/[,\n]+/', (string)setting('store_areas', '')) as $a) {
        $a = trim(preg_replace('/\s+/', ' ', strip_tags($a)));
        if ($a !== '' && mb_strlen($a) <= 40 && mb_strtolower($a) !== $city && !isset($out[mb_strtolower($a)])) $out[mb_strtolower($a)] = $a;   // the first spelling stays
    }
    return array_slice(array_values($out), 0, 20);
}
/** schema.org areaServed: the shop's own town, then the towns it serves. */
function seo_area_served() {
    return array_map(fn($n) => ['@type' => 'City', 'name' => $n], array_values(array_filter(array_merge([shop_city()], seo_areas()))));
}

/** The one id the shop has in every piece of structured data (seller, provider, author, publisher point at it). */
function seo_store_id() { return base_url('') . '/#store'; }
function seo_site_id()  { return base_url('') . '/#website'; }
/** The official profile pages the owner listed in Settings (only real, working ones). */
function seo_same_as() { return array_values(array_filter(array_map('trim', preg_split('/\s+/', (string)setting('store_same_as', ''))), fn($u) => preg_match('#^https://#', $u))); }
/** Street part of the address, without the town / state / PIN that have their own fields. */
function seo_street_address() {
    $a = trim((string)(seo_company()['address'] ?? ''));
    $a = preg_replace('/[,\s]*(?<!\d)[1-9]\d{5}(?!\d)\s*$/', '', $a);
    foreach ([setting('shop_state', tenant_active() ? '' : 'Gujarat'), shop_city()] as $w) if ($w !== '') $a = preg_replace('/[,\s]*' . preg_quote($w, '/') . '\s*$/i', '', $a);
    return trim($a, " ,");
}
/** A link that opens the shop in Google Maps: the owner's own link, else the map point, else the address. */
function seo_map_link() {
    $u = trim((string)setting('store_map_url', ''));
    if ($u !== '' && !preg_match('#^https://(share\.google|g\.co|g\.page)/#i', $u)) return $u;   // a real Maps place link
    // a share.google short link opens a Google Search panel, not the map: open the shop's pin in Maps instead
    if ($u !== '' && ($co = seo_company()) && trim((string)$co['address']) !== '') return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode(trim(setting('app_name', 'AK Computer') . ', ' . preg_replace('/\s+/', ' ', $co['address'])));
    if (($g = trim((string)setting('store_geo', ''))) !== '') return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($g);
    $co = seo_company(); $q = trim(setting('app_name', 'AK Computer') . ', ' . ($co['address'] ?: shop_place()));
    return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($q);
}
/** The shop as one schema.org node (ComputerStore). */
function seo_store_node() {
    $co = seo_company();
    $app = setting('app_name', 'AK Computer');
    $wa = wa_normalize_number(setting('wa_shop_number'));
    $tel = phone_e164($co['phone'] ?: ($wa ?: ''));
    $node = ['@type' => tenant_active() ? 'Store' : ['ComputerStore', 'ElectronicsStore'], '@id' => seo_store_id(),
        'name' => $app, 'url' => base_url('') . '/',
        'image' => base_url('assets/og-image.png'), 'logo' => base_url('assets/store-icon-512.png')];
    if ($tel !== '') $node['telephone'] = $tel;
    if (($em = $co['email'] ?: setting('company_email', '')) !== '') $node['email'] = $em;
    $node['address'] = array_filter(['@type' => 'PostalAddress', 'streetAddress' => seo_street_address(), 'addressLocality' => shop_city(),
        'addressRegion' => setting('shop_state', tenant_active() ? '' : 'Gujarat'), 'postalCode' => store_pincode(), 'addressCountry' => 'IN'], fn($v) => $v !== '');
    if (($g = trim((string)setting('store_geo', ''))) !== '' && strpos($g, ',') !== false) { [$la, $lo] = explode(',', $g); $node['geo'] = ['@type' => 'GeoCoordinates', 'latitude' => (float)$la, 'longitude' => (float)$lo]; }
    $node['hasMap'] = seo_map_link();
    $spec = [];
    $full = ['Mo' => 'Monday', 'Tu' => 'Tuesday', 'We' => 'Wednesday', 'Th' => 'Thursday', 'Fr' => 'Friday', 'Sa' => 'Saturday', 'Su' => 'Sunday'];
    foreach (store_hours_rules() as [$d, $o, $c]) $spec[] = ['@type' => 'OpeningHoursSpecification', 'dayOfWeek' => array_map(fn($x) => 'https://schema.org/' . $full[$x], $d), 'opens' => $o, 'closes' => $c];
    if ($spec) $node['openingHoursSpecification'] = $spec;
    if ($co['gstin'] ?? '') $node['taxID'] = $co['gstin'];
    if (($fy = (int)setting('store_founded', '')) > 0) $node['foundingDate'] = (string)$fy;
    if (($ow = trim((string)setting('store_owner', ''))) !== '') $node['founder'] = ['@type' => 'Person', 'name' => $ow];
    if ($sa = seo_same_as()) $node['sameAs'] = $sa;
    $node['priceRange'] = '₹₹';
    // the shop's general return rule (Shipping & Returns), for Google: per-product markup still says when an item is not returnable
    if (function_exists('store_return_days') && ($rd = store_return_days()) > 0)
        $node['hasMerchantReturnPolicy'] = ['@type' => 'MerchantReturnPolicy', 'applicableCountry' => 'IN', 'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
            'merchantReturnDays' => $rd, 'returnMethod' => 'https://schema.org/ReturnInStore', 'returnFees' => 'https://schema.org/FreeReturn', 'merchantReturnLink' => base_url('shipping_policy.php')];
    if (seo_areas()) $node['areaServed'] = seo_area_served();
    return $node;
}
/** Store + WebSite in one @graph - the same block on every public page. */
function seo_localbusiness_jsonld() {
    return seo_jsonld(['@context' => 'https://schema.org', '@graph' => [
        seo_store_node(),
        ['@type' => 'WebSite', '@id' => seo_site_id(), 'name' => setting('app_name', 'AK Computer'), 'url' => base_url('') . '/', 'inLanguage' => 'en-IN', 'publisher' => ['@id' => seo_store_id()]],
    ]]);
}
/** A short reference to the shop for seller / provider / author / publisher. */
function seo_store_ref() { return ['@type' => 'Organization', '@id' => seo_store_id(), 'name' => setting('app_name', 'AK Computer')]; }

/** Visible "Visit / call / directions / hours" block (home page, About, services). */
function seo_visit_block() {
    $co = seo_company(); $wa = wa_normalize_number(setting('wa_shop_number'));
    $ph = trim((string)$co['phone']) ?: ($wa ? '+' . $wa : '');
    ob_start(); ?>
<div class="panel visit" style="display:grid;gap:6px;font-size:14px;line-height:1.5">
  <h2 style="font-size:17px;margin:0">Visit <?= e(setting('app_name', 'AK Computer')) ?>, <?= e(shop_place()) ?></h2>
  <?php if (trim((string)$co['address']) !== ''): ?><p style="margin:0">📍 <?= e($co['address']) ?></p><?php endif; ?>
  <?php if (store_hours_text() !== ''): ?><p style="margin:0">🕘 Open <?= e(store_hours_text()) ?></p><?php endif; ?>
  <p style="margin:4px 0 0;display:flex;gap:8px;flex-wrap:wrap">
    <?php if ($ph !== ''): ?><a class="btn" href="tel:<?= e(phone_e164($ph)) ?>">📞 Call <?= e($ph) ?></a><?php endif; ?>
    <a class="btn ghost" href="<?= e(seo_map_link()) ?>" target="_blank" rel="noopener">🧭 Directions</a>
    <?php if (($rv = trim((string)setting('store_review_url', ''))) !== ''): ?><a class="btn ghost" href="<?= e($rv) ?>" target="_blank" rel="noopener">⭐ Review us on Google</a><?php endif; ?>
    <?php if (basename($_SERVER["SCRIPT_NAME"] ?? "") !== "about.php"): ?><a class="btn ghost" href="<?= e(base_url("about.php")) ?>">About us</a><?php endif; ?>
  </p>
</div>
<?php return ob_get_clean();
}

function seo_faq_jsonld($qas) {
    $main = [];
    foreach ($qas as $q => $a) {
        $main[] = ['@type' => 'Question', 'name' => $q,
                   'acceptedAnswer' => ['@type' => 'Answer', 'text' => $a]];
    }
    return seo_jsonld(['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $main]);
}

/** Head part for the smaller public pages (services, price, privacy, terms):
 *  the same store theme as every other public page (assets/store.css). */
function seo_public_css() {
    return '<meta name="theme-color" content="#e11d2e"><link rel="manifest" href="' . e(base_url('store_manifest.php')) . '">'
         . '<link rel="stylesheet" href="' . e(base_url('assets/store.css')) . '?v=' . asset_v('store.css') . '">'
         . '<script>try{var t=localStorage.getItem("akcTheme");if(t)document.documentElement.setAttribute("data-theme",t)}catch(e){}</script>';
}

/** The store header (icons, back arrow, search, cart) + category bar. */
function seo_public_header($title = '') {
    require_once __DIR__ . '/store_ui.php';
    ob_start();
    echo store_sprite();
    store_header('back', $title !== '' ? $title : setting('app_name', 'AK Computer'));
    store_nav(store_groups(store_items()));
    return ob_get_clean();
}

/** Crawlable footer (every category / brand / service) plus the store's cart,
 *  bottom navigation and scripts, for the smaller public pages. */
function seo_footer() {
    require_once __DIR__ . '/store_ui.php';
    ob_start();
    store_footer();
    store_tail('home');
    return ob_get_clean();
}

/** Local-service landing pages: real content, one page per service keyword. */
function seo_services() {
    $app = setting('app_name', 'AK Computer');
    $list = [
        'cctv-installation' => [
            'name' => 'CCTV Camera Installation', 'emoji' => '📹',
            'title' => 'CCTV Camera Installation in ' . shop_place() . ' | ' . $app,
            'desc' => 'HD and IP CCTV installation in ' . shop_place() . ' and nearby: wiring, DVR/NVR setup and phone live view. Free site visit – WhatsApp us.',
            'paras' => [
                'CCTV camera setup for a home, shop, office, school or factory — we do it all, from the survey and wiring to installation and setting up live view on your phone. Both HD and IP cameras, branded DVR/NVR, and only genuine products.',
                'Free site visit in ' . shop_city() . ' and nearby. Service and warranty support after installation are our responsibility too. We repair and upgrade older systems as well.',
            ],
            'points' => ['HD / IP cameras — 2MP to 8MP', 'DVR / NVR + hard disk setup', 'Live view on your phone from anywhere', 'A complete package with wiring', 'Warranty + after-sales service'],
            'faqs' => [
                'What does installing CCTV cameras cost?' => 'The price depends on the number of cameras and the quality (2MP/5MP, HD/IP). Send us the details of the place on WhatsApp for a free quotation.',
                'Can I see the cameras on my phone?' => 'Yes, we set up the mobile app on every system — you can watch live from anywhere in the world.',
            ]],
        'computer-repair' => [
            'name' => 'Computer & Desktop Repair', 'emoji' => '🖥️',
            'title' => 'Computer Repair in ' . shop_city() . ' — Desktop PC Repair & Upgrade | ' . $app,
            'desc' => 'Desktop repair in ' . shop_place() . ': slow PC, no display, virus, SSD/RAM upgrade. We try to save your data first; most work is done the same day.',
            'paras' => [
                'Computer not starting? Running slow? No display? — for desktop computer repairs of every kind ' . $app . ' bring it in. Most work is done the same day.',
                'An SSD or RAM upgrade makes even an old computer as fast as a new one. Before formatting we try to back up your data – please keep your own copy of important files too.',
            ],
            'points' => ['No display / dead PC repair', 'SSD + RAM upgrade — double the speed', 'Virus cleaning + Windows setup', 'New and used computers bought and sold', 'We try to deliver the same day'],
            'faqs' => [
                'The computer is slow, what should I do?' => 'Most often an SSD and RAM upgrade makes a computer 5 to 10 times faster. We check it and advise you honestly.',
                'Will my data be safe?' => 'We try to back up your data before any work, but please keep your own copy of important files – as our Terms say, we cannot be responsible for data loss.',
            ]],
        'laptop-repair' => [
            'name' => 'Laptop Repair', 'emoji' => '💻',
            'title' => 'Laptop Repair in ' . shop_place() . ' — Screen, Battery, Keyboard | ' . $app,
            'desc' => 'Laptop screen, battery, keyboard, hinge and charging-port repair in ' . shop_place() . ' for HP, Dell, Lenovo, Acer and Asus. WhatsApp your model.',
            'paras' => [
                'Broken laptop screen, dead battery, bad keyboard or not charging? HP, Dell, Lenovo, Acer, Asus — we repair laptops of every brand.',
                'Genuine quality parts and a guarantee on the work. If a laptop is slow, get an SSD upgrade — the cheapest and most effective fix.',
            ],
            'points' => ['Screen replacement', 'Battery / keyboard / hinge repair', 'Charging port and chip-level work', 'SSD upgrade + Windows', 'New and used laptops bought and sold'],
            'faqs' => [
                'What does replacing a laptop screen cost?' => 'The price depends on the size and model. WhatsApp the model number and we will quote at once.',
            ]],
        'printer-repair' => [
            'name' => 'Printer Sales & Repair', 'emoji' => '🖨️',
            'title' => 'Printer Repair & Sales in ' . shop_city() . ' — Ink Tank, Laser, Cartridge | ' . $app,
            'desc' => 'Printer repair, sales, ink refilling and cartridge in ' . shop_place() . '. HP, Canon, Epson service, paper jam, print quality issues — quick turnaround at ' . $app . '.',
            'paras' => [
                'Printer not printing, paper jamming, or prints coming out faint? HP, Canon, Epson — we repair every printer. Ink refilling and cartridges available too.',
                'If you want a new printer we will advise you properly for your use (home / shop / office) and give you the best price.',
            ],
            'points' => ['Printer repair, every brand', 'Ink tank and cartridge refilling', 'New printers at the best price', 'Printer setup + WiFi printing'],
            'faqs' => [
                'Which printer is good for home?' => 'For light use an ink tank printer works out cheapest — the cost per print is far lower. Come to the shop and we will demonstrate it.',
            ]],
        'networking' => [
            'name' => 'Networking & WiFi Solutions', 'emoji' => '📡',
            'title' => 'Networking & WiFi Setup in ' . shop_city() . ' — Router, LAN, Office Network | ' . $app,
            'desc' => 'WiFi router setup, office LAN networking, structured cabling, range extension and network troubleshooting in ' . shop_place() . ' by ' . $app . '.',
            'paras' => [
                'WiFi slow at home or the office, or not reaching some rooms? Router setup, range extenders, office LAN wiring — we do all networking work.',
                'For a shop or office we connect CCTV, computers and printers on one network — sharing and backups become easy.',
            ],
            'points' => ['WiFi router setup + range solutions', 'Office LAN cabling', 'File / printer sharing setup', 'Network troubleshooting'],
            'faqs' => [
                'How do I extend WiFi range?' => 'Mesh WiFi or a range extender depending on the place — we suggest whichever is cheaper and right.',
            ]],
        'internet-broadband' => [
            'name' => 'Internet / Broadband Connection', 'emoji' => '🌐',
            'title' => 'Internet & Broadband Connection in ' . shop_place() . ' | ' . $app,
            'desc' => 'New internet / broadband connection in ' . shop_city() . ' with fast installation, WiFi router and local support by ' . $app . '. Best plans for home and business.',
            'paras' => [
                'Need a new internet connection for home or business? We arrange it with the best plan, quick installation and local support.',
                'Call us for any speed or connection trouble — having a local person come at once is the biggest advantage.',
            ],
            'points' => ['Home and business plans', 'Setup with a WiFi router', 'Local support — service at once'],
            'faqs' => [
                'How many days for a connection?' => 'Installation is usually done in 1 to 2 days. Send your address on WhatsApp and we will check.',
            ]],
        'data-recovery' => [
            'name' => 'Data Recovery', 'emoji' => '💾',
            'title' => 'Data Recovery in ' . shop_city() . ' — Hard Disk, Pen Drive, Memory Card | ' . $app,
            'desc' => 'Data recovery service in ' . shop_place() . ': deleted files, corrupt hard disk, pen drive and memory card recovery with confidentiality at ' . $app . '.',
            'paras' => [
                'Data deleted by mistake, a failed hard disk, a pen drive or a memory card — we recover your valuable data wherever it is possible.',
                'Photos, documents or account files — your data stays 100% private. We check first and only then tell you what is possible and what it costs.',
            ],
            'points' => ['Deleted file recovery', 'Corrupt HDD / SSD recovery', 'Pen drive + memory card', '100% confidential'],
            'faqs' => [
                'Is data recovery guaranteed?' => 'It depends on the state of the disk. We check it free first and tell you the real chances — you pay only if it works.',
            ]],
        'amc' => [
            'name' => 'AMC — Annual Maintenance', 'emoji' => '🛡️',
            'title' => 'Computer & CCTV AMC in ' . shop_city() . ' — Annual Maintenance Contract | ' . $app,
            'desc' => 'Annual Maintenance Contract (AMC) for computers, CCTV and office IT in ' . shop_place() . '. Regular servicing, priority support and fixed yearly cost by ' . $app . '.',
            'paras' => [
                'Annual maintenance contract (AMC) for the computers and CCTV of an office, shop, school or hospital — regular service, priority support and a fixed cost for the whole year.',
                'An AMC customer gets service first whatever the trouble — keeping your business running is our responsibility.',
            ],
            'points' => ['Regular check-ups and cleaning', 'Priority support', 'A fixed cost for the whole year', 'Computers, CCTV and printers all covered'],
            'faqs' => [
                'What does an AMC include?' => 'The plan is built around the number of machines — service visits, cleaning, software maintenance and so on. WhatsApp us for details.',
            ]],
        'software-installation' => [
            'name' => 'Software & Windows Installation', 'emoji' => '⚙️',
            'title' => 'Windows & Software Installation in ' . shop_city() . ' — Format, Setup | ' . $app,
            'desc' => 'Windows installation, formatting, MS Office, Tally, antivirus and driver setup in ' . shop_place() . ' at ' . $app . '. Data-safe formatting, same-day service.',
            'paras' => [
                'Windows installation, formatting, MS Office, Tally, antivirus, printer drivers — we set up all your software properly. We try to back up your data before formatting; please keep your own copy too.',
                'Just bought a new computer or laptop? Bring it in for the full setup — we will have it ready to use.',
            ],
            'points' => ['Windows + driver setup', 'MS Office / Tally', 'Antivirus + security', 'Data-safe formatting'],
            'faqs' => [
                'How long does formatting take?' => 'Usually done the same day — hand it in the morning and it is ready by evening.',
            ]],
    ];
    // titles at most 60 characters: the long part after the dash goes first, then the shop's name
    foreach ($list as &$sv) {
        $t = $sv['title'];
        if (mb_strlen($t) > 60) $t = preg_replace('/ — [^|]+(?= \|)/u', '', $t);
        if (mb_strlen($t) > 60) $t = preg_replace('/, Gujarat(?= \|)/u', '', $t);
        if (mb_strlen($t) > 60) $t = trim(preg_replace('/\s*\|[^|]*$/u', '', $t));
        if (strpos($t, 'Gujarat') === false && mb_strlen($t) + 9 <= 60) $t = preg_replace('/ \|/u', ', Gujarat |', $t, 1);
        $sv['title'] = $t;
    }
    unset($sv);
    return $list;
}

/** More on each service page: how a job goes, what to send us, and the questions people ask before they call.
 *  Plain facts about how the shop works - no prices or times the owner has not given. */
function seo_service_more($slug) {
    $city = shop_city() ?: 'Dwarka'; $app = setting('app_name', 'AK Computer');
    $areas = seo_areas(); $near = $areas ? implode(', ', $areas) : 'nearby villages and towns';
    $common = [
        'Where is your shop?' => $app . ' is at ' . (trim((string)seo_company()['address']) ?: shop_place()) . '.' . (store_hours_text() !== '' ? ' Open ' . store_hours_text() . '.' : ''),
        'How do I get a quotation?' => 'Send the details (a photo, the model number or the size of the place) on WhatsApp. We reply with a written quotation before any work starts, so you know the cost first.',
    ];
    $m = [
        'cctv-installation' => [
            'steps' => ['You send the place details on WhatsApp, or ask for a free site visit.', 'We visit, count the camera points and the cable runs, and suggest HD or IP cameras for your need and budget.', 'You get a written quotation with every item: cameras, DVR/NVR, hard disk, power supply, cable and labour.', 'Our own team fits the cameras, lays the wiring and sets up the recorder.', 'We install the mobile app on your phone and show you live view and playback.', 'After installation, call or WhatsApp us for any service – the warranty is handled by us.'],
            'send' => ['Type of place (home, shop, office, school, factory)', 'How many cameras, or which areas you want covered', 'Whether you need recording at night and audio', 'How many days of recording you want to keep'],
            'faqs' => [
                'Do you give a free site visit?' => "Yes, in $city and nearby. We check the place and then send the quotation.",
                'Which towns do you cover for CCTV installation?' => "$city and $near.",
                'How many days does a 1TB hard disk record?' => 'For 4 cameras at 2MP, roughly 10-20 days depending on the bitrate. Our recording-days guide shows how to work it out for your setup.',
                'HD or IP camera – which is better?' => 'HD (analog) cameras with a DVR cost less and suit most homes and shops. IP cameras with an NVR give a sharper picture and use network cable with PoE. We explain both before you decide.',
            ], 'guides' => ['cctv-hard-disk-recording-days', 'cctv-camera-buying-guide-home-shop', 'cctv-power-supply-smps-or-adapter'], 'cats' => '/cctv|camera|dvr|nvr|surveillance|security/i'],
        'computer-repair' => [
            'steps' => ['Bring the computer to the shop, or tell us the problem on WhatsApp first.', 'We check it and tell you the fault and the cost before repairing.', 'We try to back up your data before any formatting or disk work – please keep your own copy too.', 'You get the computer back tested, with the bill and the parts warranty.'],
            'send' => ['The problem (no display, slow, restarting, virus, noise)', 'The computer model or its parts if you know them', 'Whether the data on it is important'],
            'faqs' => [
                'Do you upgrade old computers with SSD and RAM?' => 'Yes. An SSD and more RAM is usually the cheapest way to make an old computer fast again; we check it and advise honestly.',
                'How long does a computer repair take?' => 'Most work is done the same day. If a part has to be ordered, we tell you the date first.',
            ], 'guides' => ['ssd-vs-hdd-upgrade-old-computer'], 'cats' => '/ram|ssd|processor|motherboard|cabinet|smps|desktop/i'],
        'laptop-repair' => [
            'steps' => ['WhatsApp the laptop model number and the problem, or bring it to the shop.', 'We check it and give you the cost before the repair.', 'Genuine-quality parts are fitted; data is kept safe.', 'You get it back tested with the bill and a guarantee on the work.'],
            'send' => ['Laptop brand and model number (on the sticker under the laptop)', 'The problem: screen, battery, keyboard, hinge, charging, slow', 'A photo if something is broken'],
            'faqs' => [
                'Which laptop brands do you repair?' => 'HP, Dell, Lenovo, Acer, Asus and most other brands.',
                'How long does a laptop repair take?' => 'Small jobs are often done the same day; when a screen or part has to be ordered we tell you the date with the quotation.',
                'Is it worth putting an SSD in my old laptop?' => 'Usually yes – it is the biggest speed jump for the money. Our SSD vs HDD guide explains when a new laptop makes more sense.',
            ], 'guides' => ['ssd-vs-hdd-upgrade-old-computer'], 'cats' => '/laptop/i'],
        'printer-repair' => [
            'steps' => ['Tell us the printer model and the problem on WhatsApp, or bring it in.', 'We check it and quote before repairing.', 'Ink refills and cartridges are matched to your printer model.'],
            'send' => ['Printer brand and model', 'The problem: not printing, faint print, paper jam, error light', 'The cartridge number if it is about ink or toner'],
            'faqs' => [
                'Do you refill ink and toner?' => 'Yes, ink tank refills and toner cartridges are available at the shop. Bring or send the cartridge number so we match it.',
                'Compatible or original cartridge?' => 'Compatible cartridges cost less; original ones come from the printer company. Our toner guide explains how to read the cartridge number and choose.',
            ], 'guides' => ['toner-cartridge-number-compatible-vs-original'], 'cats' => '/printer|toner|ink|cartridge/i'],
        'networking' => [
            'steps' => ['Tell us the size of the place and how many devices connect.', 'We suggest the router, access points or switch and the cable runs.', 'Our team fits and configures everything and tests the speed in every room.'],
            'send' => ['Home, shop, office, hotel or school', 'Number of rooms / floors', 'Your internet plan speed'],
            'faqs' => ['Do you do office LAN cabling?' => 'Yes – structured LAN cabling, switches, and connecting CCTV, computers and printers on one network.'],
            'guides' => [], 'cats' => '/router|switch|network|lan|wifi|access point/i'],
        'data-recovery' => [
            'steps' => ['Stop using the disk or card at once – new data can overwrite the old.', 'Bring it to the shop; we check it for free first.', 'We tell you the real chances and the cost; you pay only if it works.'],
            'send' => ['Type of device: hard disk, SSD, pen drive or memory card', 'What happened: deleted, formatted, not detected, dropped'],
            'faqs' => ['Is my data kept private?' => 'Yes. Your files are not opened or copied for anything other than the recovery, and are handed back only to you.'],
            'guides' => [], 'cats' => '/hard disk|hdd|ssd|pen ?drive|memory card/i'],
        'amc' => [
            'steps' => ['Tell us how many computers, printers and cameras you have.', 'We send an AMC plan with the visits and what is covered.', 'Regular check-ups through the year and priority service when something stops.'],
            'send' => ['Number of computers, printers and CCTV cameras', 'Your address and working hours'],
            'faqs' => ['Who is AMC for?' => 'Offices, shops, schools, hospitals and hotels that want their computers and CCTV looked after through the year at a fixed cost.'],
            'guides' => [], 'cats' => ''],
        'software-installation' => [
            'steps' => ['Bring the computer or laptop to the shop.', 'We try to back up your data first – please keep your own copy too.', 'Windows, drivers and your software are installed and checked.'],
            'send' => ['Which software you need (Windows, MS Office, Tally, antivirus, printer drivers)'],
            'faqs' => [], 'guides' => [], 'cats' => '/software|antivirus/i'],
        'internet-broadband' => [
            'steps' => ['Send your address on WhatsApp.', 'We check the plans available at your place.', 'Installation with a WiFi router and local support afterwards.'],
            'send' => ['Your address', 'Home or business use'],
            'faqs' => [], 'guides' => [], 'cats' => '/router|onu|fiber/i'],
    ];
    $x = $m[$slug] ?? ['steps' => [], 'send' => [], 'faqs' => [], 'guides' => [], 'cats' => ''];
    $x['faqs'] = $x['faqs'] + $common;
    return $x;
}

// ---------------------------------------------------------------------------
//  Search-result text (title + description) people click on. Google shows
//  about 60 characters of a title and 155 of a description: the short name,
//  the real price, stock and the shop's name must fit inside that.
// ---------------------------------------------------------------------------
/** Name without the model brackets, cut at a word to fit: "CP PLUS 2.4MP Bullet Camera". */
function seo_short_name($name, $max = 48) {
    $s = trim(preg_replace('/\s+/', ' ', preg_replace('/\s*\([^()]*(\([^()]*\))?[^()]*\)\s*/', ' ', (string)$name))) ?: trim((string)$name);
    if (mb_strlen($s) <= $max) return $s;
    // too long: first drop the sales tail ("... Speaker with Wireless Mic offering ...") so the name keeps what the product IS
    $t = trim(preg_split('/\s+(with|offering|featuring|for use|ideal for|suitable for)\s+|\s*[,|]\s+|\s+[-–]\s+/i', $s)[0]);
    if (mb_strlen($t) >= 12 && mb_strlen($t) <= $max) return $t;
    if (mb_strlen($t) >= 12) $s = $t;
    // then end the name at the last word that says what it is (Mouse, RAM, Speaker, Adapter ...): the specs after it go
    if (preg_match_all('/\b(ram|combo|rack|hub|enclosure|kit|tool|mouse|keyboard|speaker|soundbar|headphones?|earphones?|neckband|earbuds|hard disk drive|hard disk|hdd|ssd|solid state drive|flash drive|pen ?drive|memory card|card|charger|adapter|adaptor|power bank|camera|webcam|dvr|nvr|printer|scanner|router|switch|cable|monitor|laptop|desktop|cabinet|motherboard|processor|ups|battery|smps|power supply|tv|projector|tablet|bag|stand|ink bottle|cartridge|toner)\b/i', $s, $mm, PREG_OFFSET_CAPTURE)) {
        $last = end($mm[0]); $t = rtrim(substr($s, 0, $last[1] + strlen($last[0])));
        if (mb_strlen($t) >= 12 && mb_strlen($t) <= $max) return $t;
        if (mb_strlen($t) >= 12) $s = $t;
    }
    // then the colour at the end and loose spec figures (50W, 1.2V, 5400RPM, CL19) - never capacity (GB, TB, MP)
    $t = trim(preg_replace('/\s+(black|white|grey|gray|blue|red|silver)$/i', '', $s));
    if (mb_strlen($t) <= $max) return $t;
    $t = trim(preg_replace('/\s+(\d+(\.\d+)?\s?(W|V|RPM|mAh|DPI)|CL\d+)(?=\s|$)/i', '', $t));
    if (mb_strlen($t) <= $max) return $t;
    // then filler words ("Solar-Powered" -> "Solar", "Premium Series")
    $t = trim(preg_replace(['/-powered\b/i', '/\s+(premium|series|high[- ]speed|full[- ]size|plug (and|&) play|ultra)(?=\s|$)/i', '/\s+/'], ['', '', ' '], $t));
    if (mb_strlen($t) <= $max) return $t;
    // still long and it ends with what it is: keep the start (maker, model) and the last two words ("CCTV Camera"), drop the middle
    if (preg_match('/^(.*?)\s+(\S+\s+\S+)$/u', $t, $tm) && isset($last) && stripos($tm[2], $last[0]) !== false) {
        $pre = ''; foreach (explode(' ', $tm[1]) as $w) { if (mb_strlen(trim($pre . ' ' . $w)) + 1 + mb_strlen($tm[2]) > $max) break; $pre = trim($pre . ' ' . $w); }
        if (mb_strlen($pre) >= 10) return preg_replace('/\s+(for|with|and|of|in|to|the|a|an|&)$/i', '', $pre) . ' ' . $tm[2];
    }
    $s = $t;
    $cut = mb_substr($s, 0, $max); $sp = mb_strrpos($cut, ' ');
    return preg_replace('/\s+(for|with|and|of|in|to|the|a|an|&)$/i', '', rtrim($sp > 20 ? mb_substr($cut, 0, $sp) : $cut, ' ,-–|&'));   // never end on "for" / "with"
}
/** Rupees for a search result: whole rupees, Indian commas ("₹3,145"). */
function seo_inr($n) { return '₹' . preg_replace('/\.00$/', '', money(round((float)$n))); }
/** Text up to $max characters that ends at a full sentence (or a word, with "…", if no sentence fits). */
function seo_cut_sentence($s, $max) {
    $s = trim(preg_replace('/\s+/', ' ', (string)$s)); if (mb_strlen($s) <= $max) return $s;
    $cut = mb_substr($s, 0, $max);
    if (preg_match('/^(.{40,}[.!?])\s/su', $cut . ' ', $m)) return $m[1];
    return seo_fit($s, $max);
}
/** Cut text at a word to $max characters. */
function seo_fit($s, $max) {
    $s = trim(preg_replace('/\s+/', ' ', $s)); if (mb_strlen($s) <= $max) return $s;
    $cut = mb_substr($s, 0, $max - 1); return rtrim(mb_substr($cut, 0, max(1, (int)mb_strrpos($cut, ' '))), ' ,.;·-') . '…';
}
/** [title, description] for a product page. $kind 'product' | 'price'. Real facts only. */
function seo_product_snippet(array $it, $price, $inStock, $kind = 'product') {
    require_once __DIR__ . '/item_content.php';
    $app = setting('app_name', 'AK Computer'); $city = shop_city() ?: 'Dwarka';
    $short = seo_short_name($it['name']); $p = (float)$price > 0 ? seo_inr($price) : 'Price on Request';
    $svc = function_exists('store_is_service') && store_is_service($it);
    if ($kind === 'price') {
        $title = "$short Price in $city: $p (" . date('M Y') . ')';
        if (mb_strlen($title) > 60) $title = "$short Price in $city: $p";
        if (mb_strlen($title) > 60) $title = "$short Price: $p";
        if (mb_strlen($title) > 60) $title = seo_short_name($it['name'], max(24, 52 - mb_strlen($p))) . " Price: $p";
    } else {
        // at most 60 characters: the shop's name only when it fits, then the product name cut at a word
        $code = trim((string)($it['model'] ?? ''));
        $title = "$short – $p | $app";
        if ($code !== '' && stripos($short, $code) === false && preg_match('/\d/', $code) && mb_strlen("$short $code – $p | $app") <= 60) $title = "$short $code – $p | $app";
        if (mb_strlen($title) > 60) $title = "$short – $p";
        if (mb_strlen($title) > 60) $title = seo_short_name($it['name'], max(24, 57 - mb_strlen($p))) . " – $p";
    }
    $facts = [];
    foreach (ic_facts($it) as [$lab, $val, $key]) {
        if (in_array($lab, ['Brand', 'Model', 'Warranty', 'Condition'], true)) continue;
        $fv = preg_replace('/\s*\(.*\)$/', '', $val);
        if (stripos(str_replace(' ', '', $short), str_replace(' ', '', $fv)) !== false) continue;   // already in the name - say something new
        $facts[] = $fv;
        if (count($facts) === 3) break;
    }
    $wm = (int)($it['warranty_months'] ?? 0);
    // the model number people type ("CP-URC-TC24PL3C") - Google shows it in bold when it matches
    $model = trim((string)($it['model'] ?? '')) ?: (preg_match('/\(([A-Z0-9][A-Z0-9 .\/-]{3,24})\)\s*$/', (string)$it['name'], $mm) ? trim($mm[1]) : '');
    $model = stripos($short, $model) === false ? $model : '';
    if ($svc) return [mb_strlen("$short in $city | $app") <= 60 ? "$short in $city | $app" : (mb_strlen("$short in $city") <= 60 ? "$short in $city" : seo_short_name($short, 60)),
                      seo_fit("$short in $city, done by our own technicians" . ((float)$price > 0 ? ", charge $p" : '') . ". Send the details on WhatsApp for a quote before the work starts.", 158)];
    // starts with the product (name, model), then price and stock - every product reads differently
    $desc = $short . ($model !== '' ? " ($model)" : '') . ($kind === 'price' ? ": today's price in $city is $p. " : ": $p, ")
          . ($kind === 'price' ? '' : ($inStock ? "in stock in $city. " : "available to order in $city. "))
          . ($facts ? implode(', ', $facts) . '. ' : '')
          . ($wm > 0 ? "$wm months warranty. " : '') . ((function_exists('store_ship_india') && store_ship_india()) ? 'All-India delivery or shop pickup; GST bill.' : 'Delivery in ' . $city . ' or shop pickup; GST bill.');
    return [$title, seo_fit($desc, 158)];
}
