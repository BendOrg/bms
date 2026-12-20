# Pooled hours for an organisation's lots: implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An organisation with a dated deal pays, under `wh.org_billing = shortfall`, for all its lots' hours owed less all their hours done, spread back over its lots, and officers record the deal on the organisation's contact page.

**Architecture:** A new audited Work hours record, `wh_org_deals` (a dated yes/no choice per organisation, latest wins, like `currency_choices`). `PeriodFactsReader` carries the organisations that pool on the period's first day into `PeriodFacts`; `ObligationCalculator::overview()` combines their lots after every lot line is made. Register's contact page offers a page slot that Work hours fills with the deal section.

**Tech Stack:** Laravel 13, PHP 8.3, Pest, Blade with htmx, MariaDB 11.4.

**Spec:** `docs/superpowers/specs/2026-12-20-org-pooled-hours-design.md` (approved 20 December 2026). Background: `docs/superpowers/specs/2026-12-04-work-hours-design.md`, "The overview goes lot by lot".

## Global Constraints

- Only under `wh.org_billing = shortfall`. `all_hours`, `residents` and `none` are unchanged, as are lots not owned by an organisation and every person's own figures ("My hours", "My household hours").
- A choice applies to a period when it is the organisation's current row with the latest `from_date` on or before the period's first day (ties: the higher id).
- Pooled shortfall = max(0, Σ owed − Σ done) over the non-former-owner people of the organisation's lots in the period, each person's done less what they spent on a vacant lot of their own.
- Spread in proportion to each lot's `short` before pooling, rounded to the hundredth; the leftover hundredth goes to the short lot with the lowest lot id. A lot that was not short gets 0.
- A pooled lot's `short`, its shortfall line's hours, its amount (share × `wh.org_rate`), and therefore the stored bill line, all say the pooled share. People's own lines keep their unpooled figures.
- Pass-on under `worked`: (lot owed − lot share) × rate. Under `received`: the lot's amount.
- A new row, or the withdrawal of a row, whose `from_date` is on or before the last day of the latest current billed period is refused with `BilledPeriods::refuse()`. Only a contact with an organisation name may have a row.
- New ability `manage-wh-org-deals` (requires `view-wh-periods`), given in the starter list to the same groups as `bill-wh-periods`. Seeing the section takes `view-wh-periods`. Code names no access group.
- Names: table `wh_org_deals`, model `OrgDeal`, routes `wh.org-deals.store` and `wh.org-deals.withdraw` under `/work-hours/org-deals`, page slot `register.contact`.
- `RecordsAudit` on the model; never edited, withdrawn with a reason. The migration is made with `sail artisan make:migration` and its line appended to `tests/Support/released-migrations.sha256`; its folder is already in `phpstan.neon`.
- Repeated or adding forms sit behind a button in `<x-dialog ... button>`, send `dialog`, and Withdraw is last in a row of buttons.
- Before every commit: `sail pest`, `sail npm run typecheck`, `sail bin pint --dirty`, `sail bin phpstan analyse`. Every commit names its sub-issue.

## Review Focus

1. Two pooling organisations in the same period, each with several lots: their pools must stay apart (pool by payer contact id, never by kind).
2. A lot bought by the organisation mid-period: it pools only if `payer()` names the organisation for that period, as today.
3. A pooled lot whose share is 0 must produce no shortfall line, as an unpooled lot with a 0 amount does today.
4. `wh.billing_on` off: no amounts and no shortfall lines, pooled or not.
5. A person who lives on two of the organisation's lots in the period (a mover): their split owed and done still add up once in the pool.

Each of these gets a test in Task 3.

---

### Task 1: The deal record and its rules

**Files:**
- Create: `modules/WorkHours/database/migrations/<timestamp>_create_wh_org_deals_table.php` (via `sail artisan make:migration create_wh_org_deals_table --path=modules/WorkHours/database/migrations`)
- Create: `modules/WorkHours/Models/OrgDeal.php`, `modules/WorkHours/database/factories/OrgDealFactory.php`
- Create: `modules/WorkHours/Obligations/OrgDeals.php`
- Modify: `tests/Support/released-migrations.sha256` (append the new line)
- Test: `modules/WorkHours/tests/Feature/OrgDealsTest.php`

