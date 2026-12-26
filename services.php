<?php
// Public service landing pages (/s/{slug}) - one real content page per local
// service keyword ("cctv installation dwarka", "laptop repair dwarka"...).
// Without ?s= it lists all services. Content lives in seo_services().
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/seo.php';

$app_name = setting('app_name', 'AK Computer');
$waShop = wa_normalize_number(setting('wa_shop_number'));
if (strlen($waShop) < 12) $waShop = '';
$co = seo_company();
$services = seo_services();
$slug = seo_slug(get('s'));
$sv = $slug !== '' ? ($services[$slug] ?? null) : null;
if ($slug !== '' && !$sv) { require_once __DIR__ . '/includes/store_ui.php'; store_404('Service'); }

site_visit_track('service');

$curl = $sv ? seo_service_url($slug) : base_url('services.php');
$title = $sv ? $sv['title'] : 'Computer, CCTV & IT Services in ' . shop_place() . ' | ' . $app_name;
if (mb_strlen($title) > 60) $title = $sv ? $sv['title'] : 'Computer, CCTV & IT Services in ' . shop_place();
$metaDesc = $sv ? $sv['desc'] : 'Computer and laptop repair, CCTV installation, networking, printer service, data recovery and AMC in ' . shop_place() . ' by ' . $app_name . '.';
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?></title>
<meta name="description" content="<?= e(mb_substr($metaDesc, 0, 300)) ?>">
<link rel="canonical" href="<?= e($curl) ?>">
<meta property="og:type" content="website">
<meta property="og:site_name" content="<?= e($app_name) ?>">
<meta property="og:title" content="<?= e($title) ?>">
<meta property="og:description" content="<?= e(mb_substr($metaDesc, 0, 200)) ?>">
<meta property="og:url" content="<?= e($curl) ?>">
<link rel="icon" href="<?= e(base_url('favicon.ico')) ?>" sizes="32x32"><link rel="icon" href="<?= e(base_url('assets/store-icon.svg')) ?>" type="image/svg+xml">
<meta property="og:image" content="<?= e(base_url('assets/og-image.png')) ?>"><meta name="twitter:card" content="summary_large_image">
<?= seo_public_css() ?>
<?= seo_localbusiness_jsonld() ?>
<?php if ($sv): $more = seo_service_more($slug); $allFaqs = $sv['faqs'] + $more['faqs']; ?>
<?= seo_jsonld([
    '@context' => 'https://schema.org', '@type' => 'Service', '@id' => $curl . '#service',
    'name' => $sv['name'] . ' in ' . shop_city(), 'serviceType' => $sv['name'], 'description' => $sv['desc'], 'url' => $curl,
    'areaServed' => seo_area_served(), 'provider' => ['@id' => seo_store_id()],
]) ?>
<?= seo_faq_jsonld($allFaqs) ?>
<?= seo_breadcrumbs([[$app_name, base_url('') . '/'], ['Services', base_url('services.php')], [$sv['name']]]) ?>
<?php else: ?>
<?= seo_breadcrumbs([[$app_name, base_url('') . '/'], ['Services']]) ?>
<?= seo_jsonld(['@context' => 'https://schema.org', '@type' => 'ItemList', 'name' => 'Services at ' . $app_name, 'itemListElement' => array_map(fn($k, $i) => ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $services[$k]['name'], 'url' => seo_service_url($k)], array_keys($services), array_keys(array_keys($services)))]) ?>
<?php endif; ?>
</head>
<body>
<?= seo_public_header('Services') ?>
<div class="crumbs"><a href="<?= e(store_home_url()) ?>">Home</a> › <?php if ($sv): ?><a href="<?= e(base_url('services.php')) ?>">Services</a> › <?= e($sv['name']) ?><?php else: ?>Services<?php endif; ?></div>

