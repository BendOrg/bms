# Where BMS stands now

The designs and plans in `docs/superpowers/` are dated snapshots: each says what we meant to build on the day it was written, and later work changed some of them. This page says which document to read for each part of BMS today, so you do not have to work out from the dates which one still holds. Each design and plan also carries a line near its top saying whether something later replaced part of it. Where a document and the code disagree, the code is right, and the document needs fixing.

Last checked on 16 December 2026, with Core, Register and Work hours built and Electricity not started.

## The whole system

`docs/superpowers/specs/2026-12-03-bms-rebuild-design.md` still gives the goals, the milestones and the rules every module follows (they are also in `CLAUDE.md`). Two parts of it are out of date: BMS has no fixed access levels any more, and log-ins are part of contacts. Both are described below.

## Core

- Who may do what: access groups, each holding abilities, set up on the Access groups page (`specs/2026-12-13-access-groups-design.md`). There are seven starter groups; code checks abilities only and never names a group.
- Contacts and log-ins: one record for every person and organisation, with an optional log-in (`specs/2026-12-07-contacts-design.md`).
- Policies, their versions and settings (`specs/2026-12-12-policies-design.md`).
- Forgot your password? (`specs/2026-12-13-forgot-password-design.md`) and two-step log-in (`specs/2026-12-15-two-step-login-design.md`).
- Removing a person's data (`specs/2026-12-13-data-removal-design.md`).
- Switching modules on and off (`specs/2026-12-12-module-switch-design.md`).

## Register

- The NA Roll (`specs/2026-12-14-na-roll-design.md`), with the agents stored as organisation contacts (`specs/2026-12-14-agent-contacts-design.md`) and the managing agent on the household (`specs/2026-12-14-household-agent-design.md`).
- Owners and their tenancies (`specs/2026-12-14-owner-tenancies-design.md`), widened by owners and residents recording moves (`specs/2026-12-15-owners-manage-household-moves-design.md`).
- No dates of birth are kept (`specs/2026-12-13-no-birth-dates-design.md`).

## Work hours

`specs/2026-12-04-work-hours-design.md`, except that the settings and the periods now come from versions of the Work Contributions Policy (`specs/2026-12-12-policies-design.md`) and the rights from access groups.

## Running the sites

`docs/operations.md` (the runbook: deploys, backups, the scheduler, the settings in `.env`, the go-live checklist, what to do when something breaks), `docs/release-notes.md` (one-off steps for particular releases) and `docs/new-cpanel-account.md` (setting up a new hosting account). Rulings are listed in `docs/decisions.md`.
