# Data Removal Implementation Plan

Where this stands (16 December 2026): Built. A plan records how the work was done; for what holds now, read the design it implements. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A person (or their carer, or an officer on their behalf) asks Bend to remove their data; two different people with `remove-personal-data` prepare and confirm it; BMS de-identifies the person, keeps their history, waits for settled bills and the NA Roll keeping period where it must, and the audit chain still checks.

**Architecture:** Personal text in the audit trail moves to a side table `audit_personal` whose rows the fingerprint covers only as salted digests, so wiping a value keeps the chain. Each module declares where it keeps personal data and what blocks a removal, in a Core `PersonalDataRegistry`; a test fails if a contact reference is undeclared. A `RemovalRequest` record (no personal text) drives prepare → confirm → wait → done; a nightly job finishes the waits.

**Tech Stack:** Laravel 13, PHP 8.3, MariaDB 11.4, Pest, Blade + htmx, Tailwind 4.

**Spec:** `docs/superpowers/specs/2026-12-13-data-removal-design.md`

## Global Constraints

- Every commit names `#76`. No AI or Claude attribution anywhere.
- Rules in `CLAUDE.md` hold: every change audited; never delete (except the wipes this design rules); no DDL in tests; no `env()` outside `config/`; rule values only in policy versions; seeders refuse production.
- Code checks abilities only, never names an access group (starter-group ticks live only in `StarterGroups::TICKS`).
- A removed contact shows as `Removed person {id}` (for example `Removed person 123`) everywhere a name would appear.
- New setting: key `core.roll_keep_years`, policy `bms-application`, module `core`, kind `number`, label `Years to keep a person's roll data after they leave the NA Roll`. Blank is allowed (production starts blank); the made-up seed value is `7`.
- New abilities (module `core`, tickable): `remove-personal-data` (changes; Admin Team), `confirm-bills-settled` (changes; Finance Team), `view-removals` (reads; Admin Team, Finance Team, Auditors).
- The preparer of a removal can never confirm it; a system admin is no exception.
- A confirmed removal ends the log-in as BMS (`AuditTrail::asSystem`), audited against the request; the last-system-admin guard still applies.
- Reason and note fields show the hint: `Don't name people here; it stays after they leave.`
- Audit summaries for removals never name the person: `A person's data was removed on request #{id}` and similar.

## Review Focus

1. A person who acted for others (actor of many entries) is removed: their name, email and IP vanish from every entry they wrote, and `ChainCheck::run()` still passes.
2. Two officers press Confirm on the same request at once: exactly one removal happens, one set of audit entries.
3. The preparer, or a system admin who prepared it, tries to confirm: refused with 403 and nothing changes.
4. A removed person no longer appears in any picker (add access-group member, carer, worker, bill recipient, the contacts list and search) but still appears as `Removed person N` in a household's past residents and an hours report.
5. `core.roll_keep_years` is blank: the nightly job finishes every request it can, reports the missing setting once for the roll waits, and exits non-zero without touching roll data.

---

### Task 1: Personal text outside the fingerprint

**Files:**
- Create: `modules/Core/database/migrations/2026_12_28_000001_create_audit_personal_table.php`
- Create: `modules/Core/Audit/PersonalText.php`
- Create: `modules/Core/Models/AuditPersonal.php`
- Modify: `modules/Core/Audit/AuditTrail.php`, `modules/Core/Audit/ChainCheck.php`, `modules/Core/Models/AuditEntry.php`, `modules/Core/Models/Concerns/RecordsAudit.php`, `modules/Core/resources/views/audit/index.blade.php`
- Test: `modules/Core/tests/Feature/AuditPersonalTest.php`

