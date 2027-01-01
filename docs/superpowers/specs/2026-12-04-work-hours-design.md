# Work hours: design

Where this stands (16 December 2026): Built. The work-hours settings and periods now come from policy versions (`2026-12-12-policies-design.md`), and who may do what from access groups (`2026-12-13-access-groups-design.md`). BMS keeps no dates of birth (`2026-12-13-no-birth-dates-design.md`): age plays no part in the hours owed, and children and older residents are exempted by hand. The text below was brought up to the code in #211. Since 18 December 2026 the right to add and manage a group's tasks and projects follows membership of the group, not the convenor's role alone; see `2026-12-18-groups-design.md`. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

Status: draft for approval, 4 December 2026. Phase issue #22, with #23 to #29.

## What are we building, and why?

Every adult at Bend owes a number of work hours each period, set by the Work Contributions Policy (today 4 hours a month, so 24 hours a half-year). Hours not worked are billed at a rate per hour, payable in dollars or in sapphs, one to one. The new period starts on 1 January 2027, the day BMS goes live, so from that day neighbours need to record their hours and the focus groups need task lists to record them against. At the end of June the finance team needs to know who is short, by how much, and who gets the bill.

We build the whole module now, including the four stretch issues, because outside reviewers will look at one finished module at a time: work hours first, then electricity. The prototype under `For Carsten/prototype/` (its README sections on work hours, and `tools/test_workhours.php`) is the specification for behaviour. We write our own code; nothing is copied from it.

We allow first and review later. Anyone may add a task to a group's list and record hours against it straight away, and the hours count at once; the group's convenor gets an email and can decline the task if it should not count. If every new task had to wait for a yes, the review burden would mean little ever got done. The same holds for the job board: a claim counts when it is made, and the group can still say the job is not finished.

The NA may one day decide to stop charging for unworked hours. So the module must work with billing switched off: recording and the task lists keep working, and the overview shows contributions only.

## Goals, non-goals and anti-goals

Goals:

1. Neighbours record their own hours, on a phone or a computer, against a group's task or a task they add themselves.
2. Groups keep task lists; a convenor is told about every task someone else adds and can approve or decline it, and the GM can see the hours recorded against tasks nobody approved.
3. "My hours" shows hours done and owed, and why the owed figure is what it is.
4. The period overview works out hours owed, done and short per person and lot, the amount, and who is billed, and lists the bills to enter in MYOB.
5. The stretch parts: paper sheets, double-entry checks, carry-over and the job board.

Non-goals for this phase: invoicing itself, the payer's choice of dollars or sapphs and recording payments (sapphs and money owed, M3, #45 and #46), Xero, and anything electricity.

Anti-goals, which would make the module a failure even if it works:

1. A rule value in the code. Every number and choice is a dated policy setting.
2. Reasons for exemptions stored anywhere. Only the decision that granted it is kept.
3. A neighbour seeing another neighbour's hours, other than hours recorded for them.
4. An entry edited or deleted. A wrong entry is withdrawn with a reason and stays visible, struck through.

## Approaches

We considered two ways to build the hours-owed rules, which "My hours", the overview and the shortfall list all depend on.

The first reads the period's facts from the register once (occupancies, lot owners, exemptions, hours done) and hands them, with the settings in force, to plain PHP classes that do the arithmetic. The prototype's checks become fast unit tests with made-up facts, and a reviewer can read the rules in one place without SQL in between. It costs one extra piece, the reader that gathers the facts.

The second writes each rule as a query plus some PHP, the way the prototype does. It is quicker to start but the rules end up spread over queries, and every check needs seeded data.

Carsten chose the first. It is also the shape planned for the electricity engine, so the two modules will read alike.

## Settings

