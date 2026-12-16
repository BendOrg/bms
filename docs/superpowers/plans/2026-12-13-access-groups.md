# Access Groups Implementation Plan

Where this stands (16 December 2026): Built. A plan records how the work was done; for what holds now, read the design it implements. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the ten fixed access levels with fine-grained abilities in code, access groups kept in BMS, and a user / system-admin / leaving-user log-in flag.

**Architecture:** Core gets an `AbilityRegistry` (tickable abilities and object rules, each with its module), three audited tables (access groups, their ticked abilities, their members) and a `contacts.login` column that replaces `access_level`. One `Gate::before` answers every tickable ability: module off → no; object rule → defer to its `Gate::define`; system admin → yes; a current group has it ticked → yes; else no. Starter groups reproduce today's rights exactly, so behaviour does not change.

**Tech Stack:** Laravel 13, PHP 8.3, MariaDB 11.4, Pest, Blade + htmx, Tailwind 4.

**Spec:** `docs/superpowers/specs/2026-12-13-access-groups-design.md`

## Global Constraints

- Every commit message names `#88`. Run `sail pest` (and `sail npm run typecheck` if TS changes) before every commit; never commit with failing tests. Run Pint (`./vendor/bin/sail bin pint` on the files you touched; never on `For Carsten/`).
- Nothing in application code names an access group. Only `StarterGroups` (seed data), seeders, `bms:first-login` and test factories know group keys.
- Every new record uses `RecordsAudit` and is withdrawn with a reason, never edited or deleted (CLAUDE.md rules 2, 3, 10). Save through model instances, never `query()->update()`.
- No DDL in tests; no `env()` outside `config/`; seeders refuse production.
- Names: model `AccessGroup`, screens "Access groups". Log-in flag values exactly `none`, `user`, `system_admin`, `leaving_user`. Ability keys are kebab-case.
- Only a system admin sets the log-in flag; the leavers job may set `leaving_user`. Nobody changes their own flag or their own memberships. The last system admin cannot be removed.
- System admins skip tickable checks only, never object rules, never a switched-off module, never person rules (policy reviewer ≠ author).
- The auditor reads and never changes (CLAUDE.md rule 8): the Auditors starter group holds no ability marked as a change.
- Settings renamed: `core.former_resident_months` → `core.leaving_user_months`; `core.levels_not_leaving` → `core.groups_not_leaving` (a list of access-group keys, seed value `auditors,bookkeepers`).
- No SAPPHS keeper group anywhere.
- Lock-out warning text, exactly: "BMS has only one system admin. Make a second one so that nobody is locked out."
- Production has no data: no migration converts levels into memberships. The migration that drops `access_level` simply adds `login` (default `none`).

## Review Focus

1. A person in two groups (for example Auditors and Finance Team) gets the union of both groups' abilities, and loses one group's abilities the moment that membership is withdrawn. Test in Task 1.
2. A group that is withdrawn grants nothing, even though its memberships and ticks are still current rows. Test in Task 1.
3. A system admin calling an object rule on a record that fails the rule's own facts (withdrawing an already withdrawn entry, checking a board job they did) is refused. Test in Task 3.
4. A system admin removing their own flag, or the last system admin being made a user or withdrawn, is refused with a clear message. Test in Task 4 (page) and Task 5 (command cannot make a leaving user an admin).
5. Withdrawing a contact or making them a leaving user withdraws every membership in the same transaction, and an ability check straight after returns no. Test in Task 3.

---

### Ability map (used by Tasks 1 and 3)

Starter group keys and names: `finance-team` Finance Team (today Treasurer), `admin-team` Admin Team (Secretary), `bookkeepers` Bookkeepers, `convenors` Convenors, `residents` Residents (Neighbour), `house-sitters` House-sitters, `auditors` Auditors.

"Taking part" below means every starter group except `auditors`: today these were the "not the Auditor" checks.

