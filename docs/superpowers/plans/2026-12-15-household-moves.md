# Owners and residents record moves; household hours: implementation plan

Where this stands (16 December 2026): Built. A plan records how the work was done; for what holds now, read the design it implements. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Owners move people of any role (except owner) in and out of their lot, residents record their own move-out, households' work hours show on the lot page and My hours, and the Admin Team gets a "Comings and goings" report.

**Architecture:** The owner pages (`OwnerTenancyController`, `OwnerTenancies`, `Moves`) widen from tenants to every role except owner; a new `SelfMoveOutController` reuses `Moves::moveOut`. A new `HouseholdHours` class in the Work hours module reads the existing period overview (`ObligationCalculator::overview`) and filters it by what the viewer may see; the lot page and My hours both call it. A new `ComingsAndGoings` class in the Register module reads occupancy audit entries plus `owner_changes`; no new tables.

**Tech Stack:** PHP 8.3, Laravel 13, Pest against MariaDB `testing`, Blade + Tailwind 4, htmx.

**Spec:** `docs/superpowers/specs/2026-12-15-owners-manage-household-moves-design.md`. Parent issue #118; sub-issues #119 (owner moves), #120 (own move-out), #121 (household hours), #122 (comings and goings).

## Global Constraints

- Code checks abilities only and never names an access group (CLAUDE.md rule 8).
- Every change goes through model instances and `RecordsAudit`; nothing is deleted (rules 2, 3, 9, 10). Moves go through `Moves`.
- Audit summaries never contain a name, email or address.
- A missing policy setting stops with a clear message; no defaults (rule 1).
- A leaving user (`isLeavingUser()`) may do none of the new actions and sees no household hours.
- Household figures are hours only, never money (rule 7).
- No DDL in tests (rule 13). No `env()` outside `config/` (rule 12).
- Every commit message names its sub-issue (`#119` … `#122`). No Claude attribution in commits.
- Before each commit: `./vendor/bin/sail pest` passes and `./vendor/bin/sail npm run typecheck` passes. Run `./vendor/bin/sail npm run build` once first so feature tests find the Vite manifest.
- Merge note: `feature/109-two-step-login` (not yet on `develop`) adds `selfService:` to `AbilityDefinition`. Whichever branch merges second marks `record-own-move-out` as `selfService: true` and keeps the new label of `manage-own-tenancies`.

## Review Focus

1. A person who owns the lot but lives there under a role other than owner (say family) is still a co-owner: owners must not move them out or withdraw their stay. Test in Task 2.
2. A former owner (ownership ended) who still lives on the lot is no longer a current owner, so a current owner may move them out. Test in Task 2.
3. The lot page with the work hours module off, or with a work-hours setting missing, shows no hours line and no error. Test in Task 6.
4. A move-out whose stay was later withdrawn shows struck through on the report, and stays created by a seeder (audit entry without a user) show as recorded by "BMS". Test in Task 8.
5. A former owner on My hours sees households of the sold lot for periods they owned it in, and not afterwards. Test in Task 7.

---

### Task 1: Owners move in any role except owner (#119)

**Files:**
- Modify: `modules/Register/Http/Controllers/OwnerTenancyController.php` (`store`, `details`, docblocks, success message)
- Modify: `modules/Register/resources/views/owner/details.blade.php`, `owner/email.blade.php` (headings and wording: "Someone is moving in", "their email")
- Modify: `modules/Register/resources/views/lots/show.blade.php` (button "Move a tenant in" → "Someone is moving in")
- Modify: `modules/Register/Access/RegisterAbilities.php` (relabel `manage-own-tenancies`)
- Test: `modules/Register/tests/Feature/OwnerTenanciesTest.php`, `RegisterAbilitiesTest.php`

**Interfaces:**
- Produces: `OwnerTenancyController::OWNER_ROLES = ['tenant', 'family', 'visitor', 'house_sitter', 'other']` (public const, used by tests and the view).

