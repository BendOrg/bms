# Pooled hours for an organisation's lots

Status: built (approved approach A, a deal record per organisation), 20 December 2026.

Bend has a special deal with some organisations that own lots: the hours their residents work in one household may make up a shortfall in any other household the organisation owns, on any of its lots. Today BMS cannot show this. An organisation lot billed for its shortfall is worked out on its own (`ObligationCalculator::lotLine`), so if the organisation's residents on lot 3 work 10 hours more than they owe and those on lot 4 work 10 hours less, the organisation pays for 10 hours, although under the deal it owes nothing. The Treasurer then has to correct the bill by hand, every period.

This design adds the deal to BMS as a record on the organisation, so the overview, the shortfall list and the bill already show what the organisation owes under it.

## What it covers

Goals:

- An organisation can have the deal from a date, and stop having it from a later date. BMS keeps both, so a period is always worked out with the deal as it stood then.
- Under the deal, an organisation billed for its shortfall pays for all its lots' hours owed, less all their hours done, never below zero.
- The overview, the shortfall list, the bill lines and the pass-on agree with that figure to the cent.

Non-goals:

- The deal changes nothing under the other three values of `wh.org_billing`. Under `all_hours` the organisation pays for every hour owed whatever was worked (since 1 January 2027 the deal does change what is passed on then, see "When the organisation pays for all hours", #448); under `none` nothing is billed; under `residents` each resident pays for their own hours, and pooling there would let a stranger's spare hours in another house cover a resident's own bill. We ruled that out (owner's ruling, 20 December 2026: shortfall only).
- A person's own figures ("My hours", "My household hours") do not change. The deal is between Bend and the organisation, about what the organisation pays.
- Lots that are not owned by an organisation are not touched.

Anti-goals: a deal must never change a bill already made. Once a period is marked billed, its bill lines stay as they were stamped, and nothing in this design may make the live figures of a billed period differ from its bill.

## How we chose to keep the deal

We considered three places for it.

A. A dated deal record per organisation, kept by Work hours (chosen). Each record says, from a date, whether the organisation pools its hours, with the decision behind it. It belongs to the organisation's contact, so renaming the organisation changes nothing, and changing one organisation's deal needs no new policy version.

B. One policy setting naming the organisations with the deal. It would be dated and reviewed like every setting, with no new table or form. But a setting holds text, so it would name organisations by name, and a rename would end a deal without anyone noticing; and changing one organisation's deal would mean a new version of the whole Work Contributions Policy.

C. A yes/no column on the contact. Rejected: it has no date, so turning it on would rewrite every earlier period, and the contacts table belongs to Core, which may not hold a Work hours rule (rule 17 in `CLAUDE.md`).

## The deal record

A new table, `wh_org_deals`, holds one row per change to an organisation's deal. It follows the pattern of the currency choice (`currency_choices`): a choice that takes effect from a date, where the latest one wins.

| Column | Meaning |
|---|---|
| `contact_id` | The organisation (a contact with an organisation name). |
| `from_date` | The first day the choice applies. |
| `pools` | Yes: the organisation's lots pool their hours from this date. No: they stop pooling from this date. |
| `decision_ref` | The decision behind it, for example a Coordination Committee minute. Required. |
| `notes` | Optional text. |
| `created_by` | Who entered it. |
| `withdrawn_at`, `withdrawn_by`, `withdrawal_reason` | A mistaken row is withdrawn with a reason (rules 3 and 10), never edited or deleted. |

The model uses `RecordsAudit`, as every record does. The choice in force for a period is the current (not withdrawn) row of the organisation with the latest `from_date` on or before the period's first day; with none, the organisation does not pool. So a deal that starts on 1 March applies from the next period, as an owner's currency choice does.

Two rules keep the bills safe. A new row whose `from_date` falls on or before the last day of the latest billed period is refused, and so is withdrawing such a row, with a message naming that period. Either would change the live figures of a period whose bill is already made. The latest billed period is the latest current mark (`BilledPeriods`, a withdrawn mark does not count); a row entered while a later mark stood stays valid if that mark is withdrawn, since the period is then open again and its figures may change anyway. The periods the old-BMS import marks billed carry no deal, so a deal can only start after them (builder's call).

Only a contact with an organisation name can have a deal; the form refuses anyone else.

## How the figures change

The calculator stays pure: it reads only `PeriodFacts` and `WorkHoursRules`. So `PeriodFactsReader` reads each organisation's choice in force on the period's first day and carries it in the facts, as a new field with a default of none, so the many tests that build facts by hand need no change (builder's call).

The calculator works out each lot as today. Then, for every organisation that pools in the period and whose lots are billed `shortfall`, it combines the lines of all the lots it pays for in that period (every lot whose payer, as `payer()` finds it, is that organisation).

The pooled shortfall is the lots' hours owed, less their hours done, never below zero, counted over the people on those lots. It nets every person against every other, across households and lots, whether `wh.household_offset` is on or off: the deal is the organisation's, and it pays for what its residents together did not work (builder's call; Bend has the offset on, so in practice the two agree). An owner who sold during the period keeps their own bill for their vacant days, as today; those lines are left out of the pool. Vacant days on an organisation's lot fall on nobody, as today, so they add nothing. A person's done hours count once (#197): hours they already spent on a vacant lot of their own (`vacantOwnerLine`) are taken out of what they bring to the pool (builder's call).

The pooled shortfall is then spread back over the lots in proportion to each lot's own shortfall before pooling, that is its `short` as today (the sum of its people's billed hours), rounded to the hundredth, with the leftover hundredth on the short lot with the lowest lot id, so the lots add up to the pooled figure exactly. A lot that was not short gets nothing. For example, with lots 3 and 4 each owing 48 hours, lot 3 doing 58 and lot 4 doing 38, lot 4 alone is 10 hours short, the pool is 0 hours short, and neither lot is billed. With a third lot, 6, also owing 48 hours, and lot 3 doing 50, lot 4 doing 38 and lot 6 doing 44, the lots on their own would be short 0, 10 and 4 hours, 14 in all. Pooled, they owe 144 and did 132, so the organisation is 12 hours short: lot 3's 2 spare hours cover part of the rest. Lot 4 carries 12 × 10/14 = 8.57 hours and lot 6 carries 12 × 4/14 = 3.43 hours.

Each lot's share replaces its `short` and is what its bill says, in hours and in dollars: the lot line's short hours, the shortfall line's hours and reason, the stored bill line's hours and the period bill's total hours are all the pooled share, and the amount is that share at `wh.org_rate`, priced per lot as today, so "To invoice" on the overview still matches the shortfall list to the cent. The people's own lines on the overview keep their unpooled figures, as on "My hours"; the note says why the lot's short is less than theirs added up (builder's call). The pass-on under `wh.org_passon = worked` becomes the value of the hours that counted on the lot, that is its hours owed less its share of the pooled shortfall, so the pass-on of all the lots adds up to the value of the hours the pool used; a lot whose spare hours covered another passes on its full hours owed, and the lot they covered less than it did, the two together exactly what was worked. Under `received` the pass-on is the lot's amount, as today, so it follows the pooled amount (builder's call).

