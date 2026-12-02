<?php
// Log-in, log-out, choosing and changing passwords, and the log-ins page (treasurer).
// Passwords are stored only as password_hash() values. Nobody – not the treasurer, not a helper – ever sees or types
// someone else's password: people choose their own through a one-time link.
declare(strict_types=1);

$cfg = config();
$maxTries = (int)($cfg['login_max_tries'] ?? 5);
$lockMin  = (int)($cfg['login_lock_minutes'] ?? 15);
$minLen   = (int)($cfg['password_min_length'] ?? 12);
$linkDays = (int)($cfg['setpw_link_days'] ?? 7);

function public_page(string $title, string $body): void {
    $app = h(config()['app_name'] ?? 'Bend BMS'); $t = h($title); $f = flash();
    echo '<!doctype html><html lang="en-AU"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $t . ' · ' . $app . '</title><link rel="stylesheet" href="assets/style.css"></head><body>'
        . '<header><div class="brand">' . $app . '</div></header><main class="narrow"><h1>' . $t . '</h1>' . ($f ? '<p class="flash">' . h($f) . '</p>' : '') . $body . '</main></body></html>';
}
function pw_problem(string $pw, string $pw2, int $minLen): string {
    if ($pw !== $pw2) return 'The two passwords don\'t match.';
    if (mb_strlen($pw) < $minLen) return "Please use at least $minLen characters – a few words in a row works well, e.g. four random words.";
    return '';
}

switch ($a) {
case 'login':
    if (!empty(config()['prototype'])) { flash('The prototype has no passwords – use "Viewing as" in the header.'); redirect(url('register')); }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $name = trim((string)($_POST['username'] ?? '')); $pw = (string)($_POST['password'] ?? '');
        $u = q("SELECT * FROM users WHERE username=? AND active=1", [$name])->fetch();
        $locked = $u && $u['locked_until'] && $u['locked_until'] > date('Y-m-d H:i:s');
        // always run a hash check, so a wrong user name takes as long as a wrong password
        $ok = password_verify($pw, ($u && $u['password_hash']) ? $u['password_hash'] : '$2y$10$2HxUV1wV79aXwevKIwsyBO8L5YOXJob5kefDuGlyLqJSklhM2tLEi');
        if ($u && $ok && !$locked) {
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int)$u['id'];
            q("UPDATE users SET failed_logins=0, locked_until=NULL, last_login_at=NOW() WHERE id=?", [$u['id']]);
            if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) q("UPDATE users SET password_hash=? WHERE id=?", [password_hash($pw, PASSWORD_DEFAULT), $u['id']]);
            audit('core', 'login', 'users', (int)$u['id'], 'Logged in: ' . $u['username']);
            redirect(url('register', ''));
        }
        if ($u && !$locked) {
            $n = (int)$u['failed_logins'] + 1;
            q("UPDATE users SET failed_logins=?, locked_until=? WHERE id=?", [$n >= $maxTries ? 0 : $n, $n >= $maxTries ? date('Y-m-d H:i:s', time() + 60 * $lockMin) : null, $u['id']]);
            if ($n >= $maxTries) audit('core', 'login_locked', 'users', (int)$u['id'], "Log-in paused for $lockMin minutes after $maxTries wrong tries: " . $u['username']);
        }
        $logged = q("SELECT COUNT(*) FROM audit_log WHERE action='login_failed' AND happened_at > NOW() - INTERVAL 1 HOUR AND ip <=> ? AND summary LIKE ?", [$_SERVER['REMOTE_ADDR'] ?? null, 'Failed log-in for user name "' . mb_substr($name, 0, 40) . '"%'])->fetchColumn();
        if (!$logged) audit('core', 'login_failed', 'users', $u ? (int)$u['id'] : null, 'Failed log-in for user name "' . mb_substr($name, 0, 40) . '"' . ($u ? '' : ' (no such user)') . ($locked ? ' while paused' : '') . ' (further tries from the same address in the next hour aren\'t logged one by one)');
        flash($locked ? "Too many wrong tries – please wait $lockMin minutes and try again." : 'That user name and password don\'t match.');
        redirect(url('core', 'login'));
    }
    public_page('Log in', '<form method="post" class="welcome">' . csrf_field()
        . '<label>User name<input name="username" autocomplete="username" required></label>'
        . '<label>Password<input type="password" name="password" autocomplete="current-password" required></label>'
        . '<p class="save"><button>Log in</button></p>'
        . '<p class="hint">Forgotten your password, or never had one? Ask the Secretary or the Treasurer for a new link – you\'ll choose the password yourself.</p></form>');
    break;

