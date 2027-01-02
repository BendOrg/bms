# Setting up BMS on a fresh cPanel account

This guide takes a cPanel account that has never run BMS and gets an environment (staging or production) to the point where a push to its branch deploys by itself. It follows the order in which things depend on each other: the domain before the certificate, the certificate before the first deploy, the `.env` before anything runs.

The background, why deploys work the way they do and what to do when one fails, is in `docs/operations.md`. This guide only refers to it where a step needs the detail.

We run two environments from one cPanel account:

| | Staging | Production |
| --- | --- | --- |
| Site | `phoenix.bend.org.au` | `bms.bend.org.au` |
| Branch | `develop` | `main` |
| App root | `~/bms-staging.bend.org.au` | `~/bms-production.bend.org.au` |
| Document root | `~/bms-staging.bend.org.au/public` | `~/bms-production.bend.org.au/public` |
| Database and its user | `<prefix>_bms_staging` | `<prefix>_bms_prod` |
| GitHub environment | `staging` | `production` |

`<prefix>` is the database prefix cPanel puts in front of every database and database user (usually the account name). `<user>` below is the cPanel account name, and `APP_ROOT` means the app root of the environment you are setting up. Do every step once per environment.

## What the account must offer

Check these with the host before you start; BMS cannot run without them.

- PHP 8.5 for the web and on the command line (cron runs the command-line PHP).
- MariaDB 11.4 or a compatible MySQL.
- Cron jobs that run every minute.
- PHP upload limits that allow 20 MB policy PDFs (see step 6a below).
- FTP with explicit TLS (FTPS). GitHub Actions only ever talks to the server over FTPS: the host allows SSH only from listed IP addresses, so the workflow cannot log in.
- SSH from your own machine, for the one-off steps and for recovering a stuck deploy.
- AutoSSL (or another way to get a certificate) and an SMTP mailbox.

## 1. Point the domain at the server

The `bend.org.au` zone is not hosted in the cPanel account, so the site names are added at whoever hosts Bend's DNS.

1. Find the server's shared IP address in cPanel (the "Shared IP Address" in the General Information panel).
2. At Bend's DNS provider, add an `A` record for the site name (`phoenix` or `bms` under `bend.org.au`) pointing to that address. A `CNAME` to the server's host name works as well, if the provider prefers it.
3. Wait until `dig +short phoenix.bend.org.au` (or `bms.bend.org.au`) returns the server's address before the next step. AutoSSL cannot issue a certificate for a name that does not resolve to the server.

Do not touch Bend's `MX` records: Bend's own mail stays where it is. The mail records BMS needs come in step 5.

## 2. Add the domain in cPanel

1. In cPanel, open Domains and create the domain (`phoenix.bend.org.au` or `bms.bend.org.au`). Untick "Share document root" and set the document root to `bms-staging.bend.org.au/public` (or `bms-production.bend.org.au/public`). cPanel creates the folder.
2. In SSL/TLS Status, run AutoSSL for the new domain and check it gets a valid certificate. The deploy's smoke test calls the site over HTTPS and fails without one.
3. In MultiPHP Manager, set the domain to PHP 8.5, with PHP-FPM if offered. If cPanel then writes a handler block into `public/.htaccess` or settings into `public/.user.ini`, read "The PHP version and the document root's `.htaccess`" in `docs/operations.md`: the first deploy replaces the `public` folder, so anything the site needs from those files must be in the repository's `public/` first.

## 3. Create the folders

Over SSH (or in the File Manager), create the folders the deploy expects next to `public`:

```bash
APP_ROOT=~/bms-staging.bend.org.au
mkdir -p "$APP_ROOT"/deploy-queue "$APP_ROOT"/scripts "$APP_ROOT"/storage/{app,framework/{cache,sessions,views},logs}
```

`storage/` is shared by all releases; `deploy-queue/` is where the workflow drops releases and the cron job answers. The full layout after the first deploy is in "Folder layout" in `docs/operations.md`.

## 4. Create the database

In cPanel, MySQL Databases:

1. Create the database (`<prefix>_bms_staging` or `<prefix>_bms_prod`).
2. Create a user of the same name with a long generated password.
3. Add the user to the database with all privileges.

Keep the password in the password manager, not in a file in the repository. It goes into `.env` in step 6.

## 5. Create the mailbox and let it send for bend.org.au

