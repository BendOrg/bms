# Module switch Implementation Plan

Where this stands (16 December 2026): Built. A plan records how the work was done; for what holds now, read the design it implements. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The Treasurer can switch an optional module (work hours first) off and on in BMS; an off module disappears everywhere, its data kept; the top menu gets fold-outs with a new Admin entry.

**Architecture:** A `ModuleRegistry` in Core holds each optional module's declaration and answers `isOn()` from an append-only `module_switches` table (no row means on). Routes stay registered (route cache) and a `module` middleware answers 404; a `Gate::before` refuses an off module's declared abilities; views use `@module(...)`. The layout draws the menu from the registry.

**Tech Stack:** Laravel 13, PHP 8.3, MariaDB, Pest, Blade, Tailwind 4, strict TypeScript.

**Spec:** `docs/superpowers/specs/2026-12-12-module-switch-design.md`

## Global Constraints

- Branch `feature/75-module-switch` from `develop`; every commit message names `#75`.
- Rules from CLAUDE.md: every change audited (`RecordsAudit`); never delete; no `env()` outside `config/`; no DDL in tests; Tailwind only; TypeScript only, in `resources/ts/`, strict; `sail npm run typecheck` and `sail pest` pass before each commit.
- Core and Register are always on and register no switch.
- A module with no `module_switches` row is on. Newest row = highest id. Rows are never edited or withdrawn.
- Note required both ways, at most 200 characters.
- Modules page at `/modules`: see with `view-settings`, switch with `manage-settings`.
- Blocked addresses listed under Admin for `manage-logins`, count shown only while a block is in force.

## Review Focus

1. A work-hours URL reached directly (bookmark, htmx partial, CSV) while off must 404, not error. Task 2 walks the route list.
2. A Register page must render while work hours is off and a `wh.` setting is missing (fresh install that switched work hours off). Task 3 tests with no `wh.` settings at all.
3. Saving a household while work hours is off must keep `does_work_hours`. Task 3.
4. A person with no admin rights must not see an empty Admin fold-out. Task 5.
5. Switching back on must show records made before switching off. Task 2.

---

### Task 1: Registry, switch rows, middleware, gate and directive

**Files:**
- Create: `modules/Core/Modules/ModuleRegistry.php`, `modules/Core/Modules/ModuleDefinition.php`, `modules/Core/Models/ModuleSwitch.php`, `modules/Core/database/migrations/2026_12_25_000001_create_module_switches_table.php`, `modules/Core/Http/Middleware/ModuleOn.php`
- Modify: `modules/Core/CoreServiceProvider.php` (singleton registry, `Gate::before`, Blade `@module`, middleware alias `module`)
- Test: `modules/Core/tests/Feature/ModuleSwitchTest.php`

**Interfaces:**
- Produces: `final class ModuleDefinition(string $key, string $name, string $description, list<string> $owns, list<string> $abilities, list<array{label:string, href:string, ability:?string, pattern:?string}> $menu)`; `ModuleRegistry::define(ModuleDefinition $d): void`, `::all(): array<string, ModuleDefinition>`, `::isOn(string $key): bool` (true for an unknown key, so Core/Register checks are harmless), `::switchTo(string $key, bool $on, string $note): ModuleSwitch` (throws `InvalidArgumentException` for an unknown key or a blank note), `::forget(): void` (clears the per-request cache; called by `switchTo`); `ModuleSwitch` columns `id, module, state ('on'|'off'), note, created_by, timestamps`; middleware alias `module:<key>` → 404 while off; Blade `@module('key') … @endmodule`.

