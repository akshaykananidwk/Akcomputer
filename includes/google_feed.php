<?php
// Google Merchant Center feed helpers (catalog_feed.php?format=google).

/** A barcode Google accepts as a GTIN: 8, 12, 13 or 14 digits with a right check digit, and not from the ranges for
 *  in-shop labels (02, 04, 2) or coupons (05, 981-984, 99). A wrong GTIN gets the product disapproved, so anything else is left out. */
function gtin_valid($code) {
    $c = preg_replace('/[\s-]/', '', (string)$code);
    if (!preg_match('/^(\d{8}|\d{12}|\d{13}|\d{14})$/', $c) || (int)$c === 0) return '';
    $sum = 0;
    foreach (str_split(strrev(substr($c, 0, -1))) as $i => $d) $sum += (int)$d * ($i % 2 ? 1 : 3);
    if ((10 - $sum % 10) % 10 !== (int)substr($c, -1)) return '';
    if (strlen($c) > 8 && preg_match('/^(2|02|04|05|98[1-4]|99)/', substr(str_pad($c, 14, '0', STR_PAD_LEFT), 1))) return '';
    return $c;
}

/** 'refurbished', 'used' or 'new', from the name - the same words product.php goes by, so the feed and the page agree. */
function google_condition($name) {
    return preg_match('/refurbish/i', $name) ? 'refurbished' : (preg_match('/\(old\)|\bused\b|second ?hand/i', $name) ? 'used' : 'new');
}

/** Google's product category number (its public taxonomy list) from the shop's own category, or from the product name where the
 *  category says little ("Utility", "Tools"). '' when nothing fits: Google then picks one itself, which beats a wrong one. */
function google_category_id($cat, $name) {
    // the product name first, for what does not fit its category (a connector filed under cameras, a TV stick under televisions)
    static $byName = [
        'projector screen' => 395, 'projector.*(stand|mount|bracket)' => 5257, 'mouse ?pad' => 1993, '^(?!.*router).*(range extender|repeater)' => 2121, 'screwdriver' => 1203, 'cable tie' => 4016,
        'cmos batter|\bcr ?2032|coin cell' => 276, 'ups battery' => 6289, 'calculator' => 333, 'smart card reader' => 505801, '^(?!.*\bhub\b).*card reader' => 3580,
        'hdmi.*(splitter|switch)' => 8164, 'vga.*(splitter|switch)' => 499945, '(blank|recordable).*(dvd|\bcd\b)' => 367, 'two-?way radio|walkie' => 273, '\btv stick|streaming media' => 5276,
        'barcode (roll|label)' => 5502, 'wax ribbon' => 5260, 'mobile (holder|stand)|car.*holder' => 5566, 'mobile.*back cover' => 2353,
        '(connector|\bpin|\bcap)\b.*\bcamera|junction box' => 5937, 'lan patch cable' => 1480, '(usb|type-c).*ethernet adapter' => 290,
        '^(?!.*male cable|.*male to male).*(displayport|hdmi|vga|dvi)\b.* to .*(displayport|hdmi|vga|dvi)' => 4463,
    ];
    // and last, when the category gave nothing (products without a category)
    static $rest = [
        'graphics card' => 297, 'uninterrupt' => 1348, 'led monitor' => 305, 'microsd' => 3387, '(ptz|cctv|security) camera' => 362, 'printing paper' => 962, 'cleaning kit' => 4617, 'laptop stand' => 5489, 'wireless microphone' => 234, 'dvi.*cable' => 1867,
    ];
    static $byCat = [
        'cat.?6|lan cable' => 1480, '3\+1|cctv cable' => 5937, 'hdmi cable|vga cable' => 1867, 'printer cable|data cable|otg' => 500035, 'power cable' => 1763,
        'surveillance hard|computer hard|external hard|internal ssd|\bssd\b' => 380, 'pen ?drive' => 3712, 'micro ?sd|sd card' => 3387, 'casing' => 505767,
        'dvr|nvr' => 364, 'video door' => 360, 'cctv accessor|rack' => 5937, 'webcam' => 312, 'camera' => 362,
        '\bups\b' => 1348, 'smps' => 291, 'wi-?fi adapter' => 290, 'power bank|charger|power supply|adapt[eo]r' => 505295, 'spike' => 3160,
        'processor\) fan|cooling' => 295, 'processor|\bcpu\b' => 292, 'motherboard' => 289, '\bram\b' => 1733, 'graphics' => 297, 'cabinet' => 296,
        'laptop keyboard' => 4301, 'branded laptop|^laptops?$' => 328, 'keyboard' => 303, 'mouse' => 304, 'gamepad' => 301, 'usb.*hub' => 311, 'dvd|\bcd\b' => 377,
        'toner|ink bottle|cartridge' => 356, 'barcode scanner' => 139, 'printer' => 500106,
        'poe switch|desktop switch' => 2455, 'router|access point' => 5496,
        'neckband|earphone|earbud|headphone' => 543626, 'speaker' => 249, 'smart ?watch' => 201, 'telephone' => 271,
        'television' => 404, 'wall mount' => 4458, 'projector' => 396, 'monitor' => 305, 'antivirus' => 5299,
    ];
    foreach ($byName as $re => $id) if (preg_match('/' . $re . '/i', $name)) return $id;
    foreach ($byCat as $re => $id) if (preg_match('/' . $re . '/i', (string)$cat)) return $id;
    foreach ($rest as $re => $id) if (preg_match('/' . $re . '/i', $name)) return $id;
    return '';
}

