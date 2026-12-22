<?php
// Public Shipping & Returns page - what Google Merchant Center asks every
// online shop to show. The numbers come from Settings → Online Store Design.
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/seo.php';
require_once __DIR__ . '/includes/store_order.php';

$app_name = setting('app_name', 'AK Computer');
$co = seo_company();
$curl = base_url('shipping_policy.php');
$city = shop_city() ?: 'our town';
$india = store_ship_india();
$charge = store_ship_charge();
$days = store_return_days();
$page = [
    ['Where we deliver',
     store_delivery_line($city)],
    ['Delivery charge',
     $india ? ($charge > 0 ? (($free = store_free_pins()) ? 'Home delivery is free for PIN code' . (count($free) > 1 ? 's ' : ' ') . implode(', ', $free) . '. For every other PIN code in India the' : 'For every PIN code in India the')
                         . ' courier charge is Rs ' . money($charge) . ' per order. It is added to the order total in the cart when you write the PIN code of the delivery address. Shop pickup is free.' : 'Courier delivery is free anywhere in India. Shop pickup is free too.')
            : 'Local delivery is arranged with you when the order is confirmed. Shop pickup is free.'],
    ['Order confirmation & dispatch',
     'Every website order is confirmed by our team on WhatsApp or a phone call before it is sent. In-stock products are normally handed to the courier within 1-2 working days of confirmation and payment. Products shown "on order" are procured first and we tell you the date.'],
    ['Delivery time',
     $india ? 'After dispatch the courier normally takes 3-8 working days, depending on your PIN code. We send the tracking link on WhatsApp. These timelines are estimates given by the courier company.'
            : 'Local orders are normally delivered within 1-2 working days of confirmation.'],
    ['Payment',
     (store_rzp_ready() ? 'You can pay on the website by card, UPI or net banking (Razorpay). ' : '') . 'UPI and bank transfer are accepted for courier orders; cash is accepted at the shop and for local delivery. The price confirmed on your bill is final.'],
    ['Returns',
     $days > 0 ? 'A product can be returned within ' . $days . ' days of delivery if it is damaged, defective or not what was billed. Tell us on WhatsApp with the bill and a photo or video of the problem. The product must come back unused, with its original box, accessories and bill.'
               : 'A product found damaged, defective or not as billed should be reported within 48 hours with the bill and original packaging.'],
    ['What cannot be returned',
     'Software and licence keys, consumables (ink, toner, cartridges), cables cut to length, specially-procured items, and products with physical damage, burn or liquid damage after delivery.'],
    ['Refund or replacement',
     'After the returned product reaches us and is checked, we replace it or refund the product price to the original payment method (UPI or bank) within 7 working days. A defect covered by the brand warranty after the return period is handled through the brand\'s authorised service.'],
    ['Damaged in transit',
     'Please record a video while opening the parcel. If the product arrives damaged, tell us within 48 hours with the video and we arrange a replacement or refund.'],
    ['Contact',
     $app_name . ', ' . ($co['address'] ?: 'Dwarka, Gujarat') . ($co['phone'] ? ', Phone/WhatsApp: ' . $co['phone'] : '') . ($co['email'] ? ', Email: ' . $co['email'] : '') . '.'],
];
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Shipping &amp; Returns | <?= e($app_name) ?>, Dwarka</title>
<meta name="description" content="Shipping &amp; Returns policy of <?= e($app_name) ?>, Dwarka, Gujarat — where we deliver, courier charge, delivery time, returns and refunds.">
<link rel="canonical" href="<?= e($curl) ?>">
<meta property="og:type" content="website">
<meta property="og:title" content="Shipping &amp; Returns | <?= e($app_name) ?>">
<meta property="og:url" content="<?= e($curl) ?>">
<link rel="icon" href="<?= e(base_url('favicon.ico')) ?>" sizes="32x32"><link rel="icon" href="<?= e(base_url('assets/store-icon.svg')) ?>" type="image/svg+xml">
<meta property="og:image" content="<?= e(base_url('assets/og-image.png')) ?>"><meta name="twitter:card" content="summary_large_image">
<?= seo_public_css() ?>
</head>
<body>
<?= seo_public_header('Shipping &amp; Returns') ?>
<div class="crumbs"><a href="<?= e(base_url('catalog.php')) ?>">Store</a> › Shipping &amp; Returns</div>
<div class="swrap">
  <div class="scard">
    <h1>🚚 Shipping &amp; Returns</h1>
    <p class="muted">Last updated: 22 December 2026 · <?= e($app_name) ?> — Dwarka, Gujarat, India</p>
    <p>This page tells how orders from our website (shop.akdwk.in) are delivered and how a return or refund works.</p>
    <?php foreach ($page as $i => [$h, $t]): ?>
    <h2 style="margin-top:18px"><?= ($i + 1) ?>. <?= e($h) ?></h2>
    <p><?= e($t) ?></p>
    <?php endforeach; ?>
  </div>
</div>
<?= seo_footer() ?>
<?= ak_earn_tag() /* AK Earn: ?ref= partner cookie + page view (public key only) */ ?>
</body>
</html>
