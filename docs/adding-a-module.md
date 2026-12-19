# Adding a module

BMS will grow from four modules (Core, Groups, Register, Work hours) to about a dozen: electricity, budgets, debtors and the rest. Each new one has to plug into the same places the existing ones use: the menu, the access groups, the policies, the register's pages, the nightly jobs, the demo data. This page lists those places in the order you will meet them, so a new module needs no edit to a shared file beyond the ones named here, and none of them gets forgotten.

Read `CLAUDE.md` first, especially the rules every module follows, the code layout and the persistent names. `docs/current-state.md`, "How the modules meet", describes each registry in more detail.

## Start with the skeleton

Pick the module's name (StudlyCase, such as `Electricity`) and its code, the short prefix of every name it stores for good (such as `el`). The code is in production rows and the audit trail once the module is released, so choose it with care: it never changes. Then run

```bash
sail artisan bms:make-module Electricity el
```

It writes `modules/Electricity/` with the folders nearly every module needs (`Access`, `Settings`, `Privacy`, `Models`, `Http/Controllers`, `Console`, `Seeders`, `config`, `database/migrations`, `database/factories`, `resources/views`, `routes` and `tests`; add the others `CLAUDE.md`, "Code layout", lists when you need them), a service provider that extends `Modules\Core\Modules\ModuleServiceProvider` and defines the module with its key (`electricity`) and code, an empty routes file, an empty `config/electricity.php`, and a demo seeder that refuses production. It changes no existing file. It prints the three it cannot edit for you:

1. Add `Modules\Electricity\ElectricityServiceProvider::class` to `bootstrap/providers.php`, after the providers of the modules it uses. The order matters: a provider defines its settings after the policy they belong to is declared, and its demo seeder runs after those of the modules it stands on.
2. Add `'Electricity' => ['Core', 'Register']` (the modules it may use) to `MODULE_LAYERS` in `tests/Unit/Architecture/ModulesTest.php`. A module uses the ones below it and never one above.
3. Add `modules/Electricity/database/migrations` to `databaseMigrationsPath` in `phpstan.neon`, so Larastan knows the module's columns.