Every setting is read as it stands on the first day of the period it applies to, so a rate change on 1 October leaves July to December at the old rate. A missing setting stops the page with a message naming the setting and the date (`MissingPolicySetting`). An empty value is allowed where it means "none" (no cut-off, the normal rate for organisations) and the setting says so in its help text. A choice setting with a value BMS does not know stops the same way, naming the setting, when the rules are read (#205).

We follow two of Carsten's decisions where the prototype differs. Hours are set per period, not per month, and there is one rate per hour, because a dollar and a sapphs are worth the same at Bend.

| Key | Kind | Today's value |
|---|---|---|
| `wh.period_months` | number | 6 |
| `wh.period_starts` | text, months 1–12 | 1,7 |
| `wh.hours_per_period` | number | 24 |
| `wh.hours_per_vacant_lot_period` | number | 24 |
| `wh.vacant_lot_owners_owing` | choice: one, each | one |
| `wh.rate_per_hour` | money | 25 |
| `wh.roles_owing` | text (exists, register) | owner, tenant, family, other |
| `wh.cutoff_days` | number or empty | to be decided by the finance team |
| `wh.max_hours_per_day` | number | 16 |
| `wh.paper_sheet_log_days` | number, whole days | 7 |
| `wh.carry_over` | choice: none, vacant_nonresident, everyone | vacant_nonresident |
| `wh.household_offset` | yes/no | no |
| `wh.bill_to` | choice: lot_owner, person, household | lot_owner |
| `wh.org_billing` | choice: all_hours (each household by the days someone lived in it, #202), shortfall, residents, none | shortfall |
| `wh.alt_currency_name` | text | Sapphs |
| `wh.org_rate` | money or empty (empty = the normal rate) | empty |
| `wh.org_passon` | choice: worked, received, none | worked |
| `wh.org_passon_to` | text | BENCH |
| `wh.billing_on` | yes/no | yes |

`wh.max_hours_per_day` is new: the prototype had it in the code. It applies to every entry: online, from a paper sheet and a job board claim. (`wh.adult_age` and `wh.exempt_from_age` were dropped with the birth dates, #95.) (`wh.board_flag_over_percent` was dropped in #70: a claim over its estimate gets a marker wherever jobs are listed, and no email flag.) The prototype's `wh.task_approver` is gone, because tasks no longer wait for a yes. The values in the right-hand column go into the made-up seed data only; the real values and their decisions are typed in on production.

The period settings (`wh.period_months`, `wh.period_starts`) are checked when saved: the starts must be evenly spaced and, with the length, cover the year without gaps or overlaps, and a new value may only start on the first day of a period (builder's call, to keep periods well defined).

## How the hours owed are worked out

A period runs from a start month in `wh.period_starts` for `wh.period_months` months. Days are counted inclusive, and overlapping stays are counted once.

Periods are stored in `wh_periods` (start, end, and the Work Contributions Policy version the period runs under), so a later change to the period pattern never moves a past period. A period is stored ("minted") the first time a date in it, on or before today, is asked for, with the version in force on its start date; every missing period up to it is minted in order, without gaps, under a lock on the policy row, and the nightly `wh:mint-periods` makes sure the current one exists. A period that has not started yet is worked out from the version that will be in force, as known today, and not stored. Dates more than 24 months ahead (`PeriodMinter::MONTHS_AHEAD`, a technical bound, not a rule) are refused with a 404. The rules of a stored period are read from its own version.

For each person, the calculator counts the days in the period they lived on the lot in a role listed in `wh.roles_owing`; age plays no part (#95). It takes off exempt days (an exemption has a share, 1 for full and 0.5 for half, and a decision reference; where two exemptions of one person overlap, each day counts the highest share, never the sum, #198), and owes `wh.hours_per_period × (counted days − exempt days) ÷ period days`, rounded once, at the end, to 2 decimals. Children and older residents get an exemption by hand (decision reference "Child", say).

Hours done are the hours credited to the person in the period that count: entries that are not withdrawn, on a task that is listed or closed. Entries on a declined task stop counting and stay visible with the convenor's note. An entry with a carry-over period counts in that period instead of the one it was worked in.

The overview goes lot by lot:

1. Someone who owed hours on two lots in the period (a mover) has their owed and done hours split between the lots in proportion, so nothing is counted twice. Each lot's owed and done hours are rounded on their own, and the lot where their latest stay in an owing role began takes the leftover hundredth of each, up or down, so the lots add up to their "My hours" and to their done hours exactly (ruling of 17 Dec 2026, #288). Someone who lives on two lots at the same time owes hours on each, in "My hours" too, and their done hours count once: first on the lots they own, each up to what they owe there, then on the others, and what is over stays on the last of the others, where it can cover a housemate or go into the organisation's pool (ruling of 1 Jan 2027, #446). The register refuses a second home at the same time; the old BMS's data has some.
2. Short is owed minus done, not below zero. With `wh.household_offset` on, short is worked out per household instead, so one adult's extra hours cover another's. A member who owes nothing (fully exempt, or in a role that owes no hours) still counts: all their done hours go into the household's, on the lot they lived on last in the period (#197).
3. Days on which nobody who owes hours lives on the lot make it vacant for that share of the period. The vacant-lot hours are split by days owned (#209): each personal owner owes `wh.hours_per_vacant_lot_period` for the share of the period made of the vacant days on which they owned the lot, rounded once to the hundredth. Their hours not already used on a home lot count there: not for their own hours there, nor, with `wh.household_offset` on, for a housemate's. Each person has one pool of spare hours, spent once, on a housemate or on a vacant lot; someone who owes nothing has all their done hours to spare (#197). A household's shortfall is filled first, from every member's spare hours, and only what is left goes to the vacant lots (ruling of 17 Dec 2026, #328). The hours that cover housemates come first from spare hours that could not go to a vacant lot of the member's own (all of a member's spare when they owe no vacant-lot hours, the part beyond those hours when they do), and only then from an owner's spare that would go to their vacant lot, so the most is left for the vacant lots. Within each of the two, members lend in proportion to their spare hours, rounded to the hundredth, and the last of them by contact id takes the leftover hundredth, so exactly the hours that covered a housemate are lent and none is spent twice. When a lot has more than one owner on a vacant day, `wh.vacant_lot_owners_owing` says whether only the owner marked "receives invoice" (else the longest-standing) owes that day (`one`) or every owner does (`each`) (#72). A day on which the lot has no owner, or an organisation is that owner, falls on nobody. An owner who sold during the period owes for their own vacant days and gets a bill of their own; a buyer owes from the day they bought. A second household on a lot that stands empty while the first is lived in owes nothing.
4. A lot owned by an organisation follows `wh.org_billing`: the organisation pays for all hours owed (each household on the lot for the days someone lived in it during the period, at `wh.org_rate`), pays for hours not worked, each resident is billed, or nothing is billed. The pass-on (`wh.org_passon`) is the value of hours worked or everything received, shown as an amount to pass to `wh.org_passon_to`. Households have no dates of their own; the people in them do (ruling of 17 Dec 2026, #202). Under `all_hours` a household costs `wh.hours_per_period` for the share of the period on which at least one person in a role listed in `wh.roles_owing` lived in it, the days counted as a vacant lot's are (#209): from the stays, both ends included, a day two people share counted once. The days of all the lot's households are added up and the hours rounded once to the hundredth. A household nobody lived in during the period, or only someone in a role that owes no hours (a visitor or house-sitter), costs nothing. The note and the shortfall line say what was counted, for example "2 households, lived in for 184 and 92 days of 184". An organisation that has the deal with Bend and is billed for its shortfall pays for its lots together: the hours its residents did on one lot make up another lot's shortfall, and each lot carries its share of what is left (`docs/superpowers/specs/2026-12-20-org-pooled-hours-design.md`, #408). Under `all_hours` the deal leaves the bill alone and shares the worked hours that are passed on, lowest lot number first (#448).
5. Who is billed follows `wh.bill_to`: the lot owner (unpaid hours are a debt against the lot, and a private landlord is billed for their tenants), each person, or each household (`household`: the resident marked "receives household bills" in the register gets the bill for their household; hours owed for an empty lot still go to the lot owner) (#72). An owner who sold during the period is billed on their own for their vacant days, whoever the lot's bill goes to (#209). When a lot has several owners, usually a couple or a family living on the lot they own, the bill goes to the owner marked "receives invoice" in the register (see below). That owner pays in Australian dollars or in the alternative currency named by `wh.alt_currency_name`. The register keeps each owner's choice with the date it starts, like a signed policy, and the choice in force on the period's first day (or on the owner's first day, for an owner who bought during the period) applies to the whole period. The overview and the shortfall list show it; amounts stay in dollars. Only a bill paid in the alternative currency needs `wh.alt_currency_name`; without it, everything else in work hours still works. The choice is dated, but the "receives invoice" and "receives household bills" ticks are not: when a tick moves, the live figures of an earlier period, recalculated today, name the new recipient. A bill once made does not move with it (ruling of 17 Dec 2026, #191): marking a period billed stamps each line with the contact it went to, beside the payer's name, and the shortfall page reads the billed lines' recipients from the bill, never from today's tick (it shows the bill as changed when the live list would now go to someone else). A final account likewise keeps who received the household's bills when it was raised. An ownership that has ended keeps its tick, which every reader ignores once the ownership no longer runs on the day it looks at.
6. The amount is short × rate, priced once per bill. Where each person or each household gets a bill, the lot's amount on the overview is the sum of those bills, each priced on its own, not the lot's short × rate, so "To invoice" matches the shortfall list to the cent; the two differ only when the rate has cents (ruling of 17 Dec 2026, #288). With `wh.billing_on` off, amounts and the shortfall list are not shown.

Hours belong to people, not households (ruling of 16 Dec 2026). A household cannot be switched off from work hours; the only way out is an exemption for a person. The register's household "does work hours" tick was removed for that reason: it never changed anyone's hours, and an organisation billed all hours pays for every household on its lot that someone lived in, by the days lived in (rule 4). The column stays in the database, unused.

Every line carries plain notes saying why ("part of the period, 92 days", "owner of a vacant lot", "exempt (CC 3 Mar 2027)"), because a neighbour who disagrees with a figure needs to see where it came from.

The prototype's checks in `tools/test_workhours.php` become our unit tests: the period boundaries, counting overlapping and back-to-back stays, the mover split, the vacant lot and its owner house-sitting elsewhere, the organisation lot under each `wh.org_billing` value, the vacant share after moving out, a rate change taking effect from the next period, exemptions (which now also cover children), roles owing, and household sharing. The prototype's age checks went with the birth dates (#95). Each gets made-up facts in the test itself.

## Code layout

A new module, `modules/WorkHours/` (namespace `Modules\WorkHours`, views `workhours::`), with its own service provider registering its abilities and settings.

The calculation sits in `Modules\WorkHours\Obligations`:

1. `Period`: start, end, days and label; a stored one also carries its `wh_periods` id and policy version.
2. `PeriodCalendar`: every lookup of a period (the one containing a date, the previous and the next), through `PeriodMinter`, which stores periods as described above.
3. `WorkHoursRules`: every setting above, read in one place from the period's version. It throws `MissingPolicySetting` for a missing value, and parses the choice settings into enums (`BillTo`, `OrgBilling`, `OrgPassOn`, `CarryOverRule`, `VacantLotOwners`) so an unknown value stops there.
4. `PeriodFacts`: plain data for one period (people, occupancies with roles, lots and households, lot owners, exemptions, hours done per person), filled by `PeriodFactsReader`, the only class here that touches the database.
5. `ObligationCalculator`: from rules and facts to a `PeriodOverview` (lots, each with person lines, a `LotKind` and a `BillMode` to branch on) and to one person's "My hours" figure.

The other classes are ordinary Laravel: models with `RecordsAudit` and `NeverDeleted`, controllers, Blade views with htmx, and abilities in `Modules\WorkHours\Access`.

## Data

One change reaches into the register. Each lot-owner record gets a "receives invoice" tick (`lot_owners.receives_invoice`), shown next to the owner on the lot page and set by whoever may edit the register. It names who of several owners gets the invoices for the lot: the work-hours bill now, and the levy invoices in M2. A lot with current owners always has exactly one of them ticked. The first owner entered for a lot is ticked by default, and the tick can be moved to another current owner later: ticking one clears it on the others, in one transaction, each change audited. The tick cannot be taken off without putting it on someone else. When the ticked owner's ownership ends and other owners remain, the tick moves to the longest-standing remaining owner, and the first owner entered after a sale gets it. The migration ticks the first-entered current owner of each existing lot. Changing the tick is an audited edit of the owner record, which we allow under rule 10 because it is a contact preference, not a fact about ownership.

The module's own tables are new. Every model records audit entries and is withdrawn, never deleted.

1. `wh_projects`: group, name, optional budget-line reference (empty until M2), active or completed.
2. `wh_tasks`: project, name, scope ("not the planted windbreak strip"), status (listed, declined, closed), added by, approved by and when, declined or closed by and when, note.
3. `wh_entries`: worker, credited to, task, work date, hours (2 decimals), note, entered by, count-in period (carry-over), paper sheet, "not a double-up" confirmed by, double reviewed by, plus the withdrawal columns.
4. `wh_exemptions`: person, from, to (open), share, decision reference. No reason column.
5. `wh_paper_sheets`: reference (P-2027-004), whose sheet, date handed in, received by, total written on it, status, checked by and when, reason if the total differs, optional scan.
6. `wh_board_jobs`: the job board's own fields, one row per board task: state (open, taken, claimed, done, withdrawn), estimated hours, needed by, posted by, taken by, claimed on, claim photo, checked by, check note.

## Allow first, review later

> Changed on 1 January 2027 (#460, #462, `docs/decisions.md`): nobody approves a task or checks a claimed job, no email goes out about a new task, only officers decline a task, and hours can go on any group's task, which makes the person a member. Where the text below says otherwise, the decisions win.

When someone adds a task, or posts a job on the board, it is listed at once and hours can be recorded against it. BMS emails the convenors of the task's group, leaving out the person who added it; a group with no other convenor sends the email to the Secretary. The email names the task, the group, who added it and its scope, and links to the task list, where a convenor can:

1. approve it: BMS records who approved it and when, and it no longer shows as new,
2. decline it with a note: its entries stop counting and stay visible with the note, and everyone with hours on it gets an email, or
3. close it when the work is finished: its hours keep counting, and it leaves the record form.

A task added by one of the group's convenors, the Treasurer or the Secretary is approved as it is added, since they are the ones who would approve it; no email goes out. Approval does not change whether hours count: hours on a task nobody has approved still count. What approval gives is a record, so the GM can see how much work went on tasks no convenor ever looked at (see the report below). A task can be declined while its period can still be recorded (the cut-off below); after that only the Treasurer and Secretary can decline or withdraw. The Treasurer and Secretary can do everything a convenor can, for any group. Projects are added and completed by a group's convenors, the Treasurer or the Secretary; a completed project leaves the lists but its hours still count.

> Changed on 2 January 2027 (#476, `docs/decisions.md`): nobody claims a job any more. Whoever took it records hours on it on *Record time* as they go and marks it completed.

How the job board works: a group's member, or anyone, posts a job under one of the group's projects or its "General jobs" project (made when first needed), and the convenors are emailed as for a task. A neighbour takes it, then claims it with the date finished and the total hours; the claim creates an entry for them on the job's task, which counts at once. The group can check it as done, or say "not finished yet" with a note, which withdraws the claim's entry and gives the job back. A claim over the estimate gets an "Over estimate" marker wherever the job is listed. Nobody checks their own job. Board tasks are not offered in the ordinary record form.

Emails are Laravel mailables. They go on the database queue, one job per recipient, once the change is committed, and the scheduler sends them within about a minute; a mail that cannot be sent is written to the audit trail (#204). If the convenors find one email per task too many, a daily summary can replace it later.

Ruling for rule 10: a task's steps (approved, declined, closed, a project completed) and a board job's steps are changes of state on the record, saved through the model and audited. They are allowed. Entries are never changed: a correction is a withdrawal and a new entry.

## Who may do what

| Ability | Who |
|---|---|
| Record own hours, see "My hours", use the job board | everyone with a person record |
| Record for someone else | Treasurer, Bookkeeper, Secretary |
| Add a task, post a board job | everyone with a person record |
| Approve, decline or close tasks; add and complete projects; check board jobs | the group's convenors, the Treasurer, the Secretary |
| Unapproved-tasks report | Treasurer, Bookkeeper, Secretary; Auditor reads |
| Period overview, shortfall list, possible doubles | Treasurer, Bookkeeper; Auditor reads |
| Exemptions | Treasurer, Secretary enter; Auditor reads |
| Paper sheets | Treasurer, Bookkeeper, Secretary |
| Withdraw an entry | the person for their own online entries in the open period; Treasurer and Secretary for any |

Group roles come from the register's `group_memberships`: "convenor" is the membership's `group_role`, not the Convenor access level, and membership is as it stands at the time of the approval.

House-sitters with a log-in and a person record can record hours and see "My hours"; whether they owe any follows `wh.roles_owing`.

Carry-over (from the prototype): under `vacant_nonresident`, a person may use it in a period when they owe a lot's vacant-lot hours in that period, by the same owner rule as rule 3 (they owned it on a day it was without residents, as `wh.vacant_lot_owners_owing` picks the owners of that day, #209), and they do not live on it; under `everyone`, anyone may. They choose to count an entry in the period it was worked in, the one before, or the one after, and it counts there only.

Dates (builder's call): no future dates. The earliest date that can be recorded is the start of the previous period while today is within `wh.cutoff_days` of its end (an empty value keeps the previous period open), otherwise the start of the current period. The same limit applies to everyone; a paper sheet's limit counts from the day it was handed in. A paper sheet can be logged only if it was handed in at most `wh.paper_sheet_log_days` days before the day it is logged, read from the version in force that day; an older sheet is refused with the limit in the message (#202). A neighbour may withdraw their own online entries while that date can still be recorded; the Treasurer and Secretary may withdraw any entry at any time, with a reason. Once a period's invoices are entered, someone with `bill-wh-periods` marks it billed (#202): the shortfall lines and totals are stored, each line with the contact who received it (#191), and until the mark is withdrawn with a reason nothing in work hours may change the period's figures (new or carried hours, withdrawn entries, exemptions over its days, declining a task with hours in it). The shortfall page shows the billed figures beside the live ones when they differ, for example after a back-dated register change.

Exemptions (builder's call): the decision reference is short free text (up to 80 characters), and its help text says not to write reasons. The share is any value above 0 and up to 1.

## Pages

1. **Work hours** (`/work-hours`): this period's hours done out of owed, with a bar, what is left and why, and the entries, including hours someone else did for you. When hours are left and the job board has open jobs, a line points to the job board (it was a setting, `wh.board_nudge`, until #69).
2. **Record time** (`/work-hours/record`): date (no future dates; not before the earliest open date, which follows `wh.cutoff_days`), a task from the lists or a new task under a group's project, hours, note, "who do these hours count for?" (anyone at Bend that day, #477), and "count these hours in" when carry-over allows. The double-entry checks run before saving.
3. **Task lists** (`/work-hours/tasks`): per group, projects and tasks; add a task; for convenors, tasks not yet approved, with approve, decline and close.
4. **Period overview** (`/work-hours/periods/{start}`): the lots with their people, totals, and links to the shortfall list and the possible doubles. A lot with several households lists its people by household; on a private lot each household says how many hours are missing or over, since its hours help no other household (#450).
5a. **Work hours billing** (`/work-hours/periods/{start}/billing`, #467): the same lines under each payer with one total, and what each organisation may invoice Bend for hours worked.
5. **Shortfall list** (`/work-hours/periods/{start}/shortfall`): the bills to enter in MYOB, one line per payer and lot: payer, lot, hours short, amount, and a description listing whose hours.
6. **Possible doubles**: same person, day and task groups not yet looked at, and days over the maximum; withdraw the wrong line or keep all.
7. (Removed in #462: the report on unapproved tasks.) **Unapproved tasks** (`/work-hours/periods/{start}/unapproved`), a report for the GM: the total hours recorded in the period against tasks nobody approved, then each such task with its group, project, when it was added, its hours and how many people recorded them. It names no one, because it goes before the whole meeting; the Treasurer can follow a task to its entries if needed. The period overview shows the total with a link.
8. **Work-hours summary** (`/work-hours/periods/{start}/summary`), the GM dashboard described below.
9. **Exemptions**, **Paper sheets** (with a printable sheet of 14 lines and this period's task codes), and the **Job board** (open jobs, my jobs, claim, check).

## Reports for the GM

Reports are dashboards that can be shown live during a General Meeting, and each one also prints cleanly to be filed with the minutes. They do not offer CSV downloads. On screen a report leads with its few key figures in large type and keeps its tables short enough to read from the back of the room; the print layout (Tailwind's `print:` variants) drops the navigation, shows the period, the date printed and the settings in force, and breaks pages between groups rather than inside a table.

The module has two such reports: the unapproved tasks above, and a work-hours summary for the period. The summary shows hours owed, done and short across Bend, the hours per group, and the number of lots with a shortfall and the amount, without names. The period overview stays a working page for the finance team, because it names people.

The module has no file downloads at all. The finance team enters the work-hours invoices in MYOB with the shortfall list open in BMS beside it, until the Xero connection in M3.

## Go-live note

`wh.cutoff_days` is still for the finance team to decide. Until they do, the Treasurer types it in on production with an empty value and the decision "Interim, treasurer, pending finance team", which keeps the previous period open for recording. The code needs no change when they decide: a new dated value takes over from its start date.

## Uploads

Paper-sheet scans and job photos are stored on the private local disk, outside `public/`, and served through a controller that checks the same ability as the page. Images only, with a size limit in the validation.

## Tests and seed data

Unit tests for the calculator, as above. Feature tests for each page and ability, including the double-entry warnings, the cut-off, the convenor emails (with no email to the person who added the task), declining and its effect on the hours, and withdrawal. A seeder in `modules/WorkHours/Seeders/` makes up projects, tasks, entries, an exemption and a paper sheet, and refuses production.

## Left to the builder

The exact column types and indexes, how the overview is paged or grouped on a phone, the wording of the notes (plain, as in the prototype), and whether the printable paper sheet is an HTML print page or a PDF (HTML first).
