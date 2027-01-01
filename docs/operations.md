# Operations

The runbook for the BMS servers: what an operator does, by task. Setting up a new hosting account from nothing is in `docs/new-cpanel-account.md`. One-off steps that belonged to a particular release, and the history behind some choices here, are in `docs/release-notes.md`.

Over SSH, the examples use `APP_ROOT` for the app root (`~/bms-staging.bend.org.au` or `~/bms-production.bend.org.au`) and `PHP` for the command-line PHP (`/usr/local/bin/php`), and run from the app root unless they say otherwise.

## Hosting facts

- Host PHP: 8.5.14 (the website, since late December 2026; it was 8.3.37 before)
- Host database: MariaDB 11.4.14
- Staging (testing) site: `phoenix.bend.org.au`, deployed from `develop`, permanent.
- Production site: `bms.bend.org.au`, deployed from `main`, live from 1 January 2027.
- Document roots: `~/bms-staging.bend.org.au/public` (staging) and `~/bms-production.bend.org.au/public` (production).
- Databases: staging `<prefix>_bms_staging`, production `<prefix>_bms_prod`. Each has a database user of the same name. `<prefix>` is the database prefix cPanel puts in front of every database and database user (usually the account name).

## Go-live checklist

Everything production needs before residents use it, in one place. Each item points to the section with the detail. Tick them off in the go-live issue.

Server and configuration:

1. The environment is set up as in "Setting up a new environment" (or `docs/new-cpanel-account.md`), with its own `APP_KEY`, real Turnstile keys and `BMS_OPS_EMAIL` set.
2. `$PHP current/artisan bms:check-config` passes with no warnings (see "The configuration check").
3. Both cron jobs run: the deploy job and the scheduler job (see "The scheduler cron job").
4. ~~The proxy check~~ Done: PHP sees the visitor's own address (see "Visitor addresses and proxies"). Check again only if a proxy has been put in front of the site since.
5. If Bend's own internet connection shares one public address, it is in `BMS_IP_WHITELIST` before the invitations go out (see "Blocked addresses").
6. The whole `.env` of production, `APP_KEY` included, is in the committee's password manager (see "What the backups do not hold").

Backups:

7. A nightly backup has run: `storage/backups/` holds a pair of files from 04:30, and the Admin pages show no backup warning.
8. The off-site copy is built, runs, and one copy has been decrypted. It does not exist yet: it is built with production, from `docs/superpowers/specs/2026-12-17-off-site-backups-design.md` (see "Copy backups off the server").
9. The restore drill has been done on staging and recorded (see "Restore drill on staging").
10. A failure mail has been seen to arrive at `BMS_OPS_EMAIL`. One way, on staging: set `BACKUP_MYSQLDUMP` to a path that does not exist, rebuild the config cache, run `$PHP current/artisan schedule:test` and choose `bms:backup`, then put the setting back and rebuild the cache again. Also check that the "Cron Email" address in cPanel is one somebody reads (see "Where the mails from the server go").

People and policies:

11. The first system admin exists and has set their password (see "The first log-in on production").
12. There is a second system admin.
13. The first versions of the BMS Application Policy and the Work Contributions Policy are accepted, with the three leaving settings and `core.roll_keep_years` filled in (see "The first log-in on production" and "Removing a person's data").
14. The Electricity Agreement document policy is entered and accepted, if signatures are to be recorded from day one (see "The electricity agreement and signatures").
15. The old BMS is imported, and the warnings of its check have been looked at in the new system (see "Importing the old BMS").

Groups (production is not set up yet, so these are notes for when it is; see "Groups before go-live"):

16. The tree of Bend's groups is built on the Groups page, and the three Coordination Committee seats (Facilitator, Secretary, Treasurer) and the convenors are filled.
17. A version of the Work Contributions Policy that sets `wh.member_tasks_approved` is accepted and in effect.

After the first weeks:

18. Raise `bms.hsts_max_age` to a year, and switch the content security policy from report-only to enforced (see "HTTPS and security headers").
19. Delete `public.pre-release-<timestamp>`, the folder cPanel made that the first deploy moved aside, once you have checked it holds nothing of cPanel's you still need (`.well-known/` or `cgi-bin/`, say).

## Deploys

Every push to `develop` deploys to staging; every push to `main` deploys to production. The host accepts SSH only from allow-listed IP addresses, so GitHub Actions cannot log in. The workflow talks to the server over FTPS (FTP with explicit TLS) only, and a cron job on the server does the work that needs a shell. You can still SSH from your own machine for manual work.

### Folder layout

Each app root (`~/bms-staging.bend.org.au`, `~/bms-production.bend.org.au`) looks like this once the first archive deploy has run:

```
.env                       shared, chmod 600, written by hand
storage/                   shared: logs, sessions, cache, compiled views, the maintenance flag, the deploy lock
deploy-queue/              requests and answers between the workflow and the cron job
scripts/cron-deploy.sh     the cron job; each deploy replaces it with the release's copy
releases/<token>/          one unpacked release per deploy (releases/ is chmod 711); the newest three are kept
current -> releases/<token>
public -> current/public   the cPanel document root
```

All links are relative. Each release has its own `storage` link to `../../storage` and `.env` link to `../../.env`, so everything that must survive a deploy lives outside the releases. `<token>` is the deploy token, `<commit sha>-<run id>-<run attempt>`; the run id and attempt make it unique to each run, so a re-run of the same commit never mistakes the previous run's answer for its own.

The document root stays `<app root>/public`, as cPanel created it, but it becomes a link. Apache on cPanel normally allows links only with `SymLinksIfOwnerMatch`, which follows a link when the link and its target have the same owner. The cron job runs as the cPanel user and creates every link and release itself, so they all belong to that user and Apache follows them.

The FTP account can write anywhere in the app root, `scripts/` included, and whatever it puts there the cron job runs or deploys as the cPanel user. So the FTP password is, in effect, the right to deploy and to run code on the server, and it deserves the same care as an SSH key. The checksum next to each archive only catches a damaged upload; anyone with the FTP password could upload a matching checksum for an archive of their own.

### The PHP version and the document root's `.htaccess`

cPanel's MultiPHP Manager sets the PHP version of a domain by writing a block into the document root's `.htaccess`, between `# php -- BEGIN cPanel-generated handler, do not edit` and `# php -- END cPanel-generated handler, do not edit`, and its MultiPHP INI Editor writes PHP settings to a `.user.ini` in the same folder. Once `public` is a link to `current/public`, both files come from the release, so whatever cPanel wrote into the old `public/` folder stops applying. On the first deploy the cron job moves the old folder aside and, if it finds a handler block or a `.user.ini` there, writes a `WARNING` line into its log and into the answer, which the workflow prints.

If the subdomain gets PHP 8.5 without a handler block (because 8.5 is the account's default, or because the PHP-FPM pool is set up outside `.htaccess`), nothing needs doing. If the block is needed, it has to go into the repository's `public/.htaccess`, so that every release carries it; the same goes for any settings from `.user.ini`. Changing the version in MultiPHP Manager later writes into the live release's `.htaccess`, and the next deploy replaces it, so make such changes in the repository too.

### What a deploy does

1. The workflow runs the tests, then builds: `composer install --no-dev`, `npm ci`, `npm run build`.
2. It packs `release.tar.gz` from the checked-out tree with `scripts/pack-release.sh`. It leaves out `.git*`, `node_modules`, `.env*`, `storage/`, `tests/`, `docs/`, `For Carsten/`, `deploy-queue/`, each module's `tests/` and `database/factories/`, the top-level `*.md` files and any `*.md` in the modules, `compose.yaml`, `phpunit.xml`, the PHPStan and Pint settings, the front-end sources and their settings (`resources/ts/`, `resources/css/`, `package*.json`, `tsconfig.json`, `vite.config.ts`), and every script but `scripts/cron-deploy.sh`. `vendor/`, `public/build/` and the package lists Composer wrote to `bootstrap/cache/` (`packages.php`, `services.php`) go in, and so does `public/release.txt`, which holds the deploy token. The step stops if `artisan`, `vendor/autoload.php`, `public/build/manifest.json`, `public/release.txt` or the cron script is missing, or if anything that must not be deployed got in. It writes the archive's SHA-256 to `release.sha256`.
   Then `scripts/test-release-build.sh` boots that archive as the server will, before anything is uploaded: unpacked on its own with a throwaway `.env` (`APP_ENV=production`), it runs `artisan optimize`, `route:list` and `view:cache`, migrates an empty throwaway database, answers `/up`, `/release.txt` and `/login` from PHP's own server, and ends with `optimize:clear`. A dev-only class in production code, or a config or route that cannot be cached, stops the deploy here. Pull requests run the same two scripts (the `release-build` job of `test.yml`).
3. It uploads both as `deploy-queue/release-<token>.tar.gz` and `deploy-queue/release-<token>.sha256` (`scripts/deploy-marker.sh upload`). Each file goes up under the name `<name>.part` and is renamed when it is complete, so the cron job never sees half a file.
4. It uploads `deploy-queue/request-deploy` containing the token, and polls `deploy-queue/state` every 10 seconds, for up to 5 minutes, until its first line reads `done <token>` or `failed <token>` (a failure carries its reason on the same line).
5. The cron job (every minute) finds the request. A request more than 15 minutes old means the cron job was not running while the workflow waited, and nobody is watching any more, so it answers `failed <token> request too old (cron was not running?)` and does nothing else; migrations never run unwatched hours later. Otherwise it checks the archive against its checksum. If either file is missing or they do not match, the upload may not be finished, so it leaves the request and tries again the next minute. After 10 minutes (counted from when the request arrived) it gives up and writes `failed <token>`.
6. It lists the archive first and refuses it if any member is a symbolic or hard link, has an absolute name or a `..` in its name: such a member could write or point outside the release. Then it unpacks the archive (without the owners and permissions recorded in it) into `releases/.tmp-<token>`, replaces the release's `storage/` with the link to the shared one, links `.env`, makes sure `bootstrap/cache/` is writable, and deletes any cached config, events and routes (`config.php`, `events.php`, `routes-*.php`, never `packages.php` or `services.php`). Only then does it rename the folder to `releases/<token>`. If the archive is refused, does not unpack, or has no `artisan`, `public/` or `vendor/autoload.php`, it writes `failed` and nothing on the live site has changed.
7. It puts the site into maintenance mode with the live release's `php artisan down --retry=60`. The flag is in the shared `storage/framework/`, so it stays across the switch. On the first deploy there is no live release yet, and this step is skipped. If `artisan down` fails but the site is already in maintenance mode (for example because the previous deploy left the app unable to boot), it goes on, so the deploy that fixes it can run. If `down` fails otherwise, it writes `failed`, deletes the new release, and the live site is unchanged.
   Then it takes a fresh backup of the database with the live release's `php artisan bms:backup` (see "Backups"), so that a bad migration never leaves us with only last night's dump. If the live release could not go down because it cannot boot, the new release takes the backup instead; it has the same command and has not touched the database yet. If the backup fails, nothing is migrated: the new release is deleted, `artisan up` brings the live site back unchanged (or, if it was already in maintenance mode, leaves it so), and the deploy fails with `bms:backup failed` in its reason. The first deploy has no live release and takes no backup.
8. It switches `current` to `releases/<token>` atomically: it makes a new link and renames it over the old one. If that fails, it writes `failed` and deletes the new release; the old release stays live, in maintenance mode.
9. On the first deploy only, `public/` is still the real folder cPanel created. The cron job moves it aside to `public.pre-release-<timestamp>` and puts the link to `current/public` in its place, with the warning described in "The PHP version and the document root's `.htaccess`" if the old folder had a cPanel PHP handler block or a `.user.ini`.
10. It installs the release's `scripts/cron-deploy.sh` over the running one (by copy and rename, after `bash -n` checks that it parses), so the cron script always matches the live code.
11. It runs `php artisan migrate --force && php artisan optimize && php artisan bms:check-config && php artisan up` with the new release and writes `done <token>`. `bms:check-config` refuses a `.env` that is unsafe for a server (see step 4 of "Setting up a new environment"); then the site stays in maintenance mode and the reason says `bms:check-config found unsafe settings`, with the list in the log lines. The cached config that `optimize` writes, `bootstrap/cache/config.php`, holds `APP_KEY` and the database password, so the cron job makes it chmod 600. Before `optimize` it deletes the compiled views in the shared `storage/framework/views/`, which are named after each release's path and would otherwise pile up. On failure it writes `failed <token>` plus the last 40 log lines; an SQL error in them (from its line to the next line of the cron job's own) is replaced by a note, because the workflow prints the answer into the Actions log. The full log stays in `storage/logs/deploy.log`. If `migrate` failed before any migration was recorded (it counts the `Ran` lines of `migrate:status` before and after), and this deploy took the site down from a working release, the database still matches the old release: the cron job switches `current` back to it, puts back its cron script, runs its `optimize` and `up`, and the reason says `switched back to releases/<old token> and the site is up`. A migration that failed half way may still have left a new table or column behind on MariaDB, which commits each schema change at once; older code ignores those. Otherwise (a migration was recorded, the count could not be read, or `optimize` or `up` failed) `current` points at the new release and the site stays in maintenance mode, so a half-migrated database is never served. On the first deploy nothing put the site into maintenance mode (there was no earlier release to do it with), so the site may now show errors; the failure message says which case it was.
12. It deletes all but the newest three releases, never the one `current` points to or the one that was live before this deploy, then the request, the archive and the checksum. The workflow sees the answer: `failed` prints the log lines and fails the run, `done` goes on to `scripts/smoke-test.sh`, which retries for up to a minute (see "A smoke test that gets 403") and also checks that `/release.txt` names this run's token, so the new release is the one being served. A failed smoke test fails the run but leaves the new release live: going back is the manual rollback below.