BMS sends invitations and notices by email straight away. The "Forgot your password?" mail goes through a database queue instead, which the scheduler cron job (see `docs/operations.md`) empties every minute, so it arrives up to about a minute late and only while that cron job runs. There is no separate queue worker to set up.

1. In Email Accounts, create a mailbox such as `bms@bend.org.au` with a long generated password. If cPanel refuses because it does not manage `bend.org.au` mail, use a mailbox on a domain the account does manage and set that address as the sender instead.
2. Note the mail server and port from the mailbox's "Connect Devices" (or "Configure Mail Client") page. We use SMTP over SSL on port 465.
3. Open Email Deliverability for the sending domain. cPanel shows the SPF and DKIM records it wants. Add them at Bend's DNS provider, merging the SPF entry into Bend's existing SPF record (a domain may have only one). Without them, invitations land in spam or are refused.

## 6. Write the `.env`

Generate a separate app key for each environment on your own machine:

```bash
./vendor/bin/sail artisan key:generate --show
```

Then create `APP_ROOT/.env` from `.env.example`. Its values are the safe ones for production, and its `#dev` lines are for a developer's own machine and stay comments here. Fill in or check at least these values. Make it readable by the account only: `chmod 600 .env`.

| Key | Staging | Production |
| --- | --- | --- |
| `APP_ENV` | `staging` (exactly; resetting staging data refuses otherwise) | `production` |
| `APP_DEBUG` | `false` | `false` |
| `APP_URL` | `https://phoenix.bend.org.au` | `https://bms.bend.org.au` (forgot-password links are built from it, so it must be exact) |
| `APP_KEY` | its own key | its own key |
| `LOG_LEVEL` | `error` | `error` |
| `LOG_STACK`, `LOG_DAILY_DAYS` | `daily`, `30` | `daily`, `30` |
| `DB_CONNECTION`, `DB_HOST` | `mariadb`, `localhost` | `mariadb`, `localhost` |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | from step 4 | from step 4 |
| `MAIL_MAILER`, `MAIL_SCHEME`, `MAIL_PORT` | `smtp`, `smtps`, `465` | `smtp`, `smtps`, `465` |
| `MAIL_HOST` | from step 5 | from step 5 |
| `MAIL_USERNAME`, `MAIL_FROM_ADDRESS` | the full mailbox address | the full mailbox address |
| `MAIL_PASSWORD` | the mailbox password | the mailbox password |
| `SESSION_SECURE_COOKIE`, `SESSION_ENCRYPT` | `true`, `true` | `true`, `true` |
| `SEED_PASSWORD` | 12 characters or more, made up, used for every made-up log-in | leave out |
| `BACKUP_MYSQLDUMP` | only if `mysqldump` is not on cron's path: its full path | the same |
| `TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET_KEY` | the site's Cloudflare Turnstile keys (see below) | its own keys |
| `BMS_IP_WHITELIST` | addresses or ranges never blocked after failed log-ins and not held to 5 "Forgot your password?" requests an hour, comma-separated; production should list Bend's own address before the bulk invitations | the same |
| `TRUSTED_PROXIES` | leave empty unless a proxy sits in front of PHP (see "Visitor addresses and proxies" in `docs/operations.md`) | the same |
| `BMS_OPS_EMAIL` | who is mailed when a nightly job fails, comma-separated | the same |
| `BMS_CALENDAR_URL` | the share link of the Bend calendar, in double quotes; empty means the menu has no Calendar page | the same |
| `BMS_STAGING_MAIL_TO` | the only other addresses staging mails, comma-separated; empty means it mails nobody else, so "Forgot your password?" sends no link | leave out |

The rest of `.env.example` (time zone `Australia/Sydney`, database sessions and cache) is right as it is. Every deploy runs `php artisan bms:check-config`, which stops the deploy with the site in maintenance mode when a setting is unsafe for a server (debug on, `APP_ENV` other than `production` or `staging`, plain `http` in `APP_URL`, mailpit, and the like) and lists what to fix; once a release is in place you can run it by hand after any change to `.env`.

