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

The protocol, using the `deploy-queue/` folder in the app root:

1. The workflow runs the tests and builds (`composer install --no-dev`, `npm run build`).
2. It uploads `deploy-queue/request-down` containing the deploy token, `<commit sha>-<run id>-<run attempt>`. The run id and attempt make the token unique to this run: a re-run of the same commit gets a new token, so it never mistakes the previous run's `state` for its own answer.
3. The cron job (every minute, `scripts/cron-deploy.sh`) sees it, runs `php artisan down --retry=60` (skipped if `artisan` does not exist yet, on the first deploy), writes `deploy-queue/state` as `down <token>` and deletes the request. If `artisan down` fails but the site is already in maintenance mode (`storage/framework/down` exists, for example because the previous deploy left the app unable to boot), it writes `down <token>` anyway, so the deploy that fixes it can go ahead.
4. The workflow polls `state` over FTPS every 10 seconds, for up to 3 minutes, until it reads `down <token>` (or `failed <token>`, which stops the deploy). On timeout it fails with "server cron did not answer: check the cron job in cPanel".
5. Only then does it upload the changed files (the site is already in maintenance mode).
6. It uploads `deploy-queue/request-finish` with the same token.
7. The cron job deletes the previous deploy's cached config, events and routes (`bootstrap/cache/config.php`, `events.php`, `routes-*.php`; plain file deletes, which work even if the app cannot boot), then runs `php artisan migrate --force && php artisan optimize && php artisan up` and writes `state` as `done <token>`. On failure it writes `failed <token>` plus the last 40 log lines and leaves the site in maintenance mode, so a half-migrated database is never served. The request is deleted either way. The cron job runs `finish` only if `state` still reads `down <same token>`; a leftover request from an older deploy is discarded, so it cannot bring the site up while a new deploy is uploading. If `artisan down` itself fails (other than on the first deploy, when `artisan` does not exist) and the site is not already in maintenance mode, the state becomes `failed <token>` and the workflow stops before uploading anything.
8. The workflow polls for `done` or `failed`. `failed` prints the log lines and fails the run. After `done` it runs `scripts/smoke-test.sh`.

Two deploys to the same environment never run at once. The cron script uses `flock` on `deploy-queue/.lock`, so cron runs never overlap, and logs to `storage/logs/deploy.log`.

The FTP action keeps a state file (`.ftp-deploy-sync-state.json`) in the app root on the server, outside `public/`. It records what was uploaded, so later deploys send only changed files. Do not delete it; if it is lost, the next deploy uploads everything. The sync excludes `.env`, `storage/` and `deploy-queue/`.

`scripts/cron-deploy.sh` is uploaded by the deploy like any other file, but the very first deploy needs it already on the server (see step 5 of "Setting up a new environment" below).

The first deploy uploads everything, all of `vendor/` included, over FTPS one file at a time. It is slow; the job allows 90 minutes. If the first upload still times out, the deploy has not happened: re-run the workflow from the Actions tab. The FTP action writes its sync state only when an upload completes, so the re-run may start the upload over. Later deploys send only changed files.

## Recovering a stuck deploy

If a run times out or is cancelled after the site went down, the site may stay in maintenance mode. Re-run the workflow from the Actions tab; that is the normal fix.

One case to watch for: if the workflow timed out waiting for the server to go down (the cron job did not run in time), the `request-down` file stays queued. The cron job may then take the site down later, with no workflow left to send the finish request, so the site stays in maintenance mode. Re-run the workflow, or run `php artisan up` as below. If that is not possible, run `php artisan up` in the app root over SSH from an allow-listed machine. Check `storage/logs/deploy.log` on the server to see what the cron job did.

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
5. Put `scripts/cron-deploy.sh` from the repository into `$APP_ROOT/scripts/` by hand (cPanel file manager or `scp` from your machine). Later deploys keep it up to date.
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
10. Let the first deploy run. With the secrets, `.env`, `APP_KEY`, the cron script and the cron job in place it should go green. If it fails at "wait for the server", check the cron job and `storage/logs/deploy.log`.
