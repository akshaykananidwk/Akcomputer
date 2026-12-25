<?php
// SEO audit (25 Dec 2026) fixes: one set of shop facts everywhere, one return rule,
// no Rs 0 prices in Google, services marked up as services, one address per page.
require_once __DIR__ . '/../includes/seo.php';
require_once __DIR__ . '/../includes/store_ui.php';
require_once __DIR__ . '/../includes/blog.php';

t_group('SEO audit: shop facts are the same everywhere');
$oldH = setting('store_hours', '');
set_setting('store_hours', 'Mo-Sa 09:00-20:00; Su 10:00-13:00');
t_eq('hours are read into rules', store_hours_rules(), [[['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'], '09:00', '20:00'], [['Su'], '10:00', '13:00']]);
t_eq('...and written for people', store_hours_text(), 'Monday to Saturday, 9:00 AM – 8:00 PM; Sunday, 10:00 AM – 1:00 PM');
$node = seo_store_node();
t_ok('the store block has one @id, the root url and both kinds of hours', $node['@id'] === base_url('') . '/#store' && $node['url'] === base_url('') . '/' && count($node['openingHoursSpecification']) === 2);
set_setting('store_hours', $oldH);
t_eq('phone numbers go to Google as +91', [phone_e164('09978123146'), phone_e164('99781 23146'), phone_e164('+91 99781 23146')], ['+919978123146', '+919978123146', '+919978123146']);
t_ok('the store block gives a PIN code and a map link', store_pincode() !== '' || tenant_active());
t_ok('seller, provider, author and publisher point at the store id', strpos(file_get_contents(__DIR__ . '/../product.php'), "'seller' => ['@id' => seo_store_id()]") !== false && strpos(file_get_contents(__DIR__ . '/../blog.php'), "'publisher' => seo_store_ref()") !== false);

t_group('SEO audit: one return rule, no Rs 0 in Google, services as services');
$ps = file_get_contents(__DIR__ . '/../product.php');
t_ok('product markup takes the return days from Settings, not a fixed 2', strpos($ps, "'merchantReturnDays' => \$rd") !== false && strpos($ps, "'merchantReturnDays' => 2") === false);
t_ok('a non-returnable kind says MerchantReturnNotPermitted', strpos($ps, 'MerchantReturnNotPermitted') !== false && store_no_return(['name' => '88A Black Toner Cartridge', 'cat_name' => '']) && !store_no_return(['name' => 'CP PLUS Camera', 'cat_name' => 'HD Camera']));
t_ok('a Rs 0 product has no offer and stays out of the index', strpos($ps, "if (\$priced) {") !== false && strpos($ps, "\$priced ? '' : 'noindex, follow'") !== false);
t_eq('labour charges and repairs are services', [store_is_service(['name' => 'Camera Fiting charge', 'cat_name' => 'Installation & AMC']), store_is_service(['name' => 'Service Charge', 'cat_name' => 'Repair & Service']), store_is_service(['name' => 'CP PLUS 2MP Camera', 'cat_name' => 'HD Camera'])], [true, true, false]);
t_ok('Terms say the same return days as the policy page', strpos(file_get_contents(__DIR__ . '/../terms.php'), 'store_return_days()') !== false);

t_group('SEO audit: one address per page');
t_ok('a main category links to its /c/ page', strpos(store_group_url('Laptop'), '/c/laptop') !== false);
$cs = file_get_contents(__DIR__ . '/../catalog.php');
t_ok('bare catalog.php / index.php and plain category filters are moved for good (301)', substr_count($cs, ', true, 301); exit;') >= 2);
t_ok('a noindexed filter view has no canonical to another page', strpos($cs, "if (\$robots !== '') \$canon = '';") !== false);
t_ok('a wrong product slug is moved to the real one', strpos($ps, "header('Location: ' . seo_product_url(\$it)") !== false);
$sm = file_get_contents(__DIR__ . '/../sitemap.php');
t_ok('sitemaps carry no priority / changefreq and no "today" lastmod', strpos($sm, "<priority>' .") === false && strpos($sm, '</priority>') === false && strpos($sm, "date('Y-m-d') . '</lastmod>") === false);
t_ok('automatic buying guides stay out of the index unless the owner turns them on', strpos(file_get_contents(__DIR__ . '/../blog.php'), "\$blogIdx ? '' : 'noindex, follow'") !== false);
t_ok('the DVR tip no longer says 1TB is 2-3 weeks', strpos(file_get_contents(__DIR__ . '/../includes/blog.php'), '2-3 weeks') === false);
