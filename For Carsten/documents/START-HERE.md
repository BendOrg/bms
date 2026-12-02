# New BMS prototype – for Carsten

Hi Carsten, this is the BMS prototype built on 2 Dec 2026 (Tina with Claude), ready for you to review. You can keep it, change it or throw it away. It's plain PHP 8 and MySQL for Bend's cPanel hosting. **Made-up data only.**

## What's in this folder

1. **`bms-prototype.zip`**: the whole code. Unzip it, then follow `README.md` › "Try it on your own computer" (about 10 minutes).
2. **`screens/`**: screenshots of each module.
3. This page.

## What it does

9 modules: Who lives where · Budget & levies · Capital works plan · Work hours (with job board and paper sheets) · Electricity · Sapphs · Reporting (GM pack) · Money owed · Tax.

Shared parts: log-ins and 8 access levels, dated policy settings (no rules hard-coded), an audit trail that can't be changed, backups and Xero import files.

Checks: 34 work-hours checks, 48 rules checks and 41 budget checks pass. All 142 electricity figures match your Python run to the cent. A fresh install from `sql/001…017` passes all of it.

## Please check (in order of importance)

1. **Hosting, before go-live** (Tina: "we can't have an overflow or cache full or problems happening"):
   1. The database user may create triggers: run `sql/010_audit.sql`, then `SHOW TRIGGERS` should list two.
   2. Disk and database quota, and how fast the BMS grows: audit trail, meter photos (up to 8 MB), scans, and nightly backups kept 30 days. Set a quota warning email in cPanel.
   3. Failed log-ins only log the first try per user name and address per hour. Is that enough, or should we also block the address (ModSecurity)?
   4. Two nightly cron jobs: `tools/backup.php` and `tools/verify_audit.php` (it emails if the chain is broken).
   5. PHP limits: memory_limit, max_execution_time, upload_max_filesize / post_max_size (8 MB), and sessions stored outside the web folder.
   6. A monthly audit fingerprint in the finance report, plus a quick test of `php tools/verify_audit.php <fingerprint>`.
2. **Electricity:** six weak spots in the current program, including the shared-credit ÷ 9 rule (open question 73). Also, please send a sample Solax daily export for the house 8 upload.
3. **PDF library** on the hosting, so the BMS can read the Origin bill itself (Composer couldn't be reached from here). The other option is to keep the Python step.
4. **Before real data goes in:** README › "Before it holds real data" (`prototype => false`, https, `base_url`, the register from the *live* data, the real Xero codes, public holidays, the EWON number).
5. **Not built yet:** receipts/expense claims, treasury calendar and decision log, document repository, and direct connections (Xero API, SolarEdge, Solax, Origin PDF).

## How it's built (short)

1. One entry point: `public/index.php?m=<module>&a=<action>`. Only `public/` is reachable from the web.
2. Each module is a folder under `modules/` (`controller.php` + `model.php`) with its own `sql/0xx_*.sql`.
3. Prepared statements, escaped output, CSRF tokens, hashed passwords, and no framework.
4. Nothing is deleted: wrong entries are withdrawn with a reason.