- [ ] **Step 1: Write the failing tests** in `OwnerTenanciesTest.php`:
  - `it('lets an owner choose any role but owner')`: lookup response `assertSee('name="role"', false)`, sees options `Tenant`, `Family or partner`, `Visitor`, `House-sitter`, `Other`, and `assertDontSee('value="owner"', false)`.
  - `it('moves a family member in')`: `otStore([... 'role' => 'family'])` redirects to the lot; the new `Occupancy` has `role === 'family'`; `otKinds()` ends with `'moved_in'`; status message contains "as family or partner".
  - `it('refuses a posted owner role')`: `otStore([... 'role' => 'owner'])` → `assertSessionHasErrors('role')` or a form error; no occupancy created.
  - `it('needs an expected end for a visitor')`: `role => 'visitor'` without `expected_until` → error text "A visitor or house-sitter needs an expected end date."; with it → created.
  - `it('still refuses a known person with a home elsewhere, whatever the role')`: person with a family stay in another lot's household; lookup → redirect with `OT_REFUSED`; `otStore([... 'role' => 'visitor', 'expected_until' => '2027-02-01'])` → `OT_REFUSED`; kinds are `['refused', 'refused']`.
  - Update the existing `it('moves a new tenant in through the wizard')`: replace `->assertDontSee('name="role"', false)` with `->assertSee('name="role"', false)` and post `'role' => 'tenant'`. Add `'role' => 'tenant'` to `otStore`'s defaults so the other existing tests keep posting a tenant.
  - In `RegisterAbilitiesTest.php`: the label of `manage-own-tenancies` is `'Move people in and out of a lot you own'`.

- [ ] **Step 2: Run to see them fail**
  Run: `./vendor/bin/sail pest modules/Register/tests/Feature/OwnerTenanciesTest.php modules/Register/tests/Feature/RegisterAbilitiesTest.php`
  Expected: the new tests FAIL (no role field; role ignored).

- [ ] **Step 3: Implement**
  - In `store`, add `'role' => ['required', Rule::in(self::OWNER_ROLES)]` with messages `'role.required' / 'role.in' => 'Choose how they will live here.'`; make `expected_until` `required_if:role,visitor,house_sitter` with message `'A visitor or house-sitter needs an expected end date.'`. Pass `$data['role']` into `$moveIn['role']`. Step 1 (`lookup`, `refusal`) is unchanged.
  - Success message: `"{$name} now lives in {$label}, as ".Str::lower(Occupancy::ROLES[$role]).'.'`
  - In `details`, replace the single `RoleHelp::for('tenant', …)` with a map over `OWNER_ROLES` (`role => RoleHelp::for(role, day)`), passed as `roleHelp`; keep the `MissingPolicySetting` → `settingError` behaviour.
  - `details.blade.php`: a `role` select (`x-input type="select"`), the options from `OWNER_ROLES` with `Occupancy::ROLES` labels, old input kept, each role's help shown beside it as now.
  - Relabel the ability: label `'Move people in and out of a lot you own'`, description `'Move people in and out of a lot you own, change their managing agent and withdraw a stay on it, except another owner\'s. Every change is logged for the Admin Team.'`

- [ ] **Step 4: Run to see them pass**, then the whole Register suite: `./vendor/bin/sail pest modules/Register` → PASS.

- [ ] **Step 5: Commit**
  ```bash
  git add modules/Register
  git commit -m "Owners move in any role but owner, through the same wizard (#119)"
  ```

### Task 2: Owners move out and withdraw any stay but a co-owner's (#119)

**Files:**
- Modify: `modules/Register/Register/OwnerTenancies.php`
- Modify: `modules/Register/Http/Controllers/OwnerTenancyController.php` (`tenantStay` → `lotStay`, `leavingStay`, `withdraw`)
- Modify: `modules/Register/Http/Controllers/LotController.php` (`$ownerWithdrawable`)
- Modify: `modules/Register/resources/views/lots/_resident.blade.php` (`$ownerMore`)
- Test: `modules/Register/tests/Feature/OwnerTenanciesTest.php`