For up to about two minutes after `up`, PHP may still run some requests from the previous release, because PHP keeps a cache of resolved paths (`realpath_cache_ttl`, 120 seconds by default) and `public` is a link. The previous release is still on disk, so this is harmless as long as its code works with the new database schema, which is the case for migrations that only add tables or columns.

Two deploys to the same environment never run at once. The cron script uses `flock` on `storage/framework/deploy.lock`, outside the `deploy-queue/` folder that uploads go to, so cron runs never overlap. It logs to `storage/logs/deploy.log` (chmod 600) and writes `deploy-queue/state` chmod 600 too. It also deletes uploads in `deploy-queue/` that are more than an hour old and belong to no waiting request (runs that were cancelled after uploading), and any `request-down` or `request-finish` left from the old protocol.

### The MariaDB image in CI

The test, deploy and coverage workflows run against MariaDB in a container. They pull it from our own copy of Docker's official image, `ghcr.io/bendorg/mariadb:11.4`, in the organisation's GitHub container registry, and log in with the job's own `GITHUB_TOKEN`, so there is no secret to keep. We keep a copy because Docker Hub and Amazon's mirror limit pulls without a log-in per address, and GitHub's runners share their addresses with everybody else's jobs; on 28 December 2026 that stopped four deploys (#436).

The `mirror mariadb` workflow (`.github/workflows/mirror-mariadb.yml`) refreshes the copy every week from Docker Hub, or from Amazon's mirror if Docker Hub refuses. If a refresh fails, the last copy stays in use and nothing else breaks. To refresh it now: Actions, `mirror mariadb`, Run workflow. GitHub switches off scheduled workflows after 60 days without activity in the repository; the copy stays, and the workflow's page has a button to switch it on again.

- **When the host moves to another MariaDB version**, change `VERSION` in `mirror-mariadb.yml` and the image in `test.yml`, `deploy.yml` and `coverage.yml` in one pull request (and `compose.yaml` for the local database). Pushing the branch copies the new version; if the tests start before the copy is there, re-run them.
- **If a job stops at "Initialize containers" with `denied` or `unauthorized`**, the workflow may not read the package. Check that the job has `packages: read` (a called workflow also needs it from its caller), and that the package's settings (the organisation's Packages, `mariadb`, Package settings) still give the `bms` repository access.

### Rolling back

The previous releases stay in `releases/`, so going back is a link switch over SSH. Before you do it, check whether the release you are leaving ran migrations: the older code does not know about the new tables or columns. Adding a table or a column is usually harmless to older code. If a migration changed or removed something the older code uses, roll it back while the newer release is still `current`, because only its `artisan` has the migration files. `N` is the number of migrations the newer release added; check it with `$PHP current/artisan migrate:status` (the last batch) before you run the rollback, because a wrong `N` undoes migrations the older release needs, and a rollback that drops a table drops its data.

```bash
cd ~/bms-staging.bend.org.au || exit
PHP=/usr/local/bin/php
ls -lt releases/                          # newest first; current is the top one
$PHP current/artisan down --retry=60
$PHP current/artisan migrate:status       # count the migrations to undo: N
$PHP current/artisan migrate:rollback --step=N   # only if needed; check N first
ln -s releases/<previous token> current.tmp && mv -T current.tmp current
$PHP current/artisan optimize
chmod 600 current/bootstrap/cache/config.php
$PHP current/artisan up
```

The next push deploys again as usual. To keep a rollback in place, revert the change in git rather than leaving the server behind the branch.

### Recovering a stuck deploy

Start with `storage/logs/deploy.log` and `deploy-queue/state` on the server; they say what the cron job did and why.

If the workflow failed with "server cron did not answer", the cron job did not run in time. The request stays queued. If the cron job runs within 15 minutes of the request it still deploys the release, without a workflow waiting for it; after that it answers `request too old` and deploys nothing. Check the cron job in cPanel and `storage/logs/deploy.log`, then re-run the workflow from the Actions tab, which deploys again under a new token.

If a migration failed on a later deploy before any migration ran, the cron job has already switched back to the old release and the site is up; fix the migration and push. If a migration had already run, the site stays in maintenance mode on the new release, and the backup taken just before the deploy is the newest in `storage/backups/`. (On the first deploy there was no maintenance mode to stay in; the message says so.) Fix the migration and push; the next deploy goes ahead even if the broken release cannot boot, because the site is already in maintenance mode. To get the site back up before that, roll back as above, or, if the new release works apart from the migration, run `php current/artisan up`.

If `artisan down` failed and the site was not in maintenance mode, nothing changed; the live release is still serving. The log tail in the workflow output says why `down` failed.

If the deploy failed with `bms:backup failed`, nothing was migrated and the live release is serving again. The log tail says why the backup failed; run `$PHP current/artisan bms:backup` over SSH to try it by hand, fix the cause (disk space, `BACKUP_MYSQLDUMP`), and re-run the workflow.

If the cron job stopped part way (the host killed it, for example), the request is still there and the next minute's run starts that deploy again. A `releases/.tmp-<token>` folder left behind is deleted by the next deploy.

### A smoke test that gets 403

The smoke test runs as soon as the server answers `done`. If a check fails it tries all of them again, with a pause that grows from 2 to 15 seconds, for up to 60 seconds (`SMOKE_WAIT` and `SMOKE_FIRST_DELAY` change that), and only then fails the run. A failed smoke test leaves the new release live.

On 17 December 2026 (run 49944515673) the host answered 403 to `/up`, `/` and `/login` right after the switch, while the static `/release.txt` came back with the new token. So the files were in place, and the 403 came from the host for requests that go through PHP. The next deploy was green, and we have not found the cause. When the smoke test ends with "The host answered 403 to requests that go through PHP", check, in this order:

1. Whether it lasts: open `/up` in a browser. If it answers 200 now, the 403 was the moment just after the switch; note the time and re-run the workflow if you want a green run.
2. cPanel's **Errors** page (or `~/logs/` and the domain's error log) for that minute. A line naming `ModSecurity` and a rule id means the web application firewall refused the request: ask the host to whitelist that rule for the domain rather than turning ModSecurity off.
3. `public/.htaccess` of the live release, through the `current/public` link, and whether a cPanel PHP handler block or a `.user.ini` is expected there (see "The PHP version and the document root's `.htaccess`"). The PHP handler of a domain whose document root has just been swapped may refuse requests until the PHP pool reloads; if it happens on every deploy, ask the host.
4. The permissions of `current/public/index.php` and the folders above it: 644 for files and 755 for folders. PHP under suEXEC refuses group- or world-writable files with a 403 or 500.
5. `storage/logs/deploy.log` for the deploy's own lines, and `storage/logs/laravel.log` for anything the release logged at that minute. A 403 from Laravel itself shows there; one from the host does not.

### Changing `.env` on a running site

The site does not read `.env` on each request. Every deploy runs `artisan optimize`, which copies the settings into `bootstrap/cache/config.php`, and the site serves those until the next deploy. So after editing `.env` by hand, rebuild that cache and lock it down again, because it holds `APP_KEY` and the passwords:

```
cd ~/bms-staging.bend.org.au      # or the production app root
/usr/local/bin/php current/artisan optimize
chmod 600 current/bootstrap/cache/config.php
```

Nothing needs restarting. No PHP process stays running: each web request, and the scheduler that starts every minute, reads the new cache from then on.

## Rotating secrets

Change a secret when someone who knew it leaves, when it may have leaked, and otherwise once a year. After every change to `.env`, rebuild the config cache (see "Changing `.env` on a running site"), and update the environment's secure note in the password manager. Do staging and production separately; they never share a secret.

