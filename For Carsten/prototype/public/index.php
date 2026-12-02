<?php
// Front controller: index.php?m=<module>&a=<action>
declare(strict_types=1);
require __DIR__ . '/../core/app.php';

$m = preg_replace('/[^a-z_]/', '', $_GET['m'] ?? 'register');
$a = preg_replace('/[^a-z_]/', '', $_GET['a'] ?? '');

// Pages that work without being logged in.
if ($m === 'core' && in_array($a, ['login', 'setpw'], true)) { require __DIR__ . '/../core/auth.php'; exit; }

// First log-in: people check their preloaded details once before anything else.
$me = current_user();
if ($m === 'core' && in_array($a, ['logout', 'password', 'users'], true)) { require __DIR__ . '/../core/auth.php'; exit; }
// Auditor: read only. Every change is refused here, in one place, whatever page it comes from.
if ($me['role'] === 'auditor' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    http_response_code(403); page('Read only', '<p class="empty">The auditor log-in can look at everything but not change anything.</p>'); exit;
}
if (!empty($me['person_id']) && !($m === 'register' && $a === 'welcome')
    && !q("SELECT details_confirmed_at FROM people WHERE id=?", [$me['person_id']])->fetchColumn()) {
    redirect(url('register', 'welcome'));
}

if ($m === 'core') {
    require __DIR__ . '/../core/pages.php';
    exit;
}
$file = __DIR__ . '/../modules/' . $m . '/controller.php';
if (!is_file($file)) { http_response_code(404); page('Not found', '<p class="empty">No such page.</p>'); exit; }
if (!module_on($m)) { page('Module switched off', '<p class="empty">This module is switched off. The treasurer can switch it on under Modules.</p>'); exit; }
require $file;