**Interfaces:**
- Produces: `OwnerTenancies::mayActOn(Contact $owner, Occupancy $stay): bool`: true unless the stay's contact is someone other than `$owner` who holds a current ownership of the stay's lot (`ownershipOf`). Role plays no part.
- Produces: view variable `$ownerActsOn` (list of occupancy ids the owner may move out or withdraw), replacing the role check in `_resident.blade.php`; `$ownerWithdrawable` stays and is now `$ownerActsOn` filtered by `overlapsOwnership`.

- [ ] **Step 1: Write the failing tests**
  - `it('moves a family member out')`: `otStay(['role' => 'family'])`; GET and POST `/my-lots/{lot}/stays/{id}/move-out` with `moved_out => '2027-01-19'` → redirect; stay has `moved_out`; kinds end with `'moved_out'`.
  - `it('lets an owner move themselves out')`: owner's own `role => 'owner'` stay → moved out; if it held `receives_bills` and a family member remains, the tick moves to them.
  - `it('refuses a co-owner\'s stay, whatever its role')`: a second contact `otOwns(...)` with a `family` stay; move-out GET → 404, POST → 404, withdraw POST → 404; the lot page as the first owner shows no "Move out" link and no withdraw form for that stay.
  - `it('treats a former owner as anyone else')`: `otOwns($other, $lot, ['owned_to' => '2026-06-01'])`, `$other` has an `owner` stay → the current owner moves them out.
  - `it('withdraws a family stay that overlaps the ownership')` and keep the existing refusal for one before the ownership.

- [ ] **Step 2: Run to see them fail**: `./vendor/bin/sail pest modules/Register/tests/Feature/OwnerTenanciesTest.php` → new tests FAIL with 404 on family stays.

- [ ] **Step 3: Implement**
  - Rename `tenantStay` to `lotStay(Lot $lot, int $id): Occupancy`: drop the `role = tenant` filter, then `abort_unless($this->owners->mayActOn($this->owner(), $stay), 404)`.
  - `LotController`: build `$ownerActsOn` from all occupancies with `mayActOn`; `$ownerWithdrawable` from those that also `overlapsOwnership`.
  - `_resident.blade.php`: `$ownerMore = $ownerControls && in_array($occupancy->id, $ownerActsOn, true);`.

- [ ] **Step 4: Run** `./vendor/bin/sail pest modules/Register` → PASS.

- [ ] **Step 5: Commit** `git commit -m "Owners move out and withdraw any stay on their lot but a co-owner's (#119)"`

### Task 3: "Changes by owners and residents" with a role column (#119)

**Files:**
- Modify: `modules/Register/Models/OwnerChange.php` (`KINDS` labels; add `'moved_self_out' => 'Recorded their own move-out'`)
- Modify: `modules/Register/resources/views/owner-changes/index.blade.php`
- Modify: `resources/views/layouts/app.blade.php` (menu label and badge text)
- Test: `modules/Register/tests/Feature/OwnerChangesTest.php`

**Interfaces:**
- Produces: kind key `moved_self_out` (used by Task 4).

- [ ] **Step 1: Write the failing tests**: `/owner-changes` shows the heading "Changes by owners and residents", column headers `Who`, `What`, `Person`, `Role`; a `moved_in` row for a family stay shows "Moved someone in" and "Family or partner"; the Admin menu item reads "Changes by owners and residents"; the badge label says "… owner or resident changes".
- [ ] **Step 2: Run to see them fail**: `./vendor/bin/sail pest modules/Register/tests/Feature/OwnerChangesTest.php`.
- [ ] **Step 3: Implement**: labels `moved_in` → `'Moved someone in'`, `moved_out` → `'Moved someone out'`, `withdrew` → `'Withdrew a stay or a managing agent record'`; the view gets a Role column from `$change->occupancy?->role` (add `occupancy` to the eager loads in `OwnerChangeController::index`), the "Owner" column becomes "Who", "Tenant" becomes "Person"; the intro line reads "What owners and residents have recorded themselves. Look each one over and press Checked."
- [ ] **Step 4: Run** `./vendor/bin/sail pest modules/Register` → PASS.
- [ ] **Step 5: Commit** `git commit -m "Changes by owners and residents, with each person's role (#119)"`

