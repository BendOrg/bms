# Hosting

## Hosting facts

- Host PHP: 8.3.37
- Host database: MariaDB 11.4.14
- Staging (testing) site: `phoenix.bend.org.au`, deployed from `develop`, permanent.
- Production site: `bms.bend.org.au`, deployed from `main`, live from 1 January 2027.
- Document roots: `~/bms-staging.bend.org.au/public` (staging) and `~/bms-production.bend.org.au/public` (production).
- Databases: staging `<prefix>_bms_staging`, production `<prefix>_bms_prod`. Each has a database user of the same name. `<prefix>` is the database prefix cPanel puts in front of every database and database user (usually the account name).

## Deploys

Every push to `develop` deploys to staging; every push to `main` deploys to production. The host accepts SSH only from allow-listed IP addresses, so GitHub Actions cannot log in. The workflow talks to the server over FTPS (FTP with explicit TLS) only, and a cron job on the server does the work that needs a shell. You can still SSH from your own machine for manual work.

We first uploaded changed files one at a time, but the first deploy has to send about ten thousand files in `vendor/`, and the FTP server closed the connection after 39 minutes. So the workflow now packs the whole release into one archive of about 5 MB, which goes up in a minute or so, and the server unpacks it next to the live release and switches over.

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

If the subdomain gets PHP 8.3 without a handler block (because 8.3 is the account's default, or because the PHP-FPM pool is set up outside `.htaccess`), nothing needs doing. If the block is needed, it has to go into the repository's `public/.htaccess`, so that every release carries it; the same goes for any settings from `.user.ini`. Changing the version in MultiPHP Manager later writes into the live release's `.htaccess`, and the next deploy replaces it, so make such changes in the repository too.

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
9. On the first deploy only, `public/` is still the real folder cPanel created. The cron job moves it aside to `public.pre-release-<timestamp>` and puts the link to `current/public` in its place, with the warning described above if the old folder had a cPanel PHP handler block or a `.user.ini`.
10. It installs the release's `scripts/cron-deploy.sh` over the running one (by copy and rename, after `bash -n` checks that it parses), so the cron script always matches the live code.
11. It runs `php artisan migrate --force && php artisan optimize && php artisan bms:check-config && php artisan up` with the new release and writes `done <token>`. `bms:check-config` refuses a `.env` that is unsafe for a server (see step 4 of "Setting up a new environment"); then the site stays in maintenance mode and the reason says `bms:check-config found unsafe settings`, with the list in the log lines. The cached config that `optimize` writes, `bootstrap/cache/config.php`, holds `APP_KEY` and the database password, so the cron job makes it chmod 600. Before `optimize` it deletes the compiled views in the shared `storage/framework/views/`, which are named after each release's path and would otherwise pile up. On failure it writes `failed <token>` plus the last 40 log lines; an SQL error in them (from its line to the next line of the cron job's own) is replaced by a note, because the workflow prints the answer into the Actions log. The full log stays in `storage/logs/deploy.log`. If `migrate` failed before any migration was recorded (it counts the `Ran` lines of `migrate:status` before and after), and this deploy took the site down from a working release, the database still matches the old release: the cron job switches `current` back to it, puts back its cron script, runs its `optimize` and `up`, and the reason says `switched back to releases/<old token> and the site is up`. A migration that failed half way may still have left a new table or column behind on MariaDB, which commits each schema change at once; older code ignores those. Otherwise (a migration was recorded, the count could not be read, or `optimize` or `up` failed) `current` points at the new release and the site stays in maintenance mode, so a half-migrated database is never served. On the first deploy nothing put the site into maintenance mode (there was no earlier release to do it with), so the site may now show errors; the failure message says which case it was.
12. It deletes all but the newest three releases, never the one `current` points to or the one that was live before this deploy, then the request, the archive and the checksum. The workflow sees the answer: `failed` prints the log lines and fails the run, `done` goes on to `scripts/smoke-test.sh`, which also checks that `/release.txt` names this run's token, so the new release is the one being served. A failed smoke test fails the run but leaves the new release live: going back is the manual rollback below.

For up to about two minutes after `up`, PHP may still run some requests from the previous release, because PHP keeps a cache of resolved paths (`realpath_cache_ttl`, 120 seconds by default) and `public` is a link. The previous release is still on disk, so this is harmless as long as its code works with the new database schema, which is the case for migrations that only add tables or columns.

Two deploys to the same environment never run at once. The cron script uses `flock` on `storage/framework/deploy.lock`, outside the `deploy-queue/` folder that uploads go to, so cron runs never overlap. It logs to `storage/logs/deploy.log` (chmod 600) and writes `deploy-queue/state` chmod 600 too. It also deletes uploads in `deploy-queue/` that are more than an hour old and belong to no waiting request (runs that were cancelled after uploading), and any `request-down` or `request-finish` left from the old protocol.

### Rolling back

The previous releases stay in `releases/`, so going back is a link switch over SSH. Before you do it, check whether the release you are leaving ran migrations: the older code does not know about the new tables or columns. Adding a table or a column is usually harmless to older code. If a migration changed or removed something the older code uses, roll it back while the newer release is still `current`, because only its `artisan` has the migration files. `N` is the number of migrations the newer release added; check it with `$PHP current/artisan migrate:status` (the last batch) before you run the rollback, because a wrong `N` undoes migrations the older release needs, and a rollback that drops a table drops its data.

