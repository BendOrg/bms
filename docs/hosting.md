# Hosting

## Hosting facts

- Host PHP: 8.3.37
- Host database: MariaDB 11.4.14
- Staging (testing) site: `phoenix.bend.org.au`, deployed from `develop`, permanent.
- Production site: `bms.bend.org.au`, deployed from `main`, live from 1 January 2027.
- Document roots: `~/bms-staging.bend.org.au/public` (staging) and `~/bms-production.bend.org.au/public` (production).
- Databases: staging `eckelman_bms_staging`, production `eckelman_bms_prod`. Each has a database user of the same name.

## Deploys

Every push to `develop` deploys to staging; every push to `main` deploys to production. The host accepts SSH only from allow-listed IP addresses, so GitHub Actions cannot log in. The workflow talks to the server over FTPS (FTP with explicit TLS) only, and a cron job on the server does the work that needs a shell. You can still SSH from your own machine for manual work.

We first uploaded changed files one at a time, but the first deploy has to send about ten thousand files in `vendor/`, and the FTP server closed the connection after 39 minutes. So the workflow now packs the whole release into one archive of about 5 MB, which goes up in a minute or so, and the server unpacks it next to the live release and switches over.

### Folder layout

Each app root (`~/bms-staging.bend.org.au`, `~/bms-production.bend.org.au`) looks like this once the first archive deploy has run:

```
.env                       shared, chmod 600, written by hand
storage/                   shared: logs, sessions, cache, compiled views, the maintenance flag
deploy-queue/              requests and answers between the workflow and the cron job
scripts/cron-deploy.sh     the cron job; each deploy replaces it with the release's copy
releases/<token>/          one unpacked release per deploy; the newest three are kept
current -> releases/<token>
public -> current/public   the cPanel document root
```

All links are relative. Each release has its own `storage` link to `../../storage` and `.env` link to `../../.env`, so everything that must survive a deploy lives outside the releases. `<token>` is the deploy token, `<commit sha>-<run id>-<run attempt>`; the run id and attempt make it unique to each run, so a re-run of the same commit never mistakes the previous run's answer for its own.

The document root stays `<app root>/public`, as cPanel created it, but it becomes a link. Apache on cPanel normally allows links only with `SymLinksIfOwnerMatch`, which follows a link when the link and its target have the same owner. The cron job runs as the cPanel user and creates every link and release itself, so they all belong to that user and Apache follows them.

### What a deploy does

1. The workflow runs the tests, then builds: `composer install --no-dev`, `npm ci`, `npm run build`.
2. It packs `release.tar.gz` with `tar` from the checked-out tree. It leaves out `.git*`, `node_modules`, `.env*`, `storage/`, `tests/`, `docs/`, `For Carsten/`, `deploy-queue/` and the scripts that only run on GitHub or your own machine; `scripts/cron-deploy.sh` goes in. `vendor/`, `public/build/` and the package lists Composer wrote to `bootstrap/cache/` (`packages.php`, `services.php`) go in. The step stops if `artisan`, `vendor/autoload.php`, `public/build/manifest.json` or the cron script is missing, or if anything that must not be deployed got in. It writes the archive's SHA-256 to `release.sha256`.
3. It uploads both as `deploy-queue/release-<token>.tar.gz` and `deploy-queue/release-<token>.sha256` (`scripts/deploy-marker.sh upload`). Each file goes up under the name `<name>.part` and is renamed when it is complete, so the cron job never sees half a file.
4. It uploads `deploy-queue/request-deploy` containing the token, and polls `deploy-queue/state` every 10 seconds, for up to 5 minutes, until it reads `done <token>` or `failed <token>`.
5. The cron job (every minute) finds the request and checks the archive against its checksum. If either file is missing or they do not match, the upload may not be finished, so it leaves the request and tries again the next minute. After 10 minutes (counted from when the request arrived) it gives up and writes `failed <token>`.
6. It unpacks the archive into `releases/.tmp-<token>`, replaces the release's `storage/` with the link to the shared one, links `.env`, makes sure `bootstrap/cache/` is writable, and deletes any cached config, events and routes (`config.php`, `events.php`, `routes-*.php`, never `packages.php` or `services.php`). Only then does it rename the folder to `releases/<token>`. If the archive does not unpack, or has no `artisan`, `public/` or `vendor/autoload.php`, it writes `failed` and nothing on the live site has changed.
7. It puts the site into maintenance mode with the live release's `php artisan down --retry=60`. The flag is in the shared `storage/framework/`, so it stays across the switch. On the first deploy there is no live release yet, and this step is skipped. If `artisan down` fails but the site is already in maintenance mode (for example because the previous deploy left the app unable to boot), it goes on, so the deploy that fixes it can run. If `down` fails otherwise, it writes `failed`, deletes the new release, and the live site is unchanged.
8. It switches `current` to `releases/<token>` atomically: it makes a new link and renames it over the old one.
9. On the first deploy only, `public/` is still the real folder cPanel created. The cron job moves it aside to `public.pre-release-<timestamp>` and puts the link to `current/public` in its place.
10. It installs the release's `scripts/cron-deploy.sh` over the running one (by copy and rename, after `bash -n` checks that it parses), so the cron script always matches the live code.
11. It runs `php artisan migrate --force && php artisan optimize && php artisan up` with the new release and writes `done <token>`. On failure it writes `failed <token>` plus the last 40 log lines and leaves the site in maintenance mode, so a half-migrated database is never served. `current` then points at the new release.
12. It deletes all but the newest three releases (never the one `current` points to), then the request, the archive and the checksum. The workflow sees the answer: `failed` prints the log lines and fails the run, `done` goes on to `scripts/smoke-test.sh`.