case 'setpw':
    $token = (string)($_GET['t'] ?? $_POST['t'] ?? '');
    $u = $token !== '' ? q("SELECT * FROM users WHERE setpw_token_hash=? AND setpw_expires>NOW() AND active=1", [hash('sha256', $token)])->fetch() : false;
    if (!$u) { public_page('Link not valid', '<p class="empty">This link has expired or was already used. Please ask for a new one.</p>'); break; }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $pw = (string)($_POST['pw'] ?? ''); $err = pw_problem($pw, (string)($_POST['pw2'] ?? ''), $minLen);
        if ($err) { flash($err); redirect(url('core', 'setpw', ['t' => $token])); }
        q("UPDATE users SET password_hash=?, setpw_token_hash=NULL, setpw_expires=NULL, failed_logins=0, locked_until=NULL WHERE id=?", [password_hash($pw, PASSWORD_DEFAULT), $u['id']]);
        audit('core', 'password_set', 'users', (int)$u['id'], 'Password chosen through a one-time link: ' . $u['username']);
        flash('Password saved – please log in.');
        redirect(url('core', 'login'));
    }
    public_page('Choose your password', '<form method="post" class="welcome">' . csrf_field() . '<input type="hidden" name="t" value="' . h($token) . '">'
        . '<p>User name: <b>' . h($u['username']) . '</b></p>'
        . '<label>New password <span class="hint">(at least ' . $minLen . ' characters)</span><input type="password" name="pw" autocomplete="new-password" required></label>'
        . '<label>Same again<input type="password" name="pw2" autocomplete="new-password" required></label>'
        . '<p class="save"><button>Save password</button></p></form>');
    break;

case 'logout':
    audit('core', 'logout', 'users', (int)$me['id'], 'Logged out: ' . $me['username']);
    $_SESSION = []; session_destroy();
    redirect(url('core', 'login'));
    break;

case 'password':
    if (!empty(config()['prototype'])) { flash('The prototype has no passwords.'); redirect(url('register')); }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        if (!password_verify((string)($_POST['old'] ?? ''), (string)$me['password_hash'])) { flash('Your current password isn\'t right.'); redirect(url('core', 'password')); }
        $pw = (string)($_POST['pw'] ?? ''); $err = pw_problem($pw, (string)($_POST['pw2'] ?? ''), $minLen);
        if ($err) { flash($err); redirect(url('core', 'password')); }
        q("UPDATE users SET password_hash=? WHERE id=?", [password_hash($pw, PASSWORD_DEFAULT), $me['id']]);
        session_regenerate_id(true);
        audit('core', 'password_change', 'users', (int)$me['id'], 'Password changed: ' . $me['username']);
        flash('Password changed.'); redirect(url('register', 'me'));
    }
    page('Change password', '<form method="post" class="welcome">' . csrf_field()
        . '<label>Current password<input type="password" name="old" autocomplete="current-password" required></label>'
        . '<label>New password <span class="hint">(at least ' . $minLen . ' characters)</span><input type="password" name="pw" autocomplete="new-password" required></label>'
        . '<label>Same again<input type="password" name="pw2" autocomplete="new-password" required></label>'
        . '<p class="save"><button>Change password</button></p></form>');
    break;