- **FTP password.** In cPanel, FTP Accounts, change the password of the environment's FTP account. Then in GitHub, Settings, Environments, put the new one in that environment's `FTP_PASSWORD`. Avoid `"` and `\` (see step 9 of "Setting up a new environment"). The next push deploys with it; a deploy that fails at the first upload means the two do not match.
- **Database password.** In cPanel, MySQL Databases, change the password of the environment's database user, then set `DB_PASSWORD` in `.env` at once and rebuild the config cache: the site cannot reach the database in between, so do it with the site in maintenance mode (`$PHP current/artisan down`, then `up`). If you use a `my.cnf` for restores, it holds the old password; delete it.
- **Mail password.** In cPanel, Email Accounts, change the mailbox's password, then `MAIL_PASSWORD` in `.env` (in double quotes, see step 4 of "Setting up a new environment"), and rebuild the config cache. Send a test mail (see "When mail does not arrive").
- **Turnstile secret.** In Cloudflare's Turnstile settings for the site, rotate the secret key, then set `TURNSTILE_SECRET_KEY` and rebuild the config cache. Until both match, every log-in is refused. Whether Cloudflare keeps the old secret working for a while after rotating is to confirm.
- **`APP_KEY`.** Only when it may have leaked: it breaks every session and, without care, every two-step log-in (see the warning in step 4 of "Setting up a new environment"). Generate a new key, move the old one into `APP_PREVIOUS_KEYS` and set the new one in `APP_KEY`, then rebuild the config cache. Keep the old key in `APP_PREVIOUS_KEYS` and in the password manager: two-step secrets and backups made before the change still need it. Whether every two-step secret can be re-encrypted under the new key, so the old one can go, is to confirm; until then, a leaked key is only fully dealt with by resetting everyone's two-step log-in.
- **The off-site copy's access and its encryption key**, once the off-site copy is built (see "Copy backups off the server"): how to rotate them is part of its design, `docs/superpowers/specs/2026-12-17-off-site-backups-design.md`.
- **`SEED_PASSWORD`** on staging: change it in `.env`; it takes effect at the next staging reset.
- **The cPanel account password** is the host's; change it in cPanel. It reaches everything above.

## When mail does not arrive

On staging, first check the address. After a reset only the `@example.test` log-ins exist, those addresses receive nothing, and "Forgot your password?" answers the same whether or not an address has a log-in. Give a contact your own address and a log-in to test it.

If the address is right, look in `storage/logs/laravel*.log` for the mailer's error. `535 Incorrect authentication data` means the mail server refused the username or password: check that the password works in webmail, that it is quoted in `.env` (see step 4 of "Setting up a new environment"), and that the config cache was rebuilt after the change. Too many failed attempts in a row can make cPanel block the address for a while.

Invitations go out at once, but the forgot mail waits on the queue until the scheduler cron job sends it, so a forgot mail that fails turns up in `$PHP current/artisan queue:failed`, and one that never leaves the queue means the scheduler cron job is not running (see "The scheduler cron job"). Clear failed forgot mails with `queue:flush` and ask for a new link; an old one is no use. To send a test mail by hand:

```
$PHP current/artisan tinker --execute="Mail::raw('Mail test', fn (\$m) => \$m->to('you@example.com')->subject('BMS mail test'));"
```

## The scheduler and the nightly jobs

### The scheduler cron job

The scheduler needs one more cron job per environment, every minute, in cPanel's Cron Jobs. Use the same PHP binary as the deploy cron job (step 7 of "Setting up a new environment"). Staging:

```
* * * * * cd ~/bms-staging.bend.org.au/current && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
```

Production:

```
* * * * * cd ~/bms-production.bend.org.au/current && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
```

The nightly jobs run at 00:15 (`wh:mint-periods`), 01:10 (`register:leavers`), 01:20 (`register:remind-stays`), 01:30 (`core:finish-removals`) and 04:30 (`bms:backup`), Sydney time. We keep them out of 02:00 to 03:59: the night daylight saving ends, 02:00 to 03:00 happens twice, and the night it starts that hour is skipped, so a job there may run twice or late. A new nightly job goes outside those hours too, and must do no harm if it runs twice. Each module schedules its own jobs from its service provider with `NightlyJobs::add()`, which adds the lock, the failure mail and the module switch: a switched-off module's jobs do not run. Each one holds a lock for up to two hours, so it never runs twice at once. At 00:45 `queue:prune-failed` drops failed queue jobs older than a week (`failed_jobs_keep_hours`), so a forgot mail that could not be sent does not keep its address for long.

The same cron job sends the "Forgot your password?" mail. The page puts a job on the database queue (`QUEUE_CONNECTION=database`, the default) and answers at once, so that the response takes the same time whether or not the email has a log-in. Every minute the scheduler runs `queue:work --stop-when-empty`, which makes the link and sends the mail. A forgot mail therefore arrives up to about a minute after the request, and if the cron job does not run, no forgot mail goes out. The work-hours mails (a new task or board job for the convenors, a declined task, a claimed board job) wait on the same queue, one job per recipient, so nobody's request waits on the mail server; one that cannot be sent is written to the audit trail (`task_mail_failed`, `board_mail_failed`). The groups' mails (a request to join a group, and the answer to it) wait on the same queue, so they too go out only while the scheduler cron job runs. Invitations and the other notices are still sent straight away. The mailer gives up on a mail server that does not answer within `MAIL_TIMEOUT` seconds (20 when unset).

### Where the mails from the server go

Three things can send mail about the servers, and they go to different places:

- **A nightly job that fails** (`wh:mint-periods`, `queue:prune-failed`, `register:leavers`, `register:remind-stays`, `core:finish-removals`, `bms:backup`) mails the addresses in `BMS_OPS_EMAIL` in the environment's `.env` (comma-separated; rebuild the config cache after changing it). The mail names the job, the environment and the time, and nothing else; the error is in `storage/logs/laravel.log`. A job that waits for the first version of its policy (`wh:mint-periods`, `register:leavers` on a new site) is not a failure: it logs a warning and shows a note on the Admin pages instead, and mails nobody. With no address set, the failure is only logged, and `bms:check-config` warns about it. The minute-by-minute queue worker is the one scheduled job that mails nobody: a mail it cannot send stays in `failed_jobs` (see "When mail does not arrive").
- **The deploy cron job** prints nothing when all is well. cPanel's cron mails whatever a job prints to the address set at the top of the Cron Jobs page ("Cron Email"), so a mail from it means something to look at. Check that this address is one somebody reads. Its log is `storage/logs/deploy.log`.
- **The scheduler cron job** sends its output to `/dev/null`, so cPanel never mails about it. A job that fails says so through `BMS_OPS_EMAIL` instead.

Nothing mails when the scheduler cron job stops running altogether. The Admin pages then show a warning to everyone on them once no nightly backup has succeeded for 36 hours (`backup_warn_after_hours` in `config/bms.php`), which is also what a backup that fails night after night looks like. A deploy's backup does not count, so frequent deploys do not hide a nightly job that never runs. A failed backup also writes a `backup_failed` entry in the audit trail. A ping to an outside "dead man's switch" service after each good backup would catch a stopped cron sooner; we have not set one up.

### The nightly work-hours job

The job `wh:mint-periods` (00:15, run by the existing scheduler cron) makes the work-hours periods, each with the policy version in force. Until the first Work Contributions version is in effect it waits: it prints and logs one line saying so, the Admin pages show it, and it ends without an error, so nobody is mailed (#337). It works by itself once that version is in effect. A version in effect that lacks a setting the job needs is a real failure and mails as usual.

### The nightly leavers job

The nightly job `register:leavers` (01:10, run by the scheduler) needs three policy settings: `core.leaving_user_months`, `core.groups_not_leaving` and `core.leaving_grace_days`. All three sit in the BMS Application Policy. On staging the reset seeds a made-up version of it, so nothing needs entering there. On production, enter all three in the Application Policy (Admin, Policies) before the job's first night: `core.leaving_user_months` is the number of months a leaving user keeps their log-in (today's value is 3), and `core.groups_not_leaving` lists the access-group keys whose members are never treated as having left (`auditors,bookkeepers`), and `core.leaving_grace_days` is the number of days after someone's last day here before the job treats them as having left (0 to 90; the made-up staging value is 14), so a move within Bend entered as a move-out and a later move-in does not cost anyone their groups. A system admin is never treated as having left either. A version accepted before this setting existed holds it blank, which counts as missing. Until the first version of the Application Policy is in effect, the job waits each night as `wh:mint-periods` does, without a failure mail. Once a version is in effect, a missing one of the three stops the job with an error naming it, which mails the operations address, and nothing changes.

The job warns nobody before it acts and mails no officer about what it did (#325). What it did is listed under Register, Leavers (`/register/leavers`), for whoever may see the register and its contacts (auditors included): who became a leaving user, their last connected day and the grace days applied, the community groups and access groups they left, and whose log-in was switched off and after how many months. The page reads the job's own audit entries, newest first, a month back unless other dates are chosen, and prints. Entries the job wrote before #325 lack the grace days and groups, and show them as not recorded.

## Backups

The app saves a backup every night at 04:30 (`php artisan bms:backup`, run by Laravel's scheduler), and every deploy takes one just before it migrates (see "What a deploy does"). Each backup is two files in `<app root>/storage/backups/`, readable only by the cPanel user:

- `bms-YYYYMMDD-HHMMSS.sql.gz`, a gzipped dump of the database. The transient tables (`sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `password_reset_tokens`; the list is `backup_structure_only_tables` in `config/bms.php`) are in it with their structure only, never their rows: sessions can hold a two-step secret for a few minutes, reset tokens are live links, and the rest is rebuilt by itself. A restored site therefore logs everyone out.
- `bms-YYYYMMDD-HHMMSS-files.tar.gz`, a tar of `storage/app/private`: the adopted policy PDFs, the scanned paper sheets and the board photos. Restore it with the dump that has the same time, or rows will point at files that are not there.

A deploy's backup is taken while the site is in maintenance mode, and is named `bms-predeploy-YYYYMMDD-HHMMSS` instead (with the same two files); a backup run by hand while the site is down gets that name too. Only the newest 5 of those are kept (`backup_keep_pre_deploy` in `config/bms.php`), however many deploys a day brings, so they do not fill the hosting quota. Every backup, of either kind, older than 30 days (`backup_keep_days`) is deleted by the same command. Each run, and each failure, writes an audit entry. A failure's entry says only what went wrong in general terms (for example `mysqldump exited with code 2`); the program's own message, which can name the database user and host, goes to `storage/logs/laravel.log`.

CI checks the backup on every pull request: `scripts/test-backup-restore.sh` backs up a seeded database with the real `mariadb-dump`, restores it into a second database, compares the two, and runs `bms:audit-check` on the copy. In Sail run it with `DB_HOST=mariadb DB_USERNAME=sail DB_PASSWORD=password DB_DATABASE=testing_<name> bash scripts/test-backup-restore.sh` inside the container.