| Ability | Module | Changes? | Starter groups | Replaces |
|---|---|---|---|---|
| `view-audit` | core | no | finance, bookkeepers, auditors | same |
| `view-modules` | core | no | finance, bookkeepers, auditors | `view-settings` |
| `switch-modules` | core | yes | finance | `manage-settings` |
| `see-policies` | core | no | finance, bookkeepers, auditors, admin | same |
| `draft-policies` | core | yes | finance | same |
| `review-policies` | core | yes | admin, finance | same |
| `manage-ip-blocks` | core | yes | finance, admin | `manage-logins` on the blocks page |
| `view-access-groups` | core | no | finance, admin, bookkeepers, auditors | new |
| `manage-group-members` | core | yes | finance, admin | new |
| `edit-my-details` | core | yes | taking part | auditor read-only on My details |
| `view-register` | register | no | finance, bookkeepers, admin, convenors, auditors | same |
| `edit-register` | register | yes | finance, admin | same |
| `record-signatures` | register | yes | finance, admin | same |
| `view-contacts` | register | no | finance, bookkeepers, admin, auditors | same |
| `add-contacts` | register | yes | finance, admin | `manage-logins` on add-many |
| `view-final-accounts` | register | no | finance, bookkeepers, auditors | `final-accounts` |
| `mark-final-accounts` | register | yes | finance, bookkeepers | `canMark` (not auditor) |
| `view-birthdates` | register | no | finance, bookkeepers, admin, auditors | same |
| `record-for-others` | workhours | yes | finance, bookkeepers, admin | same |
| `manage-any-group-tasks` | workhours | yes | finance, admin | T/S branch of `manage-group-tasks` |
| `manage-convened-group-tasks` | workhours | yes | taking part | convenor branch of `manage-group-tasks` |
| `view-wh-periods` | workhours | no | finance, bookkeepers, auditors | same |
| `keep-doubles` | workhours | yes | finance, bookkeepers | same |
| `view-wh-reports` | workhours | no | finance, bookkeepers, admin, auditors | same |
| `manage-exemptions` | workhours | yes | finance, admin | same |
| `view-exemptions` | workhours | no | finance, admin, auditors | same |
| `manage-paper-sheets` | workhours | yes | finance, bookkeepers, admin | same |
| `withdraw-any-entry` | workhours | yes | finance, admin | same |
| `record-own-hours` | workhours | yes | taking part | auditor checks in RecordController, RecordEntry, `withdraw-entry` |
| `add-task` | workhours | yes | taking part | AddTask, TaskListController |
| `use-board` | workhours | yes | taking part | BoardJobs, BoardController, `withdraw-board-job`, `check-board-job` |
| `check-convenor-board-jobs` | workhours | yes | bookkeepers | Bookkeeper branch of `check-board-job` |
| `view-any-board-photo` | workhours | no | finance, bookkeepers | T/B branch of `view-board-photo` |
| `review-tasks` | workhours | yes | finance, admin | ReviewTask T/S check |
| `receive-task-review-emails` | workhours | no | admin | TaskNotifier's Secretary list |

Object rules (not tickable, run for everyone): `see-person`, `see-lot` (register); `manage-group-tasks`, `withdraw-entry`, `check-board-job`, `withdraw-board-job`, `view-board-photo` (workhours). They keep their current facts and ask tickable abilities through `Gate::forUser($user)->allows(...)`.

`manage-logins` and `change-level` disappear: the log-in flag is system-admin only.

---

### Task 1: Abilities registry, access-group tables and starter groups

**Files:**
- Create: `modules/Core/Access/AbilityDefinition.php`, `modules/Core/Access/AbilityRegistry.php`, `modules/Core/Access/StarterGroups.php`, `modules/Core/Access/Access.php`
- Create: `modules/Core/Models/AccessGroup.php`, `AccessGroupAbility.php`, `AccessGroupMember.php`, factories for each in `modules/Core/database/factories/`
- Create: `modules/Core/database/migrations/2026_12_27_000001_create_access_groups_tables.php`
- Modify: `modules/Core/CoreServiceProvider.php` (bind `AbilityRegistry` as a singleton)
- Test: `modules/Core/tests/Unit/AbilityRegistryTest.php`, `modules/Core/tests/Feature/AccessGroupsModelTest.php`, `modules/Core/tests/Feature/AccessTest.php`

