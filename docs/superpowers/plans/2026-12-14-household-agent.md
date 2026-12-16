# Managing Agent on the Household Implementation Plan

Where this stands (16 December 2026): Built. A plan records how the work was done; for what holds now, read the design it implements. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Move a tenant's managing agent from each stay to the household, as a dated record, and show it on the lot page, the move-in forms and the NA Roll.

**Architecture:** A new audited, withdraw-only model `HouseholdAgent` (household, agent text or null, `applies_from`). `Household::agentOn($ymd)` picks the latest unwithdrawn record applying on or before a day. `Moves` gains `recordHouseholdAgent()`, used by the lot page (officers and owners) and by both move-in paths; the stay's `managing_agent` column, its routes and forms are removed.

**Tech Stack:** Laravel 13, PHP 8.3, MariaDB 11.4, Pest, Blade + htmx, Tailwind 4.

**Spec:** `docs/superpowers/specs/2026-12-14-household-agent-design.md`

## Global Constraints

- Every commit message names `#103`. Commits, code and docs carry no tool attribution.
- Run tests through `docker exec bms-laravel.test-1 php vendor/bin/pest …`; run `sail npm run typecheck` and Pint on changed files (`./vendor/bin/sail bin pint <files>`, never the whole repo: `For Carsten/` is reference only and is never edited).
- Rule 3/10: records are withdrawn with a reason, never edited or deleted; `HouseholdAgent` uses `RecordsAudit` and the `NeverDeleted` concern, like `Occupancy`.
- Rule 9: save through model instances only.
- Rule 13: no DDL in tests.
- Dates are Bend local dates (`Australia/Sydney`).
- Agent text: free text, max 500 characters; blank means "no managing agent from this date" and is stored as null.
- From-date window: any past date, at most a year ahead (same `latest` as a move-in).
- Same household, same from-date, both unwithdrawn: refused with exactly "This household already has a managing agent from that date. Withdraw it first."
- Lot page wording: "Managing agent: {agent} (since {j M Y})", or "No managing agent" when none is in force today.
- Move-in field label: "Managing agent for this household (optional)", shown only when the household has no agent in force on the moving-in date. Posted while one is in force: refused with "This household already has a managing agent. Change it on the lot page."
- Who sees agent text: unchanged (`$seesAgents` on the lot page: owners who may manage, and `view-register`). Who records: `edit-register`, or `manage-tenancies-on` for the lot (owner). An owner's change records an `OwnerChange` of kind `managing_agent` with the new `household_id`.

## Review Focus

1. A tenant who moved in before the household's first agent record: the roll shows the agent in force today, not "none", because the roll reads the household, not the move-in date.
2. A withdrawn latest record: `agentOn` falls back to the record before it.
3. A record with a future from-date: today's view and the roll still show the current agent; the lot page shows nothing about the future one except through the audit trail (accepted).
4. An owner whose ownership has ended posts to the household route: refused like the other owner routes.
5. A stale move-in form posting `household_agent` after another agent was recorded for that date: refused with the move-in message, nothing saved.

Each line has a test in the task that owns the code.

---

### Task 1: The household's managing agent

**Files:**
- Create: `modules/Register/database/migrations/2027_01_01_000001_create_household_agents.php`
- Create: `modules/Register/Models/HouseholdAgent.php`
- Modify: `modules/Register/Models/Household.php` (relation and `agentOn`)
- Modify: `modules/Register/Register/Moves.php` (`recordHouseholdAgent`)
- Modify: `modules/Register/Http/Controllers/OccupancyController.php` → move the officers' route to a new `HouseholdAgentController` (create `modules/Register/Http/Controllers/HouseholdAgentController.php`)
- Modify: `modules/Register/routes/web.php`, `modules/Register/resources/views/lots/show.blade.php`, `modules/Register/Http/Controllers/RollController.php`, `modules/Register/resources/views/roll/index.blade.php`
- Modify: `modules/Register/Models/OwnerChange.php` and a migration adding nullable `household_id` (foreign key to `households`) to `owner_changes`; `owner-changes/index.blade.php` shows "Household {label}" when set
- Modify: `modules/Register/Privacy/RegisterPersonalData.php` (`household_agents` in the table list; `household_agents.withdrawn_by` as `ACTOR`)
- Test: `modules/Register/tests/Feature/HouseholdAgentTest.php`; extend `RollTest.php`, `ChangeRoutesSweepTest` (new route parameters)