- [ ] **Step 1: Write the failing tests** in `ModuleSwitchTest.php`: `a module with no switch is on`; `the newest switch decides` (off then on → on; two rows in the same second, higher id wins); `a switch writes an audit entry with the note`; `switchTo refuses a blank note and an unknown module`; `the gate refuses an off module's abilities and leaves others alone` (define a test module declaring `test-ability`, `Gate::define('test-ability', fn () => true)`; off → `Gate::allows('test-ability')` false, `Gate::allows('view-settings')` unchanged); `the module middleware answers 404 while off` (register a temporary route `Route::get('/_t', fn () => 'ok')->middleware('module:test')` inside the test).
- [ ] **Step 2:** `./vendor/bin/sail pest modules/Core/tests/Feature/ModuleSwitchTest.php` → fails (classes missing).
- [ ] **Step 3:** Implement. The migration: `module` string(40), `state` string(3), `note` string(200), `created_by` nullable unsigned bigint, timestamps, index on `module`. `ModuleSwitch` uses `RecordsAudit` with `$auditModule = 'core'` and an `auditSummary` of `"{name} switched {state}: {note}"`. `isOn` loads `max(id)` per module once per request.
- [ ] **Step 4:** Run the test file → passes.
- [ ] **Step 5:** Commit: `Module registry and append-only switches (#75)`.

### Task 2: Work hours declares itself and disappears when off

**Files:**
- Modify: `modules/WorkHours/WorkHoursServiceProvider.php` (define the module: key `workhours`, name `Work hours`, description `Recording hours, hours owed, reports and the job board`, `owns` list from the spec, abilities = the 13 names `Gate::define`d in `modules/WorkHours/Access/WorkHoursAbilities.php`, menu = My hours `/work-hours`, Hours periods `/work-hours/periods` (`view-wh-periods`), GM reports `/work-hours/reports` (`view-wh-reports`), Exemptions `/work-hours/exemptions` (`view-exemptions`), Paper sheets `/work-hours/paper` (`manage-paper-sheets`)); `modules/WorkHours/routes/web.php` (outer group gets `module:workhours`); `modules/Register/RegisterServiceProvider.php` and `modules/WorkHours/Settings/WorkHoursSettings.php` (move `wh.roles_owing` with module `workhours`); `modules/Core/Http/Controllers/PolicySettingsController.php` (skip groups whose module is a registered, off module); `modules/Core/resources/views/settings/index.blade.php` (group label from the registry, falling back to the module key)
- Test: `modules/WorkHours/tests/Feature/ModuleOffTest.php`

**Interfaces:** Consumes Task 1.

- [ ] **Step 1: Write the failing tests:** `every work-hours route answers 404 while the module is off` (iterate `Route::getRoutes()` for URIs starting `work-hours`, substitute `1` for parameters, GET or POST as the route allows, logged in as a Treasurer; each status is 404); `the settings page shows no wh. setting while off and shows them again when on`; `the gate refuses view-wh-periods while off`; `records made before switching off show again after switching on` (record an entry, off, on, `/work-hours` shows it); `wh.roles_owing is a work-hours setting`.
- [ ] **Step 2:** Run → fails.
- [ ] **Step 3:** Implement as listed under Files.
- [ ] **Step 4:** Run the file and the whole WorkHours and Core suites → pass.
- [ ] **Step 5:** Commit: `Work hours declares itself and disappears when switched off (#75)`.

### Task 3: Register's pages without work hours

**Files:**
- Modify: `modules/Register/resources/views/lots/show.blade.php`, `modules/Register/resources/views/households/edit.blade.php`, `modules/Register/resources/views/partials/currency-choice.blade.php` (callers wrap it), the move-in form view that shows role help; `modules/Register/Http/Controllers/HouseholdController.php` (read and validate `does_work_hours` only while on), `OccupancyController.php` (read `wh.roles_owing` only while on), `OwnershipController.php` (the currency action aborts 404 while off; skip the `wh.alt_currency_name` read), `LotController.php` (skip `currencyChoices`/`altCurrencyName` while off), `modules/Register/Register/RoleHelp.php` (empty while off), the currency-choice withdraw route (404 while off)
- Test: `modules/Register/tests/Feature/WithoutWorkHoursTest.php`

**Interfaces:** Consumes `ModuleRegistry::isOn('workhours')` and `@module('workhours')`.

