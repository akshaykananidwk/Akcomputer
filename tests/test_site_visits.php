<?php
// Website visitor count: only people whose browser shows the page; robots and
// page downloads are a day total, never "visitors".
t_group('Website visitors: count people, not robots, scrapers or background loads');
q('DELETE FROM site_visits WHERE visit_date = CURDATE()');
$load = function ($ua, $extra = []) {
    $keep = $_SERVER; $g = $_GET;
    $_SERVER = array_merge($_SERVER, ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '10.' . mt_rand(0, 255) . '.' . mt_rand(0, 255) . '.7', 'HTTP_USER_AGENT' => $ua]);
    unset($_SERVER['HTTP_X_REQUESTED_WITH'], $_SERVER['HTTP_SEC_FETCH_DEST'], $_SERVER['HTTP_SEC_PURPOSE']);
    $_SERVER = array_merge($_SERVER, $extra['server'] ?? []); $_GET = $extra['get'] ?? [];
    site_visit_track('t', false); $_SERVER = $keep; $_GET = $g;
};
$phone = 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/131 Mobile Safari/537.36';
for ($i = 0; $i < 50; $i++) $load($phone);                                     // a scraper: 50 addresses, a browser's name
$load($phone, ['get' => ['index' => '1']]); $load($phone, ['server' => ['REQUEST_METHOD' => 'POST']]);
foreach (['Mozilla/5.0 (compatible; Googlebot/2.1)', 'WhatsApp/2.23.20.0', 'curl/8.5.0', ''] as $b) $load($b);
$people = fn() => row('SELECT COUNT(*) u, COALESCE(SUM(views),0) v FROM site_visits WHERE visit_date = CURDATE()' . site_visits_people());
t_eq('50 page downloads from 50 addresses are NOT 50 visitors (no browser looked at them)', (int)$people()['u'], 0);
t_eq('...they are kept as one day total of page loads: 50 unconfirmed + 4 named robots (search index and posts not counted)',
     [(int)val("SELECT views FROM site_visits WHERE visit_date = CURDATE() AND visitor_hash = 'u:all'"), (int)val("SELECT views FROM site_visits WHERE visit_date = CURDATE() AND visitor_hash = 'x:all'")], [50, 4]);
$keep = $_SERVER; $_SERVER['HTTP_USER_AGENT'] = $phone;
site_visit_record('a1b2c3d4e5f60718293a4b5c6d7e8f90', false); site_visit_record('a1b2c3d4e5f60718293a4b5c6d7e8f90', false); site_visit_record('ffeeddccbbaa00998877665544332211', false);
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 HeadlessChrome/131'; site_visit_record('0123456789abcdef0123456789abcdef', false);
$_SERVER = $keep;
t_eq('browsers that showed the page: 2 people, 3 pages (a headless browser is not counted)', [(int)$people()['u'], (int)$people()['v']], [2, 3]);
t_ok('visit.php takes reports only with today\'s (or yesterday\'s) token from our own page, never from an automated browser', strlen(site_visit_token()) === 20 && site_visit_token() !== site_visit_token('2000-01-01')
     && strpos(file_get_contents(dirname(__DIR__) . '/visit.php'), "empty(\$_POST['wd'])") !== false && strpos(file_get_contents(dirname(__DIR__) . '/assets/store.js'), 'setTimeout(send, 2000)') !== false);
q("INSERT INTO site_visits (visit_date, visitor_hash, views) VALUES (CURDATE(), 'deadbeefscript', 5000)");
t_eq('a "visitor" with 5,000 pages in a day is a script, not a person', (int)$people()['u'], 2);
t_ok('the report, dashboard line and WhatsApp bot all count people only', strpos(file_get_contents(dirname(__DIR__) . '/includes/report_body.php'), "site_visits_people() . ' GROUP BY visit_date") !== false
     && strpos(file_get_contents(dirname(__DIR__) . '/index.php'), 'site_visits_people()') !== false && strpos(file_get_contents(dirname(__DIR__) . '/includes/wa_bot.php'), 'site_visits_people()') !== false);