/** What is wrong with a barcode, in words; '' = Google accepts it. */
function gtin_fault($code) {
    $c = trim((string)$code);
    if ($c === '') return 'No barcode';
    if (gtin_valid($c) !== '') return '';
    $n = preg_replace('/[\s-]/', '', $c);
    if (!ctype_digit($n)) return "\"$c\" is the shop's own code, not a number from the box";
    if (!in_array(strlen($n), [8, 12, 13, 14], true)) return "\"$c\" has " . strlen($n) . ' digits (a real one has 8, 12, 13 or 14)';
    return "\"$c\" is not a real product number — one digit is probably mistyped";
}

/** What is wrong with a product's photo; '' = 500 x 500 or more. Reads only the picture's own file header, so hundreds are quick. */
function photo_fault($photo) {
    $p = trim((string)$photo);
    if ($p === '') return 'No photo';
    if (preg_match('~^https?://~', $p)) return 'The photo is on another website, so its size is not known — upload it here';
    $s = @getimagesize(dirname(__DIR__) . '/' . ltrim(strtok($p, '?'), '/'));
    if (!$s) return 'The photo file is missing or damaged';
    return min($s[0], $s[1]) < 500 ? "$s[0] × $s[1] pixels" : '';
}

/** ['photo' | 'price' | 'barcode' => [[item, what is wrong], ...]] for Items → Products to Fix. */
function product_faults(array $items) {
    $out = ['photo' => [], 'price' => [], 'barcode' => []];
    $codes = array_count_values(array_filter(array_map(fn($i) => gtin_valid($i['barcode']), $items)));
    foreach ($items as $it) {
        if (($w = photo_fault($it['photo'])) !== '') $out['photo'][] = [$it, $w];
        if ((float)$it['selling_price'] <= 0) $out['price'][] = [$it, 'Price is 0'];
        $w = gtin_fault($it['barcode']);
        if ($w === '' && $codes[gtin_valid($it['barcode'])] > 1) $w = "\"{$it['barcode']}\" is on more than one product";
        if ($w !== '') $out['barcode'][] = [$it, $w];
    }
    usort($out['barcode'], fn($a, $b) => ($a[1] === 'No barcode') <=> ($b[1] === 'No barcode'));   // the wrong ones first
    return $out;
}
