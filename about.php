<?php
// Public About & Contact page: who runs the shop, where it is, when it is open,
// how to reach it. Every fact comes from Settings (Online Store -> Shop facts)
// and the company record - nothing here is typed by hand or invented.
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/seo.php';
require_once __DIR__ . '/includes/store_ui.php';

site_visit_track('about');
$c = store_ctx(); $co = $c['co']; $app = $c['app'];
$url = base_url('about.php');
$founded = (int)setting('store_founded', '');
$owner = trim((string)setting('store_owner', ''));
$about = trim((string)setting('store_about', ''));
$wa = $c['wa'];
$ph = trim((string)$co['phone']) ?: ($wa ? '+' . $wa : '');
$title = 'About ' . $app . ', ' . shop_place() . ' – Address, Hours & Contact';
if (mb_strlen($title) > 60) $title = 'About ' . $app . ' – Address, Hours & Contact';
$desc = seo_fit($app . ' is a computer, laptop and CCTV shop in ' . shop_place() . ($founded ? ' since ' . $founded : '') . '. Address, opening hours, phone, WhatsApp' . (!empty($co['gstin']) ? ', GSTIN' : '') . ' and the services we offer.', 158);

$ld = ['@context' => 'https://schema.org', '@type' => 'AboutPage', 'url' => $url, 'name' => $title, 'about' => ['@id' => seo_store_id()], 'isPartOf' => ['@id' => seo_site_id()]];
if ($owner !== '') $ld['mainEntity'] = ['@type' => 'Person', 'name' => $owner, 'worksFor' => ['@id' => seo_store_id()]];
store_head($title, $desc, $url, seo_jsonld($ld) . seo_localbusiness_jsonld() . seo_breadcrumbs([[$app, base_url('') . '/'], ['About us']]));
store_header('back', 'About us');
store_nav(store_groups(store_items())); ?>
<main class="sec" style="max-width:820px;display:grid;gap:12px">
  <div class="panel" style="font-size:15px;line-height:1.7">
    <h1 style="font-size:24px;margin-bottom:8px">About <?= e($app) ?>, <?= e(shop_place()) ?></h1>
    <p><?= e($app) ?> is a computer, laptop and CCTV shop in <?= e(shop_place()) ?><?= $founded ? ', serving customers since ' . $founded : '' ?>. We sell computers, laptop parts, printers, networking and CCTV products with the price and stock shown on this website, install CCTV cameras, and repair laptops, desktops and printers at our shop.</p>
    <?php if ($about !== ''): ?><?php foreach (preg_split('/\n\s*\n|\n/', $about) as $para): if (trim($para) === '') continue; ?><p style="margin-top:8px"><?= e(trim($para)) ?></p><?php endforeach; ?><?php endif; ?>
    <?php if ($owner !== '' && stripos($about, $owner) === false): ?><p><b>Run by:</b> <?= e($owner) ?></p><?php endif; ?>
    <?php if (seo_areas()): ?><p><b>Areas we serve:</b> <?= e(implode(', ', array_merge([shop_city()], seo_areas()))) ?>.</p><?php endif; ?>
  </div>

  <?= seo_visit_block() ?>

  <div class="panel" style="font-size:14px;line-height:1.7">
    <h2 style="font-size:17px;margin-bottom:6px">Business details</h2>
    <table class="spec"><tbody>
      <tr><th scope="row">Name</th><td><?= e($app) ?></td></tr>
      <?php if (trim((string)$co['address']) !== ''): ?><tr><th scope="row">Address</th><td><?= e($co['address']) ?><?= store_pincode() !== '' && strpos((string)$co['address'], store_pincode()) === false ? ' – ' . e(store_pincode()) : '' ?></td></tr><?php endif; ?>
      <?php if (store_hours_text() !== ''): ?><tr><th scope="row">Opening hours</th><td><?= e(store_hours_text()) ?></td></tr><?php endif; ?>
      <?php if ($ph !== ''): ?><tr><th scope="row">Phone</th><td><a href="tel:<?= e(phone_e164($ph)) ?>"><?= e($ph) ?></a></td></tr><?php endif; ?>
      <?php if ($wa): ?><tr><th scope="row">WhatsApp</th><td><a href="https://wa.me/<?= e($wa) ?>" target="_blank" rel="noopener">+<?= e($wa) ?></a></td></tr><?php endif; ?>
      <?php if (!empty($co['email'])): ?><tr><th scope="row">Email</th><td><a href="mailto:<?= e($co['email']) ?>"><?= e($co['email']) ?></a></td></tr><?php endif; ?>
      <?php if (!empty($co['gstin'])): ?><tr><th scope="row">GSTIN</th><td><?= e($co['gstin']) ?></td></tr><?php endif; ?>
      <?php if ($founded): ?><tr><th scope="row">Since</th><td><?= $founded ?></td></tr><?php endif; ?>
      <?php if (seo_same_as()): ?><tr><th scope="row">Find us on</th><td><?php foreach (seo_same_as() as $i => $sa): ?><?= $i ? ' · ' : '' ?><a href="<?= e($sa) ?>" target="_blank" rel="noopener me"><?= e(preg_match('/(^|\.)(share\.google|g\.page|g\.co|google\.[a-z.]+)$/', (string)parse_url($sa, PHP_URL_HOST)) ? 'Google Business Profile' : preg_replace('/^www\./', '', (string)parse_url($sa, PHP_URL_HOST))) ?></a><?php endforeach; ?></td></tr><?php endif; ?>
    </tbody></table>
  </div>

  <div class="panel" style="font-size:14px;line-height:1.7">
    <h2 style="font-size:17px;margin-bottom:6px">What we do</h2>
    <ul style="padding-left:20px">
      <?php foreach (seo_services() as $slug => $sv): ?><li><a href="<?= e(seo_service_url($slug)) ?>"><?= e($sv['name']) ?></a></li><?php endforeach; ?>
    </ul>
    <p style="margin-top:8px">Buying something? See <a href="<?= e(base_url('catalog.php?view=cats')) ?>">all categories</a>, our <a href="<?= e(base_url('blog')) ?>">buying guides</a> and the <a href="<?= e(base_url('shipping_policy.php')) ?>">shipping &amp; returns policy</a>.</p>
  </div>
</main>
<?php store_footer(); store_end('home');