Two deploys to the same environment never run at once. The cron script uses `flock` on `deploy-queue/.lock`, so cron runs never overlap, and logs to `storage/logs/deploy.log`. It also deletes uploads in `deploy-queue/` that are more than an hour old and belong to no waiting request (runs that were cancelled after uploading), and any `request-down` or `request-finish` left from the old protocol.

### Rolling back

The previous releases stay in `releases/`, so going back is a link switch over SSH. Before you do it, check whether the release you are leaving ran migrations: the older code does not know about the new tables or columns. Adding a table or a column is usually harmless to older code. If a migration changed or removed something the older code uses, roll it back first with the newer release's `artisan`, which has the migration files (`php current/artisan migrate:rollback --step=1`, or as many steps as there were new migrations).

```bash
cd ~/bms-staging.bend.org.au
PHP=/usr/local/bin/ea-php83
ls -lt releases/                          # newest first; current is the top one
$PHP current/artisan down --retry=60
ln -s releases/<previous token> current.tmp && mv -T current.tmp current
$PHP current/artisan optimize
$PHP current/artisan up
```

The next push deploys again as usual. To keep a rollback in place, revert the change in git rather than leaving the server behind the branch.

### Cleaning up after the failed first FTP upload

The first deploy on staging used the old file-by-file upload and stopped part way, which left a partial copy of the app in the app root. The new layout does not use any of it, and the first archive deploy moves `public/` aside by itself. After that deploy is green, delete the leftovers by hand over SSH or in the cPanel file manager. Keep `.env`, `storage/`, `deploy-queue/`, `scripts/`, `releases/`, `current` and the `public` link. Delete these if they are there:

```bash
cd ~/bms-staging.bend.org.au
ls -la                                    # check what is there first
rm -rf app bootstrap config database resources routes vendor
rm -f artisan composer.json composer.lock package.json package-lock.json \
      phpunit.xml vite.config.ts tsconfig.json compose.yaml README.md CLAUDE.md \
      .editorconfig .npmrc .ftp-deploy-sync-state.json
```

Once the site has worked for a while, also delete `public.pre-release-<timestamp>`. Look inside it first: if cPanel put anything of its own there (for example `.well-known/` or `cgi-bin/`), decide whether you still need it.

### Recovering a stuck deploy

Start with `storage/logs/deploy.log` and `deploy-queue/state` on the server; they say what the cron job did and why.

If the workflow failed with "server cron did not answer", the cron job did not run in time. The request stays queued, and when the cron job does run it deploys the release anyway (if the archive is complete), without a workflow waiting for it. Check the cron job in cPanel, then re-run the workflow from the Actions tab, which deploys again under a new token.

If a migration failed, the site stays in maintenance mode on the new release. Fix the migration and push; the next deploy goes ahead even if the broken release cannot boot, because the site is already in maintenance mode. To get the site back up before that, roll back as above, or, if the new release works apart from the migration, run `php current/artisan up`.

