# Hosting

## Hosting facts

- Host PHP: 8.3.37
- Host database: MariaDB 11.4.14
- Staging (testing) site: `phoenix.bend.org.au`, deployed from `develop`, permanent.
- Production site: `bms.bend.org.au`, deployed from `main`, live from 1 January 2027.
- Document roots: `~/bms-staging/public` (staging) and `~/bms-production/public` (production).
- Databases: names to be added.

## Deploys

Every push to `develop` deploys to staging; every push to `main` deploys to production. The `deploy` workflow runs the tests first, then builds, puts the site in maintenance mode, uploads changed files over FTP, migrates over SSH, brings the site back up and runs `scripts/smoke-test.sh`. Two deploys to the same environment never run at once. If the migration fails the site stays in maintenance mode, so a half-migrated database is never served.

The FTP action keeps a state file (`.ftp-deploy-sync-state.json`) in the app root on the server, outside `public/`. It records what was uploaded, so later deploys send only changed files. Do not delete it; if it is lost, the next deploy uploads everything.

## Setting up a new environment

Do this once per environment: staging (`phoenix.bend.org.au`, document root `~/bms-staging/public`) and production (`bms.bend.org.au`, document root `~/bms-production/public`). Until it is done, the deploy fails at its first step and names the missing secrets.

1. Create the app directory and the storage directories over SSH (use `~/bms-staging` or `~/bms-production` as `APP_PATH`):

   ```bash
   APP_PATH=~/bms-staging
   mkdir -p "$APP_PATH"/storage/{app,framework/{cache,sessions,views},logs}
   ```

2. Create the environment's database and user in the hosting control panel. Record the database names in the "Hosting facts" list above.
3. Write `$APP_PATH/.env`. Copy `.env.example` and set:
   - `APP_ENV=production` (staging may use `staging`)
   - `APP_URL=https://phoenix.bend.org.au` (staging) or `https://bms.bend.org.au` (production)
   - `APP_DEBUG=false`
   - `DB_CONNECTION=mariadb`, plus `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` for that environment's database.
   - `APP_KEY`: generate it on your own machine with `./vendor/bin/sail artisan key:generate --show` and paste the output. Use a different key for staging and production.

   **Warning:** never regenerate `APP_KEY` once an environment is live. It breaks every session and anything encrypted with it.
4. Set the secrets in the GitHub environment (repository Settings, Environments, `staging` or `production`):

   | Secret | Value |
   | --- | --- |
   | `FTP_SERVER` | FTP host name |
   | `FTP_USERNAME` | FTP user |
   | `FTP_PASSWORD` | FTP password |
   | `FTP_SERVER_DIR` | App root on the FTP server, with a trailing slash (the directory that becomes `APP_PATH`) |
   | `SSH_HOST` | SSH host name |
   | `SSH_PORT` | SSH port |
   | `SSH_USER` | SSH user |
   | `SSH_KEY` | Private key for that user (the public key goes in `~/.ssh/authorized_keys`) |
   | `APP_PATH` | Absolute app root on the server, for example `/home/<user>/bms-staging` |
   | `APP_URL` | `https://phoenix.bend.org.au` or `https://bms.bend.org.au` |

5. Check the CLI PHP version over SSH: `php -v` must report 8.3. On cPanel hosts the CLI PHP can differ from the PHP set for the domain; fix that before deploying.
6. Protect the GitHub environments (Settings, Environments). `production`: deployment branches limited to `main`, and a required reviewer (the second developer) if wanted. `staging`: deployment branches limited to `develop`.
7. Let the first deploy run. With the secrets, `.env` and `APP_KEY` in place it should go green.
