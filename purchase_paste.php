<?php
// Paste a supplier bill as lines ("Name | Qty | Rate") instead of typing 30
// rows: every line is matched to an existing item (exact name, model number,
// then its words), the owner confirms or picks "create new", and on "Make
// purchase bill" the missing items are created with the pasted name and the
// rows go onto a New Purchase form - nothing is saved until that form is saved.
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/ocr.php';
require_once __DIR__ . '/includes/bill_scan.php';
require_once __DIR__ . '/includes/category_plan.php';
require_once __DIR__ . '/includes/item_names.php';
require_perm('purchases.add');

$rows = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'make') {
    $names = (array)($_POST['name'] ?? []); $qtys = (array)($_POST['qty'] ?? []); $rates = (array)($_POST['rate'] ?? []); $picks = (array)($_POST['pick'] ?? []);
    $wantNew = array_filter($picks, fn($p) => $p === 'new');
    if ($wantNew) require_perm('items.add');
    $items = [];
    $pdo = db(); $pdo->beginTransaction();
    try {
        foreach ($names as $i => $nm) {
            $nm = trim(mb_substr((string)$nm, 0, 190)); $qty = (float)($qtys[$i] ?? 0); $rate = (float)($rates[$i] ?? 0); $pick = (string)($picks[$i] ?? '');
            if ($nm === '' || $qty <= 0 || $pick === 'skip') continue;
            if ($pick === 'new') {
                [$clean, $brand] = in_clean(['name' => $nm, 'brand' => '', 'model' => '']);
                $clean = $clean !== '' ? $clean : $nm;
                $model = preg_match('/\(([^()]*\d[^()]*)\)\s*$/', $clean, $m) ? trim(preg_replace('/,.*$/', '', $m[1])) : '';
                $mk = []; $mv = []; $path = category_plan_for(['name' => $clean]);
                // a new item waits off the website until its selling price is set
                q("INSERT INTO items (name, category_id, brand, model, unit, tax_rate, purchase_price, selling_price, item_type, is_active, show_on_website, serial_tracked)
                   VALUES (?,?,?,?, 'PCS', 18, ?, 0, 'product', 1, 0, 0)", [$clean, $path ? category_plan_cat_id($path, $mk, $mv) : null, $brand ?: null, $model ?: null, $rate]);
                $id = (int)insert_id(); $label = $clean;
                log_activity('item_add', "#$id $clean (from pasted purchase bill)");
            } else {
                $it = row('SELECT id, name FROM items WHERE id = ? AND is_active = 1', [(int)$pick]);
                if (!$it) continue;
                $id = (int)$it['id']; $label = $it['name'];
            }
            $items[] = ['id' => $id, 'name' => $label, 'price' => number_format($rate, 2, '.', ''), 'tax' => 0, 'qty' => $qty];
        }
        $pdo->commit();
    } catch (Exception $e) { $pdo->rollBack(); flash('Could not prepare the bill: ' . $e->getMessage(), 'error'); redirect('purchase_paste.php'); }
    $page_title = 'Paste Bill Lines'; include __DIR__ . '/includes/header.php'; ?>
<div class="card"><p>Opening the purchase form with <?= count($items) ?> lines…</p></div>
<script>sessionStorage.setItem('reorderItems', <?= json_encode(json_encode($items, JSON_UNESCAPED_UNICODE)) ?>); location = 'purchases.php?action=new&reorder=1';</script>
<?php include __DIR__ . '/includes/footer.php'; exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'preview') {
    foreach (array_slice(pp_parse(post('lines')), 0, 150) as [$nm, $qty, $rate]) { [$m, $exact] = pp_matches($nm); $rows[] = compact('nm', 'qty', 'rate', 'm', 'exact'); }
    if (!$rows) flash('No line could be read. Write one item per line: Name | Qty | Rate', 'error');
}

$page_title = 'Paste Bill Lines';
include __DIR__ . '/includes/header.php';
?>
<div class="card">
  <h2>📋 Paste Bill Lines</h2>
  <p class="muted mb">One item per line: <b>Name | Qty | Rate</b> — e.g. <code>MASTER 32GB USB Flash Drive | 3 | 480</code>. Existing items are matched (same name, model number, or words); the rest can be created with the name you wrote. Nothing is saved until you save the purchase.</p>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="do" value="preview">
    <textarea name="lines" rows="10" style="width:100%;font-family:monospace" placeholder="ERD 65W USB Type-C Cotton Charging Cable (UC332) | 5 | 90&#10;MASTER 32GB USB Flash Drive | 3 | 480"><?= e(post('lines')) ?></textarea>
    <button class="btn mt" type="submit">🔍 Check lines</button>
  </form>
</div>
<?php if ($rows): $sum = array_sum(array_map(fn($r) => $r['qty'] * $r['rate'], $rows)); $newN = count(array_filter($rows, fn($r) => !$r['m'])); ?>
<form class="card" method="post"><?= csrf_field() ?><input type="hidden" name="do" value="make">
  <h2>Check the items (<?= count($rows) ?> lines · <?= rtrim(rtrim(number_format(array_sum(array_column($rows, 'qty')), 2), '0'), '.') ?> pcs · ₹<?= money($sum) ?>)</h2>
  <p class="muted"><?= count($rows) - $newN ?> found in your items · <b><?= $newN ?> new</b> (created with the name shown, off the website until you set a selling price). Change any choice before you continue.</p>
  <div class="table-wrap"><table class="rowlist"><thead><tr><th>#</th><th>Line on the bill</th><th class="num">Qty</th><th class="num">Rate ₹</th><th class="num">Amount ₹</th><th>Item in the software</th></tr></thead><tbody>
  <?php foreach ($rows as $i => $r): ?>
    <tr><td><?= $i + 1 ?></td><td><input name="name[]" value="<?= e($r['nm']) ?>" style="min-width:260px"></td>
      <td class="num"><input name="qty[]" value="<?= (float)$r['qty'] ?>" inputmode="decimal" style="width:70px"></td>
      <td class="num"><input name="rate[]" value="<?= (float)$r['rate'] ?>" inputmode="decimal" style="width:90px"></td>
      <td class="num"><?= money($r['qty'] * $r['rate']) ?></td>
      <td><select name="pick[]" style="min-width:240px">
        <?php foreach ($r['m'] as $j => $mm): ?><option value="<?= (int)$mm['id'] ?>" <?= $j === 0 ? 'selected' : '' ?>><?= $r['exact'] ? '✅ ' : '🔎 ' ?><?= e($mm['name']) ?></option><?php endforeach; ?>
        <?php if (can('items.add')): ?><option value="new" <?= !$r['m'] ? 'selected' : '' ?>>➕ Create new item with this name</option><?php endif; ?>
        <option value="skip">✖ Leave this line out</option>
      </select></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <p class="muted" style="font-size:12.5px">✅ same name · 🔎 a likely match (check it). Rates go on the bill as written; GST is 0 on the lines (change it on the next screen if the bill has GST).</p>
  <button class="btn mt" type="submit">🧾 Make purchase bill →</button>
</form>
<?php endif; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>