case 'users':
    require_can('users.manage');
    $link = null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $op = $_POST['op'] ?? ''; $uid = (int)($_POST['user_id'] ?? 0);
        if ($op === 'add') {
            $name = strtolower(trim((string)($_POST['username'] ?? ''))); $role = (string)($_POST['role'] ?? '');
            if (!preg_match('/^[a-z0-9._-]{3,40}$/', $name) || !isset(ROLE_LABELS[$role])) { flash('User name: 3–40 letters, numbers, dots or dashes; and choose an access level.'); redirect(url('core', 'users')); }
            if (q("SELECT COUNT(*) FROM users WHERE username=?", [$name])->fetchColumn()) { flash('That user name is taken.'); redirect(url('core', 'users')); }
            q("INSERT INTO users (person_id,username,role) VALUES (?,?,?)", [((int)($_POST['person_id'] ?? 0)) ?: null, $name, $role]);
            audit('core', 'user_add', 'users', (int)db()->lastInsertId(), "Log-in added: $name (" . ROLE_LABELS[$role] . ')');
            flash('Log-in added. Now make a password link for it.');
        } elseif ($op === 'role' && $uid && isset(ROLE_LABELS[$_POST['role'] ?? ''])) {
            if ($uid === (int)$me['id']) { flash('You can\'t change your own access level – ask another admin.'); redirect(url('core', 'users')); }
            q("UPDATE users SET role=? WHERE id=?", [$_POST['role'], $uid]);
            audit('core', 'user_role', 'users', $uid, 'Access level changed to ' . ROLE_LABELS[$_POST['role']]);
            flash('Access level changed.');
        } elseif ($op === 'link' && $uid) {
            $token = bin2hex(random_bytes(32));
            q("UPDATE users SET setpw_token_hash=?, setpw_expires=? WHERE id=?", [hash('sha256', $token), date('Y-m-d H:i:s', time() + 86400 * $linkDays), $uid]);
            audit('core', 'setpw_link', 'users', $uid, "One-time password link made (valid $linkDays days)");
            $link = rtrim((string)(config()['base_url'] ?? ''), '/') . '/index.php?m=core&a=setpw&t=' . $token;
        } elseif ($op === 'active' && $uid && $uid !== (int)$me['id']) {
            q("UPDATE users SET active=1-active, setpw_token_hash=NULL WHERE id=?", [$uid]);
            audit('core', 'user_active', 'users', $uid, 'Log-in switched ' . (q("SELECT active FROM users WHERE id=?", [$uid])->fetchColumn() ? 'on' : 'off'));
            flash('Saved.');
        }
        if (!$link) redirect(url('core', 'users'));
    }
    $roleSel = fn($sel) => implode('', array_map(fn($k, $v) => '<option value="' . $k . '"' . ($k === $sel ? ' selected' : '') . '>' . h($v) . '</option>', array_keys(ROLE_LABELS), ROLE_LABELS));
    $html = '';
    if ($link) $html .= '<div class="flash"><b>One-time link – send it to the person yourself (e.g. by email). It works once, for ' . $linkDays . ' days, and isn\'t shown again:</b><br><code style="word-break:break-all">' . h($link) . '</code></div>';
    $html .= '<p class="lead">Each person chooses their own password through a one-time link. Nobody else ever sees it. Switching a log-in off keeps its history in the audit trail.</p>'
        . '<table><tr><th>User name</th><th>Person</th><th>Access level</th><th>Password</th><th>Last log-in</th><th></th></tr>';
    foreach (q("SELECT u.*, p.first_name, p.last_name FROM users u LEFT JOIN people p ON p.id=u.person_id ORDER BY u.active DESC, u.username")->fetchAll() as $x) {
        $pwState = $x['password_hash'] ? 'chosen' : ($x['setpw_expires'] && $x['setpw_expires'] > date('Y-m-d H:i:s') ? 'link sent' : 'none yet');
        if ($x['locked_until'] && $x['locked_until'] > date('Y-m-d H:i:s')) $pwState .= ' · paused after wrong tries';
        $html .= '<tr' . ($x['active'] ? '' : ' class="past"') . '><td>' . h($x['username']) . '</td><td>' . h(trim(($x['first_name'] ?? '') . ' ' . ($x['last_name'] ?? '')) ?: '–') . '</td>'
            . '<td><form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="op" value="role"><input type="hidden" name="user_id" value="' . (int)$x['id'] . '"><select name="role" onchange="this.form.submit()">' . $roleSel($x['role']) . '</select></form></td>'
            . '<td>' . h($pwState) . '</td><td>' . ($x['last_login_at'] ? h(fmt_date(substr($x['last_login_at'], 0, 10))) : '–') . '</td><td>'
            . ($x['active'] ? '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="op" value="link"><input type="hidden" name="user_id" value="' . (int)$x['id'] . '"><button class="small">Password link</button></form> ' : '')
            . ((int)$x['id'] !== (int)$me['id'] ? '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="op" value="active"><input type="hidden" name="user_id" value="' . (int)$x['id'] . '"><button class="small ghost-btn">' . ($x['active'] ? 'Switch off' : 'Switch on') . '</button></form>' : '') . '</td></tr>';
    }
    $html .= '</table><h2>Add a log-in</h2><form method="post" class="inline policyform">' . csrf_field() . '<input type="hidden" name="op" value="add"><input name="username" placeholder="user name, e.g. jsmith"><select name="person_id"><option value="0">– not linked to a person –</option>'
        . implode('', array_map(fn($p) => '<option value="' . (int)$p['id'] . '">' . h($p['last_name'] . ', ' . $p['first_name']) . '</option>', q("SELECT id, first_name, last_name FROM people WHERE carer_person_id IS NULL ORDER BY last_name, first_name")->fetchAll()))
        . '</select><select name="role">' . $roleSel('neighbour') . '</select><button class="small">Add</button></form>';
    page('Log-ins', $html);
    break;
}
