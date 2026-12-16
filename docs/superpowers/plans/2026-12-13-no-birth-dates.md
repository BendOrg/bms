# No More Dates of Birth Implementation Plan

Where this stands (16 December 2026): Built. A plan records how the work was done; for what holds now, read the design it implements. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** BMS keeps no date of birth; a resident owes work hours unless a dated exemption covers the day.

**Architecture:** Task 1 takes age out of work hours (facts, calculator, rules, settings, seeders, tests) while the column still exists. Task 2 then removes the birth date from Core and Register (column, model, forms, pages, ability, removal, factories) and drops the column.

**Tech Stack:** Laravel 13, PHP 8.3, Pest, Blade, MariaDB 11.4 through Sail.

**Spec:** `docs/superpowers/specs/2026-12-13-no-birth-dates-design.md`

## Global Constraints

- Branch `feature/95-no-birth-dates`; every commit message names `#95`.
- Run `./vendor/bin/sail pest --parallel`, `./vendor/bin/sail npm run typecheck` and `./vendor/bin/sail bin pint` before each commit; commit only on green.
- No DDL in tests (CLAUDE.md rule 13). Nothing deleted: values of retired settings in existing policy versions and grants of the retired ability in existing access groups stay where they are and are ignored.
- Age plays no part in the obligation. A person in a role in `wh.roles_owing` owes hours for every day they live there, minus exemptions.
- Made-up children get an exemption with share `1` and decision reference `Child`.
- Retired setting keys: `wh.adult_age`, `wh.exempt_from_age`. Retired ability: `view-birthdates`. Removed audit slot/field: `birth_date`.

## Review Focus

