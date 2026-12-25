<?php
// Public blog: one buying guide per product on the website (/blog/{id}/slug),
// and the list of all guides (/blog). Content: includes/blog.php.
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/seo.php';
require_once __DIR__ . '/includes/store_ui.php';
require_once __DIR__ . '/includes/blog.php';
require_once __DIR__ . '/includes/guides.php';

$c = store_ctx(); $city = shop_city() ?: 'Dwarka'; $brandName = $c['app'] . ' ' . $city;
$all = array_values(array_filter(store_items(), fn($x) => $x['item_type'] !== 'service'));
$id = (int)get('id');
$gslug = seo_slug(get('g'));

// ---------- a general buying guide (/guide/{slug}) ----------
if ($gslug !== '') {
    $g = guides()[$gslug] ?? null;
    if (!$g) {
        http_response_code(404);
        store_head('Guide not available | ' . $c['app'], 'This guide is not available.', '', '', 'noindex');
        store_header('back', 'Not found');
        echo '<main class="sec" style="max-width:520px"><div class="panel empty">' . store_icon('search') . '<h3>This guide is not available</h3><a class="btn" href="' . e(blog_index_url()) . '">All guides</a></div></main>';
        store_footer(); store_end('home'); exit;
    }
    site_visit_track('guide');
    $url = guide_url($gslug);
    // our own products of this kind, with today's price (nothing here is typed by hand)
    $ours = array_slice(store_sort(array_values(array_filter($all, fn($x) => (float)$x['selling_price'] > 0 && preg_match($g['match'], ($x['cat_name'] ?? '') . ' ' . $x['name'])))), 0, 8);
    $cats = array_slice(array_keys(array_count_values(array_filter(array_map(fn($x) => (string)($x['cat_name'] ?? ''), $ours)))), 0, 6);
    $title = mb_strlen($g['title'] . ' | ' . $c['app']) <= 70 ? $g['title'] . ' | ' . $c['app'] : $g['title'];
    $ld = ['@context' => 'https://schema.org', '@type' => 'Article', 'headline' => mb_substr($g['h1'], 0, 110), 'description' => $g['desc'], 'url' => $url, 'mainEntityOfPage' => $url,
           'datePublished' => '2026-12-21T10:00:00+05:30', 'dateModified' => '2026-12-21T10:00:00+05:30',
           'author' => blog_author(), 'publisher' => seo_store_ref()];
    store_head($title, $g['desc'], $url, seo_jsonld($ld) . seo_localbusiness_jsonld() . seo_faq_jsonld($g['faq']) . seo_breadcrumbs([[$c['app'], base_url('') . '/'], ['Blog', blog_index_url()], [$g['h1']]]) . '<meta property="og:type" content="article">');
    store_header('back', 'Buying guide');
    store_nav(store_groups(store_items())); ?>
<main class="sec blog" style="max-width:820px">
  <p class="muted" style="font-size:13px"><a href="<?= e(blog_index_url()) ?>">Blog</a> › Guides</p>
  <h1><?= e($g['h1']) ?></h1>
  <p class="muted" style="font-size:13px">By <?= e(blog_author()['name']) ?>, <?= e($brandName) ?> · 21 December 2026</p>
  <p class="lead"><?= e($g['intro']) ?></p>
  <?php foreach ($g['sections'] as [$h, $paras, $ul, $tbl]): ?>
  <h2><?= e($h) ?></h2>
  <?php foreach ($paras as $x): ?><p><?= e($x) ?></p><?php endforeach; ?>
  <?php if ($ul): ?><ul><?php foreach ($ul as $x): ?><li><?= e($x) ?></li><?php endforeach; ?></ul><?php endif; ?>
  <?php if ($tbl): ?><table class="spec"><tbody><?php foreach ($tbl as [$k, $v]): ?><tr><th scope="row"><?= e($k) ?></th><td><?= e($v) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
  <?php endforeach; ?>
  <?php if ($ours): ?>
  <h2>At <?= e($brandName) ?>: prices today</h2>
  <table class="spec cmp"><tbody><?php foreach ($ours as $x): ?><tr><th scope="row"><a href="<?= e(seo_product_url($x)) ?>"><?= e(blog_short($x['name'])) ?></a></th><td>₹<?= money(dealer_price($x['selling_price'], $c['pct'])) ?></td></tr><?php endforeach; ?></tbody></table>
  <?php if ($cats): ?><div class="chips" style="flex-wrap:wrap;margin-top:10px"><?php foreach ($cats as $cn): if (seo_slug($cn) === '') continue; ?><a class="chip" href="<?= e(seo_cat_url($cn)) ?>">All <?= e($cn) ?> →</a><?php endforeach; ?></div><?php endif; ?>
  <?php endif; ?>
  <h2>Frequently asked questions</h2>
  <?php foreach ($g['faq'] as $q => $a): ?><details class="panel faq" style="padding:0 16px;margin-bottom:8px"><summary><?= e($q) ?></summary><p style="padding-bottom:12px"><?= e($a) ?></p></details><?php endforeach; ?>
  <?php if ($c['wa']): ?><p style="margin-top:18px"><a class="btn wa block" href="https://wa.me/<?= e($c['wa']) ?>?text=<?= rawurlencode('Hello! I read your guide: ' . $g['h1'] . ' - I need help choosing.') ?>" target="_blank" rel="noopener"><?= store_icon('wa') ?> Not sure which one? Ask us on WhatsApp</a></p><?php endif; ?>
  <h2>More guides</h2>
  <ul><?php foreach (guides() as $os => $og): if ($os !== $gslug): ?><li><a href="<?= e(guide_url($os)) ?>"><?= e($og['h1']) ?></a></li><?php endif; endforeach; ?></ul>
</main>
<?php store_footer(); store_end('home'); exit;
}