**Interfaces:**
- Produces: table `household_agents` (`id`, `household_id` FK, `agent` string(500) nullable, `applies_from` date, `withdrawn_at`, `withdrawn_by` FK contacts nullable, `withdrawal_reason`, timestamps).
- Produces: `HouseholdAgent` with casts `applies_from => date`, `auditSummary()` without names ("Managing agent recorded for household #{id} from {date}").
- Produces: `Household::agents(): HasMany` (unwithdrawn only) and `Household::agentOn(string $ymd): ?HouseholdAgent`.
- Produces: `Moves::recordHouseholdAgent(Household $household, ?string $agent, string $from): HouseholdAgent` — locks the household row, refuses the same-date duplicate with the Global Constraints message (`ValidationException` on key `applies_from`), blank → null.
- Produces routes: `POST /register/households/{household}/managing-agent` (`edit-register`) and `POST /my-lots/{lot}/households/{household}/managing-agent` (`manage-tenancies-on`, household must belong to the lot, else 404). Both take `agent` and `applies_from`, redirect to `/register/lots/{lot}#household-{id}` with status "The managing agent is saved." (or "…is recorded as none." for a blank agent).
- Produces: `OwnerChange::record(Lot, Contact $owner, string $kind, ?Occupancy, ?Contact, ?Household $household = null)`.

- [ ] **Step 1: Write the failing tests** in `HouseholdAgentTest.php`:
  - `it('records a managing agent for a household from a date and shows it on the lot page')`: officer posts `agent=Bellingen Realty, 2 Hyde St`, `applies_from=2027-02-01` (travel to 2027-03-01) → lot page `assertSee('Managing agent: Bellingen Realty, 2 Hyde St (since 1 Feb 2027)')`; an audit entry exists.
  - `it('picks the agent in force on a day and falls back when the latest is withdrawn')`: records from 2026-01-01 "A" and 2027-01-01 "B"; `agentOn('2026-06-01')->agent === 'A'`, `agentOn('2027-02-01')->agent === 'B'`; withdraw "B" → `agentOn('2027-02-01')->agent === 'A'`; `agentOn('2025-12-31') === null`.
  - `it('keeps showing today\'s agent when a later one is recorded for a future date')`: today 2027-03-01, "B" from 2027-01-01 and "C" from 2027-06-01 → lot page and roll show "B".
  - `it('records no managing agent from a date when the agent is blank')`: blank agent saves `agent === null`, lot page shows "No managing agent".
  - `it('refuses a second agent for the same household and date')`: second post with the same date → `assertSessionHasErrors(['applies_from' => 'This household already has a managing agent from that date. Withdraw it first.'])`, one row only.
  - `it('refuses a from-date more than a year ahead')`.
  - `it('lets a current owner record the agent and lists it for the Admin Team')`: owner of the lot posts to the `/my-lots/...` route → saved; `OwnerChange` kind `managing_agent` with `household_id` set; `/owner-changes` shows "Changed a managing agent".
  - `it('refuses an owner whose ownership has ended, and a household on another lot')` → 403 and 404.
  - `it('refuses a resident and an auditor')` → 403 on the officers' route.
  - In `RollTest.php`: `it('shows the household agent in force today on each tenant row')`: two tenants in one household, one agent record from before both moved in → both rows show the agent; a tenant whose household has none shows an empty cell.