1. A policy version that still holds `wh.adult_age`/`wh.exempt_from_age` (every existing one does): the period page, the settings-in-force report and the policy version page still load and show neither.
2. An access group that still holds `view-birthdates`: the access group page loads and does not list it; `Gate::allows('view-birthdates')` is false and nothing errors.
3. A form or import posting `birth_date` (an old browser tab): the field is ignored, the save succeeds, nothing errors.
4. A household where a child has no exemption: the child owes full hours (the admin's job now) and the period overview shows no age note.
5. A new draft of the Work Contributions Policy: it is not refused for missing the retired keys.

---

### Task 1: Work hours without age

**Files:**
- Modify: `modules/WorkHours/Obligations/Facts/PersonFact.php`, `modules/WorkHours/Obligations/PeriodFactsReader.php` (line ~90), `modules/WorkHours/Obligations/ObligationCalculator.php` (`window()`, lines ~87–125), `modules/WorkHours/Obligations/WorkHoursRules.php` (lines 23–24, 75–76), `modules/WorkHours/Reports/SettingsInForce.php` (lines 26–27), `modules/WorkHours/Settings/WorkHoursSettings.php` (lines 43–48), `modules/Core/Seeders/PolicySeeding.php` (line 33), `modules/WorkHours/Seeders/WorkHoursSeeder.php` (`adults()` at ~85 and ~194, new child exemptions)
- Tests: `modules/WorkHours/tests/Unit/FactsBuilder.php`, `modules/WorkHours/tests/Unit/OwedTest.php`, `modules/WorkHours/tests/Unit/OverviewTest.php`, `modules/WorkHours/tests/Feature/RulesFixture.php`, `WorkHoursRulesTest.php`, `PeriodPatternCheckTest.php`, `PeriodFactsReaderTest.php`, and any other WorkHours test the suite shows using a birth date or the two keys

**Interfaces:**
- Produces: `PersonFact(int $id, string $name)` (no `birthDate`); `WorkHoursRules` without `adultAge`/`exemptFromAge`; `FactsBuilder::person(int $id, ?string $name = null)`. Nothing in WorkHours reads `contacts.birth_date` after this task.

- [ ] **Step 1: Write the failing tests** in `OwedTest.php`, replacing the age tests (`owes from the day a person turns 18`, `uses the adult age from the rules in the notes`, `counts a person with no birthdate as an adult`, `stops owing at the upper age`, `owes up to the day before the upper age…`) and `OverviewTest.php`'s `notes part of the period for someone who turns 18 but moves in later`:

```php
it('owes for every day a person in an owing role lives there, whatever their age', function () {
    // family member, no exemption, whole half-year → full wh.hours_per_period, notes contain no age wording
});
it('owes nothing for a child with a full exemption', function () {
    // ->exemption($child, period start, null, 1.0, 'Child') → owed 0, note 'exempt (Child)'
});
it('owes from the day a child exemption ends', function () {
    // exemption ends mid-period → owed pro rata for the days after its end
});
```

In `WorkHoursRulesTest.php` add:

```php
it('reads a version that still holds the retired age settings', function () {
    // accepted Work Contributions version whose values include 'wh.adult_age' => '18', 'wh.exempt_from_age' => ''
    // → WorkHoursRules::forPeriod(...) succeeds; SettingsInForce rows contain no 'Age' label
});
it('accepts a new Work Contributions draft without the retired age settings', function () {});
```

- [ ] **Step 2: Run them to see them fail**

Run: `./vendor/bin/sail pest modules/WorkHours/tests/Unit/OwedTest.php modules/WorkHours/tests/Feature/WorkHoursRulesTest.php`
Expected: FAIL (age window still applies; `FactsBuilder::person` signature).

- [ ] **Step 3: Remove age from work hours**

Drop `birthDate` from `PersonFact` and its reader; `window()` returns `[$period->start, $period->end]` clipped only by the stays it already handles (no age notes); drop the two fields from `WorkHoursRules`, their two rows from `SettingsInForce`, the two `SettingDefinition`s and their help, and the two keys from `PolicySeeding`, `RulesFixture`, `WorkHoursRulesTest`, `PeriodPatternCheckTest`. `FactsBuilder::person()` loses its `$birthDate` parameter; update callers.

- [ ] **Step 4: Seed child exemptions**

In `WorkHoursSeeder`, give every current resident who is looked after by a current carer an `Exemption` (share `1`, decision reference `Child`, from their move-in date, no end), and make `adults()` "current residents without a full current exemption" instead of the birth-date cutoff.

- [ ] **Step 5: Run the WorkHours suite and the seeders**

Run: `./vendor/bin/sail pest modules/WorkHours` then `./vendor/bin/sail artisan migrate:fresh --seed && ./vendor/bin/sail artisan db:seed --class=DemoSeeder`
Expected: PASS; seeding finishes, and `/work-hours` periods show the made-up child as exempt (Child).

- [ ] **Step 6: Full suite, typecheck, Pint, commit**

```bash
git add -A modules
git commit -m "Count work hours without birth dates; children are exempt by exemption (#95)"
```

### Task 2: No birth date in Core and Register

**Files:**
- Create: `modules/Core/database/migrations/2026_12_29_000001_drop_birth_date_from_contacts.php` (down() adds it back as a nullable date)
- Modify: `modules/Core/Models/Contact.php` (fillable line 33, `$auditMasked` 51–52, cast line 84), `modules/Core/Audit/PersonalText.php` (`NOT_ROLL_FIELDS` line 25), `modules/Core/Privacy/Removals.php` (291 and the doc comments at 271–274), `modules/Core/database/factories/ContactFactory.php` (104–131: a child is a carer-linked contact from 2018-01-01 with no birth date), `modules/Core/Access/StarterGroups.php` (line 65), `modules/Register/Access/RegisterAbilities.php` (line 25), `modules/Register/Http/Controllers/ContactController.php` (98, 335–350), `modules/Register/Http/Controllers/MyDetailsController.php` (29, 164, 176–198), `modules/Register/Seeders/RegisterSeeder.php` (106, 240–249), views `contacts/_fields.blade.php`, `contacts/show.blade.php`, `me/show.blade.php`, `me/welcome.blade.php`; `docs/superpowers/specs/2026-12-13-data-removal-design.md` (the wipe table no longer lists birth date)
- Tests: every Core/Register test the suite shows using `birth_date` (`ContactRecordTest`, `LoginsTest`, `RemovalTest`, `RemovalWaitingTest`, `CarerLinkTest`, `ContactPagesTest`, `MyDetailsEditTest`, `MyDetailsTest`, `OrganisationContactTest`, `PersonTest`, and the WorkHours feature tests `CarerActsForTest`, `ExemptionsTest`, `JobBoardTest`, `ModuleLoadsTest`, `MyHoursTest`, `PaperSheetsTest`, `PeriodPagesTest`, `RemovedPersonHistoryTest`, `ReportsTest`)

**Interfaces:**
- Consumes: Task 1 (nothing in WorkHours reads the column).
- Produces: `contacts` has no `birth_date`; ability `view-birthdates` is not registered.

- [ ] **Step 1: Write the failing tests**

```php
// modules/Core/tests/Feature/ContactRecordTest.php
it('has no birth date column', function () {
    expect(Schema::hasColumn('contacts', 'birth_date'))->toBeFalse();
});
// modules/Register/tests/Feature/ContactPagesTest.php
it('ignores a posted birth date and saves the rest', function () {
    // officer posts the edit form with 'birth_date' => '2000-01-01' plus a new phone → redirect, no errors, phone saved
});
it('shows no date of birth on the contact page, My details or the welcome page', function () {
    // assertDontSee('Birth date') / assertDontSee('Date of birth') on all three
});
// modules/Core/tests/Feature/AccessGroupsPageTest.php
it('loads a group that still holds the retired birth-date ability and does not list it', function () {
    // insert the grant row for 'view-birthdates' the way the seeders store grants → page 200, assertDontSee('See birth dates'), Gate::allows('view-birthdates') false
});
```

- [ ] **Step 2: Run them to see them fail**

Run: `./vendor/bin/sail pest modules/Core/tests/Feature/ContactRecordTest.php modules/Register/tests/Feature/ContactPagesTest.php modules/Core/tests/Feature/AccessGroupsPageTest.php`
Expected: FAIL (column exists; pages show the date; ability listed).

- [ ] **Step 3: Remove the birth date** from every file listed above, write the migration, and run `./vendor/bin/sail artisan migrate`.

Removal keeps wiping phones, mobile and notes at confirmation; only the birth date leaves its list. The "Who can see this" line on My details drops its mention of birth dates if it has one.

- [ ] **Step 4: Rewrite the tests that set or read a birth date**

Where age mattered, use an exemption (share 1, `Child`); elsewhere drop the field. Run: `/usr/bin/grep -rn "birth" modules app resources database` → only the new migration and this plan's spec/plan files remain.

- [ ] **Step 5: Full suite, typecheck, Pint, seed check, commit**

Run: `./vendor/bin/sail pest --parallel`, `./vendor/bin/sail npm run typecheck`, `./vendor/bin/sail artisan migrate:fresh --seed && ./vendor/bin/sail artisan db:seed --class=DemoSeeder`
Expected: all green; seeding finishes.

```bash
git add -A modules docs database
git commit -m "Stop storing dates of birth (#95)"
```

### After the tasks (controller)

- Note on #73 that "adult by age" is gone and signing needs another rule.
- PR into `develop` closing #95; staging needs a reset after the deploy.