**Interfaces:**
- Produces:
  - `AbilityDefinition(string $key, string $module, string $label, string $description, bool $changes, bool $objectRule = false)` (readonly properties).
  - `AbilityRegistry::add(AbilityDefinition ...$abilities): void`, `get(string $key): ?AbilityDefinition`, `all(): list<AbilityDefinition>`, `tickable(): list<AbilityDefinition>`, `forModule(string $module): list<AbilityDefinition>`. Adding a key twice throws `LogicException`.
  - `AccessGroup` (table `access_groups`: `key` unique, `name`, `description`, withdrawn columns), `abilities()` and `members()` relations returning current rows only via `current()` scopes.
  - `AccessGroupAbility` (`access_group_abilities`: `access_group_id`, `ability`, `granted_by`, withdrawn columns), `AccessGroupMember` (`access_group_members`: `access_group_id`, `contact_id`, `added_by`, withdrawn columns). `granted_by` and `added_by` are nullable: null means done by BMS itself (seeders, `bms:first-login`, factories), and the audit text then says "by BMS". A current duplicate (same group and ability, or same group and contact) is refused with `DomainException`.
  - `AccessGroup::tick(string $ability, ?Contact $by): AccessGroupAbility`, `untick(string $ability, Contact $by, string $reason): void`, `addMember(Contact $person, ?Contact $by): AccessGroupMember`, `removeMember(Contact $person, Contact $by, string $reason): void`. `tick` refuses a key the registry does not know or an object rule.
  - `Access::abilitiesOf(Contact $c): list<string>` (current ticks of current, not-withdrawn groups the contact is a current member of; cached per request in a `WeakMap` or array keyed by contact id, cleared by `Access::forget()`), `Access::holders(string $ability): Collection<Contact>` (current members of current groups with it ticked; never adds system admins).
  - `StarterGroups::all(): list<array{key:string,name:string,description:string,abilities:list<string>}>` with the Ability map's keys and ticks; `StarterGroups::ensure(string $key, ?Contact $by = null): AccessGroup` (creates the group and its ticks if missing, returns it); `StarterGroups::ensureAll(?Contact $by = null): void`.

- [ ] **Step 1: Write the failing tests**

`AbilityRegistryTest`: adding `new AbilityDefinition('view-audit','core','See the audit trail','…',false)` then `get('view-audit')->module === 'core'`; adding it twice throws `LogicException`; `tickable()` leaves out a definition with `objectRule: true`.

`AccessGroupsModelTest`: `tick('view-audit', $admin)` writes one audit entry and `abilities()->pluck('ability')` is `['view-audit']`; ticking it again throws `DomainException`; `untick` withdraws (row still exists, `withdrawn_at` set, reason kept); `update()` and `delete()` on an `AccessGroup` throw as other audited models do; `tick('see-person', …)` throws because it is an object rule.

`AccessTest`:
- a contact in `auditors` and `finance-team` has the union of both lists (Review Focus 1); after `removeMember` from `finance-team` and `Access::forget()`, `draft-policies` is gone;
- a contact in a withdrawn group has no abilities from it (Review Focus 2);
- `holders('review-tasks')` returns members of `admin-team` and `finance-team` and not a system admin who is in no group (system-admin flag comes in Task 3; for now assert only group members are returned).

Register the Ability map's tickable keys in a `beforeEach` with the registry so the tests do not depend on Task 3.

- [ ] **Step 2: Run the tests and see them fail**

Run: `./vendor/bin/sail pest modules/Core/tests/Unit/AbilityRegistryTest.php modules/Core/tests/Feature/AccessGroupsModelTest.php modules/Core/tests/Feature/AccessTest.php`
Expected: FAIL (classes missing).

