# Home page dashboard Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the "Welcome to Bend BMS" card with a dashboard: quick actions, a You card (hours left, personal to-dos) and a For your groups and roles card (jobs waiting, with counts).

**Architecture:** Core's home view names four page slots; each module adds its parts through `PageSlots` from its service provider, and a contribution's data closure returns `null` when it has nothing to show. A Core view composer renders each slot first and hides a card whose slots drew nothing.

**Tech Stack:** Laravel 13, Blade components, htmx-free (plain links), Tailwind 4, Pest (MariaDB `testing`), Pest Browser suite with axe.

**Spec:** `docs/superpowers/specs/2026-12-19-home-dashboard-design.md` (#396)

## Global Constraints

- Rule 17: Core never calls Groups, Register or Work hours. Modules contribute through `PageSlots`; Core knows only slot names.
- Abilities only decide who sees what; never an access group or a role (rule 8). Each line uses the same Gate as the page it links to.
- The roles card shows counts, never names.
- Slot names: `home.actions`, `home.you.summary`, `home.you.todo`, `home.roles`. The slot context is `['viewer' => Contact]`.
- Views link with `route('<name>', $parameters, false)`. Targets: `wh.record`, `wh.my-hours`, `wh.board.index`, `wh.tasks.index`, `wh.paper.index`, `register.me`, `register.final-accounts.index`, `groups.show`, `core.policies.index`, `core.removals.index`.
- Empty states, exact copy: the You card's to-do list says "Nothing to do right now."; someone who owes no hours sees "No hours owed this period"; a waiting join request of your own reads "Your request to join {group label} is waiting."
- Shared components in `resources/views/components/` each get a `/styleguide` entry (`StyleguideTest`). No palette classes in module views (`LayoutTest`); colours come from `App\View\Tone`.
- A missing work-hours setting or an unminted period hides the hours block only; the Work hours pages still stop (rule 1).
- Every commit names its issue (`#396`). Run `sail pest`, `sail npm run typecheck`, `sail bin pint --dirty` and `sail bin phpstan analyse` before each commit.

## Review Focus

1. A holder of `manage-any-group-members` who belongs to no group sees every group's join requests, one line per group (Task 2).
2. A convenor of a focus group sees the join requests of the teams under it, as `manage-members-of` allows (Task 2).
3. A task waiting under a withdrawn group shows only to whoever the Task lists page shows it to (Task 4, through the shared `TasksToApprove`).
4. With Work hours switched off, or with no period minted, or with a work-hours setting missing, `/` still loads for everyone (Tasks 4 and 5).
5. A leaving user sees their hours block and the My details tile, and no work-hours tiles or lines (Tasks 3 and 4).

---

### Task 1: Core's home page, slots that can be empty, and Core's own lines

**Files:**
- Modify: `modules/Core/Pages/PageSlots.php`
- Create: `modules/Core/Pages/HomeComposer.php`, `modules/Core/Pages/HomeLines.php`
- Create: `resources/views/components/todo-line.blade.php`, `resources/views/components/waiting-line.blade.php`
- Create: `modules/Core/resources/views/home/policies.blade.php`, `modules/Core/resources/views/home/removals.blade.php`
- Modify: `resources/views/home.blade.php`, `modules/Core/CoreServiceProvider.php`, the styleguide view
- Test: `modules/Core/tests/Feature/HomePageTest.php`, `modules/Core/tests/Unit/PageSlotsTest.php` (extend if it exists)

**Interfaces:**
- Produces: `PageSlots::add(string $slot, string $module, string $view, ?Closure $data = null, int $order = 100): void` (lower `order` first; equal orders keep the order added). `PageSlots::renderIfAny(string $slot, array $context = []): ?HtmlString` (`null` when every contribution returned `null` or its module is off).
- Produces: `<x-todo-line :href="...">sentence</x-todo-line>` and `<x-waiting-line :href="..." :count="int">label</x-waiting-line>`, used by every module's home views.
- Produces: the home view, composed by `HomeComposer`, gets `greeting` (string), `today` (CarbonImmutable), `actions`, `summary`, `todo`, `roles` (each `?HtmlString`). The You card shows when `summary` or `todo` is not null; its to-do list falls back to "Nothing to do right now."; the roles card shows only when `roles` is not null.

- [ ] **Step 1: Write the failing tests**

`PageSlotsTest`: `it('orders contributions by their order, then as added')` and `it('returns null from renderIfAny when every contribution has nothing to show')`, `it('returns null from renderIfAny for a module that is switched off')`.

`HomePageTest`:
- `it('greets the viewer by first name and shows the You card with nothing to do')`: a resident with no roles; assert "Nothing to do right now." and no "For your groups and roles".
- `it('lists policy drafts waiting for a second person, not one\'s own')`: a draft created by A; B with `review-policies` sees a waiting line with count 1 linking to `/policies`; A does not.
- `it('lists removal requests asked, and prepared by someone else')`: one asked, one prepared by B; C with `remove-personal-data` sees count 2; B sees count 1.
- `it('shows no roles card to a resident without abilities')`.

- [ ] **Step 2: Run them to see them fail**

Run: `sail pest modules/Core/tests/Feature/HomePageTest.php modules/Core/tests/Unit/PageSlotsTest.php`
Expected: FAIL (`renderIfAny` undefined; home shows the old card).

- [ ] **Step 3: Implement**

`PageSlots`: the `order` argument and `renderIfAny`. `HomeComposer` (registered for the `home` view in `CoreServiceProvider`) passes the viewer as context and renders the four slots with `renderIfAny`; greeting "Good morning/afternoon/evening, {first name}" by Bend's local hour (builder's wording within that). `home.blade.php`: greeting and date, the actions row (`grid` that wraps), the two cards side by side from `md`, stacked below. `HomeLines` registers Core's two `home.roles` contributions: policy drafts (`PolicyVersion::DRAFT`, `created_by` not the viewer, Gate `review-policies`), removal requests (`RemovalRequest::ASKED`, plus `PREPARED` with `prepared_by` not the viewer, Gate `remove-personal-data`). Each returns `null` when the count is 0. Styleguide entries for both components.

