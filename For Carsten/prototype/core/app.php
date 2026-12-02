<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';

// Session cookie: not readable by scripts, not sent from other sites, https-only when the site runs on https.
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
session_start();

// ---------- people, roles and what they may do ----------
const ROLE_LABELS = [
    'neighbour' => 'Neighbour', 'group' => 'Group convenor', 'finance' => 'Finance team',
    'secretary' => 'Secretary', 'admin' => 'Treasurer (admin)', 'auditor' => 'Auditor (read only)', 'sapphs' => 'Sapphs keeper',
];
const PERMS = [
    'register.view_all'  => ['group', 'finance', 'secretary', 'admin', 'auditor'],
    'register.contacts'  => ['finance', 'secretary', 'admin', 'auditor'],
    'register.edit'      => ['secretary', 'admin'],
    'register.final'     => ['finance', 'admin', 'auditor'],
    'audit.view'         => ['finance', 'admin', 'auditor'],
    'modules.manage'     => ['admin'],
    'policy.view'        => ['group', 'finance', 'secretary', 'admin', 'auditor'],
    'policy.edit'        => ['admin'],
    'wh.tasks'           => ['group', 'secretary', 'admin'],
    'wh.on_behalf'       => ['finance', 'secretary', 'admin'],
    'wh.periods'         => ['finance', 'admin', 'auditor'],
    'register.birthdates'=> ['finance', 'secretary', 'admin', 'auditor'],
    'elec.read'          => ['group', 'finance', 'secretary', 'admin'],
    'elec.quarter'       => ['finance', 'admin', 'auditor'],
    'users.manage'       => ['admin'],
    'budget.manage'      => ['finance', 'admin'],                         // draft, versions, stages, actuals, levy file
    'budget.view_all'    => ['group', 'finance', 'secretary', 'admin', 'auditor', 'sapphs'],   // drafts and the levy roll; neighbours see adopted budgets
    'tax.view'           => ['finance', 'admin', 'auditor'],
    'tax.manage'         => ['finance', 'admin'],
    'debtors.view'       => ['finance', 'admin', 'auditor'],               // names and amounts: finance only; reports show totals
    'debtors.manage'     => ['finance', 'admin'],
    'report.view'        => ['group', 'finance', 'secretary', 'admin', 'auditor'],
    'report.manage'      => ['finance', 'admin'],
    'sapphs.keep'        => ['sapphs', 'finance', 'admin'],               // record in BVLETS, add entries, reconcile
    'sapphs.view'        => ['sapphs', 'finance', 'admin', 'secretary', 'auditor'],
];

function current_user(): array {
    if (!empty(config()['prototype']) && isset($_GET['as'])) {
        $u = q("SELECT * FROM users WHERE username=?", [$_GET['as']])->fetch();
        if ($u) $_SESSION['user_id'] = (int)$u['id'];
    }
    $id = $_SESSION['user_id'] ?? null;
    $u = $id ? q("SELECT * FROM users WHERE id=? AND active=1", [$id])->fetch() : false;
    if ($u) return $u;
    if (!empty(config()['prototype'])) { $u = q("SELECT * FROM users WHERE username='treasurer'")->fetch(); $_SESSION['user_id'] = (int)$u['id']; return $u; }
    // live site: not logged in → log-in page
    unset($_SESSION['user_id']);
    redirect(url('core', 'login'));
}
function logged_in(): bool { return !empty(config()['prototype']) || !empty($_SESSION['user_id']); }
function can(string $perm): bool { return in_array(current_user()['role'], PERMS[$perm] ?? [], true); }
function require_can(string $perm): void {
    if (!can($perm)) { http_response_code(403); page('Not available', '<p class="empty">This page isn\'t available with your access level.</p>'); exit; }
}

// ---------- policy settings: every changeable rule, dated ----------
// setting('wh.rate_dollars', '2026-07-01') -> the value in force on that date (null if none).
function setting(string $key, ?string $onDate = null): ?string {
    $v = q("SELECT value FROM policy_settings WHERE setting_key=? AND effective_from<=? ORDER BY effective_from DESC, id DESC LIMIT 1", [$key, $onDate ?? date('Y-m-d')])->fetchColumn();
    return $v === false ? null : $v;
}
function setting_num(string $key, ?string $onDate = null): ?float {
    $v = setting($key, $onDate);
    return ($v === null || $v === '') ? null : (float)$v;
}

// ---------- modules that can be switched on or off ----------
function modules(): array { return q("SELECT * FROM modules ORDER BY sort_order")->fetchAll(); }
function module_on(string $code): bool { return (bool)q("SELECT enabled FROM modules WHERE code=?", [$code])->fetchColumn(); }

