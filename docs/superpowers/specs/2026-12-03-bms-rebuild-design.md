# BMS rebuild (Project Phoenix): design

Where this stands (20 December 2026): Built in parts. The eight access levels below were replaced by access groups (`2026-12-13-access-groups-design.md`), and the separate log-ins and people by contacts (`2026-12-07-contacts-design.md`). The register and the work hours are now imported from the old BMS instead of typed in and started clean ("Where does the data come from?", `2026-12-20-old-bms-import-design.md`). The goals, milestones and rules still hold. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

Status: draft for review, 3 December 2026.

## What are we building, and why?

The Bend Management System (BMS) is the web application the residents of the Bend eco neighbourhood will use to run their organisation: who lives where, work hours, electricity, budgets, finances and reporting. A first prototype was built on 2 December 2026 in plain PHP with no framework. It shows what the system has to do in several areas and has been checked carefully in some of them (the electricity calculation matches the treasurer's Python program to the cent), but it is a rough early draft and does not describe the full future system.

We are now building the BMS again from scratch, on a stack the team can maintain, and with a way of working that lets several people, each with their own Claude account, work on it at the same time without getting in each other's way. The prototype stays in the repository under `For Carsten/` as reference material. Nothing is copied from it without being rewritten in the new structure, but where it has worked out a rule or a calculation, we use it as the specification.

The design has to get three dated releases out:

1. **1 January 2027, go-live.** The portal framework, the resident roll, work hours (recording, administration and the work hours reports), electricity readings and electricity invoicing. Invoicing produces files for the finance team; there is no connection to Xero yet.
2. **1 March 2027, budget season.** The system is ready for focus groups to enter the budget for the next financial year.
3. **1 May 2027, the whole system.** Everything else, including full integration with Xero through its API for invoices, payments and reimbursements.

## Goals, non-goals and anti-goals

The goals are the three releases above, each usable by residents on the day, and a codebase several people can work on in parallel from the start.

For 1 January we replicate what the prototype does in the areas listed, and nothing more. Later milestones are planned from the documents that are still being added to the repository, not from the prototype; where the prototype has nothing (Xero API, reimbursements, the treasury calendar, the document repository) the tickets say so and wait for a specification.

Some things would make the project fail even if the software technically worked:

1. Rules written into the code. Hours owed, rates, pay-by days, who approves what: all of these are dated policy settings that the organisation changes by decision, as in the prototype.
2. Deleting or changing records. Wrong entries are withdrawn with a reason, and the audit trail can't be changed after the fact.
3. Residents seeing accounting detail they don't need, such as Xero account codes.
4. Missing 1 January because the foundation took too long. Everything else is built on it, so it gets the first week and the most attention.

## Constraints

The BMS runs on Bend's shared cPanel hosting with MariaDB 11.4 and PHP 8.3. We have shell (SSH) access to the cPanel account, but only from known IP addresses, so the deploy workflow can't use it. Files go up by FTP, and a cron job on the server runs the commands a deploy needs. The FTP host and credentials live in GitHub secrets and nowhere else.

The web server's document root has to point at Laravel's `public/` folder. If it points at the project root, the `.env` file and the `vendor/` folder can be read from the web. On cPanel this is a setting on the domain or subdomain.

The prototype relies on database triggers to make the audit trail impossible to change. We can't count on shared hosting to let us create triggers, so the design doesn't use them at all (see the audit trail below).

The team is two volunteers who will work through Christmas. One developer builds the system, with Claude; the other reviews each phase and suggests improvements. Other people may join later with their own Claude accounts, so the conventions have to be written down from the start, but nothing in M1 depends on two people building in parallel. Tickets are small enough to finish in a sitting or two, and each says clearly what "done" means.

Bend stays on MYOB until the cut-over to Xero on 1 May 2027. Until then the BMS produces plain CSV files, which the finance team enters into MYOB.

## Where does the data come from?

We first planned a clean start on 1 January 2027: with about 30 residents, the register would be typed in by hand on production in the last days of December, and no hours would be imported. On 20 December 2026 we changed our minds on both (`2026-12-20-old-bms-import-design.md`). Typing in the residents, their lots, owners and households is slow and easy to get wrong, and a resident who finds ten years of their hours gone will think something has broken. So before go-live we import, once, the people, lots, owners, households, who lived where and when, the old work categories, the old periods and every work entry from the old BMS, with one script that runs on the developer's machine. The register's entry screens are still a must-have for go-live, for every change after the import.

The periods the old BMS had closed come across marked billed. July to December 2026 comes across open, with its entries, and the Treasurer bills it in the new BMS.

Electricity starts from one last reading per meter (about a dozen meters) and any credit each household carries, both entered by hand. The first quarter calculated and billed from the BMS is the one read in early 2027.

For M2, we want to import the FY26 budget, so focus groups can work on the FY27 budget from known numbers. This needs a sample of whatever the FY26 budget is kept in now, before February.

## Approaches we considered

We looked at three ways to organise the work into milestones and tickets.

The first, which we chose, organises the work in phases that follow the real dependencies between modules. Nearly everything reads the resident roll and the policy settings, and the roll needs log-ins and access levels, so those come first; modules that only depend on that shared base can then be built in parallel by different people. The dated releases sit on top of this as milestones.

The second gives each module its own milestone. It is simpler to set up but hides the order work has to happen in, and someone could start on electricity before log-ins exist.

The third uses fixed two-week sprints. That suits a team that meets regularly, but it adds ceremony for volunteers who work when they can.

## Technology

1. PHP 8 and Laravel, at the latest release that runs on the PHP version the cPanel host offers.
2. MySQL. Migrations are Laravel migrations; the prototype's SQL files are reference only.
3. Server-rendered pages with Blade templates. htmx makes parts of a page update without a full reload, so most screens need no client-side state.
4. Tailwind CSS for all styling.
5. TypeScript for every piece of dynamic front end that htmx doesn't cover (the meter reading form with its plausibility check, for example). No plain JavaScript files.
6. Vite, Laravel's standard asset build, compiles the Tailwind CSS and the TypeScript. The build runs in GitHub Actions, so the server never needs Node.
7. Docker for local development, so every developer and every developer's Claude runs the same PHP, MySQL and Node versions.

## How code gets to the server

We use two long-lived branches. `main` is what runs in production. `develop` is where finished work is collected, and it deploys to a staging subdomain so the finance team and others can try things before they go live.

The host only accepts SSH connections from known IP addresses, so GitHub's servers can't log in to run commands. FTP works from anywhere, so the workflow talks to the server through FTP alone, and a cron job on the server does the work that needs a shell. The cron job runs every minute and only acts when it finds a request file in a `deploy-queue/` folder next to the app.

A GitHub Actions workflow runs on every push to either branch:

1. Install PHP dependencies without development packages, build the front-end assets with Vite, and run the tests. A failing test stops the deploy.
2. Pack the whole release (the app, its `vendor/` folder and the built assets) into one compressed archive with a SHA-256 checksum, and upload both to `deploy-queue/` over FTPS, taking host, user and password from GitHub secrets (separate secrets for staging and production).
3. Upload a "deploy" request. On its next run the cron job checks the archive against its checksum, unpacks it into its own folder under `releases/`, and links in the shared `.env` and `storage/`. Only then does it put the site into maintenance mode, switch the `current` link to the new release, run `php artisan migrate --force`, rebuild Laravel's caches and take the site out of maintenance. It writes back "done", or "failed" with the tail of its log.
4. Check the live site with a smoke test.

We first uploaded changed files one by one, but the first deploy has to send about ten thousand files in `vendor/`, and the FTP server closed the connection after 39 minutes. One archive goes up in a minute or so. It also makes each deploy atomic: residents see either the old release or the new one, never a mixture, and the site is only in maintenance for the few seconds the switch and the migrations take.

The document root, `public/`, is a link to `current/public`, and the last three releases stay on the server, so going back to the previous release means switching one link (as long as no migration needs undoing). If the archive is damaged or doesn't unpack, nothing has changed on the live site. If a migration fails, the site stays in maintenance and the workflow turns red. The workflow waits up to five minutes for the cron job's answer and then fails. Nothing new is reachable from the web, since the archive, the requests and the answers travel only over FTPS.

Pull requests also run the tests, so a reviewer sees whether a change passes before reading it.

## How the team works

Work is tracked in GitHub Issues on the `BendOrg/bms` repository, collected on a GitHub Project board. Every piece of work starts as an issue.

1. **Milestones** are the three releases, with their dates: *M1 Go-live* (1 Jan 2027), *M2 Budget season* (1 Mar 2027) and *M3 Full system* (1 May 2027).
2. **Labels** say which module an issue belongs to (`module:register`, `module:workhours`, …), what kind of work it is (`type:feature`, `type:bug`, `type:chore`), whether it is waiting for a specification (`needs-spec`), and whether it can slip past its milestone date if time runs short (`stretch`).
3. **Each phase has a parent issue** with sub-issues for the pieces of work. A phase is a coherent piece of one module, such as "Work hours: recording". A sub-issue is sized so one person can finish it in a sitting or two, and it lists its acceptance criteria.
4. **Branches** are cut from `develop`, one per phase, and named after the parent issue: `feature/<issue number>-<short-name>`. Each commit names the sub-issue it works on.
5. **Pull requests** go into `develop`, one at the end of each phase. The pull request closes the parent issue and its sub-issues, and the second person reviews it. Phase-sized pull requests suit a reviewer who isn't building: one coherent change to read at a time, rather than many small ones.
6. **Releases** are a pull request from `develop` into `main`, which deploys to production.

Because each person works with their own Claude, the repository carries the conventions in files that every Claude reads: a `CLAUDE.md` at the root with the stack, the branch and commit rules, how to run the tests and the Docker environment, and the rules every module follows (policy settings, audit trail, nothing deleted). Issue and pull request templates make sure each ticket has a clear goal and acceptance criteria, and each pull request says what it changed and how it was tested.

## How the code is organised

Each module (register, work hours, electricity, and later budget and the others) keeps its models, controllers, views, migrations and tests together, so that two people working on different modules rarely touch the same files. The shared parts sit in their own area that every module uses:

1. **Log-ins and access levels.** The prototype has eight levels (treasurer, bookkeeper, Secretary, convenor, neighbour, house-sitter, auditor, sapphs keeper). (Replaced on 13 December 2026 by access groups, which officers set up themselves; see `2026-12-13-access-groups-design.md`.) Nobody can change their own access level, and the auditor can read but never change anything.
2. **Policy settings.** Every rule is a setting with a start date and the decision that set it. A missing setting stops with a clear message rather than guessing a value.
3. **Audit trail.** Every change is recorded with who did it and when. We don't use database triggers, so the application itself is what keeps the trail unchangeable, in three layers. The audit model only ever inserts: updating or deleting an entry throws an exception, and no screen or command offers it. Each entry carries a SHA-256 fingerprint of itself and the entry before, so changing or removing any entry directly in the database breaks the chain from that point on. A command checks the whole chain, and the *Audit trail* page shows the result each time it opens. Since someone with database access could in principle rebuild the whole chain, the latest fingerprint also leaves the server: it is noted in the monthly finance report, so a rebuilt chain wouldn't match the fingerprints recorded elsewhere. Whether the check also runs nightly and emails the fingerprint is left for later (#55).
4. **Log-ins.** The treasurer or the Secretary invites residents in bulk; the two have the same rights over people and their access. Each gets an email with a one-time link to set their password, using Laravel's standard password links and the cPanel mail server.

Staging holds made-up data only, generated by a seeder, so no personal data sits on a test site.

## What goes into each milestone

### M1 Go-live, 1 January 2027

M1 follows the prototype. Its README and screenshots under `For Carsten/` describe the behaviour in detail, and the prototype's checks become our tests.

1. **Foundation:** Laravel, Docker, the deploy workflow, `CLAUDE.md` and the templates, staging and production on cPanel.
2. **Core:** log-ins and invitations, the eight access levels (now access groups), policy settings, the audit trail, backups. (Public holidays were dropped in #68: pay-by dates count calendar days.)
3. **Resident roll:** people, lots and households, with the entry screens the register is typed in through.
4. **Work hours:** recording time, group task lists, the period overview and the shortfall CSV.
5. **Electricity:** meter readings from a phone, the starting readings and credits, the quarterly calculation, sign-off by a second person, household bills, and the invoice lines as a CSV for MYOB.

Some of what the prototype does can slip into January if time runs short. These issues carry the `stretch` label, and if something has to give, they go in this order: paper sheets first, then double-entry checks, stays (house-sitters and visitors), carry-over, and the job board last.

The electricity calculation needs neither the database nor log-ins. It is a port of the treasurer's Python program, and the prototype comes with a fixture and 142 expected figures to check it against. So it can run as a separate piece of work alongside the foundation, since it touches none of the same files. A rough timetable for the four weeks, Christmas included:

1. Week 1: foundation and core, with the electricity calculation alongside.
2. Week 2: resident roll.
3. Weeks 3 and 4: work hours, then the electricity screens.
4. Last days of December: testing on staging, typing in the register and the starting readings on production, go-live.

### M2 Budget season, 1 March 2027

Budget and levies, so focus groups can enter the budget for the next financial year, and the capital works plan, because budget lines link to it. The detailed budget lives in the BMS. Xero will have a much smaller chart of accounts than MYOB had (about 35 top-level accounts instead of about 150), so each BMS budget line maps to one Xero account and many budget lines share an account. The mapping is a table in the BMS, which means budget entry doesn't wait for the new chart of accounts, and focus groups never see account codes. M2 also imports the FY26 budget as a starting point. We draft the M2 issues from the prototype's budget module, which is detailed and has 41 checks, and mark them `needs-spec` until the documents still to come confirm or change them.

### M3 Full system, 1 May 2027

Full Xero integration through its API: invoices, payments and reimbursements. Also Sapphs, money owed, tax, and the reports for the general meeting. The prototype has none of the Xero API work and no reimbursements, so these start as `needs-spec` issues.

## Left to the builder

These are decisions a builder can make without changing what we build:

1. The exact Laravel version, once the PHP version on the hosting is known.
2. The Docker setup (Laravel Sail or a compose file of our own).
3. The test framework (Pest or PHPUnit) and how the prototype's checks are turned into tests.
4. The folder layout that keeps each module together.
5. How the release archive is packed and uploaded over FTPS, and how the cron job checks, unpacks and switches to it.