$blogIdx = setting('store_blog_index', '0') === '1';
if (!$id) {
    // ---------- the list of guides ----------
    if (!$blogIdx) $all = [];   // automatic per-product guides are switched off: the list shows the written guides only
    $q = trim((string)get('q'));
    $list = $q !== '' ? store_search($all, $q) : $all;
    $per = 24; $pages = max(1, (int)ceil(count($list) / $per)); $page = min(max(1, (int)get('page', 1)), $pages);
    $show = array_slice($list, ($page - 1) * $per, $per);
    $canon = blog_index_url() . ($page > 1 ? '?page=' . $page : '');
    $bhead = seo_localbusiness_jsonld() . seo_breadcrumbs([[$c['app'], base_url('') . '/'], ['Blog']])
           . seo_jsonld(['@context' => 'https://schema.org', '@type' => 'ItemList', 'name' => 'Buying guides', 'itemListElement' => array_values(array_map(fn($gs, $i) => ['@type' => 'ListItem', 'position' => $i + 1, 'url' => guide_url($gs)], array_keys(guides()), array_keys(array_keys(guides()))))]);
    store_head('Buying Guides & Blog | ' . $brandName, "Buying guides for CCTV cameras, DVR and NVR, hard disks, UPS, SSDs, toner and networking: how to choose, with prices and tips from a Dwarka shop.", $canon, $bhead, $q !== '' ? 'noindex, follow' : '');
    store_header('back', 'Blog');
    store_nav(store_groups(store_items())); ?>
<main class="sec" style="max-width:980px">
  <h1 style="font-size:24px;margin:6px 0 4px">Buying Guides</h1>
  <p class="muted" style="margin-bottom:12px">Honest guides from <?= e($brandName) ?> for every product we sell – price, specifications, uses and what to check before you buy.</p>
  <form method="get" action="<?= e(blog_index_url()) ?>" class="field" style="flex-direction:row;gap:8px"><input name="q" value="<?= e($q) ?>" placeholder="Search guides" style="flex:1" aria-label="Search guides"><button class="btn" type="submit">Search</button></form>
  <?php if ($q === '' && $page === 1): ?>
  <h2 style="font-size:18px;margin:14px 0 8px">Guides: how to choose</h2>
  <div class="blist" style="margin-bottom:18px">
  <?php foreach (guides() as $gs => $gg): ?>
    <a class="panel bcard" href="<?= e(guide_url($gs)) ?>"><span class="ti"><?= store_icon('search') ?></span><span><small>Guide</small><b><?= e($gg['h1']) ?></b></span></a>
  <?php endforeach; ?>
  </div>
  <?php if ($all): ?><h2 style="font-size:18px;margin:14px 0 8px">Product guides</h2><?php endif; ?>
  <?php endif; ?>
  <div class="blist">
  <?php foreach ($show as $x): ?>
    <a class="panel bcard" href="<?= e(blog_url($x)) ?>"><span class="ti"><?php if ($x['photo']): ?><img src="<?= e(store_img($x['photo'], 160)) ?>" alt="" loading="lazy" width="64" height="64"><?php else: ?><?= store_icon(store_cat_icon($x['cat_name'] ?: 'box')) ?><?php endif; ?></span>
      <span><small><?= e($x['cat_name'] ?: store_group($x)) ?></small><b><?= e(blog_short($x['name'])) ?>: Price, Specs &amp; Buying Guide</b></span></a>
  <?php endforeach; ?>
  </div>
  <?php if (!$show && ($q !== '' || $blogIdx)): ?><div class="panel empty"><h3>No guide found</h3><a class="btn ghost" href="<?= e(blog_index_url()) ?>">All guides</a></div><?php endif; ?>
  <?php if ($pages > 1): ?><nav class="chips" style="justify-content:center;margin-top:16px" aria-label="Pages">
    <?php if ($page > 1): ?><a class="chip" rel="prev" href="<?= e(blog_index_url() . '?' . http_build_query(array_filter(['q' => $q, 'page' => $page - 1]))) ?>">‹ Previous</a><?php endif; ?>
    <span class="chip on"><?= $page ?> / <?= $pages ?></span>
    <?php if ($page < $pages): ?><a class="chip" rel="next" href="<?= e(blog_index_url() . '?' . http_build_query(array_filter(['q' => $q, 'page' => $page + 1]))) ?>">Next ›</a><?php endif; ?>
  </nav><?php endif; ?>
</main>
<?php store_footer(); store_end('home'); exit;
}

