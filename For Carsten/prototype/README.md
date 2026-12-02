# Bend BMS – prototype

A working prototype of the new BMS, built in plain PHP 8 and MySQL for Bend's cPanel hosting, with **made-up data only**. It's a starting point for Carsten to keep, change or throw away – not yet a live system.

Made 2 December 2026 (Tina with Claude). Tested on PHP 8.3 and MariaDB 10.11; a fresh install from the SQL files passes every check (34 work-hours, 48 rules, 41 budget, 142 electricity figures).

**Modules in it:** Who lives where (register) · Budget & levies · Capital works plan · Work hours (incl. job board, paper sheets, double-entry checks) · Electricity · Sapphs · Reporting · Money owed · Tax · plus the shared parts: log-ins and access levels, policy settings, public holidays, audit trail, backups, Xero import files. Screens of each are in `screens/`.

## Try it on your own computer

1. Create a database and a user, for example in MySQL or MariaDB:
   `CREATE DATABASE bend_bms_proto CHARACTER SET utf8mb4;`
   `CREATE USER 'bms_proto'@'localhost' IDENTIFIED BY '<a password>';`
   `GRANT ALL ON bend_bms_proto.* TO 'bms_proto'@'localhost';`
2. Load the tables in order: every file in `sql/`, from `001_core.sql` to `017_tax.sql` (e.g. `for f in sql/*.sql; do mysql bend_bms_proto < $f; done`). `010_audit.sql` needs the right to create triggers.
3. Copy `config.sample.php` to `config.php` and put in the password.
4. Load the made-up data: `php tools/seed_fake_data.php` (24 lots, 31 households, 69 people, three budget years, an electricity quarter; run it again any time to start fresh – **never on the live site**).
5. Start it: `php -S 127.0.0.1:8088 -t public`, then open http://127.0.0.1:8088. Use **"Viewing as"** in the header to try each access level (treasurer, bookkeeper, Secretary, convenor, neighbour, house-sitter, auditor, sapphs keeper).

On cPanel, only the `public/` folder should be reachable from the web; everything else sits above it. Photos and scans are stored in `storage/` (not reachable from the web).

## Who lives where (register)

