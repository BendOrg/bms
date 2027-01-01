# BMS: Bend Management System

BMS is the web application the residents of the Bend eco neighbourhood use to run their organisation: the resident roll, work hours, electricity, budgets and finance. This is a rebuild (Project Phoenix) of a rough prototype. Read the design before large work: `docs/superpowers/specs/2026-12-03-bms-rebuild-design.md`. Hosting facts and the operations runbook are in `docs/operations.md`.

`For Carsten/prototype/` is reference only. Its README and behaviour are the specification for M1. Never copy its code and never edit anything under `For Carsten/`.

## Stack

- PHP 8.5 (host runs 8.5.14), Laravel 13, MariaDB 11.4 (host runs 11.4.14).
- Pest for tests. Tests run against the MariaDB `testing` database (see `phpunit.xml`).
- Vite, Tailwind 4, TypeScript (strict) in `resources/ts/` and `modules/<Name>/resources/ts/`, htmx 2.
- Base layout: `resources/views/layouts/app.blade.php`; pages use `@yield('content')`. `resources/ts/app.ts` adds the CSRF header to htmx requests.
- Local environment is Laravel Sail (Docker). Composer and Node are not needed on the host.

## Commands

Run everything through Sail. `sail` below means `./vendor/bin/sail` (or a shell alias for it, as the README tip says).

