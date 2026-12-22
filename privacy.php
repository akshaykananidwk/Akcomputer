<?php
// Public Privacy Policy page - required by Meta (WhatsApp Cloud API app
// review / Live mode) and good practice for the storefront anyway.
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/seo.php';

$app_name = setting('app_name', 'AK Computer');
$co = seo_company();
$curl = base_url('privacy.php');
require_once __DIR__ . '/includes/store_track.php';
$trk = store_track_ids();
$adsBy = array_values(array_filter([$trk['aw'] !== '' ? 'Google Ads' : '', $trk['px'] !== '' ? 'Meta (Facebook / Instagram)' : '']));
$page = [
    ['Information We Collect',
     'When you order from our store, request a repair/service, or contact us, we collect the details needed to serve you: your name, mobile number, delivery address, and the products or services you purchase. If you create a customer or dealer account, we also keep your e-mail (if given), saved addresses, wishlist and order history; your password is stored only in encrypted (hashed) form. For security we record the IP address of login, OTP and form requests, to stop misuse and automated (bot) attacks.'],
    ['How We Use Your Information',
     'We use your information only to run our shop: preparing invoices and estimates, delivering orders, providing warranty and repair service, sending order/billing updates, one-time passwords (OTP) and payment receipts on WhatsApp or SMS, and payment collection. If you came to our store by an advertisement or a campaign link, its name and click number (utm_source, utm_medium, utm_campaign, gclid, fbclid) are saved with your order, so that we know which advertisement brought it. We may send occasional service messages such as payment reminders related to your own purchases.'],
    ['WhatsApp Messages',
     'With your consent (by sharing your WhatsApp number with us), we send transactional messages - invoices, receipts, order updates, OTPs and reminders - through the WhatsApp Business Platform (Meta) and/or authorised messaging providers. Message delivery is processed by Meta Platforms as per their own privacy policy. You may ask us to stop WhatsApp messages at any time.'],
    ['What We Never Do',
     'We do not sell, rent or trade your personal information to anyone. Your data is shared only with services strictly needed to operate (for example, our payment gateway for online payments or WhatsApp for message delivery), and only to the extent required' . ($trk['ga'] !== '' || $adsBy ? ' - and, only if you accept it on the cookie notice, for the measurement described under "Cookies" below' : '') . '.'],
    ['Data Security & Retention',
     'Your data is stored on secured servers with access limited to authorised staff. Billing records are retained as required by Indian tax law. You may request correction of your contact details at any time.'],
    ['Cookies & Similar Technology',
     'Essential: a session cookie keeps you logged in and protects our forms; your cart, wishlist, recently viewed items and cookie choice are kept in your own browser (local storage). Referral: if you arrive through a link shared by one of our referral partners, a cookie remembers that partner so they can be credited. '
     . ($trk['ga'] !== '' ? 'Analytics: only if you press "Accept" on the cookie notice, Google Analytics 4 measures how pages are used (with IP anonymisation). ' : '')
     . ($trk['ga'] !== '' || $adsBy ? 'If you press "Accept", the advertisement or campaign link you came by is also remembered on your device for 30 days. ' : '')
     . ($adsBy ? 'Advertising: only if you press "Accept", ' . implode(' and ', $adsBy) . ' set cookies and are told which products are viewed, added to the cart and ordered, and the amount, so that we know which of our ads bring orders. Your name, phone number and address are not part of this. ' : '')
     . (store_capi_ready() ? 'If you accepted and place an order, we also send Meta the products, the amount and a scrambled (SHA-256) form of your mobile number and e-mail, which Meta can match only with an account that already has them. ' : '')
     . ($trk['ga'] !== '' || $adsBy ? 'Pressing "Reject" keeps all of this off; you can clear your choice by clearing this site\'s data in your browser.' : 'We do not use analytics, advertising or tracking cookies.')],
    ['Your Rights',
     'Under India\'s Digital Personal Data Protection Act, 2023 you may ask us to see the personal data we hold about you, correct or update it, delete your account and data (except bills we must keep by law), or withdraw consent for messages. Logged-in customers can edit their profile and addresses themselves on the website; for anything else contact us below. We reply within 30 days.'],
    ['Children',
     'Our website and services are meant for adults. We do not knowingly collect data from children under 18 without a parent\'s involvement.'],
    ['Changes to This Policy',
     'If we change this policy, the new version is published on this page with its date.'],
    ['Contact / Grievance',
     'For any privacy question, correction or deletion request, contact us: ' . $app_name . ', ' . ($co['address'] ?: 'Dwarka, Gujarat') . ($co['phone'] ? ', Phone/WhatsApp: ' . $co['phone'] : '') . ($co['email'] ? ', Email: ' . $co['email'] : '') . '.'],
];
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Privacy Policy | <?= e($app_name) ?>, Dwarka</title>
<meta name="description" content="Privacy Policy of <?= e($app_name) ?>, Dwarka, Gujarat — what customer information we collect, how it is used for billing and WhatsApp updates, and how to contact us.">
<link rel="canonical" href="<?= e($curl) ?>">
<meta property="og:type" content="website">
<meta property="og:title" content="Privacy Policy | <?= e($app_name) ?>">
<meta property="og:url" content="<?= e($curl) ?>">
<link rel="icon" href="<?= e(base_url('favicon.ico')) ?>" sizes="32x32"><link rel="icon" href="<?= e(base_url('assets/store-icon.svg')) ?>" type="image/svg+xml">
<meta property="og:image" content="<?= e(base_url('assets/og-image.png')) ?>"><meta name="twitter:card" content="summary_large_image">
<?= seo_public_css() ?>
</head>
<body>
<?= seo_public_header('Privacy Policy') ?>
<div class="crumbs"><a href="<?= e(base_url('catalog.php')) ?>">Store</a> › Privacy Policy</div>
<div class="swrap">
  <div class="scard">
    <h1>🔒 Privacy Policy</h1>
    <p class="muted">Last updated: 22 December 2026 · <?= e($app_name) ?> ("we", "our shop") — Dwarka, Gujarat, India</p>
    <p>This policy explains what information we collect from our customers and website visitors, and how we use and protect it. By using our website (shop.akdwk.in), ordering from us, or messaging us on WhatsApp, you agree to this policy.</p>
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
