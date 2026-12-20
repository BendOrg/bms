# Moving an entry, Tasks this period, and the period menu: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A work-hours admin can move an entry to another task in an unbilled period, find every task of a period on a page of its own, and use a button menu and one period picker on the period pages.

**Architecture:** One shared period picker component posts to a redirect route that opens the chosen period's page. A report class lists a period's tasks grouped like the GM summary. A Work hours service moves an entry by one audited model save, after refusing a billed period, a withdrawn entry, and a target task that is not approved and open.

**Tech Stack:** Laravel 13, Blade, htmx 2, Tailwind 4, Pest, MariaDB.

**Spec:** `docs/superpowers/specs/2026-12-20-move-entry-design.md`

## Global Constraints

- Every commit message names #417. Run each touched test file before committing; the full suite once at the end with `--processes=4`; pint, phpstan and typecheck one at a time, never chained in the background.
- Abilities only, never group names in code. New ability `move-wh-entries`, label "Move entries to another task", description "Move anyone's entry to another approved task, in a period that is not billed.", changes something (true), `requires: ['view-wh-periods']`, starter groups `[StarterGroups::FINANCE, StarterGroups::ADMIN]`.
- Save the entry through its model (`$entry->save()`), never `query()->update()` (rule 9). Only `task_id` changes.
- No `@php` added to any view: the architecture test caps them at 58 (#220). Work values out in controllers or report classes.
- Repeated forms behind buttons: the Move form is an `<x-dialog id="move-entry-{id}" title=... trigger="Move" button>` sending a hidden `dialog` field; in a row of buttons Withdraw comes last.
- Persistent names: routes `wh.periods.go` (`GET /work-hours/periods/go`), `wh.periods.tasks` (`GET /work-hours/periods/{start}/tasks`), `wh.entries.move` (`POST /work-hours/entries/{entry}/move`). Register `wh.periods.go` before `/work-hours/periods/{start}`.
- No mail is sent by a move.
- Never run `migrate:fresh` or `db:seed` on the local database: it holds the owner's import trial. No migration is needed.

## Review Focus

1. A move in a billed period (by the entry's `count_in_period`, else its work date): refused with the billed message, entry unchanged. Test in Task 4.
2. A target task that is unapproved, declined, closed, withdrawn, a board task, or in a completed or withdrawn project: refused. Test in Task 4.
3. Moving to the task the entry is already on: refused as "already on that task", no audit entry. Test in Task 4.
4. Someone holding only `view-wh-periods` sees the page but no Move button, and a POST from them is 403. Test in Task 4.
5. The picker with a `to` that is not one of the three pages, or a `period` that is no period: 404, never a redirect to an outside address. Test in Task 1.

---

### Task 1: One period picker for the period pages

**Files:**
- Create: `modules/WorkHours/resources/views/components/period-picker.blade.php`
- Modify: `modules/WorkHours/Http/Controllers/PeriodController.php` (new `go`), `modules/WorkHours/routes/web.php`, `modules/WorkHours/Http/Controllers/ReportController.php` (`current` loses its `?period` branch; `summary` passes `periods` as now), `modules/WorkHours/resources/views/reports/summary.blade.php` (uses the component)
- Test: `modules/WorkHours/tests/Feature/PeriodPickerTest.php`, `modules/WorkHours/tests/Feature/ReportsTest.php` (the switcher test moves to the new route)

**Interfaces:**
- Produces: `<x-workhours::period-picker :periods="$periods" :period="$period" to="summary|overview|tasks" />`, rendering the GET form now in `summary.blade.php` (pill-select `name="period"`, hidden `to`, htmx `hx-get` on change, `hx-target="#main" hx-select="#main" hx-swap="outerHTML" hx-push-url="true"`, noscript Show button), aimed at `route('wh.periods.go', [], false)`.
- Produces: `PeriodController::go(Request $request, PeriodCalendar $calendar): RedirectResponse`, auth only; maps `to` through `['overview' => 'wh.periods.show', 'summary' => 'wh.periods.summary', 'tasks' => 'wh.periods.tasks']` (anything else 404), `fromKey($period)` (404 on a bad key), redirects. The target page checks its own ability.
- Consumes: `PeriodCalendar::choices($current, $period)` for `$periods`.

- [ ] **Step 1: Write the failing tests** in `PeriodPickerTest.php`: `opens the chosen period's page` (`/work-hours/periods/go?period=2026-07-01&to=summary` redirects to `/work-hours/periods/2026-07-01/summary`; `to=overview` to `/work-hours/periods/2026-07-01`); `refuses a page or period it does not know` (`to=shortfall` 404, `to=https://evil.example` 404, `period=2026-07-02` 404, missing `period` 404); `is the summary's picker` (summary HTML contains `action="/work-hours/periods/go"`, `name="to" value="summary"`, `<option value="2027-01-01" selected>`). In `ReportsTest.php`, replace the `/work-hours/reports?period=` assertions of the switcher test with the `go` route, and keep `/work-hours/reports` redirecting to today's summary.
- [ ] **Step 2: Run** `sail pest modules/WorkHours/tests/Feature/PeriodPickerTest.php modules/WorkHours/tests/Feature/ReportsTest.php`; expect failures on the missing route.
- [ ] **Step 3: Implement** the component, route, `go`, and switch the summary to the component; remove the `?period` branch from `ReportController::current`.
- [ ] **Step 4: Run** the same tests; expect PASS.
- [ ] **Step 5: Commit** `Work hours: one period picker for the period pages (#417)`.

### Task 2: Tasks this period

**Files:**
- Create: `modules/WorkHours/Reports/PeriodTasks.php`, `modules/WorkHours/resources/views/periods/tasks.blade.php`
- Modify: `modules/WorkHours/Http/Controllers/PeriodController.php` (new `tasks`), `modules/WorkHours/routes/web.php`, `modules/WorkHours/resources/views/periods/task.blade.php` (back link to the new page; picker with `to="tasks"` is not used here, the back link carries the period)
- Test: `modules/WorkHours/tests/Feature/PeriodTasksTest.php`

**Interfaces:**
- Produces: `PeriodTasks::for(Period $p): list<array{head: string, total: Hours, tasks: list<array{task: Task, path: string, hours: Hours, entries: int}>}>`. Reads `PeriodEntries::countsIn(Entry::query(), $p)` with current entries only (withdrawn ones left out), groups by task, then by the task's top group (the committee or a focus group: a team's parent, otherwise the group itself), heads most hours first then tree order (`Groups::inTreeOrder`), tasks inside a head most hours first then name. `path` is `"{team or group label} › {project} › {task}"` written with the group's `label()`.
- Produces: `PeriodController::tasks(string $start, PeriodCalendar $calendar): View`, `Gate::authorize('view-wh-periods')`, passes `period`, `periods` (choices), `heads` (above).
- Consumes: `<x-workhours::period-picker to="tasks" />` from Task 1.

- [ ] **Step 1: Write the failing tests**: `lists every task with hours this period under its focus group, most hours first` (two focus groups, a team task 6 h with 2 entries, a group task 2 h, an unapproved task 1 h: heads in order, each row's path, hours, entry count, a link to `/work-hours/periods/2027-01-01/tasks/{id}`); `leaves out withdrawn entries and entries of another period`; `shows only to those who see the period pages` (residents 403, auditor 200); `has the period picker` (`name="to" value="tasks"`); `the entries page links back to it` (task page contains `href="/work-hours/periods/2027-01-01/tasks"`). Hours show with `@hours` (staff page, exact).
- [ ] **Step 2: Run** `sail pest modules/WorkHours/tests/Feature/PeriodTasksTest.php`; expect FAIL.
- [ ] **Step 3: Implement** `PeriodTasks`, the route, `tasks`, the view (`x-page-heading` and picker in one flex row like the summary; one `<x-table>` per head under an `<x-heading>` naming the head and its total; columns Task, Hours, Entries), and the back link on `task.blade.php` (it keeps its link to unapproved hours too).
- [ ] **Step 4: Run** the test file and `ReportsTest.php`; expect PASS.
- [ ] **Step 5: Commit** `Work hours: a page of every task a period's hours were done on (#417)`.

### Task 3: The period overview's button menu

**Files:**
- Modify: `modules/WorkHours/resources/views/periods/overview.blade.php`, `modules/WorkHours/Http/Controllers/PeriodController.php` (`overview` passes `periods`; drops `previous` and `next`)
- Test: `modules/WorkHours/tests/Feature/PeriodOverviewMenuTest.php`; fix existing assertions that look for the old previous/next links (search the WorkHours tests for `wh.periods.show` links and `x-back-link` text on the overview)

**Interfaces:**
- Consumes: the picker (`to="overview"`), `wh.periods.tasks`.
- The heading row: `x-page-heading` with the picker on the right, as in the summary. The button row (`print:hidden`, `flex flex-wrap gap-2`): Shortfall list (when billing is on), Tasks this period, Unapproved tasks with `<x-badge :kind="$unapprovedTotal > 0 ? 'warn' : 'muted'">@hours($unapprovedTotal)</x-badge>` (only with `view-wh-reports`), Possible doubles with `<x-badge :kind="$doublesWaiting > 0 ? 'warn' : 'muted'">{{ $doublesWaiting }}</x-badge>`, GM summary (only with `view-wh-reports`), each `<x-button variant="secondary" size="sm" href=...>`, then `<x-print-button />` pushed right (`ml-auto`).

- [ ] **Step 1: Write the failing tests**: `shows the period's pages as buttons with their counts` (overview HTML has the five `href`s each inside an element with class `inline-flex` and `border-link`, the doubles badge with `bg-bend-butter` when one double waits and `bg-surface-muted` at none); `hides the report buttons from those without view-wh-reports`; `chooses the period with the picker and has no previous or next links` (`name="to" value="overview"`, no `href="/work-hours/periods/2026-07-01"` link text "Jul 2026").
- [ ] **Step 2: Run**; expect FAIL.
- [ ] **Step 3: Implement** the menu and the controller change.
- [ ] **Step 4: Run** the new file and every WorkHours test file that renders the overview; expect PASS.
- [ ] **Step 5: Commit** `Work hours: the period overview's pages as buttons, and the period picker (#417)`.

### Task 4: Move an entry to another task

**Files:**
- Create: `modules/WorkHours/Entries/MoveEntry.php`, `modules/WorkHours/Http/Controllers/EntryMoveController.php`
- Modify: `modules/WorkHours/Access/WorkHoursAbilities.php`, `modules/WorkHours/WorkHoursServiceProvider.php` (starter grant), `modules/WorkHours/routes/web.php`, `modules/WorkHours/Http/Controllers/PeriodController.php` (`task` passes `mayMove` and `targets`), `modules/WorkHours/resources/views/periods/task.blade.php`
- Test: `modules/WorkHours/tests/Feature/MoveEntryTest.php`

**Interfaces:**
- Produces: `MoveEntry::__construct(BilledPeriods $billed)`; `move(Entry $entry, Task $to, Contact $by): Entry`. In one short transaction (`DB::transaction($work, 3)`): re-read the entry `lockForUpdate`; refuse (`ValidationException` on field `task_id`) when withdrawn ("This entry was withdrawn."), already on `$to` ("The entry is already on that task."), `$to` not approved or not open (`Task::query()->open()->whereNotNull('approved_at')`, message "Pick an approved task that is still open."), or `$this->billed->billedForEntry($entry)` is not null (`$this->billed->refuse($bill, 'task_id', 'Moving this entry')`); then set `task_id` and `save()`.
- Produces: `EntryMoveController::__invoke(Request $request, Entry $entry, MoveEntry $move): RedirectResponse`, `Gate::authorize('move-wh-entries')`, validates `task_id` (required integer, exists in `wh_tasks`), moves, redirects back to `wh.periods.task` of the period and task the entry was on, with status "The entry is moved to {path}."; a refusal returns back with errors and `dialog`.
- Produces in `PeriodController::task`: `mayMove` (`Gate::allows('move-wh-entries')`), `targets` (the Record time list: `ProjectLists::open(Groups::currentInTreeOrder())` filtered to approved tasks, as group label › project › task options grouped by group, built in the controller).

- [ ] **Step 1: Write the failing tests**: `moves an entry to another approved task and keeps everything else` (worker, credit, date, hours unchanged; one audit entry naming `task_id`); `refuses a billed period`, `a withdrawn entry`, `the same task`, `an unapproved, declined, closed or withdrawn task or one in a completed project` (dataset); `lets only those who may move entries see the button and post` (view-wh-periods only: no `Move` button, POST 403; Finance: button and 302); `sends no mail` (`Mail::fake()`, nothing sent); `shows the Move pop-up per current entry, Withdraw-free, none on a withdrawn entry`; `opens the pop-up again on a refusal` (session `dialog` = `move-entry-{id}`).
- [ ] **Step 2: Run** `sail pest modules/WorkHours/tests/Feature/MoveEntryTest.php`; expect FAIL.
- [ ] **Step 3: Implement** the ability and its grant, `MoveEntry`, the controller, the route, and the pop-up in a new last column of `task.blade.php` (a `<select name="task_id">` with `<optgroup>`s from `targets`, a Move submit and Cancel).
- [ ] **Step 4: Run** the file, `tests/Unit/Architecture`, and the access tests that list abilities and starter grants (search for `withdraw-any-entry` in tests and add the new key where a list must be complete); expect PASS.
- [ ] **Step 5: Commit** `Work hours: move an entry to another task in an unbilled period (#417)`.

### Task 5: Record the ruling and check the whole

**Files:**
- Modify: `docs/decisions.md` (a row at the top: 20 December 2026, owner: an entry's task may change by an audited save, in an unbilled period, to an approved open task; an exception to rule 10), `docs/superpowers/specs/2026-12-20-move-entry-design.md` (status line: built)

- [ ] **Step 1:** Add the row and the status line.
- [ ] **Step 2:** `sail npm run build`, then `sail pest --parallel --processes=4` once; then `sail bin pint --test`, `sail bin phpstan analyse`, `sail npm run typecheck`, one at a time.
- [ ] **Step 3: Commit** `Work hours: record the ruling on moving entries (#417)`.