The database user needs no special privileges beyond reading its own database (the dump runs with `--no-tablespaces`, because shared hosting users lack the PROCESS privilege). If `mysqldump` is not on the cron job's path, set `BACKUP_MYSQLDUMP` in the environment's `.env` to its full path. To check it works, run `php artisan bms:backup` over SSH once and look at `storage/backups/`.

### What the backups do not hold: `.env` and `APP_KEY`

`.env` is not in any backup, and it must not be: it holds the database and mail passwords and `APP_KEY`. Without `APP_KEY` a restored database is of little use, because every two-step log-in secret is encrypted with it (see the warning in "Setting up a new environment"). So keep a copy of each environment's whole `.env`, `APP_KEY` included, in the committee's password manager, as a secure note per environment, and update it whenever `.env` changes on the server. Never put `.env` or `APP_KEY` in the off-site copies below, in email or in the repository.

### Copy backups off the server

A backup on the same server does not help if the server or the hosting account is lost. Today there is no off-site copy: the backups exist only in `storage/backups/` on the server. The copy is designed in `docs/superpowers/specs/2026-12-17-off-site-backups-design.md`: after each backup, the server encrypts both files and uploads them to a Cloudflare R2 bucket that keeps them 30 days and lets nothing delete them before then (`bms:backup-key`, `bms:backup-decrypt` and the `BACKUP_OFFSITE_*` settings). None of that is built yet. It is built with production, before go-live, and this section then describes how to set it up and check it (item 8 of the go-live checklist).

Staging needs no off-site copy: its data is made up, or a copy that is wiped after a review.

### Restore drill on staging

Do one restore on staging before go-live, and again after any change to the backup or the database layout, and write down how it went. On the staging server, over SSH (`APP_ROOT=~/bms-staging.bend.org.au`, `PHP=/usr/local/bin/php`):

1. Note the time. Run `$PHP current/artisan bms:backup` and note the two file names it prints.
2. Make a visible change, for example add a made-up contact, so you can tell the restore worked.
3. `$PHP current/artisan down`.
4. Restore the dump as in "Restoring a backup", into the staging database, and unpack the files over the old ones: `tar -xzf storage/backups/bms-<time>-files.tar.gz -C "$APP_ROOT/storage/app"`.
5. `$PHP current/artisan bms:audit-check` must say the chain is intact. Then `$PHP current/artisan up`.
6. Log in (everyone has to, the sessions were not in the backup), check that the made-up contact from step 2 is gone, and open a policy PDF and a paper-sheet scan.
7. Record the date, who did it, the backup's name, how long it took and anything that went wrong, in the issue for the drill or in the committee's notes. Fix this document where it was wrong.

Once the off-site copy is built, do the same with one of its copies: decrypt it on your own machine, upload it to staging, and restore that, so that the whole way back has been walked once.

### Restoring a backup

Put the database in a known state first (an empty database, or the one you mean to overwrite), then, over SSH:

```bash
gunzip -c bms-YYYYMMDD-HHMMSS.sql.gz | mysql --defaults-extra-file=/path/to/my.cnf <database name>
```

`my.cnf` is a private file (chmod 600) with a `[client]` section holding `user=`, `password=` and `host=`, so the password stays out of the shell history and the process list. Delete it afterwards. Then unpack the files tar with the same time into `storage/app` (`tar -xzf bms-YYYYMMDD-HHMMSS-files.tar.gz -C <app root>/storage/app`), which recreates `storage/app/private`. Check the audit trail with `php artisan bms:audit-check` after a restore. On a new server, `.env` comes from the password manager; its `APP_KEY` must be the one the backup was made under.

### Restoring the uploaded files and `.env`

The uploaded files (policy PDFs, paper-sheet scans, board photos) are only in the `-files.tar.gz` of each backup. Restore them with the dump of the same time, as in "Restoring a backup". If only the files were lost and the database is fine, unpack the newest tar over `storage/app`; files uploaded since that backup are gone, and their rows will point at nothing. The pages then fail for those files only; there is no command that lists them (to confirm whether one is needed).

`.env` is in no backup. Take it from the environment's secure note in the password manager, write it to `APP_ROOT/.env` with `chmod 600`, and rebuild the config cache. Its `APP_KEY` must be the one the database was written under, or nobody's two-step log-in works. If the note is older than the last change to `.env`, compare it with "Setting up a new environment" step 4 and run `bms:check-config`.

On a new server, set the account up as in `docs/new-cpanel-account.md`, let the first deploy run, then restore the dump, unpack the files and put `.env` in place before anyone logs in.

## When the audit chain check reports a break

The Audit trail page (Admin) checks the entries written since the last check each time someone opens it, and says when the whole chain was last checked and what that found; `$PHP current/artisan bms:audit-check` checks the whole chain over SSH (it never starts from the last check). While the last check of the whole chain found a break, the page checks the whole chain each time it opens. A break reads `Chain broken at entry N` with a reason: an entry missing or out of order, a link to the previous entry that does not match, an entry changed after it was written, or a trail that does not end where its record of the end says.

BMS itself never changes an entry, so a break means someone changed the database directly, or a restore went wrong. Do this:

1. Change nothing in the database. Do not try to repair the chain: the break is the evidence.
2. Write down the message, the date, and the latest fingerprint `bms:audit-check` prints.
3. Take a backup now with `$PHP current/artisan bms:backup`, and keep its files somewhere off the server, so the state at the time is kept. (The backup itself adds one more entry at the end; that does not hide the break.)
4. Find an older backup whose copy checks intact: restore it into a spare database (on staging, or a second database in cPanel; to confirm with the host that one may be created) and run `bms:audit-check` against it. Then compare entry N and its neighbours between the two. If you have a fingerprint written down from earlier (from a monthly check, say), `bms:audit-check <fingerprint>` says whether the live chain still contains it.
5. If a restore explains it (for example a dump restored on top of a newer database), note what happened in the go-live or incident issue. If nothing innocent explains it, treat it as a breach (below).

The committee decides what follows; record the decision in `docs/decisions.md`.

