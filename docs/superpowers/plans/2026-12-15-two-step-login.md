# Two-step log-in Implementation Plan

Where this stands (16 December 2026): Built. A plan records how the work was done; for what holds now, read the design it implements. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every log-in that can reach other people's details asks for a six-digit authenticator code after the password; everyone else may opt in, and nobody who has it can switch it off.

**Architecture:** A new `Modules\Core\TwoStep` area holds the rule (who must use it), the code checker (wrapping `pragmarx/google2fa`), the set-up and reset actions, and two audited models. `LoginController` stops logging a person in after the password when they have two-step log-in and hands over to a code page. A `RequireTwoStep` middleware sends anyone who must set it up to the set-up page on every request. Views: a lock component on the access-group page, a section on My details, a status line and reset button on the contact's log-in panel.

**Tech Stack:** Laravel 13, PHP 8.3, MariaDB 11.4, Pest, Blade + htmx, Tailwind 4. New: `pragmarx/google2fa` (^8 or ^9, whichever supports PHP 8.3), `bacon/bacon-qr-code` (^3).

**Spec:** `docs/superpowers/specs/2026-12-15-two-step-login-design.md`

## Global Constraints

- Run everything through Sail: `./vendor/bin/sail pest`, `./vendor/bin/sail composer require`, `./vendor/bin/sail npm run typecheck`, `./vendor/bin/sail npm run build` (feature tests that render `@vite` need the build).
- Tests and typecheck pass before every commit. Every commit message names its sub-issue (`#<n>`). No Claude attribution anywhere.
- Config values, verbatim from the spec, in `config/bms.php`: `two_step_recovery_codes` => 10, `two_step_pending_minutes` => 5, `two_step_window` => 1. Never call `env()` for them.
- The second step never goes through email. No "remember this computer". Nobody switches two-step log-in off for themselves.
- Every record uses `RecordsAudit`; only `two_step_logins.last_used_step` and `two_step_recovery_codes.used_at` may be written in place (the spec's ruling). The secret, codes and hashes never reach an audit entry (`$auditHidden`).
- Code checks abilities only and never names an access group. System admin is a log-in kind, checked with `isSystemAdmin()`.
- Tailwind only, no CSS files; no plain JS. No DDL in tests.
- Mail wording (spec): set-up mail "Two-step log-in was set up for your BMS log-in on {date}. If this was not you, tell a system admin straight away."; reset mail "Your two-step log-in was reset by {name} on {date}. If you did not ask for this, tell a system admin straight away."
- Lock text (spec): "Needs two-step log-in". Group page line (spec): "Members must use two-step log-in because of: {labels, comma separated}".
- Audit: entries the models write through `RecordsAudit` use its actions (`create`, `update`, `withdraw`) with the spec's texts as summaries; `two_step_failed` and the changed `login` text are written explicitly with `AuditTrail::record`.

## Review Focus

1. A code typed with spaces ("123 456") or a recovery code typed in capitals or without its dash is accepted; both are normalised before checking. Owner: Task 5.
2. A pending second step for a log-in that was switched off, withdrawn or ended in the five minutes since the password is refused and sends the person to `/login`. Owner: Task 5.
3. Two browser tabs confirming set-up at once leave exactly one current `two_step_logins` row for the contact. Owner: Task 4.
4. An htmx request while set-up is required gets `HX-Redirect: /me/two-step`, never a page swapped into a fragment. Owner: Task 6.
5. A system admin cannot reset their own two-step log-in, from the page or by posting the route. Owner: Task 7.

---

### Task 0: Issue and branch

- [ ] **Step 1:** Ask the user before creating anything on GitHub. With their yes, create a parent issue "Two-step log-in" (labels `module:core`, `type:feature`, milestone M1) and one sub-issue per task 1 to 7 below, linking the spec. Record the numbers; each task's commits name its sub-issue.
- [ ] **Step 2:** `git switch develop && git pull && git switch -c feature/109-two-step-login`. Commit the spec and this plan: `git add docs/superpowers && git commit -m "Two-step log-in: design and plan (#109)"`.

---

### Task 1: Libraries, config, and who must use it

**Files:**
- Modify: `composer.json`, `composer.lock` (via `sail composer require pragmarx/google2fa bacon/bacon-qr-code`)
- Modify: `config/bms.php` (three keys above)
- Modify: `modules/Core/Access/AbilityDefinition.php` (add `public readonly bool $selfService = false` as the last constructor parameter)
- Modify: `modules/Core/Access/Abilities.php` (`edit-my-details`), `modules/Register/Access/RegisterAbilities.php` (`manage-own-tenancies`), `modules/WorkHours/Access/WorkHoursAbilities.php` (`record-own-hours`, `add-task`, `use-board`, `manage-convened-group-tasks`): pass `selfService: true`
- Create: `modules/Core/TwoStep/TwoStepRule.php`
- Test: `modules/Core/tests/Feature/TwoStepRuleTest.php`

**Interfaces:**
- Produces: `TwoStepRule` (bound as a singleton in `CoreServiceProvider`):
  - `needs(Contact $c): bool`: system admin, or `reasons($c) !== []`. A leaving user's abilities never count (a leaving system admin cannot exist).
  - `reasons(Contact $c): list<AbilityDefinition>`: abilities from `Access::abilitiesOf($c)` that are registered, not `selfService`, not `objectRule`, and whose module `ModuleRegistry::isOn()`. Empty for a leaving user.
  - `forGroup(AccessGroup $g): list<AbilityDefinition>`: the same filter over the group's current ticks.
  - `mustSetUp(Contact $c): bool`: defined in Task 3 (needs the model); in this task, add only `needs`, `reasons`, `forGroup`.

- [ ] **Step 1: Write the failing tests** in `TwoStepRuleTest.php` (`uses(RefreshDatabase::class)`):
  - `it('marks exactly the six self-service abilities')`: collect keys from `AbilityRegistry` where `selfService`; `toEqualCanonicalizing(['edit-my-details','manage-own-tenancies','record-own-hours','add-task','use-board','manage-convened-group-tasks'])`.
  - `it('needs two-step for every starter officer group and not for residents or house-sitters')`: dataset `finance-team, admin-team, bookkeepers, convenors, auditors` → `needs()` true for `Contact::factory()->inGroup($key)->create()`; `residents`, `house-sitters` (use `inNoGroup()->inGroup(...)` for the latter) → false.
  - `it('needs two-step for a system admin in no group')`: `Contact::factory()->inNoGroup()->create(['login' => LoginKind::SystemAdmin])` → true.
  - `it('ignores abilities of a switched-off module')`: a group with only `view-wh-periods` ticked; member needs it; switch `workhours` off the way `ModuleSwitchTest` does; `needs()` false and `reasons()` empty.
  - `it('ignores a leaving user\'s abilities')`: Finance Team member with `login` = `LoginKind::LeavingUser` → false.
  - `it('lists the reasons as ability definitions')`: Auditors member → `reasons()` keys contain `view-audit`, and never a self-service key.

- [ ] **Step 2:** Run `./vendor/bin/sail pest modules/Core/tests/Feature/TwoStepRuleTest.php`. Expected: FAIL (`TwoStepRule` not found).
- [ ] **Step 3:** Require the libraries, add the config keys, the flag and the six marks, and implement `TwoStepRule` (cache per contact id per request, like `Access`; `Access::forget()` need not clear it, since one request rarely changes ticks and then reads the rule).
- [ ] **Step 4:** Run the test file, then the whole suite (`./vendor/bin/sail pest`). Expected: PASS.
- [ ] **Step 5:** Commit: `Two-step log-in: abilities are locked unless self-service (#110)`.

---

### Task 2: The lock on the access-group page

**Files:**
- Create: `resources/views/components/two-step-lock.blade.php`
- Modify: `modules/Core/resources/views/access-groups/show.blade.php:86` (lock after the label), and above the ability list the "Members must use…" line
- Modify: `modules/Core/Http/Controllers/AccessGroupController.php` (pass `$locked = app(TwoStepRule::class)->forGroup($group)`)
- Test: `modules/Core/tests/Feature/AccessGroupsPageTest.php` (add cases)

**Interfaces:**
- Consumes: `TwoStepRule::forGroup()`, `AbilityDefinition::$selfService`.
- Produces: `<x-two-step-lock />`: an inline SVG padlock, `class="inline size-4 text-amber-500"`, `role="img"`, `aria-label="Needs two-step log-in"`, with `<title>Needs two-step log-in</title>`.

- [ ] **Step 1: Write the failing tests:**
  - `it('shows the lock after each ability that needs two-step log-in and not after self-service ones')`: as a Finance Team member, GET `/access-groups/residents`; inside `#ability-view-contacts` the response contains `Needs two-step log-in`; inside `#ability-edit-my-details` it does not (assert with `assertSeeInOrder` on the li fragments or by cutting the HTML between the two ids).
  - `it('says why members must use two-step log-in')`: GET `/access-groups/auditors` → `assertSee('Members must use two-step log-in because of:')` and `assertSee('See the audit trail')`.
  - `it('says nothing about two-step log-in for a group of self-service abilities')`: GET `/access-groups/residents` → `assertDontSee('Members must use two-step log-in')`.
- [ ] **Step 2:** Run `./vendor/bin/sail pest modules/Core/tests/Feature/AccessGroupsPageTest.php`. Expected: the three new cases FAIL.
- [ ] **Step 3:** Add the component, the lock (`@unless ($ability->selfService || $ability->objectRule) <x-two-step-lock /> @endunless`) and the line (only when `$locked !== []`).
- [ ] **Step 4:** `./vendor/bin/sail npm run build && ./vendor/bin/sail pest modules/Core/tests/Feature/AccessGroupsPageTest.php`. Expected: PASS.
- [ ] **Step 5:** Commit: `Two-step log-in: yellow lock on abilities that need it (#111)`.

---

### Task 3: Storage, the code checker and recovery codes

**Files:**
- Create: `modules/Core/database/migrations/2027_01_03_000001_create_two_step_tables.php`
- Create: `modules/Core/Models/TwoStepLogin.php`, `modules/Core/Models/TwoStepRecoveryCode.php`
- Create: `modules/Core/TwoStep/Authenticator.php`, `modules/Core/TwoStep/RecoveryCodes.php`
- Modify: `modules/Core/TwoStep/TwoStepRule.php` (add `mustSetUp`)
- Modify: `modules/Core/Privacy/CorePersonalData.php` (references; `endOnRemoval`)
- Test: `modules/Core/tests/Feature/TwoStepStorageTest.php`

**Interfaces:**
- Tables, following `2026_12_27_000001_create_access_groups_tables.php` (timestamps plus withdrawn columns):
  - `two_step_logins`: `id`, `contact_id` (FK contacts, indexed), `secret` (text, holds ciphertext), `confirmed_at` (datetime), `last_used_step` (unsigned bigint, nullable).
  - `two_step_recovery_codes`: `id`, `two_step_login_id` (FK), `code_hash` (string 255), `used_at` (datetime, nullable).
- `TwoStepLogin`: `RecordsAudit`, `$auditModule = 'core'`, `casts`: `secret` => `encrypted`, `confirmed_at`/`withdrawn_at` => datetime; `$auditHidden = ['secret', 'last_used_step']`. An `updating` guard (as in `AccessGroupAbility`) allows only the withdrawal columns, or only `last_used_step` (+`updated_at`).
  - `static currentFor(Contact $c): ?self`
  - `static everHad(Contact $c): bool` (any row, withdrawn or not)
  - `recoveryCodes(): HasMany` (current only), `codesLeft(): int` (current and unused)
  - `useStep(int $step): void`
  - `auditSummary('create')`: "{contact:N} set up two-step log-in."; `withdrawalSummary($reason)`: "Two-step log-in of {contact:N} was withdrawn: {reason}" (the reset writes its own entry, Task 7).
- `TwoStepRecoveryCode`: `RecordsAudit`, `$auditHidden = ['code_hash']`; guard allows only withdrawal columns or only `used_at`. `markUsed(): void`. `auditSummary('create')`: "Recovery code made for {contact:N}."; `auditSummary('update')`: "{contact:N} used a recovery code; {n} left." (`auditPersonOwner()` returns the login's `contact_id`.)
- `Authenticator` (singleton):
  - `newSecret(): string` (Google2FA `generateSecretKey(32)`)
  - `qrCodeSvg(string $email, string $secret): string` (otpauth URL with issuer `Bend BMS` and the email, rendered by Bacon's `SvgImageBackEnd`, 200px)
  - `acceptedStep(string $secret, string $code, ?int $lastStep): ?int`: strips spaces; six digits only; `verifyKeyNewer($secret, $code, $lastStep, config('bms.two_step_window'))`; returns the accepted step or null. A step at or below `$lastStep` is refused.
- `RecoveryCodes`:
  - `generate(): list<string>`: `config('bms.two_step_recovery_codes')` codes shaped `xxxxx-xxxxx` from `abcdefghjkmnpqrstuvwxyz23456789`, using `random_int`.
  - `normalise(string $typed): string`: lowercase, spaces removed, dash inserted after the fifth character if missing.
  - `store(TwoStepLogin $login, list<string> $codes): void`: one row each with `Hash::make`.
  - `use(TwoStepLogin $login, string $typed): bool`: finds a current unused row whose hash matches the normalised code and marks it used, inside a transaction with the login row locked.
  - `renew(TwoStepLogin $login, string $reason): list<string>`: withdraws current rows with the reason, stores and returns new ones.
- `TwoStepRule::mustSetUp(Contact $c): bool`: `TwoStepLogin::currentFor($c) === null && ($this->needs($c) || TwoStepLogin::everHad($c))`.
- `CorePersonalData::references()`: add `['two_step_logins', 'contact_id']` as KEPT, and `two_step_logins`, `two_step_recovery_codes` to the `withdrawn_by` ACTOR loop. `endOnRemoval()`: withdraw the current login and its current codes with the given reason.

- [ ] **Step 1: Write the failing tests:**
  - `it('stores the secret encrypted')`: create a `TwoStepLogin` with secret `'JBSWY3DPEHPK3PXP'`; `DB::table('two_step_logins')->value('secret')` is not that string, and the model reads it back.
  - `it('never puts the secret, a code or a hash in the audit trail')`: create a login and store generated codes; concatenate every `AuditEntry` text plus before/after JSON; it contains neither the secret, nor any plain code, nor any `code_hash`.
  - `it('refuses any edit except the step, the used time and withdrawal')`: changing `secret` on a saved login throws `LogicException`; changing `code_hash` on a code throws.
  - `it('accepts the current code once and refuses it again')`: `$step = acceptedStep($s, (new Google2FA)->getCurrentOtp($s), null)` is an int; `acceptedStep($s, same code, $step)` is null.
  - `it('accepts a code typed with a space')`: `"123 456"` form of the current code → int.
  - `it('makes ten codes in the agreed shape')`: `generate()` has 10 unique items matching `/^[a-hjkmnp-z2-9]{5}-[a-hjkmnp-z2-9]{5}$/`.
  - `it('uses a recovery code once, in any case and with or without its dash')`: `use($login, strtoupper(str_replace('-', '', $code)))` true; the same again false; `codesLeft()` is 9.
  - `it('must set up when needed or once had')`: Auditors member without a row → true; with a current row → false; Residents member → false; Residents member whose row was withdrawn → true.
  - `it('withdraws two-step log-in when a removal ends the log-in')`: call `app(PersonalDataRegistry::class)->endOnRemoval($c, 'Removal request #1')`; `currentFor($c)` is null.
  - The existing `PersonalDataDeclaredTest` must pass unchanged.
- [ ] **Step 2:** Run `./vendor/bin/sail pest modules/Core/tests/Feature/TwoStepStorageTest.php`. Expected: FAIL.
- [ ] **Step 3:** Implement the migration, models, `Authenticator`, `RecoveryCodes`, `mustSetUp` and the privacy changes.
- [ ] **Step 4:** Run the file and `PersonalDataDeclaredTest.php`. Expected: PASS.
- [ ] **Step 5:** Commit: `Two-step log-in: encrypted secrets, recovery codes, removal (#112)`.

---

### Task 4: Setting it up from My details

**Files:**
- Create: `modules/Core/TwoStep/SetUpTwoStep.php`
- Create: `modules/Core/Http/Controllers/TwoStepSetupController.php`
- Create: `modules/Core/resources/views/two-step/setup.blade.php`, `codes.blade.php`, `_my-details.blade.php`
- Create: `modules/Core/Mail/TwoStepSetUp.php`, `modules/Core/resources/views/mail/two-step-set-up.blade.php`
- Modify: `modules/Core/routes/web.php` (in the `auth` group)
- Modify: `modules/Register/resources/views/me/show.blade.php` (include `core::two-step._my-details` when `$isSelf`)
- Modify: `modules/Core/tests/Feature/ChangeRoutesSweepTest.php` (`SWEEP_OWN_REQUEST` gains `POST me/two-step` and `POST me/two-step/codes`: setting up one's own two-step log-in is a change a read-only log-in may make, about itself only)
- Test: `modules/Core/tests/Feature/TwoStepSetUpTest.php`

**Interfaces:**
- Consumes: `Authenticator`, `RecoveryCodes`, `TwoStepLogin`, `TwoStepRule`.
- Produces:
  - `SetUpTwoStep::confirm(Contact $c, string $secret, string $code): ?array` (list of plain recovery codes, or null when the code is wrong). In one transaction with the contact row locked: refuse (return the existing state as a `DomainException`) if a current login exists; create the login with `confirmed_at = now()` and `last_used_step` = the accepted step; store codes. After commit, mail `TwoStepSetUp` to `$c->email`.
  - Routes: `GET /me/two-step` → `show` (makes a secret and keeps it in session key `two_step.new_secret` until confirmed; redirects to `/me` if already set up); `POST /me/two-step` → `store` (field `code`); `GET /me/two-step/codes` → `codes` (shows codes from session flash `two_step.codes` once; without them redirects to `/me`); `POST /me/two-step/codes` → `renew` (field `code`, must be a current code; withdraws old codes with reason "New recovery codes made").
  - `_my-details` states: not set up → two sentences and a "Set up two-step log-in" link to `/me/two-step`; set up → "On since {j F Y}", "{n} recovery codes left", "If you lose your phone, ask a system admin to reset it.", and a small form to make new codes. No switch-off control in any state.
  - `setup.blade.php`: the QR code, the secret as text in groups of four, the names Google Authenticator, Microsoft Authenticator and 2FAS, and the `code` field.
  - `codes.blade.php`: the codes, a `<button type="button" data-print>` (in `resources/ts/app.ts`, a click on any `[data-print]` calls `window.print()`), and a GET form to `/me` with a required checkbox "I have saved these codes".

- [ ] **Step 1: Write the failing tests:**
  - `it('shows a QR code and the secret as text')`: as a Residents member, GET `/me/two-step` → `assertSee('<svg', false)` and the session's `two_step.new_secret` appears in the page.
  - `it('refuses a wrong code and saves nothing')`: POST `code=000000` → errors on `code`; `TwoStepLogin::count()` is 0.
  - `it('sets up with a right code, shows ten codes once and mails the person')`: `Mail::fake()`; POST the current OTP → redirect `/me/two-step/codes`; GET it shows 10 codes; GET again redirects to `/me`; `Mail::assertSent(TwoStepSetUp::class)`; one current `TwoStepLogin`.
  - `it('keeps exactly one two-step log-in when set-up is confirmed twice')`: with `$step = intdiv(time(), 30)`, call `SetUpTwoStep::confirm` with `(new Google2FA)->oathTotp($secret, $step)`, then again with `oathTotp($secret, $step + 1)` (inside the window, so only the existing-login check can refuse it); the second throws `DomainException`; `TwoStepLogin::current()->where('contact_id', $c->id)->count()` is 1.
  - `it('offers no way to switch it off')`: with a current login, GET `/me` → `assertSee('On since')` and `assertDontSee('Switch off two-step')`; there is no route matching `me/two-step` with DELETE (`Route::getRoutes()` check).
  - `it('makes new recovery codes only with a current code')`: wrong code → error; right code → redirect to codes page; old codes no longer `use()`.
  - `it('shows nothing about two-step log-in on another person\'s page')`: as a carer (a `CarerLink` in force) viewing GET `/me?person={cared-for id}` → `assertDontSee('Two-step log-in')`.
- [ ] **Step 2:** Run the file. Expected: FAIL.
- [ ] **Step 3:** Implement action, controller, routes, views, mail, the print hook and the sweep-list change.
- [ ] **Step 4:** `./vendor/bin/sail npm run typecheck && ./vendor/bin/sail npm run build && ./vendor/bin/sail pest modules/Core/tests/Feature/TwoStepSetUpTest.php modules/Core/tests/Feature/ChangeRoutesSweepTest.php`. Expected: PASS.
- [ ] **Step 5:** Commit: `Two-step log-in: set up from My details, recovery codes (#113)`.

---

### Task 5: The second step at log-in

**Files:**
- Create: `modules/Core/Security/LoginThrottle.php` (the pause logic moved out of `LoginController`)
- Modify: `modules/Core/Http/Controllers/LoginController.php`
- Create: `modules/Core/Http/Controllers/TwoStepChallengeController.php`, `modules/Core/resources/views/auth/two-step.blade.php`
- Modify: `modules/Core/routes/web.php` (inside the `RefuseBlockedIp` group)
- Modify: `modules/Core/tests/Feature/ChangeRoutesSweepTest.php` (`SWEEP_ALLOWED['POST login/two-step']` = 'the second log-in step; it changes nothing without a pending log-in and a right code')
- Test: `modules/Core/tests/Feature/TwoStepLoginTest.php`

**Interfaces:**
- `LoginThrottle` (same keys and config as today: `email|ip`, `lock|email|ip`, `bms.login_max_attempts`, `bms.login_lockout_minutes`, the `login_paused` audit and the "Too many wrong tries…" message):
  - `ensureNotLocked(string $email, string $ip): void` (throws the `ValidationException` on `email`)
  - `fail(string $email, string $ip): void` (hit, maybe lock, and `IpGuard::recordFailure`)
  - `clear(string $email, string $ip): void`
- `LoginController::login`: after validation and `ensureNotLocked`, check the password with `Auth::validate()` using today's constraints, then `Auth::getProvider()->retrieveByCredentials()` for the contact. Wrong → today's failure path through `fail()`. Right and `TwoStepLogin::currentFor($user)` exists → put `two_step.pending` = `['contact' => id, 'at' => now()->timestamp, 'intended' => <today's intended>]` in the session (regenerate the session id) and redirect to `/login/two-step`; do not clear the throttle yet. Right and no two-step → `clear()`, `Auth::login($user)`, regenerate, audit `login` and redirect exactly as today.
- `TwoStepChallengeController`:
  - `show()`: without a pending entry, or older than `bms.two_step_pending_minutes`, forget it and redirect to `/login` with "Please log in again.". Renders a field `code` and a link "Use a recovery code instead" (same page, field `recovery`).
  - `verify()`: Turnstile is not asked again. Re-load the contact with today's log-in constraints (active, not withdrawn, log-in not None); if it fails, forget pending and redirect `/login` with today's switched-off message. `ensureNotLocked`; then `Authenticator::acceptedStep()` against `last_used_step` (on success `useStep()`), or `RecoveryCodes::use()`. Wrong → `fail()`, audit `two_step_failed` "Wrong two-step code for {email}." with `AuditTrail::emailSlot`, error on the field. Right → `clear()`, forget pending, `Auth::login`, regenerate, audit `login` with "{ref} logged in with two-step log-in." or "{ref} logged in with a recovery code.", redirect to the stored intended URL using today's `/partials/` rule.

- [ ] **Step 1: Write the failing tests** (helper in the file: `withTwoStep(Contact $c): string` creates a login with a known secret and returns it; `otp($secret)` returns `(new Google2FA)->getCurrentOtp($secret)`):
  - `it('logs in as today when the person has no two-step log-in')`: Residents member → redirect `/`, authenticated.
  - `it('asks for the code after a right password and is not logged in yet')`: redirect `/login/two-step`; `assertGuest()`; GET `/` redirects to `/login`.
  - `it('logs in with the right code and writes the login text')`: POST `/login/two-step` with `otp` → redirect `/`; authenticated; last `login` entry text contains "with two-step log-in".
  - `it('refuses a code used once already')`: log in fully, log out, log in again with the same code within the step → error, guest.
  - `it('accepts a code typed with a space')`: `substr($c,0,3).' '.substr($c,3)` → logged in.
  - `it('logs in with a recovery code once')`: text contains "with a recovery code"; same code next time → error.
  - `it('counts wrong codes like wrong passwords and pauses after five')`: five wrong codes → the sixth attempt, even with the right code, gets "Too many wrong tries"; five `two_step_failed` entries; `IpGuard` failures recorded (assert on the `ip_blocks` row or the cache count the way `LoginHardeningTest` does).
  - `it('sends a stale pending step back to the password')`: password, `$this->travel(6)->minutes()`, POST right code → redirect `/login`, guest.
  - `it('refuses the code when the log-in was switched off meanwhile')`: password, then set `active = false` through the model the way `LoginFlagTest` does, POST right code → redirect `/login`, guest.
  - `it('still asks for the code after a forgot-password reset')`: set a new password through `/password/set` with a valid token, then log in → redirect `/login/two-step`.
  - Existing `LoginTest.php`, `LoginHardeningTest.php`, `ForgotPasswordTest.php` pass unchanged.
- [ ] **Step 2:** Run the file. Expected: FAIL.
- [ ] **Step 3:** Extract `LoginThrottle` (no behaviour change; run `LoginTest`/`LoginHardeningTest` before going on), then change `LoginController`, add the controller, view and routes.
- [ ] **Step 4:** Run the new file plus the three existing log-in test files and the sweep test. Expected: PASS.
- [ ] **Step 5:** Commit: `Two-step log-in: ask for the code after the password (#114)`.

---

### Task 6: Sending people to set-up

**Files:**
- Create: `modules/Core/Http/Middleware/RequireTwoStep.php`
- Modify: `bootstrap/app.php` (append to `web` right after `EnsureActive`, before `LeavingUserLimits`)
- Modify: `modules/Core/Http/Middleware/LeavingUserLimits.php` (`ALLOWED` gains `GET me/two-step`, `POST me/two-step`, `GET me/two-step/codes`, `GET login/two-step`, `POST login/two-step`)
- Modify: `tests/TestCase.php` (see below)
- Test: `modules/Core/tests/Feature/TwoStepRequiredTest.php`

**Interfaces:**
- `RequireTwoStep::handle`: for an authenticated `Contact` where `TwoStepRule::mustSetUp()` is true, let through only `me/two-step`, `me/two-step/*` and `logout`; otherwise an htmx request (`HX-Request: true`) gets `204` with `HX-Redirect: /me/two-step`, any other request a redirect to `/me/two-step`.
- `Tests\TestCase`: in `setUp()`, `$this->withoutMiddleware(RequireTwoStep::class)`, so the existing ~800 `actingAs` tests keep testing what they test. Add `protected function enforceTwoStep(): void { $this->app->offsetUnset(RequireTwoStep::class); }`. Every test about two-step enforcement calls it in `beforeEach`. (The second step itself lives in the log-in controllers, so log-in tests need no switch.)

- [ ] **Step 1: Write the failing tests** (`beforeEach(fn () => $this->enforceTwoStep())`):
  - `it('sends an officer without two-step log-in to set-up from any page')`: Auditors member, `actingAs`, GET `/` and GET `/audit` → redirect `/me/two-step`.
  - `it('lets them reach set-up and log out')`: GET `/me/two-step` OK; POST `/logout` redirects `/login`.
  - `it('answers htmx with HX-Redirect')`: GET `/` with header `HX-Request: true` → status 204, header `HX-Redirect` = `/me/two-step`.
  - `it('leaves a resident without two-step log-in alone')`: Residents member → GET `/` OK.
  - `it('sends a person who joins an officer group mid-session on their next click')`: Residents member, GET `/` OK; add to Bookkeepers through `AccessGroup::addMember`; GET `/` → redirect `/me/two-step`.
  - `it('sends a person whose two-step log-in was reset to set-up even if they do not need it')`: Residents member with a withdrawn login row → redirect.
  - `it('lets a leaving user whose two-step log-in was reset reach set-up')`: leaving user with a withdrawn row → GET `/me/two-step` OK.
  - `it('sends a module\'s officers to set-up when the module is switched on')`: group with only `view-wh-periods`, module off → GET `/` OK; switch on → redirect.
- [ ] **Step 2:** Run the file. Expected: FAIL.
- [ ] **Step 3:** Implement the middleware, registration, leaving-user routes and the `TestCase` change.
- [ ] **Step 4:** Run the whole suite: `./vendor/bin/sail pest`. Expected: PASS.
- [ ] **Step 5:** Commit: `Two-step log-in: officers must set it up before anything else (#115)`.

---

### Task 7: Status and reset

**Files:**
- Create: `modules/Core/TwoStep/ResetTwoStep.php`
- Create: `modules/Core/Mail/TwoStepWasReset.php`, `modules/Core/resources/views/mail/two-step-reset.blade.php`
- Create: `modules/Core/Console/ResetTwoStep.php` (command class; register it where `MakeSystemAdmin` is registered)
- Create: `modules/Core/resources/views/two-step/_status.blade.php`
- Modify: `modules/Register/resources/views/contacts/_login.blade.php` (include `core::two-step._status` under the access groups line)
- Modify: `modules/Register/Http/Controllers/ContactLoginController.php` (add `resetTwoStep`), `modules/Register/routes/web.php` (`POST /contacts/{contact}/two-step/reset`, name `contacts.two-step.reset`)
- Test: `modules/Core/tests/Feature/TwoStepResetTest.php`

**Interfaces:**
- `ResetTwoStep::reset(Contact $person, ?Contact $by, string $reason): void`: refuses (`DomainException`) when `$by` is `$person`, or when there is no current login. In one transaction: withdraw the current login and its current codes with the reason; audit `two_step_reset` "{by ref} reset {person ref}'s two-step log-in: {reason}." or, when `$by` is null, "{person ref}'s two-step log-in was reset from the server (bms:reset-two-step): {reason}." After commit, mail `TwoStepWasReset` to `$person->email` with the actor's name ("the server" when null) and today's date.
- `_status` shows, to anyone who can see the panel: "Two-step log-in: on since {date}, {n} recovery codes left", or "not set up", plus "Required because of: {labels}" / "Required: system admin" when `TwoStepRule::needs()`. A system admin viewing someone else with a current login sees a form (`hx-post` to the route, `reason` required, max 200, `hx-confirm`) "Reset two-step log-in".
- `resetTwoStep(Request, Contact)`: `abort_unless(isSystemAdmin)`, `abort_if(self)`, validate `reason`, call the action, return the panel the way `flag()` does (`panelOr`).
- Command: `bms:reset-two-step {email} {reason}`; finds the contact like `MakeSystemAdmin`; refuses an unknown email, a contact without a log-in, and one with no current two-step log-in, with a clear message each; calls `reset($person, null, $reason)`.

- [ ] **Step 1: Write the failing tests:**
  - `it('shows the state on the contact page')`: as a system admin, GET `/contacts/{id}` for an Auditors member with a login → `assertSee('on since')`, `assertSee('Required because of:')`.
  - `it('lets a system admin reset someone with a reason, audits it and mails them')`: `Mail::fake()`; POST reason → `currentFor()` null; codes withdrawn; an entry with action `two_step_reset` whose text contains the reason; `Mail::assertSent(TwoStepWasReset::class)`.
  - `it('refuses a reset by anyone but a system admin')`: Finance Team member (not system admin) → 403.
  - `it('refuses a system admin resetting their own')`: POST for self → 403; `ResetTwoStep::reset($admin, $admin, 'x')` throws `DomainException`.
  - `it('makes the person set up again at next log-in even if they do not need it')`: Residents member reset → `mustSetUp()` true.
  - `it('resets from the server and says so')`: `$this->artisan('bms:reset-two-step', ['email' => $c->email, 'reason' => 'Lost phone'])->assertSuccessful()`; entry text contains "from the server"; mail sent.
  - `it('refuses the command for an email without two-step log-in')`: `->assertFailed()` and the output names the reason.
- [ ] **Step 2:** Run the file. Expected: FAIL.
- [ ] **Step 3:** Implement the action, mail, partial, controller method, route and command.
- [ ] **Step 4:** `./vendor/bin/sail npm run build && ./vendor/bin/sail pest`. Then `./vendor/bin/sail npm run typecheck`. Expected: all PASS.
- [ ] **Step 5:** Commit: `Two-step log-in: status, reset by a system admin or from the server (#116)`.

---

### Task 8: Finish

- [ ] **Step 1:** Add to `docs/hosting.md` under the system-admin recovery paragraph: `bms:reset-two-step <email> "<reason>"` for a system admin who has lost their phone and codes, and that it mails the person.
- [ ] **Step 2:** By hand on the local stack (`scripts/start.sh`, then `sail artisan migrate:fresh --seed`): log in as `auditors@example.test`, set up with a real authenticator app, log out, log in with a code, log in with a recovery code, reset from `finance-team@example.test` (system admin), confirm the mails in Mailpit.
- [ ] **Step 3:** Commit the docs change (`#109`), push the branch, and open one pull request into `develop` with `.github/pull_request_template.md`, closing the parent and its sub-issues.
