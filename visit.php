<?php
// A person's browser says "I am looking at a page" (sent by store.js after 2
// seconds on the page). Only these count as website visitors: scrapers that
// just download pages never send it. Public, tiny, rate-limited.
require_once __DIR__ . '/includes/init.php';
header('Cache-Control: no-store'); header('X-Robots-Tag: noindex');
$t = (string)($_POST['t'] ?? '');
$ok = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && empty($_POST['wd'])                     // wd = navigator.webdriver (automated browser)
    && (hash_equals(site_visit_token(), $t) || hash_equals(site_visit_token(date('Y-m-d', strtotime('-1 day'))), $t))
    && api_rate_ok('visit:' . client_ip(), 200, 3600);
if ($ok) site_visit_record((string)($_POST['v'] ?? ''));
http_response_code(204);