// ---------- safety helpers ----------
function h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function csrf_token(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(16)); }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'; }
function check_csrf(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) { http_response_code(400); exit('Form expired – go back and try again.'); }
}
function url(string $module, string $action = '', array $args = []): string {
    return '?' . http_build_query(array_filter(['m' => $module, 'a' => $action] + $args, fn($v) => $v !== '' && $v !== null));
}
function redirect(string $to): never { header('Location: ' . $to); exit; }
function flash(?string $msg = null): ?string {
    if ($msg !== null) { $_SESSION['flash'] = $msg; return null; }
    $m = $_SESSION['flash'] ?? null; unset($_SESSION['flash']); return $m;
}
function fmt_date(?string $d): string { return $d ? date('j M Y', strtotime($d)) : ''; }
function valid_date(string $d): bool { $t = DateTime::createFromFormat('Y-m-d', $d); return $t && $t->format('Y-m-d') === $d; }

// ---------- audit trail ----------
function audit(string $module, string $action, string $table, ?int $id, string $summary, ?array $before = null, ?array $after = null): void {
    // who: the logged-in user if there is one – never redirect from here (log-in and password-link pages have nobody logged in)
    $uid = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : (logged_in() && PHP_SAPI !== 'cli' ? (int)current_user()['id'] : null);
    audit_insert($uid, $module, $action, $table, $id, $summary,
        $before ? json_encode($before, JSON_UNESCAPED_UNICODE) : null,
        $after ? json_encode($after, JSON_UNESCAPED_UNICODE) : null,
        $_SERVER['REMOTE_ADDR'] ?? null);
}

// ---------- page layout ----------
function page(string $title, string $body): void {
    $u = current_user();
    $nav = '';
    // modules only some roles can open stay out of everyone else's menu
    $modulePerm = ['capitalworks' => 'budget.view_all', 'reporting' => 'report.view', 'debtors' => 'debtors.view', 'tax' => 'tax.view'];
    foreach (modules() as $m) {
        if (!$m['enabled']) continue;
        if (isset($modulePerm[$m['code']]) && !can($modulePerm[$m['code']])) continue;
        $on = (($_GET['m'] ?? '') === $m['code']) ? ' class="on"' : '';
        $nav .= '<a' . $on . ' href="' . h(url($m['code'])) . '">' . h($m['name']) . '</a>';
    }
    if (!empty($u['person_id'])) $nav .= '<a href="' . h(url('register', 'me')) . '">My details</a>';
    if (can('audit.view')) $nav .= '<a href="' . h(url('core', 'audit')) . '">Audit trail</a>';
    if (can('policy.view')) $nav .= '<a href="' . h(url('core', 'policy')) . '">Policy settings</a>';
    if (can('modules.manage')) $nav .= '<a href="' . h(url('core', 'modules')) . '">Modules</a>';
    if (can('users.manage')) $nav .= '<a href="' . h(url('core', 'users')) . '">Log-ins</a>';
    if (empty(config()['prototype'])) $nav .= '<a href="' . h(url('core', 'password')) . '">Password</a><a href="' . h(url('core', 'logout')) . '">Log out</a>';
    $switch = '';
    if (!empty(config()['prototype'])) {
        $opts = '';
        foreach (q("SELECT username, role FROM users ORDER BY id")->fetchAll() as $x) {
            $opts .= '<option value="' . h($x['username']) . '"' . ($x['username'] === $u['username'] ? ' selected' : '') . '>' . h(ROLE_LABELS[$x['role']] . ($x['role'] === 'neighbour' ? ' – ' . $x['username'] : '')) . '</option>';
        }
        $switch = '<form class="switch" method="get"><input type="hidden" name="m" value="' . h($_GET['m'] ?? 'register') . '"><label>Viewing as <select name="as" onchange="this.form.submit()">' . $opts . '</select></label></form>';
    }
    $flash = flash();
    $app = h(config()['app_name'] ?? 'Bend BMS');
    $title = h($title);
    echo <<<HTML
<!doctype html><html lang="en-AU"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>{$title} · {$app}</title><link rel="stylesheet" href="assets/style.css"></head><body>
<header><div class="brand">{$app}</div><nav>{$nav}</nav>{$switch}</header>
<main><h1>{$title}</h1>
HTML;
    if ($flash) echo '<p class="flash">' . h($flash) . '</p>';
    echo $body . '</main><footer>Prototype with made-up data · every change is kept in the audit trail</footer></body></html>';
}
