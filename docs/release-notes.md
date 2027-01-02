# Release notes

One-off steps that belonged to a particular release, newest first, and the history behind some of the choices in `docs/operations.md`. Once a step has been done on staging and production it is history; the procedures an operator follows stay in `docs/operations.md`. When a release needs a step by hand, add a section here, with its issue number, in the pull request that brings it. Section names in quotes are in `docs/operations.md` unless they say otherwise.

## The test site is called staging.bend.org.au (#487)

The test site was `phoenix.bend.org.au` until it moved to Bend's own hosting account. With the move:

1. Add the `A` record for `staging` at Bend's DNS provider, pointing to the new server, and create the domain and its certificate there (`docs/new-cpanel-account.md`, steps 1 and 2). The old address keeps working meanwhile.
2. Add `staging.bend.org.au` to the host names of the staging widget in Cloudflare Turnstile, or every log-in is refused.
3. Set `APP_URL=https://staging.bend.org.au` in the staging `.env`: BMS answers only to the name in it. Set the same address as `APP_URL` in the GitHub environment `staging`, which the smoke test calls.
4. Once the new site works, send visitors of the old address on to the new one for a few weeks, then remove the old DNS record.

Everyone logs in again at the new address. Passwords and two-step log-in stay as they are, as long as `APP_KEY` does.

## The Calendar page (#486)

Put the share link of the Bend calendar in `.env` as `BMS_CALENDAR_URL="…"`, in double quotes, and rebuild the config cache ("Changing `.env` on a running site"). Until then the menu has no Calendar page and `bms:check-config` warns.

## Four rough spots from making the slide decks (#484)

Nothing needs doing by hand.

## Carers print the sheet of the person they look after (#482)

Nothing needs doing by hand.

## The job board on a phone (#479)

Nothing needs doing by hand.

## The printed hours sheet (#478)

Nothing needs doing by hand.

## Residents give hours to anyone at Bend (#477)

Nothing needs doing by hand.

## Hours on a job as you go (#476)

Nothing needs doing by hand. Jobs claimed before the release show as completed on the day of their claim, and their tasks are closed.

## Record hours beside a task, and who closes tasks (#470, #471)

Nothing needs doing by hand. A group without a convenor has nobody of its own to close its tasks: the Finance Team or the Admin Team does it, or someone is made its convenor.

## Period overview for every resident, and viewing BMS as an access group (#468, #469)

The *GM summary* is now *Period overview*, in the Work hours menu. Residents see it once "See the period overview" is ticked for them, as the section on #466 says. System admins have a new button *View as* beside their name. Nothing else needs doing by hand.

## Work hours billing, one total per payer (#467)

1. On a site that already exists, a system admin ticks "See work hours billing" for the Finance Team and the Admin Team on the *Access groups* page. A new site has it from the start.
2. Amounts in the alternative currency now show `*` instead of `$`. The old BMS did not record who pays in it, so every imported owner counts as paying dollars until somebody records it on the lot's page, next to "Work hours paid in". It counts for a period when it starts on the period's first day or earlier.

## Record time takes several lines, and residents see the GM report (#466)

On a site that already exists, a system admin ticks two permissions on the *Access groups* page. A new site has them from the start.

1. "See the period overview" for the Residents and the Convenors. It names nobody, and needs no two-step log-in.
2. "See every household's hours" for the Finance Team, the Bookkeepers, the Admin Team and the Auditors. Until then a lot's page shows them only their own household's hours. This used to come with "See GM reports", the old name of the permission above.

Tasks can no longer be given a scope. Scopes written before the release stay, and *Task lists* still shows them.

## An entry's button says Edit (#464)

Nothing needs doing by hand. Entries changed before the release keep "Corrected" as the reason they were withdrawn.

## Fewer steps for residents (#460, #461, #462)

Nothing needs doing by hand. Jobs that were claimed and waiting for a check show as done. Tasks nobody had approved stay open, as they were. The policy versions already accepted keep their old `wh.member_tasks_approved` value on record, and nothing reads it. Access groups that held "receive task review emails" or the job check lose those ticks' effect.

## Tasks this period folds its groups (#458)

Nothing needs doing by hand.

## A focus group's page lists its teams (#457)

Nothing needs doing by hand.

## A representative also joins the group they speak for (#456)

This happens when the role is given from now on. Representatives recorded before the release are not added: add them on the group's page, with *Add a member*.

## Staging's imported data is converted in place (#454)

On staging only, run `wh:convert-old-import` once after the deploy, as in "Converting an older import without a wipe". It withdraws the billing mark of every billed period and makes it again, so the period's page shows the new figures. Production needs nothing: its import is made with the current rules.

## Lot owners confirm stays, and are asked about stays past their end (#452)

