<?php
// Authentication + role/permission system
//
// Permissions are strings like "sales.add". A role holds a JSON array of them;
// a user can additionally have per-user extra permissions (users.permissions).
// Special points:
//   *.all          -> see everyone's records (without it, staff sees only their own)
//   reports.profit -> can see profit figures
//   *              -> super admin (everything)

function permission_catalog() {
    return [
        'dashboard' => ['view'],
        'sales' => ['view', 'add', 'edit', 'delete', 'all'],
        'estimates' => ['view', 'add', 'edit', 'delete', 'all'],
        'sales_return' => ['view', 'add', 'delete'],
        'purchases' => ['view', 'add', 'edit', 'delete', 'all'],
        'purchase_return' => ['view', 'add', 'delete'],
        'items' => ['view', 'add', 'edit', 'delete', 'cost'],
        'parties' => ['view', 'add', 'edit', 'delete', 'contact'],   // contact = see the full mobile number
        'stock' => ['view', 'adjust'],
        'handover' => ['view', 'add', 'accept', 'all'],
        'tasks' => ['view', 'add', 'edit', 'all'],
        'repairs' => ['view', 'add', 'edit', 'delete'],
        'warranty' => ['view', 'add', 'edit', 'delete'],
        'payments' => ['view', 'add', 'edit', 'delete'],
        'cashbank' => ['adjust', 'transfer', 'viewall'],
        'cheques' => ['view', 'add', 'edit'],
        // counting the drawer is a different job from correcting it
        'dayclose' => ['view', 'add'],
        'expenses' => ['view', 'add', 'edit', 'delete'],
        'challans' => ['view', 'add', 'edit', 'delete'],
        'weborders' => ['view', 'edit', 'delete'],
        'referrals' => ['view', 'edit', 'pay'],
        'webcustomers' => ['view', 'edit'],
        'netconn' => ['view', 'edit'],
        'amc' => ['view', 'add', 'edit', 'delete'],
        'sites' => ['view', 'add', 'edit', 'delete'],
        'batches' => ['view', 'add', 'edit', 'delete'],
        'leads' => ['view', 'add', 'edit', 'delete', 'all'],
        'tickets' => ['view', 'add', 'edit', 'delete', 'all'],
        'followups' => ['view', 'add', 'edit', 'delete', 'all'],
        'reminders' => ['view', 'add', 'edit', 'delete'],
        // 'send' is deliberately separate from 'add': writing a campaign and
        // actually messaging hundreds of customers are different levels of trust
        'campaigns' => ['view', 'add', 'send'],
        'stock_audit' => ['view', 'add', 'edit'],
        'reports' => ['view', 'profit', 'gst', 'accounting', 'builder'],
        'report_schedules' => ['view', 'add', 'edit', 'delete'],
        'accounting' => ['view', 'add', 'edit'],
        'webhooks' => ['view', 'add', 'edit', 'delete'],
        'users' => ['view', 'add', 'edit', 'delete', 'impersonate'],
        'roles' => ['view', 'add', 'edit', 'delete'],
        'locations' => ['view', 'add', 'edit', 'delete'],
        'companies' => ['view', 'add', 'edit', 'delete'],
        'settings' => ['view', 'edit'],
        // the team: everyone sees their own attendance/leave/payslip; these are for seeing and managing everyone's
        'hr' => ['view', 'edit', 'payroll'],
        'deliveries' => ['view', 'assign'],
        // loans, assets, budgets, partners' share, GST returns and closing the year
        'books' => ['view', 'edit'],
    ];
}

function permission_labels() {
    return [
        'dashboard' => 'Dashboard', 'sales' => 'Sales / Billing', 'estimates' => 'Estimates',
        'sales_return' => 'Sales Return', 'purchases' => 'Purchase', 'purchase_return' => 'Purchase Return',
        'items' => 'Items', 'parties' => 'Parties (Customer/Supplier)', 'stock' => 'Stock',
        'handover' => 'Stock Handover', 'tasks' => 'Field Tasks', 'repairs' => 'Repair Jobs',
        'warranty' => 'Warranty Claims', 'payments' => 'Payments / Ledger',
        'expenses' => 'Expenses', 'challans' => 'Delivery Challans',
        'weborders' => 'Website Orders', 'webcustomers' => 'Dealer Website Logins (B2B)', 'netconn' => 'Internet Connections', 'amc' => 'AMC / Recurring Billing',
        'sites' => 'Customer Sites / DVR-NVR Vault', 'batches' => 'Batch / Expiry Tracking',
        'leads' => 'Leads (CRM)', 'tickets' => 'Complaints / Support Tickets', 'followups' => 'Follow-ups',
        'stock_audit' => 'Stock Audit / Cycle Counting',
        'campaigns' => 'Campaigns (bulk customer messaging)',
        'reports' => 'Reports',
        'report_schedules' => 'Scheduled Reports',
        'accounting' => 'Accounting (Journal, Chart of Accounts, Reconciliation)',
        'webhooks' => 'Webhooks',
        'users' => 'Staff Users', 'roles' => 'Roles', 'locations' => 'Locations',
        'companies' => 'Companies / Firms', 'settings' => 'Settings',
        'hr' => 'Staff: attendance, leave, payroll', 'deliveries' => 'Deliveries', 'books' => 'Books: loans, assets, budget, partners, GST returns',
    ];
}