**Interfaces:**
- Produces:
  - Table `audit_personal`: `id`, `audit_entry_id` (FK), `slot` string(40), `contact_id` nullable unsigned big int (whose text it is), `value` text nullable, `salt` char(32) nullable, `digest` char(64), `wiped_at` dateTime nullable; unique (`audit_entry_id`, `slot`); index `contact_id`.
  - Column `audit_entries.personal_digest` char(64) nullable.
  - `AuditTrail::record(string $module, string $action, string $summary, ?Model $subject = null, ?array $before = null, ?array $after = null, array $personal = []): AuditEntry` — `$personal` is `array<string, array{contact: ?int, value: string}>` keyed by slot; the summary may contain `{slot}` for those slots and `{contact:ID}` tokens, which the writer resolves into a slot holding that contact's current name (`getOriginal` first/last name, or organisation name).
  - For new entries, `actor_name`, `actor_email` and `ip` are written as slots `actor_name`, `actor_email`, `ip` (contact = `user_id`) and the columns stay null.
  - Personal before/after values become `{slot}` strings in the JSON (slot `before.<field>` / `after.<field>`).
  - `AuditTrail::fingerprint(...)` gains a final `?string $personalDigest = null`, appended to the hashed parts only when non-null (old entries keep their fingerprint).
  - `personal_digest = sha256(json_encode(list of [slot, digest] sorted by slot))`; each `digest = sha256(salt . value)`; `salt = bin2hex(random_bytes(16))`.
  - `PersonalText::wipe(int $contactId): int` sets `value` and `salt` to null and `wiped_at` to now on every row of that contact; returns the count. It is the only code that updates `audit_personal`; the model throws on any other update or delete.
  - `AuditEntry::text(): string` — the summary with every `{slot}` replaced by its value, or `Removed person {contact_id}` once wiped (`a removed person` when there is no contact); `AuditEntry::beforeShown()` / `afterShown()` do the same for the values; `AuditEntry::actorShown(): ?string`.
  - `RecordsAudit`: a model may declare `protected array $auditPersonal = ['first_name', …]` and override `auditPersonOwner(): ?int` (default: `$this->contact_id ?? null`; `Contact` returns its own id). Listed fields go to slots.
  - `Contact::auditRef(): string` returns `{contact:ID}` for use in summaries.

- [ ] **Step 1: Write the failing tests** in `AuditPersonalTest.php`:
  - `it('keeps personal text out of the entry and its fingerprint covers only digests')` — record with `personal: ['p' => ['contact' => $c->id, 'value' => 'Jane Citizen']]` and summary `'{p} joined'`; assert `audit_entries.summary === '{p} joined'`, `actor_name`/`actor_email`/`ip` columns null, `audit_personal` has slots `p`, `actor_name`, `actor_email`, `ip`, `$entry->text() === 'Jane Citizen joined'`, and `ChainCheck::run()->ok`.
  - `it('resolves contact tokens to the name at the time')` — summary `"{contact:{$c->id}} moved in"`, then rename the contact; `text()` still shows the old name.
  - `it('wipes a person and the chain still checks')` — write 3 entries naming two people, `PersonalText::wipe($jane->id)`; Jane's slots have null value and salt, `text()` shows `Removed person {id}`, the other person's text is intact, `ChainCheck::run()->ok`.
  - `it('notices a changed personal value')` — update a row's `value` through the query builder; `ChainCheck::run()->ok` is false with reason `row_hash`.
  - `it('keeps the fingerprint of entries written before personal slots')` — an entry inserted with `personal_digest` null and `actor_name` set checks as before.
  - `it('puts a model's personal fields into slots')` — change a `Contact`'s email; `before_values.email` is `{before.email}`, and `beforeShown()['email']` is the old address.
  - `it('refuses to update or delete audit_personal rows except by wiping')`.
- [ ] **Step 2: Run** `./vendor/bin/sail pest modules/Core/tests/Feature/AuditPersonalTest.php` — expect failures (no table).
- [ ] **Step 3: Implement** the migration, `AuditPersonal` model, `PersonalText`, and the `AuditTrail` / `ChainCheck` / `AuditEntry` / `RecordsAudit` changes listed above. `ChainCheck` recomputes `personal_digest` from the rows' digests, and for rows that still have a value also checks `sha256(salt . value) === digest`. Declare `Contact::$auditPersonal = ['first_name', 'last_name', 'organisation_name', 'email', 'login_email', 'address', 'phone', 'mobile', 'notes']`. The audit page shows `text()`, `actorShown()` and the shown values.
- [ ] **Step 4: Run** the new test file, then the full suite `./vendor/bin/sail pest --parallel`. Expect failures only in tests that read `summary`, `actor_name` or `ip` columns directly; fix those tests to use `text()` / `actorShown()` / the slot rows (13 test files read `summary`).
- [ ] **Step 5: Commit** `Keep personal text in the audit trail outside the fingerprint (#76)`.

### Task 2: Every audit writer uses tokens

**Files:**
- Modify: every non-test caller of `AuditTrail::record(` (27 calls in 16 files) and every `auditSummary` / `withdrawalSummary` override (13) that puts a name, email or IP into a summary.
- Test: `modules/Core/tests/Feature/AuditNoPersonalTextTest.php`

**Interfaces:**
- Consumes: Task 1's `record(..., personal:)`, `{contact:ID}`, `Contact::auditRef()`.
- Produces: no summary, before or after value written by BMS contains a person's name, email or IP outside a slot.