- [ ] **Step 4: Run the tests and the suite**

Run: `sail pest --parallel`
Expected: PASS, including `StyleguideTest`, `LayoutTest`, `ModulesTest`.

- [ ] **Step 5: Commit**

`git commit -m "Home page: a dashboard of page slots, with Core's waiting policy drafts and removal requests (#396)"`

### Task 2: Groups' to-dos and join requests

**Files:**
- Create: `modules/Groups/Pages/HomeLines.php`, `modules/Groups/resources/views/home/my-request.blade.php`, `modules/Groups/resources/views/home/join-requests.blade.php`
- Modify: `modules/Groups/GroupsServiceProvider.php`
- Test: `modules/Groups/tests/Feature/HomeLinesTest.php`

**Interfaces:**
- Consumes: `PageSlots::add`, `<x-todo-line>`, `<x-waiting-line>` (Task 1).

- [ ] **Step 1: Write the failing tests**

- `it('tells a person their own join request is waiting')`: "Your request to join Technical is waiting." linking to the group; gone once accepted.
- `it('lists join requests per group to the group\'s convenor')`: two requests in Land; Land's convenor sees one line "Land · join requests" with count 2 linking to `groups.show`.
- `it('lists a team\'s join requests to the convenor of its focus group')` (Review Focus 2).
- `it('lists every group\'s join requests to a holder of manage-any-group-members')` (Review Focus 1): one line per group with requests.
- `it('shows nothing to a member who may not answer requests')`.

- [ ] **Step 2: Run them to see them fail**

Run: `sail pest modules/Groups/tests/Feature/HomeLinesTest.php`
Expected: FAIL.

- [ ] **Step 3: Implement**

`home.you.todo`: the viewer's memberships in state `MembershipState::Requested`, not withdrawn. `home.roles`: requests grouped by group, kept where `Gate::forUser($viewer)->allows('manage-members-of', $group)`; one line per group, in tree order (`Groups::currentInTreeOrder()`). `null` when none.

- [ ] **Step 4: Run the tests and the suite**

Run: `sail pest --parallel`
Expected: PASS.

- [ ] **Step 5: Commit**

`git commit -m "Home page: your own waiting join request, and the join requests you may answer, per group (#396)"`

### Task 3: Register's My details tile and final accounts

**Files:**
- Create: `modules/Register/Pages/HomeLines.php`, `modules/Register/resources/views/home/my-details.blade.php`, `modules/Register/resources/views/home/final-accounts.blade.php`
- Modify: `modules/Register/RegisterServiceProvider.php`
- Test: `modules/Register/tests/Feature/HomeLinesTest.php`

**Interfaces:**
- Consumes: `PageSlots::add` with `order`, `<x-action-tile>`, `<x-waiting-line>` (Task 1).

- [ ] **Step 1: Write the failing tests**

- `it('shows the My details tile to everyone, a leaving user included')` (Review Focus 5).
- `it('lists final accounts not yet done to a holder of mark-final-accounts')`: two open, one done; count 2 linking to `register.final-accounts.index`; nothing without the ability.

- [ ] **Step 2: Run them to see them fail**

Run: `sail pest modules/Register/tests/Feature/HomeLinesTest.php`
Expected: FAIL.

- [ ] **Step 3: Implement**

