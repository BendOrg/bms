# Forgot your password? Implementation Plan

Where this stands (16 December 2026): Built. A plan records how the work was done; for what holds now, read the design it implements. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every working log-in can get a one-time, 24-hour password link from "Forgot your password?" on the log-in page; invitations carry no link and point there; the admin's "Send a new password link" goes.

**Architecture:** A guest-only `ForgotPasswordController` looks the email up among log-ins, applies a per-address and a per-log-in limit, audits, and queues `SendForgotLink`. The job makes the token and sends the existing `PasswordLink` mail. The scheduler cron empties the database queue every minute, so the page answers in the same time for any email. The existing `/password/set` page does the reset; the existing `WelcomeFirst` middleware sends a new person to `/me`.

**Tech Stack:** Laravel 13, Pest, Blade, MariaDB, Laravel's password broker and database queue.

**Spec:** `docs/superpowers/specs/2026-12-13-forgot-password-design.md`

## Global Constraints

- Branch `feature/90-forgot-password`; every commit message names `#90`; no AI attribution anywhere.
- Run `./vendor/bin/sail pest` and `./vendor/bin/sail npm run typecheck` before every commit; feature tests that render `@vite` need `./vendor/bin/sail npm run build` once first.
- Never call `env()` outside `config/`. Never run DDL in a test. Save audited models through instances.
- Limits live in `config/bms.php`: `password_link_hours` = 24, `forgot_link_minutes` = 15, `forgot_max_per_ip_hour` = 5. `auth.passwords.users.expire` = 1440.
- Who gets a link: `login_email` = the lowercased, trimmed email; `withdrawn_at` null; `login` in `user`, `system_admin`, `leaving_user`; `active` true.
- The page's answer for every valid submission, word for word: "If this email has a BMS log-in, we have sent it a link to choose a new password. The link works once, for 24 hours. Check your spam folder if nothing arrives."
- Per-address refusal text: "Too many requests from your internet address. Please try again in an hour."
- Audit actions (module `core`): `password_forgot_requested`, `password_forgot_sent`, `password_forgot_unknown`, `password_forgot_throttled`, `password_link_failed`, with the summaries in the spec.
- New classes go in existing module folders: the job in `modules/Core/Logins/` next to `InviteUser`. Do not add a `Jobs` folder.

## Review Focus