- [ ] **Step 3: Implement the classes, models and migration above.** Follow `Modules\Core\Models\Policy`/`PolicyVersion` for `RecordsAudit` and withdraw. Audit text names the group and the ability or person, for example "Finance Team was given 'See the audit trail'."

- [ ] **Step 4: Run the tests and see them pass, then the whole suite**

Run: the command above, then `./vendor/bin/sail pest`. Expected: all pass.

- [ ] **Step 5: Commit** — `git commit -m "Add abilities registry and access groups (#88)"`

---

### Task 2: Move the tests onto starter groups (no behaviour change)

**Files:**
- Modify: `modules/Core/database/factories/ContactFactory.php`
- Modify: every test using `->level(...)`, `AccessLevel::` or `'access_level' =>` (58 files under `modules/*/tests` and `tests/`)

**Interfaces:**
- Consumes: `StarterGroups::ensure`, `AccessGroup::addMember` (Task 1).
- Produces: `ContactFactory::inGroup(string ...$keys): static` (afterCreating: `StarterGroups::ensure` each key, then `addMember($contact, null)`); `ContactFactory::leavingUser(): static`. The default factory state joins `residents`; `withoutLogin()`, `child()` and `organisation()` join nothing.
- Temporary in this task only: `inGroup` also sets `access_level` from this map so today's code keeps working: `finance-team`→treasurer, `admin-team`→secretary, `bookkeepers`→bookkeeper, `convenors`→convenor, `residents`→neighbour, `house-sitters`→house_sitter, `auditors`→auditor. `leavingUser()` sets `former_resident`. Task 3 removes the `access_level` part.

- [ ] **Step 1: Add `inGroup` and `leavingUser` to the factory with the temporary map, default state `inGroup('residents')`.**
- [ ] **Step 2: Convert every test.** `->level(AccessLevel::Treasurer)` → `->inGroup('finance-team')`, and likewise by the map; `AccessLevel::FormerResident` → `->leavingUser()`; `AccessLevel::None` → `->withoutLogin()`. Tests that loop over levels (`AccessLevel::cases()`, datasets of `$level`) become datasets of group keys. Leave tests that are about choosing or changing a level (invitation, `ContactLoginController`, `LoginLevelsTest`, `AccessLevelTest`) as they are; Task 4 rewrites them. The one `SapphsKeeper` use becomes `finance-team`.
- [ ] **Step 3: Fix tests that count audit entries exactly.** Factory memberships write audit entries; count only the entries the test is about (filter by `module`/`action`, or take the count after setup).
- [ ] **Step 4: Run the whole suite** — `./vendor/bin/sail pest`. Expected: all pass, same count as before plus Task 1's.
- [ ] **Step 5: Commit** — `git commit -m "Sign tests in through starter groups (#88)"`

---

### Task 3: Switch every check to abilities and replace the levels

**Files:**
- Create: `modules/Core/Access/LoginKind.php` (enum `None='none'`, `User='user'`, `SystemAdmin='system_admin'`, `LeavingUser='leaving_user'`, with `label()`: "No log-in", "User", "System admin", "Leaving user")
- Create: `modules/Core/database/migrations/2026_12_27_000002_replace_access_level_with_login.php` (add `login` default `none`, drop `access_level`)
- Delete: `modules/Core/Access/AccessLevel.php`, `modules/Core/Http/Middleware/AuditorReadsOnly.php`
- Rename: `FormerResidentLimits` → `LeavingUserLimits`
- Modify: `modules/Core/Access/Abilities.php`, `modules/Register/Access/RegisterAbilities.php`, `modules/WorkHours/Access/WorkHoursAbilities.php` (register definitions from the Ability map; object rules as `Gate::define` asking tickable abilities)
- Modify: `modules/Core/CoreServiceProvider.php` (the new `Gate::before`), `modules/Core/Modules/ModuleDefinition.php` and `ModuleRegistry.php` (drop the `abilities` list; the switch asks `AbilityRegistry::forModule`), `modules/WorkHours/WorkHoursServiceProvider.php`
- Modify: `Contact.php` (`login` cast to `LoginKind`; `hasLogin()`, `isSystemAdmin()`, `isLeavingUser()`; `withdraw()` ends the log-in and withdraws all memberships), every file in the direct-check list of the design ("How do today's level checks move over?"), `Leavers.php`, `RegisterServiceProvider.php` (renamed settings), `PolicySeeding.php`, `CoreSeeder.php`, `RegisterSeeder.php`, `TaskNotifier.php`, views that print `access_level`, `ContactFactory.php` (drop the temporary map; `systemAdmin()` state; `leavingUser()` sets `leaving_user`)
- Test: `modules/Core/tests/Feature/AbilityGateTest.php`, update `LeaversTest` (and other tests named after levels) as needed