### Task 4: Residents record their own move-out (#120)

**Files:**
- Modify: `modules/Register/Access/RegisterAbilities.php` (ability and gate)
- Modify: `modules/Core/Access/StarterGroups.php` (tick for Residents)
- Create: `modules/Register/Http/Controllers/SelfMoveOutController.php`
- Create: `modules/Register/resources/views/me/move-out.blade.php`
- Modify: `modules/Register/routes/web.php`
- Modify: `modules/Register/resources/views/lots/_resident.blade.php`
- Test: create `modules/Register/tests/Feature/SelfMoveOutTest.php`; update `RegisterAbilitiesTest.php`

**Interfaces:**
- Consumes: `Moves::moveOut(int $id, string $movedOut, ?string $notes): array`, `Moves::today()`, `OwnerChange::record(...)` with kind `moved_self_out` (Task 3).
- Produces: ability `record-own-move-out` (label `'Record that you moved out'`, description `'Record the day you moved out of your home at Bend. Every one is logged for the Admin Team.'`), gate `move-out-self` taking an `Occupancy`; routes `GET|POST /me/homes/{occupancy}/move-out`.

- [ ] **Step 1: Write the failing tests** in `SelfMoveOutTest.php` (copy the `beforeEach` shape of `OwnerTenanciesTest`, travel to `2027-01-20`):
  - `it('lets a resident record their own move-out')`: a `family` stay of a residents-group contact; the lot page shows a "Move out" link to `/me/homes/{id}/move-out`; POST `moved_out => '2027-01-19'` → redirect to the lot page with status; stay ended; one `OwnerChange` of kind `moved_self_out` with `owner_contact_id` = the resident, `occupancy_id` and `contact_id` set.
  - `it('raises a final account and moves the bills tick')`: the resident held `receives_bills` and another home remains; the other now receives bills; a `FinalAccount` exists as for an officer's move-out.
  - `it('refuses someone else\'s stay')` → 403.
  - `it('refuses a visit')`: own `visitor` stay → 403, and the lot page shows no "Move out" for it (the My details "leave" still works).
  - `it('refuses a leaving user')` and `it('refuses without the ability')` → 403.
  - `it('refuses a stay that has not started or has ended')` → 404.
  - `RegisterAbilitiesTest`: Residents hold `record-own-move-out`.
- [ ] **Step 2: Run to see them fail**: `./vendor/bin/sail pest modules/Register/tests/Feature/SelfMoveOutTest.php`.
- [ ] **Step 3: Implement**
  - Gate `move-out-self`: `fn (Contact $u, Occupancy $o) => Gate::forUser($u)->allows('record-own-move-out') && ! $u->isLeavingUser() && $o->contact_id === $u->id && $o->withdrawn_at === null && ! $o->isStay()`.
  - Controller `form(int $occupancy)` and `store(Request, int $occupancy)`: load `Occupancy::current()->with('household.lot', 'contact')->findOrFail`, `Gate::authorize('move-out-self', $stay)`, 404 unless open and started (same check as `leavingStay`); validate as `OwnerTenancyController::moveOut` (same messages); in a transaction `Moves::moveOut` then `OwnerChange::record($lot, $user, 'moved_self_out', $fresh, $user)`. Redirect to `/register/lots/{lot}` with "You have moved out of {label}."
  - View: copy `owner/move-out.blade.php`, wording in the first person.
  - `_resident.blade.php`: when neither `$officerMore` nor the owner link applies and `Gate::allows('move-out-self', $occupancy)` and the stay has started, show "Move out" to the new route.
