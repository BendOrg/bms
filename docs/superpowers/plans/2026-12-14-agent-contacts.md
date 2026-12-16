# Agents as organisation contacts Implementation Plan

Where this stands (16 December 2026): Built. A plan records how the work was done; for what holds now, read the design it implements. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Store the owner's agent (on an ownership) and the household's managing agent as links to organisation contacts, picked from a list of agencies or added new in a pop-up, with owners allowed to edit an agency only they use.

**Architecture:** A migration swaps the two `agent` text columns for `agent_contact_id`. One class, `Modules\Register\Register\Agencies`, owns the agency rules (the list, validation of the posted agency fields, creating, editing, and who may edit). Controllers call it; Task 2 adds a native `<dialog>` pop-up opened by a small TypeScript module.

**Tech Stack:** Laravel 13, PHP 8.3, MariaDB 11.4, Pest, Blade, Tailwind 4, strict TypeScript.

**Spec:** `docs/superpowers/specs/2026-12-14-agent-contacts-design.md`

## Global Constraints

- Every commit message names `#105`. No tool attribution anywhere.
- Rules from CLAUDE.md: audited models are saved through instances (never `query()->update()`); records are withdrawn, never deleted; no DDL in tests; code checks abilities, never group names; Tailwind only; TypeScript strict, in `resources/ts/`, no plain JavaScript.
- Pop-up fields and labels, exactly: "Agency name" (required), "Contact first name", "Contact last name", "Service address" (required), "Phone", "Email".
- Owner refusal copy, exactly: "Other lots use this agency. Ask the Admin Team to change its details."
- "Current link" = a `household_agents` row that is in force today on its household or dated after today, or a `lot_owners` row whose ownership has not ended (`owned_to` null or after today); withdrawn rows never count. Today is `now()->timezone('Australia/Sydney')->toDateString()`.
- An owner is anyone passing the existing `manage-tenancies-on` gate for the lot. Officers hold `edit-register`.
- Run Pint on changed files only (`./vendor/bin/sail bin pint <files>`), never the whole repo. Tests: `docker exec bms-laravel.test-1 php vendor/bin/pest --parallel`. Typecheck: `./vendor/bin/sail npm run typecheck`. Feature tests that render pages need `./vendor/bin/sail npm run build` once first.

## Review Focus

1. An owner posts an agency id that is not on the agency list (a lot-owning organisation, a person, a removed contact): refused with "Choose an agency from the list.", nothing saved. Test in Task 1.
2. An owner edits an agency that another lot links only through a household record dated ahead: refused with the copy above. Test in Task 1.
3. An agency with no contact person: shown as "Bellingen Realty", never "Bellingen Realty ()". Test in Task 1.
4. A pop-up form sent back with errors: the page reopens that pop-up with the errors and the typed values. Test in Task 2.
5. An owner using their own lot's URL with another lot's household or ownership id: 404. Test in Task 1.

---

### Task 1: Storage, agency rules and display

