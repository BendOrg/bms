# Old BMS Import Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Import the old Cmfive BMS (people, lots, owners, households, occupancies, work categories, periods, work entries) once into an empty new BMS, driven by one shell script with a check run before any write.

**Architecture:** Core owns `bms:import`, a CSV reader, a report, a run context (old id → new record map) and a registry of importers that each module fills from its provider (like `DemoSeeders`). Core imports people, Register the register and log-ins, Work hours the category tree (as groups, projects, tasks), exemptions, entries and billed marks. The check run executes inside a transaction that is always rolled back; the write run saves through the models, in batches, with mail and queue forced to `array`/`sync`. `scripts/import-old-bms.sh` wraps everything, locally through Sail and on production over SSH.

**Tech Stack:** PHP 8.3, Laravel 13, MariaDB 11.4, Pest, bash.

**Spec:** `docs/superpowers/specs/2026-12-20-old-bms-import-design.md`

## Global Constraints

- Every commit message names its task's sub-issue, written below as `#ISSUE`: Task 1 is #399, Task 2 #400, Task 3 #401, Task 4 #402, Task 5 #403, Task 6 #404, Task 7 #405, Task 8 #406, Task 9 #407 (parent #398). Branch `feature/398-old-bms-import` from `develop`.
- Run `sail pest`, `sail npm run typecheck`, `sail bin pint --dirty` and `sail bin phpstan analyse` before every commit; the baseline must not grow.
- No mail of any kind during an import, check or write: `config(['mail.default' => 'array', 'queue.default' => 'sync'])` for the whole command.
- The CSVs are never committed. Locally they live in `storage/app/private/import/` (git-ignored); the test fixtures are made-up data only (rule 5).
- The command refuses any `app()->environment()` other than `local`, `production` and `testing`.
- Every imported row is saved through its model (`RecordsAudit`), never with `DB::table()` (rules 2, 9).
- Transactions of at most 200 rows, `DB::transaction($work, 3)` (rule 14).
- No new migration. No access-group key in non-seeder code (rule 8).
- CSV format: comma-separated, `"` quoting, header row, UTF-8, the literal `NULL` for an empty value.
- Old end dates are the last day (inclusive). New `owned_to` and `moved_out` are the first day after (exclusive): add one day. `wh_exemptions.to_date` is inclusive: copy as is.
- Imported people get `login = user` only if: old user active, not deleted, not a group user, has an email, and on the import day owns a lot or lives on one. Everyone else `login = none`. `invited_at` stays null; nobody gets a password.
- Server PHP: `/usr/local/bin/php` (override `BMS_PRODUCTION_PHP`); app root `~/bms-production.bend.org.au` (override `BMS_PRODUCTION_ROOT`); SSH target from `BMS_PRODUCTION_SSH`, never committed.

## Review Focus

1. A listener or job that would mail someone during the write (a queued mail from a model save): the write run must send nothing. Test with `Mail::fake()` + `Queue::fake()` asserting nothing sent or pushed, in Task 9.
2. A CSV saved in Latin-1 (the old tables are `latin1`): a name like "Zoë" must be a problem naming the file and line, never mojibake in the register. Test in Task 2.
3. An imported resident uses "Forgot your password?" with their old email in different case (`Anna@Example.org`): the link must go out and the set-password page must work for a contact with a null password. Test in Task 5.
4. Running the write a second time on the same database: refused by the check before anything is written, with the "register is not empty" problem. Test in Task 9.
5. The check run leaves no trace: no contact, no `wh_periods` row minted by a period lookup, no audit entry. Tests in Task 3 (audit entries, contacts) and Task 9 (`wh_periods`).

---

### Task 1: Export SQL and the made-up fixture

**Files:**
- Create: `scripts/old-bms-export/people.sql`, `lots.sql`, `lot_owners.sql`, `households.sql`, `occupants.sql`, `work_categories.sql`, `work_periods.sql`, `work_entries.sql`
- Create: `scripts/old-bms-export/README.txt`
- Create: `tests/Support/OldBms/*.csv` (the same eight names, made-up rows)
- Create: `tests/Support/OldBmsFixture.php`

**Interfaces:**
- Produces: the CSV columns below, which every later task reads by these exact names.
- Produces: `Tests\Support\OldBmsFixture::folder(array $edits = []): string` copies the eight fixture files to a fresh temp folder and returns its path; `$edits` maps a file name to `callable(list<array<string,string>> $rows): list<array<string,string>>`, applied before writing.