`home.actions` at `order` 90: the My details tile (tone `leaf`, icon of the builder's choice from `<x-icon>`). `home.roles`: `FinalAccount::current()->whereNull('done_on')->count()`, Gate `mark-final-accounts`.

- [ ] **Step 4: Run the tests and the suite**

Run: `sail pest --parallel`
Expected: PASS.

- [ ] **Step 5: Commit**

`git commit -m "Home page: the My details tile and final accounts waiting to be marked done (#396)"`

### Task 4: Work hours' tiles, hours block and waiting jobs

**Files:**
- Create: `modules/WorkHours/Obligations/MyHoursFigures.php`, `modules/WorkHours/Tasks/TasksToApprove.php`, `modules/WorkHours/Pages/HomeLines.php`
- Create: `modules/WorkHours/resources/views/home/actions.blade.php`, `home/hours.blade.php`, `home/waiting.blade.php`
- Modify: `modules/WorkHours/Http/Controllers/MyHoursController.php`, `modules/WorkHours/Http/Controllers/TaskListController.php`, `modules/WorkHours/WorkHoursServiceProvider.php`
- Test: `modules/WorkHours/tests/Feature/HomeLinesTest.php`

**Interfaces:**
- Consumes: Task 1's `PageSlots::add`, `<x-action-tile>`, `<x-waiting-line>`.
- Produces: `MyHoursFigures::for(Contact $person, Period $period): array{owed: float, done: float, left: float, households: list<...>}`, the same figures My hours shows, used by both `MyHoursController` and the hours block. `TasksToApprove::for(Contact $viewer): Collection<int, Task>`, the Task lists page's "Not yet approved" list, used by both `TaskListController` and the waiting line.

- [ ] **Step 1: Write the failing tests**

- `it('shows hours left of owed and the due date, matching My hours')`: assert the home page shows the same left/owed figures as `/work-hours` for one person, and for a household with `wh.household_offset` on.
- `it('shows "No hours owed this period" to someone exempt')`.
- `it('hides the hours block and still loads when no period is minted or a setting is missing')` (Review Focus 4): delete the setting row the way existing stop-page tests do; `/` returns 200 without the block.
- `it('puts Record time first, with the job board count')`: Record time's tile appears before My details; the Job board tile shows "1 job open" with an open job.
- `it('gives a leaving user the hours block and no work-hours tiles')` (Review Focus 5).
- `it('lists tasks to approve per group, as the Task lists page does')`, including one under a withdrawn group (Review Focus 3).
- `it('lists paper sheets to enter and claimed board jobs to check, to those who may')`.
- `it('shows nothing from work hours when the module is switched off')`.

- [ ] **Step 2: Run them to see them fail**

Run: `sail pest modules/WorkHours/tests/Feature/HomeLinesTest.php`
Expected: FAIL.

- [ ] **Step 3: Implement**

Move My hours' figure calculation (owed, done, left, households, from `PeriodFactsReader`) into `MyHoursFigures` and the "Not yet approved" query into `TasksToApprove`; both controllers call them, with no change to their pages (their existing tests must pass untouched). `home.actions` at `order` 10: Record time (`record-own-hours` or `record-for-others`), Job board (`use-board`, the note My hours builds), Task lists, Paper sheets (`manage-paper-sheets`); none for a leaving user. `home.you.summary`: the hours block for the current period (left of owed, "due" the period's last day, the household line, a link to `wh.my-hours`), catching `NoPeriodBefore`, `MissingPolicySetting` and `UnexpectedValueException` to return `null`, as `WorkHours/Register/LotHours.php` does. `home.roles`: tasks to approve grouped by group, one line per group linking to `wh.tasks.index`; paper sheets with status `to_enter`, not withdrawn (`manage-paper-sheets`), linking to `wh.paper.index`; board jobs in `JobState::Claimed` the viewer may `check-board-job`, linking to `wh.board.index`.

- [ ] **Step 4: Run the tests and the suite**

Run: `sail pest --parallel`
Expected: PASS, with My hours' and Task lists' existing tests unchanged.

- [ ] **Step 5: Commit**

`git commit -m "Home page: work hours' tiles, hours left, and tasks, sheets and board jobs waiting (#396)"`

### Task 5: The whole page: query ceiling, browser check, docs

**Files:**
- Modify: `modules/Core/tests/Feature/HomePageTest.php`, the Browser suite's page list (`tests/Browser/`)
- Modify: `docs/current-state.md` (home page line), `README.md` if it describes the home page

**Interfaces:**
- Consumes: everything above.

- [ ] **Step 1: Write the failing tests**

- `it('stays under the query ceiling for a viewer who sees every line')`: seed the demo groups, a Finance viewer with every ability, something waiting on each line; count queries with `DB::listen` on `GET /`; assert under the ceiling. Set the ceiling at the measured count plus 15, and write the measured count in a comment.
- `it('loads for every starter log-in with every module on and with work hours off')`.
- Add `/` to the Browser suite's axe check.

- [ ] **Step 2: Run them**

Run: `sail pest modules/Core/tests/Feature/HomePageTest.php` and `sail pest --testsuite=Browser` (needs `sail npm run build`; if the local Playwright is out of date, say so and leave the Browser run to CI).
Expected: PASS.

- [ ] **Step 3: Update the docs**, then run `sail pest --parallel`, `sail npm run typecheck`, `sail bin phpstan analyse`.

- [ ] **Step 4: Commit**

`git commit -m "Home page: a query ceiling, the axe check and the docs (#396)"`