1. An email typed with capitals or spaces ("  Ann@Example.ORG ") must reach the log-in `ann@example.org`. Test in Task 3.
2. A contact without a log-in that shares an email with nobody's log-in gets no mail, and a contact without a log-in that shares the address of someone's log-in does not stop that log-in from getting one. Test in Task 3.
3. A switched-off, withdrawn or `none` log-in gets the same answer and no mail, with `password_forgot_unknown`. Test in Task 3.
4. A whitelisted address (`BMS_IP_WHITELIST`, many residents behind Bend's own connection) can make more than 5 requests an hour; the per-log-in limit still holds for it. Test in Task 3.
5. A mail that fails must not lock the person out for 15 minutes: the next request queues a new link. Test in Task 2.

---

### Task 1: 24-hour links and the forgot-password mail

**Files:**
- Modify: `config/bms.php`, `config/auth.php:99`
- Modify: `modules/Core/Mail/PasswordLink.php`, `modules/Core/resources/views/mail/password-link.blade.php`
- Test: `modules/Core/tests/Feature/LoginTest.php:167-169`, new tests in `modules/Core/tests/Feature/ForgotPasswordTest.php`

**Interfaces:**
- Produces: `config('bms.password_link_hours')` (24), `config('bms.forgot_link_minutes')` (15), `config('bms.forgot_max_per_ip_hour')` (5); `new PasswordLink(string $name, string $url, int $hours)`.

- [ ] **Step 1: Change the expiry test and add a mail test**

In `LoginTest.php` replace the days test with `it('keeps the link expiry equal to bms.password_link_hours in minutes')` asserting `config('auth.passwords.users.expire') === config('bms.password_link_hours') * 60` and `=== 1440`. In a new `ForgotPasswordTest.php` (with `uses(RefreshDatabase::class)`), add `it('renders the forgot mail with its link and 24 hours')`: render `new PasswordLink('Ann Lee', 'https://bms.example.org/password/set/abc', 24)` and expect it to contain the URL, `24 hours` and `Forgot your password?`, and not `system admin`.

- [ ] **Step 2: Run, expect both to fail** — `./vendor/bin/sail pest --filter='password_link_hours|forgot mail'`

- [ ] **Step 3: Implement**

`config/bms.php`: replace `password_link_days` with `password_link_hours => 24`, add `forgot_link_minutes => 15` and `forgot_max_per_ip_hour => 5`. `config/auth.php`: `'expire' => 1440, // = bms.password_link_hours * 60; a test keeps them equal`. `PasswordLink`: `$days` becomes `$hours`; subject "Choose a new Bend BMS password". View: "Someone asked for a new password for this email. If it was you, use the button…", closing "The link works once and for {{ $hours }} hours. If it stops working, ask for a new one with Forgot your password? on the log-in page. If you did not ask, you can ignore this mail." Fix every remaining `password_link_days` reference that later tasks do not remove (grep).

- [ ] **Step 4: Run the two tests, expect PASS**

- [ ] **Step 5: Commit** — `git commit -m "Make password links last 24 hours and word the mail for forgot requests (#90)"`

### Task 2: The SendForgotLink job and the queue run

**Files:**
- Create: `modules/Core/Logins/SendForgotLink.php`
- Modify: `routes/console.php`
- Test: `modules/Core/tests/Feature/ForgotPasswordTest.php`

**Interfaces:**
- Consumes: `PasswordLink(string $name, string $url, int $hours)` from Task 1.
- Produces: `SendForgotLink implements ShouldQueue` with `__construct(public int $contactId)` and `handle(): void`; `SendForgotLink::windowKey(int $contactId): string` returning `'forgot-link|'.$contactId` (Task 3 sets this cache key).

- [ ] **Step 1: Write the failing tests**

- `it('sends a link that sets the password')`: `Mail::fake()`; a user; `(new SendForgotLink($user->id))->handle()`; `Mail::assertSent(PasswordLink::class)` to the user's email with `hours === 24`; post the token from its URL to `/password/set` with a good password; expect redirect `/login`; audit has `password_forgot_sent`.
- `it('clears the window and the token when the mail fails')` (Review Focus 5): `Cache::put(SendForgotLink::windowKey($user->id), true, 900)`; `Mail::shouldReceive('to')->andThrow(new RuntimeException('smtp down'))`; `handle()`; expect `Cache::has(windowKey)` false, `DB::table('password_reset_tokens')->where('email', $user->email)->exists()` false, audit has `password_link_failed`, no exception.
- `it('sends nothing to a log-in switched off since the request')`: user with `active => false`; `handle()`; `Mail::assertNothingSent()`.
- `it('empties the queue every minute')`: from `app(Schedule::class)->events()`, one event whose command contains `queue:work` and `--stop-when-empty`, with expression `* * * * *`.

- [ ] **Step 2: Run, expect FAIL** — `./vendor/bin/sail pest modules/Core/tests/Feature/ForgotPasswordTest.php`

- [ ] **Step 3: Implement**

`SendForgotLink` (`Queueable`, `$tries = 1`): `handle()` loads the contact with the same who-gets-a-link conditions as the Global Constraints and returns if none. Otherwise it does `Password::createToken`, builds `route('password.set', ['token' => …, 'email' => …])`, sends `PasswordLink` with `config('bms.password_link_hours')`, and records `password_forgot_sent`. Wrap that in try/catch `\Throwable`: on failure `Password::deleteToken($contact)`, `Cache::forget(self::windowKey(...))`, record `password_link_failed` ("Forgot-password mail to {email} failed (Class)."), and do not rethrow. `routes/console.php`: `Schedule::command('queue:work --stop-when-empty --tries=1 --max-time=50')->everyMinute()->withoutOverlapping();`

- [ ] **Step 4: Run, expect PASS**

- [ ] **Step 5: Commit** — `git commit -m "Send forgot-password links from a queued job the scheduler runs (#90)"`

### Task 3: The forgot-password page

**Files:**
- Create: `modules/Core/Http/Controllers/ForgotPasswordController.php`, `modules/Core/resources/views/auth/forgot-password.blade.php`
- Modify: `modules/Core/routes/web.php`, `modules/Core/resources/views/auth/login.blade.php`, `modules/Core/resources/views/auth/set-password.blade.php`, `modules/Core/Http/Controllers/SetPasswordController.php:60-62`
- Test: `modules/Core/tests/Feature/ForgotPasswordTest.php`, `modules/Core/tests/Feature/ChangeRoutesSweepTest.php:38-44`

**Interfaces:**
- Consumes: `SendForgotLink`, `SendForgotLink::windowKey()` from Task 2; `IpGuard::isWhitelisted()`, `IpGuard::subject()`, `Turnstile`, `TurnstileNotConfigured`.
- Produces: routes `GET /password/forgot` (name `password.forgot`) and `POST /password/forgot`.

- [ ] **Step 1: Write the failing tests**

All post to `/password/forgot` from `/password/forgot` with `['email' => …]` and `Queue::fake()` unless noted:
- `it('links to the forgot page from the log-in page')`: `GET /login` sees `href="/password/forgot"` and "Forgot your password?"; `GET /password/forgot` is OK and shows `cf-turnstile`.
- `it('queues a link for each kind of working log-in')`: for `user`, `system_admin`, `leaving_user` factories; redirect back with the exact answer text in session `status`; `Queue::assertPushed(SendForgotLink::class, fn ($j) => $j->contactId === $id)`; audit `password_forgot_requested`.
- `it('matches the email in other letters and spaces')` (Review Focus 1): post `"  Ann@Example.ORG "` for log-in `ann@example.org`; pushed.
- `it('gives the same answer and queues nothing for an email without a working log-in')` (Review Focus 2 and 3): unknown email, a contact with `login => none`, a switched-off log-in and a withdrawn one; each gets the same `status`, `Queue::assertNothingPushed()`, audit `password_forgot_unknown`. Plus a no-log-in contact sharing a log-in's address: the log-in's job is pushed once.
- `it('queues one link per log-in in 15 minutes')`: two posts; one push; second audits `password_forgot_throttled` with the same `status`; `travel(16)->minutes()`; third pushes again.
- `it('refuses a sixth request from one address in an hour')`: five posts with different unknown emails from `REMOTE_ADDR` 203.0.113.9 succeed; the sixth has the per-address refusal error on `email`.
- `it('does not limit a whitelisted address')` (Review Focus 4): `config(['bms.ip_whitelist' => ['203.0.113.9']])`; six requests for six log-ins all push.
- `it('never counts a request towards an IP block')`: 11 unknown-email requests with `bms.forgot_max_per_ip_hour` set to 20; `IpBlock::count() === 0`.
- `it('needs the robot check')`: `$this->turnstileAnswer = ['success' => false]`; error on `cf-turnstile-response`; nothing pushed.
- `it('sends a logged-in person away')`: `actingAs` a user; `POST` redirects, nothing pushed.
- `it('lands a new log-in on My details after a forgot reset')`: no `Queue::fake`, `Mail::fake()`; a new invited user (`password_set_at` null, `details_confirmed_at` null); post forgot, take the token from the sent `PasswordLink`, set a password, log in, then `GET /` redirects to `/me`.
- `it('points a refused link to the forgot page')`: post a bad token to `/password/set`; the error says "Forgot your password?"; `GET /password/set/x` shows a link to `/password/forgot`.
- In `ChangeRoutesSweepTest`, add `'POST password/forgot' => 'guest only; a logged-in person is sent away and nothing changes'` to `SWEEP_ALLOWED`.

- [ ] **Step 2: Run, expect FAIL**

- [ ] **Step 3: Implement**

Routes inside the existing `RefuseBlockedIp` group: GET and POST `/password/forgot`, both with `guest`, the POST also with `throttle:login`. `show()` calls `TurnstileNotConfigured::check()` and returns the view (guest layout, same components as `login.blade.php`, button "Send me a link", a "Back to log in" link). `store()`: validate `email` (required, email) and `Turnstile::FIELD`. Unless the address is whitelisted, `RateLimiter::attempt('forgot-ip|'.IpGuard::subject($ip), config('bms.forgot_max_per_ip_hour'), fn () => true, 3600)` and throw the refusal text on `email` when it returns false. Look up the log-in by the constraints above. Then:
1. If there's no log-in, record `password_forgot_unknown`.
2. If there's one and `Cache::add(SendForgotLink::windowKey($id), true, config('bms.forgot_link_minutes') * 60)` fails, record `password_forgot_throttled`.
3. Otherwise record `password_forgot_requested` and `SendForgotLink::dispatch($id)`.

Every outcome redirects back with the answer text as `status`. Never call `IpGuard::recordFailure`. Log-in view: a "Forgot your password?" link under the button. `SetPasswordController` refusal: "This link has already been used, has expired, or is not valid. Ask for a new one with Forgot your password?". Set-password view: a "Forgot your password?" link to `/password/forgot` under the form.

- [ ] **Step 4: Run the file and the sweep test, expect PASS**

- [ ] **Step 5: Commit** — `git commit -m "Add the Forgot your password? page (#90)"`

### Task 4: Invitations without links, and no admin link button

**Files:**
- Modify: `modules/Core/Mail/Invitation.php`, `modules/Core/resources/views/mail/invitation.blade.php`, `modules/Core/Logins/InviteUser.php:89-101`, `modules/Core/Logins/ChangeLoginEmail.php`, `modules/Register/Http/Controllers/ContactLoginController.php` (`passwordLink`, `sendNewLink`, the failure message near line 227), `modules/Register/Http/Controllers/AddContactsController.php:80-81`, `modules/Register/routes/web.php:71`, `modules/Register/resources/views/contacts/_login.blade.php:62-64`
- Test: `modules/Core/tests/Feature/InvitationTest.php`, `LoginsTest.php:192`, `FirstLoginTest.php:30`, `modules/Register/tests/Feature/ContactPagesTest.php:246`, `modules/WorkHours/tests/Feature/CarerActsForTest.php:160-172`, `LoginEmailRaceTest.php` if it asserts mails

**Interfaces:**
- Produces: `new Invitation(string $name, string $inviter, string $loginUrl)`; `InviteUser::send(Contact $user, Contact $inviter): bool` (same signature, no token).

- [ ] **Step 1: Rewrite the tests**

- In `InvitationTest`, the first test asserts the invitation has no `/password/set/` in its rendered HTML and contains `route('login')` and "Forgot your password?". It then requests a link with `/password/forgot`, sets the password from the `PasswordLink`, and logs in. The render test (line ~271) checks the new constructor and wording.
- Delete every test of `POST /contacts/{id}/password-link` (InvitationTest 242, 306-313, 326, 338, 356-370, 381-401; LoginsTest 192; ContactPagesTest 246; CarerActsForTest 160-172). Add `it('has no password-link route')`, asserting `POST /contacts/{id}/password-link` as a system admin gets 404 (or 405), and that the log-in panel no longer shows "Send a new password link".
- `it('sends the invitation again when a system admin corrects an unused invitation email')`: `Mail::fake()`; a system admin PATCHes `/contacts/{id}` with a new email for a log-in with `password_set_at` null. Assert `Invitation` was sent to the new address, `LoginEmailChanged` to the old one, audit `invite_resent`, and `invited_at` updated.
- `it('sends no invitation when a log-in with a password changes its email')`: through `/me`, `Mail::assertNotSent(Invitation::class)`.
- The bulk-add failure test asserts the warning ends "Tell them to use Forgot your password? on the log-in page."

- [ ] **Step 2: Run the touched files, expect FAIL**

- [ ] **Step 3: Implement**

`Invitation` drops `$url` and `$days` for `$loginUrl`. Its view: "{{ $inviter }} has invited you to the Bend Management System (BMS). To choose your password, open the log-in page, choose Forgot your password? and enter this email address. We will send you a link." A button "Open the log-in page" goes to `$loginUrl`. `InviteUser::send` sends `new Invitation($user->name, $inviter->name, route('login'))` and makes no token. In `ChangeLoginEmail`, inside the existing `DB::afterCommit`, when `$user->hasLogin() && $user->password_set_at === null`:
1. call `app(InviteUser::class)->send($user, $actor)`;
2. on success, set `invited_at = now()`, save, and record `invite_resent` ("{actor} sent {name} ({email}) a new invitation.").

Remove the route, `passwordLink()`, `sendNewLink()`, the panel's form, and the now-unused imports. Both failure messages become "… could not be sent to {email}. Tell them to use Forgot your password? on the log-in page." (the bulk one lists the addresses as before).

- [ ] **Step 4: Run the full suite** — `./vendor/bin/sail pest` — expect PASS; then `./vendor/bin/sail npm run typecheck`

- [ ] **Step 5: Commit** — `git commit -m "Send invitations without a link and remove the admin link button (#90)"`

### Task 5: The docs

**Files:**
- Modify: `docs/hosting.md` (step 5 near line 168, "If every system admin is gone" near 173, "The scheduler cron job" near 114), `docs/superpowers/specs/2026-12-13-access-groups-design.md:75`, `README.md` and `CLAUDE.md` wherever they mention password links or the seeded invitation flow (grep `password link`, `password_link_days`, `Send a new password link`)

- [ ] **Step 1: Edit**

In `hosting.md` step 5:
- remove "BMS has no forgot-password email" and the paragraph's SSH route;
- say that a system admin who forgets their password uses Forgot your password? like everyone else;
- keep the advice to have two system admins.

"If every system admin is gone" adds that this is also the way in when the only system admin has lost their mailbox. The scheduler section adds that the same cron job sends forgot-password mail through the database queue (`QUEUE_CONNECTION=database`, the default), so the cron job must run for those mails to go out. In the access-groups spec, rewrite case 1 to the same effect and point to `2026-12-13-forgot-password-design.md`. Write in the carsten-voice style.

- [ ] **Step 2: Check** — `grep -rn "no \"forgot password\"\|no forgot-password\|password_link_days\|Send a new password link" docs README.md CLAUDE.md modules` prints nothing outside the forgot-password design and this plan

- [ ] **Step 3: Commit** — `git commit -m "Describe the forgot-password recovery in the hosting docs (#90)"`
