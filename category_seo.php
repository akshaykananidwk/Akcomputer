<?php
// Category page text for Google: the owner writes a few lines of buying advice for each category
// (what to look for, which brands, what fits what). Shown on /c/... above the questions, as written.
// Nothing is generated here - an empty box means the category page keeps its short standard text.
require_once __DIR__ . '/includes/init.php';
require_perm('items.edit');
require_once __DIR__ . '/includes/seo.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('do') === 'save') {
    $n = 0;
    foreach ((array)($_POST['intro'] ?? []) as $cid => $txt) {
        $cid = (int)$cid; if ($cid <= 0) continue;
        $txt = trim(str_replace("\r", '', strip_tags((string)$txt)));
        if (mb_strlen($txt) > 4000) $txt = mb_substr($txt, 0, 4000);
        if ($txt !== (string)setting('cat_intro_' . $cid, '')) { set_setting('cat_intro_' . $cid, $txt); $n++; }
    }
    foreach ((array)($_POST['svc'] ?? []) as $sl => $txt) {
        $sl = preg_replace('/[^a-z0-9-]/', '', (string)$sl); if ($sl === '' || !isset(seo_services()[$sl])) continue;
        $txt = trim(str_replace("\r", '', strip_tags((string)$txt)));
        if ($txt !== (string)setting('svc_info_' . $sl, '')) { set_setting('svc_info_' . $sl, mb_substr($txt, 0, 2000)); $n++; }
    }
    log_activity('category_seo_save', "$n category texts changed");
    flash("$n category texts saved.");
    redirect('category_seo.php');
}

// categories with products on the website, the biggest first
$cats = all("SELECT c.id, c.name, COUNT(i.id) n FROM categories c JOIN items i ON i.category_id = c.id AND i.is_active = 1 AND i.show_on_website = 1
             GROUP BY c.id, c.name ORDER BY n DESC, c.name");
$page_title = 'Website text for Google';
include __DIR__ . '/includes/header.php';
?>
<div class="card">
  <h2>📝 Website text: service prices and category pages</h2>
  <p class="muted">Write 3–6 lines of your own advice for each category page (for example: which camera for a shop or a home, which brands you keep,
    what to check before buying, what you fit and repair). Google ranks pages higher when they say something useful that other shops do not.
    Write only what is true for your shop. Leave a box empty to keep the short standard text. The biggest categories are at the top.</p>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="do" value="save">
    <h3 style="margin:6px 0">Service pages: prices and time</h3>
    <p class="muted">One line each, as <code>What: price or time</code> – for example <code>4 camera setup: ₹18,000 – ₹19,000</code>. Shown on the service page under "Prices and time". Empty = the box is not shown.</p>
    <?php foreach (seo_services() as $sl => $sv): ?>
      <div class="form-group" style="margin-bottom:12px"><label for="sv<?= e($sl) ?>"><b><?= e($sv['name']) ?></b> · <a href="<?= e(seo_service_url($sl)) ?>" target="_blank" rel="noopener">open page</a></label>
        <textarea id="sv<?= e($sl) ?>" name="svc[<?= e($sl) ?>]" rows="3" style="width:100%" maxlength="2000"><?= e((string)setting('svc_info_' . $sl, '')) ?></textarea></div>
    <?php endforeach; ?>
    <h3 style="margin:16px 0 6px">Category pages</h3>
    <?php foreach ($cats as $ct): $words = str_word_count((string)setting('cat_intro_' . $ct['id'], '')); ?>
      <div class="form-group" style="margin-bottom:14px">
        <label for="ci<?= (int)$ct['id'] ?>"><b><?= e($ct['name']) ?></b> <span class="muted">(<?= (int)$ct['n'] ?> products<?= $words ? ' · ' . $words . ' words written' : '' ?>)</span>
          <?php if (seo_slug($ct['name']) !== ''): ?> · <a href="<?= e(seo_cat_url($ct['name'])) ?>" target="_blank" rel="noopener">open page</a><?php endif; ?></label>
        <textarea id="ci<?= (int)$ct['id'] ?>" name="intro[<?= (int)$ct['id'] ?>]" rows="4" style="width:100%" maxlength="4000"><?= e((string)setting('cat_intro_' . $ct['id'], '')) ?></textarea>
      </div>
    <?php endforeach; ?>
    <button class="btn" type="submit">Save</button>
  </form>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