```bash
cd ~/bms-staging.bend.org.au || exit
PHP=/usr/local/bin/ea-php83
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

### Cleaning up after the failed first FTP upload

The first deploy on staging used the old file-by-file upload and stopped part way, which left a partial copy of the app in the app root. The new layout does not use any of it, and the first archive deploy moves `public/` aside by itself. After that deploy is green, delete the leftovers by hand over SSH or in the cPanel file manager. Keep `.env`, `storage/`, `deploy-queue/`, `scripts/`, `releases/`, `current` and the `public` link. Delete these if they are there:

Each command runs only if the `cd` worked, so a typo in the folder name cannot delete anything in your home folder.

```bash
cd ~/bms-staging.bend.org.au && ls -la    # check what is there first
cd ~/bms-staging.bend.org.au && rm -rf app bootstrap config database resources routes vendor
cd ~/bms-staging.bend.org.au && rm -f artisan composer.json composer.lock package.json package-lock.json \
      phpunit.xml vite.config.ts tsconfig.json compose.yaml README.md CLAUDE.md \
      .editorconfig .npmrc .ftp-deploy-sync-state.json
```

Once the site has worked for a while, also delete `public.pre-release-<timestamp>`. Look inside it first: if cPanel put anything of its own there (for example `.well-known/` or `cgi-bin/`), decide whether you still need it.

### Changing `.env` on a running site

The site does not read `.env` on each request. Every deploy runs `artisan optimize`, which copies the settings into `bootstrap/cache/config.php`, and the site serves those until the next deploy. So after editing `.env` by hand, rebuild that cache and lock it down again, because it holds `APP_KEY` and the passwords:

```
cd ~/bms-staging.bend.org.au      # or the production app root
/usr/local/bin/ea-php83 current/artisan optimize
chmod 600 current/bootstrap/cache/config.php
```

Nothing needs restarting. No PHP process stays running: each web request, and the scheduler that starts every minute, reads the new cache from then on.

### When mail does not arrive

On staging, first check the address. After a reset only the `@example.test` log-ins exist, those addresses receive nothing, and "Forgot your password?" answers the same whether or not an address has a log-in. Give a contact your own address and a log-in to test it.

If the address is right, look in `storage/logs/laravel*.log` for the mailer's error. `535 Incorrect authentication data` means the mail server refused the username or password: check that the password works in webmail, that it is quoted in `.env` (see step 4 of "Setting up a new environment"), and that the config cache was rebuilt after the change. Too many failed attempts in a row can make cPanel block the address for a while.

Invitations go out at once, but the forgot mail waits on the queue until the scheduler cron job sends it, so a forgot mail that fails turns up in `$PHP current/artisan queue:failed`, and one that never leaves the queue means the scheduler cron job is not running (see "The scheduler cron job"). Clear failed forgot mails with `queue:flush` and ask for a new link; an old one is no use. To send a test mail by hand:

```
$PHP current/artisan tinker --execute="Mail::raw('Mail test', fn (\$m) => \$m->to('you@example.com')->subject('BMS mail test'));"
```

### Recovering a stuck deploy

Start with `storage/logs/deploy.log` and `deploy-queue/state` on the server; they say what the cron job did and why.

If the workflow failed with "server cron did not answer", the cron job did not run in time. The request stays queued. If the cron job runs within 15 minutes of the request it still deploys the release, without a workflow waiting for it; after that it answers `request too old` and deploys nothing. Check the cron job in cPanel and `storage/logs/deploy.log`, then re-run the workflow from the Actions tab, which deploys again under a new token.

If a migration failed on a later deploy before any migration ran, the cron job has already switched back to the old release and the site is up; fix the migration and push. If a migration had already run, the site stays in maintenance mode on the new release, and the backup taken just before the deploy is the newest in `storage/backups/`. (On the first deploy there was no maintenance mode to stay in; the message says so.) Fix the migration and push; the next deploy goes ahead even if the broken release cannot boot, because the site is already in maintenance mode. To get the site back up before that, roll back as above, or, if the new release works apart from the migration, run `php current/artisan up`.

If `artisan down` failed and the site was not in maintenance mode, nothing changed; the live release is still serving. The log tail in the workflow output says why `down` failed.

If the deploy failed with `bms:backup failed`, nothing was migrated and the live release is serving again. The log tail says why the backup failed; run `$PHP current/artisan bms:backup` over SSH to try it by hand, fix the cause (disk space, `BACKUP_MYSQLDUMP`), and re-run the workflow.

If the cron job stopped part way (the host killed it, for example), the request is still there and the next minute's run starts that deploy again. A `releases/.tmp-<token>` folder left behind is deleted by the next deploy.

## Backups

The app saves a backup every night at 04:30 (`php artisan bms:backup`, run by Laravel's scheduler), and every deploy takes one just before it migrates (see "What a deploy does"). Each backup is two files in `<app root>/storage/backups/`, readable only by the cPanel user:

- `bms-YYYYMMDD-HHMMSS.sql.gz`, a gzipped dump of the database. The transient tables (`sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `password_reset_tokens`; the list is `backup_structure_only_tables` in `config/bms.php`) are in it with their structure only, never their rows: sessions can hold a two-step secret for a few minutes, reset tokens are live links, and the rest is rebuilt by itself. A restored site therefore logs everyone out.
- `bms-YYYYMMDD-HHMMSS-files.tar.gz`, a tar of `storage/app/private`: the adopted policy PDFs, the scanned paper sheets and the board photos. Restore it with the dump that has the same time, or rows will point at files that are not there.