- [ ] **Step 4: Run** `./vendor/bin/sail pest modules/Register modules/Core` → PASS.
- [ ] **Step 5: Commit** `git commit -m "Residents record their own move-out (#120)"`

### Task 5: `HouseholdHours`, the figures a viewer may see (#121)

**Files:**
- Create: `modules/WorkHours/Reports/HouseholdHours.php`
- Create: `modules/WorkHours/Reports/HouseholdFigures.php`, `modules/WorkHours/Reports/PersonFigures.php`
- Test: create `modules/WorkHours/tests/Feature/HouseholdHoursTest.php`

**Interfaces:**
- Consumes: `PeriodFactsReader::read(Period, PeriodCalendar): PeriodFacts`, `WorkHoursRules::forPeriod(Period, PolicySettings)`, `ObligationCalculator::overview(PeriodFacts): PeriodOverview`, `PersonLine::{personId,name,owed,done,householdId,vacantOwner}`, `PeriodFacts::{stays,ownerships}`.
- Produces:
  ```php
  final readonly class PersonFigures { public function __construct(public int $personId, public string $name, public float $owed, public float $done, public float $left) {} }
  final readonly class HouseholdFigures {
      /** @param list<PersonFigures>|null $people null when the viewer sees totals only */
      public function __construct(public ?int $householdId, public string $label, public int $lotId, public string $lotNo,
          public float $owed, public float $done, public float $left, public ?array $people) {}
  }
  class HouseholdHours {
      /** @return list<HouseholdFigures> households the viewer may see in the period, optionally only on one lot, ordered by lot then label */
      public function for(Period $period, Contact $viewer, ?int $lotId = null): array;
  }
  ```
  The vacant share is a `HouseholdFigures` with `householdId = null`, label `'Vacant lot share'`, `people = null`.