The release adds a column to `occupancies` and the nightly job `register:remind-stays` (01:20), which the existing scheduler runs. It emails a lot's owner once about a stay whose expected end passed in the last 14 days (`stay_reminder_days_back` in `modules/Register/config/register.php`). On staging these emails reach only the addresses in `BMS_STAGING_MAIL_TO`; the home page asks either way.

## Closed tasks and completed projects can be reopened (#452)

Nothing needs doing by hand. Whoever manages a group's tasks finds *Closed tasks and projects* on *Task lists* and on the group's page.

## Possible doubles: accept a line or ask about it (#452)

Officers accept single lines, or ask the person who did the work, instead of withdrawing another person's entry. The release adds a table and changes no entry. A new site lets the Finance Team, the Bookkeepers and the Admin Team do this. On a site that already exists a system admin ticks "Settle possible doubles" for the Admin Team on the *Access groups* page. On staging the question's email reaches only the addresses in `BMS_STAGING_MAIL_TO`; the question shows on *My hours* either way.

## Exemptions only for people who live here or own a lot (#452)

An exemption now needs at least one day on which the person lived on a lot or owned one. Exemptions already recorded for somebody who had left stay on the list and change nobody's hours; withdraw them with a reason.

## What an organisation pays for work hours (#451)

Under `wh.org_billing = all_hours` only an organisation with the work hours deal pays for all hours. One with nothing recorded now pays for missing hours only. If an organisation should keep paying for all hours, record the deal on its contact page, under *Work hours deal*, before the next period is billed; the same pop-up can make it exempt.

## The import sets up the organisation, its deal and the policy versions (#449)

Run again, the import makes the owner of the lots marked `is_chl` an organisation, records its work hours deal from the earliest period, bills it for all hours in every period, and prepares a version of the Work Contributions Policy for each rate per hour of the old BMS. The release changes nothing that is imported already. What a new import wipes is listed under "Old descriptions become finished tasks".

The policy form now refuses a draft in which an organisation pays only for hours not worked while the hours worked are passed on. A version already in force with that pair keeps working.

## Who did what, by household and by person (#444)

*Hours periods* has a new button, *Tasks by household*: each household's tasks in the period, who did them, and one person's entries. It needs the new ability `view-wh-households` (See who did what). A new site gives it to the Finance Team and the Admin Team. A deploy does not change the groups of a site that already exists, so there a system admin ticks it on the *Access groups* page for each group that should have it; the group needs `view-wh-periods` too.

## Old descriptions become finished tasks (#442)

The import of the old BMS no longer puts hours on a task called "General": each entry's description becomes a finished task. The release does not change what is imported already. To see it on a site with imported data, run the import again, which starts from an emptied database, so everything typed in since the last import goes too: groups' members and roles, access groups, log-ins' passwords and two-step set-up, and new hours. Take note of what you want back first.

After the import every task is finished and none is open. The first person to record hours in a project adds the task, under "Something not on the list".

## Security review before go-live (#440)

The session cookie gets a new name, so this release logs everyone out once; they log in again as usual. Nothing needs doing by hand, but two things are worth a look:

- The web server now refuses every script under `public/` but `index.php`. After the deploy, open `https://<site>/x.php` once on each site: anything but a BMS page or a blank answer from a script is right (403, or the host's own error page).
- The log now holds the content security policy's reports, which it silently dropped before. The four weeks without a report that "HTTPS and security headers" asks for before the policy is enforced start with this release.

## Staging mails only the people on its list (#430)

From this release staging mails nobody but the addresses in `BMS_STAGING_MAIL_TO` and `BMS_OPS_EMAIL`. The list starts empty, so after the deploy "Forgot your password?" on staging sends no link until someone is on it, and `bms:check-config` warns about it. Put the testers' addresses in the staging `.env` and rebuild the config cache. Production ignores the setting.

The import of the old BMS can now run on staging too, for a review with the real data: see "Real data on staging for a review".

## PHP 8.5, and the last work-hours changes before review (#428, #417)

The host's website moved from PHP 8.3 to 8.5 in late December 2026, and this release is built and tested on 8.5. Two things need a look on the server before it is deployed. The cron job runs the command-line PHP, so `/usr/local/bin/php -v` should report 8.5 as well (the release still runs on 8.3, because no package in it asks for more). And if cPanel set the version by writing a handler block into the live `public/.htaccess`, the deploy replaces that file and the site falls back to the account's default PHP: the block then has to go into the repository's `public/.htaccess` first (see "The PHP version and the document root's `.htaccess`").

Moving an entry to another task needs the new ability `move-wh-entries`. A new site gives it to the Finance Team and the Admin Team, and gives the Admin Team `view-wh-periods`, which it needs. A deploy does not change the groups of a site that already exists. On staging, run "reset staging data" after the deploy, with the made-up contacts, register and work hours ticked. The release itself needs no reset to start.

## Change abilities need their view abilities (#285)

From this release an ability that changes something needs the abilities that show the pages it is used on. A group cannot tick it without them, nor untick one of them while it is ticked; the *Access groups* page says why. The pairs are:

| The change ability | needs |
| --- | --- |
| `edit-register` (Change the register) | `view-register`, `view-contacts` |
| `add-contacts` (Add many contacts) | `view-contacts` |
| `mark-final-accounts` (Mark final accounts done) | `view-final-accounts` |
| `record-signatures` (Record signatures) | `view-register` |
| `switch-modules` (Switch modules on and off) | `view-modules` |
| `draft-policies`, `review-policies` (Draft and review policy versions) | `see-policies` |
| `manage-group-members` (Add and remove group members) | `view-access-groups` |
| `remove-personal-data`, `confirm-bills-settled` (Removals) | `view-removals` |
| `bill-wh-periods`, `keep-doubles` (Mark periods billed, Keep possible doubles) | `view-wh-periods` |
| `manage-exemptions` (Manage exemptions) | `view-exemptions` |
| `manage-groups` (Manage community groups) | `view-contacts` (#327) |

The starter groups already hold these together, so a new site and a reset staging site need nothing. A group set up by hand before this release may hold a change ability without what it needs. The check applies only when a tick changes, so such a group keeps its ticks as they are, and its members still cannot open the pages behind the view ability they lack. The contact edit form, the new-owner form and the owner changes page also check `view-contacts`, so a group with `edit-register` but not `view-contacts` loses those pages; so do the community group pages, for a group with `manage-groups` but not `view-contacts` (#327). Before the release into `main`, a system admin opens each group on the *Access groups* page and, for every pair above, ticks the view ability or unticks the change ability. Over SSH, this query lists the groups that hold a change ability without one of its view abilities (add a pair to the list if a later release declares one):

```sql
SELECT g.name, a.ability, n.needs
FROM access_group_abilities a
JOIN access_groups g ON g.id = a.access_group_id AND g.withdrawn_at IS NULL
JOIN (SELECT 'edit-register' ability, 'view-register' needs UNION ALL SELECT 'edit-register', 'view-contacts'
      UNION ALL SELECT 'add-contacts', 'view-contacts' UNION ALL SELECT 'mark-final-accounts', 'view-final-accounts'
      UNION ALL SELECT 'record-signatures', 'view-register' UNION ALL SELECT 'switch-modules', 'view-modules'
      UNION ALL SELECT 'draft-policies', 'see-policies' UNION ALL SELECT 'review-policies', 'see-policies'
      UNION ALL SELECT 'manage-group-members', 'view-access-groups' UNION ALL SELECT 'remove-personal-data', 'view-removals'
      UNION ALL SELECT 'confirm-bills-settled', 'view-removals' UNION ALL SELECT 'bill-wh-periods', 'view-wh-periods'
      UNION ALL SELECT 'keep-doubles', 'view-wh-periods' UNION ALL SELECT 'manage-exemptions', 'view-exemptions'
      UNION ALL SELECT 'manage-groups', 'view-contacts') n
  ON n.ability = a.ability
WHERE a.withdrawn_at IS NULL
  AND NOT EXISTS (SELECT 1 FROM access_group_abilities b
                  WHERE b.access_group_id = a.access_group_id AND b.ability = n.needs AND b.withdrawn_at IS NULL);
```

An empty answer means nothing needs doing.

## The owner of each personal slot in the fingerprint (#175)

From this release the fingerprint of an audit entry covers who each personal slot belongs to. The formula changed outright, so a trail written before it no longer checks: the *Audit trail* page and `bms:audit-check` report it broken at its first entry with personal text. After the deploy, run "reset staging data" on staging (see "Resetting staging data"), and rebuild a local database with `sail artisan migrate:fresh --seed`. Production holds no trail yet, so it needs nothing.

`bms:audit-check` now also lists personal text wiped from the trail without a confirmed removal of the person it belongs to, and exits 1 when there is any.

## Ops alerts and frozen migrations (#236, #242)

Set `BMS_OPS_EMAIL` in the `.env` of staging and production, if it is not there yet, and rebuild the config cache. From this release the Admin pages warn everyone on them when no backup has succeeded for 36 hours. A deploy takes a backup, so the warning should not show after it; if it does, the backup is failing (see "Backups" in `docs/operations.md`).

From this release the migrations that exist are frozen: `tests/Support/released-migrations.sha256` lists them with their SHA-256, and a test fails when one of them changes. Change the schema with a new migration instead (`CONTRIBUTING.md`).

## Deploying the configuration check (#241)

From the deploy that carries #241, every deploy runs `bms:check-config` before it brings the site back up, and stays in maintenance mode if the server's `.env` is unsafe. On staging, the hardening settings (secure and encrypted sessions, the mail host, the log stack and level) only print a warning in the deploy log; debug pages, a missing `APP_KEY`, a plain-HTTP `APP_URL`, a wrong `APP_ENV` or bad Turnstile keys still keep it down. On production every problem keeps the site down. Older `.env` files were copied from a template with development values, so check staging's (and production's, before the release into `main`) first, over SSH:

```bash
cd ~/bms-staging.bend.org.au
grep -E '^(APP_ENV|APP_DEBUG|APP_URL|LOG_STACK|LOG_LEVEL|SESSION_ENCRYPT|SESSION_SECURE_COOKIE|MAIL_HOST)=' .env
```

`SESSION_ENCRYPT=false` and `LOG_STACK=single` came from the old template; change them to `true` and `daily`, and add `LOG_DAILY_DAYS=30`. Turning on session encryption logs everyone out once. Rebuild the config cache afterwards (see "Changing `.env` on a running site"). The command itself arrives with the release, so the first time you can run it is after that deploy; if it fails there, the deploy's answer lists what to change.

## The migration baseline (#174)

Before go-live we squashed every module's migrations into a baseline: Core `2026_12_16_0001xx`, Register `0002xx`, Work hours `0003xx`, after Laravel's own `0001_01_01_00000x` cache and jobs tables. A new database gets exactly the schema the old migrations made, less four things we dropped on purpose: the unused `policy_settings` table, the always-empty `actor_name`, `actor_email` and `ip` of `audit_entries`, and `contacts.email_verified_at`. It also gets an index on `audit_entries.user_id`. Migrations after the baseline use real `make:migration` timestamps.

Staging (and a developer's local database) was built by the old migrations, which stay recorded in its `migrations` table. The first migration of the baseline, `take_over_older_schema`, sees them there, makes the four drops and adds the index, and every baseline migration after it finds its tables already there and leaves them as they are. So the deploy that brings the baseline needs nothing by hand, and the audit trail keeps its fingerprints. The old names stay in the `migrations` table; `migrate:status` lists only files, so they do not show.

The take-over changes nothing and fails, and the deploy then switches back to the old release (nothing was migrated), when only part of the old migrations ran or when an audit entry still holds a name, email or IP in the dropped columns (an entry from before personal slots). Then run "reset staging data" (see "Resetting staging data") and run the deploy again; on a local database run `sail artisan migrate:fresh --seed`.

The take-over migration was removed on 17 Dec 2026 (#323): staging had been reset, and production starts from a new database. A database still built by the old migrations can no longer be brought up to date: rebuild it with `migrate:fresh --seed` (on staging, "reset staging data").

## Deploying the log-in hardening (#78)

Before the deploy that carries #78, add `TURNSTILE_SITE_KEY` and `TURNSTILE_SECRET_KEY` to the environment's `.env`, or every log-in is refused with an error naming the missing key. On staging, Cloudflare's test keys from `.env.example` will do until real ones exist. Add `BMS_IP_WHITELIST` if some addresses must never be blocked. It also lifts the limit of 5 "Forgot your password?" requests an hour from one address.

The rules it brought, and how to lift a block, are in "Blocked addresses" in `docs/operations.md`.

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

## Releasing the contacts rebuild

Contacts replace the log-ins, people and organisations tables. We rewrote the existing migrations instead of adding conversion migrations, so no data carries over and every environment is rebuilt from scratch.

After this release reaches staging, run the staging reset (see "Resetting staging data"). Staging then holds the seven starter access groups, the seven made-up log-ins from `CoreSeeder` (one per starter group, Finance Team's also a system admin) and the made-up first versions of the two settings policies, as above. The reset does not run `DemoSeeder`, so the register and work hours are empty and there is no Electricity Agreement.

The production steps that followed it are now "The first log-in on production" in `docs/operations.md`.

## The staging reset and the self-updating cron script

The cron script on the server updates itself from the release at every deploy (step 10 of "What a deploy does"), so no hand copy is needed: the first deploy that contains the reset code installs it, and the reset works from the next minute.

## Cleaning up after the failed first FTP upload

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

## Moving staging to the archive deploy (#51)

We first uploaded changed files one at a time, but the first deploy has to send about ten thousand files in `vendor/`, and the FTP server closed the connection after 39 minutes. So the workflow now packs the whole release into one archive of about 5 MB, which goes up in a minute or so, and the server unpacks it next to the live release and switches over.

Staging still had the older cron script from before the archive deploy, which did not know the `request-deploy` file and would never answer. The new script was copied from the `feature/51-archive-deploy` branch to `~/bms-staging.bend.org.au/scripts/cron-deploy.sh` by hand **before** that pull request was merged: the merge into `develop` itself started the deploy, and the server had to run the new script already. The new script ignores everything the old protocol left behind.