<div class="swrap">
<?php if ($sv): ?>
  <div class="scard">
    <h1><?= $sv['emoji'] ?> <?= e($sv['name']) ?> in <?= e(shop_place()) ?></h1>
    <?php foreach ($sv['paras'] as $p): ?><p><?= e($p) ?></p><?php endforeach; ?>
    <?php if (seo_areas()): ?><p><strong>Areas we serve:</strong> <?= e(implode(', ', array_merge([shop_city()], seo_areas()))) ?>.</p><?php endif; ?>
    <div class="chips" style="margin-top:14px">
      <?php foreach ($sv['points'] as $pt): ?><span style="cursor:default">✔ <?= e($pt) ?></span><?php endforeach; ?>
    </div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:16px">
      <?php if ($waShop): ?>
      <a class="btn btn-success" href="https://wa.me/<?= e($waShop) ?>?text=<?= rawurlencode('Hello! I would like to ask about ' . $sv['name'] . '.') ?>" rel="noopener">💬 Ask on WhatsApp</a>
      <?php endif; ?>
      <?php if ($co['phone']): ?><a class="btn btn-outline" href="tel:<?= e(preg_replace('/\D/', '', $co['phone'])) ?>">📞 <?= e($co['phone']) ?></a><?php endif; ?>
    </div>
  </div>
  <?php $svInfo = array_values(array_filter(array_map('trim', explode("\n", (string)setting('svc_info_' . $slug, ''))), 'strlen'));
    if ($svInfo): ?><div class="scard">
    <h2>Prices and time</h2>
    <table class="spec" style="width:100%;font-size:14.5px"><tbody>
    <?php foreach ($svInfo as $ln): [$k, $v] = array_pad(array_map('trim', explode(':', $ln, 2)), 2, ''); ?>
      <tr><?php if ($v !== ''): ?><th scope="row" style="text-align:left;padding:6px 8px 6px 0;font-weight:600"><?= e($k) ?></th><td style="padding:6px 0"><?= e($v) ?></td><?php else: ?><td colspan="2" style="padding:6px 0"><?= e($k) ?></td><?php endif; ?></tr>
    <?php endforeach; ?>
    </tbody></table>
    <p class="muted" style="font-size:13.5px;margin-top:6px">Approximate prices. The exact amount depends on the job, and you get it in writing before any work starts.</p>
  </div><?php endif; ?>
  <?php if ($more['steps']): ?><div class="scard">
    <h2>How it works</h2>
    <ol style="padding-left:20px;line-height:1.7"><?php foreach ($more['steps'] as $st): ?><li><?= e($st) ?></li><?php endforeach; ?></ol>
    <?php if ($more['send']): ?><h3 style="margin-top:12px;font-size:16px">What to send us on WhatsApp for a quote</h3>
    <ul style="padding-left:20px;line-height:1.7"><?php foreach ($more['send'] as $st): ?><li><?= e($st) ?></li><?php endforeach; ?></ul><?php endif; ?>
    <p class="muted" style="font-size:13.5px">Prices depend on the job: we always send a written quotation first, and the work starts only after you agree.</p>
  </div><?php endif; ?>
  <?php require_once __DIR__ . '/includes/guides.php'; $gl = array_intersect_key(guides(), array_flip($more['guides']));
    $relCats = $more['cats'] !== '' ? array_slice(array_values(array_filter(seo_cats(), fn($cc) => preg_match($more['cats'], $cc['name']) && seo_slug($cc['name']) !== '' && (float)$cc['pmax'] > 0)), 0, 8) : [];
    if ($gl || $relCats): ?><div class="scard">
    <h2>Products and guides</h2>
    <?php if ($relCats): ?><div class="chips"><?php foreach ($relCats as $cc): ?><a href="<?= e(seo_cat_url($cc['name'])) ?>"><?= e(str_replace(' | ', ' & ', $cc['name'])) ?> (<?= (int)$cc['n'] ?>)</a><?php endforeach; ?></div><?php endif; ?>
    <?php if ($gl): ?><ul style="padding-left:20px;line-height:1.7;margin-top:10px"><?php foreach ($gl as $gs => $gg): ?><li><a href="<?= e(guide_url($gs)) ?>"><?= e($gg['h1']) ?></a></li><?php endforeach; ?></ul><?php endif; ?>
  </div><?php endif; ?>
  <div class="scard faq">
    <h2>❓ Questions people ask</h2>
    <?php foreach ($allFaqs as $q => $a): ?>
    <details><summary><?= e($q) ?></summary><p><?= e($a) ?></p></details>
    <?php endforeach; ?>
  </div>
  <?= seo_visit_block() ?>
  <div class="scard">
    <h2>Other services</h2>
    <div class="chips">
      <?php foreach ($services as $s2 => $d2): if ($s2 === $slug) continue; ?>
      <a href="<?= e(seo_service_url($s2)) ?>"><?= $d2['emoji'] ?> <?= e($d2['name']) ?></a>
      <?php endforeach; ?>
    </div>
  </div>
<?php else: ?>
  <div class="scard">
    <h1>🛠️ Our Services — <?= e($app_name) ?>, <?= e(shop_place()) ?></h1>
    <p>Computers, laptops, CCTV, printers and all networking services in one place in <?= e(shop_place()) ?>. Click any service below for details.</p>
  </div>
  <?= seo_visit_block() ?>
  <div class="pgrid" style="grid-template-columns:repeat(auto-fill,minmax(240px,1fr))">
    <?php foreach ($services as $s2 => $d2): ?>
    <a class="pcard" href="<?= e(seo_service_url($s2)) ?>" style="padding:16px">
      <div style="font-size:34px"><?= $d2['emoji'] ?></div>
      <div class="pn" style="font-size:15px;margin-top:6px"><?= e($d2['name']) ?></div>
      <div class="muted" style="font-size:12.5px;margin-top:4px"><?= e(mb_substr($d2['desc'], 0, 90)) ?>…</div>
    </a>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
</div>
<?= seo_footer() ?>
<?= ak_earn_tag() /* AK Earn: ?ref= partner cookie + page view (public key only) */ ?>
</body>
</html>