The nightly check of the whole chain (01:50) mails the operations address (`BMS_OPS_EMAIL`) when it finds a break or a wipe without a removal, every night until a check finds the chain intact (#168). With no address set, it logs an error instead.

## After a suspected breach

Signs: an audit chain break nobody can explain, log-ins in the audit trail from addresses or at times that make no sense, files in the app root that no deploy put there, cron jobs or FTP accounts in cPanel that nobody made, or a warning from the host.

1. **Stop it.** Put the site into maintenance mode: `$PHP current/artisan down`. Tell the committee.
2. **Keep the evidence.** Take a backup (`$PHP current/artisan bms:backup`) and copy it, `storage/logs/` and `deploy-queue/state` off the server. Note the time. Do not delete anything yet.
3. **Shut the doors.** Change every secret in "Rotating secrets", starting with the cPanel account and the FTP accounts, then the database, mail and Turnstile. Remove SSH keys and FTP accounts nobody can account for, and check cPanel's Cron Jobs for lines that are not the two of "The scheduler cron job". Change `APP_KEY` as that section says if the server's files may have been read.
4. **End every session.** Changing `APP_KEY` with the old one left out of `APP_PREVIOUS_KEYS` ends them all; otherwise empty the `sessions` table (`$PHP current/artisan tinker --execute="DB::table('sessions')->truncate();"`), which logs everyone out and holds no records. To confirm before the first time it is needed.
5. **Look.** Run `bms:audit-check`. Compare the app root with a clean release: `scripts/cron-deploy.sh` with the repository's copy, `public/.htaccess` with the repository's, and look for PHP files under `storage/` or `public/` that do not belong. Read the audit trail for log-ins and changes around the time. Ask the host for their access logs.
6. **Come back clean.** Re-run the last deploy from GitHub, so the live release is built fresh from the repository. If the database was changed, restore the newest backup from before the breach (see "Restoring a backup") and re-enter what happened since, by hand, from the audit trail and paper. Then `up`.
7. **Tell people.** The committee decides whom to tell and how. Whether the Notifiable Data Breaches scheme of the Privacy Act applies to Bend is to confirm with the committee; if it does, the clock starts when we suspect the breach. Officers should reset their own two-step log-in if `APP_KEY` may have been read.

Record what happened and what was decided in `docs/decisions.md`, without personal data.

## Removing a person's data

When someone asks for their data to be removed and two officers confirm the request, BMS wipes at once what may go at once: the log-in, phones, notes and files, and in the audit trail the phones, notes and IP addresses. Someone who was never on the NA Roll and never received bills is wiped completely there and then. For everyone else the name, email and address wait, and `php artisan core:finish-removals`, which the scheduler runs every day at 01:30, wipes them. It finishes a request only when its waits are over: Finance Team has said the bills are settled (and said so after the last work-hours period the person was in closed and after their final account was done), and the years the roll is kept have passed since the person left the roll. It works the keeping period out again each night from the setting in force, so raising the setting makes a request wait longer. A request still waiting is left alone.

The scheduler cron job sends its output to `/dev/null`, so nobody sees what the job prints. What matters goes to the log, `storage/logs/laravel.log`, as well: a request the job cannot finish (`Removal request could not be finished`, with the request's number and the kind of error, never its message, which may hold the person's data) and the missing keeping period. The other requests still go on, and the command exits with a failure. A database error on a page is logged the same way, with its query but without the values in it.

The keeping period is the setting `core.roll_keep_years` in the BMS Application Policy, a whole number of years from 1 to 100. It starts blank in production. A blank setting is never read as zero: the job leaves that request waiting and logs that the setting is not set. Someone with the right to settle policies must set it in an accepted version of the policy before any roll data is ever wiped.

The log keeps what it is given until the file is deleted. So that it ages out like the backups, set `LOG_STACK=daily` and `LOG_DAILY_DAYS=30` in `.env`: the log then starts a new file each day and deletes files older than 30 days.

Backups keep removed data until they age out. A person removed today is still in every backup made before today, and those backups are deleted after 30 days (`backup_keep_days`). Copies taken off the server by hand (after a suspected breach, say) are ours to delete by hand. The planned off-site copy will age out by its bucket's own 30-day rule (see "Copy backups off the server"). If we restore a backup, we must check it for people removed since it was made and remove them again.

## The first log-in on production

Production has no reset workflow, and every seeder refuses to run there, so nothing makes a log-in for us. Before go-live, someone with SSH access to the server does this once, in the current release's folder, in this order:

1. Make sure the database holds exactly the current tables. BMS refuses `migrate:fresh`, `db:wipe` and the other commands that drop tables on production (#167), so this is done in cPanel. If production was deployed before the contacts rebuild, or ever held tables from testing, drop the production database in cPanel's MySQL Databases and create it again with the same name, add the same user to it with all privileges, then run `php artisan migrate --force`. On a database that has only ever had the current releases deployed to it, the deploys have already run the migrations, and `php artisan migrate --force` just says there is nothing to migrate. Never drop the database after go-live.
2. Make the first log-in with `php artisan bms:first-login <email> <first name> <last name>`, for example `php artisan bms:first-login officer@example.test Made-up Officer`. It makes a system admin, who can do everything and sets up the access groups. When no access group exists yet, it asks "Create the starter access groups?" (the default is yes), and answering yes makes the seven starter groups (Finance Team, Admin Team, Bookkeepers, Convenors, Residents, House-sitters and Auditors) so nobody builds them by hand. It works only while nobody has a log-in, so it cannot be used to add a second one later. It types no password: the system admin gets the usual invitation email. If the mail does not go out, it makes nothing and says so; fix the mail settings in `.env` and run it again.
3. The system admin opens the log-in page, chooses "Forgot your password?" and types the email the invitation went to. BMS then mails a link that works once, for 24 hours (up to a minute later, see "The scheduler cron job"), and the system admin chooses their password there.
4. Production starts with no policy versions. Before go-live, someone in a group with the right to draft (Finance Team) enters, and a different person with the right to review (Admin Team or Finance Team) accepts, the first versions of two policies on the Policies page (Admin, Policies): the BMS Application Policy and the Work Contributions Policy. The Application Policy carries the three leaving settings (`core.leaving_user_months`, `core.groups_not_leaving` and `core.leaving_grace_days`, see "The nightly leavers job"). The Work Contributions Policy must be in effect from the first day of a work-hours period under its own period pattern; no work-hours period exists before it. Because these are the first versions, their start date may lie in the past, so a version starting 1 January can still be entered and accepted after go-live has slipped a week. Every later version must start today or later, and a first version that has taken effect can no longer be withdrawn, so check its start date before accepting it. Until the first Work Contributions version is accepted, the work-hours pages show "There is no work-hours period yet".

   The register can be entered before or after then: a move-in dated before the first version (a resident who moved in years ago) is checked against that version's roles. The system admin first gives a second person a log-in on the Contacts page and adds them to a group that can draft or review, so that two people can do the drafting and the reviewing. A system admin passes every check that a group can grant, but a policy's reviewer is still never its author.
5. Make a second system admin: open their contact's page and set the log-in flag to system admin. BMS should always have at least two, so that nobody is locked out; while there is only one, every system admin sees a warning at the top of the Admin pages. A system admin who forgets their password uses "Forgot your password?" on the log-in page, like everyone else, so a lone system admin is not stuck either. Two are still wise, because a second one can fix a mistake in the first one's log-in. The last system admin cannot be removed or made an ordinary user.
6. Then the old BMS is imported (see "Importing the old BMS"), which brings the contacts, the register and the work hours, and gives a log-in to everyone who lives on or owns a lot. The officers add whoever is missing on the Contacts page, give the other log-ins there, and move people into other access groups.

### If every system admin is gone

BMS has no root log-in and no secret in `.env` for this. If every system admin is gone for good, someone with SSH runs, in the current release's folder, `php artisan bms:make-system-admin <email>`. It makes an existing, active log-in a system admin and writes an audit entry saying it was done from the server. It refuses an email nobody has, an organisation, a contact without a log-in, a leaving user and a log-in that is switched off, and says which. `bms:first-login` is only for the very first system admin on an empty database.

The same command is the way in when the only system admin has lost access to their mailbox, because "Forgot your password?" sends its link to that mailbox. Anyone who still reads their mailbox does not need it.

Someone who had no log-in for a while and has lost both their password and the mailbox they last confirmed (the address a password was last set from) cannot get back in by "Forgot your password?". A system admin changes their email on the contact page and gives the log-in on the same page, typing a reason in the box that then appears. The address they last confirmed gets a notice with the reason, the audit trail records it as `login_reinstated_elsewhere`, and the invitation goes to the new address; once they set a password from there, that address is the confirmed one. Without a reason BMS refuses, and nobody can do this for their own log-in (#344).

A system admin who has lost their phone and their recovery codes asks another system admin to reset their two-step log-in on their contact page. Nobody can reset their own. If there is no other system admin, someone with SSH runs, in the current release's folder, `php artisan bms:reset-two-step <email> "<reason>"`. The same command works for anyone when no system admin can do it. Like `bms:make-system-admin`, it writes an audit entry saying it was done from the server, and it mails the person, as a reset on the page does. At their next log-in the person sets up two-step log-in again.

## Importing the old BMS

Before go-live we bring the register and ten years of work hours across from the old BMS, so that a resident who logs in finds their hours where they left them. We import once, into production's new database: people, lots, owners, households, who lived where and when, the old work categories (as groups, projects and tasks), the old periods and every work entry. Electricity is not imported; the old BMS never held data for it. The design is `docs/superpowers/specs/2026-12-20-old-bms-import-design.md`.

Everything is done from your own machine with one script, `scripts/import-old-bms.sh`, so nobody types an artisan command. The script never goes to the server itself (`scripts/` stays out of the release). It always runs the check first, which reads the files and writes nothing, not even an audit entry, and it writes only after a check with no problems and a `y` to "Write the import now? [y/N]". Nothing in a check or a write sends mail (no invitations, no notices), so the import can be tried as often as needed.

### Exporting the CSV files

The old BMS's data leaves as eight CSV files: `people.csv`, `lots.csv`, `lot_owners.csv`, `households.csv`, `occupants.csv`, `work_categories.csv`, `work_periods.csv` and `work_entries.csv`. `scripts/old-bms-export/` holds the SQL for each, and its `README.txt` says how to export them from phpMyAdmin as UTF-8, with `NULL` for an empty value. `lots.csv` comes with an empty `unit_entitlement` column, because the old BMS never stored it. We may fill it in from the strata plan; a lot left blank is imported with 0, the check says how many, and we set each on its lot page afterwards.

The files hold real personal data. Keep them in a folder outside the repository, never commit them, put them on staging only as in "Real data on staging for a review", and delete your copies once production is imported. The script refuses a CSV folder inside the repository unless git ignores all eight files there, so a stray `git add` cannot take them in (`For Carsten/`, for one, is not ignored). A local run also refuses a CSV folder inside `storage/app/private/import/`, because it empties that folder before copying the files into it.

### Trying it locally

We try each export on our own machine first and look through the result in the browser, because a local run takes a minute and a run on the server is a much longer round trip. A local run needs four values in your own `.env`: `IMPORT_ADMIN_EMAIL`, `IMPORT_ADMIN_FIRST_NAME` and `IMPORT_ADMIN_LAST_NAME` for the system admin who runs the import, and `SEED_PASSWORD`, which becomes that admin's password. They stay in `.env`, so no real name or address goes into the repository. Then, with Sail running:

```bash
scripts/import-old-bms.sh local <csv-folder> --fresh --access-group residents
```

The script copies the eight files into `storage/app/private/import/`, which git ignores, emptying it first. `--fresh` then rebuilds the local database with `migrate:fresh`, which deletes everything in it, and runs `Modules\WorkHours\Seeders\ImportPreparationSeeder`. The seeder leaves only what the import needs: the admin from `.env`, the `residents` access group, and an accepted first version of the BMS Application Policy and the Work Contributions Policy, in effect from the first day of the earliest period in `work_periods.csv`, with `wh.carry_over` set to `none`, `wh.household_offset` set to `yes`, and the other settings as the usual seeders make them. The Work Contributions Policy gets a further version from each period in which the old rate per hour (`sapphs_per_hour`) changed. Organisations pay for all hours and the hours worked are passed on, in every period (#449). None of the made-up log-ins or demo data is there, so what you see afterwards is the old data and nothing else. (The seeder lives in Work hours, not Core, because it names a Work hours setting, which Core may not.) Then the script runs the check as the admin and asks whether to write. Log in as the admin with `SEED_PASSWORD` and look at a few lots, the task lists and the work-hours periods.

Without `--fresh` the script imports into the local database as it is, which the check refuses unless its register and work hours are empty. Without `--access-group` it asks for the key.

A trial on a `--fresh` database is not quite production. The seeder makes the policy versions with the made-up values the other seeders use (`PolicySeeding`), apart from Bend's own rules (`wh.carry_over`, `wh.household_offset`, the old BMS's rates per hour and how organisations are billed), while on production we enter the real values by hand. So the warnings about hours that differ from the policy, and the figures stored when a period is marked billed, will not be the same locally as on production. Before the production run we therefore do one rehearsal locally on a database shaped like production's: `migrate:fresh` without the seeder, `bms:first-login` with the starter groups, the officers in their access groups, the groups we will have built by hand on the Groups page, and the two policies entered with their real values, as on production. Then the script without `--fresh` imports into that, and what the check and the write report is what production will report.

### What the check reports

The check prints problems, which stop a write, and warnings, which do not. The problems are a missing file or column, a line that is not UTF-8, a reference to an id that is not in its file, two people with one email (a deleted or inactive old user counts too, since the import would make them one contact), an owner or occupant with no start date, an entry dated before the first Work Contributions Policy version, a closed old period whose new period has billing off or has not ended yet, an access-group key that names no current access group or names one that only reads (the Auditors), a register or work hours that already holds data, and a `--as` who is not an active system admin. The check also reports, as problems, values that would otherwise stop the write part way: a unit entitlement that is not a number, negative or too large, a date that is not a date, an end before its start, a lot or street number too long to keep, a name, email or phone number too long for the contact, and hours that are not a number or more than an entry holds.

The warnings list what to look at in the new system afterwards: lots with several current owners (the longest-standing one receives the invoices), the owner of the lots marked `is_chl`, who comes in as an organisation with no log-in and with its work hours deal from the earliest period (name the person Bend writes to on its contact page), or the `is_chl` households whose owner cannot be one and which are set up by hand, any other owner who never lived on a lot and has no last name, who comes in as an organisation without a deal (#451), the old group users left out, lots with no unit entitlement (imported with 0), old periods that are not exactly one new period, old hours that differ from what the policy owes, entries filed under a period that does not hold their date (they count in the period of their date), notes cut to 255 characters, descriptions cut to the 160 characters of a task name, entries of no hours or with no date left out, a Coordination Committee about to be added, a top-level category that is the committee itself (its sub-categories become teams under it, and what was filed on it goes to its team "General"), and each period that will be marked billed. It also warns of a file with text that looks encoded twice, such as "Ã«" where the name has "ë" (UTF-8 kept in a latin1 column and converted once more on export), with the number of such lines and the first: export that file again, or look at those names, before the write. Read the list of periods to be marked billed before every write: it is what the Treasurer can no longer change, and an import run later than planned could include a half-year nobody meant to close.

### Who gets a log-in

An imported person gets a log-in only if the old user was active, not deleted and not a group user, has an email, and owns or lives on a lot on the day of the import. Nobody gets a password or an invitation: each person uses "Forgot your password?" on the log-in page with their usual email, in any case. Every imported log-in joins the access group named with `--access-group`; `residents` is the one meant, and officers move people into other groups afterwards. The system admin running the import is never added to it, because nobody changes their own group memberships (rule 8 in `CLAUDE.md`). The same rule keeps a read-only group apart from every group that changes things, so a person already in one (an auditor who is also a resident) is left as they are: the import gives them no log-in they did not have and does not add them to the access group. The check names them as a warning, and a system admin decides about them afterwards.

An old group user (`is_group`) is left out: in the old BMS it was an access group, never a person or an organisation, so it becomes no contact, and the check lists each one. A row of another file that names a group user (an owner, a stay, an entry) stops the check, because the import would have nowhere to put it. A person whose email matches a contact already there (often the admin running the import) is matched to that contact, which keeps its own details and gets only the blanks filled in.

### Importing into production

Production is imported once, into a fresh database, before go-live. First make the starting point as in "The first log-in on production": the migrations, `bms:first-login` (answering yes to the starter access groups, which brings `residents`), and the first versions of the two policies entered and accepted, with the Work Contributions version in effect from the first day of the earliest old period and `wh.carry_over` set to `none`. Only a policy's first version may start in the past, so on production one version, with one rate per hour, covers every imported period: the earlier periods cannot have the old rate, as they do locally and on staging (#449). Groups built by hand on the Groups page before the import are kept: the import uses a group of the same name under the same parent instead of adding one.

Then, from your own machine (the host accepts SSH only from allow-listed addresses):

```bash
export BMS_PRODUCTION_SSH=<user>@<host>     # or a Host from ~/.ssh/config; never commit it
scripts/import-old-bms.sh production <csv-folder> --as <system admin's email> --access-group residents
```

The script checks that the server's PHP, `/usr/local/bin/php`, reports version 8.5. It then reads `APP_ENV` from the app root's `.env` and stops unless it says `production`, so that real personal data never lands on staging, even for a moment, when `BMS_PRODUCTION_SSH` or `BMS_PRODUCTION_ROOT` points at the wrong place. It makes a folder `storage/app/private/import-<UTC time>` in the shared `storage/` under the app root, readable only by the account, copies the eight files into it over SSH (one `ssh … cat` each, rather than `scp`, whose quoting of a remote path differs between its two modes), and runs the check and then the write there with the live release: `cd ~/bms-production.bend.org.au && /usr/local/bin/php current/artisan bms:import …`. When it ends it removes the folder, whether the import finished, failed or was interrupted with Ctrl-C (but see below on Ctrl-C during the write). If it cannot reach the server to do that, it says so, and you remove the folder by hand. `BMS_PRODUCTION_PHP` and `BMS_PRODUCTION_ROOT` override the PHP and the app root. Every row the import writes has its audit entry like any other change, made by the `--as` admin, and the run adds one entry of its own at the start and one at the end, with the counts.

The script refuses any target but `local`, `staging` and `production`.

### Real data on staging for a review

Staging normally holds made-up data. For a review it can hold a copy of the old BMS's data instead, when the owner has decided so and every reviewer may see that data anyway (#430). A copy of the real roll on a test site has two dangers beyond who looks at it: BMS might mail residents who know nothing of the review, and residents might log in to the wrong site and record their hours there. One setting covers both. Staging mails only the addresses in `BMS_STAGING_MAIL_TO` (and `BMS_OPS_EMAIL`), and since an imported person has no password and gets one only through a mailed link, nobody else can log in. A mail to anyone else is not sent, and where the sender writes an audit entry, it says that the mail failed.

First set these in the `.env` on the staging server:

| Setting | Value |
| --- | --- |
| `BMS_STAGING_MAIL_TO` | the reviewers' email addresses as they are in the old BMS, comma-separated, and the import admin's own: being a system admin does not put anyone on the list |
| `TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET_KEY` | staging's own keys from Cloudflare, not the test keys |
| `IMPORT_ADMIN_EMAIL`, `IMPORT_ADMIN_FIRST_NAME`, `IMPORT_ADMIN_LAST_NAME` | the system admin who runs the import |
| `SEED_PASSWORD` | a new password of 12 characters or more that no tester has been given: it becomes that admin's password |

Try the same export locally first ("Trying it locally"), because the check on staging can run only after its database is emptied. Then, from your own machine, and not while a deploy is running:

```bash
export BMS_STAGING_SSH=<user>@<host>     # or a Host from ~/.ssh/config; never commit it
scripts/import-old-bms.sh staging <csv-folder> --access-group residents
```

The script rebuilds the config cache and asks the server whether the settings above are in place (`bms:import --ready`). If they are not, it stops there, with nothing copied or deleted. Otherwise it asks before it deletes anything. After a `y` it copies the eight files, closes the site, empties the database, prepares it as a local `--fresh` run does (with all seven starter access groups, since the officers among the reviewers need them), runs the check, asks again, and imports. However the run ends, it removes the files and brings the site back up, with one exception: if it is cut off (Ctrl-C, a lost connection) while the server is working on the database, the site stays closed, because that work may still be going on. Wait a few minutes and run the script again. The policy values are the made-up ones of the seeders apart from two of Bend's rules, so amounts of money on staging mean nothing.

Log in as the import admin straight away and set up two-step log-in. Then put the reviewers who need the officers' pages in their access groups on the *Access groups* page. A reviewer who does not live on or own a lot was imported without a log-in and has to be given one. The auditors' group only reads, so somebody in Residents has to leave that group before joining it. To add a reviewer later, add the address to `BMS_STAGING_MAIL_TO` and rebuild the config cache as in "Changing `.env` on a running site".

#### Converting an older import without a wipe

Staging was filled before the import learned to name a task after each description (#442) and to set up organisations, their deal and the old rate (#448, #449, #451). Importing again would delete what the reviewers have typed in, so a one-off command converts the imported data in place instead (#454). Groups, members, roles, two-step set-ups and hours recorded since the import stay as they are. An owner who becomes an organisation loses their log-in. Run it once, on the server, and not while a deploy is running:

```bash
cd ~/bms-staging.bend.org.au || exit
PHP=/usr/local/bin/php
$PHP current/artisan wh:convert-old-import --old-rate=20 --new-rate-from=2020-07-01 --check
$PHP current/artisan down --retry=60
$PHP current/artisan wh:convert-old-import --old-rate=20 --new-rate-from=2020-07-01
$PHP current/artisan up
```

Both runs ask which organisation has the work hours deal. The first writes nothing and lists what would change. The second takes a backup, then converts, which took half a minute on our own machine. If it stops part way, run it again before opening the site: it does only what is left. To undo it, restore the backup it took ("Restoring a backup"). The command refuses production, and goes when the review ends.

When the review ends, wipe it:

1. In the staging `.env`, change `SEED_PASSWORD`, set `BMS_STAGING_MAIL_TO` to the people testing with made-up data (or to nothing), and rebuild the config cache as in "Changing `.env` on a running site". This comes first because the reset gives the made-up log-ins, one of them a system admin, the password it finds there.
2. In GitHub, run "reset staging data" on `develop` (see "Resetting staging data"). This replaces the database with made-up data.
3. On the server, delete what the reset leaves behind: the backups, which are not encrypted, the uploaded sheets and photos, and the logs. The command says `deleted` or `NOT deleted`.

   ```bash
   cd ~/bms-staging.bend.org.au && /usr/local/bin/php current/artisan env | grep -q staging && rm -rf storage/backups/bms-* storage/app/private/* storage/logs/*.log && echo deleted || echo "NOT deleted"
   ```

The order of the last two matters: a backup made between deleting the backups and the reset would hold the real data again.

### If the write stops part way

The write saves in transactions of 200 rows, so that the rest of the site never waits long for the audit trail, which means that a failure leaves behind what was already committed. Unlike other batch jobs it does not try a batch again after a deadlock, since a second attempt could lose the changes to contacts it had already saved and count its rows twice; a deadlock stops the import like any other failure. A second run on top would double everything, so the check refuses it: the register is no longer empty. BMS never deletes, so the only way back is an empty database. Locally that is the next run with `--fresh`. On production, before go-live, first make sure the write has really ended. Ctrl-C during the write ends the script and its SSH connection, and the script removes the CSV folder, but the import's PHP process on the server may go on writing for a while (we do not give SSH a terminal, so the interrupt is not passed on). Look for it over SSH with `ps -u "$USER" -o pid,etime,args | grep '[b]ms:import'`, and wait until it has gone, or end it with `kill <pid>`. Then drop the database and create it again in cPanel as in step 1 of "The first log-in on production", make the first log-in and accept the two policies again before the next try. After go-live the import is never run again.

## Blocked addresses

Ten failed log-ins from one address within any 15 minutes, across any accounts, block that address from the log-in and password pages for 24 hours. An IPv6 address is counted with the rest of its /64 range, which is what one household normally gets. People in a group with the right to manage blocked addresses (Finance Team and Admin Team, and system admins) find "Blocked addresses" under Admin in the top bar, where they can lift a block with a reason; while a block is in force, Admin carries a red count badge so they notice it.

Everyone behind one shared public address shares its count. If the neighbourhood's own internet connection gives all of Bend one address, ten typos by different residents block all of them, officers included, for a day. Find that address (log in from the community connection and look at the audit trail) and put it in `BMS_IP_WHITELIST`. Do this before the bulk invitations go out: every new person gets in through "Forgot your password?", and from one shared connection only 5 requests an hour would get through unless the address is whitelisted.

If the officers are blocked themselves and nobody logged in can lift the block, lift it over SSH, in the current release's folder:

```bash
php artisan bms:lift-ip-block <address> "<reason>"
```

The address is the one on the block, as the audit trail shows it (for IPv6, the `/64` range or any address in it). The command writes an audit entry like the page does. Removing a person's data leaves blocks alone: the block keeps its address and stays in force, because once the person's sessions and the trail's links to them are wiped, nothing ties the address to them.

The breached-password check asks Have I Been Pwned for the first five characters of the password's SHA-1 hash, never the password itself. If the service cannot be reached, Laravel lets the password through rather than stopping the resident; the length rule still applies.

## Visitor addresses and proxies (#246)

The log-in throttle (30 log-in attempts a minute from one address), the limit of 5 "Forgot your password?" requests an hour and the 24-hour block after 10 failed log-ins all count by the visitor's IP address. They rest on one fact about the host that the code cannot see: whether PHP is talked to directly by the visitor's browser, or by a proxy in front of it. If a proxy sits in front and BMS does not know it, every visitor arrives with the proxy's address, so they all share one count, and ten typos by anyone lock everybody out for a day. If we told BMS to believe the `X-Forwarded-For` header from anyone, a visitor could put any address there and never be blocked.

So BMS believes the header only from the proxies listed in `TRUSTED_PROXIES` in `.env` (`config/trustedproxy.php`). It is empty by default, which trusts nobody, and that is right for a host where PHP sees the visitor directly. A wildcard (`*`) is ignored on purpose.

Check the fact once on staging, and again on production before go-live and whenever something changes in front of the site (Cloudflare's proxy switched on, say):

1. Find your own public address (search "what is my IP" in a browser).
2. Make one failed log-in on the site.
3. Open the Audit trail as an administrator and look at the IP address in the failed log-in's entry.

If it is your own address, nothing needs doing; write the date and the result below. If it is someone else's, a proxy is in front of PHP and that address is the proxy's. Find out from the host (or from Cloudflare's published list, if it is Cloudflare) which addresses its proxies use, put them in `TRUSTED_PROXIES`, comma-separated, as single addresses or ranges (`10.0.0.1,192.0.2.0/24`), rebuild the config cache (see "Changing `.env` on a running site"), and check again. Never list more than the proxy's own addresses: any address in the list can claim to be any visitor.

Result of the check: **PHP on the host sees the visitor's own address.** Checked on staging and confirmed by the owner on 17 Dec 2026; production is on the same host. `TRUSTED_PROXIES` stays empty. Check again only when something is put in front of the site, such as Cloudflare's proxy (#246).

BMS also answers only to the host name in `APP_URL` (`trustHosts` in `bootstrap/app.php`), so a request carrying another site's name in its `Host` header gets an error, never a page or a link built from that name. That is one more reason `APP_URL` must be exact.

## HTTPS and security headers (#234)

`public/.htaccess` sends every plain HTTP request to the same address over HTTPS (301), so it needs a working certificate on the subdomain (cPanel's AutoSSL). cPanel's own "Force HTTPS Redirect" switch under Domains does the same and may be left on as well.

Every page in the `web` route group carries `X-Frame-Options: DENY` with `Content-Security-Policy: frame-ancestors 'none'`, `X-Content-Type-Options: nosniff` and `Referrer-Policy: same-origin` (`modules/Core/Http/Middleware/SecurityHeaders.php`). On production and staging (`APP_ENV` in `bms.hsts_environments`) it also sends `Strict-Transport-Security` with `bms.hsts_max_age`, a day for now. Raise it to a year (31536000) once HTTPS has run without trouble for a few weeks; lowering it later only helps browsers that come back after the old value ran out.

`public/.htaccess` sets the same frame, sniffing, referrer and HSTS headers (HSTS over HTTPS only) for what never reaches the `web` group: static files, Apache's own error pages, the 503 page of maintenance mode, `/up` and unmatched 404s. It needs Apache's `mod_headers`, which cPanel hosts have. When you change a value in the middleware or `bms.hsts_max_age`, change it in `.htaccess` too; `SecurityHeadersTest` fails until they agree.

The full content security policy (scripts, styles and frames from the site itself and from Cloudflare Turnstile, script and style tags with the page's nonce) goes out as `Content-Security-Policy-Report-Only`. Browsers block nothing yet. They post what they would block to `/csp-report` (by `report-uri`, and by `report-to` through the `Reporting-Endpoints` header), which writes one error per report (a server logs at `LOG_LEVEL=error`, so a warning would be lost; before #440 it was, so an empty log from before then says nothing), `Content security policy report`, to `storage/logs/laravel.log`: the page's path (a long token in it replaced by `{token}`), the directive, the blocked origin or keyword (`inline`, `eval`), and the script's path and line. It takes no session or cookie, and one address may post `bms.csp_reports_per_minute` reports a minute. Reports from browser extensions (a `chrome-extension` or `moz-extension` source) are not ours and can be ignored.

When to enforce: once production has run for four weeks with no report from our own pages, and in that time people have used every module (log-in with Turnstile, two-step log-in, work hours, the policy pages, the Admin pages), rename the header in `SecurityHeaders` to `Content-Security-Policy`, drop the separate `frame-ancestors` header there, and change the `Content-Security-Policy` line in `public/.htaccess` to match (or remove it there and its test). Keep `report-uri` and `report-to`, so a blocked script still shows in the log. `scripts/smoke-test.sh` checks the headers and the redirect after every deploy.

Every page made for somebody logged in also carries `Cache-Control: no-store, private`, so the Back button on a shared computer shows nothing after they log out (#440).

The session cookie is called `__Host-bend-bms-session` on a server (`config/session.php`; the prefix is left off where the cookie is not secure, as on your own machine). Browsers accept a cookie of that name only from the BMS host itself, so another site under `bend.org.au` that was broken into cannot plant a session in a resident's browser. Leave `SESSION_COOKIE`, `SESSION_PATH` and `SESSION_DOMAIN` as `.env.example` has them. The release that brings the new name logs everyone out once.

## What the web server may run and read (#440)

A break-in through PHP usually ends with a script the attacker managed to put into a web folder and then opens in a browser. Three things stand in the way:

- `public/.htaccess` lets `index.php` run and answers 403 to every other script and to hidden files (`.well-known/`, which the certificate renewal needs, excepted). So a PHP file in `public/` that no release put there does not run, and it is a sign of a break-in (see "After a suspected breach"). A tool that needs its own PHP file, such as phpMyAdmin or a one-off script, cannot live in BMS's `public/`.
- What people upload never lies under `public/`. It goes to `storage/app/private/` under a random name, its type is taken from its content, and it comes out only through a page that checks who asks.
- The deploy cron job sets `storage/` and `deploy-queue/` to 700 and `.env` to 600 every minute, so no other account on the shared host reads the uploads, logs, backups or passwords.

None of this helps against someone who already runs code as the cPanel user. Staging, production and any other site in the same cPanel account all run as that user, so a break-in through one of them (an old WordPress plugin, say) reads production's `.env` and files. Production is safest in a cPanel account of its own.

## The configuration check

`$PHP current/artisan bms:check-config` refuses a `.env` that is unsafe for a server: debug pages on, `APP_ENV` neither `production` nor `staging`, no `APP_KEY`, an `APP_URL` that is not `https://`, sessions that are not secure or not encrypted, mail to mailpit, to the log or to no host, a single log file or logging at `debug`, or Turnstile keys that will not do. It warns when `BMS_OPS_EMAIL` is empty. On staging the hardening settings (sessions, mail host, log stack and level) only warn. Every deploy runs it after `optimize` and before `up`; if it fails, the site stays in maintenance mode and the deploy's answer lists what to fix. Fix `.env`, then run `optimize`, `chmod 600 current/bootstrap/cache/config.php` and `up` by hand, or re-run the deploy.

## Switching modules (#75)

A new installation starts with every module on. A system admin or anyone in a group that may switch modules (Finance Team) switches an optional module (work hours today) off or on under Admin, then Modules (`/modules`), with a short note such as the general meeting's decision. Core, Groups and Register are always on.

Switching a module off hides it everywhere: its pages answer "not found", and its menu entries, permissions, policy settings and the parts other pages show for it disappear, and its nightly jobs stop running. Nothing is deleted. Removing a person's data still covers a switched-off module's records. A module that another one stands on cannot be switched off while that one is on; the Modules page says which to switch off first. Switching it back on shows everything again as it was, records made before the switch included. Every switch is a new row in `module_switches` and an entry in the audit trail; rows are never edited.

The deploy runs the `module_switches` migration; no setting or seeder is needed, because a module with no switch row is on.

### A new module's abilities

A module declares its abilities in its own code, so a release that brings a new module (or a new ability) needs no migration for them: they appear on the Access groups page at once. But only a new site's starter groups get ticks when they are made, and an existing group is never changed by a deploy. So after such a release nobody but a system admin has the new abilities, and the new pages look empty to everyone else.

After deploying it, run over SSH:

```
$PHP current/artisan bms:unheld-abilities
```

It lists every ability no current access group holds, with its module and the starter groups that would hold it on a new site, and changes nothing. A system admin then ticks each one for the right groups under Admin, Access groups; each tick is audited. BMS never ticks an ability for a group by itself: granting stays a system admin's decision. Running the command again is harmless; once everything is ticked it says so.

## Policies

### The electricity agreement and signatures

The electricity agreement is a document policy. To record signatures, an officer creates a document policy titled exactly "Electricity Agreement" (key `doc-electricity-agreement`), signed by "invoice recipients". They enter its first version with the adopted PDF, and a second officer accepts it. Until then the household page shows a hint instead of the signature form. Staging does not get this policy from the reset: enter it there by hand in the same way, with a made-up PDF. Only the local demo data (`DemoSeeder`, through `RegisterSeeder`) creates it.

### Policy PDFs and upload size

Policy PDFs can be up to 20 MB. The host's PHP `upload_max_filesize` and `post_max_size` must allow that, with headroom for the form (25M is enough); otherwise uploads fail before BMS sees them. `docs/new-cpanel-account.md` says where to set it.

## Groups before go-live

Groups holds the tree of Bend's groups (the Coordination Committee, the focus groups, the teams), who is in each, and the roles people hold (`docs/superpowers/specs/2026-12-18-groups-design.md`). Production is not set up yet, so what follows is a note for the day it is.

Production gets no made-up tree, because the real names of people in roles must not be in the code. Someone who holds `manage-groups` and `manage-group-roles` (the Finance Team and the Admin Team do, to start with) builds it by hand on the Groups page: the Coordination Committee first, then the focus groups and the teams under them. Then they fill the three Coordination Committee seats and give each focus group and team its convenors. This is done before neighbours start recording hours on 1 January, because from this release the right to add a task or a project follows membership of the group. A group nobody has joined has nobody who can add tasks to it, except someone who holds `manage-any-group-tasks`.

The Work Contributions Policy has a new setting, `wh.member_tasks_approved`, which says whether a task a member adds is approved as it is added. A version accepted before the setting existed holds it blank, and adding a task stops with a message naming the setting until a version that sets it is in effect. The first version on production is written with it. If a version is already in force, a second person reviews and accepts a new one that sets it. Staging gets the made-up value `yes` from the reset.

Staging is rebuilt from the seeders for this release (see "Resetting staging data"), because its database cannot be migrated forward. Until now Register's migrations made the `groups` and `group_memberships` tables. From this release one migration in the Groups module, `2026_12_16_000160_create_groups_tables`, makes them and `group_roles` in their final shape: dated memberships that wait for a convenor, the roles, a key that allows one Coordination Committee and a key that allows one open membership per person and group. On a database an earlier release built, that migration would make tables that are there already, so the deploy's `migrate` fails before any migration runs, and the deploy switches back to the old release and keeps the new one in `releases/`. "Reset staging data" alone does not help, because it runs `migrate:fresh --seed` on the current release, and the old release makes the old tables again. So, over SSH on staging, point `current` at the new release by hand (in the app root, `ln -sfn releases/<token> current`, with the token the failed deploy names), then run "reset staging data": it rebuilds the database with the new release's migrations and seeds it. The next deploy rebuilds the caches as usual. For the same reason CI's upgrade check was skipped for the pull request that made this change, and its summary named the rebaselined migrations. We have not tried this on staging yet; emptying the database instead does not work, because the deploy's backup writes to the audit trail before it migrates. Production never had the tables, so it runs the migration on an empty database and nothing is migrated there. The reset's demo data now includes a made-up tree: the Coordination Committee with its three seats and four representatives, the focus groups Land, Social and Built Environment with their teams, the Finance Team and Energy Resilience under the committee, and one request to join waiting. The people in it are the made-up log-ins.

## Resetting staging data

Staging holds made-up data, except during a review ("Real data on staging for a review"), and a reset then wipes the review's data. The staging `.env` needs its own `SEED_PASSWORD` (at least 12 characters, not the production or any real password) before you use the button: the seeder refuses to make log-ins without it. To wipe it and start again from the seeders: in GitHub, open Actions, choose "reset staging data", then "Run workflow" on `develop`. The reset leaves the seven starter access groups, seven made-up log-ins, one in each starter access group (Finance Team, Admin Team, Bookkeepers, Convenors, Residents, House-sitters and Auditors), as `<group key>@example.test` (for example `finance-team@example.test`); the Finance Team's log-in is also a system admin, and an accepted, made-up first version of each settings policy (the BMS Application Policy and the Work Contributions Policy), in effect from 1 July 2016. So the leaving job and the work-hours pages work on staging straight after a reset. Tick "Also add the made-up contacts, register and work hours" when you run it to add `DemoSeeder` on top, which also builds the made-up groups tree; left unticked, the groups, the register and work hours start empty and staging has no Electricity Agreement until an officer enters it (see "The electricity agreement and signatures"). The workflow only runs from `develop`, uses the `staging` environment, and shares the staging deploy's concurrency group, so a reset never overlaps a deploy.

It uploads `deploy-queue/request-seed` with the run's token and waits for the answer in `deploy-queue/state`, as a deploy does. With the box ticked it first uploads `deploy-queue/request-seed-demo` with the same token. The cron job runs `php artisan down`, `migrate:fresh --seed --force`, `db:seed --class=DemoSeeder --force` if the demo was asked for, and `php artisan up` on the current release and answers `done <token>` or `failed <token> <reason>`. `up` runs even if the seeding failed, so staging is not left in maintenance mode. A queued deploy always goes first; the reset waits for a later minute.

This deletes everything in the staging database, the audit trail included, so the Admin pages warn that no backup has succeeded until the next nightly backup or deploy. Production refuses: the cron job does nothing unless `APP_ENV` in the environment's `.env` is exactly `staging` (it answers `failed <token> seeding refused: APP_ENV is '<value>', not staging`), and the seeder itself throws when `APP_ENV` is `production`. A request more than 15 minutes old is refused too, like a deploy.

## Setting up a new environment

Do this once per environment: staging (`phoenix.bend.org.au`, document root `~/bms-staging.bend.org.au/public`) and production (`bms.bend.org.au`, document root `~/bms-production.bend.org.au/public`). Until the secrets are set, the deploy fails at its first step and names the missing ones. `APP_ROOT` below means `~/bms-staging.bend.org.au` or `~/bms-production.bend.org.au`.

1. Create the directories (over SSH from your own machine, or in the cPanel file manager):

   ```bash
   APP_ROOT=~/bms-staging.bend.org.au
   mkdir -p "$APP_ROOT"/deploy-queue "$APP_ROOT"/scripts "$APP_ROOT"/storage/{app,framework/{cache,sessions,views},logs}
   ```

2. Create the environment's database and a user of the same name in cPanel, and give the user all privileges on it: staging `<prefix>_bms_staging`, production `<prefix>_bms_prod`. Keep the passwords out of this file.
3. Generate the app key on your own machine with `./vendor/bin/sail artisan key:generate --show`. Use a different key for staging and production.
4. Write `$APP_ROOT/.env`. Copy `.env.example`: its values are already the safe ones for production (the `#dev` lines are for your own machine and stay comments here). Fill in or check these values:
   - `APP_ENV=production` on production, and `APP_ENV=staging` on staging. The staging value is required: resetting staging data (below) refuses unless `.env` says exactly `staging`.
   - `APP_DEBUG=false`
   - `APP_URL=https://phoenix.bend.org.au` (staging) or `https://bms.bend.org.au` (production). The forgot-password mail is built in the queue, where there is no browser request to take the address from, so its link uses `APP_URL`. If `APP_URL` is wrong, every forgot link points nowhere.
   - `APP_KEY` to the key from step 3.
   - `LOG_LEVEL=error`
   - `LOG_STACK=daily` and `LOG_DAILY_DAYS=30`, so the log starts a file a day and deletes files older than 30 days, as the backups age out (see "Removing a person's data").
   - `DB_CONNECTION=mariadb` and `DB_HOST=localhost`
   - `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` for that environment's database (from step 2).
   - Mail (invitations are sent by email). In cPanel, Email Accounts, create a mailbox such as `bms@bend.org.au` and set its password there; keep the password out of this file. Then set `MAIL_MAILER=smtp`, `MAIL_HOST` to the mail host cPanel shows for that mailbox (its "Configure Mail Client" settings), `MAIL_PORT=465`, `MAIL_SCHEME=smtps` (SSL, port 465), `MAIL_USERNAME` to the full mailbox address, `MAIL_PASSWORD` to the mailbox password, and `MAIL_FROM_ADDRESS` to the same mailbox address. Put the password in double quotes, `MAIL_PASSWORD="…"`: an unquoted value ends at the first space or `#`, so a password with either of them reaches the mail server cut short. If the password holds a `$` or a `"`, use single quotes instead, because inside double quotes `${…}` is read as a variable.
   - `SESSION_SECURE_COOKIE=true` and `SESSION_ENCRYPT=true` (both are in `.env.example`; see the note on sessions below).
   - `TURNSTILE_SITE_KEY` and `TURNSTILE_SECRET_KEY`, the site's Cloudflare Turnstile keys. Log-ins are refused while the secret is missing. `docs/new-cpanel-account.md` (step 6) says how to create them.
   - `TRUSTED_PROXIES`, normally left empty. Only if a proxy sits in front of PHP: its addresses (see "Visitor addresses and proxies").
   - `BMS_IP_WHITELIST`, optional: addresses or ranges that are never blocked after failed log-ins and not held to 5 "Forgot your password?" requests an hour, comma-separated.

   **Warning:** never regenerate `APP_KEY` once an environment is live. It breaks every session and anything encrypted with it. Every two-step log-in secret is encrypted with `APP_KEY`, so losing or changing the key locks every officer out of two-step log-in, and each would need a reset. If the key must be rotated, put the old one in `APP_PREVIOUS_KEYS` (comma-separated), so that Laravel can still decrypt what the old key encrypted.

   Sessions are kept in the database (`SESSION_DRIVER=database`). While a person sets up two-step log-in, the new secret waits in their session until they type the first code, and the recovery codes sit there until the next page shows them. For those few minutes both are in the `sessions` table, and so in any backup taken then. So the sessions are encrypted (`SESSION_ENCRYPT=true`, which is also the default since #241).

   Then run `$PHP current/artisan bms:check-config` once a release is deployed (before that, the first deploy runs it); see "The configuration check".
5. Put `scripts/cron-deploy.sh` from the repository into `$APP_ROOT/scripts/` by hand (cPanel file manager or `scp` from your machine). Later deploys keep it up to date.
6. In cPanel's MultiPHP Manager, check that the subdomain runs PHP 8.5, preferably with PHP-FPM enabled. Then look at `$APP_ROOT/public/.htaccess` and `$APP_ROOT/public/.user.ini`, if they exist: if `.htaccess` has a `# php -- BEGIN cPanel-generated handler` block or `.user.ini` has settings the site needs, they must go into the repository's `public/` before the first deploy, because that deploy replaces the folder (see "The PHP version and the document root's `.htaccess`" above).
7. Check the CLI PHP version: `php -v` must report 8.5. On cPanel hosts the CLI PHP can differ from the PHP set for the domain. Find the right binary. On Bend's host it is `/usr/local/bin/php`, which we checked on 20 December 2026 (PHP 8.3 then; check it again since the move to 8.5); on another cPanel host it may be `/opt/cpanel/ea-php85/root/usr/bin/php`.
8. Add the cron job in cPanel, Cron Jobs, every minute (`* * * * *`). Use the PHP path from step 7 as `PHP_BIN` (it defaults to `php`). Staging:

   ```
   * * * * * PHP_BIN=/usr/local/bin/php bash /home/<user>/bms-staging.bend.org.au/scripts/cron-deploy.sh /home/<user>/bms-staging.bend.org.au
   ```

   Production:

   ```
   * * * * * PHP_BIN=/usr/local/bin/php bash /home/<user>/bms-production.bend.org.au/scripts/cron-deploy.sh /home/<user>/bms-production.bend.org.au
   ```

   Replace `<user>` with the cPanel account name and use absolute paths.
9. Set the secrets in the GitHub environment (repository Settings, Environments, `staging` or `production`):

   | Secret | Value |
   | --- | --- |
   | `FTP_SERVER` | FTP host name |
   | `FTP_USERNAME` | FTP user |
   | `FTP_PASSWORD` | FTP password |
   | `FTP_SERVER_DIR` | App root as the FTP user sees it, with a trailing slash. With the recommended setup below (each FTP account restricted to its own app root) this is `/`. |
   | `APP_URL` | `https://phoenix.bend.org.au` or `https://bms.bend.org.au` |

   The FTP server must support explicit TLS (FTPS). Use separate FTP accounts for staging and production, each restricted to its own app root, so a push to `develop` can never write into production. Both environments still run as the same cPanel user, so this restriction is only at the FTP level.

   `FTP_SERVER` must match the name on the server's TLS certificate, or every FTPS call fails. On cPanel this is often the server's own host name, not the site's domain. Avoid `"` and `\` in FTP passwords: `scripts/deploy-marker.sh` writes the password into a curl config file, where those characters need escaping.

   Before the first deploy, check FTPS from your own machine with the same values:

   ```bash
   curl --ssl-reqd -u USER ftp://HOST/
   ```

   It asks for the password and should list the app root, `deploy-queue/` among it. A certificate error means `FTP_SERVER` does not match the certificate.
10. Protect the GitHub environments (Settings, Environments). `production`: deployment branches limited to `main`, and a required reviewer (the second developer) if wanted. `staging`: deployment branches limited to `develop`.
11. Let the first deploy run. With the secrets, `.env`, `APP_KEY`, the cron script and the cron job in place it should go green. It moves cPanel's `public/` folder aside and links `public` to `current/public` (see "Folder layout" above). If it fails at "Wait for the server to deploy", check the cron job and `storage/logs/deploy.log`. Then add the scheduler cron job (see "The scheduler cron job").