- [ ] **Step 1: Write the failing tests**, each with work hours switched off and **no `wh.` policy settings in the database**: `the lot page renders without currency, work-hours badge or tick`; `the household form has no does-work-hours tick and saving keeps the stored value` (household with `does_work_hours = true`, save other fields, still true); `the move-in form renders without role help`; `recording a currency choice answers 404`; `withdrawing a currency choice answers 404`. Plus one with work hours on: `the lot page still shows the currency line` (existing tests cover the rest).
- [ ] **Step 2:** Run → fails.
- [ ] **Step 3:** Implement as listed.
- [ ] **Step 4:** Run the file and the Register suite → pass.
- [ ] **Step 5:** Commit: `Register's pages leave out work hours while it is off (#75)`.

### Task 4: The Modules page

**Files:**
- Create: `modules/Core/Http/Controllers/ModulesController.php` (`index`, `switch(Request, string $key)`), `modules/Core/resources/views/modules/index.blade.php`
- Modify: `modules/Core/routes/web.php` (`GET /modules`, `POST /modules/{key}/switch` with field `state` = `on|off` and `note`)
- Test: `modules/Core/tests/Feature/ModulesPageTest.php`

**Interfaces:** Consumes `ModuleRegistry::all()`, `isOn()`, `switchTo()`, `ModuleSwitch`.

- [ ] **Step 1: Write the failing tests:** `the Treasurer sees Core and Register as always on and work hours with a switch`; `the Bookkeeper and Auditor see the page without a switch`; `a neighbour gets 403`; `the Treasurer switches work hours off with a note and the history shows it`; `a blank note or one over 200 characters is refused`; `the Secretary cannot switch` (403); `an unknown module key is 404`; `switching off shows the module's owns list in the confirmation` (the page lists each `owns` item inside the switch-off fold).
- [ ] **Step 2:** Run → fails.
- [ ] **Step 3:** Implement. The confirmation is a `<details>` fold under the module's row holding the `owns` list, the note field and a danger button "Switch work hours off"; switching on is a plain form with the note. History lists every switch, newest first, with who, when and the note.
- [ ] **Step 4:** Run → pass.
- [ ] **Step 5:** Commit: `Modules page for the Treasurer to switch modules (#75)`.

### Task 5: Fold-out menu with Admin and one entry per module

**Files:**
- Create: `resources/views/components/nav-menu.blade.php` (a `<details>` fold-out taking a label and a list of `['label','href','pattern']`, drawn only when the list is non-empty), `resources/ts/menu.ts` (close other open fold-outs when one opens; close on outside click and on Escape), import it in `resources/ts/app.ts`
- Modify: `resources/views/layouts/app.blade.php` (Work hours fold-out from the registry when on, items filtered with `@can`; Admin fold-out with Policy settings `view-settings`, Audit trail `view-audit`, Modules `view-settings`, Blocked addresses `manage-logins` with `(n)` only when n > 0; remove the old flat entries)
- Test: `tests/Feature/MenuTest.php`

**Interfaces:** Consumes `ModuleRegistry::all()`, `isOn()`; each `ModuleDefinition::$menu` item.

- [ ] **Step 1: Write the failing tests:** `a treasurer sees Admin with settings, audit trail, modules and blocked addresses`; `a neighbour sees no Admin fold-out at all`; `the Secretary sees Admin with only Blocked addresses` (and the count only when a block exists); `the Work hours fold-out lists only the pages the person may open`; `the Work hours fold-out is gone while the module is off`.
- [ ] **Step 2:** Run → fails.
- [ ] **Step 3:** Implement. `menu.ts` listens for `toggle` on `nav details` and for `click`/`keydown` on `document`; strict types, no `any`.
- [ ] **Step 4:** `sail npm run build`, `sail npm run typecheck`, run the test file and the full suite → pass.
- [ ] **Step 5:** Commit: `Fold-out menu with Admin and one entry per module (#75)`.

### Task 6: Docs, full check, PR

- [ ] **Step 1:** Add a short "Switching modules" section to `docs/hosting.md`: the Modules page, that a new installation starts with every module on, and that switching keeps data.
- [ ] **Step 2:** `sail pest`, `sail npm run typecheck`, `sail bin pint --test modules app tests` → all pass.
- [ ] **Step 3:** Whole-branch review by a fresh reviewer; fix its findings.
- [ ] **Step 4:** Push and open the PR into `develop` closing #75, using `.github/pull_request_template.md`.
