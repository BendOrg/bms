# Foundation and Repo Setup Implementation Plan

Where this stands (16 December 2026): Built. A plan records how the work was done; for what holds now, read the design it implements. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

> **Note:** the SSH deploy steps in Tasks 1 and 5 were replaced by the FTPS and cron protocol, and the file-by-file FTP upload (`SamKirkland/FTP-Deploy-Action`) by a single release archive that the server unpacks into `releases/` and switches to (#51). See `docs/hosting.md` and the spec section "How code gets to the server".

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A Laravel 13 app at the repo root that runs in Docker, builds Tailwind + TypeScript + htmx with Vite, tests on every PR, deploys `develop` to staging and `main` to production over FTP + SSH, plus the GitHub milestones, labels, board, templates, `CLAUDE.md` and M1 tickets the team works from.

**Architecture:** Standard Laravel skeleton at the repo root (`For Carsten/` and `docs/` stay alongside and are never deployed). Local development through Laravel Sail. GitHub Actions builds the release (Composer without dev packages, Vite assets), uploads only changed files over FTP, then runs artisan over SSH inside maintenance mode and smoke-tests the site.

**Tech Stack:** PHP 8.3, Laravel 13, MySQL/MariaDB (whatever cPanel runs), Pest, Vite, Tailwind CSS 4, TypeScript (strict), htmx 2, Laravel Sail, GitHub Actions (`SamKirkland/FTP-Deploy-Action`, `appleboy/ssh-action`).

**Spec:** `docs/superpowers/specs/2026-12-03-bms-rebuild-design.md`

## Global Constraints

- PHP floor 8.3 (Laravel 13 requires `^8.3`); the cPanel host must run at least this.
- No database triggers anywhere.
- All dynamic front end in TypeScript, compiled by Vite; no hand-written `.js` in `resources/`.
- All styling with Tailwind CSS.
- The server never needs Node: assets are built in GitHub Actions.
- FTP and SSH credentials only in GitHub environment secrets, never in the repo.
- Document root on cPanel points at the app's `public/` folder.
- Never deployed: `.env`, `storage/` contents, `For Carsten/`, `docs/`, `tests/`, `node_modules/`, `.git*`.
- Staging holds made-up data only.
- Branches: `main` = production, `develop` = staging, one `feature/<issue>-<name>` branch per phase, PR per phase into `develop`.
- Milestones: M1 Go-live 2027-01-01, M2 Budget season 2027-03-01, M3 Full system 2027-05-01.

## Review Focus

1. **FTP sync deletes or overwrites server-only files.** A deploy must leave `.env` and everything in `storage/` untouched. Pinned by the exclude list in Task 5 and the post-deploy smoke test that `/` still answers 200.
2. **Secrets reachable from the web.** `https://<host>/.env` and `https://<host>/composer.json` must not return their contents. Pinned by the smoke test in Task 5.
3. **Half-finished deploy visible to residents.** During upload and migration the site shows Laravel's maintenance page; if migration fails, the workflow fails and the site stays in maintenance until someone looks. Pinned by step order in Task 5.
4. **A red test still deploys.** The deploy job must depend on the test job. Pinned by `needs: test` in Task 5.
5. **Production built with dev packages or a stale asset manifest.** Pinned by `composer install --no-dev` and `npm run build` in the deploy job, and the smoke test checking that the built CSS URL from the page answers 200.

---

### Task 1: Hosting and account preconditions (Carsten, by hand)

These need Carsten's accounts and can't be done by an agent. The tasks after this one only need the values written down.

- [ ] **Step 1:** Over SSH on cPanel, run `php -v` and `mysql --version`. Write both versions into `docs/hosting.md` (create the file with a short "Hosting facts" heading). PHP must be ≥ 8.3; if it is lower, change it in cPanel › MultiPHP Manager first.
- [ ] **Step 2:** In cPanel create two subdomains (or domain + subdomain): production and staging. Set their document roots to `~/bms-production/public` and `~/bms-staging/public`. Note both URLs in `docs/hosting.md`.
- [ ] **Step 3:** Create two MySQL databases and users (production, staging) with all privileges on their own database. Note the names (not the passwords) in `docs/hosting.md`.
- [ ] **Step 4:** Create an FTP account whose root is the home directory (or two accounts, one per app folder). Create an SSH key pair for deploys; add the public key in cPanel › SSH Access and authorise it.
- [ ] **Step 5:** In GitHub › Settings › Environments create `staging` and `production`, each with these secrets: `FTP_SERVER`, `FTP_USERNAME`, `FTP_PASSWORD`, `FTP_SERVER_DIR` (e.g. `bms-staging/`), `SSH_HOST`, `SSH_PORT`, `SSH_USER`, `SSH_KEY` (private key), `APP_PATH` (absolute path, e.g. `/home/<user>/bms-staging`), `APP_URL`.
- [ ] **Step 6:** Locally run `gh auth refresh -s project` so the GitHub CLI can create the project board.
- [ ] **Step 7:** Commit `docs/hosting.md` on `develop` and push.

Done when: `docs/hosting.md` lists PHP and MySQL versions, both URLs and both database names; both GitHub environments show 10 secrets each.

### Task 2: GitHub labels, milestones, board and M1 tickets

**Files:**
- Create: `.github/ISSUE_TEMPLATE/phase.yml`, `.github/ISSUE_TEMPLATE/task.yml`, `.github/ISSUE_TEMPLATE/bug.yml`, `.github/ISSUE_TEMPLATE/config.yml`, `.github/pull_request_template.md`
- Create: `scripts/github-setup.sh` (idempotent; re-running it creates nothing twice)

**Interfaces:**
- Produces: issue numbers for every phase parent; the Foundation parent's number `<F>` names the branch used in Tasks 3–7.

- [ ] **Step 1: Write the templates.** `phase.yml` (fields: goal, scope from the spec, done-when, milestone); `task.yml` (fields: parent phase, what, acceptance criteria as a checklist, stretch yes/no); `bug.yml` (fields: what happened, what you expected, steps, role you were logged in as); `config.yml` with `blank_issues_enabled: false`. `pull_request_template.md` sections: Phase issue (`Closes #`), What changed, How it was tested (commands run, roles tried), Screenshots, Checklist (tests pass, no rules hard-coded, every change audited, nothing deleted).
- [ ] **Step 2: Write `scripts/github-setup.sh`** that creates, skipping anything that exists:
  - Labels (name, colour): `module:core` `module:register` `module:workhours` `module:electricity` `module:budget` `module:capitalworks` `module:sapphs` `module:debtors` `module:tax` `module:reporting` `module:xero` `module:foundation`; `type:phase` `type:feature` `type:bug` `type:chore`; `needs-spec`; `stretch`.
  - Milestones with due dates: `M1 Go-live` 2027-01-01, `M2 Budget season` 2027-03-01, `M3 Full system` 2027-05-01.
  - Project board `BMS` owned by `BendOrg`, linked to the repo, with a Status field: Todo, In progress, In review, Done.
  - Phase parent issues (label `type:phase` + module label, milestone, added to the board), each with its sub-issues (label `type:feature`, plus `stretch` where marked) linked through the sub-issues API (`gh api repos/BendOrg/bms/issues/<parent>/sub_issues -f sub_issue_id=<id>`):

| Milestone | Phase parent | Sub-issues |
|---|---|---|
| M1 | Foundation | Laravel + Sail skeleton; Vite with Tailwind, TypeScript, htmx; CI tests; deploy to staging and production; CLAUDE.md and conventions |
| M1 | Electricity calculation engine | Port the factor-method calculation; fixture test of 142 figures against the Oct 2026 quarter |
| M1 | Core | Log-ins and bulk invitations; eight access levels; dated policy settings; public holidays; audit trail with fingerprint chain, nightly check and fingerprint email; nightly backups |
| M1 | Register | People, lots and households; entry screens for the Secretary; My details; stays as visitor or house-sitter (stretch) |
| M1 | Work hours | Recording time; group task lists and approvers; period overview and shortfall CSV; paper sheets (stretch); double-entry checks (stretch); carry-over (stretch); job board (stretch) |
| M1 | Electricity screens | Meter readings by phone; starting readings and credits; quarter calculation and second-person sign-off; household bills; invoice lines CSV for MYOB |
| M2 | Budget & levies | needs-spec placeholder; FY26 budget import; budget line to Xero account mapping |
| M2 | Capital works plan | needs-spec placeholder |
| M3 | Xero API integration | needs-spec: invoices, payments, reimbursements |
| M3 | Sapphs, money owed, tax, GM reports | needs-spec placeholder each |

  Every M2/M3 issue also gets `needs-spec`. Each sub-issue body links the matching section of the prototype README (`For Carsten/prototype/README.md#…`) for M1, or says "Waiting for documents" for M2/M3.
- [ ] **Step 3: Run it twice.** Run: `bash scripts/github-setup.sh && bash scripts/github-setup.sh`. Expected: the second run prints only "exists, skipped" lines. Check: `gh issue list --milestone "M1 Go-live" --limit 100 | wc -l` → 35 (6 parents + 29 sub-issues); `gh label list | grep -c stretch` → 1.
- [ ] **Step 4: Commit** on `develop`: `git add .github scripts && git commit -m "chore: issue/PR templates and GitHub setup script"` and push. Then `git checkout -b feature/<F>-foundation` for Tasks 3–7.

### Task 3: Laravel 13 skeleton with Sail and Pest

**Files:**
- Create: the Laravel skeleton at the repo root (`app/`, `bootstrap/`, `config/`, `database/`, `public/`, `resources/`, `routes/`, `storage/`, `tests/`, `artisan`, `composer.json`, `phpunit.xml`, `.env.example`, `compose.yaml`)
- Modify: `.gitignore` (merge Laravel's entries with the existing one; keep the `For Carsten` rules)
- Test: `tests/Feature/HealthTest.php`

**Interfaces:**
- Produces: `GET /up` (Laravel's built-in health route) answering 200; `./vendor/bin/sail` for every later command.

- [ ] **Step 1: Create the skeleton beside the existing files.** Composer isn't installed locally, so use its container: `docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app composer:2 create-project laravel/laravel _skeleton "^13.0"`, then move `_skeleton/*` and its dotfiles into the root without overwriting `.gitignore` (merge by hand) and remove `_skeleton`.
- [ ] **Step 2: Add Sail and Pest.** `docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app composer:2 require --dev laravel/sail pestphp/pest pestphp/pest-plugin-laravel`; then `php artisan sail:install --with=mysql` (use `mariadb` instead if `docs/hosting.md` says the host runs MariaDB, at the same major version); `./vendor/bin/pest --init`. Set `APP_NAME="Bend BMS"`, `APP_TIMEZONE=Australia/Sydney` and `APP_LOCALE=en_AU` in `.env.example` and `config/app.php`.
- [ ] **Step 3: Write the failing test** `tests/Feature/HealthTest.php`:

```php
it('answers the health check', function () {
    $this->get('/up')->assertOk();
});

it('runs in the Sydney timezone', function () {
    expect(config('app.timezone'))->toBe('Australia/Sydney');
});
```

- [ ] **Step 4: Run.** `./vendor/bin/sail up -d && ./vendor/bin/sail artisan migrate && ./vendor/bin/sail pest`. Expected: the timezone test fails until Step 2's config change is in, then both PASS.
- [ ] **Step 5: Commit.** `git add -A && git commit -m "feat: Laravel 13 skeleton with Sail and Pest"`. Check `git status` shows no `.env` and no `vendor/`.

### Task 4: Vite with Tailwind, TypeScript and htmx

**Files:**
- Create: `resources/ts/app.ts`, `tsconfig.json`, `resources/views/layouts/app.blade.php`, `resources/views/home.blade.php`, `resources/views/partials/server-time.blade.php`
- Modify: `vite.config.ts` (rename from `.js`), `resources/css/app.css`, `routes/web.php`, `package.json`
- Delete: `resources/js/`
- Test: `tests/Feature/HomeTest.php`

**Interfaces:**
- Produces: layout `layouts.app` with `@yield('content')` that every module view extends; the `X-CSRF-TOKEN` header added to every htmx request (so later modules' htmx forms pass Laravel's CSRF check); `npm run build` and `npm run typecheck` scripts.

- [ ] **Step 1: Write the failing tests** `tests/Feature/HomeTest.php`:

```php
it('renders the home page with htmx wired up', function () {
    $this->get('/')->assertOk()
        ->assertSee('hx-get="/partials/server-time"', false)
        ->assertSee('name="csrf-token"', false);
});

it('returns only the fragment for an htmx request', function () {
    $this->get('/partials/server-time', ['HX-Request' => 'true'])
        ->assertOk()
        ->assertDontSee('<html', false);
});
```

- [ ] **Step 2: Run** `./vendor/bin/sail pest tests/Feature/HomeTest.php`. Expected: FAIL (route and views missing).
- [ ] **Step 3: Install and configure.** `./vendor/bin/sail npm install -D typescript @tailwindcss/vite tailwindcss && ./vendor/bin/sail npm install htmx.org`. `tsconfig.json`: `strict: true`, `noEmit: true`, `module: ESNext`, `moduleResolution: bundler`, `include: ["resources/ts"]`. `vite.config.ts` input `resources/css/app.css` and `resources/ts/app.ts` with the Tailwind plugin. `resources/css/app.css`: `@import "tailwindcss";`. `package.json` script `"typecheck": "tsc"`.
- [ ] **Step 4: Implement** `resources/ts/app.ts`: import htmx, assign it to `window.htmx`, and on `htmx:configRequest` add `X-CSRF-TOKEN` from `meta[name="csrf-token"]`. The layout has the csrf meta tag and `@vite(['resources/css/app.css','resources/ts/app.ts'])`. `home.blade.php` has a Tailwind-styled button with `hx-get="/partials/server-time" hx-target="#time"`. Routes: `GET /` → `home`, `GET /partials/server-time` → the partial showing `now()` in the app timezone.
- [ ] **Step 5: Run** `./vendor/bin/sail pest && ./vendor/bin/sail npm run typecheck && ./vendor/bin/sail npm run build`. Expected: tests PASS, `tsc` prints nothing, `public/build/manifest.json` exists. Open http://localhost, click the button, see the time appear without a reload.
- [ ] **Step 6: Commit.** `git commit -am "feat: Vite with Tailwind, TypeScript and htmx"` (add new files first).

### Task 5: CI tests and deploy workflows

**Files:**
- Create: `.github/workflows/test.yml`, `.github/workflows/deploy.yml`, `scripts/smoke-test.sh`

**Interfaces:**
- Consumes: the GitHub environment secrets from Task 1; `npm run build`, `npm run typecheck`, `pest` from Tasks 3–4.
- Produces: a deploy on every push to `develop` (environment `staging`) and `main` (environment `production`).

- [ ] **Step 1: `test.yml`** on `pull_request` and as a reusable workflow (`workflow_call`): PHP 8.3 via `shivammathur/setup-php`, a MySQL service container (or MariaDB, matching Task 3), `composer install`, `npm ci`, `npm run typecheck`, `npm run build`, `cp .env.example .env && php artisan key:generate`, `vendor/bin/pest`.
- [ ] **Step 2: `scripts/smoke-test.sh <url>`** exits non-zero unless: `<url>/up` is 200; `<url>/.env` is not 200 or does not contain `APP_KEY`; `<url>/composer.json` is not 200; the first `/build/assets/*.css` URL found in `<url>/` answers 200. Test it locally against `http://localhost` with Sail running: `bash scripts/smoke-test.sh http://localhost` → exit 0.
- [ ] **Step 3: `deploy.yml`** on push to `develop` and `main`. Job `test` uses `test.yml`. Job `deploy` has `needs: test` and `environment: ${{ github.ref_name == 'main' && 'production' || 'staging' }}`, and runs in this order:
  1. `composer install --no-dev --optimize-autoloader`, `npm ci`, `npm run build`.
  2. SSH (`appleboy/ssh-action`): `cd $APP_PATH && php artisan down --retry=60 || true` (the `|| true` covers the first deploy, before the app exists).
  3. FTP (`SamKirkland/FTP-Deploy-Action`) to `FTP_SERVER_DIR`, `exclude`: `**/.git*`, `**/.git*/**`, `**/node_modules/**`, `.env`, `.env.*`, `storage/**`, `tests/**`, `docs/**`, `For Carsten/**`, `scripts/**`. Only changed files go up (the action keeps a state file on the server).
  4. SSH: `cd $APP_PATH && php artisan migrate --force && php artisan optimize && php artisan up`. If migrate fails, the step fails and the site stays in maintenance.
  5. `bash scripts/smoke-test.sh $APP_URL`.
- [ ] **Step 4: Prepare the servers once.** Over SSH, for each environment: create `$APP_PATH/storage/{app,framework/{cache,sessions,views},logs}`, write `$APP_PATH/.env` from `.env.example` with that environment's database, `APP_ENV`, `APP_URL`, `APP_DEBUG=false`, then `php artisan key:generate` after the first upload. Record the steps in `docs/hosting.md` under "Setting up a new environment".
- [ ] **Step 5: Verify.** Push the branch and open a draft PR into `develop`: the `test` workflow passes. (Staging deploys after the PR is merged; production after the first `develop` → `main` release.)
- [ ] **Step 6: Commit** `.github/workflows scripts docs/hosting.md` with `ci: test and FTP/SSH deploy workflows`.

### Task 6: CLAUDE.md and README

**Files:**
- Create: `CLAUDE.md`, `README.md`

- [ ] **Step 1: `CLAUDE.md`**, short and imperative, so every team member's Claude follows the same rules:
  - What BMS is, one paragraph; link to the spec and `For Carsten/prototype/README.md` as reference (never copy prototype code).
  - Stack and versions from Global Constraints.
  - Commands: `./vendor/bin/sail up -d`, `sail pest`, `sail npm run dev`, `sail npm run typecheck`, `sail artisan migrate:fresh --seed`.
  - Workflow: pick a phase issue, branch `feature/<issue>-<name>` from `develop`, commits name sub-issues (`#123`), PR per phase into `develop` using the template, reviewer is the other person, never push to `main`.
  - Module rules: each module keeps its code together (layout set by the Core plan); no rule values in code (use dated policy settings); every change writes an audit entry; never delete, withdraw with a reason; no database triggers; staging data is made up.
  - Front end: Blade + htmx first, TypeScript only for what htmx can't do, Tailwind only.
- [ ] **Step 2: `README.md`**: what BMS is, how to start it locally in under 10 minutes (clone, `cp .env.example .env`, the composer container command for the first `vendor/`, `sail up`, `sail artisan key:generate migrate`, `sail npm install && sail npm run dev`), where the docs are.
- [ ] **Step 3: Verify** by following the README from a fresh clone into a temp directory: the home page answers on http://localhost. Fix the README where it was wrong.
- [ ] **Step 4: Commit** `docs: CLAUDE.md and README`.

### Task 7: Foundation PR and first deploys

- [ ] **Step 1:** Mark the draft PR ready, body from the template, `Closes #<F>` and its sub-issues; request review from the second developer.
- [ ] **Step 2:** After merge into `develop`, watch the deploy run: `gh run watch`. Expected: test, deploy and smoke test green; the staging URL shows the home page and the htmx button works.
- [ ] **Step 3:** Open a release PR `develop` → `main`; after merge, the production deploy and smoke test pass the same way.
- [ ] **Step 4:** Move the Foundation parent to Done on the board.