Backups older than 30 days (`backup_keep_days`) are deleted by the same command. Each run, and each failure, writes an audit entry. A failure's entry says only what went wrong in general terms (for example `mysqldump exited with code 2`); the program's own message, which can name the database user and host, goes to `storage/logs/laravel.log`.

CI checks the backup on every pull request: `scripts/test-backup-restore.sh` backs up a seeded database with the real `mariadb-dump`, restores it into a second database, compares the two, and runs `bms:audit-check` on the copy. In Sail run it with `DB_HOST=mariadb DB_USERNAME=sail DB_PASSWORD=password DB_DATABASE=testing_<name> bash scripts/test-backup-restore.sh` inside the container.

### What the backups do not hold: `.env` and `APP_KEY`

`.env` is not in any backup, and it must not be: it holds the database and mail passwords and `APP_KEY`. Without `APP_KEY` a restored database is of little use, because every two-step log-in secret is encrypted with it (see the warning in "Setting up a new environment"). So keep a copy of each environment's whole `.env`, `APP_KEY` included, in the committee's password manager, as a secure note per environment, and update it whenever `.env` changes on the server. Never put `.env` or `APP_KEY` in the off-site copies below, in email or in the repository.

### The scheduler cron job

The scheduler needs one more cron job per environment, every minute, in cPanel's Cron Jobs. Use the same PHP binary as the deploy cron job (step 7 of "Setting up a new environment"). Staging:

```
* * * * * cd ~/bms-staging.bend.org.au/current && /usr/local/bin/ea-php83 artisan schedule:run >> /dev/null 2>&1
```

Production:

```
* * * * * cd ~/bms-production.bend.org.au/current && /usr/local/bin/ea-php83 artisan schedule:run >> /dev/null 2>&1
```

The nightly jobs run at 00:15 (`wh:mint-periods`), 01:10 (`register:leavers`), 01:30 (`core:finish-removals`) and 04:30 (`bms:backup`), Sydney time. We keep them out of 02:00 to 03:59: the night daylight saving ends, 02:00 to 03:00 happens twice, and the night it starts that hour is skipped, so a job there may run twice or late. A new nightly job goes outside those hours too, and must do no harm if it runs twice. Each one holds a lock for up to two hours, so it never runs twice at once. At 00:45 `queue:prune-failed` drops failed queue jobs older than a week (`failed_jobs_keep_hours`), so a forgot mail that could not be sent does not keep its address for long.