- [ ] **Step 1: Write the failing tests** (use `RulesFixture::save(['wh.hours_per_period' => '24'])` and Lot 19's shape: two co-owners, two households, family in each; entries via an `mhEntry`-style helper):
  - `it('gives an owner totals for the other household and people for their own')`: Antonia sees two figures; her household's `people` has two entries; the other's `people` is `null`; owed `48.0` each household; done and left match entries.
  - `it('gives a resident who owns nothing only their own household')`: Madeline sees one figure with people.
  - `it('gives a house-sitter nothing')` → `[]`.
  - `it('gives a GM-report reader everything')`: a contact with `view-wh-reports` sees both households with people.
  - `it('works out left as owed less done, never below zero')`: a person with more done than owed has `left === 0.0`; on an organisation lot with `wh.org_billing = all_hours` a household that worked nothing has `left === owed`.
  - `it('lets shared hours cover each other')`: with `wh.household_offset` on, household left is `max(0, owed − done)`; off, it is the sum of each person's left.
  - `it('shows the vacant share to owners')`: a lot empty for part of the period → a figure labelled "Vacant lot share" with the vacant owed hours.
  - `it('gives a leaving user nothing')` → `[]`.
- [ ] **Step 2: Run to see them fail**: `./vendor/bin/sail pest modules/WorkHours/tests/Feature/HouseholdHoursTest.php` → class not found.
- [ ] **Step 3: Implement `HouseholdHours::for`**: return `[]` for a leaving user. Build the overview as `ReportController::summary` does. The viewer "owns" a lot when an `OwnershipFact` for them on it overlaps the period; "lives in" a household when a `StayFact` for them, with a role that is not a visitor or house-sitter, overlaps it; `view-wh-reports` sees all. For each `LotLine` the viewer may see, group non-vacant `PersonLine`s by `householdId`; totals for owners and readers, people for those who live there and readers. Person `left = max(0, round(owed − done, 2))`; household `left` uses `$rules->householdOffset` as in the test. Labels come from `Household::query()->whereIn('id', …)->pluck('label', 'id')`.
- [ ] **Step 4: Run** `./vendor/bin/sail pest modules/WorkHours` → PASS.
- [ ] **Step 5: Commit** `git commit -m "Household hours: owed, done and left a viewer may see (#121)"`

### Task 6: Household hours on the lot page (#121)

**Files:**
- Modify: `modules/Register/Http/Controllers/LotController.php` (pass `householdHours`, keyed by household id, plus `vacantShare`)
- Modify: `modules/Register/resources/views/lots/_household.blade.php` (a "Work hours" fact); `lots/show.blade.php` (the vacant share line above the households, if any)
- Test: `modules/Register/tests/Feature/LotPageTest.php`

**Interfaces:**
- Consumes: `HouseholdHours::for(Period, Contact, ?int $lotId)` (Task 5), `PeriodCalendar::containing(CarbonImmutable)`.

- [ ] **Step 1: Write the failing tests**: as Antonia on Lot 19, the Back household's section shows `"so far: 24 h owed"`-style totals and both names with their figures, the Front section shows totals and neither Maria's nor Orlando's per-person line; a link "Earlier periods on My hours" to `/work-hours`; with the module off, no "Work hours" text; with `wh.hours_per_period` missing, the page is 200 and shows no "Work hours".
- [ ] **Step 2: Run to see them fail**: `./vendor/bin/sail pest modules/Register/tests/Feature/LotPageTest.php`.
- [ ] **Step 3: Implement**: in `LotController::show`, when `$workHoursOn`, call `HouseholdHours::for($calendar->containing(today), $request->user(), $lot->id)` inside a `try` that catches `MissingPolicySetting` and `NoPeriodBefore` and leaves the figures empty. The fact reads "{period label}, so far: X h owed, Y h done, Z h left", then one line per person when `people` is set. Format hours as `RoleHelp`/My hours already do (`rtrim` trailing zeros).
- [ ] **Step 4: Run** `./vendor/bin/sail pest modules/Register modules/WorkHours` → PASS.
- [ ] **Step 5: Commit** `git commit -m "Lot page shows each household's work hours this period (#121)"`

### Task 7: Households on My hours (#121)

**Files:**
- Modify: `modules/WorkHours/Http/Controllers/MyHoursController.php`, `modules/WorkHours/resources/views/my-hours.blade.php`
- Test: `modules/WorkHours/tests/Feature/MyHoursTest.php`

**Interfaces:**
- Consumes: `HouseholdHours::for(Period, Contact)` (Task 5).

- [ ] **Step 1: Write the failing tests**: a "Households" section below the person's own figures listing the viewer's households for the period shown, with the same totals/people rule; `?period=` to an earlier period shows that period's figures; a former owner (`owned_to` inside the previous period) sees the sold lot in the previous period and not in the current one; a leaving user sees no section; viewing a cared-for person (`?person=`) shows no section.
- [ ] **Step 2: Run to see them fail**: `./vendor/bin/sail pest modules/WorkHours/tests/Feature/MyHoursTest.php`.
- [ ] **Step 3: Implement**: pass `households` (`HouseholdHours::for($period, $viewer)` when `$person->id === $viewer->id`, else `[]`); the section uses `x-section-heading` "Households" and a table: household (with "Lot N"), owed, done, left, and the person lines under it when present.
- [ ] **Step 4: Run** `./vendor/bin/sail pest modules/WorkHours` → PASS.
- [ ] **Step 5: Commit** `git commit -m "My hours lists the households you own or live in (#121)"`

### Task 8: Comings and goings, under a Register menu (#122)

**Files:**
- Create: `modules/Register/Reports/ComingsAndGoings.php`, `modules/Register/Reports/Movement.php`
- Create: `modules/Register/Http/Controllers/ComingsAndGoingsController.php`
- Create: `modules/Register/resources/views/comings-and-goings/index.blade.php`
- Modify: `modules/Register/routes/web.php`; `resources/views/layouts/app.blade.php` (Register becomes an `x-nav-menu`)
- Test: create `modules/Register/tests/Feature/ComingsAndGoingsTest.php`

**Interfaces:**
- Consumes: `AuditEntry` (`module`, `action`, `subject_type`, `subject_id`, `after_values`, `user_id`, `happened_at`, `actorShown()`), `OwnerChange` (`occupancy_id`, `kind`).
- Produces:
  ```php
  final readonly class Movement {
      public function __construct(public CarbonImmutable $recordedAt, public Occupancy $stay, public string $direction /* 'in'|'out' */,
          public CarbonImmutable $date, public string $by, public string $as /* 'officer'|'owner'|'resident'|'system' */) {}
  }
  class ComingsAndGoings { /** @return list<Movement> newest first */ public function between(CarbonImmutable $from, CarbonImmutable $to): array; }
  ```
  Route `GET /register/comings-and-goings?from=Y-m-d&to=Y-m-d`, `Gate::authorize('view-register')`.

- [ ] **Step 1: Write the failing tests**:
  - `it('lists moves by an officer, an owner and a resident')`: three moves made through the real routes (officer move-in, owner move-out, resident self move-out); the report shows three rows with "officer", "owner", "resident" and the right names, roles and dates.
  - `it('lists a back-dated move by when it was recorded')`: travel to 2027-01-20, an owner records a move-in dated 2026-10-01; the default range (last 30 days) shows it; a range of October 2026 does not.
  - `it('strikes through a withdrawn move with its reason')`: the row has `line-through` and the reason text.
  - `it('shows seeded moves as recorded by BMS')`: an occupancy saved with no user → by "BMS", as "system"; one created with `moved_out` already set gives an in row and an out row.
  - `it('needs view-register')`: a resident gets 403; an auditor gets 200.
  - `it('puts the report under the Register menu')`: as an officer, the layout has a "Register" menu with "Overview" (`/register`) and "Comings and goings".
- [ ] **Step 2: Run to see them fail**: `./vendor/bin/sail pest modules/Register/tests/Feature/ComingsAndGoingsTest.php`.
- [ ] **Step 3: Implement `between`**: query `AuditEntry` where `module = 'register'`, `happened_at` in range (uses the `module, happened_at` index), `subject_type = Occupancy::class`. A `create` entry is an "in" row (date `after_values.moved_in`) and, if `after_values.moved_out` is set, also an "out" row; an `update` entry whose `after_values` has a non-null `moved_out` is an "out" row. Load the stays with `Occupancy::query()` (not `current()`, so withdrawn ones come too) and `household.lot`, `contact`. `as`: `system` when `user_id` is null, else `owner` or `resident` when an `OwnerChange` exists for that `occupancy_id` with kind `moved_in`/`moved_out` (owner) or `moved_self_out` (resident), else `officer`. `by` is `actorShown()` or `'BMS'`.
- [ ] **Step 4: Implement the controller and view**: `from`/`to` inputs (default today − 30 days to today, Sydney time), a table (Recorded, Lot, Household, Person, Role, Move, By), names linked when `can('see-person')`, `line-through` plus "Withdrawn: {reason}" for withdrawn stays, the `data-print` button and `print:hidden` controls as on the NA Roll page, and a print-only "Comings and goings, {from} to {to}, printed {date}" line.
- [ ] **Step 5: Implement the menu**: replace the `@can('view-register')<x-nav-link href="/register">` line with `<x-nav-menu label="Register" :items="$permitted([...])" />` holding `['label' => 'Overview', 'href' => '/register', 'ability' => 'view-register', 'pattern' => 'register']` and `['label' => 'Comings and goings', 'href' => '/register/comings-and-goings', 'ability' => 'view-register', 'pattern' => null]`, placed where the link was (move the `$permitted` closure above it).
- [ ] **Step 6: Run** `./vendor/bin/sail pest` (whole suite) and `./vendor/bin/sail npm run typecheck` → PASS.
- [ ] **Step 7: Commit** `git commit -m "Comings and goings report under a Register menu (#122)"`