**Interfaces:**
- Produces: `OrgDeal` (table `wh_org_deals`: `id`, `contact_id` fk `contacts`, `from_date` date, `pools` boolean, `decision_ref` string 80, `notes` string 500 nullable, `created_by` unsignedBigInteger, `timestamps`, `withdrawn_at` datetime nullable, `withdrawn_by` unsignedBigInteger nullable, `withdrawal_reason` string 255 nullable; index `[contact_id, from_date]`), with `scopeCurrent()` (not withdrawn) and the `RecordsAudit` setup of `CurrencyChoice` (`$auditModule`, `$auditPersonal = ['notes', 'withdrawal_reason']`, `$auditSafe = ['decision_ref']`).
- Produces: `OrgDeals::poolingOn(CarbonImmutable $day, array $contactIds): array<int, CarbonImmutable>` (the given contacts whose choice in force on `$day` is yes, each with the `from_date` of that row), `OrgDeals::add(Contact $by, Contact $organisation, CarbonImmutable $from, bool $pools, string $decisionRef, ?string $notes): OrgDeal`, `OrgDeals::withdraw(Contact $by, OrgDeal $deal, string $reason): void`. Both writers refuse with a `ValidationException`.

- [ ] **Step 1: Write the failing tests** in `OrgDealsTest.php`:
  - `poolingOn`: none → not pooling; a yes from 2027-01-01 → pooling on 2027-01-01 and later, not on 2026-12-31; a no from 2027-07-01 after it → not pooling on 2027-07-01; a withdrawn yes is ignored; two rows on one date → the higher id wins.
  - `add` refuses a person (no organisation name) under `contact_id` with "Only an organisation can have a work hours deal."; refuses an empty decision under `decision_ref`; refuses a `from_date` on or before the end of a current billed period with `BilledPeriods::refuse()`'s message under `from_date`; accepts one after it.
  - `withdraw` refuses a row whose `from_date` is on or before the end of a current billed period; otherwise sets `withdrawn_at`, `withdrawn_by` and the reason, and an empty reason is refused under `reason`.
  - Each save writes one audit entry.
- [ ] **Step 2: Run** `sail pest modules/WorkHours/tests/Feature/OrgDealsTest.php`. Expected: FAIL (class not found).
- [ ] **Step 3: Make the migration, model, factory and `OrgDeals`.** The migration writes its columns out (rule 16). `add` and `withdraw` lock nothing beyond the row they save and run in one short `DB::transaction` (rule 14). Use `BilledPeriods::billedWithin($from, null)` for the guard.
- [ ] **Step 4: Run the test file.** Expected: PASS. Run `sail pest tests/Unit/Architecture modules/Core/tests/Feature/Architecture tests/Feature/Architecture` (migration list, persistent names, audit columns). Expected: PASS after appending the migration's line.
- [ ] **Step 5: Commit** `Work hours: a dated deal record lets an organisation pool its lots' hours (#409)`.

### Task 2: The deal in the period facts

**Files:**
- Modify: `modules/WorkHours/Obligations/PeriodFacts.php`, `modules/WorkHours/Obligations/PeriodFactsReader.php`, `modules/WorkHours/tests/Unit/FactsBuilder.php`
- Test: `modules/WorkHours/tests/Feature/PeriodFactsReaderTest.php`

**Interfaces:**
- Consumes: `OrgDeals::poolingOn()` from Task 1.
- Produces: `PeriodFacts::$pooling` (`array<int, CarbonImmutable>`, the organisation contacts that pool in the period, each with the date its deal took effect), a new last constructor parameter defaulting to `[]`. `FactsBuilder::pools(int $contactId, string $from): self`.

- [ ] **Step 1: Write the failing test** in `PeriodFactsReaderTest.php`: an organisation owning a lot with a yes from the period's first day → `$facts->pooling` has `$orgId` with that date; with a yes from the day after → `[]`; a person's row is never read (a person cannot have one, so build it with the factory directly).
- [ ] **Step 2: Run it.** Expected: FAIL (unknown property).
- [ ] **Step 3: Add the field and fill it** in `read()`: ask `OrgDeals::poolingOn($p->start, ...)` for the organisation owners among `$ownerships`. Add `pools()` to `FactsBuilder`.
- [ ] **Step 4: Run** the reader test and `sail pest modules/WorkHours/tests/Unit`. Expected: PASS, unchanged elsewhere.
- [ ] **Step 5: Commit** `Work hours: the period facts say which organisations pool their lots (#410)`.

