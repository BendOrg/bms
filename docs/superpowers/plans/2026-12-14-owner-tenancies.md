# Owners Manage the Tenancies on Their Lot: Implementation Plan

Where this stands (16 December 2026): Built. A plan records how the work was done; for what holds now, read the design it implements. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A current owner of a lot can move tenants in (an email-first wizard), move them out, change a tenancy's managing agent and withdraw a tenant stay, each change logged on a "Changes by owners" list for the Admin Team.

**Architecture:** The move rules leave `OccupancyController`/`WithdrawController` for one shared class, `Modules\Register\Register\Moves`, used by the officers' pages and new owner pages. A new ability `manage-own-tenancies` plus a gate `manage-tenancies-on` (ability and current ownership of the lot) guards the owner pages. Every owner change writes an audited `owner_changes` row that officers mark as checked.

**Tech Stack:** Laravel 13, PHP 8.3, Pest via Sail, Blade + htmx 2, Tailwind 4.

**Spec:** `docs/superpowers/specs/2026-12-14-owner-tenancies-design.md`

## Global Constraints

- Every commit message names `#99`. Commits, code and docs carry no tool attribution.
- Code checks abilities only and never names an access group (CLAUDE.md rule 8). The starter-group mapping in `modules/Core/Access/StarterGroups.php` is the one place groups and abilities meet.
- Every change is audited, nothing is deleted, records are withdrawn rather than edited, and audited models are saved through model instances (rules 2, 3, 9, 10). Audit summaries never contain a name, email or address.
- A missing setting stops with a clear message; nothing falls back to a default (rule 1). The work-hours role-help setting check applies only while the work hours module is on, as on the officers' form today.
- No DDL in tests; migrations only in `modules/Register/database/migrations/`.
- Owner pages never show a person's details beyond **name and address for service, read-only**, and only for a known email in the wizard.
- Owners act only on **tenant** stays, only on a lot they own today, and never end or change a stay in another lot's household.
- New ability: key `manage-own-tenancies`, label "Move tenants in and out of a lot you own", ticked for the Residents starter group only.
- Look-up limit: `config('bms.owner_lookups_per_day')`, value `10`, counted per owner per day, refusals included. Message: "Too many look-ups today. Try again tomorrow, or ask the Admin Team."
- Refusal message for anything the owner may not do in the wizard: "We can't add this person here. Ask the Admin Team."
- The officers' existing move-in, move-out, withdraw and managing-agent tests must pass unchanged.
- Run `./vendor/bin/sail pest --parallel` (the `CheckAuditTrailTest` "Short write to the backup file" failure under parallel is a known flake; re-run that file alone), `./vendor/bin/sail npm run typecheck` and `./vendor/bin/sail bin pint` before each commit.

## Review Focus