The CSV columns (header row, in this order):

| File | Columns |
|---|---|
| `people.csv` | `id, login, first_name, last_name, email, phone, mobile, is_active, is_group, is_deleted` |
| `lots.csv` | `id, lot_number, households_count, unit_entitlement` |
| `lot_owners.csv` | `id, lot_id, user_id, d_start, d_end, address1, address2, town, postcode, state, country, notes` |
| `households.csv` | `id, lot_id, streetnumber, is_chl, is_occupied` |
| `occupants.csv` | `id, household_id, user_id, d_start, d_end, pays_electricity, does_workhours` |
| `work_categories.csv` | `id, parent_id, title, description` |
| `work_periods.csv` | `id, d_start, d_end, is_closed, monthly_person_hours, sapphs_per_hour` |
| `work_entries.csv` | `id, workperiod_id, user_id, attributed_user_id, household_id, d_date, hours, description, category_id, creator_id` |

- [ ] **Step 1: Read the real Cmfive `user` and `contact` columns** from `2pisoftware/cmfive-core` on GitHub (the admin module's install migration). Write `people.sql` as `user u LEFT JOIN contact c ON c.id = u.contact_id`, aliasing to the columns above (`phone` from `homephone`, `mobile` from `mobile`; `first_name` falls back to `u.login` when there is no contact). Select every user that is active and not deleted, plus every user any exported `bend_*` row (not deleted) refers to through `user_id`, `attributed_user_id` or `creator_id`.
- [ ] **Step 2: Write the seven `bend_*` queries** from `bms-old-main/install/migrations/*.php` (not `db.sql`, which is older): each selects the columns above with `AS` aliases and `WHERE is_deleted = 0`, ordered by `id`. Where the migrations and `db.sql` disagree (the entry's category column `bend_work_category_id` vs `bend_workcategory_id`; `bend_lot_owner.notes` and the address fields), use the migration's name and add an SQL comment naming the alternative. `lots.sql` selects `'' AS unit_entitlement` for Carsten to fill.
- [ ] **Step 3: Write `README.txt`**: how to export each query from phpMyAdmin (SQL tab, run, Export, CSV, "Put columns names in the first row" on, "Replace NULL with" `NULL`, character set utf-8) or with the `mysql` client, the file name for each, that `unit_entitlement` must be filled in, and that the files must never be committed or put on staging.
- [ ] **Step 4: Write the made-up fixture.** Three lots (one with two households, one whose `bend_household.is_chl = 1`), seven people: a couple owning and living on lot 1 (one of them active with an email in mixed case, `Anna.Made@Example.test`), a tenant on lot 2, a child with `does_workhours = 0`, a former resident with `is_deleted = 1` who moved out in 2018 and has entries, a group user (`is_group = 1`) owning lot 3, and an inactive user. Categories four levels deep plus one top-level with direct entries. Periods: `2016-07-01..2016-12-31` closed, `2017-01-01..2017-06-30` closed, `2026-07-01..2026-12-31` open. About twenty entries across them, one with `attributed_user_id = NULL`, one filed under a period that does not hold its date, one with a 300-character description, one with `category_id = NULL`.
- [ ] **Step 5: Write `OldBmsFixture::folder()`** (temp folder under `sys_get_temp_dir()`, written with `fputcsv`, `NULL` for null).
- [ ] **Step 6: Commit** `git commit -m "Import: export SQL for the old BMS and a made-up fixture (#ISSUE)"`

### Task 2: Core reading parts and the importer registry

**Files:**
- Create: `modules/Core/Import/OldBmsData.php`, `ImportReport.php`, `ImportRun.php`, `OldBmsImporter.php`, `OldBmsImporters.php`
- Modify: `modules/Core/Modules/ModuleServiceProvider.php` (new hook, registered in `boot()` after `demoSeeder`)
- Test: `modules/Core/tests/Unit/Import/OldBmsDataTest.php`, `modules/Core/tests/Unit/Import/ImportRunTest.php`

**Interfaces:**
- Produces:
  - `OldBmsData::__construct(string $folder)`; `rows(string $file): list<array<string, ?string>>` (header-keyed; `NULL` → `null`; cached); `require(string $file, list<string> $columns, ImportReport $report): bool` (reports a missing/unreadable file, a non-UTF-8 line as `"{$file} line {$n} is not UTF-8"`, or each missing column; true when usable).
  - `ImportReport`: `problem(string $text): void`, `warning(string $text): void`, `made(string $what, int $count): void`, `hasProblems(): bool`, `problems(): list<string>`, `warnings(): list<string>`, `counts(): array<string,int>`.
  - `ImportRun::__construct(Contact $by, AccessGroup $accessGroup)`; public readonly `$by`, `$accessGroup`; `remember(string $oldTable, int $oldId, Model $new): void`; `find(string $oldTable, int $oldId): ?Model`; `inBatches(iterable $items, callable $save): void` (transactions of 200, `DB::transaction(..., 3)`).
  - `interface OldBmsImporter { public function check(OldBmsData $data, ImportReport $report): void; public function write(OldBmsData $data, ImportReport $report, ImportRun $run): void; }`
  - `OldBmsImporters`: `add(class-string<OldBmsImporter>)`, `all(): list<class-string<OldBmsImporter>>` (singleton, provider order).
  - `ModuleServiceProvider::oldBmsImporter(): ?string` (default null), registered into `OldBmsImporters`.

- [ ] **Step 1: Write the failing tests**: `reads rows by header with NULL as null`; `reports a missing file by name`; `reports a missing column by name`; `reports a Latin-1 line with file and line number` (write `"Zo\xEB"` raw); `remembers and finds a new record by old table and id`; `inBatches commits every 200 items` (count `DB::transactionLevel()` entries via a spy callable over 450 items: 3 transactions).
- [ ] **Step 2: Run them**: `sail pest modules/Core/tests/Unit/Import` — FAIL, classes missing.
- [ ] **Step 3: Implement the five classes and the provider hook.** Read with `SplFileObject` + `fgetcsv`; check UTF-8 with `mb_check_encoding` per raw line before parsing.
- [ ] **Step 4: Run them** — PASS.
- [ ] **Step 5: Commit** `"Import: CSV reading, report, run and the importer registry in Core (#ISSUE)"`

### Task 3: The `bms:import` command

**Files:**
- Create: `modules/Core/Console/ImportOldBms.php`
- Modify: `modules/Core/CoreServiceProvider.php` (`consoleCommands`)
- Test: `modules/Core/tests/Feature/ImportOldBmsCommandTest.php`

**Interfaces:**
- Consumes: Task 2.
- Produces: `bms:import {folder} {--as= : email of an active system admin} {--access-group= : key of the access group imported log-ins join} {--check}`. Exit 0 on a clean check or a finished write, 1 on problems or failure.

Behaviour: refuse an environment outside `local`, `production`, `testing` (a problem). Resolve `--as` to a current, active contact whose `isSystemAdmin()` (else a problem) and `--access-group` to a current `AccessGroup` by key (else the problem `"No current access group has the key '{$key}'."`). Set mail and queue as in Global Constraints. Run every registered importer's `check()` in registry order inside `DB::beginTransaction()` … `DB::rollBack()` (always rolled back, so period minting leaves nothing). Print problems, then warnings. With `--check` or any problem, stop there. Otherwise run the checks again the same way, then `Auth::setUser($by)`, `AuditTrail::record('core', 'old_bms_import_started', ...)`, each importer's `write()` in order, `AuditTrail::record('core', 'old_bms_import_finished', ...)` naming the counts, and print the counts. On any `Throwable` during the write, print `The import stopped part way. The database now holds part of it: rebuild the database before trying again.` and the exception's message, and exit 1.

- [ ] **Step 1: Write the failing tests** with a test importer registered in `beforeEach` (`app(OldBmsImporters::class)->add(...)`, an anonymous-class-backed named test class): `--check prints problems and warnings and writes nothing` (the test importer's `check()` saves a contact; assert `Contact::count()` and `AuditEntry::count()` unchanged afterwards); `refuses an --as who is not a system admin`; `refuses an unknown access group key`; `a write with a problem writes nothing`; `a write records the start and finish audit entries as the --as admin`; `a failing importer prints the part-way message and exits 1`; `staging is refused` (`app()->detectEnvironment(fn () => 'staging')`).
- [ ] **Step 2: Run** `sail pest modules/Core/tests/Feature/ImportOldBmsCommandTest.php` — FAIL.
- [ ] **Step 3: Implement `ImportOldBms`.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `"Import: the bms:import command with its check run (#ISSUE)"`

### Task 4: People (Core)

**Files:**
- Create: `modules/Core/Import/PeopleImporter.php`
- Modify: `modules/Core/CoreServiceProvider.php` (`oldBmsImporter()` returns it)
- Test: `modules/Core/tests/Feature/ImportPeopleTest.php`

**Interfaces:**
- Consumes: Tasks 1–3.
- Produces: `ImportRun::find('user', $oldId)` returns the `Contact` for every row of `people.csv`. Every contact is saved with `login = none`; Task 5 gives log-ins.

Rules: an email matching an existing contact (lower case, trimmed, not withdrawn) reuses that contact and fills only its blank fields. A group user becomes an organisation contact (`organisation_name` = trimmed first and last name, else `login`) and a warning. A deleted user is imported like any other, with no log-in. Check: `people.csv` columns; duplicate emails among rows that are active, not deleted, not group users are a problem naming both ids.

- [ ] **Step 1: Write the failing tests**: `imports each person once`; `reuses the existing admin by email in any case and fills only blanks`; `makes an organisation contact from a group user and warns`; `two active people with one email are a problem`; `nobody gets a log-in or invited_at here`.
- [ ] **Step 2: Run** `sail pest modules/Core/tests/Feature/ImportPeopleTest.php` — FAIL.
- [ ] **Step 3: Implement `PeopleImporter`.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `"Import: people from the old BMS (#ISSUE)"`

### Task 5: The register (Register)

**Files:**
- Create: `modules/Register/Import/RegisterImporter.php`
- Modify: `modules/Register/RegisterServiceProvider.php` (`oldBmsImporter()`)
- Test: `modules/Register/tests/Feature/ImportRegisterTest.php`

**Interfaces:**
- Consumes: `ImportRun::find('user', id)` (Task 4).
- Produces: `find('bend_lot', id)` → `Lot`, `find('bend_household', id)` → `Household`, `find('bend_household_occupant', id)` → `Occupancy`.

Write order, each in `inBatches`:
1. Lots: `lot_no` = lot number as text, `households_count`, `unit_entitlement`.
2. Owners, ordered by `d_start`, `id`: `owned_from`, `owned_to` = `d_end + 1 day` or null. The model's own `saving` hook ticks "receives invoice" for the first current owner, which by this order is the longest-standing. Address fields joined into the contact's `address` (lines joined with `", "`) and `notes` appended to its notes, only where blank.
3. Households: `label` = street number, defaults otherwise.
4. Occupancies, ordered by `d_start`, `id`: `moved_in`, `moved_out` = `d_end + 1 day` or null, `role` = `owner` when the contact `isOwningOn` the household's lot on `moved_in`, else `tenant`.
5. Log-ins: each contact meeting the rule in Global Constraints gets `login = user`, `active = true` (set with `forceFill`, as `CoreSeeder::makeUser` does, no password, no `invited_at`) and `$run->accessGroup->addMember($contact, $run->by)`.

Check: problems for a blank or non-numeric `unit_entitlement`, a `lot_id`/`household_id`/`user_id` not in its file, an owner or occupant without `d_start`, an end before its start, and a register that is not empty (any current `Lot`, `Occupancy` or `LotOwner`). Warnings: each lot with more than one current owner, each `is_chl` household.

- [ ] **Step 1: Write the failing tests** with `OldBmsFixture::folder()`: `imports lots, owners, households and occupancies with exclusive end dates`; `the longest-standing current owner receives the invoice`; `an occupant who owned the lot on move-in is an owner, others tenants`; `only current residents and owners get a log-in, in the named access group, without invited_at`; `a blank unit entitlement is a problem`; `a register that is not empty is a problem`; `warns about is_chl households and lots with several current owners`; Review Focus 3: `an imported resident can ask for a password link with their email in another case` (post to `core.password.forgot` with `ANNA.MADE@example.test`, assert `SendForgotLink` dispatched for that contact, then open the set-password page from the link and set a password).
- [ ] **Step 2: Run** `sail pest modules/Register/tests/Feature/ImportRegisterTest.php` — FAIL.
- [ ] **Step 3: Implement `RegisterImporter`.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `"Import: lots, owners, households, occupancies and log-ins (#ISSUE)"`

### Task 6: Where the old categories go (Work hours, pure)

**Files:**
- Create: `modules/WorkHours/Import/CategoryPlacement.php`, `modules/WorkHours/Import/TaskPath.php`
- Test: `modules/WorkHours/tests/Unit/Import/CategoryPlacementTest.php`

**Interfaces:**
- Produces:
  - `final readonly class TaskPath { public function __construct(public string $focusGroup, public ?string $team = null, public ?string $project = null, public ?string $task = null) {} public function key(): string }`
  - `CategoryPlacement::__construct(list<array{id:int,parent_id:?int,title:string}> $categories)`
  - `problems(): list<string>` (a parent id not in the list; a cycle)
  - `nodeFor(int $id): TaskPath` (the category's own place: depth 1 focus group, 2 team, 3 project, 4 and deeper a task under the depth-3 ancestor named by the titles from depth 4 down joined with `" / "`)
  - `taskFor(?int $id): TaskPath` (where its entries go: a depth-1 or depth-2 node gets project `General` and task `General`; a depth-3 node gets task `General`; deeper nodes are already tasks; `null` gives `TaskPath('Old BMS', null, 'Uncategorised', 'General')`)
  - Names are cut to 150 (group), 120 (project), 160 (task) characters; `cutNames(): list<string>` lists each cut for a warning.

- [ ] **Step 1: Write the failing tests**: `maps depth one to four`; `joins deeper titles into one task name`; `entries on a focus group go to General / General`; `entries on a project go to its General task`; `entries without a category go to Old BMS / Uncategorised / General`; `reports a missing parent and a cycle`; `cuts and lists names longer than their column`.
- [ ] **Step 2: Run** `sail pest modules/WorkHours/tests/Unit/Import` — FAIL.
- [ ] **Step 3: Implement both classes.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `"Import: placing the old work categories in the groups tree (#ISSUE)"`

### Task 7: Work hours importer (groups, tasks, exemptions, entries, billed marks)

**Files:**
- Create: `modules/WorkHours/Import/WorkHoursImporter.php`, `modules/WorkHours/Import/TaskPaths.php`, `modules/WorkHours/Import/ClosedPeriods.php`
- Modify: `modules/WorkHours/Obligations/BilledPeriods.php` (add `markWithLiveFigures`), `modules/WorkHours/Http/Controllers/PeriodBillController.php` (call it), `modules/WorkHours/WorkHoursServiceProvider.php` (`oldBmsImporter()`)
- Test: `modules/WorkHours/tests/Feature/ImportWorkHoursTest.php`, `modules/WorkHours/tests/Unit/Import/ClosedPeriodsTest.php`

**Interfaces:**
- Consumes: Tasks 2, 4, 5, 6; `GroupTree::add(string $kind, string $name, ?int $parentId): Group`; `PeriodCalendar::containing()`, `next()`; `WorkHoursRules::forPeriod(Period, PolicySettings)` (`hoursPerPeriod`, `billingOn`).
- Produces:
  - `BilledPeriods::markWithLiveFigures(Contact $by, Period $period): PeriodBill` (the three lines now in `PeriodBillController::store`, moved here; the controller calls it).
  - `TaskPaths::__construct(GroupTree $tree, Contact $by)`; `ensure(TaskPath $path): Group|Project|Task` (creates what is missing, cached by `TaskPath::key()`; reuses a current group of that name under that parent; the committee is the current `kind = committee` group, else one named `Coordination Committee` is added; a task is `listed`, `added_by` and `approved_by` = `$by`, `approved_at` = now).
  - `ClosedPeriods::toMark(list<array{start:string,end:string,closed:bool}> $old, list<Period> $new): list<Period>` (a new period is marked when at least one old period overlaps it and every overlapping one is closed); `misfits(...): list<string>` (old periods that are not exactly one new period).

Write order: every category's `nodeFor` through `TaskPaths::ensure`; exemptions (`share` 1, `decision_ref` `Old BMS`, `from_date` = occupant `d_start`, `to_date` = occupant `d_end`, for each occupant with `does_workhours = 0`); entries in `inBatches` (`worker_contact_id` = user, `credit_contact_id` = attributed user or the worker, `task_id` from `taskFor`, `work_date`, `hours`, `note` = description cut to 255 with `Str::limit($d, 254, '…')`, `entered_by` = creator's contact or `$run->by`, `count_in_period` null); then `markWithLiveFigures` for each period of `toMark`, as `$run->by`.

Check: problems for `CategoryPlacement::problems()`, a `user_id`/`attributed_user_id`/`category_id`/`workperiod_id` not in its file, any `wh_entries` row already there, an entry or period start before the first Work Contributions version (`NoPeriodBefore` from `containing()`), and a period of `toMark` whose rules have `billingOn` false. Warnings: misfit old periods, an old period whose `monthly_person_hours × wh.period_months` differs from its new period's `hoursPerPeriod`, entries filed under a period that does not hold their date (count), cut notes (count), cut names, entries with hours of 0 or less (skipped, count), and the Coordination Committee about to be added.

- [ ] **Step 1: Write the failing unit tests for `ClosedPeriods`**: `marks a new period covered by closed old periods`; `leaves a new period with an open old period unmarked`; `lists an old period that spans two new periods as a misfit`.
- [ ] **Step 2: Write the failing feature tests** (fixture from Task 1, `WorkHoursRulesFixture::save([...], '2016-07-01')`, travel to `2026-12-28`): `builds the tree under the committee with General tasks where entries need them`; `reuses a group of the same name already there`; `imports entries with worker, credit, task, entered-by and cut notes`; `a child gets an Old BMS exemption for their stay`; `marks the two closed half-years billed and leaves July to December 2026 open`; `an entry before the first policy version is a problem`; `billing switched off is a problem when a period would be marked`; `the period bill button still marks a period billed` (existing `PeriodBillTest` covers the controller; run it).
- [ ] **Step 3: Run** `sail pest modules/WorkHours/tests/Unit/Import modules/WorkHours/tests/Feature/ImportWorkHoursTest.php modules/WorkHours/tests/Feature/PeriodBillTest.php` — FAIL.
- [ ] **Step 4: Implement** `markWithLiveFigures` (move, don't copy), `TaskPaths`, `ClosedPeriods`, `WorkHoursImporter`.
- [ ] **Step 5: Run** — PASS.
- [ ] **Step 6: Commit** `"Import: work categories, exemptions, entries and billed marks (#ISSUE)"`

### Task 8: The local preparation seeder

**Files:**
- Create: `modules/WorkHours/Seeders/ImportPreparationSeeder.php`
- Modify: `config/bms.php` (`import_admin_email`, `import_admin_first_name`, `import_admin_last_name` from `IMPORT_ADMIN_EMAIL`, `IMPORT_ADMIN_FIRST_NAME`, `IMPORT_ADMIN_LAST_NAME`), `.env.example` (the three, empty), `modules/Core/Seeders/PolicySeeding.php` (`acceptOnce(string $policyKey, array $values, string $from = self::FROM)`, `seed` likewise)
- Test: `modules/WorkHours/tests/Feature/ImportPreparationSeederTest.php`

**Interfaces:**
- Produces: `sail artisan db:seed --class='Modules\WorkHours\Seeders\ImportPreparationSeeder'` on a fresh database leaves exactly one contact (the admin, `login = system_admin`, password `SEED_PASSWORD`, `password_set_at` and `details_confirmed_at` now), one access group (`residents`, via `StarterGroups::ensure('residents')`), and version 1 of every settings policy accepted and in effect from the earliest `d_start` in `storage/app/private/import/work_periods.csv`, with `wh.carry_over` = `none` and every other value from `PolicySeeding::values()`.

The seeder lives in Work hours, the top module, because it names a Work hours setting (`wh.carry_over`) and Core may not; the design names Core, and the design's line is updated in Task 9. It calls `SeedGuard::refuseProduction()` first and stops with a message naming the first missing value (any of the three config values, the CSV, a `d_start`).

- [ ] **Step 1: Write the failing tests**: `seeds only the admin, residents and the policies from the earliest period`; `sets wh.carry_over to none`; `stops naming IMPORT_ADMIN_EMAIL when it is empty`; `stops when work_periods.csv is missing`; `refuses production`.
- [ ] **Step 2: Run** `sail pest modules/WorkHours/tests/Feature/ImportPreparationSeederTest.php` — FAIL.
- [ ] **Step 3: Implement** the seeder and the `PolicySeeding` parameter.
- [ ] **Step 4: Run** — PASS, and `sail pest modules/Core` still passes (`PolicySeeding` callers).
- [ ] **Step 5: Commit** `"Import: a preparation seeder for local trial runs (#ISSUE)"`

### Task 9: The script, the end-to-end test and the docs

**Files:**
- Create: `scripts/import-old-bms.sh`, `scripts/test-import-old-bms.sh`
- Modify: `.github/workflows/test.yml` (run `bash scripts/test-import-old-bms.sh` next to `test-smoke-test.sh`)
- Test: `modules/WorkHours/tests/Feature/ImportEndToEndTest.php`
- Modify: `docs/operations.md` (a section "Importing the old BMS"; every `/usr/local/bin/ea-php83` becomes `/usr/local/bin/php`, which Carsten confirmed on 20 December 2026), `docs/superpowers/specs/2026-12-03-bms-rebuild-design.md` ("Where does the data come from?": the register and hours are now imported, pointing at the import design), `docs/superpowers/specs/2026-12-20-old-bms-import-design.md` (status line approved 20 December 2026; the seeder's place), `docs/decisions.md` (one dated line), `docs/current-state.md`

**Interfaces:**
- Consumes: everything above.
- Produces: `scripts/import-old-bms.sh local <csv-folder> [--fresh] [--access-group <key>]` and `scripts/import-old-bms.sh production <csv-folder> --as <email> [--access-group <key>]`.

Script behaviour. Common: `set -euo pipefail`; check the folder holds the eight CSVs; ask for the access group when not given; after a clean check ask `Write the import now? [y/N]` and write only on `y`. `local`: copy the CSVs to `storage/app/private/import/` (emptied first); with `--fresh` run `./vendor/bin/sail artisan migrate:fresh --force` then the seeder of Task 8; `--as` is `IMPORT_ADMIN_EMAIL` read from `.env`; run `./vendor/bin/sail artisan bms:import storage/app/private/import --as=… --access-group=… --check`, then the write. `production`: refuse without `BMS_PRODUCTION_SSH`; check `ssh "$host" "$PHP -r 'echo PHP_MAJOR_VERSION.\".\".PHP_MINOR_VERSION;'"` prints `8.3`; `ssh` `mkdir -m 700` a folder `storage/app/private/import-<UTC timestamp>` under the app root; `scp` the CSVs into it; a `trap` on EXIT removes it over SSH whatever happens; run the check and the write with `cd "$ROOT" && "$PHP" current/artisan bms:import <folder> …`. Any other first argument (`staging` included) exits 1 with `Usage: …` and, for `staging`, `Staging holds made-up data only; the import never runs there.`

- [ ] **Step 1: Write the failing end-to-end test** (fixture, `WorkHoursRulesFixture::save([...], '2016-07-01')`, a system admin, `residents` ensured, travel to `2026-12-28`, `Mail::fake()`, `Queue::fake()`): `check, then write, imports everything and sends nothing` (counts of contacts, lots, occupancies, groups, tasks, entries, two billed marks; `Mail::assertNothingOutgoing()`, `Queue::assertNothingPushed()`); Review Focus 5: `the check alone leaves no contact, no wh_periods row and no audit entry`; Review Focus 4: `a second run is refused with the register-not-empty problem and writes nothing`; `My hours of the imported tenant shows their 2017 entries`.
- [ ] **Step 2: Run** `sail pest modules/WorkHours/tests/Feature/ImportEndToEndTest.php` — fix anything it finds in the owning task's code until PASS.
- [ ] **Step 3: Write `scripts/test-import-old-bms.sh`**: asserts exit 1 and the messages for no arguments, `staging`, an unknown target, `production` without `BMS_PRODUCTION_SSH`, and a folder missing `lots.csv`; runs `bash -n` on the script.
- [ ] **Step 4: Write `scripts/import-old-bms.sh`**; run `bash scripts/test-import-old-bms.sh` — PASS.
- [ ] **Step 5: Try it** with the fixture: `scripts/import-old-bms.sh local tests/Support/OldBms --fresh --access-group residents`, answer `y`, log in as the admin and look at a lot, a group's tasks and My hours.
- [ ] **Step 6: Update the docs** listed above.
- [ ] **Step 7: Run everything**: `sail pest`, `sail npm run typecheck`, `sail bin pint --test`, `sail bin phpstan analyse` — all pass.
- [ ] **Step 8: Commit** `"Import: the import script, an end-to-end test and the runbook (#ISSUE)"`