If `artisan down` failed and the site was not in maintenance mode, nothing changed; the live release is still serving. The log tail in the workflow output says why `down` failed.

If the cron job stopped part way (the host killed it, for example), the request is still there and the next minute's run starts that deploy again. A `releases/.tmp-<token>` folder left behind is deleted by the next deploy.

## Setting up a new environment

Do this once per environment: staging (`phoenix.bend.org.au`, document root `~/bms-staging.bend.org.au/public`) and production (`bms.bend.org.au`, document root `~/bms-production.bend.org.au/public`). Until the secrets are set, the deploy fails at its first step and names the missing ones. `APP_ROOT` below means `~/bms-staging.bend.org.au` or `~/bms-production.bend.org.au`.

1. Create the directories (over SSH from your own machine, or in the cPanel file manager):

   ```bash
   APP_ROOT=~/bms-staging.bend.org.au
   mkdir -p "$APP_ROOT"/deploy-queue "$APP_ROOT"/scripts "$APP_ROOT"/storage/{app,framework/{cache,sessions,views},logs}
   ```

2. Create the environment's database and a user of the same name in cPanel, and give the user all privileges on it: staging `eckelman_bms_staging`, production `eckelman_bms_prod`. Keep the passwords out of this file.
3. Generate the app key on your own machine with `./vendor/bin/sail artisan key:generate --show`. Use a different key for staging and production.
4. Write `$APP_ROOT/.env`. Copy `.env.example` and override these values:
   - `APP_ENV=production` (staging may use `staging`)
   - `APP_DEBUG=false`
   - `APP_URL=https://phoenix.bend.org.au` (staging) or `https://bms.bend.org.au` (production)
   - `APP_KEY` to the key from step 3.
   - `LOG_LEVEL=error`
   - `DB_CONNECTION=mariadb` and `DB_HOST=localhost`
   - `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` for that environment's database (from step 2).
   - `MAIL_FROM_ADDRESS` to the address the site sends mail from.
   - `SESSION_SECURE_COOKIE=true`

   **Warning:** never regenerate `APP_KEY` once an environment is live. It breaks every session and anything encrypted with it.
5. Put `scripts/cron-deploy.sh` from the repository into `$APP_ROOT/scripts/` by hand (cPanel file manager or `scp` from your machine). Later deploys keep it up to date. On an app root that already has the older cron script (staging, from before the archive deploy), replace it by hand once in the same way: the older script does not know the `request-deploy` file and would never answer.
6. Check the CLI PHP version: `php -v` must report 8.3. On cPanel hosts the CLI PHP can differ from the PHP set for the domain. Find the right binary, for example `/usr/local/bin/ea-php83` or `/opt/cpanel/ea-php83/root/usr/bin/php`.
7. Add the cron job in cPanel, Cron Jobs, every minute (`* * * * *`). Use the PHP path from step 6 as `PHP_BIN` (it defaults to `php`). Staging:

   ```
   * * * * * PHP_BIN=/usr/local/bin/ea-php83 bash /home/<user>/bms-staging.bend.org.au/scripts/cron-deploy.sh /home/<user>/bms-staging.bend.org.au
   ```

   Production:

   ```
   * * * * * PHP_BIN=/usr/local/bin/ea-php83 bash /home/<user>/bms-production.bend.org.au/scripts/cron-deploy.sh /home/<user>/bms-production.bend.org.au
   ```

   Replace `<user>` with the cPanel account name and use absolute paths.
8. Set the secrets in the GitHub environment (repository Settings, Environments, `staging` or `production`):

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
9. Protect the GitHub environments (Settings, Environments). `production`: deployment branches limited to `main`, and a required reviewer (the second developer) if wanted. `staging`: deployment branches limited to `develop`.
10. Let the first deploy run. With the secrets, `.env`, `APP_KEY`, the cron script and the cron job in place it should go green. It moves cPanel's `public/` folder aside and links `public` to `current/public` (see "Folder layout" above). If it fails at "Wait for the server to deploy", check the cron job and `storage/logs/deploy.log`. On staging, then clean up the leftovers of the failed FTP upload (see "Cleaning up after the failed first FTP upload").
