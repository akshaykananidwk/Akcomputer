<?php
// The captcha picture for a public form (includes/captcha.php). Public: it
// shows a fresh random code for this visitor's session and nothing else.
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/captcha.php';
$f = preg_replace('/[^a-z_]/', '', (string)get('f'));
if ($f === '' || !captcha_gd() || !api_rate_ok('captcha:' . client_ip(), 120, 600)) { http_response_code($f === '' ? 400 : 429); exit; }
header('Content-Type: image/png');
header('Cache-Control: no-store, max-age=0');
header('X-Robots-Tag: noindex');
echo captcha_png(captcha_new($f));