**Interfaces:**
- Consumes: Task 1 registry, `Access`, `StarterGroups`; Task 2 factory.
- Produces: `LoginKind`; `Contact::isSystemAdmin(): bool`, `isLeavingUser(): bool`, `hasLogin(): bool`; factory `systemAdmin(): static`; the gate order in Architecture.

- [ ] **Step 1: Write the failing `AbilityGateTest`.**
  - a resident (`inGroup('residents')`) is allowed `record-own-hours` and refused `edit-register`;
  - a user in no group can sign in and read My details, and is refused saving it (no `edit-my-details`);
  - an auditor is refused every ability whose definition has `changes === true` (loop over `AbilityRegistry::tickable()`);
  - a system admin in no group is allowed `edit-register`, but refused `withdraw-entry` on an already withdrawn entry, and refused `check-board-job` on a job they took (Review Focus 3);
  - with work hours switched off, a system admin is refused `record-own-hours` and `manage-group-tasks`;
  - withdrawing a contact, and the leavers job making one a leaving user, leaves them with `Access::abilitiesOf()` empty and every membership withdrawn (Review Focus 5);
  - `Access::holders('receive-task-review-emails')` decides who the task notifier emails: an `admin-team` member gets the mail, a `finance-team` member and a system admin in no group do not.
- [ ] **Step 2: Run it and see it fail** — `./vendor/bin/sail pest modules/Core/tests/Feature/AbilityGateTest.php`.
- [ ] **Step 3: Implement.** One `Gate::before` in Core in the order of the Architecture line. `MyDetailsController` and `WelcomeFirst`: read-only and no welcome when the user lacks `edit-my-details`, except a leaving user may still `PATCH me` and `POST me/confirm` as former residents can today. Leavers: skip `none`, `system_admin`, and members of any group key in `core.groups_not_leaving`; an unknown key throws the same "bad setting" message the job uses today. Seeders: seven made-up log-ins, one per starter group; the Finance Team one is also a system admin; `StarterGroups::ensureAll()` first.
- [ ] **Step 4: Run the whole suite and the typecheck** — `./vendor/bin/sail pest`, `./vendor/bin/sail npm run typecheck`. Expected: all pass. No file under `modules/` (tests excepted) mentions `AccessLevel` or `access_level`: `grep -rn "AccessLevel\|access_level" modules --include='*.php' | grep -v /tests/` prints nothing except the migration.
- [ ] **Step 5: Commit** — `git commit -m "Check abilities through access groups (#88)"`

---

### Task 4: Access groups pages and the log-in panel

**Files:**
- Create: `modules/Core/Http/Controllers/AccessGroupController.php`, `AccessGroupMemberController.php`, `LoginFlagController.php`; views `modules/Core/resources/views/access-groups/{index,show}.blade.php`; routes in `modules/Core/routes/web.php`
- Modify: the Admin ▾ menu (add "Access groups" for `view-access-groups`), the Admin pages' layout (lock-out warning), `modules/Register/resources/views/contacts/_login.blade.php`, `_rows.blade.php`, `index.blade.php`, `ContactLoginController.php`, `AddContactsController.php` + its view, `Modules\Core\Logins\InviteUser`, `ContactController` (filter by group)
- Test: `modules/Core/tests/Feature/AccessGroupsPageTest.php`, `modules/Core/tests/Feature/LoginFlagTest.php`; rewrite `InvitationTest`, `LoginLevelsTest`, `AccessLevelTest` and the add-many tests for groups