The log-in and password pages ask Cloudflare Turnstile whether the visitor is a person, and refuse every log-in while the secret key is missing. Create a widget for the site in the Cloudflare dashboard (Turnstile, "Add widget", managed mode, with the site's host name) and put its site key and secret key into `.env`. Cloudflare's published test keys (the `#dev` lines in `.env.example`) always pass, which is fine on your own machine and acceptable on staging for a while, but production needs real keys.

Never change `APP_KEY` once the environment is in use: it ends every session and makes anything encrypted with it unreadable.

## 6a. Allow 20 MB policy uploads

Policy PDFs can be up to 20 MB. In cPanel, MultiPHP INI Editor, choose the domain and set `upload_max_filesize` and `post_max_size` to at least 25M, which leaves headroom for the rest of the form. Without this, uploads fail before BMS sees them.

## 7. Put the deploy script in place

The deploy is done by `scripts/cron-deploy.sh`, run by cron on the server. Every deploy installs the release's copy of it, but the very first one has to be put there by hand. Copy `scripts/cron-deploy.sh` from the repository's `develop` branch to `APP_ROOT/scripts/cron-deploy.sh` (File Manager, SFTP or `scp`).

## 8. Find the command-line PHP

Cron uses the command-line PHP, which on cPanel is often not the version the domain uses. Over SSH, find the 8.5 binary:

```bash
ls /usr/local/bin/php /usr/local/bin/ea-php85 /opt/cpanel/ea-php85/root/usr/bin/php 2>/dev/null
/usr/local/bin/php -v
```

On Bend's host `/usr/local/bin/php` is the one (checked on 20 December 2026, when it was PHP 8.3; run `-v` on it again since the move to 8.5), and the cron jobs below use it. On another host, run `-v` on each path the `ls` found and use the one that reports 8.5 in both cron jobs.

## 9. Add the two cron jobs

In cPanel, Cron Jobs, add two jobs per environment, both every minute (`* * * * *`). Use absolute paths, and run the deploy script with `bash`.

The deploy job finds releases and staging resets in `deploy-queue/` and carries them out:

```
* * * * * PHP_BIN=/usr/local/bin/php bash /home/<user>/bms-staging.bend.org.au/scripts/cron-deploy.sh /home/<user>/bms-staging.bend.org.au
```

The scheduler job runs Laravel's scheduled tasks: the leavers job at 01:10 (`register:leavers`), the job that finishes data removals at 01:30 (`core:finish-removals`), and the nightly backup at 04:30 (`bms:backup`); a failure in any of them mails `BMS_OPS_EMAIL`. Every minute it also works the mail queue, which sends the "Forgot your password?" mails, so without it nobody can get a first or a new password:

```
* * * * * cd /home/<user>/bms-staging.bend.org.au/current && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
```

For production, replace `bms-staging` with `bms-production` in both lines.

Cron mails anything a job prints to the account's contact address. The deploy job prints nothing when all is well, so a mail from it means something to look at; its log is `APP_ROOT/storage/logs/deploy.log`.

## 10. Create the FTP account

In cPanel, FTP Accounts, create one account per environment, restricted to that environment's app root (set its directory to `bms-staging.bend.org.au` or `bms-production.bend.org.au`). A push to `develop` then can never write into production.

The FTP password is in effect the right to run code on the server, because the cron job deploys whatever arrives in `deploy-queue/`. Generate a long password, and avoid `"` and `\` in it: the workflow writes it into a curl configuration file where those characters would need escaping.

Find the FTP host name that matches the server's TLS certificate (often the server's own host name, not a site name), and check FTPS from your own machine:

```bash
curl --ssl-reqd -u <ftp user> ftp://<ftp host>/
```

It asks for the password and lists the app root, with `deploy-queue/` in it. A certificate error means the host name does not match the certificate; try the server's host name.

## 11. Configure GitHub

In the repository's Settings, Environments, create or open the environment (`staging` or `production`).

Set its deployment branches: `develop` only for `staging`, `main` only for `production`. For `production`, consider adding the second developer as a required reviewer.

Then add these environment secrets. The deploy workflow (`deploy.yml`) uses all five; the staging reset (`reset-staging.yml`) uses the same five for `staging`. Until all are set, both workflows stop at their first step and name the missing ones.

| Secret | Value |
| --- | --- |
| `FTP_SERVER` | the FTP host name that matches the certificate (step 10) |
| `FTP_USERNAME` | the environment's FTP account, in full (often `name@domain`) |
| `FTP_PASSWORD` | its password |
| `FTP_SERVER_DIR` | the app root as the FTP account sees it, with a trailing slash; `/` when the account is restricted to the app root |
| `APP_URL` | `https://phoenix.bend.org.au` or `https://bms.bend.org.au`; the smoke test calls it after each deploy |

Nothing else goes into GitHub. The database, mail and app key live only in the server's `.env`, and the deploy never writes or reads `.env`.

The Cloudflare Turnstile keys also live only in the server's `.env` (step 6).

## 12. Run the first deploy

Push to the environment's branch, or re-run the latest "deploy" workflow from the Actions tab. The workflow builds the release, uploads it over FTPS and waits up to five minutes for the cron job's answer.

The first deploy moves cPanel's original `public/` folder aside to `public.pre-release-<timestamp>` and makes `public` a link to the live release. When it goes green, open the site and check that the log-in page appears over HTTPS.

If it fails at "Wait for the server to deploy", the cron job did not answer: check the cron line, the PHP path and `APP_ROOT/storage/logs/deploy.log`. "Recovering a stuck deploy" in `docs/operations.md` covers the other cases.

## 13. Give the environment its first data

**Staging** holds made-up data only. In GitHub, Actions, run "reset staging data" on `develop`. It rebuilds the database and makes the seven starter access groups and seven made-up log-ins, one in each, as `<group key>@example.test` (for example `finance-team@example.test`); the Finance Team's log-in is also a system admin, with the `SEED_PASSWORD` from `.env`. It also creates a made-up first version of the two settings policies (the BMS Application Policy and the Work Contributions Policy), in effect from 1 July 2016, so the leaving job and the work-hours pages work without entering anything. The register and work hours start empty, and there is no Electricity Agreement: an officer enters that document policy by hand, with a made-up PDF, as for production below.

**Production** has no reset and every seeder refuses to run there. Over SSH, in `APP_ROOT/current`, while production holds no real data:

1. `php artisan migrate --force` (with the PHP binary from step 8). The first deploy has usually run it already, and then it has nothing to do. BMS refuses `migrate:fresh` and `db:wipe` on production (#167); if the database holds old tables from testing, drop it and create it again in cPanel (step 4, same name, user and privileges) before you migrate. Never drop it once real data is in.
2. `php artisan bms:first-login <email> <first name> <last name>` makes a system admin and emails the invitation. When no access group exists it asks "Create the starter access groups?" (default yes) and makes the seven starter groups. It only works while nobody has a log-in. If every system admin is ever gone, `php artisan bms:make-system-admin <email>` over SSH makes an existing, active log-in a system admin and writes an audit entry saying so; keep at least two system admins so you never need it.
3. The system admin opens the log-in page, chooses "Forgot your password?" and types the email the invitation went to. A link arrives within a couple of minutes (the scheduler cron job sends it), and they choose their password there and sign in. Production starts with no policy versions. Before go-live, someone with the right to draft enters, and a different person with the right to review accepts, the first versions of the BMS Application Policy and the Work Contributions Policy (Admin, Policies). The Application Policy carries the three settings the nightly leavers job needs, `core.leaving_user_months`, `core.groups_not_leaving` and `core.leaving_grace_days`. The Work Contributions Policy must be in effect from the first day of a work-hours period under its own period pattern. A policy's first version may start in the past; every later one starts today or later. Until it exists the nightly `wh:mint-periods` job prints a one-line message and fails harmlessly.
4. To record electricity agreement signatures, an officer creates a document policy titled exactly "Electricity Agreement" (key `doc-electricity-agreement`), signed by "invoice recipients", enters its first version with the adopted PDF, and a second officer accepts it. Until then the household page shows a hint instead of the signature form. "The electricity agreement and signatures" in `docs/operations.md` has the details.

## 14. Check it once

- Make one wrong log-in, then open the Audit trail as an officer and compare the IP address in the entry with your own public address. If they differ, a proxy sits in front of PHP and every visitor shares one log-in limit; set `TRUSTED_PROXIES` as "Visitor addresses and proxies" in `docs/operations.md` describes, and record the result there.
- The next morning, check that `APP_ROOT/storage/backups/` holds a backup from 04:30. If not, run `php artisan bms:backup` over SSH and read its error (usually `mysqldump` missing from the path: set `BACKUP_MYSQLDUMP`).
- Send yourself an invitation from the Contacts page and check it arrives, not in spam. Then use "Forgot your password?" on the log-in page with that email and check the link arrives within a couple of minutes; that proves the scheduler cron job and the queue work.
- Arrange for `storage/backups/` to be copied off the server regularly; a backup on the same server is lost with it.