// ---------- one guide ----------
$it = null; foreach ($all as $x) if ((int)$x['id'] === $id) { $it = $x; break; }
if (!$it) {
    http_response_code(404);
    store_head('Guide not available | ' . $c['app'], 'This guide is not available.', '', '', 'noindex');
    store_header('back', 'Not found');
    echo '<main class="sec" style="max-width:520px"><div class="panel empty">' . store_icon('search') . '<h3>This guide is not available</h3><a class="btn" href="' . e(blog_index_url()) . '">All guides</a></div></main>';
    store_footer(); store_end('home'); exit;
}
// automatic per-product guides switched off (the default): the product page is the one page for that product
if (!$blogIdx && $_SERVER['REQUEST_METHOD'] === 'GET') { header('Location: ' . seo_product_url($it), true, 301); exit; }
if ($_SERVER['REQUEST_METHOD'] === 'GET' && preg_match('#/blog/\d+#', (string)($_SERVER['REQUEST_URI'] ?? ''))
    && rawurldecode((string)parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH)) !== (string)parse_url(blog_url($it), PHP_URL_PATH)) {
    header('Location: ' . blog_url($it), true, 301); exit;
}
$similar = array_slice(array_values(array_filter($all, fn($x) => (int)$x['id'] !== $id && $x['category_id'] && $x['category_id'] == $it['category_id'] && (float)$x['selling_price'] > 0)), 0, 6);
$p = blog_post($it, $similar);
$url = blog_url($it); $purl = seo_product_url($it);
$modTs = strtotime($it['updated_at'] ?? $it['created_at'] ?? 'now') ?: time();   // the one stored date: shown on the page and told to Google
$ld = ['@context' => 'https://schema.org', '@type' => 'BlogPosting', 'headline' => mb_substr($p['h1'], 0, 110), 'description' => $p['desc'], 'url' => $url,
       'mainEntityOfPage' => $url, 'datePublished' => date('c', strtotime($it['created_at'] ?? 'now')), 'dateModified' => date('c', $modTs),
       'author' => blog_author(), 'publisher' => seo_store_ref(),
       'about' => ['@type' => 'Thing', 'name' => $it['name'], 'url' => $purl]];
if ($it['photo']) $ld['image'] = [base_url($it['photo'])];
$head = seo_jsonld($ld) . seo_faq_jsonld($p['faq']) . seo_breadcrumbs([[$c['app'], base_url('') . '/'], ['Blog', blog_index_url()], [blog_short($it['name'])]])
      . ($it['photo'] ? '<meta property="og:image" content="' . e(base_url($it['photo'])) . '"><meta property="og:type" content="article">' : '');
