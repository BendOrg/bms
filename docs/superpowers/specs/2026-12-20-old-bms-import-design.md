# Importing the old BMS

Design, 20 December 2026. Approved 20 December 2026, and built the same week (#398). Where the build settled something this design left open or changed it, the text below says so; how to run the import is in "Importing the old BMS" in `docs/operations.md`.

## What problem does this solve?

Bend has run its register and work hours since 2016 in the old BMS, a module for the Cmfive framework (`bms-old-main`, outside this repository). The rebuild design (`2026-12-03-bms-rebuild-design.md`, "Where does the data come from?") planned a clean start: the register typed in by hand in the last days of December, and no work hours imported. We have changed our minds on both. Typing in about 30 residents, their lots, owners and households is slow and easy to get wrong, and a resident who logs in to the new system and finds ten years of their hours gone will think something has broken.

So we import the old data once, into production's new, empty database, before go-live: people, lots, owners, households, who lived where and when, the old work categories, the old work periods and every work entry. After the import a resident logs in with their usual email (after choosing a new password through "Forgot your password?") and finds their hours where they expect them.

Electricity is not part of this. The old BMS has tables for meters and readings, but that part was never rolled out and holds no data; electricity starts new in the new system.

## Goals, non-goals and anti-goals

Goals:

1. One script on the developer's machine, `scripts/import-old-bms.sh`, does everything. Nobody types an artisan command by hand.
2. A check run reads the CSV files and lists every problem it finds, and writes nothing. The write run starts only after a check run with no problems.
3. Every imported row is saved through its model, so it gets an audit entry like any other change (rules 2, 9 and 10).
4. People who were active users of the old BMS can log in with their usual email after using "Forgot your password?".
5. Past work periods show their figures (owed, done, short) like any other period. Periods that the old BMS had closed are marked billed, so their hours cannot change. July to December 2026, which has not been billed yet, stays open for the Treasurer to bill in the new BMS.
6. The import can be tried as often as needed on a local copy.

Non-goals:

- Electricity (see above).
- Passwords. Old passwords are not carried over, in any form.
- Group memberships, convenors and roles. The old BMS had none; they are entered in the new system.
- Merging into a database that already holds register data. The import runs once, into an empty register.
- Tidying the data. The work categories in particular come across as they are, and Carsten tidies them in the new system afterwards.

Anti-goals, which would make it a failure even if the data arrived:

- Any mail. The import sends no invitation, no notification and no other mail, because it will be run several times before it is right, and residents must not get a message each time.
- Real personal data anywhere but a local copy and production. The CSV files are never committed, never put on staging, and the script removes them from the server when it is done (rule 5).
- A half-imported production database that looks complete. If a write run fails part way, the script says so plainly and says how to start again.

## What constraints does it work under?

The new BMS never deletes, and its audit trail is append-only, so an import cannot be undone by deleting what it wrote. A second run on top of the first would double everything. This is why the import refuses a register that already holds lots, occupancies or work entries, and why a failed run on production is repaired by rebuilding the database, which is possible only before go-live. Production is not set up yet (17 December 2026), so the first real run happens on a fresh database: `migrate`, then `bms:first-login`, then the policies entered and accepted, then the import.

Each audited save locks the trail's head row until its transaction commits (rule 14). Ten years of hours is several thousand entries, so the write run saves in transactions of a few hundred rows and nothing else on the site waits long. This also means the whole import is not one transaction: a failure part way leaves what was already committed.

The host accepts SSH only from allow-listed addresses, which includes the developer's machine (`docs/operations.md`). The server's command-line PHP for the import is `/usr/local/bin/php`, and the app root is `~/bms-production.bend.org.au`, with the live release under `current/`.

Staging holds made-up data only, so the import never runs there. (Changed on 28 December 2026: for a review the owner has ruled on, it may, with safeguards. See #430 and "Real data on staging for a review" in `docs/operations.md`, which take precedence over what this design says about staging.)

## Approaches

We considered three ways to build the importer.

The one we chose is a single artisan command, `bms:import <folder> --as=<email> --access-group=<key> [--check]`, which runs one importer per module in the order of the module layers. Core owns the command, the CSV reader and a list of importers, which modules fill from their service providers, the same way they fill Core's other registries. Core imports people; Register imports lots, owners, households and occupancies; Work hours imports the categories (as groups, projects and tasks), exemptions, periods and entries. Core knows each importer only as an entry in its list, so no lower module calls a higher one (rule 17). The old ids are matched to the new records in memory, during the one run, and handed from one importer to the next.

The second was four commands run by hand in order. Because each command would run on its own, the match between old ids and new records would need a table of its own. Its only gain is that one part could be run again alone, and that is of little use when a failed run means starting from an empty database anyway.

The third was an upload page for system admins. Several thousand audited saves in one web request would run into the shared host's time limit, and it would add screens for a job done once.

Writing the rows straight into the tables with SQL was never a candidate, because it skips the audit trail.

Carsten chose the first, and asked for it to be wrapped in a shell script so that no artisan command is typed by hand.

## What is exported from the old BMS?

The old BMS keeps its data in ten `bend_*` tables plus Cmfive's own `user` and `contact` tables. We export seven of them, one CSV file each, with a header row, comma-separated, fields quoted with double quotes where needed, and the word `NULL` for an empty value. The SQL for each lives in `scripts/old-bms-export/`, one file per CSV, so it can be pasted into phpMyAdmin or run with the `mysql` client. Every query leaves out rows with `is_deleted = 1`; the new system has no use for what the old one had thrown away, and keeping them would mean deciding what each meant.

1. `people.csv`, from Cmfive's `user` joined to `contact`: user id, first name, last name, email, phone numbers, whether the user is active, whether it is a group user (`is_group`) or deleted (`is_deleted`), and the last log-in date. Unlike the other files, this one does not leave out deleted users: it holds every user that is active or that any exported `bend_*` row refers to, because a resident who left years ago may have been deleted in Cmfive and still owns hours and stays (builder's call).
2. `lots.csv`, from `bend_lot`: id, lot number, number of households, and an empty `unit_entitlement` column, which Carsten fills in from the strata plan before importing. The old BMS never stored it, and the new `lots` table needs it.
3. `lot_owners.csv`, from `bend_lot_owner`: id, lot id, user id, start and end dates, the postal address fields and notes.
4. `households.csv`, from `bend_household`: id, lot id, street number, `is_chl`, `is_occupied`.
5. `occupants.csv`, from `bend_household_occupant`: id, household id, user id, start and end dates, `pays_electricity`, `does_workhours`.
6. `work_categories.csv`, from `bend_work_category`: id, parent id, title, description.
7. `work_periods.csv`, from `bend_work_period`: id, start, end, `is_closed`, `monthly_person_hours`, `sapphs_per_hour`.
8. `work_entries.csv`, from `bend_work_entry`: id, period id, user id, attributed user id, household id, date, hours, description, category id, creator id and the creation time.

The exact column names of Cmfive's `user` and `contact` tables are not in the old module's code, so the first step of building this is to read them from the old database (`SHOW CREATE TABLE user; SHOW CREATE TABLE contact;`) and write the people query against what is there.

## How do the old records become new ones?

### People

Each row of `people.csv` becomes a contact. If a contact with the same email (compared in lower case) already exists, such as the system admin made by `bms:first-login`, the importer uses that contact and fills in only the fields it has blank, so nobody is duplicated and nobody's details are overwritten.

An active old user with an email who lives on or owns a lot on the day of the import gets `login = user` and no password. That is all "Forgot your password?" needs: it looks for a working log-in by email (`Modules\Core\Logins\WorkingLogin`), and sends the link to choose a password. Nobody is invited, and `invited_at` stays empty. Everyone else gets `login = none`, and a system admin can give them a log-in later. We leave out former residents on purpose (builder's call): the nightly `register:leavers` job would otherwise turn each of them into a leaving user on the first night and switch them off in the same run (`modules/Register/Console/Leavers.php`), with an audit entry each.

A log-in with no access group can do almost nothing; recording hours, for one, needs `record-own-hours`, which only membership of an access group gives. So every imported log-in joins one access group, named by the person running the import (`--access-group=<key>`, which the script asks for), and Carsten moves people into other groups later in the new system. The system admin running the import is the one exception: they are never added, even when they are also a resident in `people.csv`, because nobody changes their own group memberships (rule 8). Rule 8 keeps the code from naming a group itself, so the key comes from the person running the import, never from the code. The starter group `residents` is the one intended. The check run reports a key that names no current access group as a problem.

A deleted old user becomes a contact with no log-in. A group user is left out (owner's ruling, 20 December 2026): the old BMS had no organisations, and its group users were access groups, so none becomes a contact. The check lists each one as a warning, and any row of another file that names a group user is a problem. A person never reuses an organisation's contact that is already in the database, even when the two share an email: the matching by email above is between people only, since an organisation's contact cannot be given a log-in.

An owner's postal address from `lot_owners.csv` goes into the contact's `address` when the contact has none; their notes are added to the contact's notes.

Two old users with the same email would break the unique log-in email, so the check run reports them, and they must be fixed in the CSV before the write run.

### Lots, owners and households

A lot keeps its number (`lot_no`), its number of households (`households_count`, from `occupancy`) and the unit entitlement from the added column. A blank unit entitlement is imported as 0 and set on the lot page afterwards (owner's ruling, 20 December 2026); the check run counts them in one warning.

An owner becomes a `lot_owners` row with `owned_from` and `owned_to` from the old dates. On each lot, the owner who has owned it longest among the current owners is marked "receives invoice"; the check run lists every lot with more than one current owner, so Carsten can check that choice in the new system afterwards. An owner with no start date is a problem.

A household becomes a `households` row with the street number as its label. `pays_electricity` and `does_work_hours` keep their defaults (true): the old BMS set these per occupant, not per household. `is_chl` and `is_occupied` have no place in the new schema. `is_occupied` follows from the occupancies; whoever owns the lots of the households marked `is_chl` today, and never lived on a lot, comes in as an organisation with no log-in, and the work hours import records its work hours deal from the first day of the earliest period, before it marks periods billed (owner's ruling, 1 January 2027, #449). Where nobody fits, the check run lists the household, to be set up by hand. Whoever owns another lot today, never lived on one and has no last name comes in as an organisation too, without a deal (#451).

### Who lived where

Each old occupant becomes an occupancy with `moved_in` and `moved_out` from the old dates. The new system needs a role, which the old one never had: an occupant who owned the household's lot on their move-in day becomes `owner`, everyone else `tenant`. An occupant with no start date is a problem.

The old `does_workhours = 0` (most often a child) has no column in the new system, which handles it with an exemption. So each such occupant also gets an exemption of share 1 for the days of that stay, with the decision reference "Old BMS". The old `pays_electricity` is not imported; electricity starts new.

### Work categories

In the new system a focus group sits under the Coordination Committee (`modules/Groups/Tree/GroupTree.php`), and a fresh database has no committee. So the importer adds one, named "Coordination Committee", when none exists, and the check run says it will (builder's call). Groups are added through the Groups module's API, `Modules\Groups\Api\Groups::add()`, which was added for the import and hands the work to `GroupTree`, so the usual rules about where a group may sit apply.

The old categories form a tree of any depth, and they map onto the new one by depth: a top-level category becomes a focus group, its children teams, their children projects, and the level below that tasks. A category deeper than that becomes a task under the nearest project, named with its path ("Fences / North side"). An existing group with the same name under the same parent is used instead of a new one, so groups set up by hand before the import are kept.

A top-level category with the committee's own name ("Coordination Committee", compared as the groups tree compares names) is the Coordination Committee itself, not a focus group of that name under it (owner's ruling, 20 December 2026). Its children become teams directly under the committee, which the tree allows. The committee holds no projects, so what was filed on that category itself goes to a team "General" under the committee, with its "General" project. The check run says so in a warning.

Hours in the new system always sit on a task, but the old BMS filed nothing that deep: in the export of December 2026 every entry is on a group or a project, or has no category. So the entry's description becomes a finished task, and the hours go on it (owner's ruling, 1 January 2027, [#442](https://github.com/BendOrg/bms/issues/442); until then every one of them went to a task called "General"). The task sits in the project the entry was filed under. Where the category is a group, the importer adds a project called "General", and an entry with no category at all (257 of them, 647 hours) goes to a focus group called "Uncategorised", project "General", so its hours still count (owner's ruling, 20 December 2026).

Entries with the same words in the same project share one task, whatever the case, the spacing or the end punctuation (builder's call: one place has the same words 118 times). A description with no letter or digit in it, or none at all, goes on a task "No description". A name is cut at the 160 characters it holds, and the check run counts those. The December 2026 export makes about 6,100 tasks this way. Each is closed, so it takes no new hours and is in no list people pick from, and approved by the person running the import, so the report of work on tasks nobody approved starts empty. It is added by the person whose hours came first, since the words are theirs: the audit trail keeps a task's name with that person and drops it when their data is removed.

An entry filed on a category that is itself a task goes on that task, which stays listed. No project is marked completed, so people can add new tasks to them; after an import of the December 2026 export there is no open task yet.

Carsten tidies the result in the new system.

### Work periods

The new system works out its periods from the Work Contributions Policy (`wh.period_months`, `wh.period_starts`), from the first version's "in effect from" date. The old periods were entered by hand, and nobody has looked at the real rows yet, so they may not all follow the half-year pattern (a short first period in 2016, say). An old period that is not exactly one new period is a warning, not a problem: its entries count in the new periods that hold their dates, like every entry, and a new period is marked billed only if every old period that overlaps it was closed (builder's call, to be checked against the real rows on the first local run). It also reports when the first version starts after the earliest old period, since entries before it would fall in no period; the fix is to give the first version an earlier "in effect from" date.

Past periods are worked out by the engine like any other, with the settings of the version in force. If an old period's `monthly_person_hours × wh.period_months` differs from `wh.hours_per_period`, the check run reports it, because that period's figures will differ from what the old BMS showed. That is a warning, not a problem: Carsten has accepted that past figures are recalculated, since the periods were billed long ago and hours do not carry from one period to the next (`wh.carry_over` set to `none`).

`BilledPeriods::mark` refuses a period whose billing is switched off (`wh.billing_on`), so the check run reports it as a problem when a closed old period falls under a version with billing off.

After the entries are in, each new period covered by closed old periods, as above, is marked billed through the same code as the "Mark billed" button (`Modules\WorkHours\Obligations\BilledPeriods::mark`), by the person running the import. The mark stores the period's shortfall lines as the new engine works them out, and from then on nothing in work hours can change that period. July to December 2026 is not closed in the old BMS, so it stays open.

### Work entries

Each old entry becomes a `wh_entries` row. The old `user_id` is the worker, `attributed_user_id` the person credited (the worker, when it is empty, as in entries made before May 2016), `creator_id` the person who entered it (the person running the import, when that user was not imported), `d_date` the work date, `hours` the hours and `description` the note. The old `bend_household_id` is not needed: the new system finds the household from the occupancies. An entry counts in the period that holds its work date, as every entry in the new system does, and `count_in_period` stays empty. The old BMS could file an entry under a period that does not hold its date (it kept the previous period when the right one was closed), so the check run counts those entries as a warning; their hours move to the period of their date, before any period is marked billed (builder's call). The note is kept although the task has the same words, so that moving the entry to another task loses nothing; the pages leave out a note that only repeats the name of its task. A description longer than the 255 characters of the note is cut, and the check run counts them.

The rules that guard entries made through the web, such as the recording window and the billed-period lock, do not apply to the import; it saves the entries directly through the model, before any period is marked billed.

## How does a run go?

The check run reads every CSV, matches every old id it needs, and prints two lists: problems, which stop a write run, and warnings, which do not. It writes nothing, not even an audit entry. Problems are:

1. a missing or unreadable file, or a missing column;
2. a unit entitlement that is negative (a blank one is imported as 0);
3. a reference to an id that is not in its file;
4. two people with one email;
5. an occupant or owner without a start date;
6. an entry before the first policy version;
7. a closed old period under a version with billing off;
8. an access-group key that names no current access group;
9. a register that is not empty;
10. an environment that is not `local` or `production` (the test suite's `testing` aside);
11. any value that would otherwise stop the write part way, so that a write that starts also finishes: a date that is not a date, an end before its start, a lot or street number too long for its column, a unit entitlement that is not a number or too large, hours that are not a number or more than an entry holds, and a period to be marked billed that has not ended yet.

Warnings are: lots with several current owners, organisations made from the owners of `is_chl` households and the `is_chl` households without one, group users left out, lots with no unit entitlement, old periods that are not one new period, periods whose hours differ from the policy, entries filed under a period that does not hold their date, entries with no date (left out, owner's ruling, 20 December 2026), cut notes, cut task names, and a Coordination Committee about to be added.

The write run first does the whole check again and stops if it finds a problem. Then it runs as the system admin named by `--as`, so every audit entry names them, with mail switched to the array mailer for the length of the run, so nothing can be sent even by a listener. Each importer saves in transactions of a few hundred rows. Each row's audit entry has the model's usual summary, since each model writes its own (`AuditsChanges`) and changing that for one job is not worth it; the importer adds one audit entry of its own at the start and one at the end of the run, naming the person running it and the counts (builder's call). At the end it prints what it made: so many people, lots, entries, and the periods it marked billed.

If a write run stops part way, the command says that the database now holds part of the import and has to be rebuilt before trying again.

## What does the script do?

`scripts/import-old-bms.sh` runs on the developer's machine and wraps every step. It never goes to the server itself: `scripts/` stays out of the release.

Carsten tests the import locally first and looks through the result in the browser before going near the server, because a local run takes a minute and a run on the server is a much longer round trip. A local run starts from a database that holds only what the import needs, and none of the seven made-up log-ins or the demo data, so what he sees after the import is the old data and nothing else.

`scripts/import-old-bms.sh local <csv-folder> --fresh` does this in five steps:

1. It copies the CSVs into `storage/app/private/import/`, which git ignores.
2. It rebuilds the local database with `migrate:fresh` (no `--seed`).
3. It runs the preparation seeder, `Modules\WorkHours\Seeders\ImportPreparationSeeder`, which refuses production like every seeder. It lives in Work hours, not Core as first written here, because it names Work hours settings, which Core may not. The seeder adds the system admin who will run the import, the `residents` access group (no other), and an accepted first version of each settings policy (BMS Application and Work Contributions), in effect from the start of the earliest period in `storage/app/private/import/work_periods.csv`, with `wh.carry_over` set to `none`, `wh.household_offset` set to `yes` (one adult's extra hours cover another's shortfall in the same household, owner's ruling of 20 December 2026), and the other values as `PolicySeeding` seeds them today. Since 1 January 2027 the Work Contributions Policy gets a later version from each period in which the old BMS's `sapphs_per_hour` changed, and organisations pay for all hours in every version (#449). The admin's email, first name and last name come from the local `.env` (`IMPORT_ADMIN_EMAIL`, `IMPORT_ADMIN_FIRST_NAME`, `IMPORT_ADMIN_LAST_NAME`, read through `config/bms.php`), so no real name or address is committed, and the admin's password is the local `SEED_PASSWORD`, so they can log in at once without a mail. A missing value stops the seeder with a message naming it.
4. It runs the check as that admin, with the access group given as `--access-group <key>`, or asked for when it is not given (`residents` is the one meant).
5. If the check found no problems, it asks whether to write, and writes.

Without `--fresh` the script skips steps 2 and 3 and runs on the local database as it is, which the import refuses unless its register is empty. Because the admin's email is likely also in `people.csv`, the importer finds the existing contact by email, as described under "People", and fills in only the blanks.

On production the same starting point is made by hand, once: `bms:first-login` for the system admin, the two policies entered and accepted in the browser (the Work Contributions version in effect from the start of the earliest old period, `wh.carry_over` set to `none`), and the `residents` access group in place. The production form has no `--fresh` and refuses it: production's database is never rebuilt by the script.

Both forms ask for the access group that imported log-ins join, or take it as `--access-group <key>`.

For production, `scripts/import-old-bms.sh production <csv-folder> --as <email>` first checks that the app root's `.env` says `APP_ENV=production` (added during the build, so that a wrong host or path can never put the files on another site), then copies the CSVs over SSH into a new folder under the shared `storage/` on the server, readable only by the account, runs the check there with the server's PHP and the live release (`/usr/local/bin/php current/artisan …`, from the app root; the script first checks that this PHP reports version 8.3, and `BMS_PRODUCTION_PHP` overrides the path), shows the result, asks whether to write, writes, and removes the folder whatever happened. The SSH host comes from an environment variable on the developer's machine (`BMS_PRODUCTION_SSH`), so no host name or user is committed. The script refuses `staging` and any target it does not know.

## What is left to the builder

- Reading the real columns of Cmfive's `user` and `contact` and writing the people query.
- How the CSV files are made from the old database: through phpMyAdmin's CSV export of each query, or with a second script that runs the SQL files with the `mysql` client and writes the CSVs. This depends on where the old database is and how we can reach it.
- Where Core's importer list lives and what the interface of an importer looks like, following the existing registries.
- How the Work hours importer creates groups: through the Groups module's API, which a higher module may call.
- Tests, with a made-up set of CSV files in the shape of the real ones, kept under the module's `tests/` folder.
- Updating "Where does the data come from?" in the rebuild design and adding a line to `docs/decisions.md`.
