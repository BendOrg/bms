# Where BMS stands now

The designs and plans in `docs/superpowers/` are dated snapshots: each says what we meant to build on the day it was written, and later work changed some of them. This page says which document to read for each part of BMS today, so you do not have to work out from the dates which one still holds. Each design and plan also carries a line near its top saying whether something later replaced part of it. Where a document and the code disagree, the code is right, and the document needs fixing.

Last checked on 28 December 2026, with Core, Groups, Register and Work hours built, the import of the old BMS built, and Electricity not started.

## The whole system

`docs/superpowers/specs/2026-12-03-bms-rebuild-design.md` still gives the goals, the milestones and the rules every module follows (they are also in `CLAUDE.md`). Two parts of it are out of date: BMS has no fixed access levels any more, and log-ins are part of contacts. Both are described below. Its "Where does the data come from?" was updated on 20 December 2026: the register and the work hours are imported from the old BMS (see "Importing the old BMS" below).

## Core

- Who may do what: access groups, each holding abilities, set up on the Access groups page (`specs/2026-12-13-access-groups-design.md`). There are seven starter groups; code checks abilities only and never names a group.
- Contacts and log-ins: one record for every person and organisation, with an optional log-in (`specs/2026-12-07-contacts-design.md`).
- Policies, their versions and settings (`specs/2026-12-12-policies-design.md`).
- Forgot your password? (`specs/2026-12-13-forgot-password-design.md`) and two-step log-in (`specs/2026-12-15-two-step-login-design.md`).
- Removing a person's data (`specs/2026-12-13-data-removal-design.md`).
- Switching modules on and off (`specs/2026-12-12-module-switch-design.md`).

## Register

- The NA Roll (`specs/2026-12-14-na-roll-design.md`), with the agents stored as organisation contacts (`specs/2026-12-14-agent-contacts-design.md`) and the managing agent on the household (`specs/2026-12-14-household-agent-design.md`).
- Owners and their tenancies (`specs/2026-12-14-owner-tenancies-design.md`), widened by owners and residents recording moves (`specs/2026-12-15-owners-manage-household-moves-design.md`).
- No dates of birth are kept (`specs/2026-12-13-no-birth-dates-design.md`).

## Groups

Bend's groups, who is in them and the roles they hold are in `specs/2026-12-18-groups-design.md`: the tree from the Coordination Committee through focus groups to teams, memberships with a start and an end date, asking to join a group and having a convenor answer, and roles (facilitator, secretary, treasurer, convenor, representative) that grant no abilities by themselves. The module owns its tables and migrations. Before go-live on production the tree is built by hand (see "Groups before go-live" in `docs/operations.md`).

## Work hours

`specs/2026-12-04-work-hours-design.md`, except that the settings and the periods now come from versions of the Work Contributions Policy (`specs/2026-12-12-policies-design.md`) and the rights from access groups. Who may add and manage a group's tasks and projects follows membership of the group (`specs/2026-12-18-groups-design.md`). Three later designs add to it: moving an entry to another task and the page of a period's tasks (`specs/2026-12-20-move-entry-design.md`), a group's projects on its own page (`specs/2026-12-21-group-projects-design.md`), and picking a group, team, project and task a step at a time (`specs/2026-12-21-step-picker-design.md`). `docs/reviewing-work-hours.md` is the guide we give to people who review the module on staging.

## Importing the old BMS

`specs/2026-12-20-old-bms-import-design.md`, as built. The command `bms:import`, the CSV reading and the list of importers are in Core (`modules/Core/Import/`, `modules/Core/Console/ImportOldBms.php`); each module that holds old data adds its own importer (Core people, Register the register, Work hours the categories, exemptions, entries and billed marks), and they run in the order of the layers. Work hours makes its groups through `Modules\Groups\Api\Groups::add()`. The seeder for a local trial run, `ImportPreparationSeeder`, lives in Work hours, not Core as the design first said, because it names a Work hours setting. Nobody runs the command by hand: `scripts/import-old-bms.sh` wraps it, and "Importing the old BMS" in `docs/operations.md` says how to use it.

## How the modules meet

Modules sit in layers: Core at the bottom, then Groups, then Register, then Work hours. A module uses the ones below it and never one above, and `tests/Unit/Architecture/ModulesTest.php` checks this. Where a lower module needs something from a higher one, the lower module offers a place and the higher one fills it from its service provider, as the abilities, settings, personal data and module switch already do:

- **Page slots** (`Modules\Core\Pages\PageSlots`). A host page marks a place with `@pageSlot('register.lot.household', [...context])`; a module adds its view there with `$slots->add(slot, module key, view, data closure, order)`. A contribution shows only while its module is switched on, and its closure returns null to show nothing. Contributions show by their order, lower first (100 when not given), and those of equal order as they were added. The register's slots are `register.lot`, `register.lot.household`, `register.lot.owner`, `register.lot.resident.role`, `register.me.home`, `register.move-in.role` and `register.owner-move-in.roles`; Work hours fills them in `modules/WorkHours/Register/RegisterPages.php`.
- **The home page** (`specs/2026-12-19-home-dashboard-design.md`). The page at `/` greets the viewer and is made of four slots, which each module fills from its `Pages/HomeLines.php`: `home.actions` (the tiles: Register adds My details, Work hours adds Record time, the job board, the task lists and, for those who may, the paper sheets), `home.you.summary` (Work hours adds the viewer's hours left this period), `home.you.todo` (Groups adds the viewer's own join request that is still waiting) and `home.roles` (what waits for the viewer's roles: Core adds policy drafts to review and removal requests, Groups the join requests the viewer may answer per group, Register the final accounts not yet done, Work hours the tasks to approve per group in tree order, the paper sheets to enter and the board jobs to check). The You card shows when its summary or its to-dos draw something, with "Nothing to do right now." when only the summary does; when both draw nothing it is not shown. The roles card is not shown when it draws nothing. A leaving user gets the tiles and the hours, but no to-dos and no roles card, even when their log-in was set by hand and still holds groups and roles. `HomePageTest` keeps a ceiling on the queries a viewer who sees every line makes.
- **Move-in checks** (`Modules\Register\Api\MoveInChecks`). A module that needs something before someone moves in adds a check that returns why not, or null. Work hours checks that its roles setting is in force.
- **Carer links** (`Modules\Core\Contacts\CarerLinks`). Core asks who looks after whom; Register binds the answer. Register also adds the contact's `memberships()` relation and the contact factory's `child()` and `caredForBy()` states.
- **The menu** (`Modules\Core\Pages\Menu`). Core declares the Admin fold-out, Register its own fold-out and links, Work hours its fold-out; any module adds items to any fold-out (`$menu->add('admin', new MenuItem(...))`) with the ability each needs and an optional count closure for the badge. The layout only draws `Menu::entries()`.
- **Web middleware, nightly jobs and stop pages.** A provider appends its web middleware through the HTTP kernel, schedules its nightly jobs with `Modules\Core\Console\NightlyJobs::add()` inside `callAfterResolving(Schedule::class, ...)` (they do not run while the module is off), and names the exceptions that stop a page with a message in `Modules\Core\Pages\StopPages`. `bootstrap/app.php` and `routes/console.php` name no module.
- **The old-BMS import** (`Modules\Core\Import\OldBmsImporters`). A module's provider returns its importer class from `oldBmsImporter()`, and `bms:import` runs each one's check and then its write, in provider order, handing the new records from one to the next by old table and id (`ImportRun`).
- **Leaving users** (`Modules\Core\Access\LeavingUserPages`). A module lists, by method and route URI, the pages a leaving user may still reach; every other page is closed to them.
- **Starter ticks, demo values and demo data.** A module names the starter groups of its abilities (`AbilityRegistry::starterTicks`), the made-up values of its settings (`SettingRegistry::demoValues`) and its demo seeder (`Modules\Core\Modules\DemoSeeders`). A module that stands on another switchable module says so in `ModuleDefinition::$requires`.
- **Domain events.** A lower module never calls a higher one: it announces a change, and the module that cares listens. Core announces `ContactWithdrawn` (the contact and the reason) and `ModuleSwitched` (the module's key and the new state) in `Modules\Core\Events`; Register announces `PersonMovedIn` and `PersonMovedOut` (each carrying a `StayRecord`, whose `to` is the last day there) and `OwnershipChanged` (an `OwnershipRecord` that began or whose end was set; a sale announces each ended ownership, then the new one) in `Modules\Register\Api\Events`. Each is dispatched once, right after the audited save and inside its transaction. Listeners run synchronously in that transaction, so the trail and the listeners' writes stand or fall together: a listener that throws undoes the change. A listener that sends mail or calls outside BMS does that part in `DB::afterCommit()`, so nothing leaves BMS for a change that rolled back. A module registers its listeners in its own provider with `Event::listen(...)`; Groups' `LeaveGroupsOnWithdrawal` (a withdrawn contact's group memberships and roles are withdrawn with it, as they never counted) is the worked example. Withdrawing a record entered by mistake (a stay, an ownership) is not announced; a listener that keeps derived facts reads them again through `RegisterReader`.
- **Reading the register** (`Modules\Register\Api`) **and the groups** (`Modules\Groups\Api`). Other modules read lots, households, stays, ownerships and housemates through `RegisterReader`, and groups and convenors through `Groups`, never through those modules' models; `Group` may be named, as the target of a relation (#365). The records give a stay's or ownership's last day, so nobody else needs to know that the register stores the first day gone.

`docs/adding-a-module.md` lists, for a new module, every one of these places it fills and the few shared files it must edit.

## Running the sites

`docs/operations.md` (the runbook: deploys, backups, the scheduler, the settings in `.env`, the go-live checklist, what to do when something breaks), `docs/release-notes.md` (one-off steps for particular releases) and `docs/new-cpanel-account.md` (setting up a new hosting account). Rulings are listed in `docs/decisions.md`.