### Task 3: Pooling in the calculator, the bill and the words

**Files:**
- Modify: `modules/WorkHours/Obligations/ObligationCalculator.php` (`overview()`, `shortfall()`, a new private `pool()`), `LotLine.php`, `Note.php`, `NoteKind.php`, `ShortfallKind.php`, `ObligationWords.php`
- Test: `modules/WorkHours/tests/Unit/PooledLotsTest.php`, and `modules/WorkHours/tests/Feature/PeriodBillTest.php` for the stored bill

**Interfaces:**
- Consumes: `PeriodFacts::$pooling`, `FactsBuilder::pools()` from Task 2.
- Produces: `NoteKind::OrganisationPooled = 'organisation_pooled'` and `Note::organisationPooled(CarbonImmutable $since, list<string> $lotNos, Hours $owed, Hours $done, Hours $short, Hours $carried): Note`; `ShortfallKind::PooledShort = 'pooled_short'`; `LotLine::$pooled` (bool, default false, last constructor parameter).

- [ ] **Step 1: Write the failing tests** in `PooledLotsTest.php`, with `FactsBuilder::rules(['wh.org_billing' => 'shortfall', 'wh.household_offset' => 'yes'])`, an organisation owning lots 3, 4 and 6, one resident each owing the period's 48 h:
  - Done 58, 38, 44 without the deal: shorts 0, 10, 4. With `pools()`: owed 144, done 140, short 4 in all; lot 4 carries 2.86 and lot 6 1.14 (4 × 10/14, 4 × 4/14, leftover hundredth on lot 4); lot 3 carries 0. Each line's `short` and `amount` (at `wh.org_rate`) say so and `pooled` is true.
  - Done 58, 38, 52: the pool is not short; every share and amount is 0 and `shortfall()` returns no line for these lots.
  - The design's example (50, 38, 44): 12 h in all, 8.57 and 3.43.
  - No change under `all_hours`, `residents` and `none`, nor without `pools()`, nor in `myHours()` for any resident.
  - Two organisations, each pooling two lots: each pool stays apart (Review Focus 1).
  - A lot the organisation bought mid-period pools only when `payer()` names the organisation (Review Focus 2).
  - A resident who also owns a vacant personal lot: the hours their vacant lot took are not counted again in the pool.
  - An owner who sold during the period keeps their own vacant-day line, outside the pool.
  - A mover between two of the organisation's lots: Σ owed and Σ done of the pool count them once (Review Focus 5).
  - `wh.billing_on = no`: amounts 0 and no shortfall lines (Review Focus 4).
  - Pass-on `worked`: lot 3 passes on the value of 48 h, lot 4 of 45.14 h (48 − 2.86) and lot 6 of 46.86 h (48 − 1.14), the three together the value of 140 h; `received`: each lot's amount.
  - `shortfall()` for a pooled lot: hours = the lot's share, `ShortfallKind::PooledShort`, and `ObligationWords::shortfall()` writes "work hours short, <period>, pooled with lots 3, 4 and 6 under the organisation's deal".
  - The note (deal from 2027-01-01): `Note::organisationPooled` words "Pooled under the organisation's deal (from 1 January 2027): lots 3, 4 and 6 owed 144 h and did 140 h, 4 h short in all; this lot carries 2.86 h."
- [ ] **Step 2: Run** `sail pest modules/WorkHours/tests/Unit/PooledLotsTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.** In `overview()`, after the lot lines, call `pool($f, $lines, $spare)` when the rules say `shortfall` and `$f->pooling` is not empty: group lines whose `kind` is `Organisation` and whose payer contact (`payerContactId`, or `payer()` when that is null for the organisation) is pooling; work out the pool from the lines' people (non-former owners; each person's done less what `$spare` shows they spent on their own vacant lot); spread; rebuild each pooled `LotLine` with the new `short`, `amount`, `passOn`, the extra note and `pooled: true` (`LotLine` is readonly, so make a new one). In `shortfall()`, a pooled Payer line takes `hours = $line->short` and a `PooledShort` reason carrying the pooled lot numbers.
- [ ] **Step 4: Run** the new tests, then `sail pest modules/WorkHours`. Expected: PASS, every existing test unchanged.
- [ ] **Step 5: Add to `PeriodBillTest.php`** a test that marking a period billed with a pooled organisation stores bill lines whose hours and amounts are the shares, and `PeriodBill.hours` their sum. Run it. Expected: PASS.
- [ ] **Step 6: Commit** `Work hours: an organisation that pools pays for its lots' shortfall together, spread over its lots (#411)`.

