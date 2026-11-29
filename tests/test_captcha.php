<?php
// Captcha on the public forms: a script cannot log in, register or send OTPs.
require_once __DIR__ . '/../includes/captcha.php';

t_group('Captcha: right code once, wrong / old / reused / robot refused');
$set = function ($ans, $hp = '') { $_POST['captcha'] = $ans; $_POST['cap_hp'] = $hp; };
$code = captcha_new('t_form');
$set(captcha_gd() ? strtolower($code) : $code);
t_eq('the right code passes (small letters are fine)', captcha_error('t_form'), '');
t_ok('...but only once - the same code again is refused', captcha_error('t_form') !== '');
captcha_new('t_form'); $set('WRONG');
t_ok('a wrong code is refused', strpos(captcha_error('t_form'), 'wrong') !== false);
$code = captcha_new('t_form'); $_SESSION['captcha']['t_form']['t'] = time() - 3600; $set($code);
t_ok('a code older than 10 minutes is refused', strpos(captcha_error('t_form'), 'expired') !== false);
$code = captcha_new('t_form'); $set($code, 'http://spam');
t_ok('a robot that fills the hidden box is refused even with the right code', captcha_error('t_form') !== '');
t_ok('no code asked for (a script posting directly) is refused', captcha_error('never_shown') !== '');
if (captcha_gd()) { $png = captcha_png('AB3CD'); t_ok('the picture is a real PNG', substr($png, 0, 8) === "\x89PNG\r\n\x1a\n"); }
$_POST = [];

t_group('Captcha: on every public form, never on staff login');
$src = fn($f) => file_get_contents(__DIR__ . '/../' . $f);
$acct = $src('includes/store_account.php');
t_ok('customer register, login, code / forgot-password OTP and verify-mobile OTP', strpos($acct, "'sc_register' => ['sc_register'") !== false && strpos($acct, "'sc_otp_send' => ['sc_otp'") !== false
     && strpos($acct, "'sc_login' => ['sc_login'") !== false && strpos($acct, "'sc_verify_send' => ['sc_verify'") !== false && substr_count($acct, 'captcha_field(') >= 4);
t_ok('dealer login and dealer register', strpos($src('catalog.php'), "captcha_error('wlogin')") !== false && strpos($src('catalog.php'), "captcha_error('wregister')") !== false);
t_ok('staff forgot password, QR customer register, product reviews', strpos($src('forgot_password.php'), "captcha_error('forgot')") !== false
     && strpos($src('register.php'), "captcha_error('qr_register')") !== false && strpos($src('product.php'), "captcha_error('review')") !== false);
t_ok('staff login stays as it is (no captcha)', strpos($src('login.php'), 'captcha') === false);
