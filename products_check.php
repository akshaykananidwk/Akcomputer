<?php
// Items -> Products to Fix. The website products Google and customers have
// trouble with: a photo that is missing or below 500x500, no price, a barcode
// that is missing or not a real one. Read-only: each row opens the item.
require_once __DIR__ . '/includes/init.php';
require_perm('items.edit');
require_once __DIR__ . '/includes/google_feed.php';

$items = all("SELECT i.id, i.name, i.photo, i.barcode, i.selling_price, c.name cat_name FROM items i LEFT JOIN categories c ON c.id = i.category_id
              WHERE i.is_active = 1 AND i.show_on_website = 1 AND i.item_type <> 'service' ORDER BY i.name");
$faults = product_faults($items);
$tabs = ['photo' => ['📷 Photo', 'Google wants at least 500 × 500 pixels (from 31 January 2027). Put a bigger, clear photo; do not stretch the small one.'],
         'price' => ['💰 Price 0', 'These show no price on the website and are not sent to Google or AK Earn. Write the Selling Price (Retail).'],
         'barcode' => ['🏷️ Barcode', 'Type or scan only the number printed under the bars on the product box (8, 12, 13 or 14 digits). No number on the box? Leave it empty — never make one up: Google rejects a product with a wrong number. A code the shop made for its own labels (like AK000123) keeps working in billing; it is only not sent to Google.']];
$v = isset($tabs[get('v')]) ? get('v') : 'photo';
$page_title = 'Products to Fix';
include __DIR__ . '/includes/header.php';
?>
<div class="card">
  <h2>🛠️ Products to fix</h2>
  <p class="muted"><?= count($items) ?> products are on the website (service charges are not counted). Open one, correct it, save — it leaves this list by itself.</p>
  <div class="page-actions">
    <?php foreach ($tabs as $k => [$l]): ?><a class="btn btn-sm <?= $k === $v ? '' : 'btn-outline' ?>" href="products_check.php?v=<?= $k ?>"><?= $l ?> (<?= count($faults[$k]) ?>)</a><?php endforeach; ?>
  </div>
  <p class="mt"><?= $tabs[$v][1] ?></p>
  <?php if (!$faults[$v]): ?><p>✅ Nothing to fix here.</p><?php else: ?>
  <div class="table-wrap"><table>
    <tr><th>Photo</th><th>Product</th><th>What is wrong</th><th></th></tr>
    <?php foreach ($faults[$v] as [$it, $why]): $src = (string)$it['photo']; ?>
    <tr>
      <td><?php if ($src !== ''): ?><img src="<?= e(preg_match('~^https?://~', $src) ? $src : base_url(ltrim($src, '/'))) ?>" alt="" loading="lazy" width="56" height="56" style="object-fit:contain;border-radius:6px"><?php endif; ?></td>
      <td><strong><?= e($it['name']) ?></strong><br><span class="muted"><?= e($it['cat_name'] ?: 'No category') ?> · ID <?= (int)$it['id'] ?></span></td>
      <td><?= e($why) ?></td>
      <td><a class="btn btn-sm" href="items.php?action=edit&amp;id=<?= (int)$it['id'] ?>" target="_blank" rel="noopener">✏️ Fix</a></td>
    </tr>
    <?php endforeach; ?>
  </table></div>
  <?php endif; ?>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