// the automatic per-product guides repeat the product page: kept for visitors, out of Google's index unless the owner
// turns them on (Settings -> Online Store); a twin product (same name, other id) always points at the first one
$twin = 0; foreach ($all as $x) if ((int)$x['id'] < $id && blog_short($x['name']) === blog_short($it['name'])) { $twin = (int)$x['id']; break; }
$canonUrl = $url; if ($twin) foreach ($all as $x) if ((int)$x['id'] === $twin) { $canonUrl = blog_url($x); break; }
store_head($p['title'], $p['desc'], $blogIdx ? $canonUrl : $url, $head, $blogIdx ? '' : 'noindex, follow');   // never noindex together with a canonical to another page
store_header('back', 'Buying guide');
store_nav(store_groups(store_items()), store_group($it));
$dp = dealer_price($it['selling_price'], $c['pct']); ?>
<main class="sec blog" style="max-width:820px">
  <p class="muted" style="font-size:13px"><a href="<?= e(blog_index_url()) ?>">Blog</a> › <?= e($it['cat_name'] ?: store_group($it)) ?></p>
  <h1><?= e($p['h1']) ?></h1>
  <p class="muted" style="font-size:13px">By <?= e(blog_author()['name']) ?>, <?= e($brandName) ?> · Updated <time datetime="<?= date('Y-m-d', $modTs) ?>"><?= date('j F Y', $modTs) ?></time></p>
  <?php if ($it['photo']): ?><img class="bimg" src="<?= e(store_img($it['photo'], 800)) ?>" alt="<?= e($it['name']) ?>" width="800" height="600"><?php endif; ?>
  <p class="lead"><?= e($p['intro']) ?></p>
  <div class="panel bbuy"><span><b><?= e(blog_short($it['name'])) ?></b><br><span class="price">₹<?= money($dp) ?></span></span>
    <a class="btn" href="<?= e($purl) ?>">View product</a><?php if ($c['wa']): ?><a class="btn wa" href="https://wa.me/<?= e($c['wa']) ?>?text=<?= rawurlencode('Hello! I want: ' . $it['name'] . "\n" . $purl) ?>" target="_blank" rel="noopener"><?= store_icon('wa') ?>WhatsApp</a><?php endif; ?></div>
  <?php foreach ($p['sections'] as $sec): [$h, $paras] = $sec; $tbl = $sec[2] ?? null; $ul = $sec[3] ?? null; $cmp = $sec[4] ?? null; ?>
  <h2><?= e($h) ?></h2>
  <?php foreach ($paras as $x): ?><p><?= e($x) ?></p><?php endforeach; ?>
  <?php if ($tbl): ?><table class="spec"><tbody><?php foreach ($tbl as [$k, $v]): ?><tr><th scope="row"><?= e($k) ?></th><td><?= e($v) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
  <?php if ($ul): ?><ul><?php foreach ($ul as $x): ?><li><?= e($x) ?></li><?php endforeach; ?></ul><?php endif; ?>
  <?php if ($cmp): ?><table class="spec cmp"><tbody><?php foreach ($cmp as $x): ?><tr><th scope="row"><a href="<?= e(blog_url($x)) ?>"><?= e(blog_short($x['name'])) ?></a></th><td>₹<?= money(dealer_price($x['selling_price'], $c['pct'])) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
  <?php endforeach; ?>
  <?php $fit = array_slice(array_filter(guides(), fn($gg) => preg_match($gg['match'], ($it['cat_name'] ?? '') . ' ' . $it['name'])), 0, 3, true);
        if ($fit): ?><h2>Read also</h2><ul><?php foreach ($fit as $gs => $gg): ?><li><a href="<?= e(guide_url($gs)) ?>"><?= e($gg['h1']) ?></a></li><?php endforeach; ?></ul><?php endif; ?>
  <h2>Frequently asked questions</h2>
  <?php foreach ($p['faq'] as $q => $a): ?><details class="panel faq" style="padding:0 16px;margin-bottom:8px"><summary><?= e($q) ?></summary><p style="padding-bottom:12px"><?= e($a) ?></p></details><?php endforeach; ?>
  <p style="margin-top:18px"><a class="btn block" href="<?= e($purl) ?>">See price &amp; order <?= e(blog_short($it['name'])) ?></a></p>
</main>
<?php store_footer(); store_end('home');
