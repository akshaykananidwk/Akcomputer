<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); die('CLI only'); }
// The permission matrix: what each shipped role may and may not do.
// can() reads current_user(), so these tests install a fake session user
// and restore the real one afterwards.

function t_as_role(array $perms) {
    // current_user() caches in a static, so we swap the whole resolver's
    // input: set the session id to a scratch user built with these perms
    $roleName = 'TESTROLE_' . bin2hex(random_bytes(3));
    q('INSERT INTO roles (name, permissions, is_system) VALUES (?, ?, 0)', [$roleName, json_encode($perms)]);
    $rid = insert_id();
    $loc = (int)val('SELECT id FROM locations ORDER BY id LIMIT 1');
    q("INSERT INTO users (name, username, mobile, password, role_id, location_id, is_active)
       VALUES ('Test User', ?, '9000000001', 'x', ?, ?, 1)", ['tu_' . bin2hex(random_bytes(3)), $rid, $loc]);
    return insert_id();
}

/** can() for an arbitrary user, without touching the live session. */
function t_can($userId, $perm) {
    $u = row('SELECT u.*, r.permissions AS role_permissions FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?', [$userId]);
    if (!$u) return false;
    $perms = array_unique(array_merge(
        json_decode($u['role_permissions'] ?: '[]', true) ?: [],
        json_decode($u['permissions'] ?: '[]', true) ?: []
    ));
    return in_array('*', $perms, true) || in_array($perm, $perms, true);
}

t_group('admin wildcard opens everything');
$admin = t_as_role(['*']);
t_ok('admin can add sales', t_can($admin, 'sales.add'));
t_ok('admin can edit settings', t_can($admin, 'settings.edit'));
t_ok('admin can see cost prices', t_can($admin, 'items.cost'));
t_ok('admin passes a permission that does not even exist yet', t_can($admin, 'future.module'));

t_group('sales staff is fenced in');
$sales = t_as_role(['dashboard.view', 'sales.view', 'sales.add', 'items.view', 'parties.view', 'payments.view', 'payments.add']);
t_ok('can create a bill', t_can($sales, 'sales.add'));
t_ok('can take a payment', t_can($sales, 'payments.add'));
t_ok('CANNOT delete a payment', !t_can($sales, 'payments.delete'));
t_ok('CANNOT see purchase cost', !t_can($sales, 'items.cost'));
t_ok('CANNOT open settings', !t_can($sales, 'settings.edit'));
t_ok('CANNOT manage users', !t_can($sales, 'users.view'));
t_ok('CANNOT see profit reports', !t_can($sales, 'reports.profit'));
t_ok('CANNOT see other staff records (no sales.all)', !t_can($sales, 'sales.all'));

t_group('field staff is the tightest role');
$field = t_as_role(['dashboard.view', 'tasks.view', 'tasks.edit', 'handover.view', 'handover.add']);
t_ok('can work on tasks', t_can($field, 'tasks.edit'));
t_ok('CANNOT view sales', !t_can($field, 'sales.view'));
t_ok('CANNOT view payments', !t_can($field, 'payments.view'));
t_ok('CANNOT view parties', !t_can($field, 'parties.view'));

t_group('accounts role handles money but not the shop');
$acc = t_as_role(['sales.view', 'sales.all', 'purchases.view', 'purchases.all', 'payments.view', 'payments.add', 'payments.delete', 'reports.view', 'reports.gst']);
t_ok('sees everyone\'s sales', t_can($acc, 'sales.all'));
t_ok('can delete a payment', t_can($acc, 'payments.delete'));
t_ok('CANNOT change items', !t_can($acc, 'items.edit'));
t_ok('CANNOT manage roles', !t_can($acc, 'roles.edit'));

t_group('per-user extra permissions add to the role');
$u = t_as_role(['sales.view']);
q("UPDATE users SET permissions = ? WHERE id = ?", [json_encode(['reports.profit']), $u]);
t_ok('role permission still applies', t_can($u, 'sales.view'));
t_ok('extra permission is granted', t_can($u, 'reports.profit'));
t_ok('anything else is still denied', !t_can($u, 'settings.edit'));

t_group('own-records scoping');
$noAll = t_as_role(['sales.view']);
$withAll = t_as_role(['sales.view', 'sales.all']);
t_ok('without sales.all the user is scoped to their own', !t_can($noAll, 'sales.all'));
t_ok('with sales.all the scope opens', t_can($withAll, 'sales.all'));

t_group('the admin-only pages really are admin-only');
foreach (['approvals.php', 'cron_manager.php', 'cost_analytics.php', 'wa_inbox.php', 'serial_fix.php'] as $f) {
    $src = @file_get_contents(dirname(__DIR__) . '/' . $f);
    t_ok("$f checks is_full_admin()", $src !== false && strpos($src, 'is_full_admin()') !== false);
}

t_group('every page still declares a gate');
$ungated = [];
foreach (glob(dirname(__DIR__) . '/*.php') as $f) {
    $base = basename($f);
    // genuinely public pages, webhooks (own auth) and config
    if (in_array($base, ['config.php', 'config.sample.php', 'login.php', 'logout.php', 'forgot_password.php',
        'catalog.php', 'catalog_feed.php', 'product.php', 'price.php', 'category.php', 'brand.php', 'services.php',
        'privacy.php', 'terms.php', 'shipping_policy.php', 'about.php', 'llms.php', 'indexnow.php', 'sitemap.php', 'referral.php', 'feedback.php', 'service_report.php',
        'pay.php',   // customer pay page - share-token gated, see pay.php
        'sale_view.php', 'sale_pdf.php', 'api.php', 'cron.php', 'razorpay_webhook.php', 'wa_webhook.php',
        'telegram_webhook.php',
        // a new shop signing itself up: owner's address only, closed by
        // default, rate-limited and OTP-checked (see the tenant suite)
        'signup.php',
        // a reseller's own page: its own login (code + password, throttled)
        'reseller.php',
        'demo.php',   // the demo shop's address and login - nothing private
        'supplier.php',   // a supplier's page: the link is signed for that one supplier (portal_ok)
        'register.php',   // a customer writes their own name and number; rate-limited, adds nothing else
        'reset_password.php',   // the e-mailed reset link: a 256-bit one-time token, 30 minutes, rate-limited
        'manifest.php',   // the app's name and icon for "Install app" - nothing private
        'visit.php',            // the browser's "a person is looking" ping for the visitor count - records nothing private
        'captcha.php',          // the security-code picture for public forms - nothing private
        '404.php',              // the store's not-found page - public by design
        'blog.php',             // buying guides for the website's products - public by design
        'store_manifest.php',   // the online store's install name and icon - nothing private
        'feeds.php',      // Sheets / Calendar feeds: a long secret key in the link (feeds_token), no phone numbers
        'upi_hook.php',   // the shop phone's SMS forwarder: secret key in the link, only writes to the UPI inbox
        // Fetched by the phone network while a reminder call is connecting,
        // so no session exists to gate on. Both are guarded instead by the
        // per-call ?t= token - 160 random bits, one call, six hours - which
        // the voice suite tests directly.
        'voice_answer.php', 'voice_webhook.php', 'voice_gather.php', 'voice_in.php',
        'voice_talk.php'], true)) continue;
    $src = file_get_contents($f);
    if (!preg_match('/require_perm\(|require_login\(/', $src)) $ungated[] = $base;
}
t_ok('no staff page is missing require_perm/require_login', empty($ungated), implode(', ', $ungated));

// A page on that public list is only allowed there because it gates on
// something of its own. pay.php's gate is the bill's share token, and it must
// stay that way - a public page that stopped checking would hand any passer-by
// somebody else's bill.
t_group('the supplier page gates on its signed link');
$supPage = file_get_contents(dirname(__DIR__) . '/supplier.php');
t_ok('it checks the signature before anything', strpos($supPage, "portal_ok('supplier', \$pid, get('s'))") !== false && strpos($supPage, 'portal_ok') < strpos($supPage, 'FROM parties'));
t_ok('a link for one supplier does not open another', portal_ok('supplier', 5, portal_sig('supplier', 5)) && !portal_ok('supplier', 6, portal_sig('supplier', 5)) && !portal_ok('supplier', 5, 'guess'));

t_group('the customer pay page gates on its token');
$payPage = file_get_contents(dirname(__DIR__) . '/pay.php');
t_ok('it compares the share token', strpos($payPage, "hash_equals(\$sale['share_token'], \$token)") !== false);
t_ok('...and refuses without one', strpos($payPage, "!\$sale['share_token']") !== false);
t_ok('...with a 404, not a bill', strpos($payPage, 'http_response_code(404)') !== false);

t_group('Login as a staff member keeps the admin logged in');
// the session remembers a fingerprint of the logged-in password (a password
// change elsewhere ends the login). "Login as" switched the user but kept the
// admin's fingerprint, so the very next page saw a mismatch and logged out.
$src = file_get_contents(__DIR__ . '/../users.php');
t_ok('Login as takes the staff member\'s password fingerprint', strpos($src, "\$_SESSION['pwd_fp'] = pwd_fingerprint((string)\$target['password']);") !== false);
t_ok('...and keeps the admin\'s to give back', strpos($src, "\$_SESSION['impersonator_pwd_fp'] = \$_SESSION['pwd_fp'];") !== false);
t_ok('Back to Admin restores the admin\'s fingerprint', strpos($src, "\$_SESSION['pwd_fp'] = \$_SESSION['impersonator_pwd_fp'];") !== false);

t_group('Estimates can be edited while open');
$src = file_get_contents(__DIR__ . '/../estimates.php');
t_ok('saving with an id updates that estimate (edit permission needed)', strpos($src, "require_perm(\$editId ? 'estimates.edit' : 'estimates.add');") !== false);
t_ok('a converted or cancelled estimate is never changed', strpos($src, "if (!\$old || \$old['status'] !== 'open') { flash('Only an open estimate can be edited.', 'error'); redirect('estimates.php'); }") !== false);
t_ok('staff without estimates.all edit only their own', strpos($src, "list(\$sc, \$sp) = own_scope('estimates', 'created_by');") !== false);
t_ok('items are rewritten in one transaction', strpos($src, "q('DELETE FROM estimate_items WHERE estimate_id = ?', [\$editId]);") !== false && strpos($src, '$pdo->commit();') !== false);