- [ ] **Step 1: Write the failing test** `it('writes no personal text into any entry')`: create a contact named `Zebedee Quux` with email `zq@example.test` and IP `203.0.113.77`, then drive the main flows that name a person (move in and out, ownership, carer link, invite and flag a log-in, email change, access-group add and remove, record hours, failed log-in for that email, policy signature, withdraw the contact). Assert no `audit_entries` row has `Zebedee`, `Quux`, `zq@example.test` or `203.0.113.77` in `summary`, `before_values`, `after_values`, `actor_name`, `actor_email` or `ip`; and after `PersonalText::wipe($id)` no `audit_personal.value` contains them.
- [ ] **Step 2: Run it** — expect it to fail on the first summary that names the person.
- [ ] **Step 3: Convert** each writer: names via `$contact->auditRef()`, other personal strings (an email typed into a form that matches no contact, a failed log-in's email) via `personal: ['email' => ['contact' => $matchedId ?? null, 'value' => $email]]`. Reasons typed by officers stay as they are (free text is out of scope).
- [ ] **Step 4: Run** the test, then the full suite; update tests that asserted names in summaries to assert `text()`.
- [ ] **Step 5: Commit** `Name people in audit entries only through personal slots (#76)`.

### Task 3: Modules declare their personal data

**Files:**
- Create: `modules/Core/Privacy/PersonalDataRegistry.php`, `modules/Core/Privacy/PersonalData.php`, `modules/Core/Privacy/ContactReference.php`, `modules/Core/Privacy/Blocker.php`
- Create: `modules/Core/Privacy/CorePersonalData.php`, `modules/Register/Privacy/RegisterPersonalData.php`, `modules/WorkHours/Privacy/WorkHoursPersonalData.php`
- Modify: the three service providers (register the declarations like abilities)
- Test: `modules/Core/tests/Feature/PersonalDataDeclaredTest.php`, `modules/Register/tests/Feature/RemovalBlockersTest.php`

**Interfaces:**
- Produces:
  - `final class ContactReference(string $table, string $column, string $kind)` with kinds `kept` (stays pointing at the de-identified contact) and `actor` (the `*_by` columns, kept).
  - `final class Blocker(string $key, string $message, string $wayThrough, ?string $link = null)`.
  - `interface PersonalData { public function module(): string; /** @return list<ContactReference> */ public function references(): array; /** @return list<Blocker> */ public function blockers(Contact $c): array; public function wipeFiles(Contact $c): int; public function isOnRoll(Contact $c): bool; public function leftRollOn(Contact $c): ?CarbonImmutable; public function hadBills(Contact $c): bool; public function billsStillOpen(Contact $c): bool; }` — modules return empty/false/null where a method does not apply.
  - `PersonalDataRegistry::add(PersonalData $d)`, `all()`, `blockers(Contact): list<Blocker>`, `references(): list<ContactReference>`, `onRoll(Contact): bool`, `leftRollOn(Contact): ?CarbonImmutable` (latest of the modules' dates), `hadBills(Contact): bool`, `billsStillOpen(Contact): bool`, `wipeFiles(Contact): int`.
  - Register blockers, keys and messages: `lives-here` (an occupancy without `moved_out`, or `moved_out` in the future) "Lives in {household} now" / "Move them out first"; `bill-recipient` (current occupancy with `receives_bills`) "Receives the bills for {household}" / "Choose another bill recipient"; `invoice-recipient` (current `lot_owners.receives_invoice`) "Receives the invoice for Lot {lot_no}" / "Choose another owner of that lot to receive it"; `carer` (current carer link where they are the carer) "Carer for {name}" / "Hand the care on, or end the link"; `convenor` (current convenor membership) "Convenor of {group}" / "Choose another convenor". Core blocker: `only-system-admin` "The only system admin" / "Make someone else a system admin".
  - Register roll: `isOnRoll` = a current ownership, or a current occupancy with role `tenant`; `leftRollOn` = the latest `owned_to` / tenant `moved_out`. `hadBills` = any occupancy with `receives_bills` or ownership with `receives_invoice`, ever. WorkHours `billsStillOpen` = they belong to a household or lot in a period that is still running; Register `billsStillOpen` = a final account for their occupancy that is not done.
  - WorkHours `wipeFiles`: deletes the files of `wh_paper_sheets.scan_path` (their sheets) and `wh_board_jobs.claim_photo_path` (jobs they took), sets the path to null, and marks the record `removed with personal data` in its audit entry.
- [ ] **Step 1: Write the failing tests.**
  - `PersonalDataDeclaredTest`: `it('declares every column that points at a contact')` — read `information_schema` for every foreign key to `contacts.id` and every column named `*contact_id` or `*_by` (excluding `contacts` itself and `audit_*`), and expect each `table.column` in `registry->references()`.
  - `RemovalBlockersTest`: one `it` per blocker above, asserting its key and message; `it('lists no blocker for someone who only signed, did hours and left')`; `it('knows who is on the roll and when they left it')` with an ownership ended `2024-03-31` and a tenancy ended `2025-06-30` giving `2025-06-30`.
- [ ] **Step 2: Run them** — expect failures.
- [ ] **Step 3: Implement** the registry, the interfaces and the three declarations; register them in the providers.
- [ ] **Step 4: Run** the two files, then the full suite.
- [ ] **Step 5: Commit** `Let every module declare its personal data and what blocks a removal (#76)`.

### Task 4: Removal requests, the wipe and the nightly job

**Files:**
- Create: `modules/Core/database/migrations/2026_12_28_000002_create_removal_requests_table.php` (also adds `contacts.removed_at` and `contacts.removal_request_id`, and adds `core.roll_keep_years` with value `''` to every existing `bms-application` version)
- Create: `modules/Core/Models/RemovalRequest.php`, `modules/Core/Privacy/Removals.php`, `modules/Core/Console/FinishRemovals.php`
- Modify: `modules/Core/Access/Abilities.php` (or the Core abilities file), `modules/Core/Access/StarterGroups.php`, `modules/Core/CoreServiceProvider.php` (setting definition, command, schedule daily at `02:30`), `modules/Core/Seeders/PolicySeeding.php` (`'core.roll_keep_years' => '7'`), `modules/Core/Models/Contact.php`
- Test: `modules/Core/tests/Feature/RemovalTest.php`, `modules/Core/tests/Feature/FinishRemovalsTest.php`

**Interfaces:**
- Consumes: Task 1's `PersonalText::wipe`, Task 3's registry.
- Produces:
  - Table `removal_requests`: `id`, `contact_id`, `asked_at`, `asked_how` enum(`on_page`, `email`, `paper`), `asked_by` (contact id: the person, their carer, or an officer), `prepared_by`, `prepared_at`, `confirmed_by`, `confirmed_at`, `status` enum(`asked`, `prepared`, `waiting`, `done`, `withdrawn`), `bills_settled_by`, `bills_settled_at`, `bills_note` string(500) nullable, `now_wiped_at`, `rest_wiped_at`, `roll_until` date nullable, withdrawal columns. `RecordsAudit`; summaries name only `request #{id}`.
  - `Contact::removed_at`, `Contact::isRemoved(): bool`; `name` and `list_name` return `Removed person {id}` once removed; `Contact::current()` (and the contacts list query) exclude removed contacts.
  - `Removals::ask(Contact $person, Contact $askedBy, string $how): RemovalRequest` — refuses a second open request.
  - `Removals::prepare(RemovalRequest $r, Contact $by): void`.
  - `Removals::confirm(RemovalRequest $r, Contact $by): void` — throws `AuthorizationException` if `$by` prepared it; locks the request row (`lockForUpdate`) and returns without change if it is no longer `prepared`; refuses while `registry->blockers()` is not empty; then, as BMS: ends the log-in (`login` none, password and tokens wiped, sessions deleted, memberships withdrawn), wipes `birth_date`, `phone`, `mobile`, `notes`, calls `wipeFiles`, sets `now_wiped_at`; if the person neither is/was on the roll nor `hadBills`, also wipes the rest at once; otherwise sets status `waiting` and `roll_until` = `leftRollOn + roll_keep_years` when the setting is set.
  - `Removals::billsSettled(RemovalRequest $r, Contact $by, string $note): void`.
  - `Removals::finishRest(RemovalRequest $r): void` — names → null with `removed_at` set, email/login_email/address null, `PersonalText::wipe($id)`, status `done`, `rest_wiped_at`.
  - `Removals::withdraw(RemovalRequest $r, Contact $by, string $reason)` before confirmation only.
  - `php artisan core:finish-removals` — for each `waiting` request: bills wait is over when `bills_settled_at` is set and `billsStillOpen` is false (or it never `hadBills`); roll wait is over when not on the roll and `roll_until` has passed. When both are over, `finishRest`. If `core.roll_keep_years` is blank and a request waits for the roll, print `Policy setting 'core.roll_keep_years' is not set: roll data of N removal requests waits.` once and exit 1 after finishing the others.
- [ ] **Step 1: Write the failing tests** (`RemovalTest`, `FinishRemovalsTest`):
  - `it('refuses confirmation by the person who prepared it, even a system admin')`.
  - `it('confirms only once when two people confirm at the same time')` — call `confirm` twice in sequence on stale instances; one set of wipes, one `confirm` audit entry.
  - `it('refuses to confirm while a blocker remains')`.
  - `it('removes an associate at once')` — no roll, no bills: after confirm, `isRemoved()`, name `Removed person {id}`, all personal columns null, log-in none, `audit_personal` values of that contact wiped, `ChainCheck::run()->ok`.
  - `it('keeps roll data of an owner and wipes the rest')` — after confirm: phone, birth date, notes, log-in gone; name, email, address kept; status `waiting`; `roll_until` = left-on plus 7 years.
  - `it('waits for bills until Finance Team says they are settled')`.
  - `it('ends the log-in as BMS')` — the log-in entry has no `user_id` and its summary names `request #{id}`.
  - `it('hides a removed person from pickers but not from history')` — absent from `Contact::current()` and the contacts list; a household's past residents page shows `Removed person {id}`.
  - `FinishRemovalsTest`: `it('finishes a request once bills are settled and the keeping period passed')` (travel in time); `it('reports a blank keeping period and leaves roll data alone')` — exit code 1, the exact message, other requests finished.
  - `it('seeds the keeping period as 7')` and `it('adds a blank keeping period to existing versions')`.
- [ ] **Step 2: Run them** — expect failures.
- [ ] **Step 3: Implement** the migration, model, `Removals`, command, setting, abilities and starter ticks listed above.
- [ ] **Step 4: Run** both files, then the full suite.
- [ ] **Step 5: Commit** `Prepare, confirm and finish removals of a person's data (#76)`.

### Task 5: The screens

**Files:**
- Create: `modules/Core/Http/Controllers/RemovalController.php`, `modules/Core/resources/views/removals/index.blade.php`, `modules/Core/resources/views/removals/_panel.blade.php`
- Modify: `modules/Core/routes/web.php`, the Admin ▾ menu, `modules/Register/resources/views/me/show.blade.php`, `modules/Register/resources/views/contacts/show.blade.php`, the `x-input` uses for reason and note fields (or the components that render them)
- Test: `modules/Core/tests/Feature/RemovalPagesTest.php`

**Interfaces:**
- Consumes: Task 4's `Removals` and `RemovalRequest`.
- Produces routes: `POST /me/removal` (ask for yourself), `POST /contacts/{contact}/removal` (a carer for the person they care for, or `remove-personal-data` recording an email/paper request with `asked_how`), `POST /removals/{request}/prepare`, `POST /removals/{request}/confirm`, `POST /removals/{request}/bills-settled` (`confirm-bills-settled`, note required), `POST /removals/{request}/withdraw` (reason required), `GET /removals` (`view-removals`; lists requests by number and state, shows no name once removed; Finance Team sees the waiting-for-bills ones first).
- [ ] **Step 1: Write the failing tests:** each route's ability check (403 for anyone without it, including Auditors on every POST); My details shows `Ask Bend to remove my data` and explains that roll data is kept and bills come first; a carer sees it on the person they care for; the contact page's folded `Remove this person's data` section lists the blockers with their ways through and the Prepare / Confirm buttons; the confirm button is absent for the preparer; `GET /removals` shows `Removed person {id}` and never the old name; a reason field shows `Don't name people here; it stays after they leave.`
- [ ] **Step 2: Run them** — expect failures.
- [ ] **Step 3: Implement** the controller, routes, views and menu entry (Admin ▾ → Removals, shown with `view-removals`), using `x-collapsible-section` like the other pages.
- [ ] **Step 4: Run** the file, `./vendor/bin/sail npm run build`, then the full suite and `./vendor/bin/sail npm run typecheck`.
- [ ] **Step 5: Commit** `Ask for, prepare and confirm a removal on the pages (#76)`.

### Task 6: Docs and the pull request

**Files:**
- Modify: `CLAUDE.md` rule 8 (add: "a confirmed removal ends a log-in as BMS"), `docs/superpowers/specs/2026-12-13-access-groups-design.md` (the same exception), `docs/hosting.md` (the `core:finish-removals` job runs from the scheduler; backups keep removed data for `backup_keep_days`; `core.roll_keep_years` must be set in the BMS Application Policy before roll data is ever wiped), README if it lists commands.
- [ ] **Step 1:** Edit the docs.
- [ ] **Step 2:** Full suite, typecheck, Pint on touched files.
- [ ] **Step 3: Commit** `Describe data removal in the docs (#76)` and push.
- [ ] **Step 4:** Open the PR into `develop` with `.github/pull_request_template.md`, closing #76; note that staging needs a reset after the deploy (new audit columns and setting).
