<?php
// The page for any address that does not exist on the website (.htaccess
// sends unknown paths here): the store's own 404, with search and the way back.
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/seo.php';
require_once __DIR__ . '/includes/store_ui.php';
store_404('Page');
