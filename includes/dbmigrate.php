<?php
// Shared DB migration runner - re-runs schema.sql + every install/upgrade_v*.sql,
// treating "already exists" errors as success. Used by both install/migrate.php
// (manual link) and the GitHub auto-updater (runs automatically after a pull).

// MySQL error codes that simply mean "this was already applied"
const ALREADY_APPLIED_CODES = [1050, 1060, 1061, 1062, 1091];

function dbmigrate_split_sql($sql) {
    $stmts = preg_split('/;\s*\n/', $sql);
    return array_values(array_filter(array_map('trim', $stmts)));
}

function dbmigrate_run_file($label, $sql, &$log, PDO $pdo = null) {
    $pdo = $pdo ?: db();
    $applied = 0; $already = 0; $failed = 0;
    foreach (dbmigrate_split_sql($sql) as $stmt) {
        if ($stmt === '') continue;
        try {
            $pdo->exec($stmt);
            $applied++;
        } catch (PDOException $e) {
            $code = (int)($e->errorInfo[1] ?? 0);
            if (in_array($code, ALREADY_APPLIED_CODES, true)) {
                $already++;
            } else {
                $failed++;
                $log[] = ['file' => $label, 'stmt' => mb_substr($stmt, 0, 120), 'error' => $e->getMessage()];
            }
        }
    }
    return [$applied, $already, $failed];
}

/** Every migration file, in order: schema.sql then upgrade_v2, v3 ... */
function dbmigrate_files() {
    $installDir = __DIR__ . '/../install';
    $files = ['schema.sql' => file_get_contents($installDir . '/schema.sql')];
    $upgradeFiles = glob($installDir . '/upgrade_v*.sql');
    natsort($upgradeFiles);
    foreach ($upgradeFiles as $f) $files[basename($f)] = file_get_contents($f);
    return $files;
}

/** Run every migration against one database connection (a shop's, at sign-up
 *  or after an update). Returns ['totals' => .., 'log' => ..]. */
function dbmigrate_on(PDO $pdo) {
    $log = [];
    $totals = ['applied' => 0, 'already' => 0, 'failed' => 0];
    foreach (dbmigrate_files() as $label => $sql) {
        list($a, $al, $f) = dbmigrate_run_file($label, $sql, $log, $pdo);
        $totals['applied'] += $a; $totals['already'] += $al; $totals['failed'] += $f;
    }
    return ['totals' => $totals, 'log' => $log];
}

/** Re-runs install/schema.sql + every install/upgrade_v*.sql against the current DB. */
function run_all_migrations() {
    ['totals' => $totals, 'log' => $log] = dbmigrate_on(db());
    set_setting('db_last_migrated', date('Y-m-d H:i:s'));
    // one-time data tidy-ups the owner asked for, after the tables exist
    try { require_once __DIR__ . '/expense_ai.php'; expense_fix_once(); } catch (Throwable $e) { log_activity('expense_fix_once_failed', $e->getMessage()); }
    try { require_once __DIR__ . '/item_photo_pack.php'; item_photo_pack_once(); } catch (Throwable $e) { log_activity('item_photo_pack_failed', $e->getMessage()); }
    // the visitor count goes by people only from the first full day after this update
    if (setting('visits_count_ver') !== '2') { set_setting('visits_clean_from', date('Y-m-d', strtotime('tomorrow'))); set_setting('visits_count_ver', '2'); }   // browser-confirmed visitors from tomorrow
    // the owner's 10 PM WhatsApp day report, set up once, to the full admin's mobile (change it on Reports -> Scheduled Reports)
    if (setting('day_report_setup') !== '1') {
        try {
            if (!val("SELECT id FROM report_schedules WHERE report_key = 'day_full' LIMIT 1")) {
                $adm = row("SELECT u.id, u.mobile FROM users u JOIN roles r ON r.id = u.role_id WHERE u.is_active = 1 AND u.mobile <> '' ORDER BY (r.permissions LIKE '%\"*\"%') DESC, u.id LIMIT 1");
                if ($adm && strlen(preg_replace('/\D/', '', $adm['mobile'])) >= 10)
                    q("INSERT INTO report_schedules (name, report_key, frequency, recipient_mobile, created_by, send_hour) VALUES ('Daily report (10 PM)', 'day_full', 'daily', ?, ?, 22)", [$adm['mobile'], $adm['id']]);
            }
            set_setting('day_report_setup', '1');
        } catch (Throwable $e) { log_activity('day_report_setup_failed', $e->getMessage()); }
    }
    try { require_once __DIR__ . '/shop_facts.php'; shop_facts_once(); shop_facts_once_v2(); } catch (Throwable $e) { log_activity('shop_facts_once_failed', $e->getMessage()); }
    try { require_once __DIR__ . '/indexnow.php'; indexnow_after_update(); } catch (Throwable $e) { log_activity('indexnow_failed', $e->getMessage()); }
    try { require_once __DIR__ . '/item_content.php'; item_content_once(); } catch (Throwable $e) { log_activity('item_content_once_failed', $e->getMessage()); }
    // encrypt any API keys still sitting in the settings table as plaintext
    $enc = function_exists('secrets_encrypt_existing') ? secrets_encrypt_existing() : 0;
    log_activity('db_migrate', "applied={$totals['applied']} already={$totals['already']} failed={$totals['failed']} secrets_encrypted=$enc");
    return ['totals' => $totals, 'log' => $log, 'secrets_encrypted' => $enc];
}
