<?php
// The Migrate button on Settings. The updater itself lives in install/, a
// folder many servers close to the browser (403 Forbidden) - so this
// address, in the open root, runs it. Admin only.
if (function_exists('opcache_reset')) opcache_reset();   // before any app file loads (see install/migrate.php)
require_once __DIR__ . '/includes/init.php';
require_perm('settings.edit');
require __DIR__ . '/install/migrate.php';