1. **Overview:** every lot with house number, unit entitlement, registered number of households, current owner, who lives there now, and whether the Electricity Agreement is signed. Search by name or house number. Tiles for empty households, final accounts still to do, corrections to check, and residents who haven't confirmed their details yet.
2. **A lot's page:** owners over time (a person or an organisation with a contact person), each household with its residents, past residents greyed out, agreement status.
3. **Someone is moving in:** pick an existing person or type a new one, owner/tenant/family, date. Warns if the household has no Electricity Agreement yet.
4. **Moving out:** sets the moving-out date (nobody is ever deleted) and puts a **final account** on the finance team's list (levies, electricity to that date, unworked hours).
5. **A person's page:** where they live or lived, what they own, their focus groups and teams, contact details.
6. **Audit trail:** every change with who, when, and before → after. Nothing in it can be edited.
7. **Modules:** each part of the BMS can be switched on or off; the register is always on. Receipts, levies (on their own) and documents are listed but not built yet.
8. **Welcome on first log-in:** anyone linked to a person sees "Welcome to the new BMS!" first, with their details preloaded from the old system: name, where they live, phone, email and groups. Each field has an Edit button; groups can be unticked or added. Where they live can't be changed by the neighbour: "Not right?" sends a correction to the Secretary ("Corrections to check"). Saving confirms the details, so the screen only appears once. Try it with "Viewing as: Neighbour".
9. **My details, any time:** everyone linked to a person can change their name, phone, email, postal address and groups whenever they like (logged in the audit trail).
10. **How someone lives in a house (Tina's sketch, 2 Dec 2026):** a drop-down – owner, tenant, family or partner, visitor, house-sitter, other – with a little (i) that explains it once chosen, e.g. "House-sitter: lives here temporarily, looking after the house; is not responsible for work hours." Which roles owe work hours is a policy setting (`wh.roles_owing`), and the (i) text follows it. On "My details" people can add a stay at another house as visitor, house-sitter or other (with "until about") and say when they've left; changing how they live in their own home goes to the Secretary, because it affects who owes hours. Example: "Viewing as: Neighbour – housesitter" (owns vacant lot 17, house-sitting at 11).
11. **Download (CSV):** current residents with contact details, for the finance team and Secretary (the download itself is logged).

## Budget & levies (the backbone)

From Level 2 – Budget & levies (29 Nov 2026) and the FY27 workbook (`budget-workbook-explained.md`). The made-up data has FY26 (closed), FY27 (adopted, actuals to 30 Nov 2026) and FY28 (draft).

1. **Years and stages:** Bend's year runs May–April. Draft → proposed (needs the CC decision) → adopted (needs the AGM reference) → closed. A draft with a line missing its split can't be proposed.
2. **Lines** per group or team, each with a fund (Admin, Capital Works, Land – the Land fund isn't levied), an account code (one line per account, so actuals match), a stable code (links years and projects), spending or income, and its split. Per line: last year's budget and levy (carried over automatically, not copied and pasted), last year spent (from last year's actuals) + estimate to year end, unspent, new budget, **levy = new budget − unspent** (setting `budget.carry_forward`), income (interest) reducing the levy, and the split by unit entitlement / per household – own split or **pro-rata** (the fund's overall split, setting `budget.prorata_basis`). Adjustments are separate rows with their reason, not hidden in a formula.
3. **Who edits:** a group's convenor (or its parent focus group's) edits its own lines while the budget is a draft – "each team decides the split for its own lines"; the finance team edits all lines until the AGM. Nobody edits an adopted budget's lines.
4. **Versions** (like the 100/200/300/400 workbooks): frozen copies, compared line by line with each other or with the budget now. Adopting freezes the budget as a version.
5. **Adopted = frozen:** an adopted year's budget, levy and levy roll come from the frozen copy – a late actuals import or a change in the register doesn't alter what the AGM adopted and was invoiced.
6. **Levy roll:** per levied fund, unit-entitlement part ÷ total unit entitlements and household part ÷ households; plus waste per household (council bill − the NA's share − extra bins) and extra bins on top. Households counted on the count date (setting `levy.household_basis`); lots without a household pay the unit-entitlement part only. A check shows the lots adding back up to each total (a few cents of rounding). CSV, and the Xero levy invoice file (items Levy-A/Levy-S/Charge/Waste and accounts as settings) once adopted.
7. **Budget against actual:** actuals imported per account (CSV or pasted, from MYOB now and Xero later); accounts not matched to a line are listed. Each group sees its budget now, spent and % used. Neighbours see adopted budgets and their own lot's levy.
8. **Changes since the AGM:** within a group its convenor approves; between groups, or new money, the CC (recorded by the finance team with the decision). Not more than is left on a line; not between funds.
9. **Projects** belong to a budget line (by code, so the link carries over each year); the work-hours task lists show the line.
10. **Timetable** counted back from the AGM date (setting `budget.timetable`); next year's budget is started from an adopted one in one step.

## Capital works plan

As the FY27 capital-works workbook: per asset, replacement cost indexed from its base year (setting `cw.index_percent`, today 4% + 2%), a steady amount per year plus any shortfall spread over the years left, nothing once fully provided, no catch-up once its year has come. The replacement year is **a prompt to look, not a deadline**: groups record "checked / repaired / keep going – look again in …"; only the finance team records a replacement or removal. Totals by group and category; a check of the fund balance against the provisions; **"Hand the contributions to the budget"** writes one capital-works line per group into the draft budget (raised in full – no carry-forward); once adopted, the year's contributions are booked as provisions per asset.

## Reporting (the GM pack)

One printable page per year, to the latest actuals import: **1** the funds (opening + in − out + interest share = now) with the check *funds = net assets excluding sapphs*; **2** interest shared by the written rule (tax set aside first; settings `report.interest_tax_percent`, `report.interest_share`) with the proposed journal; **3** spending against the budget per group; **4** money owed – totals only, no names, and what it costs everyone; **5** capital works, sapphs ("how should we spend it?") and the last electricity quarter. Inputs: opening balances (from the AGM accounts), balance-sheet figures, and which fund each account belongs to.

## Money owed

What is owed comes from the accounting software's aged receivables (CSV now, Xero later). The **debtors policy's steps** (setting `debtors.steps`: friendly reminder → second reminder with the payment-plan offer and hardship information → letter → finance-team contact as the exception → recovery notice with 30 days' notice) are suggested one at a time, in order; a person does each and ticks it off. Reminder text with the National Debt Helpline. **Payment plans within the Act:** up to 12 months, no fees, answered within 28 days, refused only with reasons on the cl 17I ground; no recovery steps while a plan is kept. Interest on overdue levies is a setting (none, or the Act's 10% simple after a month) and only shown. Names and amounts: finance team only.

## Tax

Interest received by date (for the July–June return), **term deposits** with expected interest and a warning when one has matured with no interest recorded (the $6,825 missed in Feb 2026), PAYG instalments with due dates (setting) and payments, and the return checklist with who lodged it and how. Only interest is assessable (mutuality).

## Work hours

1. **My hours:** this period's hours done out of hours owed, with a progress bar (orange = counted, striped amber = waiting for a group's yes), what's left and why (e.g. turns 18 during the period, owner of a vacant lot), and the list of entries – including hours someone else did for you.
2. **Record time:** only after the work is done (no future dates); within the open period or the cut-off after the last one. Pick a task from a group's list, or describe **your own idea** and pick the group's project: those hours wait until the group says yes. Tick "these hours count for someone else" (e.g. the host family doing hours for their house-sitter). The Secretary and finance team can record for someone else (paper sheet); the audit trail notes who typed it.
3. **Group task lists:** what counts is what a focus group or the CC agrees is necessary (the policy). Each group keeps its own tasks with a scope ("not the planted windbreak strip"), says yes or no to own ideas, adds and closes tasks. This is how the tree-planting/mowing clash is caught: both are tasks of the same group, and an unplanned tree waits for that group's yes.
4. **Period overview (finance):** per lot, each person's hours owed (from the register, birthdates and the settings – part-periods, turning 18, exemptions by CC decision without reasons), done, waiting, short, the amount at the period's rate and who's billed (the lot owner; organisation lots pay for all hours). Download the shortfall list (CSV) to check before invoicing. If billing is switched off, it shows contributions only.
5. **Birthdates and children:** date of birth on "My details" (seen only by the person, the Secretary and finance). Children are listed under their carer until the adult age, then counted automatically.

## Work hours: carry-over and group approvals

1. **Carry-over** (`wh.carry_over`, policy: non-resident owners of vacant lots): those allowed see "Count these hours in: this / next / previous period" when recording. The hours then count in that period only.
2. **Group roles:** each group has a convenor (set on the task lists page by the Secretary or treasurer). Who says yes to own ideas and adds or closes tasks follows `wh.task_approver`: the convenor; any two members (first yes waits for a second); or the group at its meeting (the meeting has to be named). Nobody decides on their own idea.

## Projects and the job board (work hours)

1. **New projects (categories):** on *Group task lists*, whoever decides for a group (setting `wh.task_approver`: the convenor, any two members, or the group at its meeting) adds a project – optionally linked to a budget line – then its tasks. "Project completed" takes it off the lists; its hours still count.
2. **Job board** (*Work hours → Job board*, for everyone): stand-alone jobs, e.g. "paint the bench outside the Neighbourhood House" (Social Focus Group).
   - A group posts a job (what, details, group, optional project, about how many hours, needed by). Anyone else can suggest one; it shows once the group says yes.
   - A neighbour presses **I'll do it** → it leaves the open board and appears under *My jobs* (they can give it back).
   - When it's done they **claim their hours** (finished on, total hours, optional photo, note). The hours show as "waiting".
   - The group **checks**: "Done – hours count", or "Not finished yet" with a note (the claim is withdrawn and the job goes back to them). Nobody checks their own job; if the person who'd normally check did it, the finance team can check. A claim well over the estimate is flagged.
   - Double-entry and cut-off rules apply; board jobs aren't offered in the ordinary record form. Every step is in the audit trail.

## Work hours on paper

1. **Print a paper sheet** (Work hours page): name, period, 14 lines and this period's task codes (T1, T2 …). The Secretary can print one for anybody, or blank.
2. **Paper sheets** page (Secretary, finance, treasurer): each sheet handed in is logged and gets a number (P-2027-004) to write on it, with the hand-in date (the cut-off counts from that day, not the typing day), the total written on it and an optional photo or scan.
3. Its lines are entered against the sheet. The same person, day, task and hours entered twice (e.g. on paper and online) is stopped unless ticked "not a double-up".
4. **Check off** when all lines are in: if the total differs from the sheet, a reason is needed.
5. The neighbour sees "from paper sheet P-…" next to those hours; the audit trail records who entered each line.

## Double entries (work hours)

1. **When a line is entered** (online, on paper or on someone's behalf), the BMS looks for the same work already recorded: exactly the same line; the same task and day with different hours; someone else having recorded that task and day for this person; or more than 16 hours on one day. A double-up warning needs "I've checked: not a double-up" to save; more than 16 hours in a day isn't saved at all.
2. **Before billing:** *Possible double entries* (from the period overview, which shows how many are waiting) lists every same-day, same-task, same-person group not yet looked at, with how each line came in (online or paper sheet number) and who entered it. Finance withdraws the wrong line or confirms "separate work – keep all".
3. **Nothing is deleted:** a wrong entry is *withdrawn* with a reason, stays visible (struck through) to the person and in the audit trail, and stops counting. People can withdraw their own online entries; paper lines and older entries are withdrawn by the Secretary or treasurer.

## Electricity

The quarterly calculation is a **straight port of the treasurer's tested Python program** (`bend_elec.py`, Nov 2026) into PHP: same method (the factor method, solved exactly), same Excel-style rounding. `php tools/test_electricity.php` feeds it the October 2026 quarter (house keys and readings only, no names – `tools/elec_fixture_2026_10.json`) and compares **142 figures with the Python run: all match to the cent** – every household's usage, bill, credit and net, the price ($0.3463), the solved factor (1.2447), the shared credit ($116.30), the item totals and the shortfall ($1,268.31).

1. **Meter readings (phone):** for each house, the Neighbourhood House and the shed – last reading on the left, today's on the right, a photo of the display, "estimated" tick, and an on-the-spot check (lower than last time, or more kWh a day than the setting). Readings are never changed; a correction is a new entry.
2. **The quarter:** choose the two reading dates, enter and check the Origin bill figures and the Green Power cost, **Calculate**. The review shows warnings (missing readings, bill parts not adding up, implausible balance), how the price and credit were worked out, the electricity balance, every household, the totals to tick off in the accounts and the cost to the NA. Every input, setting and result is saved with the quarter.
3. **Sign-off by a second person** (not the one who calculated – no self-approval) releases the bills and the invoice lines (CSV with usage, own-solar and shared-credit lines). A signed-off quarter can't be changed.
4. **Households see their own bill:** meter, period and days, readings (estimated marked), usage × price, solar credit, to pay, issue and pay-by date, how to pay, help if you're having trouble, enquiries and the ombudsman – the particulars the AER guideline asks for. Pay-by = the later of the Electricity Agreement's four weeks and the AER's 13 business days (both settings). No late fees.

**Settings, not code:** the method, the factor (auto or fixed), tolerance, battery estimate and number of batteries (with history: 7.5 → 4.2 kWh a day from Oct 2026), how the balance is closed, households sharing the shared credit (empty = counted from the register's "shared credit" flag), the plausibility limit, pay-by rules, the text printed on bills, and the accounting item codes. Household flags (solar, shared credit, portal export, meter identifier) sit in the register.

Also:
1. **No estimates on first or final bills** (AER): a household whose payer moved in or out during the quarter and whose reading is ticked "estimated" stops the sign-off with a clear message.
2. **Public holidays** skipped in the 13-business-day pay-by count. They're data on the *Public holidays* page (under Policy settings), seeded with NSW 2026–27 dates marked "to check".
3. **Shared credit rule** as a setting (`elec.shared_credit_divide`): divide among all marked households (today's program) or only those billed this quarter. With "all", a missing reading gives a warning that a share goes to nobody.
4. **Battery readings** as an alternative to the estimate (`elec.battery_source`). Add a community meter with the code `Batteries` (inverter reading) to enter them.
5. **File for Xero import** after sign-off (see *Xero import files* below).

**Waiting on others:** reading the Origin PDF automatically (a PDF library has to be installed on the hosting – Carsten's call; until then the 13 figures are typed in, or come from the Python program); the Solax portal upload for the portal house (needs a sample export); SolarEdge and Xero direct connections (need Bend's API keys).

## Net producers (electricity credit)

A household that produced more than it used gets a bill that says **"Your credit $X – nothing to pay"** instead of "To pay". What happens to the credit is a policy setting (`elec.net_credit`, for the finance team to decide – question 74): used against the next bills (shown as "Credit from your last bill") and refunded on request, or paid out each quarter. A final bill's credit is always paid out. Finance sees **Credits owed to households** on the Electricity page and marks a refund with its bank reference, which stops it carrying forward. In Xero the credit is a credit note (the import file lists it separately), allocated to the next invoice.

## Sapphs (BVLETS)

Following Level 2 – Sapphs (29 Nov 2026): **sapphs stay out of Xero**; the BMS keeps the list, the **sapphs keeper** (own log-in role) records each transaction in BVLETS and checks the statement quarterly.

1. **Dollars or sapphs:** each person chooses on their Sapphs page (or *My details* → Change), with their BVLETS account number; dollars is the default. The choice is dated, so a period uses the choice in force at its end, and its history is kept. The Secretary or sapphs keeper can set it for someone (e.g. from a paper form).
2. **Work hours:** after a period has ended, *Charges from work hours* lists the payers who chose sapphs (hours short × the sapphs rate setting) and creates their charges – never twice for the same person and period. They're left out of the Xero file (the period page says how many).
3. **To record in BVLETS:** everything not yet in BVLETS, with the member's account number. In LETS the one owed records the transaction: sapphs owed to Bend the keeper takes from the member's account; sapphs Bend pays (work contracts) the member records and the keeper ticks off. Marking "recorded" asks for the BVLETS reference and adds BVLETS' levy automatically (settings `lets.levy_percent`, `lets.levy_on`).
4. **Other entries:** hay, produce and other charges; **work contracts** paid in sapphs (need the decision, e.g. focus group + CC, and can name the project); BVLETS levy and membership fee; adjustments (need a reason); the opening balance (from the BVLETS statement at the changeover). A wrong entry not yet in BVLETS is withdrawn; once it's in BVLETS it's reversed with an adjustment, so the BMS and the statement keep agreeing.
5. **Quarterly check:** enter the BVLETS statement's closing balance; the BMS compares it with what it has as recorded up to that date. A difference needs an explanation before it can be saved.
6. **Report:** Bend's balance with **"how should we spend it?"** on the Sapphs page, the quarter's opening, movements by kind and closing (May–April quarters), and a CSV for the finance team report.

## Policy settings: no rules in the code

Every rule that can change – policy, rates, ages, periods, even legal limits – is a **policy setting** with the date it starts and the decision it came from (menu "Policy settings"). A change is a new line, not new code; each period is worked out with the values in force at its start, so earlier periods never change. `setting('wh.rate_dollars', $date)` returns the value in force on a date. The made-up history shows the rate going from $20 (2016 policy) to $25 (2022).

Work-hours settings: hours per adult per month (4), hours per vacant lot per month (4), period length (6) and start months (1,7), rate in dollars and sapphs, adult age (18), an optional upper age (empty – e.g. 75 if the NA agrees), days to enter hours after a period ends, who may carry hours over, whether a household can share hours (no), who is billed (the lot owner), **the organisation-lot (CHL) arrangement** – how they're billed (all hours / hours not worked / each resident / not at all), their own rate if different, what's passed on (value of hours worked / everything / nothing) and to whom (BENCH) – because the written CHL agreement can't be found and this may change; whether billing is on, and **who adds tasks and says yes to own ideas (finance team to decide; prototype: the convenor)**.

## Who sees what

The header has a **"Viewing as"** switch (prototype only – it disappears with `prototype => false`, when everyone logs in with their own password):

| Role | Sees and does |
|---|---|
| Neighbour | Their own household, details, hours, bills, sapphs and lot levy; the adopted budget; the job board |
| Group convenor | The register without contact details; their groups' task lists, projects and job checks; their groups' draft budget lines; meter readings |
| Finance team | Everything incl. contact details and final accounts; work-hours periods, electricity quarters (calculate or sign off – never both), budget, actuals, levy roll, audit trail |
| Secretary | The register and moves, people, paper sheets, corrections, convenors |
| Treasurer (admin) | Everything, plus policy settings, modules and log-ins |
| Sapphs keeper | The sapphs list, recording in BVLETS, the statement check |
| Auditor (read only) | Everything the finance team sees; can't change anything |

What a convenor may decide follows the policy setting `wh.task_approver` (the convenor, any two members, or the group at its meeting).

## Log-ins

1. With `prototype => false` everyone logs in with a user name and password. Passwords are stored only as hashes.
2. The treasurer adds log-ins on the *Log-ins* page and makes a **one-time link** (valid 7 days); the person chooses their own password with it. Nobody else ever sees or types it.
3. 5 wrong tries pause a log-in for 15 minutes; shortest password 12 characters. These are technical settings in `config.php`, not policy.
4. Log-ins can be switched off (history stays); nobody can change their own access level.

## Audit trail (for the finance team and the external auditor)

1. **Everything is logged:** all 56 places in the code that change data write an entry (checked 2 Dec 2026), plus log-ins, failed log-ins, password links, downloads and backups. Each entry has who, when (Bend's local time), IP address, what, and before/after where it matters.
2. **Can't be changed:** the database refuses to change or delete entries (triggers in `sql/010_audit.sql`).
3. **Tampering shows:** each entry carries a SHA-256 fingerprint of itself and the entry before. The *Audit trail* page checks the whole chain every time it opens ("Chain intact" or where it breaks); `php tools/verify_audit.php` does the same from the command line (and can run from cron).
4. **Anchor:** note the latest fingerprint in the monthly finance report or minutes. `php tools/verify_audit.php <fingerprint>` later confirms it's still in the chain, so the trail can't have been rebuilt from scratch.
5. **For the auditor:** a read-only *Auditor* log-in sees the audit trail, register, period overviews, electricity quarters and policy settings; the BMS refuses any change from it. The audit trail filters by dates, module, person and words, and downloads as CSV with the fingerprints and the chain check at the top.
6. **Backups** keep copies of the trail off the server (see Backups).

## Backups

`php tools/backup.php` (cPanel cron, e.g. nightly) saves the whole database gzipped, plus the meter photos, in `storage/backups/` (not reachable from the web) and removes backups older than `backup_keep_days` (30). Copy that folder off the server regularly – a backup on the same server doesn't help if the server is lost.

## Xero import files

After a quarter is signed off (electricity) or on the period page (work hours): *File for Xero import* asks for the first invoice number (read once from Xero), the invoice date and due date, and downloads a CSV in the layout of Xero's sales-invoice import. Account codes, tax type, item codes and the prefix are policy settings (`xero.*`) – **the seeded values are examples**; replace them with Bend's codes and check the column layout against the template from Bend's own Xero before the first import. Invoices with a total below zero come last, marked "CREDIT NOTE", to be entered as credit notes.

## How it's built

```
config.sample.php         settings (copy to config.php; never upload config.php to a shared place)
public/index.php          the only web entry point: ?m=<module>&a=<action>
public/assets/style.css   Bend palette: burnt orange, teal and yellow on off-white, with depth
core/db.php               database connection, q(), audit trail with fingerprint chain
core/app.php              roles and permissions, settings, CSRF, page layout
core/pages.php            audit trail, modules, policy settings, public holidays
core/auth.php             log-in, one-time password links, log-ins page
core/xero.php             Xero sales-invoice import layout
modules/register/         who lives where
modules/budget/           budget & levies (model.php holds the rules)
modules/workhours/        work hours, job board (board.php), paper sheets
modules/electricity/      readings, quarter, bills (calc.php = the port of bend_elec.py)
modules/sapphs/           sapphs
modules/capitalworks/     capital works plan (model.php: contributions, hand-over to the budget)
modules/reporting/        GM pack, fund statements, interest share-out
modules/debtors/          money owed, debtors policy steps, payment plans
modules/tax/              interest received, term deposits, PAYG, the return
sql/001…017_*.sql         tables, in order (a fresh install gives 54 tables)
tools/seed_*.php          made-up data
tools/test_*.php          checks; backup.php and verify_audit.php for cron
```

A new module is a folder under `modules/` with its own `controller.php` (and `model.php`), a row in the `modules` table and its own `sql/0xx_*.sql`. Shared tables (people, users, groups, policy settings, audit trail) sit in core.

Choices worth a look:

1. **Facts only.** The register records who lives where and since when. Each rule (levies, electricity, work hours) applies its own definition of "resident".
2. **History is kept.** Occupancy, ownership, payment choices and settings have dates; nothing is deleted – wrong entries are withdrawn with a reason.
3. **No rules in the code.** Everything that can change is a dated policy setting with its decision reference.
4. **Safety basics.** Prepared statements, escaped output, CSRF tokens on every form, hashed passwords, an audit trail that can't be changed.
5. **No framework.** Plain PHP keeps it easy to host and to hand over.

## Checks

`php tools/test_workhours.php` runs 34 checks of the rules against made-up cases (it changes the made-up data, so run `php tools/seed_fake_data.php` afterwards): periods; someone moving between lots mid-period (owed hours and done hours split, never counted twice); a vacant lot and a lot empty for part of a period (owner owes that share); house-sitters (owe nothing at the host lot, still owe for their own vacant lot); organisation lots under each CHL setting (all hours, hours not worked, each resident, not billed; own rate; pass-on of hours worked or everything); turning 18 mid-period; children; exemptions; a rate change (applies only from the period after it starts); an upper age once agreed; the roles setting; sharing within a household.

Also checked by hand (2 Dec 2026): every page for every role without errors; neighbours can't open other people's pages, the overview, policy settings, task lists, final accounts or downloads; convenors don't see contact details; a visitor or house-sitter moving out doesn't create a final account; policy settings refuse unknown roles, months outside 1–12, unknown choices, non-numbers and a missing decision reference; a missing setting stops with a clear message instead of guessing a number; time can't be recorded for the future, a closed period, 0 or more than 16 hours, or a task that isn't on a list.

`php tools/test_budget.php` runs 41 checks of the budget and capital works rules (carry-forward, income, adjustments, pro-rata, Land fund, levy roll adding up, vacant and dual-occupancy lots, extra bins, household basis, adopted budgets frozen, next year carried over, who may edit, timetable).

`php tools/test_rules.php` runs 48 checks of the rules added on 2 Dec 2026: carry-over (who may, under each setting; moved hours count in the chosen period only); job board (waiting until checked, then counted; not in the record form); double entries (exact, different hours, recorded by someone else, over 16 h a day; withdrawn entries stop counting and leave the review list); who says yes to own ideas (convenor only for their own group, never on one's own idea, "two members" needs members, finance log-ins without a group role can't); the shared-credit setting and its warning; the AER first/final block; battery readings; the pay-by date over Christmas and New Year.

Also checked by hand (2 Dec 2026, live mode with `prototype => false`): not logged in → log-in page; the one-time link sets a password once and then expires; a short password is refused; wrong tries are counted and pause the log-in after 5; the right password is refused during the pause; `?as=` is ignored; the backup script makes a full dump.

By design: a setting change takes effect for periods starting on or after its date (no change in the middle of a period).

## Before it holds real data (not done in the prototype)

1. **`prototype => false`** and https on the hosting (log-ins are built; the cookie is https-only when the site runs on https). Fill in `base_url` so the password links point to the site.
2. Bring the register over from the **live** data, not the review copy.
3. Set up the backup cron job and a regular copy off the server.
4. Run `sql/010_audit.sql` (needs the right to create triggers – on cPanel the database user usually has it; Carsten to check). Replace the example Xero codes; check the public holidays; check the EWON number.
5. Decide who may record moves (today: Secretary and treasurer).

## Not built yet

1. **Receipts / expense claims** (photo of the receipt, which group and project, offset against any debt first – Level 2).
2. **Treasury calendar and decision log** (dates from tax, budget timetable, term deposits, readings in one place).
3. **Document repository**, so Bend isn't reliant on Google (the BMS is modular so it can be added).
4. **Direct connections:** Xero (API), SolarEdge, the Solax upload, reading the Origin PDF – each waiting on keys, a sample file or a library (see the notes).