- `scripts/start.sh` starts everything: the stack, then Vite in the foreground (Ctrl-C stops Vite only). It moves mailpit's dashboard off 8025 if that port is taken.
- `./vendor/bin/sail up -d` starts the stack; `sail down` stops it.
- `sail pest` runs the tests. Feature tests that render `@vite` need `sail npm run build` first (they need the manifest).
- `sail npm run dev` runs Vite; `sail npm run build` builds assets.
- `sail pest --testsuite=Browser` opens a few pages in a real browser (Playwright) and checks them with axe; the plain `sail pest` leaves it out. It needs `sail npx playwright install chromium` once (and `sail npm run build`). CI runs it in its own job; PHP coverage runs weekly and on `main` (`coverage` workflow, number in the job summary).
- `sail npm run typecheck` runs the TypeScript check. It must pass before you commit.
- `sail npm run lint` runs ESLint and Prettier on `resources/ts/` (`sail npm run format` fixes the formatting); `sail npm test` runs the Vitest front-end tests. CI runs both.
- `sail bin pint --dirty` formats the PHP files you changed; CI checks every PHP file with `pint --test`.
- `sail bin phpstan analyse` runs Larastan (`phpstan.neon`). New code must pass; old findings sit in `phpstan-baseline.neon`, which may shrink but never grow. A module's `database/migrations` folder must be listed in `phpstan.neon`.
- `sail artisan migrate:fresh --seed` rebuilds the local database with the seven starter access groups, seven made-up log-ins (`<group-key>@example.test`, one in each group; Finance Team's is also a system admin), and an accepted first version of the two settings policies (BMS Application, Work Contributions), in effect from 1 July 2016.
- `sail artisan db:seed --class=DemoSeeder` adds the made-up groups tree (the Coordination Committee with its seats, the focus groups and their teams), contacts, register and work hours on top.

## Workflow

- Work comes from GitHub issues on `BendOrg/bms` (board: Project "BMS"). Pick a phase issue and its sub-issues. Milestones: M1 Go-live 2027-01-01, M2 Budget season 2027-03-01, M3 Full system 2027-05-01.
- `main` is production (bms.bend.org.au). `develop` is staging (phoenix.bend.org.au). Never push to `main`. Never push directly to `develop`.
- Branch from `develop`: `feature/<issue>-<short-name>`, for example `feature/1-foundation`.
- Every commit message names the sub-issue it works on (`#123`).
- One pull request per phase into `develop`, using `.github/pull_request_template.md`. It closes the parent issue and its sub-issues. The other developer reviews it.
- A release is a pull request from `develop` into `main`.
- Labels: `module:*`, `type:*`, `needs-spec`, `stretch`. Issues marked `needs-spec` wait for a specification: do not guess, ask.
- `scripts/github-setup.sh` creates labels, milestones and the board. It is idempotent.
- Run the tests and the typecheck before every commit. Do not commit with failing tests.

## Rules every module follows

1. **No rule values in code.** Hours owed, rates, pay-by days, approval limits and the like are settings in a policy version. A version holds every setting of its policy, is reviewed by a second person, and records its dates (adopted, accepted, in effect from) and the decision behind it. Only a policy's first version may start in the past. A missing setting stops with a clear message; never fall back to a default.
2. **Every change writes an audit entry.** The audit trail is append-only. Each entry carries a SHA-256 fingerprint of itself and the previous entry. Updating or deleting an entry throws.
3. **Never delete.** Withdraw a record with a reason instead.
4. **No database triggers**, anywhere. Shared hosting may not allow them. The application keeps the trail unchangeable.
5. **Staging holds made-up data only**, and seeders generate it. The one exception is a review the owner has ruled on, with the old BMS's data, through `scripts/import-old-bms.sh staging` and its safeguards, wiped when the review ends (#430, `docs/operations.md`). Never put real personal data on any other test site, or in a commit.
6. **Secrets.** Never commit `.env` or credentials. Deployment (FTP) secrets live only in GitHub environment secrets.
7. **Residents never see accounting detail** such as Xero account codes.
8. **Access.** Code checks abilities only and never names an access group. Only a system admin sets the log-in flag (the leavers job may set `leaving_user`, and a confirmed data removal ends the log-in as BMS). Nobody changes their own log-in or access-group memberships. A system admin may view BMS as one access group (#469), which only takes rights away: ask `actsAsSystemAdmin()` about whoever is acting, and `isSystemAdmin()` only for what a contact's log-in is. Anyone who takes part joins any focus group or team at once, with no approval (#460): approval belongs to money and to what the Act asks for. The auditor reads and never changes: the Auditors group holds no ability that changes anything.
9. **Save audited models through model instances.** A bulk `query()->update()` skips the audit trail, so an audited model's query refuses bulk writes, and a save with the events off (`saveQuietly`, `withoutEvents`) throws (`RefusesBulkWrites`). Raw `DB::table()` writes are for the few files listed in `tests/Unit/Architecture/RulesTest.php`.
10. **Every record a module adds uses `RecordsAudit` and is withdrawn**, never edited or deleted, unless a ruling says otherwise.
11. **Seeders live in `modules/<Name>/Seeders/`** (namespace `Modules\<Name>\Seeders`), and every seeder refuses production.
12. **Never call `env()` outside `config/` files** (the app's, or a module's `config/<key>.php`). The server caches config, and `env()` then returns nothing.
13. **Never run DDL in a test** (`Schema::create` and the like). MariaDB commits the test's transaction when it does. The one exception is `Schema::create(...)->temporary()`, which does not commit.
14. **Keep audited transactions short.** Every audited save locks the trail's one head row until the outermost transaction commits, so every other audited write on the site (log-ins included) waits meanwhile. Lock the business rows you need before the first audited save, keep files, mail and outside calls out of the transaction, and cut a batch (an import, a billing run) into transactions of a few hundred rows. A transaction that writes several audited rows and does nothing outside the database may retry a deadlock: `DB::transaction($work, 3)` (#170).
15. **Released migrations are frozen.** Once a migration is listed in `tests/Support/released-migrations.sha256`, never edit, move or remove it: production will not run it again. Only a ruling retires one (`tests/Support/retired-migrations.txt`, #323). Change the schema with a new migration, and append its line to the list in the pull request that adds it; a test fails while a migration is unlisted (`CONTRIBUTING.md`).
16. **Migrations run in timestamp order across all modules.** Laravel sorts every module's migrations together by file name. Make each with `sail artisan make:migration` and keep its real timestamp: never hand-number one, and never date it earlier than the newest existing file. A foreign key to another module's table sorts after the migration that creates it by timestamp, not by name; name the table (`constrained('lots')`). Migrations use the schema builder and `DB::table()` with the values written out, never a model or a module's class, which may change later; the one exception is `AddSettingToVersions`, which brings a new setting into the existing versions. `tests/Unit/Architecture/MigrationsTest.php` checks this (#138).
17. **A lower module never calls a higher one; it announces.** Core, then Groups, then Register, then Work hours. A change another module may care about is a domain event (`Modules\Core\Events`, `Modules\Register\Api\Events`), dispatched right after the audited save inside its transaction; the listening module registers its listener in its own provider. Listeners run synchronously, so a listener that throws undoes the change; one that sends mail or calls out does that work in `DB::afterCommit()` (#139).

## Code layout

Each module keeps its models, controllers, views, migrations and tests together, so people on different modules rarely touch the same files. Each module lives in `modules/<Name>/` (namespace `Modules\<Name>\`, views used as `<key>::view`) and has one service provider, `<Name>ServiceProvider.php`, registered in `bootstrap/providers.php`; it extends `Modules\Core\Modules\ModuleServiceProvider`, which loads the module's config, migrations, views, components and routes (behind `module:<key>` when it can be switched off) and fills Core's registries from its methods. Never copy `CoreServiceProvider`. Start a new module with `sail artisan bms:make-module <Name> <code>` and follow `docs/adding-a-module.md`. A module uses these folders, each only once it has something to put there:

- `Access/<Name>Abilities.php`: its abilities and the Gates on its records. Authorisation lives here, not in `Policies`.
- `Settings/<Name>Settings.php`: the definitions of its settings. `Privacy/<Name>PersonalData.php`: what it holds about a person.
- `Models`, `database/migrations`, `database/factories`, `Seeders`, `config/<key>.php` (its technical limits, merged under the key).
- `Http/Controllers`, `Http/Requests` (validation rules), `Http/Middleware`, `routes/web.php` (and `routes/open.php`), `resources/views`, `Console` (commands and nightly jobs), `Mail`.
- One folder per part of its domain for the rules and services the controllers call, named for what it holds (`WorkHours/Obligations`, `WorkHours/Tasks`, `Register/Occupancy`, `Groups/Members`), never after the module itself. `Reports` for its reports; `Pages` for what a page needs besides its controller (view composers, page builders).
- `Api` (with `Api/Events`) for what it offers the modules above it, and a folder named after a lower module for its parts of that module's pages (`WorkHours/Register`).
- `tests/{Unit,Feature}`.

Core also keeps the shared parts every module uses: `Audit`, `Logins`, `TwoStep`, `Security`, `Policies` (BMS policies and their versions, not Laravel authorisation), `Modules`, `Pages`, `Events`, `Schema`, `Values` and `Support`. Do not invent a second layout.

## Persistent names

Ability keys, setting keys and tables sit in production rows and the audit trail; commands, addresses and route names sit in the crontab, bookmarks and links. None is renamed once released. Each module has a key (its folder name in lower case: `workhours`) and a short code declared in its `ModuleDefinition` (`code: 'wh'`; the code of Core, Groups and Register is their key). Core, Groups and Register are the base modules, always on: they own the shared nouns (contacts, groups, lots, `/me`, `/groups`, `/register`) and need no prefix but their own; every later module carries its code. `tests/Feature/Architecture/PersistentNamesTest.php` checks this, with today's older names listed as exceptions (#141).

- **Ability keys:** `<verb>-<code>-<noun>`, such as `view-wh-periods`.
- **Setting keys:** `<code>.<snake_case_name>`, such as `wh.rate_per_hour`, declared with the module's key.
- **Tables:** `<code>_<plural_noun>`, such as `wh_entries`.
- **Commands:** `<code>:<name>`, such as `wh:mint-periods`; Core's site-wide commands use `bms:`.
- **Addresses:** under `/<kebab-case module name>/`, such as `/work-hours/periods`, including a module's forms shown on another module's page through a page slot.
- **Route names:** `<code>.<name>`, such as `wh.periods.show` or `register.lots.show`. Every route has one. Views use `route('<name>', $parameters, false)`, controllers `redirect()->route(...)`, and menu items name their route and match route names (#223).

## Front end

- Blade plus htmx first. Add TypeScript only for what htmx cannot do (for example the meter reading form with its plausibility check).
- TypeScript only. No plain JavaScript files. Shared scripts live in `resources/ts/` and load on every page through `app.ts`. A module's own scripts live in `modules/<Name>/resources/ts/`: each `.ts` file directly in that folder is a Vite entry of its own, which a page loads with `@push('scripts') @vite('modules/<Name>/resources/ts/<entry>.ts') @endpush` (the layout has `@stack('scripts')`); helpers an entry imports go in a subfolder. The typecheck, ESLint, Prettier and Vitest cover both places (#145).
- Blade components: shared ones in `resources/views/components/` (`<x-name>`), a module's own in `modules/<Name>/resources/views/components/` (`<x-<key>::name>`, registered by `ModuleServiceProvider`). Prefer a component with props to an `@include` partial for UI a module repeats. `/styleguide` (not on production; system admins) shows every shared component in each variant: add a new component or variant there too (`StyleguideTest` checks).
- A form that a page would repeat (one per row, card or project: a reason to decline, a task to add, a note to withdraw) sits behind a button, in a pop-up (`<x-dialog ... button>`). The page shows the buttons only, never the same fields over and over. The form sends `dialog` so a refused save opens its pop-up again (#384). Every pop-up opens from a button, never a link, and in a row of buttons Withdraw always comes last (#385). A form that adds something to a section (a group, a member, a role, an exemption) is no exception: it is a button at the top of that section, opening its form in a pop-up (#393). Only a filter or search over the page stays inline.
- A link that works as a menu item or an action is a button: a way back or on (`<x-back-link>`, `<x-next-link>`, which draw buttons), a page's other views, "Open all", "Print a sheet", "Forgot your password?". Use `<x-button variant="secondary" size="sm" href=...>`. A link stays a link only inside a sentence or where it names a record (a person, a lot, a task in a table) (#417). A heading that carries a period puts it on its own line: `<x-page-heading :sub="$period->label()">`.
- Tailwind only for styling. No custom CSS files beyond the Tailwind entry point.
- The server never runs Node: GitHub Actions builds the assets.

## Accounting

BMS keeps the detailed budget. Xero (from 1 May 2027) has about 35 top-level accounts; each budget line maps to exactly one Xero account, and many lines share one. Until then Bend uses MYOB, and BMS produces CSV files only. There is no Xero connection before M3.

## Working style

- Keep tickets small: finish a sub-issue in a sitting or two, and check its acceptance criteria.
- Write tests first for rules and calculations. The prototype's checks become our tests.
- If the spec and the prototype disagree, the spec wins; if you cannot tell, ask.
