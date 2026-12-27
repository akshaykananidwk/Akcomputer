<?php
// Answers /<key>.txt with the IndexNow key (see includes/indexnow.php); anything else is a 404.
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/indexnow.php';
$k = (string)($_GET['k'] ?? '');
if (!preg_match('/^[a-f0-9]{32}$/', $k) || !hash_equals(indexnow_key(), $k)) { http_response_code(404); exit('Not found'); }
header('Content-Type: text/plain; charset=utf-8');
echo $k;