Nothing else needs an edit to pick the module up. `composer.json` autoloads `Modules\` and globs the factory folders (run `sail composer dump-autoload` after adding the first factory), `phpunit.xml` and `tests/Pest.php` glob the module test folders, and Tailwind scans the whole project.

## Fill in the service provider

Everything a module adds to BMS, it adds from its own service provider. `bootstrap/app.php`, `routes/console.php` and the layout name no module, and `ModulesTest` keeps it that way.

Every provider, Core's included, extends `Modules\Core\Modules\ModuleServiceProvider` (#137; `ModuleBaseTest` checks it). It names the module's key in `const KEY` and answers a few methods; the base adds the answers to Core's registries in a fixed order and loads the rest from the module's folders:

- `config/<key>.php`, merged under the key;
- `database/migrations`, and `resources/views` as `<key>::`;
- `resources/views/components` as `<x-<key>::name>` components (see the shared ones first, in every variant, on `/styleguide` of a development or test site);
- `routes/web.php` behind `web` and, for a switchable module, `module:<key>`, so every page closes while the module is off; `routes/open.php`, if there is one, behind `web` only, for the few routes another module's page asks while this one is off.

Its `register()` and `boot()` are final: put container bindings in `registerModule()` and everything else in `bootModule()`. Every registry throws on a key given twice and on a declaration that names a module nobody defined, so a typo in a module key stops the site at boot instead of slipping past the module switch. `modules/WorkHours/WorkHoursServiceProvider.php` is the fullest example to copy from. Most modules need these:

1. The module definition (`definition()`), with what it owns in words for the Modules page, and `requires` if it stands on another switchable module. The skeleton writes it.
2. Its abilities (`abilities()`, which calls `Access/<Name>Abilities::register` to add `AbilityDefinition`s naming `self::KEY` to the `AbilityRegistry`, and defines any Gates on records) and the starter groups that hold them on a new site (`starterTicks`). Code checks abilities only, never a group. After the release that brings them, `bms:unheld-abilities` lists the abilities nobody holds yet, and a system admin ticks them (`docs/operations.md`, "A new module's abilities").
3. Its settings policy (`policies()`, a list of `PolicyDefinition`s), its settings (`settings()`, returning the definitions in `Settings/<Name>Settings.php`), and the made-up value of each for test sites (`demoValues()`). A setting added after release goes into the existing versions blank, from a migration of its own, with `AddSettingToVersions`.
4. What it holds about a person, for data removal (`personalData()`): `Privacy/<Name>PersonalData.php`, a class extending `Modules\Core\Privacy\BasePersonalData` (which implements `PersonalData`). It must name the module and every column that points at a contact (`PersonalDataDeclaredTest` checks the columns); the other questions answer "nothing here" until the module overrides them: `blockers` and `endOnRemoval` for what it holds, `wipeFiles` if it keeps files of people, and the bill questions if it bills them. Only the register answers the roll questions.
5. In `bootModule()`, its menu: a fold-out (`Menu::fold`) and its items (`Menu::add` with `MenuItem`s), each naming its page by route name and the route names it lights up on (`pattern: 'el.readings.*'`), with the ability it needs and, for a badge, a count closure.
6. Its parts of other modules' pages: `PageSlots::add` for the slots the register offers (`register.lot`, `register.lot.household`, `register.me.home` and the others listed in `docs/current-state.md`), and `MoveInChecks` if a move-in needs something of it first. The home page offers four slots, filled from the module's `Pages/HomeLines.php`: `home.actions` (a tile), `home.you.summary` (a summary block), `home.you.todo` (the viewer's own to-dos) and `home.roles` (a line, with a count, for each kind of job waiting for the viewer's roles).
7. The pages a leaving user may still reach (`LeavingUserPages::allow`); every other page is closed to them.
8. The exceptions that stop a page with a message (`StopPages::add`), such as its own "missing setting" exception.
9. Its nightly jobs, with `NightlyJobs::add($schedule, self::KEY, ...)` in `schedule()`, so they do not run while the module is off, and its commands in `consoleCommands()`.
10. Its web middleware, if any, appended through the HTTP kernel (`appendMiddlewareToGroup('web', ...)`), as `CoreServiceProvider` does.
11. Its demo seeder (`demoSeeder()`), which the skeleton names. Every seeder starts with `SeedGuard::refuseProduction()`.
12. Its technical limits (never business rules, which are policy settings) in `config/<key>.php`, which the base merges under the key, read as `config('<key>.<name>')`, as Register's `owner_lookups_per_day` is. The skeleton writes the file. `env()` is allowed there, since merged config is cached with the rest; keep an existing env variable's name when a key moves, because the servers' `.env` files use it.
13. Its own scripts, if htmx cannot do the job: `resources/ts/<entry>.ts`, a Vite entry of its own, loaded by the page that needs it with `@push('scripts') @vite('modules/<Name>/resources/ts/<entry>.ts') @endpush` (CLAUDE.md, "Front end").
14. Its listeners for the domain events of the modules below it (`Event::listen`, for example on `Modules\Register\Api\Events\PersonMovedOut`). A module never calls one above it; it announces its own changes as events (CLAUDE.md rule 17).

## Name things the way they will stay

Ability keys, setting keys, tables, commands, addresses and route names carry the module's code: `enter-el-readings`, `el.rate_per_kwh`, `el_readings`, `el:import-meters`, `/electricity/...` and `el.readings.show`. `CLAUDE.md`, "Persistent names", has the full rule, and `tests/Feature/Architecture/PersistentNamesTest.php` fails when a new name breaks it. A form the module shows on a register page through a page slot still posts to the module's own address. Every route has a name, and views, redirects and menus use it: `route('el.readings.show', $reading, false)` in a view (relative, as every page writes its links), `redirect()->route(...)` in a controller.

## Write the migrations

Make each with `sail artisan make:migration` in the module's `database/migrations/` and keep the timestamp it gets. All modules' migrations run in one list sorted by file name, so the timestamp is the order: a table the module points a foreign key at must be created by an earlier migration, and naming the table (`constrained('lots')`) lets `MigrationsTest` check that. Use `Schema::` and `DB::table()`, never a model or another class of the application, which may change after the migration is released. Once released, a migration is frozen (`CONTRIBUTING.md`).

Every module writes the shared columns the same way (#176):

- A contact who did something (`created_by`, `asked_by`, `checked_by` and the like) is `$table->foreignId('created_by')->nullable()->constrained('contacts');`, null when BMS itself did it. Leave out `nullable()` when there is always someone. Contacts are never deleted, so the key never stands in the way of a removal.
- A record that uses `RecordsAudit` is withdrawn, so its table has the three withdrawal columns, written exactly so:

  ```php
  $table->dateTime('withdrawn_at')->nullable();
  $table->foreignId('withdrawn_by')->nullable()->constrained('contacts');
  $table->string('withdrawal_reason', 255)->nullable();
  ```

A status is a `string`, never an `enum`, and its values are constants on the model. `AuditColumnsDeclaredTest` fails when a withdrawable model's table lacks a withdrawal column.

## Write the models

Every record the module adds uses `RecordsAudit` and is withdrawn, never edited or deleted. The model declares:

- `protected string $auditModule`, the module's key, which every audit entry records;
- `protected array $auditHidden` for values never written to the trail (tokens, hashes), and `$auditMasked` for those whose presence is written as `set` but whose value is not;
- `protected array $auditPersonal` for personal text (names, notes, reasons), which goes to a side table so it can be wiped when the person is removed, with `auditPersonOwner()` returning whose it is (null for a record that belongs to nobody, such as a lot or a project: its slots then have no owner, but the text is still kept out of the hashed entry). Every `withdrawal_reason` is personal;
- `protected array $auditSafe` for the other text columns that may go into the trail as they are: codes and names of things, never typed reasons, notes or labels. `AuditColumnsDeclaredTest` fails if a text column is in none of the four lists, and a safe text column must be added, with why it is safe, to its `REVIEWED_SAFE_TEXT` list.

Text someone typed that goes into an audit summary passes through `AuditTrail::freeText()` first. Save through model instances; bulk writes and saves with the events off throw.

## Check the shared tests

Some tests walk every route or every model, so they cover the new module without an edit, but they need to reach its records. They sit in `tests/Feature/Architecture/`, not in a module:

- `ChangeRoutesSweepTest.php` posts to every route that changes something as an auditor and as a log-in in no group, and expects each to refuse or change nothing. Give the module a `tests/Feature/SweepRecords.php` (class `Modules\<Name>\tests\Feature\SweepRecords`, implementing `Tests\Support\SweepFixtures`) that makes one record for each of its route parameters, so the walk reaches the controller instead of a 404; copy Work hours' one. The sweep finds it by itself and asks the modules in the order of `bootstrap/providers.php`, so the module can reuse a record of the register (a lot owner, say) instead of naming the parameter again.
- `AuditColumnsDeclaredTest` finds every audited model by itself.
- `ModulesTest` and `PersistentNamesTest` check the layers and the names.

Run the whole suite, `sail npm run typecheck` and `sail bin phpstan analyse` before the first commit, as for any change.