### Task 4: Access, the contact page section and the forms

**Files:**
- Modify: `modules/WorkHours/Access/WorkHoursAbilities.php`, `modules/WorkHours/WorkHoursServiceProvider.php` (starter list), `modules/Register/resources/views/contacts/show.blade.php` (one `@pageSlot('register.contact', ['contact' => $contact])` after the Details section), `modules/WorkHours/Register/RegisterPages.php`, `modules/WorkHours/routes/web.php`
- Create: `modules/WorkHours/Http/Controllers/OrgDealController.php`, `modules/WorkHours/Http/Requests/StoreOrgDealRequest.php`, `modules/WorkHours/resources/views/register/org-deal.blade.php`
- Modify: `resources/views/styleguide` only if a new shared component is needed (none is expected)
- Test: `modules/WorkHours/tests/Feature/OrgDealPageTest.php`

**Interfaces:**
- Consumes: `OrgDeals::add()`, `OrgDeals::withdraw()` from Task 1.
- Produces: ability `manage-wh-org-deals` (`requires: ['view-wh-periods']`); routes `POST /work-hours/org-deals` (`wh.org-deals.store`, fields `contact_id`, `from_date`, `pools`, `decision_ref`, `notes`, `dialog`) and `POST /work-hours/org-deals/{deal}/withdraw` (`wh.org-deals.withdraw`, fields `reason`, `dialog`).

- [ ] **Step 1: Write the failing tests** in `OrgDealPageTest.php`:
  - An organisation's contact page shows "Work hours deal" to a holder of `view-wh-periods`, with "Not pooling" or "Pools its lots' hours since <date>", and its rows newest first; a person's page never shows it; a viewer without `view-wh-periods` does not see it.
  - The "Add a change" and "Withdraw" buttons show only with `manage-wh-org-deals`; Withdraw is the last button in its row.
  - Posting the store route without the ability is 403; with it, a row is made and the redirect returns to the contact page with a status message.
  - A refused save (a billed period, an empty decision) returns with errors and the `dialog` value, so the pop-up opens again.
  - Withdraw works and is refused as Task 1 says.
  - The starter groups that hold `bill-wh-periods` hold `manage-wh-org-deals`; the Auditors do not.
- [ ] **Step 2: Run it.** Expected: FAIL.
- [ ] **Step 3: Implement.** The slot's data closure returns null unless the contact is an organisation and the viewer may `view-wh-periods`. The view follows `workhours::register.currency-choice` for layout and the exemption forms for the pop-ups.
- [ ] **Step 4: Run** the page test, `sail pest modules/WorkHours modules/Register tests/Feature/Architecture`, and `sail npm run build` first if the pages render `@vite`. Expected: PASS.
- [ ] **Step 5: Commit** `Work hours: record an organisation's deal on its contact page (#412)`.

### Task 5: Demo data and documentation

**Files:**
- Modify: the Work hours demo seeder that makes the organisation lot (find it with `grep -rn "organisation" modules/WorkHours/Seeders modules/Register/Seeders`), so one demo organisation pools from the policy's first day and the demo shows a pooled note.
- Modify: `docs/superpowers/specs/2026-12-04-work-hours-design.md` (rule 4 of "The overview goes lot by lot" gains a sentence and a pointer to the pooled-hours design), `docs/decisions.md` (the rulings: shortfall only, a deal record, the spread and its rounding), `docs/superpowers/specs/2026-12-20-org-pooled-hours-design.md` (status line: built).
- Test: the existing seeder tests.

- [ ] **Step 1: Change the seeder** and run `sail artisan migrate:fresh --seed && sail artisan db:seed --class=DemoSeeder`. Expected: no error; the period overview shows the pooled note on the demo organisation's lots.
- [ ] **Step 2: Update the documents** with the carsten-voice habits.
- [ ] **Step 3: Run** `sail pest`, `sail npm run typecheck`, `sail bin pint --dirty`, `sail bin phpstan analyse`. Expected: all pass, the baseline unchanged.
- [ ] **Step 4: Commit** `Work hours: demo organisation pools its lots, and the work hours design says how (#413)`.