**Files:**
- Create: `modules/Register/database/migrations/2027_01_02_000001_agents_as_contacts.php`
- Create: `modules/Register/Register/Agencies.php`
- Create: `modules/Register/Http/Controllers/AgencyController.php`
- Modify: `modules/Core/Models/Contact.php` (`name()`), `modules/Register/Models/HouseholdAgent.php`, `modules/Register/Models/LotOwner.php`, `modules/Register/Models/OwnerChange.php` (`KINDS`), `modules/Register/Register/Moves.php`, `modules/Register/Http/Controllers/HouseholdAgentController.php`, `OwnershipController.php`, `OccupancyController.php`, `OwnerTenancyController.php`, `RollController.php`, `ContactController.php` (show), `modules/Register/Privacy/RegisterPersonalData.php`, `modules/Register/routes/web.php`, `modules/Register/Seeders/DemoSeeder.php` (or the register's demo seeder that makes households)
- Modify views (display only): `lots/show.blade.php` (agent lines), `roll/index.blade.php`, `contacts/show.blade.php` (new "Agent for" section)
- Delete: `modules/Register/resources/views/partials/agent-form.blade.php` and its two includes on the lot page (Task 2 puts the pop-up in their place)
- Test: `modules/Register/tests/Feature/AgencyTest.php` (new); update `AgentsTest.php`, `HouseholdAgentTest.php`, `MovesTest.php`, `MovingTest.php`, `OwnerTenanciesTest.php`, `RollTest.php`, `RemovalBlockersTest.php`

**Interfaces:**
- Produces, in `Agencies`:
  - `list(): Collection<int, Contact>`: organisation contacts, not removed, linked by any unwithdrawn `household_agents.agent_contact_id` or `lot_owners.agent_contact_id`, ordered by `organisation_name`, then id.
  - `rules(string $prefix = ''): array` and `messages(string $prefix = ''): array`: validation for the posted fields `{$prefix}agency` (`''` = none, a listed id, or `'new'`) and, when `'new'`, `{$prefix}agency_name` (required, max 120), `{$prefix}agency_first_name`, `{$prefix}agency_last_name` (nullable, max 100), `{$prefix}agency_service_address` (required, max 500), `{$prefix}agency_phone` (nullable, max 50), `{$prefix}agency_email` (nullable, email, max 255). Messages: "Choose an agency from the list.", "Give the agency's name.", "Give the agency's service address.", "Give a valid email address."
  - `resolve(array $data, string $prefix = ''): ?Contact`: null for none, the listed contact, or a new organisation contact created from the fields (call inside the caller's transaction).
  - `ownerMayEdit(Contact $agency, Contact $owner): bool`: true only when the agency has at least one current link and every current link is on a lot the owner owns today.
  - `update(Contact $agency, array $data): void`: saves the six fields (same names and rules as `'new'`, without the `agency` key) through the instance.
  - `currentLinks(Contact $agency): array{owners: Collection<int, LotOwner>, households: Collection<int, HouseholdAgent>}`.
- Produces: `Contact::agencyLine(): string`, "Bellingen Realty (Jo Smith), 2 Hyde St": the name, then the service address or else the postal address, comma-separated, omitting what is blank.
- Produces: `HouseholdAgent::agency()` and `LotOwner::agency()`, both `BelongsTo<Contact>` on `agent_contact_id`.
- Changes: `Moves::recordHouseholdAgent(Household $household, ?Contact $agency, string $from): HouseholdAgent`; `Moves::moveIn` reads `household_agency` (a listed agency id or blank) in place of `household_agent`, with the existing clash rule and message.
- Produces routes, all POST:
  - `/register/households/{household}/managing-agent` and `/my-lots/{lot}/households/{household}/managing-agent`, taking the agency fields plus `applies_from` (as today);
  - `/register/lot-owners/{owner}/agent` (officers) and the new `/my-lots/{lot}/lot-owners/{owner}/agent` (owners: the ownership must be on that lot and not ended), taking the agency fields;
  - `/register/agencies/{contact}` (officers) and `/my-lots/{lot}/agencies/{contact}` (owners, `ownerMayEdit` else 403 with the refusal copy), taking the six fields unprefixed (`agency_name` …), redirecting to the lot page.
- Produces `OwnerChange::KINDS` additions: `'owner_agent' => "Changed an owner's agent"`, `'added_agency' => 'Added an agency'`, `'edited_agency' => "Changed an agency's details"`, recorded with the agency as `contact_id`.

- [ ] **Step 1: Write the failing tests in `AgencyTest.php`**

Pest tests, named and asserting:
- `it('lists only organisations linked as an agent, by name')`: two linked agencies (one by a household record, one by an ownership) and an unlinked organisation; `app(Agencies::class)->list()->pluck('organisation_name')->all()` equals the two linked names in alphabetical order.
- `it('names an organisation without a contact person by its name alone')`: `organisation_name` "Bellingen Realty", blank first and last name; `->name` is `'Bellingen Realty'` and `->agencyLine()` is `'Bellingen Realty, 2 Hyde St'` with `address_for_service` "2 Hyde St".
- `it('records a new agency as a household managing agent')`: officer posts `agency=new`, `agency_name`, `agency_service_address`, `applies_from` to `/register/households/{id}/managing-agent`; one new organisation contact exists and `household->agentOn(today)->agency->organisation_name` matches.
- `it('refuses an agency that is not on the list')`: owner posts `agency` = id of a lot-owning organisation not linked as an agent; session error `agency` "Choose an agency from the list."; no household_agents row.
- `it('lets an owner edit an agency only their lot uses')`: owner of lot A, agency linked only to lot A's household; POST `/my-lots/{A}/agencies/{id}` with a new `agency_service_address` succeeds and an `owner_changes` row of kind `edited_agency` exists.
- `it('refuses the edit when another lot links the agency, even from a future date')`: agency also linked to lot B's household with `applies_from` tomorrow; the owner's POST gets 403 and the body contains "Other lots use this agency. Ask the Admin Team to change its details."; the contact is unchanged.
- `it('ignores past links when deciding who may edit')`: lot B's link is superseded by a newer record before today; the owner's edit succeeds.
- `it('lets owners set the agent of an ownership on their lot')`: POST `/my-lots/{lot}/lot-owners/{owner}/agent` with a listed agency; `LotOwner::find(..)->agent_contact_id` set; `owner_changes` kind `owner_agent`.
- `it('answers 404 for another lot's household or ownership')`: owner of lot A posts to `/my-lots/{A}/households/{lot B household}/managing-agent` and `/my-lots/{A}/lot-owners/{lot B owner}/agent`; both 404.
- `it('blocks removing an agency that is a current agent')`: the removal blockers for the agency contact include key `current-agent`.

- [ ] **Step 2: Run them to see them fail**

Run: `docker exec bms-laravel.test-1 php vendor/bin/pest modules/Register/tests/Feature/AgencyTest.php`
Expected: FAIL (class `Agencies` not found).

- [ ] **Step 3: Write the migration**

Drop `lot_owners.agent` and `household_agents.agent`; add `agent_contact_id` (nullable, foreign key to `contacts.id`, no cascade) to both. No data copy: production holds none.

- [ ] **Step 4: Implement `Agencies`, the model changes, routes and controllers**

`Contact::name()`: an organisation with a blank person is its name alone. `ContactController::validated`: first and last name are required only when `organisation_name` is blank, so an officer can save an agency without a contact person on its contact page (test: `it('saves an organisation without a contact person')` in `AgencyTest.php`). The officers' "Changes by owners" list names the agency for `edited_agency`; the old and new values are in the audit trail's entry for that contact (ruling: no copy of agency details on `owner_changes`, so data removal has one place to wipe). Owner routes reuse the existing pattern in `HouseholdAgentController::storeForOwner` (gate, current lot, `abort_unless`, `OwnerChange::record`). Creating a new agency from an owner's form also records `added_agency`. `RegisterPersonalData`: add `ContactReference('lot_owners', 'agent_contact_id', KEPT)` and `('household_agents', 'agent_contact_id', KEPT)`, and a blocker `new Blocker('current-agent', 'Agent for '.<lot or household label>, 'Choose another agency there first')` for each current link.

- [ ] **Step 5: Display**

Lot page: the owner line shows "Agent: {{ agencyLine }}" and the household line "Managing agent: {{ agencyLine }} (since …)"; future rows "From …: {{ agencyLine or 'no managing agent' }}", same visibility as today. Roll: owner and tenant agent cells show the agency's `name` and include `register::roll._address` for the agency (with `bendHome` null). Contact page: a collapsible section `id="agent-for"`, heading "Agent for", for `view-register` holders and only when `currentLinks` is not empty, listing "Lot N: agent of <owner name>" and "<household label>: managing agent since/from <date>".

- [ ] **Step 6: Update the existing tests and the demo seeder**

Every test that posted `agent` or `household_agent` text now posts the agency fields; assertions on text read `agency->organisation_name`. The demo seeder adds two agencies and links one to a household and one to an ownership, so the roll and lot pages show them on staging.

- [ ] **Step 7: Run the whole suite, Pint and seeding**

Run: `docker exec bms-laravel.test-1 php vendor/bin/pest --parallel`, then Pint on the changed PHP files, then `./vendor/bin/sail artisan migrate:fresh --seed && ./vendor/bin/sail artisan db:seed --class=DemoSeeder`.
Expected: all pass; Pint clean; both seed commands finish without errors.

- [ ] **Step 8: Commit**

`git commit -m "Store agents as organisation contacts (#105)"`

### Task 2: The pop-up

**Files:**
- Create: `resources/ts/dialogs.ts` (imported from `resources/ts/app.ts`)
- Create: `modules/Register/resources/views/partials/agent-dialog.blade.php`, `modules/Register/resources/views/partials/agency-edit-dialog.blade.php`
- Modify: `lots/show.blade.php`, `occupancies/move-in.blade.php`, `owner/details.blade.php`, `ownership/create.blade.php`
- Test: `modules/Register/tests/Feature/AgentDialogTest.php`

**Interfaces:**
- Consumes everything Task 1 produces; posts to its routes with its field names.
- `dialogs.ts`: a click on `[data-dialog-open="<id>"]` calls `showModal()` on `<dialog id="<id>">`; a click on `[data-dialog-close]` closes the enclosing dialog; on load, every `dialog[data-open-on-load]` opens. No other behaviour.
- `agent-dialog` partial takes `$id`, `$title`, `$action`, `$agencies` (the `Agencies::list()` collection), `$current` (?Contact), `$date` (?string: when set, an "Applies from" date field) and `$errorBag` key. It renders the trigger button, the dialog, a select named `agency` with "No agent" (`''`), every listed agency as "Agency name (contact person)", and "New agency…" (`new`), then the six "New agency" fields, Save and Cancel. With errors from this form (Laravel puts them in the session; mark which dialog via a hidden `dialog` input echoed back in `old('dialog')`), the dialog has `data-open-on-load` and the old values filled in.
- `agency-edit-dialog` takes `$id`, `$action`, `$agency`; shows the six fields filled in, Save and Cancel.

- [ ] **Step 1: Write the failing tests in `AgentDialogTest.php`**

- `it('offers the agency list and New agency in the household pop-up')`: an officer's lot page contains a `<dialog` element, the listed agency names as `<option>`s, and an option with value `new`.
- `it('reopens the pop-up with the errors after a refused save')`: post `agency=new` without a name, follow the redirect; the page has `data-open-on-load` on that dialog and contains "Give the agency's name." and the typed service address.
- `it('shows Edit details to an owner only for an agency only their lot uses')`: the owner's lot page contains the edit dialog for agency X (only their lot) and, for agency Y (also used by another lot), the text "Other lots use this agency. Ask the Admin Team to change its details." and no edit dialog.
- `it('offers listed agencies on both move-in forms when the household has none')`: officer move-in page and owner wizard step 2 contain a select named `household_agency` with the listed agency names; with an agency already in force, neither has it.

- [ ] **Step 2: Run them to see them fail**

Run: `docker exec bms-laravel.test-1 php vendor/bin/pest modules/Register/tests/Feature/AgentDialogTest.php`
Expected: FAIL.

- [ ] **Step 3: Implement `dialogs.ts`, the two partials, and wire them in**

Lot page: "Add a managing agent" / "Change the managing agent" on each household and "Add an agent" / "Change the agent" on each current ownership, for officers and the lot's owners. Under the current agency line, officers always and owners when `ownerMayEdit` get "Edit details" opening the edit dialog; other owners see the refusal copy. Move-in forms: a select `household_agency` (listed agencies only, "None" first) with the hint "A new agency? Add it on the lot page after the move-in." Ownership create form: a select `agency` (listed agencies only).

- [ ] **Step 4: Run the suite, the typecheck and the build**

Run: `./vendor/bin/sail npm run build`, `./vendor/bin/sail npm run typecheck`, `docker exec bms-laravel.test-1 php vendor/bin/pest --parallel`, Pint on changed PHP files.
Expected: build and typecheck clean; all tests pass.

- [ ] **Step 5: Commit**

`git commit -m "Pick or add an agency in a pop-up (#105)"`
