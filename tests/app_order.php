<?php
// One real call to api.php, exactly as the phone app makes it, for test_api.php:
//   php tests/app_order.php worder|catalog <the shop's WhatsApp number>
// It prints the reply and every WhatsApp message that would have gone out.
// Its own process because the API ends with exit. Everything is inside a
// transaction that is rolled back, and the WhatsApp gateway is a stand-in.
if (PHP_SAPI !== 'cli') { http_response_code(403); die('CLI only'); }
define('AK_EARN_DRY_RUN', true);
require_once __DIR__ . '/../includes/init.php';
[, $route, $number] = $argv + [2 => ''];

foreach (['wa_provider_mode' => 'thirdparty', 'wa_api_url' => 'https://bulk.example.test/api.php', 'wa_session_id' => '9999900000', 'wa_api_key' => 'TESTKEY123',
          'wa_shop_number' => $number, 'wa_tpl_weborder' => ''] as $k => $v) setting($k, '', $v);   // for this process only; nothing is saved
$sent = [];
$GLOBALS['_wa_http_mock'] = function ($method, $url, $json) use (&$sent) { $sent[] = ['url' => $url, 'json' => $json]; return ['{"status":"success"}', 200]; };

db()->beginTransaction();
q("INSERT INTO items (name, selling_price, is_active, show_on_website) VALUES ('T-App Camera', 450, 1, 1)");
$body = json_encode(['name' => 'App Customer', 'mobile' => '9812345678', 'address' => '12 Street, Rajkot', 'pincode' => '360001', 'fulfil' => 'Home delivery',
                     'items' => [['item_id' => insert_id(), 'qty' => 2]]]);

/** php://input for this one call: the body the phone would have posted. */
class AppBody {
    public static $s = ''; public $context; private $at = 0;
    function stream_open($path) { return $path === 'php://input'; }
    function stream_read($n) { $x = substr(self::$s, $this->at, $n); $this->at += strlen($x); return $x; }
    function stream_eof() { return $this->at >= strlen(self::$s); }
    function stream_stat() { return []; }
}
AppBody::$s = $body;
$_GET = ['r' => $route];
$_SERVER['REQUEST_METHOD'] = $route === 'worder' ? 'POST' : 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
ob_start();
register_shutdown_function(function () use (&$sent) {
    $out = '';
    while (ob_get_level()) $out = ob_get_clean() . $out;
    if (db()->inTransaction()) db()->rollBack();
    echo '{"app_order":1,"code":', (int)http_response_code(), ',"sent":', json_encode($sent), ',"reply":', json_decode($out) === null ? json_encode($out) : $out, "}\n";
});
stream_wrapper_unregister('php');
stream_wrapper_register('php', 'AppBody');
require __DIR__ . '/../api.php';
