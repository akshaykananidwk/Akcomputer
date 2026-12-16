<?php
// AJAX endpoints (JSON)
require_once __DIR__ . '/includes/init.php';
require_login();
header('Content-Type: application/json');

$a = get('a');

if ($a === 'item_search' && can('items.view')) {
    $loc = (int)get('loc');
    // Word-wise matching: every typed word must appear SOMEWHERE in the item's
    // name/brand/model/barcode, in any order. So for "Ultra HD Gaming Monitor
    // 27 inch Curved Display", typing just "ultra curved" (first + last words,
    // middle skipped) still lists it - the old single-phrase LIKE required the
    // words to sit together in the same order and found nothing.
    $words = array_values(array_filter(preg_split('/\s+/', trim((string)get('q'))), fn($w) => $w !== ''));
    $conds = []; $params = [$loc];
    foreach ($words as $w) {
        $like = '%' . $w . '%';
        $conds[] = "(i.name LIKE ? OR i.brand LIKE ? OR i.model LIKE ? OR i.barcode LIKE ?)";
        array_push($params, $like, $like, $like, $like);
    }
    $where = $conds ? implode(' AND ', $conds) : '0';
    // items whose name STARTS with the first typed word rank on top
    $first = ($words[0] ?? '') . '%';
    // the placeholders below, in the order MySQL meets them: the stock
    // sub-select in ORDER BY, then the starts-with test
    $params[] = $loc;
    $params[] = $first;
    // ...BUT WHAT IS ON THE SHELF COMES FIRST - AND ON A PURCHASE, LAST.
    //
    // Fifteen suggestions is all a person sees, and an out-of-stock item that
    // happens to sort earlier alphabetically pushed a stocked one off the end
    // of that list. At a counter, with a customer waiting, the thing that can
    // actually be sold today is the thing to show. A service has no stock and
    // is always sellable, so it ranks with the stocked ones rather than below
    // everything.
    //
    // Writing a PURCHASE is the same screen asking the opposite question. The
    // shopkeeper is not looking for what they can sell, they are looking for
    // what they have run out of - so the empty ones rise and the full ones
    // sink. One flag, because it is one rule read from either end; a second
    // query here would be two places to fix the day the ranking changes.
    // Services are excluded from the flip: nothing is ever bought to restock
    // one, so they stay out of the way at the bottom of a purchase.
    $buying = get('mode') === 'purchase';
    $onShelf = $buying
        ? "(i.item_type <> 'service' AND COALESCE((SELECT qty FROM stock s2 WHERE s2.item_id = i.id AND s2.location_id = ?), 0) <= 0)"
        : "(i.item_type = 'service' OR COALESCE((SELECT qty FROM stock s2 WHERE s2.item_id = i.id AND s2.location_id = ?), 0) > 0)";
    $items = all("SELECT i.id, i.name, i.unit, i.tax_rate, i.purchase_price, i.selling_price, i.b2b_price, i.serial_tracked, i.barcode, i.item_type,
                  IF(i.item_type = 'service', NULL, COALESCE((SELECT qty FROM stock s WHERE s.item_id = i.id AND s.location_id = ?), 0)) AS stock
                  FROM items i
                  WHERE i.is_active = 1 AND ($where)
                  ORDER BY $onShelf DESC,
                           (i.name LIKE ?) DESC, i.name LIMIT 15", $params);
    // The purchase (cost) price is a guarded number: staff without the
    // items.cost permission never receive it in SALE screens (no profit
    // leaks in the billing UI or the browser's network tab). EXCEPT on the
    // purchase-entry form: whoever is allowed to enter purchases must see
    // the purchase rate, otherwise every line they save lands as ₹0.
    $costOk = can('items.cost') || (get('mode') === 'purchase' && can('purchases.add'));
    if (!$costOk) foreach ($items as &$_i) { $_i['purchase_price'] = 0; } unset($_i);
    // a wholesale shop: pieces in a box and quantity price-breaks (includes/biz.php)
    $bx = biz_item_extras(array_column($items, 'id'));
    if ($bx) foreach ($items as &$_i) { if (isset($bx[(int)$_i['id']])) { $_i['box_qty'] = $bx[(int)$_i['id']]['box'] ?? 0; $_i['slabs'] = $bx[(int)$_i['id']]['slabs'] ?? []; } } unset($_i);
    // Price history for THIS customer: when a party is selected on the bill,
    // each suggestion also carries the price they were charged last time
    // ("this customer Last આ Priceે આપેલું") so haggling has a reference point.
    $lpParty = (int)get('party');
    if ($lpParty > 0) {
        foreach ($items as &$_i) {
            $lp = row("SELECT si.price, s.sale_date FROM sale_items si JOIN sales s ON s.id = si.sale_id
                       WHERE s.party_id = ? AND si.item_id = ? AND s.is_cancelled = 0 ORDER BY s.id DESC LIMIT 1", [$lpParty, $_i['id']]);
            if ($lp) { $_i['last_price'] = money($lp['price']); $_i['last_date'] = dmy($lp['sale_date']); }
        }
        unset($_i);
    }
    echo json_encode($items);
    exit;
}

// a customer's past price is commercial information - same gate as the
// sale screens that show it
if ($a === 'last_price' && can('sales.view')) {
    // "what did THIS customer pay for THIS item last time" - shown as a
    // persistent line under the picked item on the bill screen
    $lpItem = (int)get('item_id');
    $lpParty = (int)get('party');
    $lp = ($lpItem && $lpParty) ? row("SELECT si.price, s.sale_date, s.invoice_no FROM sale_items si JOIN sales s ON s.id = si.sale_id
               WHERE s.party_id = ? AND si.item_id = ? AND s.is_cancelled = 0 ORDER BY s.id DESC LIMIT 1", [$lpParty, $lpItem]) : null;
    echo json_encode($lp ? ['price' => money($lp['price']), 'date' => dmy($lp['sale_date']), 'doc' => $lp['invoice_no']] : ['price' => null]);
    exit;
}

if ($a === 'serials' && can('items.view')) {
    // available serial numbers of item at a location - when editing a bill
    // (sale_id given), also include this item's serials already sold on
    // THIS bill (status='sold'), so they stay pickable/keepable while editing
    $item_id = (int)get('item_id');
    $loc = (int)get('loc');
    $saleId = (int)get('sale_id');
    // A RETURN asks the opposite question: not "what can I sell" but "which
    // piece is coming back", so it lists the serials that were SOLD. Each one
    // carries the bill it went out on, because handing back the wrong unit -
    // one that belongs to another customer - is the mistake worth preventing.
    if (get('mode') === 'return') {
        $sql = "SELECT isr.serial_no, s.invoice_no, s.sale_date, s.customer_name
                FROM item_serials isr LEFT JOIN sales s ON s.id = isr.sale_id
                WHERE isr.item_id = ? AND isr.status = 'sold'";
        $args = [$item_id];
        if ($saleId) { $sql .= ' AND isr.sale_id = ?'; $args[] = $saleId; }
        $sql .= ' ORDER BY s.sale_date DESC, isr.serial_no LIMIT 300';
        echo json_encode(array_map(fn($x) => [
            'serial_no' => $x['serial_no'],
            'note' => trim(($x['invoice_no'] ? $x['invoice_no'] : '') . ($x['sale_date'] ? ' · ' . dmy($x['sale_date']) : '')
                     . ($x['customer_name'] ? ' · ' . $x['customer_name'] : '')),
        ], all($sql, $args)));
        exit;
    }
    if ($saleId) {
        $sns = all("SELECT serial_no FROM item_serials WHERE item_id = ? AND
                    ((location_id = ? AND status = 'in_stock') OR (status = 'sold' AND sale_id = ?))
                    ORDER BY serial_no", [$item_id, $loc, $saleId]);
    } else {
        $sns = all("SELECT serial_no FROM item_serials WHERE item_id = ? AND location_id = ? AND status = 'in_stock' ORDER BY serial_no", [$item_id, $loc]);
    }
    echo json_encode(array_column($sns, 'serial_no'));
    exit;
}

// How a party stands right now: what they owe, the limit set for them, and
// any money of theirs the shop is already holding. The bill screen asks as
// soon as a party is picked, so the warning is there BEFORE the bill is
// written rather than after it is saved.
if ($a === 'party_state' && can('sales.view')) {
    $pid = (int)get('party_id');
    $cl = $pid ? credit_limit_state($pid, (float)get('adding')) : null;
    echo json_encode($cl ? [
        'limit' => $cl['limit'], 'owed' => $cl['owed'], 'after' => $cl['after'],
        'set' => $cl['set'], 'over' => $cl['over'], 'excess' => $cl['excess'],
        'advance' => party_advance($pid),
    ] : null);
    exit;
}

if ($a === 'staff_serials' && can('items.view')) {
    // serials held by the logged-in staff
    $item_id = (int)get('item_id');
    $sns = all("SELECT serial_no FROM item_serials WHERE item_id = ? AND user_id = ? AND status = 'with_staff' ORDER BY serial_no", [$item_id, current_user()['id']]);
    echo json_encode(array_column($sns, 'serial_no'));
    exit;
}

if ($a === 'party_add' && can('parties.add') && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = post('name');
    if ($name === '') { echo json_encode(['error' => 'Name required']); exit; }
    // the same mobile (typed any way: +91, spaces, 0) is the same person -
    // hand back the party already saved instead of making a second ledger
    $mob = post('mobile');
    if (strlen(mobile10($mob)) === 10) $mob = mobile10($mob);
    else $mob = mb_substr(trim((string)$mob), 0, 15);
    if ($same = party_by_mobile($mob)) {
        if (!(int)$same['is_active']) q('UPDATE parties SET is_active = 1 WHERE id = ?', [(int)$same['id']]);
        if ($same['type'] !== 'both' && $same['type'] !== post('type', 'customer')) q("UPDATE parties SET type = 'both' WHERE id = ?", [(int)$same['id']]);
        echo json_encode(['id' => (int)$same['id'], 'name' => $same['name'], 'mobile' => $same['mobile'], 'existing' => true]);
        exit;
    }
    q('INSERT INTO parties (name, type, mobile, gstin, credit_days) VALUES (?, ?, ?, ?, ?)',
      [$name, post('type', 'customer'), $mob, post('gstin'), (int)post('credit_days', 0)]);
    $id = insert_id();
    log_activity('party_add', "Quick add party #$id $name");
    echo json_encode(['id' => $id, 'name' => $name]);
    exit;
}

// Add an item WITHOUT leaving the bill.
//
// The old "＋ Add New Item" link opened items.php in another tab: the owner
// filled the item there, came back, and on a phone found the half-written
// bill gone. Nothing about billing should ever cost somebody a bill.
//
// Only the four things a bill actually needs are asked for here; everything
// else about the item (HSN, warranty, photo, min stock) is filled in later on
// the Items screen, where there is room for it.
if ($a === 'item_add' && can('items.add') && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = mb_substr(trim((string)post('name')), 0, 255);
    if ($name === '') { echo json_encode(['error' => 'An item name is needed.']); exit; }
    if (row('SELECT id FROM items WHERE name = ? AND is_active = 1', [$name])) {
        echo json_encode(['error' => 'An item with this name already exists — pick it from the search.']);
        exit;
    }
    $sell = max(0, (float)post('selling_price'));
    $cost = max(0, (float)post('purchase_price'));
    $type = post('item_type') === 'service' ? 'service' : 'product';
    q("INSERT INTO items (name, unit, tax_rate, purchase_price, selling_price, b2b_price,
       serial_tracked, item_type, is_active) VALUES (?,?,?,?,?,?,?,?,1)",
      [$name, post('unit', 'PCS') ?: 'PCS', (float)post('tax_rate'), $cost, $sell, $sell,
       post('serial_tracked') ? 1 : 0, $type]);
    $id = insert_id();
    // the shop's minimum-margin rule applies to an item made here exactly as
    // it does to one made on the Items screen
    if (function_exists('enforce_min_margin')) enforce_min_margin($id);
    log_activity('item_quick_add', "#$id $name");
    $it = row("SELECT id, name, unit, tax_rate, purchase_price, selling_price, b2b_price,
               serial_tracked, barcode, item_type FROM items WHERE id = ?", [$id]);
    $it['stock'] = 0;
    if (!can('items.cost')) $it['purchase_price'] = 0;
    echo json_encode($it);
    exit;
}

if ($a === 'party_bills' && can('payments.view')) {
    // unpaid bills of a party (for payment linking) + live balance
    $party_id = (int)get('party_id');
    $dir = get('dir') === 'out' ? 'out' : 'in';
    $balance = (float)val('SELECT ' . party_balance_expr('p') . ' FROM parties p WHERE p.id = ?', [$party_id]);
    if ($dir === 'in') {
        $bills = all("SELECT id, invoice_no no, sale_date d, total - paid due FROM sales
                      WHERE party_id = ? AND status <> 'paid' AND is_cancelled = 0 ORDER BY sale_date, id", [$party_id]);
    } else {
        $bills = all("SELECT id, IF(bill_no = '', CONCAT('#', id), bill_no) no, purchase_date d, total - paid due FROM purchases
                      WHERE party_id = ? AND status <> 'paid' ORDER BY purchase_date, id", [$party_id]);
    }
    // What can actually be collected on this side - the same rule the party
    // picker, the collection queue and the reminder call all ask. When it is
    // less than the bills below add up to, the screen has to say why, or the
    // owner is left reconciling "₹16,504 of bills" against "Balance ₹0.00" in
    // his head and trusting neither.
    $side = party_balance_side($party_id, $dir);
    $collect = $dir === 'in' ? money_chase_due($side, $balance) : money_advance_held($side, $balance);
    echo json_encode(['balance' => round($balance, 2),
                      'side' => round($side, 2), 'collect' => round($collect, 2),
                      'bills' => array_merge(
        // the party's unsettled OPENING balance (pre-software ledger) rides
        // on top as its own linkable line - id 'op' instead of a bill id
        ($opDue = opening_due($party_id, $dir)) > 0.009
            ? [['id' => 'op', 'no' => '📜 Opening balance / old account', 'date' => '—', 'due' => $opDue]] : [],
        array_map(fn($b) => [
            'id' => (int)$b['id'], 'no' => $b['no'], 'date' => dmy($b['d']), 'due' => round((float)$b['due'], 2),
        ], $bills))]);
    exit;
}

// returns the buyer's name/mobile with the warranty chain - warranty or
// sales permission required, not merely being logged in
if ($a === 'serial_lookup' && (can('warranty.view') || can('sales.view'))) {
    // warranty check by serial number + full history chain
    $sn = get('sn');
    $r = row("SELECT isr.*, i.name AS item_name, s.invoice_no, s.sale_date, s.customer_name, s.customer_mobile
              FROM item_serials isr
              JOIN items i ON i.id = isr.item_id
              LEFT JOIN sales s ON s.id = isr.sale_id
              WHERE isr.serial_no = ? ORDER BY isr.id DESC LIMIT 1", [$sn]);
    if (!$r) { echo json_encode(['error' => 'Serial not found']); exit; }
    // purchase source
    $r['purchase_party'] = $r['purchase_id']
        ? val('SELECT pt.name FROM purchases pu JOIN parties pt ON pt.id = pu.party_id WHERE pu.id = ?', [$r['purchase_id']])
        : null;
    // warranty claim history (this serial as original OR as replacement)
    $r['history'] = all("SELECT w.claim_no, w.status, w.serial_no, w.replacement_serial, w.sent_date, w.back_date,
                         pt.name company FROM warranty_claims w LEFT JOIN parties pt ON pt.id = w.party_id
                         WHERE w.serial_no = ? OR w.replacement_serial = ? ORDER BY w.id", [$sn, $sn]);
    // ...and the whole chain this piece belongs to. Looking up a REPLACEMENT
    // used to show only its own claim - not the original purchase or the bill
    // it was first sold on, which is what actually decides the warranty.
    $r['chain'] = array_map(fn($l) => [
        'serial_no' => $l['serial_no'], 'status' => $l['status'],
        'expiry' => $l['warranty_expiry'], 'claim_no' => $l['claim']['claim_no'] ?? null,
        'sent_date' => $l['claim']['sent_date'] ?? null, 'back_date' => $l['claim']['back_date'] ?? null,
        'is_this' => $l['serial_no'] === $sn,
    ], serial_chain($sn));
    $r['origin'] = serial_warranty_origin($sn);
    echo json_encode($r);
    exit;
}

if ($a === 'suggest_category' && can('expenses.add')) {
    require_once __DIR__ . '/includes/expense_ai.php';
    $g = expense_guess(get('text'));
    echo json_encode(['category' => $g['category'] ?? null, 'by' => $g['by'] ?? null]);
    exit;
}

if ($a === 'ocr_recheck' && can('purchases.add')) {
    $tok = mb_strtoupper(trim(get('token')));
    $result = $tok !== '' ? ocr_match_items([$tok]) : [];
    echo json_encode(['matches' => $result[0]['matches'] ?? []]);
    exit;
}

if ($a === 'set_theme' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $theme = in_array(post('theme'), ['light', 'dark', 'auto'], true) ? post('theme') : 'auto';
    set_user_pref(current_user()['id'], 'theme', $theme);
    echo json_encode(['theme' => $theme]);
    exit;
}

if ($a === 'save_filter' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $page = preg_replace('/[^a-z_]/', '', post('page'));
    $name = trim(mb_substr(post('name'), 0, 100));
    $qs = mb_substr(post('query_string'), 0, 500);
    if ($page === '' || $name === '') { echo json_encode(['error' => 'Name required']); exit; }
    q('INSERT INTO saved_filters (user_id, page, name, query_string) VALUES (?,?,?,?)', [current_user()['id'], $page, $name, $qs]);
    echo json_encode(['id' => insert_id(), 'name' => $name, 'query_string' => $qs]);
    exit;
}

if ($a === 'delete_filter' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    q('DELETE FROM saved_filters WHERE id = ? AND user_id = ?', [(int)post('id'), current_user()['id']]);
    echo json_encode(['ok' => true]);
    exit;
}

if ($a === 'global_search') {
    $q = trim(get('q'));
    $groups = [];
    if (mb_strlen($q) >= 2) {
        $like = '%' . $q . '%';
        if (can('parties.view')) {
            $rows = all("SELECT id, name, mobile FROM parties WHERE is_active = 1 AND (name LIKE ? OR mobile LIKE ?) ORDER BY name LIMIT 5", [$like, $like]);
            if ($rows) $groups[] = ['label' => 'Parties', 'items' => array_map(fn($r) => [
                'label' => $r['name'] . ($r['mobile'] ? ' · ' . $r['mobile'] : ''), 'href' => 'parties.php?action=ledger&id=' . $r['id'],
            ], $rows)];
        }
        if (can('items.view')) {
            $rows = all("SELECT id, name FROM items WHERE is_active = 1 AND (name LIKE ? OR barcode LIKE ?) ORDER BY name LIMIT 5", [$like, $like]);
            if ($rows) $groups[] = ['label' => 'Items', 'items' => array_map(fn($r) => [
                'label' => $r['name'], 'href' => 'item_view.php?id=' . $r['id'],
            ], $rows)];
        }
        if (can('sales.view')) {
            list($scope, $params) = own_scope('sales');
            $rows = all("SELECT id, invoice_no, customer_name FROM sales WHERE invoice_no LIKE ? $scope ORDER BY id DESC LIMIT 5", array_merge([$like], $params));
            if ($rows) $groups[] = ['label' => 'Sales', 'items' => array_map(fn($r) => [
                'label' => $r['invoice_no'] . ($r['customer_name'] ? ' - ' . $r['customer_name'] : ''), 'href' => 'sale_view.php?id=' . $r['id'],
            ], $rows)];
        }
        if (can('repairs.view')) {
            $rows = all("SELECT id, job_no, customer_name FROM repairs WHERE job_no LIKE ? OR customer_name LIKE ? ORDER BY id DESC LIMIT 5", [$like, $like]);
            if ($rows) $groups[] = ['label' => 'Repair Jobs', 'items' => array_map(fn($r) => [
                'label' => $r['job_no'] . ($r['customer_name'] ? ' - ' . $r['customer_name'] : ''), 'href' => 'repairs.php?action=edit&id=' . $r['id'],
            ], $rows)];
        }
    }
    echo json_encode(['groups' => $groups]);
    exit;
}

// No handler matched: either an unknown action, or the caller lacks the
// permission its handler now requires. Fail closed with 403 so a missing
// permission is visible instead of looking like an empty result.
http_response_code(403);
echo json_encode(['error' => 'Forbidden or unknown action']);