1. An owner of Lot A posting to a stay id that belongs to Lot B (or to a household of no current lot), under Lot A's URL: 404, nothing changes.
2. A forged step-2 post (a `contact_id`, a `role` other than tenant, or an email that differs from step 1's look-up): BMS re-looks-up the email, ignores any role, and applies the same refusals.
3. The email typed with capitals and spaces (`  Sam@Example.TEST `): it matches the contact stored as `sam@example.test`.
4. An ownership ending today (`owned_to` = today), a withdrawn ownership and a leaving user: all refused (403) on every owner route.
5. Withdrawing the tenant stay that holds the household's bills tick, or one that ended before the owner's ownership began: the first behaves exactly as the officers' withdrawal does; the second is refused (403).

---

### Task 1: The shared `Moves` class

Moves the move-in, move-out, withdraw-stay and managing-agent rules into one class so both sets of pages use them. The officers' behaviour does not change.

**Files:**
- Create: `modules/Register/Register/Moves.php`
- Modify: `modules/Register/Http/Controllers/OccupancyController.php` (moveIn, moveOut, managingAgent, leaveOtherHomes, settingError, latestMoveIn, today, blankToNull move out)
- Modify: `modules/Register/Http/Controllers/WithdrawController.php` (`occupancy`)
- Test: `modules/Register/tests/Feature/MovesTest.php`; guard: `MovingTest.php`, `MoveInFromElsewhereTest.php`, `AgentsTest.php`, `WithdrawMistakesTest.php`, `ReceivesBillsTest.php`, `FinalAccountsTest.php`, `WithoutWorkHoursTest.php`

**Interfaces:**
- Produces, in `Modules\Register\Register\Moves` (resolved from the container):
  - `moveIn(Household $household, array $data, bool $moveOutElsewhere): array` returning `[Occupancy $occupancy, Collection<int, string> $leftFrom, bool $raised]`. `$data` keys: either `contact_id`, or `first_name`, `last_name`, `email`, `phone`, `address_for_service`; plus `role`, `moved_in`, `expected_until`, `managing_agent`. Runs in its own transaction with today's household lock and throws today's `ValidationException`s (`contact_id`, `lives_elsewhere`, `setting`). A new person's email is lower-cased; blank strings become null.
  - `moveOut(int $occupancyId, string $movedOut, ?string $notes): array` returning `[Occupancy $occupancy, bool $raised]`; locks the open stay, `findOrFail` on a current stay with `moved_out` null.
  - `withdrawStay(int $occupancyId, string $reason): Occupancy`; also withdraws the stay's open final accounts, as `WithdrawController::occupancy` does today.
  - `setManagingAgent(int $occupancyId, ?string $agent): Occupancy`; refuses (404) a stay that is not a tenant, is withdrawn or has ended, as today.
  - `settingErrorFor(string $movedIn): ?string`; null while work hours is off.
  - `latestMoveIn(): string` and `today(): string` (Australia/Sydney, `Y-m-d`).

- [ ] **Step 1: Write `MovesTest`** with these cases, using `PolicyFixture::set('work-contributions', ['wh.roles_owing' => 'owner,tenant,family'], '2020-01-01')` in `beforeEach` as `AgentsTest` does:
  - `it('moves a new person in, lower-casing the email and keeping the address for service')`: `moveIn($household, ['first_name' => 'Sam', 'last_name' => 'Renter', 'email' => ' Sam@Example.TEST ', 'address_for_service' => 'PO Box 1', 'role' => 'tenant', 'moved_in' => '2026-01-10', 'managing_agent' => 'Bellingen Realty'], false)`; expect the contact's email `sam@example.test`, `address_for_service` `PO Box 1`, the stay's `managing_agent` `Bellingen Realty`, `$leftFrom` empty, `$raised` false.
  - `it('refuses to move someone in who lives elsewhere without the say-so')`: expect a `ValidationException` with key `lives_elsewhere`.
  - `it('moves a tenant out and raises a final account')`: `$raised` true and a `FinalAccount` row for the stay.
  - `it('withdraws a stay with its open final account')`: both have `withdrawn_at` set and the reason stored.
  - `it('refuses a managing agent on a family stay')`: `ModelNotFoundException`.

- [ ] **Step 2: Run** `./vendor/bin/sail pest modules/Register/tests/Feature/MovesTest.php`. Expected: FAIL, class `Moves` not found.

- [ ] **Step 3: Create `Moves`** by moving the bodies out of the two controllers; the controllers keep their `Gate::authorize`, request validation, messages and redirects, and call `Moves`. Add `address_for_service` to the new-person branch of `moveIn` (blank to null).

- [ ] **Step 4: Run** `MovesTest` and every guard file listed above. Expected: all PASS, with no change to any guard file.

- [ ] **Step 5: Full suite, typecheck, Pint, commit** `Move the move rules into one shared class (#99)`.

---

### Task 2: The ability, the gate and the `owner_changes` record

**Files:**
- Create: `modules/Register/database/migrations/2026_12_31_000001_create_owner_changes.php`
- Create: `modules/Register/Models/OwnerChange.php`
- Create: `modules/Register/Register/OwnerTenancies.php`
- Modify: `modules/Register/Access/RegisterAbilities.php`, `modules/Core/Access/StarterGroups.php`, `modules/Register/Privacy/RegisterPersonalData.php`, `config/bms.php`
- Test: `modules/Register/tests/Feature/OwnerTenancyGateTest.php`; update the ability counts in `RegisterAbilitiesTest.php` and any starter-group count test that fails

**Interfaces:**
- Produces:
  - Table `owner_changes`: `id`, `lot_id` (FK lots), `owner_contact_id` (FK contacts), `kind` (string 20), `occupancy_id` (nullable FK occupancies), `contact_id` (nullable FK contacts), `checked_by` (nullable FK contacts), `checked_at` (nullable datetime), timestamps.
  - `OwnerChange` model with `RecordsAudit`; constants `KINDS = ['moved_in' => 'Moved a tenant in', 'moved_out' => 'Moved a tenant out', 'withdrew' => 'Withdrew a tenant stay', 'managing_agent' => 'Changed a managing agent', 'looked_up' => 'Looked up an email', 'refused' => 'Was refused a look-up']`; `static record(Lot $lot, Contact $owner, string $kind, ?Occupancy $occupancy = null, ?Contact $person = null): self`; `markChecked(Contact $by): void` (sets both columns once, saved through the instance; a second call does nothing); `scopeUnchecked`. Audit summary: `Owner change #{id}: {kind} on lot #{lot_id}` for create, `Owner change #{id} checked` for the check; no names.
  - `OwnerTenancies` (container-resolved): `ownershipOf(Contact $c, Lot $lot): ?LotOwner` (the person's current, not withdrawn ownership of the lot: `owned_from <= today` and `owned_to` null or after today); `mayManage(Contact $c, Lot $lot): bool` (has `manage-own-tenancies`, is not a leaving user, `ownershipOf` not null); `overlapsOwnership(Contact $c, Occupancy $o): bool` (any non-withdrawn ownership of `$o`'s lot by `$c` with `owned_from < (moved_out ?? ∞)` and `(owned_to ?? ∞) > moved_in`).
  - Gate `manage-tenancies-on` `(Contact $user, Lot $lot)` returning `mayManage`.
  - Ability `manage-own-tenancies` (module `register`, label "Move tenants in and out of a lot you own", description "Move tenants in and out of a lot you own, change their managing agent and withdraw a tenant stay on it. Every change is logged for the Admin Team.").
  - `config('bms.owner_lookups_per_day')` = `10`.
  - `RegisterPersonalData`: add `owner_changes` to its table list and `ContactReference::KEPT` for `owner_contact_id`, `contact_id` and `checked_by`.

- [ ] **Step 1: Write `OwnerTenancyGateTest`:**
  - `it('lets a current owner in the Residents group manage their lot')`: true.
  - `it('refuses a person who owns another lot')`, `it('refuses an ownership ending today')` (`owned_to` = today), `it('refuses a withdrawn ownership')`, `it('refuses a leaving user')`, `it('refuses an owner without the ability')` (owner in no group): all false.
  - `it('allows a system admin only on a lot they own')`.
  - `it('says whether a stay overlaps the ownership')`: stay 2020–2021 vs ownership from 2023: false; stay from 2022 still open vs ownership from 2023: true.
  - `it('records an owner change and marks it checked once, audited without names')`: two `markChecked` calls leave the first `checked_by`; the audit summaries match the formats above and contain no first or last name.

- [ ] **Step 2: Run it.** Expected: FAIL.

- [ ] **Step 3: Implement** the migration, model, `OwnerTenancies`, the gate, the ability, the Residents mapping, the personal-data declaration and the config value.

- [ ] **Step 4: Run** `OwnerTenancyGateTest`, `RegisterAbilitiesTest` and the personal-data declaration test (the test that fails on undeclared contact columns). Expected: PASS.

- [ ] **Step 5: Full suite, typecheck, Pint, commit** `Add the owner ability, its gate and the owner changes record (#99)`.

---

### Task 3: The owner pages

**Files:**
- Create: `modules/Register/Http/Controllers/OwnerTenancyController.php`
- Create: views in `modules/Register/resources/views/owner/`: `email.blade.php` (step 1), `details.blade.php` (step 2), `move-out.blade.php`
- Modify: `modules/Register/routes/web.php`, `modules/Register/resources/views/lots/show.blade.php`
- Test: `modules/Register/tests/Feature/OwnerTenanciesTest.php`

**Interfaces:**
- Consumes: `Moves` (Task 1); `OwnerTenancies`, `OwnerChange`, gate `manage-tenancies-on`, `config('bms.owner_lookups_per_day')` (Task 2).
- Produces routes (all `Gate::authorize('manage-tenancies-on', $lot)` first; the lot must be current, else 404; a stay must be a tenant stay in one of the lot's households, else 404):
  - `GET /my-lots/{lot}/tenants/new`: step 1. 404 when the lot has no current household.
  - `POST /my-lots/{lot}/tenants/lookup` (`email` required, email): throttled with `RateLimiter` key `owner-lookup:{owner id}`, decay 86400 seconds; renders step 2.
  - `POST /my-lots/{lot}/tenants` (`email`, `moved_in`, `expected_until`, `managing_agent`, `household_id` when the lot has several current households; for a new person also `first_name`, `last_name`, `address_for_service`): re-runs the look-up, then `Moves::moveIn(..., role 'tenant', moveOutElsewhere false)`.
  - `GET|POST /my-lots/{lot}/stays/{occupancy}/move-out` (`moved_out`, `notes`): `moved_in` must be on or before today, else 404.
  - `POST /my-lots/{lot}/stays/{occupancy}/managing-agent` (`managing_agent`).
  - `POST /my-lots/{lot}/stays/{occupancy}/withdraw` (`reason` required): 403 unless `overlapsOwnership`.
- Look-up rule: current people (not withdrawn, not removed, not waiting for removal, not organisations) whose email equals `Str::lower(trim($email))`. None: blank form. Exactly one: show name and address for service ("No address for service given" when empty) read-only with "Already in BMS", write `OwnerChange` `looked_up` with the person. More than one, or a match that is an organisation, withdrawn, removed or waiting: the refusal message, `OwnerChange` `refused` with no person. Each look-up (all three cases) counts towards the limit.
- Step-2 refusals for a known person, each with the refusal message: already lives in the chosen household; lives in any other household as a home (`! isStay()`, `moved_out` null); is a current owner of this lot.
- New person: created inside `Moves::moveIn`, with the email lower-cased; concurrent creation guarded by locking the matching contacts (`lockForUpdate` on `contacts` where email = the email) inside the transaction before deciding new versus known.
- Every successful action writes one `OwnerChange` (`moved_in`, `moved_out`, `withdrew`, `managing_agent`) with the occupancy and the tenant, and redirects to `/register/lots/{lot}` with a status.
- Lot page, for `@can('manage-tenancies-on', $lot)`: "Move a tenant in" (only when the lot has a current household); under each current or future tenant stay "Change managing agent" (the existing `register::partials.agent-form` pointed at the owner route); "Move out" when `moved_in` is on or before today; "Withdraw" (reason field) when `overlapsOwnership`. The managing-agent text is shown to these owners as well as to `view-register` holders. Officers keep their own controls; a person with both sees the officers' controls only.

- [ ] **Step 1: Write `OwnerTenanciesTest`** (owner = contact in `residents` with a current `LotOwner`; lot with one household unless stated):
  - `it('moves a new tenant in through the wizard')`: lookup with `  Sam@Example.TEST ` shows a blank form; store creates contact `sam@example.test`, a tenant stay with the managing agent and an `OwnerChange` `moved_in`.
  - `it('shows a known person read-only and moves them in')`: response contains the name and address for service and "Already in BMS", not their phone; `OwnerChange` `looked_up` then `moved_in`; the person's details are unchanged even when the post carries `first_name` and `phone`.
  - `it('refuses several matches, an organisation and a waiting removal')`: each shows the refusal message and writes `refused` with `contact_id` null.
  - `it('refuses a person who lives in another household as a home')`, `it('refuses a current owner of the lot as their own tenant')`, `it('lets a visitor elsewhere move in')`.
  - `it('ignores a forged role and contact id')`: post `role=family`, `contact_id={someone}` with a new email: a new contact, stay role `tenant`.
  - `it('accepts a moving-in date years in the past')`: `2019-03-01`.
  - `it('stops the eleventh look-up of the day')`: ten look-ups pass, the eleventh shows "Too many look-ups today. Try again tomorrow, or ask the Admin Team."
  - `it('moves a tenant out, changes the managing agent and withdraws a stay')`: each writes its `OwnerChange`; withdrawing a stay that started and ended within the ownership works.
  - `it('refuses to withdraw a stay from before the ownership')`: 403.
  - `it('withdraws the stay that holds the bills tick as an officer would')`: the result (tick, final accounts) matches withdrawing the same stay through `/register/occupancies/{id}/withdraw`.
  - `it('refuses a family stay and another lot\'s stay')`: move-out and agent routes 404.
  - `it('refuses a former owner, a leaving user and a non-owner')`: 403 on step 1 and on the store route.
  - `it('offers no move-in to a lot without a household')`: step 1 404, no button on the lot page.
  - `it('shows the owner controls on the lot page and hides them from a tenant')`.

- [ ] **Step 2: Run it.** Expected: FAIL.

- [ ] **Step 3: Implement** the controller, routes, views (same layout and form components as `occupancies/move-in.blade.php`) and the lot-page changes.

- [ ] **Step 4: Run** `OwnerTenanciesTest`, `LotPageTest`, `MovingTest`, `AgentsTest`. Expected: PASS.

- [ ] **Step 5: Full suite, typecheck, Pint, commit** `Let owners move tenants in and out of their lot (#99)`.

---

### Task 4: The officers' list

**Files:**
- Create: `modules/Register/Http/Controllers/OwnerChangeController.php`, `modules/Register/resources/views/owner-changes/index.blade.php`
- Modify: `modules/Register/routes/web.php`, `resources/views/layouts/app.blade.php`
- Test: `modules/Register/tests/Feature/OwnerChangesTest.php`

**Interfaces:**
- Consumes: `OwnerChange` (Task 2).
- Produces: `GET /owner-changes` and `POST /owner-changes/{change}/checked`, both `Gate::authorize('edit-register')`. The page lists unchecked changes first, then the last 100 checked ones, each with when (`j M Y, g:i a`, Australia/Sydney), lot number (linked), owner name, `OwnerChange::KINDS` label, tenant name (or blank), and either a "Checked" button or "Checked by {name} on {date}". The Admin fold-out gets the item "Changes by owners" (`'ability' => 'edit-register'`, with the unchecked count in its label as the blocked-addresses item does), and the fold-out's badge is the sum of blocked addresses and unchecked owner changes the user may see.

- [ ] **Step 1: Write `OwnerChangesTest`:**
  - `it('lists owner changes for the Admin Team, unchecked first')`.
  - `it('marks a change checked, audited, and keeps it listed')`.
  - `it('refuses residents and auditors')`: 403 on both routes.
  - `it('shows the unchecked count on the Admin menu')`: two unchecked changes; the menu shows "Changes by owners (2)".
  - `it('shows a removed tenant as Removed person N')`.

- [ ] **Step 2: Run it.** Expected: FAIL.

- [ ] **Step 3: Implement** the controller, view, routes and menu item.

- [ ] **Step 4: Run** `OwnerChangesTest` and the menu test (`tests/Feature/MenuTest.php`). Expected: PASS.

- [ ] **Step 5: Full suite, typecheck, Pint, `migrate:fresh --seed` plus `db:seed --class=DemoSeeder`, commit** `Show the Admin Team the changes owners make (#99)`.