**Interfaces:**
- Consumes: Tasks 1 and 3.
- Produces: routes `access-groups.index` (GET `/access-groups`), `access-groups.show` (GET `/access-groups/{group}`), `access-groups.store`, `access-groups.update` (rename, description), `access-groups.withdraw`, `access-groups.tick`, `access-groups.untick`, `access-groups.members.add`, `access-groups.members.remove`, `contacts.login.flag` (POST, sets the flag).

- [ ] **Step 1: Write the failing tests.**
  - `view-access-groups` holders see the list with member counts; others get 403.
  - Only a system admin creates, renames, withdraws a group and ticks or unticks abilities; the group page lists abilities by module with "reads" or "changes" and hides object rules.
  - `manage-group-members` holders add and remove members of any group; nobody adds or removes themselves ("You cannot change your own access groups.").
  - Only a system admin sets the flag; nobody sets their own ("You cannot change your own log-in."); making the last system admin a user, or withdrawing them, is refused ("BMS needs at least one system admin.") (Review Focus 4).
  - Inviting someone is system-admin only and can pick groups; the add-many CSV takes group keys separated by spaces in its column, a row that creates a log-in needs a system admin, rows without a log-in need `add-contacts`; an unknown key names the row and the key.
  - While exactly one active system admin exists, every Admin page shows "BMS has only one system admin. Make a second one so that nobody is locked out." to system admins; with two it is gone.
  - The contacts list filters by access group and shows each person's groups.
- [ ] **Step 2: Run them and see them fail.**
- [ ] **Step 3: Implement** in the existing card style (`x-card`, `x-section-heading`) and htmx patterns of the Modules and Policies pages. Every change goes through the Task 1 model methods so it is audited.
- [ ] **Step 4: Run the whole suite, `npm run build` and the typecheck.** Expected: all pass.
- [ ] **Step 5: Commit** — `git commit -m "Add access groups pages and the log-in flag (#88)"`

---

### Task 5: Server commands, docs and the PR

**Files:**
- Create: `modules/Core/Console/MakeSystemAdmin.php`
- Modify: `modules/Core/Console/FirstLogin.php`, `docs/hosting.md`, `docs/new-cpanel-account.md`, `README.md` if it lists levels
- Test: `modules/Core/tests/Feature/MakeSystemAdminTest.php`, update `FirstLoginTest.php`

**Interfaces:**
- Produces: `php artisan bms:make-system-admin {email}`; `bms:first-login` creates a system admin (no level argument) and, when no access group exists, asks "Create the starter access groups?" (default yes) and runs `StarterGroups::ensureAll()`.

- [ ] **Step 1: Write the failing tests.** `bms:make-system-admin` makes an active user a system admin and writes an audit entry whose text says it was done from the server; it refuses an unknown email, an organisation, a contact without a log-in and a leaving user, each with its own message and exit code 1. `bms:first-login` makes a system admin and creates the seven starter groups when asked; it still refuses when any log-in exists.
- [ ] **Step 2: Run them and see them fail.**
- [ ] **Step 3: Implement the commands; update the docs** (go-live steps: `bms:first-login` now makes a system admin and the starter groups; the two renamed settings; `bms:make-system-admin` as the lock-out recovery; keep at least two system admins).
- [ ] **Step 4: Run the whole suite and the typecheck.** Expected: all pass.
- [ ] **Step 5: Commit and open the PR** — `git commit -m "Add system-admin recovery command and document access groups (#88)"`. PR into `develop` with `.github/pull_request_template.md`, closing #88. Its notes say that staging needs a reset after the deploy (renamed settings and the new log-in column), and that CLAUDE.md's seed line and rule 8 need updating, which waits for the user's OK.
