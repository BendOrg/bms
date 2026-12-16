# Work Hours Implementation Plan

Where this stands (16 December 2026): Built. A plan records how the work was done; for what holds now, read the design it implements. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build the complete work-hours module (#22 with #23–#29): task lists with "allow first, review later", recording time, "My hours", the hours-owed calculation, the period overview and shortfall list, GM dashboards, exemptions, double-entry checks, carry-over, paper sheets and the job board.

**Architecture:** A new module `modules/WorkHours/`. The hours-owed rules are plain PHP in `Modules\WorkHours\Obligations`, fed by `PeriodFactsReader` (the only class there that touches the database) and tested with made-up facts. Everything else is ordinary Laravel: audited models that are withdrawn, never deleted; Blade with htmx; Tailwind; abilities as Gates.

**Tech Stack:** PHP 8.3, Laravel 13, MariaDB 11.4, Pest, Blade, htmx 2, Tailwind 4, run through Sail.

**Spec:** `docs/superpowers/specs/2026-12-04-work-hours-design.md` (and `CLAUDE.md`). The prototype's behaviour (`For Carsten/prototype/README.md`, work-hours sections; `modules/workhours/`; `tools/test_workhours.php`) is reference only: never copy its code, never edit under `For Carsten/`.

## Global Constraints

- Run everything through Sail: `./vendor/bin/sail pest`, `./vendor/bin/sail npm run typecheck`, `./vendor/bin/sail npm run build` (feature tests that render `@vite` need the build). Start Sail first with `./vendor/bin/sail up -d` if it is not running, and check the command really ran.
- Branch `feature/22-work-hours` (exists). Every commit message names its sub-issue, e.g. `(#23)`. No attribution lines, no mention of Claude or AI anywhere.
- Tests and typecheck pass before every commit.
- No rule values in code: every number and choice comes from a dated policy setting read for the period's start date; a missing setting throws `Modules\Core\Settings\MissingPolicySetting`. No defaults, no fallbacks.
- Every model uses `Modules\Core\Models\Concerns\RecordsAudit`; records are withdrawn (`NeverDeleted::withdraw($reason)`), never deleted. Save audited models through model instances, never `query()->update()`.
- Ruling (rule 10): a task's steps (approved, declined, closed, project completed), a board job's steps and the "receives invoice" tick are audited state changes on the record and are allowed. Entries are never changed: a correction is a withdrawal plus a new entry.
- No DDL in tests except `Schema::create(...)->temporary()`. No database triggers. Never call `env()` outside `config/`.
- Seeders live in `modules/WorkHours/Seeders/`, make up data only, and refuse production.
- Residents never see another neighbour's hours (other than hours recorded for them). GM reports name nobody. Exemptions store a decision reference only, never a reason.
- Reports are live dashboards with a print layout (Tailwind `print:` variants). No CSV or other file downloads anywhere in this module.
- Australian spelling in all user-facing text. Plain words; the notes say why a figure is what it is.
- Group roles come from `group_memberships.group_role` (`convenor`), not the Convenor access level.
- Module layout as in `CLAUDE.md`: `Models`, `Http/Controllers`, `Mail`, `Access`, `Obligations`, `Seeders`, `database/migrations`, `database/factories`, `resources/views`, `routes/web.php`, `tests/{Unit,Feature}`; namespace `Modules\WorkHours\`; views `workhours::`; provider registered in `bootstrap/providers.php`; factories reach Composer through the existing classmap glob.

## Review Focus

1. A setting missing for the period being shown: the page must show a clear "add this setting" message (status 503), never a stack trace. Covered in Task 1.
2. Recording against a declined or closed task, a withdrawn task, a completed project, or a board task through the ordinary form must be refused with a message. Covered in Task 9.
3. A logged-in user with no person record (some staff log-ins) opening `/work-hours` must see an explanation, not an error; the same for a house-sitter log-in. Covered in Task 10.
4. Period edges: work on 31 December counts in July–December, on 1 January in January–June; a leap-year February period counts 29 days. Covered in Task 2 and Task 9.
5. A group with no convenor, or whose only convenor added the task: the email goes to the Secretary, and the adder never gets it. Covered in Task 8.

---

### Task 1: Module skeleton, settings, and the missing-setting page

Sub-issue: #23.

**Files:**
- Create: `modules/WorkHours/WorkHoursServiceProvider.php`, `modules/WorkHours/routes/web.php`, `modules/WorkHours/Settings/WorkHoursSettings.php`, `modules/WorkHours/tests/Feature/ModuleLoadsTest.php`, `modules/WorkHours/tests/Feature/SettingChecksTest.php`, `modules/Core/resources/views/errors/missing-setting.blade.php`, `modules/Core/tests/Feature/MissingSettingPageTest.php`
- Modify: `bootstrap/providers.php`, `bootstrap/app.php` (render `MissingPolicySetting`), `modules/Core/Settings/SettingDefinition.php` (optional `check`), `modules/Core/Http/Controllers/PolicySettingsController.php` (run `check`)

**Interfaces:**
- Produces: `SettingDefinition` gains a last constructor parameter `public readonly ?\Closure $check = null`, called as `($check)(string $value, string $effectiveFrom): ?string` (an error message or null). `PolicySettingsController::store` adds that message to the `value` field when not null.
- Produces: `WorkHoursSettings::definitions(): list<SettingDefinition>` with exactly these keys (module `workhours`): `wh.period_months` (number), `wh.period_starts` (months), `wh.hours_per_period` (number), `wh.hours_per_vacant_lot_period` (number), `wh.rate_per_hour` (money), `wh.adult_age` (number), `wh.exempt_from_age` (number, empty = no upper age), `wh.cutoff_days` (number, empty = previous period stays open), `wh.max_hours_per_day` (number), `wh.carry_over` (choice: `none`, `vacant_nonresident`, `everyone`), `wh.household_offset` (yesno), `wh.bill_to` (choice: `lot_owner`, `person`), `wh.org_billing` (choice: `all_hours`, `shortfall`, `residents`, `none`), `wh.org_rate` (money, empty = the normal rate), `wh.org_passon` (choice: `worked`, `received`, `none`), `wh.org_passon_to` (text), `wh.billing_on` (yesno), `wh.board_nudge` (yesno), `wh.board_flag_over_percent` (number: a board claim this many percent over the estimate is flagged). `wh.roles_owing` stays defined by Register.
- Produces: routes file with an `auth` group; module provider loads migrations, views (`workhours`) and routes like `RegisterServiceProvider`.

- [ ] **Step 1: Write the failing tests**

`ModuleLoadsTest`: `it('registers every work-hours setting')` asserts `app(SettingRegistry::class)->has($key)` for each key above.

`SettingChecksTest` (as a Treasurer, posting to the settings store route):
- `it('refuses period starts that are not evenly spaced')`: with `wh.period_months` = 6 in force, `wh.period_starts` = `1,5` → validation error on `value`.
- `it('refuses a period length that does not tile the year with the starts')`: `wh.period_starts` = `1,7` in force, `wh.period_months` = 4 → error.
- `it('refuses a period setting that does not start on a period start')`: `1,7` and 6 in force, new `wh.period_months` = 6 from `2027-03-01` → error naming the first day of a period.
- `it('accepts 1,7 with 6 months from 2027-01-01')`.

`MissingSettingPageTest`: a route that calls `setting('wh.hours_per_period', '2027-01-01')` with no line returns status 503 and shows the key and the date and "Policy settings"; no stack trace text. Register a throwaway route inside the test with `Route::get(...)`.

- [ ] **Step 2: Run and see them fail**

Run: `./vendor/bin/sail pest modules/WorkHours modules/Core/tests/Feature/MissingSettingPageTest.php` — Expected: FAIL (classes and routes missing).

- [ ] **Step 3: Implement**

The period checks (closures on `wh.period_starts` and `wh.period_months`) read the other setting in force on the new line's `effective_from`; when the other is missing, they pass (the first of the two to be entered cannot be checked yet). Starts are evenly spaced when `12 / count(starts)` is an integer `n` and each start is `n` months after the previous one, wrapping round the year; the length must equal `n`. The date must be the first of a month listed in the starts. In `bootstrap/app.php`, `->withExceptions(fn ($e) => $e->render(fn (MissingPolicySetting $x) => response()->view('core::errors.missing-setting', ['message' => $x->getMessage()], 503)))`. Register the provider in `bootstrap/providers.php`.

- [ ] **Step 4: Run and see them pass**, then the full suite and typecheck.

- [ ] **Step 5: Commit** — `git commit -m "Work hours module, its settings and the missing-setting page (#23)"`

---

### Task 2: Periods and the rules for a period

Sub-issue: #25.

**Files:**
- Create: `modules/WorkHours/Obligations/Period.php`, `modules/WorkHours/Obligations/PeriodCalendar.php`, `modules/WorkHours/Obligations/WorkHoursRules.php`, `modules/WorkHours/tests/Unit/PeriodTest.php`, `modules/WorkHours/tests/Feature/WorkHoursRulesTest.php`

**Interfaces:**
- Produces: `final readonly class Period { CarbonImmutable $start; CarbonImmutable $end; static containing(CarbonImmutable $date, int $months, list<int> $starts): self; days(): int; contains(CarbonImmutable $date): bool; label(): string /* "Jan 2027 – Jun 2027" */; key(): string /* start as Y-m-d, used in URLs */ }`. `days()` counts both ends.
- Produces: `PeriodCalendar` (container-resolved, uses `PolicySettings`): `containing(CarbonImmutable|string $date): Period` (reads `wh.period_months` and `wh.period_starts` in force on that date), `previous(Period $p): Period` (containing `$p->start - 1 day`), `next(Period $p): Period`, `fromKey(string $ymd): Period` (404 via `abort(404)` when the date is not a period start).
- Produces: `final readonly class WorkHoursRules` with public properties `float $hoursPerPeriod, float $hoursPerVacantLotPeriod, float $ratePerHour, int $adultAge, ?int $exemptFromAge, list<string> $rolesOwing, ?int $cutoffDays, float $maxHoursPerDay, string $carryOver, bool $householdOffset, string $billTo, string $orgBilling, ?float $orgRate, string $orgPassOn, string $orgPassOnTo, bool $billingOn, bool $boardNudge, float $boardFlagOverPercent`, a constructor taking them all by name (tests build it directly), and `static forPeriod(Period $p, PolicySettings $s): self` reading each in force on `$p->start` (empty allowed only for `exempt_from_age`, `cutoff_days`, `org_rate`). `rolesOwing` is `wh.roles_owing` split on commas and trimmed.

- [ ] **Step 1: Write the failing tests**

`PeriodTest`:
- `containing('2026-09-15', 6, [1,7])` → start `2026-07-01`, end `2026-12-31`, `days()` 184, label `Jul 2026 – Dec 2026`.
- `containing('2026-02-01', 6, [1,7])` → `2026-01-01`..`2026-06-30`.
- `containing('2026-12-31', 6, [1,7])->start` is `2026-07-01`; `containing('2027-01-01', …)->start` is `2027-01-01`.
- `containing('2028-02-10', 3, [1,4,7,10])` → `2028-01-01`..`2028-03-31`, `days()` 91 (leap year).

`WorkHoursRulesTest` (database, seeds setting lines with `PolicySetting` instances):
- a rate line of 25 from `2016-11-19` and 30 from `2026-10-01`: rules for Jul–Dec 2026 give `ratePerHour` 25; for Jan–Jun 2027, 30.
- removing `wh.hours_per_period` makes `forPeriod` throw `MissingPolicySetting`.
- empty `wh.exempt_from_age` gives `null`; empty `wh.cutoff_days` gives `null`.

- [ ] **Step 2: Run, see them fail.** `./vendor/bin/sail pest modules/WorkHours/tests/Unit/PeriodTest.php modules/WorkHours/tests/Feature/WorkHoursRulesTest.php`
- [ ] **Step 3: Implement** the three classes.
- [ ] **Step 4: Run, see them pass**; full suite and typecheck.
- [ ] **Step 5: Commit** — `"Work-hours periods and the rules in force for a period (#25)"`

---

### Task 3: Tables, models and factories

Sub-issue: #23.

**Files:**
- Create: migrations in `modules/WorkHours/database/migrations/` for `wh_projects`, `wh_tasks`, `wh_entries`, `wh_exemptions`, `wh_paper_sheets`, `wh_board_jobs`; models `Project`, `Task`, `Entry`, `Exemption`, `PaperSheet`, `BoardJob` in `modules/WorkHours/Models/`; factories in `modules/WorkHours/database/factories/`; `modules/WorkHours/tests/Feature/ModelsTest.php`

**Interfaces:**
- Produces tables (every table: `timestamps()`, `withdrawn_at`, `withdrawn_by`, `withdrawal_reason` as in Register's `housekeeping()`):
  - `wh_projects`: `group_id` (fk groups), `name` (120), `budget_line_ref` (nullable, 60), `completed_at` nullable, `completed_by` nullable.
  - `wh_tasks`: `project_id` (fk), `name` (160), `scope` (nullable, 400), `status` enum `listed|declined|closed` default `listed`, `is_board` bool default false, `added_by` (user id), `approved_by`/`approved_at`, `declined_by`/`declined_at`, `closed_by`/`closed_at` (nullable), `note` (nullable, 255).
  - `wh_entries`: `worker_person_id`, `credit_person_id` (fk people), `task_id` (fk), `work_date` date, `hours` decimal(5,2), `note` (nullable, 255), `entered_by` (user id), `count_in_period` date nullable (start of the period it counts in), `paper_sheet_id` nullable fk, `double_confirmed_by` nullable, `double_kept_by`/`double_kept_at` nullable. Index (`credit_person_id`, `work_date`), (`work_date`, `task_id`).
  - `wh_exemptions`: `person_id`, `from_date`, `to_date` nullable, `share` decimal(3,2), `decision_ref` (80). No reason column.
  - `wh_paper_sheets`: `ref` (20, unique), `person_id` nullable (blank sheets), `received_date`, `received_by`, `hours_on_sheet` decimal(6,2) nullable, `status` enum `to_enter|entered` default `to_enter`, `checked_by`/`checked_at` nullable, `difference_reason` (nullable, 255), `scan_path` nullable.
  - `wh_board_jobs`: `task_id` (fk, unique), `state` enum `open|taken|claimed|done|withdrawn`, `details` (nullable, 1000), `est_hours` decimal(5,2) nullable, `needed_by` date nullable, `posted_by` (user id), `taken_by_person_id` nullable, `taken_at`, `claimed_at`, `claim_entry_id` nullable, `claim_photo_path` nullable, `checked_by`, `checked_at`, `check_note` (nullable).
- Produces models: each uses `HasFactory, RecordsAudit, NeverDeleted` with `protected string $auditModule = 'workhours'`; relations `Project::group()`, `Project::tasks()`, `Task::project()`, `Task::entries()`, `Task::boardJob()`, `Entry::task()`, `Entry::worker()`, `Entry::creditTo()`, `Entry::paperSheet()`; scopes `Task::open()` (listed, not withdrawn, project not completed, not board); `Entry::current()` from `NeverDeleted`. Casts for dates and decimals as floats.
- `Task::counts(): bool` — true when status is `listed` or `closed` and the task is not withdrawn.

- [ ] **Step 1: Write the failing test** `ModelsTest`: each factory creates a row; `delete()` throws; `withdraw('x')` writes an audit entry; `Task::factory()->declined()` → `counts()` false; `Entry` hours cast to float.
- [ ] **Step 2: Run, see it fail.**
- [ ] **Step 3: Implement** migrations, models, factories (factory states `declined()`, `closed()`, `board()`, `approved()`).
- [ ] **Step 4: Run, see it pass**; `./vendor/bin/sail artisan migrate:fresh --seed` still works; full suite and typecheck.
- [ ] **Step 5: Commit** — `"Work-hours tables and models (#23)"`

---

### Task 4: The hours a person owes

Sub-issue: #25.

**Files:**
- Create: `modules/WorkHours/Obligations/Facts/{PersonFact,StayFact,OwnershipFact,ExemptionFact,LotFact}.php`, `modules/WorkHours/Obligations/PeriodFacts.php`, `modules/WorkHours/Obligations/Owed.php`, `modules/WorkHours/Obligations/ObligationCalculator.php`, `modules/WorkHours/Obligations/Days.php`, `modules/WorkHours/tests/Unit/OwedTest.php`, `modules/WorkHours/tests/Unit/FactsBuilder.php` (test helper)

**Interfaces:**
- Consumes: `Period`, `WorkHoursRules` (Task 2).
- Produces (all `final readonly`):
  - `PersonFact(int $id, string $name, ?CarbonImmutable $birthDate)`
  - `StayFact(int $personId, int $lotId, int $householdId, string $role, CarbonImmutable $from, ?CarbonImmutable $to)`
  - `OwnershipFact(int $lotId, ?int $personId, ?int $organisationId, string $ownerName, bool $receivesInvoice, CarbonImmutable $from, ?CarbonImmutable $to)`
  - `ExemptionFact(int $personId, CarbonImmutable $from, ?CarbonImmutable $to, float $share, string $decisionRef)`
  - `LotFact(int $id, string $lotNo, string $streetNo, int $workHourHouseholds)`
  - `PeriodFacts(Period $period, array<int,LotFact> $lots, array<int,PersonFact> $people, list<StayFact> $stays, list<OwnershipFact> $ownerships, list<ExemptionFact> $exemptions, array<int,float> $hoursDone)` — `hoursDone` is counted hours credited per person in the period.
  - `Owed(float $hours, int $days, list<string> $notes)`
  - `Days::union(list<array{CarbonImmutable,CarbonImmutable}> $ranges): int` — inclusive days, overlaps once.
  - `ObligationCalculator::__construct(WorkHoursRules $rules)`; `owed(PeriodFacts $f, int $personId, ?int $lotId = null): Owed`.

`owed`: the owing window runs from the later of period start and the day of `adultAge` to the earlier of period end and the day before `exemptFromAge`; no birthdate → whole period with note `birthdate missing – counted as an adult`; under age all period → 0 with note `under 18 (listed under their carer)`. Days = union of stays (on `$lotId` if given) in roles in `rolesOwing`, clipped to the window. Stays only in other roles → note `staying temporarily (visitor or house-sitter) – no hours owed here`. Exempt days = Σ share × days of each exemption clipped to the window, capped at days; note `exempt (<decisionRef>)` or `partly exempt (<decisionRef>)`. Hours = round(`hoursPerPeriod` × (days − exempt days) ÷ period days, 2). Notes `turns 18 on 20 Oct 2026`, `part of the period (92 days)` as in the prototype.

- [ ] **Step 1: Write the failing tests** in `OwedTest` (period Jul–Dec 2026, 184 days, `hoursPerPeriod` 24, `adultAge` 18, roles `owner,tenant,family,other`; `FactsBuilder` makes facts fluently):
  - `Days::union` of 07-01..07-10 and 07-05..07-20 is 20; with 07-15..07-20 instead, 16; 07-11..07-20, 20.
  - tenant all period → 24.0, days 184.
  - born 2008-10-20 → 9.52 (24 × 73 ÷ 184), note contains `turns 18 on 20 Oct 2026`.
  - born 2015-03-01 → 0.0.
  - no birthdate → 24.0 with the birthdate note.
  - mover: lot A 07-01..09-30, lot B from 10-01 → `owed(f, p)` 24.0; `owed(f, p, A)` 12.0; `owed(f, p, B)` 12.0.
  - house-sitter only → 0.0 with the "staying temporarily" note; with `rolesOwing` including `house_sitter` → 24.0.
  - exemption share 1 for the whole period → 0.0, note `exempt (CC 3 Mar 2026)`; share 0.5 → 12.0.
  - `exemptFromAge` 75, born 1948-05-01 → 0.0; same person with `exemptFromAge` null → 24.0.
- [ ] **Step 2: Run, see them fail.** `./vendor/bin/sail pest modules/WorkHours/tests/Unit/OwedTest.php`
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run, see them pass**; full suite and typecheck.
- [ ] **Step 5: Commit** — `"Hours owed per person: age window, stays, roles and exemptions (#25)"`

---

### Task 5: The period overview and the shortfall list

Sub-issue: #25.

**Files:**
- Create: `modules/WorkHours/Obligations/{PeriodOverview,LotLine,PersonLine,ShortfallLine}.php`, `modules/WorkHours/tests/Unit/OverviewTest.php`
- Modify: `modules/WorkHours/Obligations/ObligationCalculator.php`

**Interfaces:**
- Produces: `ObligationCalculator::vacantDays(PeriodFacts $f, int $lotId): int`; `overview(PeriodFacts $f): PeriodOverview`; `myHours(PeriodFacts $f, int $personId): Owed` (owed on home lots plus `hoursPerVacantLotPeriod` share for each lot the person owns personally while it is without residents, with note `owner of lot <streetNo>, which has no residents` or `…, without residents for N days`); `shortfall(PeriodOverview $o): list<ShortfallLine>`.
- `PersonLine(int $personId, string $name, float $owed, float $done, float $short, list<string> $notes)`.
- `LotLine(LotFact $lot, string $kind /* residents|vacant|organisation */, string $billTo /* payer name, 'each person' or 'not billed' */, ?int $payerPersonId, list<PersonLine> $people, float $owed, float $done, float $short, float $amount, float $passOn, string $passOnTo, list<string> $notes)`.
- `PeriodOverview(Period $period, list<LotLine> $lots)` with `totals(): array{owed: float, done: float, short: float, amount: float}`.
- `ShortfallLine(string $payer, string $lotNo, float $hours, float $amount, string $description)`.

Rules (design, "How the hours owed are worked out"): mover share = owed on this lot ÷ owed overall, applied to done hours (round 2); short = max(0, owed − done); with `householdOffset`, lot short = Σ per household max(0, Σowed − Σdone); vacant days → personal owner owes `hoursPerVacantLotPeriod` × vacant ÷ period days, counting their done hours not already used on a home lot; organisation lots per `orgBilling` (`all_hours`: amount = `workHourHouseholds` × `hoursPerPeriod` × (`orgRate` ?? rate), people's short 0; `shortfall`: amount = short × (`orgRate` ?? rate); `residents`: `billTo` = `each person`; `none`: amount 0, short 0, pass-on 0); pass-on `worked` = min(done, owed or org hours) × org rate, `received` = amount, `none` = 0; non-organisation lots: amount = short × rate; payer per `billTo`: `lot_owner` → the current owner with `receivesInvoice`, `person` → `each person`. `billingOn` false → every amount 0 and `shortfall()` returns `[]`. Lots with no stays, no owner and nothing owed still appear (kind `vacant` when the owner owes vacant hours).

- [ ] **Step 1: Write the failing tests** in `OverviewTest` (same period and rules as Task 4, rate 25, `billTo` `lot_owner`, `orgBilling` `all_hours`, `orgPassOn` `worked`, `orgPassOnTo` `BENCH`):
  - mover with 12 h done → lot A owed 12, done 6, short 6; lot B 12/6/6; Σshort 12.
  - lot empty all period, owner lives elsewhere and has done 10 h → that lot's kind `vacant`, owner's line owed 24, done 10, short 14; at the owner's home lot their done hours are not counted twice.
  - lot whose residents leave on 2026-09-30 → `vacantDays` 92; owner owes 12.0 there.
  - organisation lot with 2 work-hour households and 10 h done → amount 1200.0, pass-on 250.0, `passOnTo` BENCH, every person short 0.
  - same with `orgBilling` `shortfall`, residents short 30 → amount 750.0; `residents` → `billTo` `each person`; `none` → amount 0, pass-on 0; `all_hours` with `orgRate` 30 and `orgPassOn` `received` → amount 1440.0 and pass-on 1440.0.
  - household offset on: A owed 24 done 30, B owed 24 done 10 → lot short 8.0; off → 14.0.
  - two current owners, the second ticked `receivesInvoice` → `billTo` is the second's name and `payerPersonId` theirs.
  - `billTo` `person` → `shortfall()` has one line per person short, named.
  - `billingOn` false → amounts 0, `shortfall()` empty.
  - `myHours` for the vacant-lot owner → 24 + their home-lot owed, with the owner note.
- [ ] **Step 2: Run, see them fail.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run, see them pass**; full suite and typecheck.
- [ ] **Step 5: Commit** — `"Period overview: movers, vacant lots, organisation lots and who is billed (#25)"`

---

### Task 6: "Receives invoice" on lot owners

Sub-issue: #25.

**Files:**
- Create: `modules/Register/database/migrations/2026_12_20_000001_add_receives_invoice_to_lot_owners.php`, `modules/Register/tests/Feature/ReceivesInvoiceTest.php`
- Modify: `modules/Register/Models/LotOwner.php`, `modules/Register/Http/Controllers/OwnershipController.php`, `modules/Register/routes/web.php`, the lot page view under `modules/Register/resources/views/lots/`

**Interfaces:**
- Produces: column `lot_owners.receives_invoice` bool default false. The migration ticks, for each lot, the current (not withdrawn, `owned_to` null) owner with the lowest id, saving through model instances.
- Produces: `LotOwner::moveInvoiceTickTo(LotOwner $owner): void` (transaction: clears it on the lot's other current owners, sets it on `$owner`, each save audited); rule in `saving`/`saved`: the first current owner of a lot is ticked; when a ticked owner's `owned_to` is set or it is withdrawn and current owners remain, the tick moves to the remaining owner with the earliest `owned_from` (then lowest id).
- Route: `POST /register/lots/{lot}/owners/{owner}/receives-invoice` (ability `edit-register`) → redirect back with status `Invoices for this lot now go to <name>.`

- [ ] **Step 1: Write the failing tests**: first owner added is ticked; a second owner is not; moving the tick leaves exactly one ticked and writes audit entries; ending the ticked owner's ownership moves the tick to the remaining owner; after a sale (old owner ended, new owner added) the new owner is ticked; a Neighbour gets 403 on the route; the lot page shows "receives invoices" next to the ticked owner.
- [ ] **Step 2: Run, see them fail.** `./vendor/bin/sail pest modules/Register/tests/Feature/ReceivesInvoiceTest.php`
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run, see them pass**; full suite (Register tests included) and typecheck.
- [ ] **Step 5: Commit** — `"Receives invoice tick on lot owners (#25)"`

---

### Task 7: Reading a period's facts from the database

Sub-issue: #25.

**Files:**
- Create: `modules/WorkHours/Obligations/PeriodFactsReader.php`, `modules/WorkHours/tests/Feature/PeriodFactsReaderTest.php`

**Interfaces:**
- Consumes: Register models (`Lot`, `LotOwner`, `Household`, `Occupancy`, `Person`, `Organisation`), WorkHours models, `Period`.
- Produces: `PeriodFactsReader::read(Period $p, PeriodCalendar $calendar): PeriodFacts`. Ignores withdrawn rows. Stays overlapping the period; ownerships overlapping it; `workHourHouseholds` = households of the lot with `does_work_hours`; `hoursDone[personId]` = Σ hours of current entries credited to the person whose task `counts()`, and either `count_in_period` equals the period start, or `count_in_period` is null and `work_date` is within the period.

- [ ] **Step 1: Write the failing test**: build a small register with factories (two lots, a mover, an organisation lot, an exemption, entries on a listed, a declined and a withdrawn task, one carried into the next period); assert each fact list and that `hoursDone` excludes the declined, withdrawn and carried entries; then `(new ObligationCalculator($rules))->overview($facts)` gives the mover split from Task 5.
- [ ] **Step 2: Run, see it fail.** — [ ] **Step 3: Implement** with eager-loaded queries (one query per table). — [ ] **Step 4: Run, see it pass**; full suite and typecheck.
- [ ] **Step 5: Commit** — `"Read a period's facts for the hours-owed calculation (#25)"`

---

### Task 8: Abilities, menu, task lists and convenor emails

Sub-issue: #24.

**Files:**
- Create: `modules/WorkHours/Access/WorkHoursAbilities.php`, `modules/WorkHours/Http/Controllers/TaskListController.php`, `modules/WorkHours/Http/Controllers/ProjectController.php`, `modules/WorkHours/Tasks/{AddTask,ReviewTask,TaskNotifier}.php`, `modules/WorkHours/Mail/{TaskAdded,TaskDeclined}.php`, mail views, `modules/WorkHours/resources/views/tasks/index.blade.php`, `modules/WorkHours/tests/Feature/TaskListTest.php`, `modules/WorkHours/tests/Feature/TaskEmailTest.php`
- Modify: `resources/views/layouts/app.blade.php` (nav link "Work hours" for anyone with a person record), routes

**Interfaces:**
- Produces Gates: `record-for-others` (Treasurer, Bookkeeper, Secretary); `manage-group-tasks` (User, Group): the user's person is a current convenor of the group, or Treasurer, or Secretary; `view-wh-periods` (Treasurer, Bookkeeper, Auditor); `view-wh-reports` (Treasurer, Bookkeeper, Secretary, Auditor); `manage-exemptions` (Treasurer, Secretary); `view-exemptions` (those plus Auditor); `manage-paper-sheets` (Treasurer, Bookkeeper, Secretary); `withdraw-any-entry` (Treasurer, Secretary). The Auditor never passes a changing ability.
- Produces: `AddTask::handle(User $by, Project $project, string $name, ?string $scope): Task` — approved at once (approved_by = `$by`) when `$by` passes `manage-group-tasks` for the project's group; otherwise `TaskNotifier::added($task)`.
- `TaskNotifier::recipients(Group $g, User $except): Collection<User>` — users of the group's current convenors, minus `$except`, minus people without a log-in; empty → all Secretary users minus `$except`. `added(Task)` sends `TaskAdded` (task, group, project, scope, who added it, link to `/work-hours/tasks#task-{id}`); `declined(Task)` sends `TaskDeclined` (note) to the users of everyone with current entries on the task.
- `ReviewTask::approve(User, Task)`, `decline(User, Task, string $note)`, `close(User, Task)` — each checks `manage-group-tasks`; a convenor cannot approve or decline a task they added (the Treasurer and Secretary also not); decline is refused once the earliest recordable date (Task 9) is after every entry's date on it, except for the Treasurer and Secretary.
- Routes (auth): `GET /work-hours/tasks`; `POST /work-hours/projects` (group, name; `manage-group-tasks`); `POST /work-hours/projects/{project}/complete`; `POST /work-hours/projects/{project}/tasks` (anyone with a person record); `POST /work-hours/tasks/{task}/approve|decline|close`. Buttons use htmx and return the task row partial.
- The page shows, per group: active projects and their open tasks; for users who may manage the group, a "Not yet approved" list at the top with approve, decline (note required) and close.

- [ ] **Step 1: Write the failing tests**:
  - `TaskListTest`: a neighbour adds a task → it is listed and unapproved; a convenor of the group adds one → approved by them; a convenor approves another's task → `approved_by`, `approved_at` set and an audit entry; the adder cannot approve their own; decline needs a note and sets status `declined`; close sets `closed`; a neighbour gets 403 on approve; the Auditor gets 403 on every POST; a completed project's tasks leave the page.
  - `TaskEmailTest` (`Mail::fake()`): a neighbour's task emails both convenors, not the adder; a task added by a convenor sends nothing; a group with no convenor emails the Secretary; a group whose only convenor added the task emails the Secretary; declining emails the people with hours on it.
- [ ] **Step 2: Run, see them fail.** — [ ] **Step 3: Implement.** — [ ] **Step 4: Run, see them pass**; `npm run build`, full suite and typecheck.
- [ ] **Step 5: Commit** — `"Group task lists: add first, convenors approve, decline or close (#24)"`

---

### Task 9: Recording time and withdrawing entries

Sub-issue: #23.

**Files:**
- Create: `modules/WorkHours/Http/Controllers/RecordController.php`, `modules/WorkHours/Http/Controllers/EntryWithdrawController.php`, `modules/WorkHours/Entries/{RecordEntry,RecordingWindow}.php`, `modules/WorkHours/resources/views/record.blade.php`, `modules/WorkHours/tests/Feature/RecordTimeTest.php`, `modules/WorkHours/tests/Unit/RecordingWindowTest.php`

**Interfaces:**
- Produces: `RecordingWindow::earliest(CarbonImmutable $today): CarbonImmutable` — start of the previous period while `cutoffDays` (of the previous period's rules) is null or today ≤ previous end + cutoffDays; otherwise start of the current period. `RecordingWindow::allows(CarbonImmutable $date, CarbonImmutable $today): bool` — earliest ≤ date ≤ today.
- Produces: `RecordEntry::handle(User $by, array $input): Entry` with input keys `task_id` or (`project_id`, `new_task_name`, `new_task_scope`), `work_date`, `hours`, `note`, `credit_person_id` (optional), `worker_person_id` (only with `record-for-others`), `count_in_period` (Task 15), `not_a_double` (Task 14), `paper_sheet_id` (Task 16). Refuses: future dates, dates outside the window, hours ≤ 0, hours with more than 2 decimals, hours above `maxHoursPerDay`, tasks that do not `counts()`, closed tasks, board tasks, completed projects, withdrawn tasks. A new task goes through `AddTask` first. `entered_by` is always the user.
- Routes: `GET/POST /work-hours/record`; `POST /work-hours/entries/{entry}/withdraw` (reason required). A neighbour may withdraw their own entries (worker or entered by them, no paper sheet) while `RecordingWindow::allows(work_date)`; `withdraw-any-entry` may withdraw any.
- The form lists open tasks grouped by group and project, plus "Something not on the list" (pick a group's project, give a name and scope). "These hours count for someone else" picks from the people of the user's own households and the people they care for; with `record-for-others` any person can be the worker.

- [ ] **Step 1: Write the failing tests**:
  - `RecordingWindowTest` (rules built directly): cut-off 30, today 2027-01-20 → earliest 2026-07-01; today 2027-02-05 → 2027-01-01; cut-off null → 2026-07-01 on any day in Jan–Jun 2027.
  - `RecordTimeTest`: a neighbour records 2.5 h on a listed task → entry saved with `entered_by` the user and credited to themselves; future date refused; a date before the window refused; 0, −1, 2.555 and 17 h refused (max 16); a declined, closed, withdrawn or board task refused; adding a new task while recording creates it (unapproved, convenors emailed) and the entry; counting for a household member sets `credit_person_id`; the Secretary records for another person; a neighbour cannot set `worker_person_id`; a neighbour withdraws their own entry with a reason and it stays visible as withdrawn; they cannot withdraw another's; 31 Dec and 1 Jan entries land in the right periods.
- [ ] **Step 2: Run, see them fail.** — [ ] **Step 3: Implement.** — [ ] **Step 4: Run, see them pass**; build, full suite and typecheck.
- [ ] **Step 5: Commit** — `"Record time and withdraw entries (#23)"`

---

### Task 10: My hours

Sub-issue: #23.

**Files:**
- Create: `modules/WorkHours/Http/Controllers/MyHoursController.php`, `modules/WorkHours/resources/views/my-hours.blade.php`, `modules/WorkHours/tests/Feature/MyHoursTest.php`

**Interfaces:**
- Consumes: `PeriodCalendar`, `WorkHoursRules`, `PeriodFactsReader`, `ObligationCalculator::myHours`.
- Route: `GET /work-hours` (and `?period=Y-m-d` for an earlier period). Shows done of owed with a bar, what is left, the notes, the entries for the period (withdrawn struck through with their reason, declined-task entries marked with the convenor's note, "recorded by <name>" when someone else typed it, "for <name>" when credited to someone else), and the board nudge when `boardNudge` is on, hours are left and open board jobs exist ("N jobs on the job board, about H hours. Have a look if any suit you.").
- A user with no person record sees "Your log-in is not linked to a person in the register, so there are no work hours to show." (status 200).

- [ ] **Step 1: Write the failing tests**: a tenant with 6 h done sees `6 of 24` and `18 hours to go`; a person turning 18 sees the note; entries credited to them by someone else are listed, another neighbour's are not; a withdrawn entry is shown struck through and not counted; a log-in with no person sees the message; with no `wh.hours_per_period` line the page returns 503 with the setting named.
- [ ] **Step 2–4**: fail, implement, pass; build, full suite, typecheck.
- [ ] **Step 5: Commit** — `"My hours page (#23)"`

---

### Task 11: Period overview and shortfall list pages

Sub-issue: #25.

**Files:**
- Create: `modules/WorkHours/Http/Controllers/PeriodController.php`, views `periods/overview.blade.php`, `periods/shortfall.blade.php`, `modules/WorkHours/tests/Feature/PeriodPagesTest.php`

**Interfaces:**
- Routes (`view-wh-periods`): `GET /work-hours/periods` (redirects to the current period), `GET /work-hours/periods/{start}` (overview: one block per lot with its people, owed, done, short, amount, payer, notes; totals at the top; links to the shortfall list, possible doubles with a count, and the unapproved-tasks total), `GET /work-hours/periods/{start}/shortfall` (the `ShortfallLine`s as a table to work from while entering invoices in MYOB, with totals; a print layout). `{start}` resolved by `PeriodCalendar::fromKey`. With `billingOn` false, amounts and the shortfall link are hidden and the page says billing is switched off.

- [ ] **Step 1: Write the failing tests**: the Bookkeeper sees the overview with a seeded mover split; the Auditor can read both pages; a Neighbour and a Convenor get 403; the shortfall list shows the ticked owner as payer and the amount; `billingOn` no hides amounts; an invalid `{start}` gives 404; no "csv" link anywhere on either page.
- [ ] **Step 2–4**: fail, implement, pass; build, full suite, typecheck.
- [ ] **Step 5: Commit** — `"Period overview and shortfall list (#25)"`

---

### Task 12: GM dashboards

Sub-issue: #25.

**Files:**
- Create: `modules/WorkHours/Http/Controllers/ReportController.php`, `modules/WorkHours/Reports/UnapprovedTasks.php`, views `reports/unapproved.blade.php`, `reports/summary.blade.php`, a shared print layout partial `resources/views/reports/print-header.blade.php` in the module, `modules/WorkHours/tests/Feature/ReportsTest.php`

**Interfaces:**
- Produces: `UnapprovedTasks::for(Period $p): array{total: float, tasks: list<array{task: Task, group: string, project: string, added: CarbonImmutable, hours: float, people: int}>}` — current entries in the period on tasks with `approved_at` null and status not `declined`.
- Routes (`view-wh-reports`): `GET /work-hours/periods/{start}/unapproved`, `GET /work-hours/periods/{start}/summary`. Summary: hours owed, done and short across Bend, hours done per group, number of lots short and the total amount (hidden when billing is off). Both: key figures first in large type, short tables, a print layout (`print:` variants: no nav, period, printed date, settings in force, page breaks between groups). Neither names any person.

- [ ] **Step 1: Write the failing tests**: 53 h on two unapproved tasks and 10 h on an approved one → total `53` and both tasks with hours and people counts; declined tasks excluded; no person's name appears in either page's HTML (assert seeded names absent); the Secretary and Auditor see them, a Neighbour gets 403; the summary totals match the overview's `totals()`.
- [ ] **Step 2–4**: fail, implement, pass; build, full suite, typecheck.
- [ ] **Step 5: Commit** — `"GM dashboards: work-hours summary and unapproved tasks (#25)"`

---

### Task 13: Exemptions

Sub-issue: #25.

**Files:**
- Create: `modules/WorkHours/Http/Controllers/ExemptionController.php`, view `exemptions/index.blade.php`, `modules/WorkHours/tests/Feature/ExemptionsTest.php`

**Interfaces:**
- Routes: `GET /work-hours/exemptions` (`view-exemptions`), `POST /work-hours/exemptions` (`manage-exemptions`: person, from, to nullable, share > 0 and ≤ 1, decision_ref required ≤ 80), `POST /work-hours/exemptions/{exemption}/withdraw` (reason). The form's help text: "Write the decision only, for example 'CC 3 Mar 2027'. Never write the reason."

- [ ] **Step 1: Write the failing tests**: the Secretary adds a half exemption and the person's My hours owed halves; share 0 and 1.5 refused; decision_ref over 80 characters refused; the Auditor can read but gets 403 on POST; a Neighbour gets 403 on the page; withdrawing restores the owed hours.
- [ ] **Step 2–4**: fail, implement, pass; build, full suite, typecheck.
- [ ] **Step 5: Commit** — `"Exemptions by decision, without reasons (#25)"`

---

### Task 14: Double-entry checks

Sub-issue: #27.

**Files:**
- Create: `modules/WorkHours/Entries/DoubleCheck.php`, `modules/WorkHours/Http/Controllers/DoublesController.php`, view `periods/doubles.blade.php`, `modules/WorkHours/tests/Feature/DoublesTest.php`
- Modify: `RecordEntry`, `record.blade.php`

**Interfaces:**
- Produces: `DoubleCheck::reasons(int $workerId, int $creditId, CarbonImmutable $date, int $taskId, float $hours): list<string>` — over current entries: exactly the same line; same task and day with different hours (`2 h on the same task and day are already recorded (online) – a correction, or extra time?`); someone else recorded that task and day for this person; and the day total with this line above `maxHoursPerDay` (this last one also blocks saving). The source is `online` or `paper sheet P-…`.
- `RecordEntry` refuses with the reasons unless `not_a_double` is ticked (stores `double_confirmed_by`); the over-the-day case is refused even then.
- `DoublesController` (`view-wh-periods` to see, Treasurer/Bookkeeper to act): `GET /work-hours/periods/{start}/doubles` lists groups of same credit person, day and task with more than one current entry where any has `double_kept_by` null, and days over the maximum; `POST /work-hours/doubles/keep` (entry ids → sets `double_kept_by`/`_at` on each); withdrawing uses the Task 9 route. The overview shows how many groups are waiting.

- [ ] **Step 1: Write the failing tests**: each of the four reasons appears in the right case; saving with a reason and no tick is refused, with the tick saved; 10 h + 7 h on one day refused with the tick (max 16); the doubles page lists a pair; "keep all" removes it from the list; withdrawing one removes it too.
- [ ] **Step 2–4**: fail, implement, pass; build, full suite, typecheck.
- [ ] **Step 5: Commit** — `"Double-entry checks at entry and before billing (#27)"`

---

### Task 15: Carry-over

Sub-issue: #28.

**Files:**
- Create: `modules/WorkHours/Entries/CarryOver.php`, `modules/WorkHours/tests/Feature/CarryOverTest.php`
- Modify: `RecordEntry`, `record.blade.php`

**Interfaces:**
- Produces: `CarryOver::allowed(int $personId, Period $p): bool` — `carryOver` `everyone` → true; `none` → false; `vacant_nonresident` → the person personally owns a lot in the period that has vacant days in it and they have no stay on that lot in the period. `CarryOver::choices(Period $worked): list<Period>` → the previous, the worked and the next period.
- The form shows "Count these hours in" (this, previous or next period) only when allowed; `RecordEntry` stores `count_in_period` as that period's start and refuses a value when not allowed or not one of the three.

- [ ] **Step 1: Write the failing tests**: an owner of a vacant lot living elsewhere sees the choice and an entry counted in the next period moves from this period's done hours to the next's (via `PeriodFactsReader`); a tenant does not see it and a forged value is refused; with `everyone`, a tenant may; with `none`, nobody.
- [ ] **Step 2–4**: fail, implement, pass; build, full suite, typecheck.
- [ ] **Step 5: Commit** — `"Carry-over for owners of vacant lots (#28)"`

---

### Task 16: Paper sheets

Sub-issue: #26.

**Files:**
- Create: `modules/WorkHours/Http/Controllers/PaperSheetController.php`, `modules/WorkHours/Http/Controllers/UploadController.php`, views `paper/index.blade.php`, `paper/show.blade.php`, `paper/print.blade.php`, `modules/WorkHours/tests/Feature/PaperSheetsTest.php`
- Modify: `RecordEntry` (paper sheet lines use the sheet's `received_date` for the window), `my-hours.blade.php` ("from paper sheet P-2027-004")

**Interfaces:**
- Routes: `GET /work-hours/paper/print?person=` (printable sheet: name, period, 14 lines, this period's open tasks as codes `T<id>`; blank when no person; anyone may print their own, `manage-paper-sheets` for others); `GET /work-hours/paper` and `POST /work-hours/paper` (log a handed-in sheet: person, received date, total on the sheet, optional scan image ≤ 5 MB → `ref` `P-<year of received date>-<3-digit sequence within that year>`); `GET /work-hours/paper/{sheet}` (enter lines against it through `RecordEntry` with `paper_sheet_id`); `POST /work-hours/paper/{sheet}/check` (marks `entered`; when the entered total differs from `hours_on_sheet`, `difference_reason` is required); `GET /work-hours/files/{kind}/{id}` serves a scan or photo from the `local` disk after checking the page's ability. All `manage-paper-sheets` except printing your own.

- [ ] **Step 1: Write the failing tests**: refs run P-2027-001, P-2027-002 and restart in 2028; a line dated within the window of the received date is accepted though today is past the cut-off; checking with a different total needs a reason; the neighbour's My hours shows "from paper sheet P-2027-001"; a Neighbour gets 403 on `/work-hours/paper`; the scan is not reachable under `public/` and the file route refuses a Neighbour; the print page lists the open task codes.
- [ ] **Step 2–4**: fail, implement, pass; build, full suite, typecheck.
- [ ] **Step 5: Commit** — `"Paper sheets: log, enter, check and print (#26)"`

---

### Task 17: Job board

Sub-issue: #29.

**Files:**
- Create: `modules/WorkHours/Http/Controllers/BoardController.php`, `modules/WorkHours/Board/BoardJobs.php`, `modules/WorkHours/Mail/BoardJobClaimed.php`, views `board/index.blade.php`, `board/mine.blade.php`, `modules/WorkHours/tests/Feature/JobBoardTest.php`

**Interfaces:**
- Produces: `BoardJobs::post(User $by, Group $g, ?Project $p, string $what, ?string $details, ?float $estHours, ?string $neededBy): BoardJob` (task with `is_board` true under `$p` or the group's "General jobs" project, made when first needed; approved at once when `$by` may manage the group, otherwise convenors emailed as in Task 8); `take(User, BoardJob)`, `giveBack(User, BoardJob)`, `claim(User, BoardJob, string $finishedOn, float $hours, ?UploadedFile $photo, ?string $note): Entry` (entry on the job's task through `RecordEntry` rules except the board-task refusal; counts at once; emails the group's convenors with `BoardJobClaimed`, flagged when hours exceed the estimate by more than `boardFlagOverPercent` percent); `markDone(User, BoardJob)`; `notFinished(User, BoardJob, string $note)` (withdraws the claim entry with the note, state back to `taken`). Nobody checks their own job; when the convenor did the job, the Treasurer or Bookkeeper may check it.
- Routes: `GET /work-hours/board`, `GET /work-hours/board/mine`, `POST /work-hours/board`, `POST /work-hours/board/{job}/take|give-back|claim|done|not-finished`.

- [ ] **Step 1: Write the failing tests**: a neighbour posts a job → open on the board, convenors emailed; take → leaves the open list, shows under My jobs; claim 3 h → the hours count in My hours at once and the email goes out, flagged when 4 h is claimed against an estimate of 2 with 50 percent; not finished → entry withdrawn, job back with the taker; done → state `done`; the claimer cannot mark their own job done; board tasks never appear in the record form; every step writes an audit entry.
- [ ] **Step 2–4**: fail, implement, pass; build, full suite, typecheck.
- [ ] **Step 5: Commit** — `"Job board: post, take, claim and check (#29)"`

---

### Task 18: Made-up data and the finishing checks

Sub-issue: #23.

**Files:**
- Create: `modules/WorkHours/Seeders/WorkHoursSeeder.php`, `modules/WorkHours/tests/Feature/WorkHoursSeederTest.php`
- Modify: `database/seeders/DatabaseSeeder.php` (call it after `RegisterSeeder`)

**Interfaces:**
- Produces: a seeder that refuses production (same message style as `RegisterSeeder`), skips when `wh_projects` has rows, adds the settings lines with today's values from the design's table (decision `Made-up seed data`, from `2016-11-19`; `wh.cutoff_days` empty), a "Bend meetings" task (approved) and a few projects and tasks per seeded group, some unapproved tasks, entries for about half the seeded adults across the current and previous period, one exemption, one paper sheet with lines, and two board jobs (one open, one claimed).

- [ ] **Step 1: Write the failing test**: the seeder refuses when the environment is production; after `CoreSeeder`, `RegisterSeeder` and it, the overview for the current period renders for the Treasurer, the unapproved report has a total above 0, and running the seeder twice adds nothing.
- [ ] **Step 2–4**: fail, implement, pass. Then `./vendor/bin/sail artisan migrate:fresh --seed`, `./vendor/bin/sail npm run build`, the full suite and typecheck; open `/work-hours`, `/work-hours/tasks`, `/work-hours/periods`, the two dashboards (also in the browser's print preview) and `/work-hours/board` locally and check they render on a phone width.
- [ ] **Step 5: Commit** — `"Made-up work-hours data for local and staging (#23)"`