- [ ] **Step 2: Run them** — `docker exec bms-laravel.test-1 php vendor/bin/pest modules/Register/tests/Feature/HouseholdAgentTest.php modules/Register/tests/Feature/RollTest.php` → the new tests FAIL.
- [ ] **Step 3: Implement** the migrations, model, `agentOn`, `recordHouseholdAgent`, controller, routes, `OwnerChange` column and argument, personal-data declarations, and the roll (eager-load the agents for the roll's households; the tenant row prints `$stay->household->agentOn($today)?->agent`). On the lot page, under each household's badges, show the line from Global Constraints to `$seesAgents` viewers, and a small form (agent text, from-date defaulting to today) to officers (`@can('edit-register')`) and to owners with `$ownerControls`, posting to their own route. Reuse the look of `partials/agent-form.blade.php`; give it an optional date field rather than copying it.
- [ ] **Step 4: Run** the two test files and `ChangeRoutesSweepTest.php`, then the whole suite with `--parallel` → all pass.
- [ ] **Step 5: Commit** — `git commit -m "Record a household's managing agent as a dated record (#103)"`.

### Task 2: Move-in offers the household agent; the stay's field goes

**Files:**
- Create: migration `modules/Register/database/migrations/2027_01_01_000003_drop_managing_agent_from_occupancies.php` (drops `occupancies.managing_agent`; `down()` adds it back nullable)
- Modify: `modules/Register/Register/Moves.php` (`moveIn` takes `household_agent`; remove `setManagingAgent`)
- Modify: `OccupancyController.php` (validation key `household_agent`, max 500; remove `managingAgent()` and the managing-agent part of role help), `OwnerTenancyController.php` (same key; remove `managingAgent()`), `routes/web.php` (remove both stay managing-agent routes)
- Modify: `occupancies/move-in.blade.php`, `owner/details.blade.php` (field with the Global Constraints label, shown when `$household->agentOn($movedIn)` is null for the household being moved into; on the officers' form show it whenever the role is tenant and the household has none today — the server check uses the posted moving-in date)
- Delete the use of: `partials/managing-agent.blade.php` (remove the file), the stay agent line and forms on `lots/show.blade.php`, the `managing_agent` branch in `Occupancy::auditSummary`
- Modify: `RegisterSeeder`/`DemoSeeder` if they set `managing_agent` (record a `HouseholdAgent` instead)
- Test: update `AgentsTest.php`, `MovesTest.php`, `MovingTest.php`, `OwnerTenanciesTest.php`, `RollTest.php`

**Interfaces:**
- Consumes: `Moves::recordHouseholdAgent`, `Household::agentOn` (Task 1).
- Produces: `Moves::moveIn()` `$data['household_agent']` (optional): when non-blank, inside the move-in transaction, if `agentOn($data['moved_in'])` is null it calls `recordHouseholdAgent($household, $agent, $data['moved_in'])`; otherwise it throws `ValidationException` on `household_agent` with "This household already has a managing agent. Change it on the lot page." and nothing is saved.

- [ ] **Step 1: Write the failing tests:**
  - `MovingTest`: `it('records the household agent from the moving-in date when a tenant moves in')` (officer form) → one `HouseholdAgent` from that date; `it('refuses a household agent on move-in when the household already has one')` → error message above, no stay saved.
  - `OwnerTenanciesTest`: the wizard records the household agent and the `OwnerChange` for the move-in; the field is absent when the household has an agent in force.
  - `AgentsTest`: replace the stay-agent tests with `it('has no managing agent route for a stay any more')` → `POST /register/occupancies/{id}/managing-agent` is 404 (route gone), and the role help no longer returns a managing-agent field.
- [ ] **Step 2: Run** the four files → new tests FAIL.
- [ ] **Step 3: Implement** the changes listed under Files; search for `managing_agent` and `managingAgent` under `modules/` and leave none outside the drop migration, the #94 migration and the `OwnerChange::KINDS` label.
- [ ] **Step 4: Run** `migrate:fresh --seed` and `db:seed --class=DemoSeeder` in Sail, the whole suite with `--parallel`, and the typecheck → all pass.
- [ ] **Step 5: Commit** — `git commit -m "Offer the household's managing agent on move-in and drop it from the stay (#103)"`.
