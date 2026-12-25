<?php
// /llms.txt - a plain summary of the shop for AI search tools, written from
// the live settings (address, phone, hours, categories, services) so it never
// disagrees with the website. Facts only; no instructions to AI systems.
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/seo.php';
require_once __DIR__ . '/includes/store_ui.php';

if (tenant_active() && setting('app_name', '') === '') { http_response_code(404); exit; }
header('Content-Type: text/plain; charset=UTF-8');
header('Cache-Control: public, max-age=3600');

$co = seo_company(); $app = setting('app_name', 'AK Computer');
$wa = wa_normalize_number(setting('wa_shop_number'));
$ph = trim((string)$co['phone']);
$L = [];
$L[] = '# ' . $app;
$L[] = '';
$L[] = '> Computer, laptop, CCTV, networking and printer shop in ' . shop_place() . ', with an online product catalogue, CCTV installation and repair services.';
$L[] = '';
if (trim((string)$co['address']) !== '') $L[] = '- Address: ' . $co['address'];
if (store_hours_text() !== '') $L[] = '- Opening hours: ' . store_hours_text();
if ($ph !== '' || $wa) $L[] = '- Phone: ' . ($ph !== '' ? $ph : '+' . $wa) . ($wa ? ' (WhatsApp +' . $wa . ')' : '');
if (!empty($co['email'])) $L[] = '- Email: ' . $co['email'];
if (seo_areas()) $L[] = '- Areas served: ' . implode(', ', array_merge([shop_city()], seo_areas()));
$L[] = '- Returns: ' . (store_return_days() > 0 ? 'within ' . store_return_days() . ' days of delivery if damaged, defective or not as billed' : 'faulty products reported within 48 hours')
     . '; not returnable: software and licence keys, ink, toner and cartridges, cable cut to length, specially ordered items (see the Shipping and returns page)';
$L[] = '- Delivery: ' . store_delivery_line();
$L[] = '';
$L[] = '## Catalogue';
$L[] = '';
$L[] = '- [All products and prices](' . base_url('catalog.php?view=all') . ')';
foreach (store_groups(store_items()) as $g) if (seo_slug($g['name']) !== '' && array_filter(store_items(), fn($i) => store_group($i) === $g['name'] && (float)$i['selling_price'] > 0 && !store_is_service($i))) $L[] = '- [' . str_replace(' | ', ' & ', $g['name']) . '](' . seo_cat_url($g['name']) . ')';
$L[] = '';
$L[] = '## Services';
$L[] = '';
foreach (seo_services() as $slug => $sv) $L[] = '- [' . $sv['name'] . '](' . seo_service_url($slug) . ')';
$L[] = '';
$L[] = '## Information';
$L[] = '';
$L[] = '- [About us and contact](' . base_url('about.php') . ')';
$L[] = '- [Buying guides](' . base_url('blog') . ')';
$L[] = '- [Shipping and returns](' . base_url('shipping_policy.php') . ')';
$L[] = '- [Privacy policy](' . base_url('privacy.php') . ')';
$L[] = '- [Terms and conditions](' . base_url('terms.php') . ')';
echo implode("\n", $L) . "\n";
