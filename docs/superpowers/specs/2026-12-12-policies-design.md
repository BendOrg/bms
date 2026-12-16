# Policies and their versions

Where this stands (16 December 2026): Built. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

Status: draft for review, 12 December 2026. Covers the module-wide policy settings, the work-hours periods that use them, and the start of #74.

## Why we want this

The rules BMS applies come from policies, and Bend adopts policies at several levels. The whole Neighbourhood Association (NA) adopts some at a general meeting (GM); the Coordination Committee (CC) adopts others; a focus group (FG) adopts the policies in its own area, and so can a team within a focus group. Each body decides by consensus. A policy is a document, usually a PDF, such as the Work Contributions Policy or the electricity rules, and the body that adopts it adopts all of it at once.

BMS does not store them that way today. The Policy settings page keeps every setting as its own dated line, and a work-hours period works out its rules from whichever lines were in force on its first day. That causes three problems:

1. A line dated in the past, or withdrawn after the fact, quietly changes the hours owed, bills and reports of periods that are already over.
2. Settings that belong together are saved one at a time. The period length and the period start months are the clearest case: after the first of the two is changed, they no longer match, and every work-hours page stops with an error until the second is saved.
3. Nothing records which decision a group of lines came from, who checked them, or where the adopted document is.

Not every policy has rules BMS applies. Many are documents only, such as a pet policy or a focus group's terms of reference; BMS keeps them so residents can find the version in force. Some policies must also be signed: today only the electricity agreement, which the person paying a household's bills signs, and which they must sign again when it changes.

We want BMS to hold policies the way Bend makes them. A policy version holds every setting of that policy, is checked by a second person, and takes effect on a stated date. A work-hours period records the version it ran under and keeps it.

## What we decided

Carsten decided the following on 12 December 2026.

1. **There are two kinds of policy.** A *document policy* is only a document: it is created in BMS by someone who may draft policies, and each version is the uploaded PDF with its dates. A *settings policy* is declared in the BMS source code by Core or a module, and each version ties the adopted PDF to a set of setting values. Both kinds have versions, dates and the same review.
2. **Every setting belongs to a settings policy.** The work-hours settings form the Work Contributions Policy. The two settings Register defines (`core.former_resident_months`, `core.levels_not_leaving`) and any later Core setting form the BMS Application Policy. Electricity and finance will each bring their own policy.
3. **A version of a settings policy holds all the settings of its policy.** Settings are no longer dated one by one.
4. **A version carries three dates.** "Adopted on" is entered by hand, with the body that adopted it (the NA at a GM, the CC, a focus group, or a team within one), and is usually in the past. "Reviewed and accepted" is set by BMS when the reviewer accepts it. "In effect from" is entered by hand and must be today or later, both when the draft is saved and when it is accepted. The one exception is a policy's first version, which may start in the past: nothing was in force before it, so no period, bill or signature can change (decided 2026-12-12, so a go-live that slips past 1 January can still start the Work Contributions Policy on 1 January). Nothing that has already happened can be changed by a new version. A mistake in the rules of the period that is running is therefore fixed from the next period on, and any difference for the running period is settled as an adjustment on its bill.
5. **A version is a draft until it is reviewed, and it is never edited once saved.** The reviewer accepts or rejects it. A mistake is fixed with a new draft.
6. **The reviewer is a different person from the author and holds the right to review policies.** Who holds which right is not decided here: roles and rights get their own design document, because they are central to the whole system. This design only names the three rights it needs (see "Rights this design needs").
7. **A version has a file attached**, normally the PDF that was adopted. For a document policy the file is required, since it is the whole version; for a settings policy it is optional, so a version can be entered before the PDF is ready.
8. **A policy has a short title and a description**, so the title can stay short and the description says what the policy covers.
9. **A policy says who must sign it**, with one of three choices: nobody; every Bend resident and carer; or the residents and carers who receive an invoice. A signature is for one version, so every new version must be signed again. Only the electricity agreement needs signing so far; the Work Contributions Policy does not.
10. **A work-hours period is minted on its start date and stores the policy version in force on that date.** It keeps that version until it ends, even if a newer version takes effect in the middle. When a period is minted, BMS takes the newest accepted version whose "in effect from" is on or before the period's start; a version that takes effect later waits for the first period that starts on or after its date.