When a nightly job fails, BMS mails the addresses in `BMS_OPS_EMAIL` (comma-separated, in the environment's `.env`, then `config:cache`). The mail names the job and the environment and nothing else; the error itself is in `storage/logs/laravel.log`. With no address set, the failure is only logged. Set it on staging and production.

The same cron job sends the "Forgot your password?" mail. The page puts a job on the database queue (`QUEUE_CONNECTION=database`, the default) and answers at once, so that the response takes the same time whether or not the email has a log-in. Every minute the scheduler runs `queue:work --stop-when-empty`, which makes the link and sends the mail. A forgot mail therefore arrives up to about a minute after the request, and if the cron job does not run, no forgot mail goes out. The work-hours mails (a new task or board job for the convenors, a declined task, a claimed board job) wait on the same queue, one job per recipient, so nobody's request waits on the mail server; one that cannot be sent is written to the audit trail (`task_mail_failed`, `board_mail_failed`). Invitations and the other notices are still sent straight away. The mailer gives up on a mail server that does not answer within `MAIL_TIMEOUT` seconds (20 when unset).

The database user needs no special privileges beyond reading its own database (the dump runs with `--no-tablespaces`, because shared hosting users lack the PROCESS privilege). If `mysqldump` is not on the cron job's path, set `BACKUP_MYSQLDUMP` in the environment's `.env` to its full path. To check it works, run `php artisan bms:backup` over SSH once and look at `storage/backups/`.

### Removing a person's data

When someone asks for their data to be removed and two officers confirm the request, BMS wipes at once what may go at once: the log-in, phones, notes and files, and in the audit trail the phones, notes and IP addresses. Someone who was never on the NA Roll and never received bills is wiped completely there and then. For everyone else the name, email and address wait, and `php artisan core:finish-removals`, which the scheduler runs every day at 01:30, wipes them. It finishes a request only when its waits are over: Finance Team has said the bills are settled (and said so after the last work-hours period the person was in closed and after their final account was done), and the years the roll is kept have passed since the person left the roll. It works the keeping period out again each night from the setting in force, so raising the setting makes a request wait longer. A request still waiting is left alone.

The scheduler cron job sends its output to `/dev/null`, so nobody sees what the job prints. What matters goes to the log, `storage/logs/laravel.log`, as well: a request the job cannot finish (`Removal request could not be finished`, with the request's number and the kind of error, never its message, which may hold the person's data) and the missing keeping period. The other requests still go on, and the command exits with a failure. A database error on a page is logged the same way, with its query but without the values in it.

The keeping period is the setting `core.roll_keep_years` in the BMS Application Policy, a whole number of years from 1 to 100. It starts blank in production. A blank setting is never read as zero: the job leaves that request waiting and logs that the setting is not set. Someone with the right to settle policies must set it in an accepted version of the policy before any roll data is ever wiped.

The log keeps what it is given until the file is deleted. So that it ages out like the backups, set `LOG_STACK=daily` and `LOG_DAILY_DAYS=30` in `.env`: the log then starts a new file each day and deletes files older than 30 days.

Backups keep removed data until they age out. A person removed today is still in every backup made before today, and those backups are deleted after 30 days (`backup_keep_days`). Copies taken off the server (see below) are ours to delete by hand. If we restore a backup, we must check it for people removed since it was made and remove them again.

### Copy backups off the server

A backup on the same server does not help if the server or the hosting account is lost. Production's backups go off the server every day, encrypted, by a pull from a machine the committee controls (a small always-on computer or a NAS at Bend, say). A pull means the web server holds no credentials for anywhere else, so a break-in on the host cannot reach or delete the off-site copies.

Set it up once:

1. Pick the machine. It needs to run a daily scheduled job, `sftp` (or `lftp` or `curl` for FTPS) and [`age`](https://age-encryption.org) for encryption.
2. Give it read access to `<app root>/storage/backups/` and nothing else. Either add its fixed public IP address to the host's SSH allow-list and give it its own SSH key, or create a separate FTP account in cPanel restricted to `bms-production.bend.org.au/storage/backups`. Keep the key or the FTP password on that machine and in the password manager, nowhere else.
3. Make an encryption key pair with `age-keygen -o bms-backup.key`. Put the private key (`bms-backup.key`) in the password manager and delete it from the machine; keep only the public key (the `age1...` line) there. The machine can then encrypt but not read the copies, so losing the machine does not expose them.
4. Schedule a daily job for after 04:30 (05:30, say) that downloads the newest `bms-*.sql.gz` and `bms-*-files.tar.gz`, encrypts each with `age -r <public key> -o <name>.age <name>`, deletes the unencrypted download, and deletes `.age` files older than 30 days, so that removed people age out of the copies as they do on the server (see "Removing a person's data"). Have the job report a failure to someone (an email from the machine, for example); a copy that silently stopped a month ago is the usual way backups fail.
5. Once a month, check that the newest `.age` files are from last night and that one of them decrypts (`age -d -i bms-backup.key`, with the key from the password manager).

Staging holds made-up data only and needs no off-site copy.

### Restore drill on staging

Do one restore on staging before go-live, and again after any change to the backup or the database layout, and write down how it went. On the staging server, over SSH (`APP_ROOT=~/bms-staging.bend.org.au`, `PHP=/usr/local/bin/ea-php83`):

1. Note the time. Run `$PHP current/artisan bms:backup` and note the two file names it prints.
2. Make a visible change, for example add a made-up contact, so you can tell the restore worked.
3. `$PHP current/artisan down`.
4. Restore the dump as in "Restoring a backup" below, into the staging database, and unpack the files over the old ones: `tar -xzf storage/backups/bms-<time>-files.tar.gz -C "$APP_ROOT/storage/app"`.
5. `$PHP current/artisan bms:audit-check` must say the chain is intact. Then `$PHP current/artisan up`.
6. Log in (everyone has to, the sessions were not in the backup), check that the made-up contact from step 2 is gone, and open a policy PDF and a paper-sheet scan.
7. Record the date, who did it, the backup's name, how long it took and anything that went wrong, in the issue for the drill or in the committee's notes. Fix this document where it was wrong.

Then do the same with an off-site copy: decrypt it on your own machine, upload it to staging, and restore that, so that the whole way back has been walked once.

### Restoring a backup

Put the database in a known state first (an empty database, or the one you mean to overwrite), then, over SSH:

```bash
gunzip -c bms-YYYYMMDD-HHMMSS.sql.gz | mysql --defaults-extra-file=/path/to/my.cnf <database name>
```

`my.cnf` is a private file (chmod 600) with a `[client]` section holding `user=`, `password=` and `host=`, so the password stays out of the shell history and the process list. Delete it afterwards. Then unpack the files tar with the same time into `storage/app` (`tar -xzf bms-YYYYMMDD-HHMMSS-files.tar.gz -C <app root>/storage/app`), which recreates `storage/app/private`. Check the audit trail with `php artisan bms:audit-check` after a restore. On a new server, `.env` comes from the password manager; its `APP_KEY` must be the one the backup was made under.

## Resetting staging data

Staging holds made-up data only. The staging `.env` needs its own `SEED_PASSWORD` (at least 12 characters, not the production or any real password) before you use the button: the seeder refuses to make log-ins without it. To wipe it and start again from the seeders: in GitHub, open Actions, choose "reset staging data", then "Run workflow" on `develop`. The reset leaves the seven starter access groups, seven made-up log-ins, one in each starter access group (Finance Team, Admin Team, Bookkeepers, Convenors, Residents, House-sitters and Auditors), as `<group key>@example.test` (for example `finance-team@example.test`); the Finance Team's log-in is also a system admin, and an accepted, made-up first version of each settings policy (the BMS Application Policy and the Work Contributions Policy), in effect from 1 July 2016. So the leaving job and the work-hours pages work on staging straight after a reset. The register and work hours start empty, to be entered by hand. The made-up register and work hours (`DemoSeeder`) are not run on staging, so staging has no Electricity Agreement until an officer enters it (see "The electricity agreement and signatures"). The workflow only runs from `develop`, uses the `staging` environment, and shares the staging deploy's concurrency group, so a reset never overlaps a deploy.

It uploads `deploy-queue/request-seed` with the run's token and waits for the answer in `deploy-queue/state`, as a deploy does. The cron job runs `php artisan down`, `migrate:fresh --seed --force` and `php artisan up` on the current release and answers `done <token>` or `failed <token> <reason>`. `up` runs even if the seeding failed, so staging is not left in maintenance mode. A queued deploy always goes first; the reset waits for a later minute.

This deletes everything in the staging database. Production refuses: the cron job does nothing unless `APP_ENV` in the environment's `.env` is exactly `staging` (it answers `failed <token> seeding refused: APP_ENV is '<value>', not staging`), and the seeder itself throws when `APP_ENV` is `production`. A request more than 15 minutes old is refused too, like a deploy.

The cron script on the server updates itself from the release at every deploy (step 10 above), so no hand copy is needed: the first deploy that contains the reset code installs it, and the reset works from the next minute.

## The migration baseline (#174)

Before go-live we squashed every module's migrations into a baseline: Core `2026_12_16_0001xx`, Register `0002xx`, Work hours `0003xx`, after Laravel's own `0001_01_01_00000x` cache and jobs tables. A new database gets exactly the schema the old migrations made, less four things we dropped on purpose: the unused `policy_settings` table, the always-empty `actor_name`, `actor_email` and `ip` of `audit_entries`, and `contacts.email_verified_at`. It also gets an index on `audit_entries.user_id`. Migrations after the baseline use real `make:migration` timestamps.

Staging (and a developer's local database) was built by the old migrations, which stay recorded in its `migrations` table. The first migration of the baseline, `take_over_older_schema`, sees them there, makes the four drops and adds the index, and every baseline migration after it finds its tables already there and leaves them as they are. So the deploy that brings the baseline needs nothing by hand, and the audit trail keeps its fingerprints. The old names stay in the `migrations` table; `migrate:status` lists only files, so they do not show.

The take-over changes nothing and fails, and the deploy then switches back to the old release (nothing was migrated), when only part of the old migrations ran or when an audit entry still holds a name, email or IP in the dropped columns (an entry from before personal slots). Then run "reset staging data" (see "Resetting staging data") and run the deploy again; on a local database run `sail artisan migrate:fresh --seed`.

## Releasing the contacts rebuild

Contacts replace the log-ins, people and organisations tables. We rewrote the existing migrations instead of adding conversion migrations, so no data carries over and every environment is rebuilt from scratch.

After this release reaches staging, run the staging reset (see "Resetting staging data"). Staging then holds the seven starter access groups, the seven made-up log-ins from `CoreSeeder` (one per starter group, Finance Team's also a system admin) and the made-up first versions of the two settings policies, as above. The reset does not run `DemoSeeder`, so the register and work hours are empty and there is no Electricity Agreement.

Production has no reset workflow, and every seeder refuses to run there, so nothing makes a log-in for us. Before go-live, someone with SSH access to the server does this once, in the current release's folder, in this order:

1. Make sure the database holds exactly the current tables. BMS refuses `migrate:fresh`, `db:wipe` and the other commands that drop tables on production (#167), so this is done in cPanel. If production was deployed before the contacts rebuild, or ever held tables from testing, drop the production database in cPanel's MySQL Databases and create it again with the same name, add the same user to it with all privileges, then run `php artisan migrate --force`. On a database that has only ever had the current releases deployed to it, the deploys have already run the migrations, and `php artisan migrate --force` just says there is nothing to migrate. Never drop the database after go-live.
2. Make the first log-in with `php artisan bms:first-login <email> <first name> <last name>`, for example `php artisan bms:first-login officer@example.test Made-up Officer`. It makes a system admin, who can do everything and sets up the access groups. When no access group exists yet, it asks "Create the starter access groups?" (the default is yes), and answering yes makes the seven starter groups (Finance Team, Admin Team, Bookkeepers, Convenors, Residents, House-sitters and Auditors) so nobody builds them by hand. It works only while nobody has a log-in, so it cannot be used to add a second one later. It types no password: the system admin gets the usual invitation email. If the mail does not go out, it makes nothing and says so; fix the mail settings in `.env` and run it again.
3. The system admin opens the log-in page, chooses "Forgot your password?" and types the email the invitation went to. BMS then mails a link that works once, for 24 hours (up to a minute later, see "The scheduler cron job"), and the system admin chooses their password there.
4. Production starts with no policy versions. Before go-live, someone in a group with the right to draft (Finance Team) enters, and a different person with the right to review (Admin Team or Finance Team) accepts, the first versions of two policies on the Policies page (Admin, Policies): the BMS Application Policy and the Work Contributions Policy. The Application Policy carries the three leaving settings (`core.leaving_user_months`, `core.groups_not_leaving` and `core.leaving_grace_days`, see below). The Work Contributions Policy must be in effect from the first day of a work-hours period under its own period pattern; no work-hours period exists before it. Because these are the first versions, their start date may lie in the past, so a version starting 1 January can still be entered and accepted after go-live has slipped a week. Every later version must start today or later, and a first version that has taken effect can no longer be withdrawn, so check its start date before accepting it. Until the first Work Contributions version is accepted, the work-hours pages show "There is no work-hours period yet".

   The register can be entered before or after then: a move-in dated before the first version (a resident who moved in years ago) is checked against that version's roles. The system admin first gives a second person a log-in on the Contacts page and adds them to a group that can draft or review, so that two people can do the drafting and the reviewing. A system admin passes every check that a group can grant, but a policy's reviewer is still never its author.
5. Make a second system admin: open their contact's page and set the log-in flag to system admin. BMS should always have at least two, so that nobody is locked out; while there is only one, every system admin sees a warning at the top of the Admin pages. A system admin who forgets their password uses "Forgot your password?" on the log-in page, like everyone else, so a lone system admin is not stuck either. Two are still wise, because a second one can fix a mistake in the first one's log-in. The last system admin cannot be removed or made an ordinary user.
6. Then the officers add the contacts and give the other log-ins on the Contacts page, and add people to access groups.

### If every system admin is gone

BMS has no root log-in and no secret in `.env` for this. If every system admin is gone for good, someone with SSH runs, in the current release's folder, `php artisan bms:make-system-admin <email>`. It makes an existing, active log-in a system admin and writes an audit entry saying it was done from the server. It refuses an email nobody has, an organisation, a contact without a log-in, a leaving user and a log-in that is switched off, and says which. `bms:first-login` is only for the very first system admin on an empty database.

The same command is the way in when the only system admin has lost access to their mailbox, because "Forgot your password?" sends its link to that mailbox. Anyone who still reads their mailbox does not need it.

A system admin who has lost their phone and their recovery codes asks another system admin to reset their two-step log-in on their contact page. Nobody can reset their own. If there is no other system admin, someone with SSH runs, in the current release's folder, `php artisan bms:reset-two-step <email> "<reason>"`. The same command works for anyone when no system admin can do it. Like `bms:make-system-admin`, it writes an audit entry saying it was done from the server, and it mails the person, as a reset on the page does. At their next log-in the person sets up two-step log-in again.

### The electricity agreement and signatures

The electricity agreement is a document policy. To record signatures, an officer creates a document policy titled exactly "Electricity Agreement" (key `doc-electricity-agreement`), signed by "invoice recipients". They enter its first version with the adopted PDF, and a second officer accepts it. Until then the household page shows a hint instead of the signature form. Staging does not get this policy from the reset: enter it there by hand in the same way, with a made-up PDF. Only the local demo data (`DemoSeeder`, through `RegisterSeeder`) creates it.

### The nightly work-hours job

The job `wh:mint-periods` (00:15, run by the existing scheduler cron) makes the work-hours periods, each with the policy version in force. Until the first Work Contributions version exists it prints a one-line message and fails harmlessly, and it works by itself once that version is accepted.

### Policy PDFs and upload size

Policy PDFs can be up to 20 MB. The host's PHP `upload_max_filesize` and `post_max_size` must allow that, with headroom for the form (25M is enough); otherwise uploads fail before BMS sees them. `docs/new-cpanel-account.md` says where to set it.

The nightly job `register:leavers` (01:10, run by the scheduler) needs three policy settings: `core.leaving_user_months`, `core.groups_not_leaving` and `core.leaving_grace_days`. All three sit in the BMS Application Policy. On staging the reset seeds a made-up version of it, so nothing needs entering there. On production, enter all three in the Application Policy (Admin, Policies) before the job's first night: `core.leaving_user_months` is the number of months a leaving user keeps their log-in (today's value is 3), and `core.groups_not_leaving` lists the access-group keys whose members are never treated as having left (`auditors,bookkeepers`), and `core.leaving_grace_days` is the number of days after someone's last day here before the job treats them as having left (0 to 90; the made-up staging value is 14), so a move within Bend entered as a move-out and a later move-in does not cost anyone their groups. A system admin is never treated as having left either. A version accepted before this setting existed holds it blank, which counts as missing. Until all three exist the job stops each night with an error naming the missing setting, and nothing changes.

## Deploying the Core phase

The Core phase adds log-ins, invitations by email and the scheduler. Staging needs three things in place before the deploy that carries it, and three checks after.

Before the deploy:

1. Add `SEED_PASSWORD` to the staging `.env` (at least 12 characters, made up, not a real password; see "Resetting staging data").
2. Add the mail settings to the staging `.env`. The shape is `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT=465`, `MAIL_SCHEME=smtps`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`; the values come from the mailbox as step 4 of "Setting up a new environment" describes.
3. Add the staging scheduler cron line from "The scheduler cron job".

After the deploy:

1. Run *Reset staging data* (see "Resetting staging data").
2. Log in once as each starter group's made-up user, using `<group key>@example.test` (for example `finance-team@example.test`) and `SEED_PASSWORD`.
3. Check once that the log-in throttle sees each visitor's real IP address, as "Visitor addresses and proxies" describes.

## Deploying the log-in hardening (#78)

Before the deploy that carries #78, add `TURNSTILE_SITE_KEY` and `TURNSTILE_SECRET_KEY` to the environment's `.env`, or every log-in is refused with an error naming the missing key. On staging, Cloudflare's test keys from `.env.example` will do until real ones exist. Add `BMS_IP_WHITELIST` if some addresses must never be blocked. It also lifts the limit of 5 "Forgot your password?" requests an hour from one address.

From then on, 10 failed log-ins from one address within any 15 minutes, across any accounts, block that address from the log-in and password pages for 24 hours. An IPv6 address is counted with the rest of its /64 range, which is what one household normally gets. People in a group with the right to manage blocked addresses (Finance Team and Admin Team, and system admins) find "Blocked addresses" under Admin in the top bar, where they can lift a block with a reason; while a block is in force, Admin carries a red count badge so they notice it.

Everyone behind one shared public address shares its count. If the neighbourhood's own internet connection gives all of Bend one address, ten typos by different residents block all of them, officers included, for a day. Find that address (log in from the community connection and look at the audit trail) and put it in `BMS_IP_WHITELIST`. Do this before the bulk invitations go out: every new person gets in through "Forgot your password?", and from one shared connection only 5 requests an hour would get through unless the address is whitelisted.

If the officers are blocked themselves and nobody logged in can lift the block, lift it over SSH, in the current release's folder:

```bash
php artisan bms:lift-ip-block <address> "<reason>"
```

The address is the one on the block, as the audit trail shows it (for IPv6, the `/64` range or any address in it). The command writes an audit entry like the page does. Removing a person's data leaves blocks alone: the block keeps its address and stays in force, because once the person's sessions and the trail's links to them are wiped, nothing ties the address to them.

The breached-password check asks Have I Been Pwned for the first five characters of the password's SHA-1 hash, never the password itself. If the service cannot be reached, Laravel lets the password through rather than stopping the resident; the length rule still applies.

## Deploying the configuration check (#241)

From the deploy that carries #241, every deploy runs `bms:check-config` before it brings the site back up, and stays in maintenance mode if the server's `.env` is unsafe. On staging, the hardening settings (secure and encrypted sessions, the mail host, the log stack and level) only print a warning in the deploy log; debug pages, a missing `APP_KEY`, a plain-HTTP `APP_URL`, a wrong `APP_ENV` or bad Turnstile keys still keep it down. On production every problem keeps the site down. Older `.env` files were copied from a template with development values, so check staging's (and production's, before the release into `main`) first, over SSH:

```bash
cd ~/bms-staging.bend.org.au
grep -E '^(APP_ENV|APP_DEBUG|APP_URL|LOG_STACK|LOG_LEVEL|SESSION_ENCRYPT|SESSION_SECURE_COOKIE|MAIL_HOST)=' .env
```

`SESSION_ENCRYPT=false` and `LOG_STACK=single` came from the old template; change them to `true` and `daily`, and add `LOG_DAILY_DAYS=30`. Turning on session encryption logs everyone out once. Rebuild the config cache afterwards (see "Changing `.env` on a running site"). The command itself arrives with the release, so the first time you can run it is after that deploy; if it fails there, the deploy's answer lists what to change.

## Visitor addresses and proxies (#246)

The log-in throttle (30 log-in attempts a minute from one address), the limit of 5 "Forgot your password?" requests an hour and the 24-hour block after 10 failed log-ins all count by the visitor's IP address. They rest on one fact about the host that the code cannot see: whether PHP is talked to directly by the visitor's browser, or by a proxy in front of it. If a proxy sits in front and BMS does not know it, every visitor arrives with the proxy's address, so they all share one count, and ten typos by anyone lock everybody out for a day. If we told BMS to believe the `X-Forwarded-For` header from anyone, a visitor could put any address there and never be blocked.

So BMS believes the header only from the proxies listed in `TRUSTED_PROXIES` in `.env` (`config/trustedproxy.php`). It is empty by default, which trusts nobody, and that is right for a host where PHP sees the visitor directly. A wildcard (`*`) is ignored on purpose.

Check the fact once on staging, and again on production before go-live and whenever something changes in front of the site (Cloudflare's proxy switched on, say):

1. Find your own public address (search "what is my IP" in a browser).
2. Make one failed log-in on the site.
3. Open the Audit trail as an administrator and look at the IP address in the failed log-in's entry.

If it is your own address, nothing needs doing; write the date and the result below. If it is someone else's, a proxy is in front of PHP and that address is the proxy's. Find out from the host (or from Cloudflare's published list, if it is Cloudflare) which addresses its proxies use, put them in `TRUSTED_PROXIES`, comma-separated, as single addresses or ranges (`10.0.0.1,192.0.2.0/24`), rebuild the config cache (see "Changing `.env` on a running site"), and check again. Never list more than the proxy's own addresses: any address in the list can claim to be any visitor.

Result of the check: not yet recorded on staging or production.

BMS also answers only to the host name in `APP_URL` (`trustHosts` in `bootstrap/app.php`), so a request carrying another site's name in its `Host` header gets an error, never a page or a link built from that name. That is one more reason `APP_URL` must be exact.

## HTTPS and security headers (#234)

`public/.htaccess` sends every plain HTTP request to the same address over HTTPS (301), so it needs a working certificate on the subdomain (cPanel's AutoSSL). cPanel's own "Force HTTPS Redirect" switch under Domains does the same and may be left on as well.

Every page in the `web` route group carries `X-Frame-Options: DENY` with `Content-Security-Policy: frame-ancestors 'none'`, `X-Content-Type-Options: nosniff` and `Referrer-Policy: same-origin` (`modules/Core/Http/Middleware/SecurityHeaders.php`). On production and staging (`APP_ENV` in `bms.hsts_environments`) it also sends `Strict-Transport-Security` with `bms.hsts_max_age`, a day for now. Raise it to a year (31536000) once HTTPS has run without trouble for a few weeks; lowering it later only helps browsers that come back after the old value ran out.

The full content security policy (scripts, styles and frames from the site itself and from Cloudflare Turnstile, script and style tags with the page's nonce) goes out as `Content-Security-Policy-Report-Only`. Browsers block nothing yet and list what they would block in the developer console. When a look through the pages finds no reports, rename the header in the middleware to `Content-Security-Policy`. `scripts/smoke-test.sh` checks the headers and the redirect after every deploy.

## Switching modules (#75)

A new installation starts with every module on. A system admin or anyone in a group that may switch modules (Finance Team) switches an optional module (work hours today) off or on under Admin, then Modules (`/modules`), with a short note such as the general meeting's decision. Core and Register are always on.

Switching a module off hides it everywhere: its pages answer "not found", and its menu entry, permissions, policy settings and the parts other pages show for it disappear. Nothing is deleted. Switching it back on shows everything again as it was, records made before the switch included. Every switch is a new row in `module_switches` and an entry in the audit trail; rows are never edited.

The deploy runs the `module_switches` migration; no setting or seeder is needed, because a module with no switch row is on.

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

   Then run `$PHP current/artisan bms:check-config` (once a release is deployed; before that, the first deploy runs it). It fails, and lists what to fix, when `APP_DEBUG` is on, `APP_ENV` is neither `production` nor `staging`, `APP_KEY` is missing, `APP_URL` is not `https://`, the session cookie is not secure or the sessions are not encrypted, mail goes to mailpit, to the log or to no host, the log is a single file or logs at `debug`, or the Turnstile keys will not do. It warns when `BMS_OPS_EMAIL` is empty. Every deploy runs it after `optimize` and before `up`; if it fails, the site stays in maintenance mode and the deploy's answer carries the list. Fix `.env`, then run `optimize`, `chmod 600 current/bootstrap/cache/config.php` and `up` by hand, or re-run the deploy.
5. Put `scripts/cron-deploy.sh` from the repository into `$APP_ROOT/scripts/` by hand (cPanel file manager or `scp` from your machine). Later deploys keep it up to date.

   Staging still has the older cron script from before the archive deploy, which does not know the `request-deploy` file and would never answer. Copy the new script from the `feature/51-archive-deploy` branch to `~/bms-staging.bend.org.au/scripts/cron-deploy.sh` by hand **before** that pull request is merged: the merge into `develop` itself starts the deploy, and the server must already run the new script when it does. The new script ignores everything the old protocol left behind, so it is safe to put in place early.
6. In cPanel's MultiPHP Manager, check that the subdomain runs PHP 8.3, preferably with PHP-FPM enabled. Then look at `$APP_ROOT/public/.htaccess` and `$APP_ROOT/public/.user.ini`, if they exist: if `.htaccess` has a `# php -- BEGIN cPanel-generated handler` block or `.user.ini` has settings the site needs, they must go into the repository's `public/` before the first deploy, because that deploy replaces the folder (see "The PHP version and the document root's `.htaccess`" above).
7. Check the CLI PHP version: `php -v` must report 8.3. On cPanel hosts the CLI PHP can differ from the PHP set for the domain. Find the right binary, for example `/usr/local/bin/ea-php83` or `/opt/cpanel/ea-php83/root/usr/bin/php`.
8. Add the cron job in cPanel, Cron Jobs, every minute (`* * * * *`). Use the PHP path from step 7 as `PHP_BIN` (it defaults to `php`). Staging:

   ```
   * * * * * PHP_BIN=/usr/local/bin/ea-php83 bash /home/<user>/bms-staging.bend.org.au/scripts/cron-deploy.sh /home/<user>/bms-staging.bend.org.au
   ```

   Production:

   ```
   * * * * * PHP_BIN=/usr/local/bin/ea-php83 bash /home/<user>/bms-production.bend.org.au/scripts/cron-deploy.sh /home/<user>/bms-production.bend.org.au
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
11. Let the first deploy run. With the secrets, `.env`, `APP_KEY`, the cron script and the cron job in place it should go green. It moves cPanel's `public/` folder aside and links `public` to `current/public` (see "Folder layout" above). If it fails at "Wait for the server to deploy", check the cron job and `storage/logs/deploy.log`. On staging, then clean up the leftovers of the failed FTP upload (see "Cleaning up after the failed first FTP upload").
