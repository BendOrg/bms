# No more dates of birth (#95)

Where this stands (16 December 2026): Built. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

Short design, approved 13 December 2026.

## What we want and why

BMS stops keeping anyone's date of birth. The birth date has exactly one job today: the work-hours age rule, which counts nobody as owing hours before `wh.adult_age` and stops counting them from `wh.exempt_from_age`. Keeping it for that one rule means data removal (#76) has to wipe it at confirmation, and wiping it changes a removed child's past obligations. Without birth dates the problem goes away, and BMS holds one less piece of personal data.

For work hours, each resident either does work hours or is exempt. A work-hours admin marks children and elderly residents as exempt by hand.

## Goals

- No `birth_date` anywhere: column, forms, pages, factories, seeders, removal, audit slots.
- Age plays no part in the obligation any more. A resident in a role that owes hours owes them, unless an exemption covers the day.
- `wh.adult_age` and `wh.exempt_from_age` leave the Work Contributions Policy.

## Non-goals

- No new "exempt" flag on the contact. An undated flag would change past periods every time it is switched, which is the very problem this ticket removes.
- No reminder that a child turns 18: BMS no longer knows.
- #73 (who signs agreements) is not decided here; it can no longer use an age rule, and a note on #73 says so.

## Approaches

1. **Dated exemptions for age (chosen).** The existing `wh_exemptions` (from, optional end, share, decision reference) already does what is needed, and the calculator already counts it. A child gets an exemption with share 1 and a reason such as "Child"; its end date is set to the 18th birthday or left open and ended by hand.
2. **An exempt flag on the contact.** Simpler to tick, but undated, so it rewrites history; rejected.
3. **A "child" occupancy role that owes nothing.** It would hide children from `wh.roles_owing` without exemptions, but mixes a work-hours rule into the register's roles and still needs someone to change the role at 18; rejected.

## What was decided

- Drop `contacts.birth_date` in a migration. Production holds no data yet, and staging is reset afterwards, so no dates are moved and no past period is preserved.
- Remove the age window from `ObligationCalculator` and `PeriodFactsReader`, and `adultAge`/`exemptFromAge` from `WorkHoursRules` and the "settings in force" report. The note "birthdate missing – counted as an adult" goes too.
- Remove the two setting definitions and their seed values. Values already stored in existing policy versions stay (nothing is deleted) and are ignored, because only defined settings are read and shown.
- Seeders give the made-up children an exemption (share 1, reason "Child") instead of a birth date.
- Data removal no longer wipes a birth date, and the audit trail no longer has a birth-date slot.
- Exemptions need no change: their decision reference already carries the reason.

## Left to the builder

- Wording on the exemption form that suggests "Child" or "Over 75" as reasons, if it helps.
- How tests that set birth dates are rewritten: an exemption where the age mattered, nothing where it did not.
