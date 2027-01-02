# BMS: Bend Management System

The BMS is the web application the residents of the Bend eco neighbourhood use to run their organisation: who lives where, work hours, electricity, budgets, finance and reporting. We are rebuilding it from scratch (Project Phoenix) in Laravel, so that a small team, each working with their own Claude, can maintain it.

Releases: M1 Go-live on 1 January 2027 (resident roll, work hours, electricity), M2 Budget season on 1 March 2027, M3 Full system on 1 May 2027.

- Production: https://bms.bend.org.au (from `main`)
- Staging: https://staging.bend.org.au (from `develop`, made-up data except during a review with the real data, see `docs/operations.md`)

## Run it locally

You need Docker, Git and a terminal. You do not need PHP, Composer or Node on your machine. This takes under 10 minutes the first time.

1. Clone and enter the repository.

   ```sh
   git clone git@github.com:BendOrg/bms.git
   cd bms
   ```

2. Create your `.env` and tell Sail who you are, so files made in the containers belong to you. `.env.example` holds the values for a server; `scripts/dev-env.sh` copies it with the values for your own machine (its `#dev` lines) in their place.

   ```sh
   scripts/dev-env.sh
   printf '\nWWWUSER=%s\nWWWGROUP=%s\n' "$(id -u)" "$(id -g)" >> .env
   ```

   Then open `.env` and set `SEED_PASSWORD` to a password of 12 characters or more. All the made-up log-ins share it (see "Logging in locally"), and step 5 stops with "SEED_PASSWORD is empty" without it.

3. Install the PHP dependencies. Sail itself comes from `vendor/`, so the first install runs in a throwaway Composer container.

   ```sh
   docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app composer:2 install
   ```

4. Start the stack (the first run builds the image, which takes a few minutes).

   ```sh
   ./vendor/bin/sail up -d
   ```

5. Set up the application and its database, with the seven starter access groups and seven made-up log-ins, one in each group. If the database says it is not ready, wait a few seconds after step 4 and try again.

   ```sh
   ./vendor/bin/sail artisan key:generate
   ./vendor/bin/sail artisan migrate --seed
   ```

6. Install and build the front end. Run `build` once. `dev` keeps running, so give it its own terminal tab while you work.

   ```sh
   ./vendor/bin/sail npm install
   ./vendor/bin/sail npm run build
   ./vendor/bin/sail npm run dev
   ```

Open http://localhost. If port 80 or 3306 is already taken, set `APP_PORT` or `FORWARD_DB_PORT` in `.env` and run `sail up -d` again (then use `http://localhost:<APP_PORT>`).

After the first setup, `scripts/start.sh` does all of this in one go: it starts the stack, waits for the database, and runs Vite in the foreground. Ctrl-C stops Vite and leaves the stack running. If another project already uses mailpit's port 8025, the script takes the next free port and prints it.

Tip: add `alias sail='./vendor/bin/sail'` to your shell profile.

### Logging in locally

The seeders make the seven starter access groups (Finance Team, Admin Team, Bookkeepers, Convenors, Residents, House-sitters and Auditors) and one made-up contact with a log-in in each, named for the group's key (for example `finance-team@example.test`, `admin-team@example.test`, `residents@example.test`), all `@example.test`; the Finance Team's log-in is also a system admin. They also make a made-up first version of the two settings policies (the BMS Application Policy and the Work Contributions Policy, Admin, Policies), in effect from 1 July 2016. The register and work hours start empty, so you can build them up by hand. The Application Policy carries the three settings the nightly leavers job (`register:leavers`) needs, `core.leaving_user_months`, `core.groups_not_leaving` and `core.leaving_grace_days`; on a database without them the job stops and names the missing one. The Electricity Agreement document policy comes only with the demo data (`DemoSeeder`, below). The log-ins share the password you set as `SEED_PASSWORD` in step 2. If you change it, rebuild the database:

```sh
./vendor/bin/sail artisan migrate:fresh --seed
```

Log in as `finance-team@example.test` with the password you set. The seeder refuses to run when `SEED_PASSWORD` is empty or too short.

Every log-in that holds an officer ability is sent to set up two-step log-in on its first click. To skip that on your machine, set `BMS_TWO_STEP_OFF=true` in `.env`; any site whose `APP_ENV` is not `local` ignores it.

To try the system with everything filled in, add the made-up register and work hours on top:

```sh
./vendor/bin/sail artisan db:seed --class=DemoSeeder
```

That adds 20 more resident log-ins and a made-up register: 12 lots (one with two households, one empty, one owned by a made-up housing co-op), about 30 contacts, past and present occupancies, two groups, electricity agreements and one open final account. Every resident log-in lives on a lot: the Finance Team and Admin Team users live on lots like any resident, `house-sitters@example.test` is house-sitting, and `residents@example.test` has not confirmed their details yet, so logging in as the neighbour shows the welcome first. The contacts include the co-op as an organisation that shares an email with its contact person, a child with two carers, a tenant with no email whose carer lives off Bend (`carer.elsewhere@example.test`), and a leaving user (`leaving-user@example.test`) who can still sign in. It also adds the work-hours settings, projects, tasks, entries, an exemption, a paper sheet and two board jobs. It does nothing if the register already has lots.

### Everyday commands

| What | Command |
| --- | --- |
| Start everything (stack and Vite) | `scripts/start.sh` |
| Start / stop the stack only | `sail up -d` / `sail down` |
| Run the tests | `sail pest` |
| Type-check the TypeScript | `sail npm run typecheck` |
| Lint the TypeScript (ESLint, and Prettier's check) | `sail npm run lint` |
| Lay out the TypeScript with Prettier | `sail npm run format` |
| Run the front-end tests (Vitest) | `sail npm test` |
| Rebuild the database with only the log-in contacts | `sail artisan migrate:fresh --seed` |
| Add the made-up contacts, register and work hours | `sail artisan db:seed --class=DemoSeeder` |

Feature tests that render the page layout need a built front end, so run `sail npm run build` before `sail pest`. Tests use the separate MariaDB `testing` database, never your development data.

## How we work

- `main` is production, `develop` is staging. Never push to either directly.
- Work is tracked as GitHub issues on the "BMS" project board. Each phase has a parent issue with sub-issues.
- Branch from `develop` as `feature/<issue>-<short-name>` and name the sub-issue in each commit (`#123`).
- Open one pull request per phase into `develop`. The other developer reviews it. A release is a pull request from `develop` into `main`.
- Never commit `.env` or credentials. Deployment secrets live only in GitHub environment secrets.

`scripts/github-setup.sh` creates the labels, milestones and board. It is safe to run again.

## Where to find things

- `CLAUDE.md`: the rules every team member and their Claude follow.
- `docs/superpowers/specs/2026-12-03-bms-rebuild-design.md`: what we are building and why.
- `docs/current-state.md`: which design is current for each part, since the dated specs and plans in `docs/superpowers/` are snapshots.
- `docs/operations.md`: the runbook for the servers (hosting facts, deploys, backups, the scheduler, what to do when something breaks), with the go-live checklist.
- `docs/release-notes.md`: one-off steps for particular releases.
- `docs/decisions.md`: where the rulings are recorded.
- `CONTRIBUTING.md` and `SECURITY.md`: how to contribute, and how to report a security problem.
- `For Carsten/prototype/`: the earlier prototype. We read it as the M1 specification and never copy its code.
