<?php
// Items master (3 prices, serial tracking, warranty months, website flag, photo)
require_once __DIR__ . '/includes/init.php';
require_perm('items.view');

$action = get('action', 'list');
$id = (int)get('id');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // --- kit / combo parts: what "A set of 4 cameras" is really made of.
    // The kit itself is never stocked - selling one takes its parts down -
    // so this is the list that makes that possible.
    if (post('do') === 'kit_add') {
        require_perm('items.edit');
        $kit = (int)post('kit_item_id');
        $part = (int)post('part_item_id');
        $qty = max(0.001, (float)post('part_qty'));
        // a kit inside itself would take its own stock down for ever
        if ($kit && $part && $kit !== $part) {
            q('INSERT INTO item_kit_parts (kit_item_id, part_item_id, qty) VALUES (?,?,?)
               ON DUPLICATE KEY UPDATE qty = VALUES(qty)', [$kit, $part, $qty]);
            log_activity('kit_part_add', "kit=$kit part=$part qty=$qty");
            flash('Part added to the kit.');
        } else {
            flash('Pick the part properly (a kit cannot be a part of itself).', 'error');
        }
        redirect('items.php?action=edit&id=' . $kit);
    }
    if (post('do') === 'kit_del') {
        require_perm('items.edit');
        q('DELETE FROM item_kit_parts WHERE id = ?', [(int)post('id')]);
        flash('Part removed.');
        redirect('items.php?action=edit&id=' . (int)post('kit_item_id'));
    }
    if (post('do') === 'save') {
        require_perm($id ? 'items.edit' : 'items.add');
        // a text longer than its column used to crash the save ("Data too long")
        foreach (item_text_limits() as $f => [$max, $label])
            if (mb_strlen(trim((string)post($f))) > $max) {
                flash($label . ' can be at most ' . $max . ' characters (this one is ' . mb_strlen(trim((string)post($f))) . '). Please shorten it.', 'error');
                redirect('items.php?action=' . ($id ? 'edit&id=' . $id : 'new'));
            }
        $photo = post('old_photo');
        $photoUploaded = false;
        if (!empty($_FILES['photo']['tmp_name'])) {
            $ext = strtolower(pathinfo($_FILES['photo']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) {
                up_dir();
                $photo = up_rel() . '/item_' . time() . '_' . rand(100, 999) . '.' . $ext;
                move_uploaded_file($_FILES['photo']['tmp_name'], __DIR__ . '/' . $photo);
                $photoUploaded = true;
            }
        }
        $data = [
            post('name'), (int)post('category_id') ?: null, post('brand'), post('model'), post('unit', 'PCS'),
            post('hsn'), (float)post('tax_rate'), (float)post('purchase_price'), (float)post('selling_price'),
            (float)post('b2b_price'), post('serial_tracked') ? 1 : 0, (float)post('margin_pct'),
            post('item_type') === 'service' ? 'service' : 'product', (int)post('warranty_months'),
            (float)post('min_stock'), post('show_on_website') ? 1 : 0, $photo, post('barcode'),
            post('is_active') ? 1 : 0, post('description'),
        ];
        $mrpIn = (float)post('mrp');
        // newer columns, each on its own so an older DB still saves the rest
        $saveExtra = function ($id) use ($mrpIn) {
            // the printed MRP - the website shows "% OFF" only from a real one
            try { q('UPDATE items SET mrp = ? WHERE id = ?', [$mrpIn > 0 ? $mrpIn : null, $id]); } catch (Exception $e) { /* before v101 */ }
            try { q('UPDATE items SET search_keywords = ? WHERE id = ?', [mb_substr(trim((string)post('search_keywords')), 0, 8000), $id]); } catch (Exception $e) { /* before v103 */ }
            try { q('UPDATE items SET specs = ? WHERE id = ?', [mb_substr(trim((string)post('specs')), 0, 8000), $id]); } catch (Exception $e) { /* before v105 */ }
            try { require_once __DIR__ . '/includes/item_content.php'; ic_refresh((int)$id); } catch (Throwable $e) { /* before v103 */ }
        };
        if ($id) {
            q('UPDATE items SET name=?, category_id=?, brand=?, model=?, unit=?, hsn=?, tax_rate=?, purchase_price=?,
               selling_price=?, b2b_price=?, serial_tracked=?, margin_pct=?, item_type=?, warranty_months=?, min_stock=?, show_on_website=?,
               photo=?, barcode=?, is_active=?, description=? WHERE id=?', array_merge($data, [$id]));
            $saveExtra($id);
            flash('Item updated.');
        } else {
            q('INSERT INTO items (name, category_id, brand, model, unit, hsn, tax_rate, purchase_price, selling_price,
               b2b_price, serial_tracked, margin_pct, item_type, warranty_months, min_stock, show_on_website, photo, barcode, is_active, description)
               VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', $data);
            $id = insert_id();
            $saveExtra($id);
            flash('Item added.');
            // no category picked -> AI files the new product right away (one
            // tiny call); any failure just leaves it uncategorized as before
            if (!$data[1]) {
                // the shop's own rules first (same tree as Arrange Categories, no AI call), the AI only if none fits
                try {
                    require_once __DIR__ . '/includes/category_plan.php';
                    if ($path = category_plan_for(['name' => post('name'), 'brand' => post('brand'), 'model' => post('model')])) {
                        $mk = []; $mv = []; q('UPDATE items SET category_id = ? WHERE id = ?', [category_plan_cat_id($path, $mk, $mv), $id]);
                        flash('Category: ' . str_replace(' > ', ' › ', $path)); $data[1] = 1;
                    }
                } catch (Exception $e) { /* item is saved fine */ }
            }
            if (!$data[1]) {
                try {
                    list($aiRows, ) = ai_categorize_apply([['id' => $id, 'name' => trim(post('name') . ' ' . post('brand') . ' ' . post('model'))]]);
                    if ($aiRows) flash('🤖 AI category applied: ' . $aiRows[0]['cat'] . ($aiRows[0]['sub'] !== '' ? ' › ' . $aiRows[0]['sub'] : ''));
                } catch (Exception $e) { /* pre-migrate DB / AI down - item is saved fine */ }
            }
        }
        // minimum-profit rule: selling never sits below purchase + margin
        // (item's own margin %, else the default % from Settings)
        $sellBefore = (float)val('SELECT selling_price FROM items WHERE id = ?', [$id]);
        enforce_min_margin($id);
        $sellAfter = (float)val('SELECT selling_price FROM items WHERE id = ?', [$id]);
        if ($sellAfter > $sellBefore + 0.005) {
            flash('Selling price Rs ' . money($sellBefore) . ' raised to Rs ' . money($sellAfter) . ' set — cost + ' . (0 + ((float)post('margin_pct') > 0 ? (float)post('margin_pct') : default_margin_pct())) . '% so the minimum profit is kept.', 'success');
        }
        // photo-upload work log: feeds Reports > Photo Upload Log (daily
        // counts + minutes-per-photo per staff member)
        if ($made = biz_item_save_extras($id)) flash("$made size/colour items made — each keeps its own stock.");
        if ($id) ak_earn_sync_item($id);   // AK Earn product list (website items only, sent after the page)
        if ($photoUploaded) log_activity('item_photo', $id . '|' . post('name'));
        log_activity('item_save', post('name'));
        redirect('items.php');
    }
    if (post('do') === 'cat_add' && can('items.add')) {
        q('INSERT INTO categories (name) VALUES (?)', [post('cat_name')]);
        flash('Category added.');
        redirect('items.php?action=' . e(post('back', 'list')));
    }
    if (post('do') === 'delete') {
        require_perm('items.delete');
        $iid = (int)post('id');
        // An item that lives on real bills is NOT silently erased: the owner
        // gets told exactly where it is linked and the item is deactivated
        // instead (history intact, item hidden everywhere). Only an unused
        // item deletes for real.
        $inSales = (int)val('SELECT COUNT(DISTINCT sale_id) FROM sale_items WHERE item_id = ?', [$iid]);
        $inPurch = (int)val('SELECT COUNT(DISTINCT purchase_id) FROM purchase_items WHERE item_id = ?', [$iid]);
        if ($inSales || $inPurch) {
            q('UPDATE items SET is_active = 0, show_on_website = 0 WHERE id = ?', [$iid]);
            flash("This item is linked to $inSales sale bills and $inPurch purchase bills — it has been made INACTIVE instead of deleted (the old bills stay safe). To bring it back, use Show Inactive, edit it and set it active.", 'error');
            log_activity('item_delete_blocked', "#$iid sales=$inSales purch=$inPurch -> deactivated");
        } else {
            $undo = undo_keep('item', ['items' => all('SELECT * FROM items WHERE id = ?', [$iid])]);
            q('DELETE FROM items WHERE id = ?', [$iid]);
            flash('Item deleted.', 'success', $undo);
            log_activity('item_delete', "#$iid");
        }
        ak_earn_sync_item($iid, true);   // AK Earn: no longer sold
        redirect('items.php' . (get('show') === 'all' ? '?show=all' : ''));
    }
    if (post('do') === 'toggle_web') {
        require_perm('items.edit');
        q('UPDATE items SET show_on_website = 1 - show_on_website WHERE id = ?', [(int)post('id')]);
        $on = val('SELECT show_on_website FROM items WHERE id = ?', [(int)post('id')]);
        flash($on ? 'Item will now show on the website ✔' : 'Item removed from the website.');
        ak_earn_sync_item((int)post('id'), true);   // AK Earn product list
        redirect('items.php');
    }
}

// categories with their parent name, so dropdowns read "CCTV › IP Camera"
// (pre-v47 DBs have no parent_id column - fall back to the flat list)
try {
    $cats = all('SELECT c.*, p.name parent_name FROM categories c LEFT JOIN categories p ON p.id = c.parent_id
                 ORDER BY COALESCE(p.name, c.name), (c.parent_id IS NOT NULL), c.name');
} catch (Exception $e) {
    $cats = all('SELECT *, NULL parent_name FROM categories ORDER BY name');
}
foreach ($cats as &$c) $c['label'] = ($c['parent_name'] ?? '') !== '' && $c['parent_name'] !== null ? $c['parent_name'] . ' › ' . $c['name'] : $c['name'];
unset($c);
$catLabel = array_column($cats, 'label', 'id');   // list shows "Security › HD DVR", not just "HD DVR"

if ($action === 'new' || $action === 'edit') {
    require_perm($action === 'new' ? 'items.add' : 'items.edit');
    $it = $id ? row('SELECT * FROM items WHERE id = ?', [$id]) : null;
    $page_title = $it ? 'Edit Item' : 'New Item';
    include __DIR__ . '/includes/header.php';
    ?>
    <div class="card">
      <h2><?= $page_title ?></h2>
      <form method="post" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="do" value="save">
        <input type="hidden" name="old_photo" value="<?= e($it['photo'] ?? '') ?>">
        <div class="form-row cols-2">
          <div><label>Item name *</label><input type="text" name="name" maxlength="255" value="<?= e($it['name'] ?? get('model', '')) ?>" required></div>
          <div><label>Category</label>
            <select name="category_id"><option value="">-- none --</option>
            <?php foreach ($cats as $c): ?><option value="<?= $c['id'] ?>" <?= ($it['category_id'] ?? '') == $c['id'] ? 'selected' : '' ?>><?= e($c['label']) ?></option><?php endforeach; ?>
            </select></div>
        </div>
        <div class="form-row cols-3">
          <div><label>Brand</label><input type="text" name="brand" maxlength="120" value="<?= e($it['brand'] ?? '') ?>"></div>
          <div><label>Model</label><input type="text" name="model" maxlength="120" value="<?= e($it['model'] ?? get('model', '')) ?>"></div>
          <div><label>Unit</label><input type="text" name="unit" maxlength="20" value="<?= e($it['unit'] ?? 'PCS') ?>"></div>
        </div>
        <div class="form-row cols-3">
          <div><label>Type</label>
            <select name="item_type" onchange="document.getElementById('marginBox').style.display=this.value==='service'?'none':''">
              <option value="product" <?= ($it['item_type'] ?? 'product') === 'product' ? 'selected' : '' ?>>Product</option>
              <option value="service" <?= ($it['item_type'] ?? '') === 'service' ? 'selected' : '' ?>>Service (no stock)</option>
            </select></div>
          <?php if (can('items.cost')): ?><div><label>Purchase Price</label><input type="number" step="any" name="purchase_price" id="f_pp" value="<?= e($it['purchase_price'] ?? '0') ?>" oninput="mCalc()"></div><?php else: ?><input type="hidden" name="purchase_price" value="<?= e($it['purchase_price'] ?? '0') ?>"><?php endif; ?>
          <div id="marginBox"><label>Margin % (fill this and Selling auto-calculates)</label><input type="number" step="any" name="margin_pct" id="f_mg" value="<?= e($it['margin_pct'] ?? '0') ?>" oninput="mCalc()"></div>
          <div><label>Selling Price (Retail)</label><input type="number" step="any" name="selling_price" id="f_sp" value="<?= e($it['selling_price'] ?? '0') ?>"></div>
          <div><label>MRP (printed, optional)</label><input type="number" step="any" min="0" name="mrp" value="<?= e(($it['mrp'] ?? null) > 0 ? $it['mrp'] : '') ?>" placeholder="Website shows the saving only if MRP is above the price"></div>
          <div><label>B2B Price</label><input type="number" step="any" name="b2b_price" value="<?= e($it['b2b_price'] ?? '0') ?>"></div>
        </div>
        <div class="form-row cols-4">
          <div><label>HSN Code</label><input type="text" name="hsn" maxlength="20" value="<?= e($it['hsn'] ?? '') ?>"></div>
          <div><label>GST %</label><input type="number" step="any" name="tax_rate" value="<?= e($it['tax_rate'] ?? setting('default_tax', '18')) ?>"></div>
          <div><label>Warranty (months)</label><input type="number" name="warranty_months" value="<?= e($it['warranty_months'] ?? '0') ?>"></div>
          <div><label>Min stock alert</label><input type="number" step="any" name="min_stock" value="<?= e($it['min_stock'] ?? '0') ?>"></div>
        </div>
        <div class="form-row cols-2">
          <div><label>Barcode</label><input type="text" name="barcode" maxlength="64" value="<?= e($it['barcode'] ?? '') ?>"></div>
          <div><label>Photo (for website)</label><input type="file" name="photo" accept="image/*" id="itPhoto">
            <div id="itPaste" tabindex="0" style="margin-top:6px;border:2px dashed var(--border,#ccd);border-radius:10px;padding:10px;text-align:center;cursor:pointer;font-size:13px;color:#667">
              <span id="itMsg">📋 Copy a photo, then press <b>Ctrl+V</b> here (or drag it in)</span><img id="itPrev" alt="" style="display:none;max-height:120px;margin:8px auto 0"></div>
            <script>
            (function () {   // pasted / dropped picture -> the Photo file box, so the normal Save uploads it
              var inp = document.getElementById('itPhoto'), box = document.getElementById('itPaste'), prev = document.getElementById('itPrev'), msg = document.getElementById('itMsg');
              var ext = {'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp'};
              function take(f) {
                if (!f || !ext[f.type]) { if (f) alert('Use a JPG, PNG or WEBP picture.'); return false; }
                var dt = new DataTransfer(); dt.items.add(new File([f], 'pasted_' + Date.now() + '.' + ext[f.type], {type: f.type}));
                inp.files = dt.files; prev.src = URL.createObjectURL(f); prev.style.display = 'block';
                msg.textContent = '✅ Photo ready — press Save'; return true;
              }
              function img(list) { for (var i = 0; i < (list || []).length; i++) if (list[i].kind === 'file' && list[i].type.indexOf('image/') === 0) return list[i].getAsFile(); return null; }
              // Ctrl+V anywhere on the item form (not while typing in a text box with plain text)
              document.addEventListener('paste', function (e) { var f = img(e.clipboardData && e.clipboardData.items); if (f && take(f)) e.preventDefault(); });
              box.addEventListener('click', function () { box.focus(); });
              box.addEventListener('dragover', function (e) { e.preventDefault(); });
              box.addEventListener('drop', function (e) { e.preventDefault(); take(e.dataTransfer.files[0]); });
              inp.addEventListener('change', function () { if (inp.files[0]) { prev.src = URL.createObjectURL(inp.files[0]); prev.style.display = 'block'; } });
            })();
            </script></div>
        </div>
        <?php if (biz_on('biz_box_units') || biz_on('biz_slabs')): ?>
        <div class="form-row cols-2">
          <?php if (biz_on('biz_box_units')): ?><div><label>Pieces in one box</label><input type="number" step="any" min="0" name="box_qty" value="<?= e($it['box_qty'] ?? '0') ?>"></div><?php endif; ?>
          <?php if (biz_on('biz_slabs')): $sl = $it ? biz_item_extras([$it['id']])[$it['id']]['slabs'] ?? [] : []; ?>
          <div><label>Price breaks <span class="muted">(from qty : price — e.g. 10:95, 50:90)</span></label>
            <input type="text" name="slabs" value="<?= e(implode(', ', array_map(fn($x) => +$x[0] . ':' . +$x[1], $sl))) ?>" placeholder="10:95, 50:90"></div><?php endif; ?>
        </div>
        <?php endif; ?>
        <?php if (biz_on('biz_variants') && empty($it['parent_id'])):
          $kids = $it ? all('SELECT id, variant FROM items WHERE parent_id = ? ORDER BY id', [$it['id']]) : []; ?>
        <div class="form-row cols-2">
          <div><label>Sizes <span class="muted">(comma separated)</span></label><input type="text" name="variant_sizes" placeholder="S, M, L, XL"></div>
          <div><label>Colours</label><input type="text" name="variant_colours" placeholder="Red, Blue, Black"></div>
        </div>
        <p class="muted" style="margin-top:-6px">Each size × colour becomes its own item with its own stock<?= $kids ? ' — already made: ' . e(implode(', ', array_column($kids, 'variant'))) : '' ?>.</p>
        <?php endif; ?>
        <div class="field"><label>Description (shows on the website; AI Auto-Fill can write this)</label>
          <textarea name="description" rows="3"><?= e($it['description'] ?? '') ?></textarea></div>
        <div class="field"><label>Specifications <span class="muted">(paste the table from the box / datasheet: "Resolution: 4MP" per line, or label and value on alternate lines — shows as the spec table and filters on the website)</span></label>
          <textarea name="specs" rows="4" placeholder="Model: CP-UNC-DA41L3C-LQ&#10;Resolution: 4MP (2688×1520)&#10;Lens: 3.6mm F1.6&#10;Power: 12V DC / PoE"><?= e($it['specs'] ?? '') ?></textarea></div>
        <div class="field"><label>Search words (customers' words for this product, comma separated — used by the website search)</label>
          <textarea name="search_keywords" rows="2" placeholder="e.g. cctv camera, cc camera, 2mp camera, સીસીટીવી કેમેરા"><?= e($it['search_keywords'] ?? '') ?></textarea></div>
        <div class="form-row cols-3">
          <label class="check-inline"><input type="checkbox" name="serial_tracked" value="1" <?= !empty($it['serial_tracked']) ? 'checked' : '' ?>> Serial number tracked</label>
          <label class="check-inline"><input type="checkbox" name="show_on_website" value="1" <?= !empty($it['show_on_website']) ? 'checked' : '' ?>> Show on website</label>
          <label class="check-inline"><input type="checkbox" name="is_active" value="1" <?= ($it === null || $it['is_active']) ? 'checked' : '' ?>> Active</label>
        </div>
        <script>function mCalc(){var pp=parseFloat(document.getElementById('f_pp').value)||0,mg=parseFloat(document.getElementById('f_mg').value)||0;if(mg>0)document.getElementById('f_sp').value=(pp*(1+mg/100)).toFixed(2);}</script>
        <button class="btn" type="submit">Save Item</button>
        <a class="btn btn-muted" href="items.php">Cancel</a>
      </form>
    </div>
    <?php if ($action === 'edit' && $it): $kparts = kit_parts($it['id']); ?>
    <div class="card">
      <h3>📦 Kit / set — what this item is made of</h3>
      <p class="muted">"A set of 4 cameras" sells as a single line, but stock comes off the parts inside it.
         Add a part here and this item becomes a kit — its own stock then stops counting and the parts count instead.</p>
      <?php if ($kparts): ?>
      <div class="table-wrap" style="box-shadow:none">
        <table class="table-sm">
          <thead><tr><th>Part</th><th class="num">How many in one kit</th><th class="num">Stock right now</th><th></th></tr></thead>
          <tbody>
          <?php foreach ($kparts as $kp): ?>
            <tr>
              <td><a href="item_view.php?id=<?= (int)$kp['part_item_id'] ?>"><?= e($kp['name']) ?></a></td>
              <td class="num"><?= 0 + $kp['qty'] ?></td>
              <td class="num"><?= 0 + (float)(val('SELECT COALESCE(SUM(qty),0) FROM stock WHERE item_id = ?', [(int)$kp['part_item_id']]) ?? 0) ?></td>
              <td><form method="post" style="display:inline"><?= csrf_field() ?>
                <input type="hidden" name="do" value="kit_del">
                <input type="hidden" name="kit_item_id" value="<?= (int)$it['id'] ?>">
                <input type="hidden" name="id" value="<?= (int)$kp['id'] ?>">
                <button class="btn btn-sm btn-danger" type="submit">✕</button></form></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
      <form method="post" class="form-row cols-3 mt">
        <?= csrf_field() ?>
        <input type="hidden" name="do" value="kit_add">
        <input type="hidden" name="kit_item_id" value="<?= (int)$it['id'] ?>">
        <div><label>Part</label>
          <select name="part_item_id" id="part_item_id" required>
            <option value="">-- choose --</option>
            <?php foreach (all("SELECT id, name FROM items WHERE is_active = 1 AND id <> ? AND item_type <> 'service' ORDER BY name", [$it['id']]) as $pi): ?>
            <option value="<?= (int)$pi['id'] ?>"><?= e($pi['name']) ?></option>
            <?php endforeach; ?>
          </select></div>
        <div><label>How many in one kit</label><input type="number" step="any" min="0.001" name="part_qty" value="1" required></div>
        <div style="align-self:end"><button class="btn btn-sm" type="submit">+ Add a part</button></div>
      </form>
      <script>SearchPick.init('part_item_id', 'Type an item name…');</script>
    </div>
    <?php endif; ?>
    <div class="card">
      <h3>Quick add category</h3>
      <form method="post" class="filterbar">
        <?= csrf_field() ?>
        <input type="hidden" name="do" value="cat_add">
        <input type="hidden" name="back" value="<?= e($action) ?>">
        <div><input type="text" name="cat_name" placeholder="Category name" required></div>
        <button class="btn btn-sm" type="submit">Add</button>
      </form>
    </div>
    <?php
    include __DIR__ . '/includes/footer.php';
    exit;
}

// ---- list (with proper filters: category / stock status / website / location) ----
$showAll = get('show') === 'all';
$fCat = (int)get('f_cat');
$fStock = get('f_stock');   // '', 'in', 'zero', 'neg', 'low'
$fWeb = get('f_web');       // '', 'on', 'off'
$fLoc = (int)get('f_loc');  // 0 = all locations, else stock AT that godown/shop
if (locked_location_id()) $fLoc = locked_location_id(); // godown/shop manager: own place only
$locsAll = all('SELECT id, name FROM locations WHERE is_active = 1' . (locked_location_id() ? ' AND id = ' . locked_location_id() : '') . ' ORDER BY name');
$w = [];
if (!$showAll) $w[] = 'i.is_active = 1';
if ($fCat) $w[] = 'i.category_id = ' . $fCat;
if ($fWeb === 'on') $w[] = 'i.show_on_website = 1';
if ($fWeb === 'off') $w[] = 'i.show_on_website = 0';
// photo filter: items still waiting for a photo (the online store shows a blank card for them)
$fPhoto = get('f_photo');   // '', 'none'
if ($fPhoto === 'none') $w[] = "COALESCE(i.photo, '') = ''";
// with a location picked, the Stock column and the stock filters both work
// on THAT location's quantity - "ગોડાઉનin What પડ્યું છે" in one tap
$stockExpr = $fLoc ? 'COALESCE(SUM(CASE WHEN s.location_id = ' . $fLoc . ' THEN s.qty END),0)' : 'COALESCE(SUM(s.qty),0)';
$having = '';
if ($fStock === 'in') $having = 'HAVING total_stock > 0';
if ($fStock === 'zero') $having = 'HAVING total_stock = 0';
if ($fStock === 'neg') $having = 'HAVING total_stock < 0';
if ($fStock === 'low') $having = 'HAVING i.min_stock > 0 AND total_stock < i.min_stock';
// The search runs HERE, in the database, not over a table already drawn in
// the browser. A shop with a few thousand items was sending every one of
// them - photo, two forms and all - to the phone at once: megabytes of page
// that took many seconds to open and froze on every key typed in Search.
// Now one page of matches is sent, and the search box asks for the rest.
$qs = trim((string)get('q'));
$wa = [];
foreach (array_slice(preg_split('/\s+/', $qs, -1, PREG_SPLIT_NO_EMPTY), 0, 8) as $wd) {
    // word-wise, any order: "ultra curved" finds "Ultra HD ... Curved Display"
    $w[] = "CONCAT_WS(' ', i.name, i.brand, i.model, i.barcode, i.hsn, i.variant, c.name) LIKE ?";
    $wa[] = '%' . addcslashes($wd, '%_\\') . '%';
}
$fromSql = 'FROM items i
              LEFT JOIN categories c ON c.id = i.category_id
              LEFT JOIN stock s ON s.item_id = i.id
              ' . ($w ? 'WHERE ' . implode(' AND ', $w) : '') . '
              GROUP BY i.id ' . $having;
$nAll = (int)val('SELECT COUNT(*) FROM (SELECT i.id, i.min_stock, ' . $stockExpr . ' AS total_stock ' . $fromSql . ') x', $wa);
// items per page: 10 / 20 / 50 / 100 / 500 / all - the choice is remembered for this login (default 20)
$perOpts = ['10' => '10', '20' => '20', '50' => '50', '100' => '100', '500' => '500', 'all' => 'All'];
if (isset($perOpts[(string)get('per')])) $_SESSION['items_per'] = (string)get('per');
$perSel = $_SESSION['items_per'] ?? '20';
$per = $perSel === 'all' ? max(1, min($nAll, 5000)) : (int)$perSel;
$pages = max(1, (int)ceil($nAll / $per));
$page = min(max(1, (int)get('p', 1)), $pages);
$items = all('SELECT i.*, c.name AS cat_name, ' . $stockExpr . ' AS total_stock
              ' . $fromSql . '
              ORDER BY (i.item_type = \'service\' OR ' . $stockExpr . ' > 0) DESC, i.name'
              . ' LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per), $wa);
// per-location split shown under every stock figure (all-locations view) -
// only for the items on this page, not the whole stock table
$locSplit = [];
if (count($locsAll) > 1 && $items) {
    $ids = implode(',', array_map('intval', array_column($items, 'id')));
    foreach (all("SELECT s.item_id, l.name loc, s.qty FROM stock s JOIN locations l ON l.id = s.location_id WHERE s.qty <> 0 AND s.item_id IN ($ids)") as $ls) {
        $locSplit[$ls['item_id']][] = $ls['loc'] . ': ' . (float)$ls['qty'];
    }
}
// a link to this same list with some filters changed (paging keeps the search)
$keep = function (array $over = []) {
    $g = array_merge($_GET, $over);
    unset($g['part']);
    $g = array_filter($g, fn($v) => $v !== '' && $v !== null);
    return 'items.php' . ($g ? '?' . http_build_query($g) : '');
};
$fLocName = $fLoc ? (string)val('SELECT name FROM locations WHERE id = ?', [$fLoc]) : '';
?>
<?php
// the list itself - drawn into the page, and on its own for the search box
$renderList = function () use ($items, $nAll, $qs, $page, $pages, $per, $fLoc, $fLocName, $locSplit, $keep) { ?>
<div class="list-count"><?= $nAll ?> items<?= $qs !== '' ? ' for “' . e($qs) . '”' : '' ?><?= $pages > 1 ? ' · showing ' . (($page - 1) * $per + 1) . '–' . min($nAll, $page * $per) : '' ?><?= $fLocName ? ' · 📍 Stock @ <strong>' . e($fLocName) . '</strong>' : '' ?></div>
<div class="table-wrap">
<table id="itemTable">
  <thead><tr><th>Item</th><th>Category</th><?php if (can('items.cost')): ?><th class="num">Purchase</th><?php endif; ?><th class="num">Retail</th><th class="num">B2B</th><th class="num">Stock</th><th>Flags</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($items as $it): ?>
    <tr>
      <td>
        <?php if ($it['photo']): ?><img src="<?= e($it['photo']) ?>" class="photo-thumb" alt="" loading="lazy" decoding="async" width="44" height="44"> <?php endif; ?>
        <a href="item_view.php?id=<?= $it['id'] ?>"><strong><?= e($it['name']) ?></strong></a>
        <?php if (!$it['is_active']): ?> <span class="badge badge-bad">INACTIVE</span><?php endif; ?>
        <?php if ($it['brand'] || $it['model']): ?><br><span class="muted"><?= e(trim($it['brand'] . ' ' . $it['model'])) ?></span><?php endif; ?>
      </td>
      <td><?= e($catLabel[$it['category_id']] ?? ($it['cat_name'] ?? '-')) ?></td>
      <?php if (can('items.cost')): ?><td class="num"><?= money($it['purchase_price']) ?></td><?php endif; ?>
      <td class="num"><?= money($it['selling_price']) ?></td>
      <td class="num"><?= money($it['b2b_price']) ?></td>
      <td class="num"><?php if ($it['item_type'] === 'service'): ?><span class="muted">-</span><?php else: ?>
        <?= (float)$it['total_stock'] ?> <?= e($it['unit']) ?>
        <?php if (!$fLoc && !empty($locSplit[$it['id']]) && count($locSplit[$it['id']]) > 0): ?>
        <br><small class="muted"><?= e(implode(' · ', $locSplit[$it['id']])) ?></small>
        <?php endif; ?>
      <?php endif; ?></td>
      <td>
        <?php if ($it['serial_tracked']): ?><span class="badge badge-info">SN</span><?php endif; ?>
        <?php if ($it['item_type'] !== 'service' && $it['min_stock'] > 0 && $it['total_stock'] < $it['min_stock']): ?><span class="badge badge-bad">LOW</span><?php endif; ?>
      </td>
      <td style="white-space:nowrap">
        <?php if (can('items.edit')): ?>
        <form method="post" style="display:inline"><?= csrf_field() ?>
          <input type="hidden" name="do" value="toggle_web"><input type="hidden" name="id" value="<?= $it['id'] ?>">
          <button class="btn btn-sm <?= $it['show_on_website'] ? 'btn-success' : 'btn-muted' ?>" type="submit" title="Toggle on the website">🌐 <?= $it['show_on_website'] ? 'ON' : 'OFF' ?></button>
        </form>
        <a class="btn btn-sm btn-outline" href="items.php?action=edit&id=<?= $it['id'] ?>">Edit</a>
        <?php elseif ($it['show_on_website']): ?><span class="badge badge-ok">WEB</span><?php endif; ?>
        <?php if (can('items.delete')): ?>
        <form method="post" style="display:inline" onsubmit="return confirm('Delete this item? If it has transaction history, it will just be made inactive.')">
          <?= csrf_field() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="id" value="<?= $it['id'] ?>">
          <button class="btn btn-sm btn-danger" type="submit">✕</button>
        </form>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php if (!$items): ?><p class="muted" style="padding:14px">No items match<?= $qs !== '' ? ' “' . e($qs) . '”' : '' ?>.</p><?php endif; ?>
<?php if ($pages > 1): ?>
<div class="page-actions no-print" style="justify-content:center;margin-top:10px">
  <?php if ($page > 1): ?><a class="btn btn-sm btn-outline" href="<?= e($keep(['p' => $page - 1])) ?>">‹ Previous</a><?php endif; ?>
  <span class="muted" style="align-self:center">Page <?= $page ?> of <?= $pages ?></span>
  <?php if ($page < $pages): ?><a class="btn btn-sm btn-outline" href="<?= e($keep(['p' => $page + 1])) ?>">Next ›</a><?php endif; ?>
</div>
<?php endif; ?>
<?php };
if (get('part') === '1') { $renderList(); exit; }
$page_title = 'Items';
include __DIR__ . '/includes/header.php';
?>
<div class="page-actions">
  <?php if (can('items.add')): ?><a class="btn" href="items.php?action=new">+ New Item</a><?php endif; ?>
  <?php if (can('items.edit')): ?><a class="btn btn-outline" href="categories_arrange.php">🗂 Arrange Categories</a><a class="btn btn-outline" href="ai_categorize.php">🤖 AI Categories</a><a class="btn btn-outline" href="products_content.php">📝 Descriptions &amp; SEO</a><a class="btn btn-outline" href="category_seo.php">🗂 Category text</a><a class="btn btn-outline" href="item_names.php">🏷️ Clear Names</a><?php endif; ?>
  <a class="btn btn-outline" href="items.php<?= $showAll ? '' : '?show=all' ?>"><?= $showAll ? 'Show Active only' : 'Show Inactive too' ?></a>
</div>
<form method="get" class="filterbar no-print">
  <?php if ($showAll): ?><input type="hidden" name="show" value="all"><?php endif; ?>
  <div style="flex:1;min-width:170px"><input type="search" name="q" id="itemFilter" value="<?= e($qs) ?>" placeholder="🔍 Search items (name, brand, model, barcode)…" autocomplete="off"></div>
  <div><select name="f_cat" onchange="this.form.submit()">
    <option value="">All categories</option>
    <?php foreach ($cats as $c): ?><option value="<?= $c['id'] ?>" <?= $fCat == $c['id'] ? 'selected' : '' ?>><?= e($c['label']) ?></option><?php endforeach; ?>
  </select></div>
  <div><select name="f_stock" onchange="this.form.submit()">
    <option value="">All stock</option>
    <option value="in" <?= $fStock === 'in' ? 'selected' : '' ?>>In stock</option>
    <option value="zero" <?= $fStock === 'zero' ? 'selected' : '' ?>>Zero stock</option>
    <option value="neg" <?= $fStock === 'neg' ? 'selected' : '' ?>>Negative (minus)</option>
    <option value="low" <?= $fStock === 'low' ? 'selected' : '' ?>>Low stock</option>
  </select></div>
  <div><select name="f_loc" onchange="this.form.submit()">
    <option value="">📍 All locations</option>
    <?php foreach ($locsAll as $l): ?><option value="<?= $l['id'] ?>" <?= $fLoc == $l['id'] ? 'selected' : '' ?>><?= e($l['name']) ?></option><?php endforeach; ?>
  </select></div>
  <div><select name="f_web" onchange="this.form.submit()">
    <option value="">Website: all</option>
    <option value="on" <?= $fWeb === 'on' ? 'selected' : '' ?>>Website ON</option>
    <option value="off" <?= $fWeb === 'off' ? 'selected' : '' ?>>Website OFF</option>
  </select></div>
  <div><select name="f_photo" onchange="this.form.submit()">
    <option value="">Photo: all</option>
    <option value="none" <?= $fPhoto === 'none' ? 'selected' : '' ?>>📷 No photo</option>
  </select></div>
  <div><select name="per" onchange="this.form.submit()" title="Items per page">
    <?php foreach ($perOpts as $k => $lab): ?><option value="<?= $k ?>" <?= $perSel === $k ? 'selected' : '' ?>><?= $k === 'all' ? 'Show all' : $lab . ' per page' ?></option><?php endforeach; ?>
  </select></div>
</form>
<?php $noPhoto = (int)val("SELECT COUNT(*) FROM items WHERE is_active = 1 AND show_on_website = 1 AND COALESCE(photo, '') = ''");
if ($noPhoto && !($fPhoto === 'none' && $fWeb === 'on')): ?>
<div class="flash flash-warn no-print">📷 <strong><?= $noPhoto ?></strong> item(s) on the online store have no photo. <a href="items.php?f_web=on&amp;f_photo=none">Show them</a> and upload a photo (Edit → Photo), or let <a href="ai_enrich.php"><strong>🤖 AI Auto-Fill</strong></a> find the brand's official photos.</div>
<?php endif; ?>
<div id="itemList"><?php $renderList(); ?></div>
<script>
// Search as you type - the database finds the matches and sends back just
// that list, so the page never holds thousands of rows. A pause of a third
// of a second between keys sends one request, not one per letter; an older
// answer arriving late is thrown away so the list always matches the box.
(function () {
  var box = document.getElementById('itemFilter'), list = document.getElementById('itemList');
  if (!box || !list) return;
  var form = box.form, timer = null, seq = 0;
  function url(part) {
    var fd = new FormData(form), qs = [];
    fd.forEach(function (v, k) { if (v !== '') qs.push(encodeURIComponent(k) + '=' + encodeURIComponent(v)); });
    if (part) qs.push('part=1');
    return 'items.php' + (qs.length ? '?' + qs.join('&') : '');
  }
  function run() {
    var my = ++seq;
    list.style.opacity = '.55';
    fetch(url(true), { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (html) {
      if (my !== seq) return;
      list.innerHTML = html; list.style.opacity = '';
      try { history.replaceState(null, '', url(false)); } catch (e) {}
    }).catch(function () { list.style.opacity = ''; });
  }
  box.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(run, 300); });
  form.addEventListener('submit', function (ev) { if (document.activeElement === box) { ev.preventDefault(); clearTimeout(timer); run(); } });
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
