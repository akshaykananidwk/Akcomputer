<?php
// Website visitor count: people only - robots and background loads apart.
t_group('Website visitors: count people, not robots or background loads');
$hit = function ($ua, $extra = []) {
    $keep = $_SERVER; $g = $_GET;
    $_SERVER = array_merge($_SERVER, ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '10.9.8.7', 'HTTP_USER_AGENT' => $ua], $extra['server'] ?? []);
    unset($_SERVER['HTTP_X_REQUESTED_WITH'], $_SERVER['HTTP_SEC_FETCH_DEST'], $_SERVER['HTTP_SEC_PURPOSE']);
    $_SERVER = array_merge($_SERVER, $extra['server'] ?? []); $_GET = $extra['get'] ?? [];
    site_visit_track('t', false); $_SERVER = $keep; $_GET = $g;
};
q('DELETE FROM site_visits WHERE visit_date = CURDATE()');
$phone = 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/131 Mobile Safari/537.36';
$hit($phone); $hit($phone);
$hit($phone, ['get' => ['index' => '1']]);                                    // the search index loaded by the page
$hit($phone, ['server' => ['HTTP_SEC_FETCH_DEST' => 'empty']]);               // a background fetch
$hit($phone, ['server' => ['REQUEST_METHOD' => 'POST']]);                    // a form post
$hit($phone, ['server' => ['HTTP_SEC_PURPOSE' => 'prefetch']]);              // a link prefetch
foreach (['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'WhatsApp/2.23.20.0', 'facebookexternalhit/1.1', 'curl/8.5.0',
          'Mozilla/5.0 (X11; Linux x86_64) HeadlessChrome/131.0 Safari/537.36', 'Mozilla/5.0 linkcheck', ''] as $b) $hit($b);
$people = row('SELECT COUNT(*) u, COALESCE(SUM(views),0) v FROM site_visits WHERE visit_date = CURDATE()' . site_visits_people());
$robots = (int)val("SELECT COUNT(*) FROM site_visits WHERE visit_date = CURDATE() AND visitor_hash LIKE 'x:%'");
t_eq('one person opening 2 pages = 1 visitor, 2 views (search index, background fetch, posts, prefetch not counted)', [(int)$people['u'], (int)$people['v']], [1, 2]);
t_eq('Google, WhatsApp/Facebook previews, curl, headless browsers, link checkers, no-name agents are kept apart as robots', $robots, 7);
t_ok('the report, dashboard line and WhatsApp bot all count people only', strpos(file_get_contents(dirname(__DIR__) . '/includes/report_body.php'), "site_visits_people() . ' GROUP BY visit_date") !== false
     && strpos(file_get_contents(dirname(__DIR__) . '/index.php'), 'site_visits_people()') !== false && strpos(file_get_contents(dirname(__DIR__) . '/includes/wa_bot.php'), 'site_visits_people()') !== false);
q("INSERT INTO site_visits (visit_date, visitor_hash, views) VALUES (CURDATE(), 'deadbeefscript', 5000)");
t_eq('a "visitor" with 5,000 page loads in a day is a script, not a person', (int)val('SELECT COUNT(*) FROM site_visits WHERE visit_date = CURDATE()' . site_visits_people()), 1);