We considered two other ways. Wrapping the existing dated lines in a version would have kept two ideas on the page, lines and versions, with nothing stopping a line from being changed outside its version. Building this for work hours alone would have left every other module on dated lines, and we would have built it twice. We chose to make policies a Core feature that replaces the dated lines everywhere. It is also the record #74 asks for: the document is attached to the version, and the signatures in #73 can point at a version later.

## How policies are stored

Which settings exist, and which policy each belongs to, is fixed in code, because the code reads them. What was decided is data. So the code declares the settings policies and their settings, and the database holds every policy's title, description and versions, and the document policies themselves.

**In code.** Only settings policies are declared in code. A module declares its policy with a key, a default title and its module, for example `work-contributions` for work hours and `bms-application` for Core. `SettingDefinition` gains a `policy` field naming the policy key. A setting with no policy, or naming an unknown policy, is refused when it is defined.

**`policies`.** One row per policy of either kind: `key`, `kind` (`settings` or `document`), `title` (up to 80 characters), `description` (up to 1000 characters), timestamps. The row of a settings policy is created the first time BMS sees it declared, with the default title and an empty description. A document policy's row is created by someone who may draft policies, with "New policy" on the Policies page; its key is made from the title when it is created (`pet-policy`) and never changes, and a key that a settings policy uses or may later use is refused by making document keys start with `doc-` (builder's call). A document policy belongs to no module. Title and description can be changed by someone who may draft policies; each change is saved through the model and so appears in the audit trail. This is the one record here that is edited rather than replaced, because a title is not part of what was adopted (builder's call).

**`policy_versions`.** One row per version: `policy_id`, `number` (1, 2, 3 within a policy, given when the draft is saved), `status` (`draft`, `accepted`, `rejected`, `withdrawn`), `adopted_on`, `adopted_by` (the body that adopted it, up to 120 characters, for example "NA at the GM of 3 March 2027" or "Electricity FG"), `accepted_on`, `in_effect_from`, `note` (the decision it came from, up to 500 characters), `file_path` (nullable), `created_by` (nullable, for versions made by the migration), `reviewed_by` (nullable), `status_reason` (the reviewer's reason for a rejection, or the reason for a withdrawal) and timestamps.

The `policies` row also holds `signed_by`: `nobody`, `everyone` or `invoice_recipients`. It is set when the policy is created (a settings policy declares it in code, a document policy chooses it on "New policy") and can be changed later by someone who may draft policies, through the model and so in the audit trail.

**`policy_signatures`.** One row per signature: `policy_version_id`, `contact_id` (who signed), `household_id` (the household they signed for, needed for invoice recipients, nullable for everyone), `signed_on`, `recorded_by` (the log-in that entered it), and the withdrawal columns. A signature is never edited; one entered by mistake is withdrawn with a reason.

**`policy_version_settings`.** One row per setting in a version of a settings policy: `policy_version_id`, `setting_key`, `value`. Rows are written once, with the draft, and never changed. A version of a document policy has none.

All three tables use `RecordsAudit`. The setting values of a version cannot change after the draft is saved: the model refuses an update to them and to a version's dates, note and file. Only `status`, `reviewed_by`, `accepted_on` and `status_reason` change, and only through the actions below.

## Rights this design needs

Four rights, named here and assigned in the roles design:

1. **See policies:** open the Policies pages, see every version with its values, and download the files.
2. **Draft policies:** create a document policy, enter a new draft, withdraw one's own draft, withdraw an accepted version before it takes effect, and edit a policy's title and description.
3. **Review policies:** accept or reject a draft entered by someone else.
4. **Record signatures:** enter a paper signature on a household's page and withdraw one entered by mistake.

The roles design will say which roles hold them. If the policies are built before it is settled, the builder maps them onto today's abilities for the time being: seeing to `view-settings` plus the reviewers, drafting to `manage-settings` (the Treasurer), reviewing to the Secretary and the Treasurer, and recording signatures to whoever records electricity agreements on the household page today. That mapping is temporary and lives in one place, so the roles design can replace it without touching the policy code.

## How a version moves through its life

1. **Draft.** Someone who may draft policies presses "New draft" on a policy's page. For a document policy the form asks for the two dates, the body that adopted it, the note and the file, and nothing else. For a settings policy the form is filled with the values of the version in force today, or the newest accepted version if none is in force yet. The author changes what was decided, enters the two dates, the body that adopted it and the note, optionally attaches the file, and saves. Every setting of the policy must have a value, blank where the setting allows blank. Each value is checked with the setting's own check, and checks that involve several settings run on the whole draft (see "Checks on a draft"). A policy has at most one draft at a time.
2. **Accepted or rejected.** Someone who may review policies and is not the author opens the draft and accepts it or rejects it. A rejection needs a reason. Accepting sets "reviewed and accepted" to today and records the reviewer. The author may also withdraw their own draft, with a reason, before it is reviewed.
3. **In effect.** An accepted version is in effect from its "in effect from" date. Before that date it can be withdrawn by someone who may draft policies, with a reason, for example when the body that adopted it reverses its decision. From that date on it cannot be withdrawn.

Nothing is deleted. Rejected and withdrawn versions stay in the list with their reasons.

A draft whose "in effect from" date has passed by the time it is reviewed cannot be accepted; the reviewer rejects it and the author enters a new draft with a later date. Two accepted versions of one policy may not have the same "in effect from" date; accepting the second is refused with a message naming the first.

## Which version is in force

For a date D, the version of a policy in force is the accepted, not withdrawn, version with the latest "in effect from" on or before D. `PolicySettings::get($key, $on)` keeps its signature and reads the value from that version. Register, the leavers job and anything else that reads a setting by date therefore keep working without changes.

If no version is in force on D, or the version in force has no value for the key (possible only for versions made by the migration below), `get` throws `MissingPolicySetting` with the policy, the key and the date, as it does today. A missing setting never falls back to a default.

The work-hours periods are the exception: they read the version they stored, described next.

## Work-hours periods

A new table, `wh_periods`, holds one row per period: `starts_on`, `ends_on`, `policy_version_id` and timestamps. A period is never changed or withdrawn. Periods follow each other without gaps; a new period starts the day after the previous one ends.

**Minting.** When a period is minted, BMS finds the version of the Work Contributions Policy in force on the period's start date, stores its id, and fixes the end date from that version's `wh.period_months`. Minting happens in two places, so that a period exists even if the scheduler has not run:

1. A nightly job mints every period whose start date has arrived.
2. Whenever BMS looks up a period for a date on or before today and finds none, it mints the missing periods first. Going forward it mints in order from the last stored period; going back (an old period key, or `previous()` on the earliest period) it mints backwards from the first stored period. Every lookup that works today keeps working.

Two requests can try to mint the same period at once, for example two residents opening My hours on the first morning of a period. `starts_on` is unique, and minting runs inside a transaction that first takes a lock on the Work Contributions Policy's row in `policies`, then checks again whether the period exists. The second request waits and finds the period already stored, so only one set of audit entries is written.

Going back, each earlier period is worked out from the version in force on the day before the later period starts, using that version's pattern. The date rule for pattern changes (see "Checks on a draft") guarantees that the boundaries meet.

**No periods before the first version.** A period is minted only if a version of the Work Contributions Policy is in force on its start date. If the first version takes effect on 1 January 2016, the first period starts that day, and nothing in 2015 or earlier is minted. Since the first version must take effect on the first day of a period, the earliest period always starts exactly on that version's date. For dates before it there is no period: `previous()` on the earliest period returns null, so the period pages show no "previous" link and the carry-over finds nothing to carry; an older period key answers 404; and recording hours for a date before the first period is refused with a message saying no Work Contributions Policy was in force then.

Minting is not done by a person: `wh_periods` has no author column, and the audit entries show BMS as the actor, as they do for the nightly leavers job, even when a resident's page view caused the minting. If no version is in force on a start date, minting stops with the usual missing-setting message and nothing is stored.

**Reading the rules.** `WorkHoursRules::forPeriod` reads the settings of the period's stored version. A period whose start date is still in the future is not stored; when a page needs one (My hours shows the next period), BMS uses the version that will be in force on its start date, as far as is known today, and marks the period as not started.

**Showing the version.** The period page names the version it runs under, for example "Work Contributions Policy, version 3, in effect from 1 July 2027", with a link to that version.

**The code.** All period lookups go through `PeriodCalendar` and `WorkHoursRules::forPeriod`. `PeriodCalendar` keeps the signatures of `containing`, `next` and `fromKey`; `previous` may now return null. Its callers (the controllers, `RecordingWindow`, `CarryOver`, `DoubleCheck`, `RecordEntry`, the seeder) change only in how it is built, and the callers of `previous` handle null. `Period` gains an optional id and version id.

## Checks on a draft

Each setting keeps its own check, run with the draft's "in effect from" date. Two checks need several settings or the history, and run on the whole draft:

1. **The period pattern.** `wh.period_months` must divide 12, and `wh.period_starts` must be distinct months spaced evenly by that length (6 with `1,7`; 3 with `1,4,7,10`; 12 with `1`). Both are in the same draft, so they can no longer be saved out of step, and `PeriodSettingsMismatch` goes.
2. **The date of a pattern change.** If the draft's period pattern differs from that of the version in force on its "in effect from" date, that date must be the first day of a period under both the old and the new pattern, and later than the start of the latest stored period. Changing from six months (`1,7`) to three months (`1,4,7,10`) from 1 July passes; from 1 April it is refused, because 1 April falls inside a six-month period. The same rule is checked again on accepting, since periods may have been minted in between. Whatever the pattern, a draft of the Work Contributions Policy may not start on or before the start of the latest stored period, since that period already runs under the version in force then: "A period starting on {date} already uses the version in force then. Choose a start date after {date}." This too is checked on draft and again on accept.

A draft whose pattern is unchanged may take effect on any date. Its settings reach the first period that starts on or after that date.

3. **The first version.** The first version of the Work Contributions Policy must take effect on the first day of a period under its own pattern, so that the first period has a start to mint from.

## The Policies pages

The Admin menu entry "Policy settings" becomes "Policies". It is shown to everyone who may see policies; whoever may review policies must also be able to see them, or they could not reach the drafts.

**`/policies`** lists the settings policies of the modules that are switched on, then the document policies, each with title, description, the version in force with its "in effect from" date, an accepted version waiting to take effect, and an open draft if there is one. Someone who may draft policies sees "New policy", which asks for a title and a description and creates a document policy with no versions; its first version is entered as a draft like any other.

**`/policies/{key}`** shows the policy's title and description (with an "Edit" fold for those who may draft policies), the "New draft" button for them, and the list of versions, newest first: number, status, the three dates, author, reviewer, note, the reason for a rejection or withdrawal, and a link to the file. Each version of a settings policy opens to show all its setting values, grouped and labelled as on today's settings page, with each setting's help text.

**A draft's page** shows its values and, to someone who may review policies and is not the author, "Accept" and "Reject" buttons. The author sees "Withdraw draft". Cards and fold-outs follow the rest of the app: collapsed when the page opens, and opened and scrolled to after a form round trip.

**The file.** One file per version, PDF only, up to 20 MB, stored on the `local` disk under `policies/{key}/version-{number}.pdf`, as the job board stores its photos. It is downloaded through a route that checks the right to see policies, never from a public URL. The file is chosen with the draft and cannot be changed afterwards.

## Moving today's settings into versions

A migration turns the existing lines in `policy_settings` into versions. For each policy, and for every date on which one of its not-withdrawn lines starts, it writes an accepted version holding the value of every setting of that policy in force on that date. Settings with no line yet on that date are left out of that version. Each such version has "adopted on" and "in effect from" equal to that date, "adopted by" set to "Taken over from the old settings", "reviewed and accepted" equal to the day the migration runs, the author of the earliest of those lines as its author, no reviewer, and a note made of the decision texts of the lines that start on that date. Their numbers follow the dates. The migration copies what is there and does not apply the checks on a draft: it must give the same values on every date as today, including dates before the first line, which throw `MissingPolicySetting` now and will afterwards.

The `policy_settings` table is left in place and no longer read or written, since we never delete. The old Policy settings page and its routes go.

Production has no lines yet, and staging is rebuilt from the seeders, so the migration matters mainly for local copies. Staging and the local seed get their policies from the seeders instead: one accepted version of the Work Contributions Policy and one of the BMS Application Policy, both in effect from 1 July 2016, the first day of a period. (The old seed lines started on 19 November 2016, which is not the first day of a period.) Production starts empty, and the first versions are entered and reviewed before go-live, which `docs/hosting.md` will say.

## Signing a policy

**Who owes a signature.** For a policy with `everyone`, every current resident and every carer owes one. For `invoice_recipients`, the person who receives a household's bills (the occupant marked `receives_bills`) owes one for that household; someone receiving bills for two households owes two. A policy with `nobody` is never signed.

**For which version.** A signature counts for the version it names. When a new version takes effect, the signatures of the old one no longer count and everyone who owes one owes it again for the new version. Until the new version takes effect, the old signature still counts. A person who starts to owe a signature (moves in, becomes the bill recipient) owes it for the version in force.

**Recording it.** Until residents can sign for themselves when they log in (#73), an officer with the right to record signatures enters a paper signature on the household's page: which version, who signed and on which date. The version list offers only accepted versions. The household page shows, for each policy the household owes, whether the current version is signed, and a report of everyone who still owes a signature is left to #73.

**The electricity agreement.** It becomes a document policy, "Electricity Agreement", with `invoice_recipients`, until the electricity module is built and declares it as its settings policy. Today's `electricity_agreements` rows hold a free-text version ("v3") and the signer. A migration creates one accepted version of the new policy per distinct version text, in the order the texts were first signed, each in effect from its earliest signing date, and turns every agreement row into a signature of its version. These migrated versions have no file, which the migration is allowed to skip. The "info pack given on" date is not part of a signature; it stays on the `electricity_agreements` row, which is otherwise no longer written (builder's call). The household page reads signatures from now on.

## Switching modules off

A settings policy belongs to a module. While a module is switched off, its policy is not listed, its pages answer 404, and posts to it are refused, as with every other part of a switched-off module. The BMS Application Policy belongs to Core and is always shown, and so are document policies, which belong to no module.

## Adding a setting later

A release that defines a new setting must also decide its value for the versions that exist. It does that with a migration that adds the value to the version in force and to any accepted version waiting to take effect, with a note saying so. Older versions are left without it, and a read of the setting on an older date throws `MissingPolicySetting`, which is the honest answer. This is the one case where code writes into an accepted version, and only by adding a value that did not exist.

## Tests

The tests that matter most:

- A policy marked `invoice_recipients` is owed by each household's bill recipient, one marked `everyone` by every current resident and carer, and `nobody` by no one; a new version, once in effect, is owed again, and before that the old signature still counts.
- The migration turns every electricity agreement into a signature of a version of the Electricity Agreement, and each household shows the same signed state as before.
- A document policy can be created, its draft needs a PDF and holds no settings, and it goes through the same review; a settings policy cannot be created from the page.
- A draft holds every setting of its policy; a missing value, a value failing its check, and a mismatched period pattern are refused.
- The author cannot accept or reject their own draft; someone without the right to review cannot either; a rejection needs a reason; accepting sets the date and the reviewer.
- A saved version's values, dates, note and file cannot be changed.
- An accepted version can be withdrawn before its "in effect from" date and not after; two accepted versions with the same date are refused.
- A draft with an "in effect from" date before today is refused when saved, and cannot be accepted once its date has passed. The migration and the seeders are not bound by this.
- `PolicySettings::get` returns the value from the version in force on the date, and throws when none is.
- A period minted on its start date stores the version in force then; a version that takes effect in the middle of the period is not used by it and is used by the next.
- Withdrawing or adding a version after a period was minted changes nothing about that period: its hours owed and bill stay the same.
- Changing from six to three months leaves the six-month periods and starts three-month periods at the next boundary; a pattern change dated inside a period is refused.
- Looking up dates ahead of and before the stored periods mints the missing ones, in order, and never mints a period that starts before the first version takes effect: `previous()` on the earliest period is null, an older key answers 404, and recording hours before it is refused.
- The migration turns a set of dated lines into versions that give the same values on every date, and the hours owed for every seeded past period are the same as before.
- The file is PDF only, at most 20 MB, and is only downloadable with the right to see policies.
- Two requests minting the same period at once store it once and write one set of audit entries.
- A switched-off module's policy is hidden and its routes answer 404.

## Left to the builder

Retiring a document policy that no longer applies is not part of this design; its versions can be withdrawn before they take effect, as for any policy. The names of classes and routes beyond those given here, the nightly job's time, the page layout within the existing style, and how a version's settings are grouped on its page.