function current_user() {
    static $user = null;
    if ($user === null && !empty($_SESSION['user_id']) && !session_security_ok()) {
        // idle timeout or the session was revoked from "Active Sessions" -
        // clear it so this behaves exactly like never having logged in
        $_SESSION = [];
        return null;
    }
    if ($user === null && !empty($_SESSION['user_id'])) {
        $user = row('SELECT u.*, r.name AS role_name, r.permissions AS role_permissions, l.name AS location_name
                     FROM users u
                     JOIN roles r ON r.id = u.role_id
                     JOIN locations l ON l.id = u.location_id
                     WHERE u.id = ? AND u.is_active = 1', [$_SESSION['user_id']]);
        // the password was changed after this login (reset link, OTP, the admin): this login ends now
        if ($user && isset($_SESSION['pwd_fp']) && !hash_equals($_SESSION['pwd_fp'], pwd_fingerprint($user['password']))) {
            $_SESSION = [];
            $user = null;
            return null;
        }
        if ($user) {
            $perms = json_decode($user['role_permissions'] ?: '[]', true) ?: [];
            $extra = json_decode($user['permissions'] ?: '[]', true) ?: [];
            $user['perms'] = array_unique(array_merge($perms, $extra));
        }
    }
    return $user;
}

/** Full admin = holds the '*' wildcard (the Admin role). Managers/staff -
 *  whatever else they may do - are NOT full admins and never see admin
 *  accounts or the admin's money. */
/** Where a login lands: the Super Admin on the platform, everyone else on the dashboard. */
function login_home($uid) {
    try { $s = (int)val('SELECT is_super FROM users WHERE id = ?', [(int)$uid]); } catch (Exception $e) { $s = 0; }
    return $s && !(function_exists('tenant_active') && tenant_active()) ? 'platform.php' : 'index.php';
}
/** The Super Admin: the login that runs the platform (all shops). Only on the owner's own address. */
function is_super_admin() {
    $u = current_user();
    return $u && !empty($u['is_super']) && !(function_exists('tenant_active') && tenant_active());
}
/** Does a Super Admin login exist yet? (false before v107 or before the first one is made) */
function super_admin_exists() {
    try { return (bool)val('SELECT id FROM users WHERE is_super = 1 AND is_active = 1 LIMIT 1'); } catch (Exception $e) { return false; }
}
/** May this login open the platform? The Super Admin - or, until one is made, the shop's full admin (to make it). */
function can_platform() {
    if (function_exists('tenant_active') && tenant_active()) return false;
    return is_super_admin() || (is_full_admin() && !super_admin_exists());
}

/** The Super Admin works on the platform only: his customers (the shops), their plans and payments.
 *  Every page of the shop itself - sales, purchases, parties, reports - is closed to that login. */
function super_admin_pages() { return ['platform.php', 'my_account.php', 'logout.php', 'login.php']; }
function super_locked() {
    return is_super_admin() && !in_array(basename((string)($_SERVER['SCRIPT_NAME'] ?? '')), super_admin_pages(), true);
}

function is_full_admin() {
    $u = current_user();
    return $u && in_array('*', $u['perms'], true) && !super_locked();
}

function can($perm) {
    $u = current_user();
    if (!$u || super_locked()) return false;
    // another shop's plan may not open this part at all (includes/plan.php)
    if (function_exists('perm_plan_ok') && !perm_plan_ok($perm)) return false;
    if (in_array('*', $u['perms'], true)) return true;
    return in_array($perm, $u['perms'], true);
}

function require_login() {
    if (!current_user()) {
        redirect('login.php');
    }
    if (super_locked()) redirect('platform.php');   // the Super Admin's own panel
}

function require_perm($perm) {
    require_login();
    if (!can($perm)) {
        http_response_code(403);
        include __DIR__ . '/header.php';
        echo '<div class="card"><h2>Access denied</h2><p>You do not have permission for this page (' . e($perm) . '). Contact admin.</p></div>';
        include __DIR__ . '/footer.php';
        exit;
    }
}

/** Location lock: a godown manager and a shop manager work apart. Returns
 *  the user's location id when they are locked to it (and not a full
 *  admin), else 0 = free to see every location. Safe before migrate v43. */
function locked_location_id() {
    $u = current_user();
    if (!$u || is_full_admin() || empty($u['location_locked'])) return 0;
    return (int)$u['location_id'];
}

/**
 * Scope filter: if user lacks "<module>.all", restrict to own records.
 * Returns [extra_sql, extra_params].
 */
function own_scope($module, $column = 'created_by') {
    if (can($module . '.all')) return ['', []];
    return [' AND ' . $column . ' = ? ', [current_user()['id']]];
}

/**
 * Point an unqualified scope fragment at a table alias.
 *
 * A scope reads " AND created_by = ? AND location_id = ?" with no table on it,
 * which is fine until it lands in a query that JOINs. created_by only exists on
 * sales, so it never complained - but location_id sits on BOTH sales and
 * sale_items, and MySQL rejects the whole query as ambiguous. That is exactly
 * how the dashboard came to throw a 500 for every ?loc=N on the live site.
 *
 * So any query that joins must pass its scope through here first.
 */
function scope_for($scope, $alias) {
    if ($scope === '' || $alias === '') return $scope;
    return str_replace([' created_by', ' location_id'], [' ' . $alias . '.created_by', ' ' . $alias . '.location_id'], $scope);
}