Each pooled lot gets a note, written by `ObligationWords` like the others, saying what was pooled, for example: "Pooled under the organisation's deal (from 1 January 2028): lots 3, 4, 6 and 15 owed 192 h and did 178 h, 14 h short in all; this lot carries 10 h." The bill line's description takes the note as today.

Nothing else in the bill changes: one line per lot, the payer stamped as today. Bill lines keep the lot number in a 20-character column (`wh_period_bill_lines.lot_no`), which a list of pooled lots would soon outgrow, and the MYOB export goes lot by lot.

### When the organisation pays for all hours

Ruled by the owner on 1 January 2027 (#448). Under `wh.org_billing = all_hours` the organisation pays `wh.hours_per_period` for every household, worked or not, and Bend passes on the value of the hours worked. With the deal, the hours a household did over its own count for the organisation's other households that fell short. We fill them up in the order of the lot numbers, and within a lot by household, until the spare hours are used up. So the pass-on of all the lots is the value of the hours worked, up to what the organisation pays for.

For example, with 24 hours a household at $25, lot 3's households did 1 and 24 hours and lot 4's did 99 and 1. The organisation pays $1,200 for each lot. The 75 hours over fill up lot 3 (23 hours), then lot 4's other household (23 hours), so $1,200 is passed on for each lot.

What the organisation pays does not change, and nobody on its lots is short. Under another value of `wh.org_passon` nothing changes. Each lot's note says how many hours are its households' own and how many came from other households.

### The three arrangements

Ruled by the owner on 1 January 2027 (#451). Not every organisation has the deal: BENCH owns one lot, and is billed like any landlord. So a row on the contact page now records one of three arrangements, from its date on:

1. Missing hours only, which is also what holds when nothing is recorded. The organisation pays for the hours its residents did not work, and nothing is passed on. Days on which nobody lives on its lot still fall on nobody, as for every organisation.
2. The deal. The organisation pays as `wh.org_billing` says, and its households' spare hours help each other, as described above.
3. Exempt. The organisation gets no bill for work hours, and nothing is passed on.

Under `all_hours` an organisation without the deal is therefore billed for missing hours. Under `shortfall`, `residents` and `none` it is billed as the policy says, as before. An exemption holds under every value. The row keeps `pools` for the deal and has `exempt` beside it; `OrgArrangement` gives the one meaning of the two.

## Where you set it

The register's contact page offers a new page slot, `register.contact`, after its Details section, handing over the `Contact` (a Core model, which every module may use); Work hours fills it for an organisation. Adding the `@pageSlot` line is the only change in Register; Work hours owns everything in it (rule 17) (builder's call).

The section, "Work hours deal", shows the organisation's rows, newest first, and says in one line what it pays today. "Add a change" is a button at the top of the section that opens a pop-up with the date, what the organisation pays from then (#451), the decision and a note (`<x-dialog ... button>`, as `CLAUDE.md` requires for a form that adds to a section). Each row has a Withdraw button, last in its row, opening its own pop-up for the reason.

A new ability, `manage-wh-org-deals`, adds and withdraws rows; nobody else sees the buttons. Seeing the section takes `view-wh-periods`, the ability that already shows the overview where the deal's effect appears. Both live in `WorkHoursAbilities`; the code names no access group (rule 8). The starter groups that may mark periods billed (`bill-wh-periods`: Finance Team and Bookkeepers) get `manage-wh-org-deals` too, in `WorkHoursServiceProvider`'s starter list, since the deal decides what is billed; it requires `view-wh-periods`. The Auditors read and never change, so they get `view-wh-periods` only. Production is not set up yet, so the starter list is enough and no data migration grants it (builder's call).

## What the builder decides

- The audit summaries, the factory and the seeder's made-up rows (the demo organisation lot may pool, so the demo shows a pooled note).
- Whether `notes` and `withdrawal_reason` are personal text (`auditPersonal`); an organisation is not a person, but other models treat typed notes as personal.
- The exact wording of the note and the messages, following the existing ones in `ObligationWords`.
- Where the combining step sits in `ObligationCalculator`, as long as it runs after every lot's line is made and before the overview's totals.

## How we check it

Tests come first for the rules and the calculation (`CLAUDE.md`, working style):

1. The choice in force: none, yes from a date, no from a later date, a withdrawn row ignored, a row from the middle of a period applying from the next.
2. The examples above: no bill when one lot's spare covers another's shortfall; a pooled shortfall spread in proportion; rounding with the leftover hundredth.
3. No change under `all_hours`, `residents` and `none`, nor for an organisation without the deal, nor for a person's own figures.
4. An owner who sold during the period keeps their own vacant-day bill.
5. The overview's "To invoice" equals the shortfall list, and the pass-on adds up.
6. A row on or before the latest billed period refused, and its withdrawal refused; a non-organisation contact refused.
7. The page: the section shows for an organisation only, the buttons only with `manage-wh-org-deals`, the pop-ups reopen on a refused save.

The migration is new, so its line is appended to `tests/Support/released-migrations.sha256` in the pull request that adds it (rule 15).

## How it ships

A GitHub issue of its own (`module:workhours`, `type:feature`), a branch `feature/<issue>-org-pooled-hours` from `develop`, and a pull request of its own, apart from the old-BMS import. The first bill it affects is the one for January to June 2027, made in July 2027, so it is not needed for go-live; it goes in milestone M2.
