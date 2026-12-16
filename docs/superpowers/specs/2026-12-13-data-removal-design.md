# Removing a person's data

Where this stands (16 December 2026): Built. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

Issue: #76. Related: #94 (the NA Roll items the Act requires).

## What is this for?

A person can ask Bend to remove the data BMS holds about them, in the spirit of the GDPR's right to erasure and of the Australian Privacy Act, whose principle APP 11.2 asks an organisation to destroy or de-identify personal information once it no longer needs it. BMS must be able to carry that out, and we build it now because every module added later stores personal data somewhere; adding removal afterwards means finding all of those places again.

Removal is not a delete. Bend still needs its history to add up: who lived in which household, how many hours a household did, which version of a policy was signed. So BMS **de-identifies** the person. Their contact record stays, every personal detail on it is wiped, and it shows from then on as "Removed person 123". Everything that points at the record (occupancies, ownerships, hours, signatures, memberships) stays and keeps pointing at it, so totals and past periods do not change.

## Who is affected, and how?

What may be removed, and when, depends on who the person is to Bend. A person can be several of these at once; each part of their data follows the strictest rule that applies to it.

1. **People on the NA Roll** (lot owners and tenants). Section 166 of the *Community Land Management Act 2021* requires Bend to keep a roll with their name, address for service, email (if given), agent, tenancy details and certain notices (#94 adds the items BMS lacks). This **roll data** is kept while the person is on the roll and for a keeping period after they leave it. Everything else about them is wiped when the removal is confirmed. The roll data is wiped by the nightly job once the keeping period has passed.
2. **Residents who are not on the roll** (family members, house-sitters and other members of a household). They are de-identified once all their bills are settled (see "Open bills" below).
3. **Other associates** (carers who do not live at Bend, an organisation's contact person, someone with a log-in but no home). They are de-identified as soon as the removal is confirmed, once nothing blocks it.

### The keeping period

A new setting in the BMS Application Policy, `core.roll_keep_years`: "Years to keep a person's roll data after they leave the NA Roll". It follows rule 1: no default in code. In production it starts **empty** until Bend has checked the Act. While it is missing, a removal is still accepted and everything outside the roll is wiped, but the roll data waits, and the nightly job writes the usual "missing setting" message (`core.roll_keep_years` is not set) until a policy version sets it. The made-up seed sets it to 7.

"Leaves the roll" means: the last ownership has `owned_to` set and that date has passed, and the last tenancy (occupancy with a tenant role) has `moved_out` set and that date has passed. The keeping period counts from the later of the two.

## What gets wiped

| Data | Not on the roll | On the roll |
|---|---|---|
| First and last name, organisation name | wiped | kept until the keeping period ends |
| Email | wiped | kept until the keeping period ends (roll item if given) |
| Postal address (and the address for service from #94) | wiped | kept until the keeping period ends |
| Phone, mobile | wiped | wiped |
| Notes for staff | wiped | wiped |
| Log-in, password, open sessions, password links | ended and wiped | ended and wiped |
| Access-group memberships | withdrawn | withdrawn |
| Files that show the person (paper sheet scans, board-job claim photos) | file deleted, record kept, marked "removed with personal data" | the same |
| Personal text in the audit trail (see below) | wiped | phones, notes and IP addresses wiped at once; names, emails and address together with the roll data |

When a field is wiped, it is set to null, except the name, which becomes "Removed person" with the contact's number. An organisation's name becomes "Removed organisation", so past periods still treat it as an organisation. The contact gets `removed_at` and a link to its removal request.

*Our call:* a removed contact disappears from every **picker and search** (choosing a member, a carer, a worker; the contacts list and its search), except an officer's list of removals. In **history** (a household's past residents, hours reports, signature lists, past periods, the audit trail) it stays and shows as "Removed person 123", so per-person breakdowns still add up.

Sessions and `password_reset_tokens` are cleared too. `ip_blocks` rows stay as they are, address included, and stay in force (Carsten's call): once the sessions are gone and the trail's IP slots tied to the person are wiped, including the addresses of failed log-ins for their email, nothing links a blocked address to them, and a block set off by wrong passwords against their account may still be holding an attacker back. Nightly backups keep the old data for `backup_keep_days` (30 days); the removal page says so, and nothing else is done about backups.

## What stops a removal, and how to get past it

When someone prepares a removal, BMS lists every blocker, each with the way through. Confirming is only possible once none is left.

| Blocker | Way through |
|---|---|
| Lives in a household now (an occupancy without `moved_out`) | Move them out first. BMS does not de-identify someone it still shows as living somewhere. |
| Receives the bills for a household | Choose another bill recipient for that household. |
| Carer for someone (a current carer link) | Hand the care on to another carer, or end the link. |
| Convenor of a focus group or team | Choose another convenor. |
| The only system admin | Make someone else a system admin (the existing last-system-admin guard). |
| Receives a lot's invoice now (`lot_owners.receives_invoice`) | Choose another owner of that lot to receive it. |

These do **not** block, and stay linked to "Removed person 123": signatures, hours entries, exemptions, past occupancies and ownerships, final accounts, board jobs, group memberships that have ended, policy versions they drafted or reviewed.

### In what order does it happen?

*Our call:* at confirmation, everything that may go at once is wiped straight away: phones, notes, log-in, memberships, files, and, for someone who is neither on the roll nor waiting for bills, the rest too. What has to wait (the name, email and address) waits for whichever comes last: Finance Team's statement that the bills are settled, and the end of the roll keeping period. The two waits run side by side; the request shows each one, and its state is `waiting` until both are done. The nightly job finishes it.

### Open bills

BMS does not record payments: bills are sent to MYOB as CSV files until Xero arrives in M3, so BMS cannot see whether a bill is paid. So "all bills settled" is a statement someone with a finance ability makes:

- *Our call:* "someone with bills" is anyone who has ever been a bill recipient: an occupancy with `receives_bills`, or a lot ownership with `receives_invoice`. Being the **current** invoice recipient of a lot is a blocker (choose another owner to receive the invoice); having been one waits for the statement. Anyone else needs no statement.
- A removal request of someone with bills waits until someone with the new ability `confirm-bills-settled` (Finance Team) records "All of this person's bills are paid or written off in the accounts", with a note. That statement is audited.
- Work hours of a period that is still running, or a final account that is not done, keep the request waiting even after that statement: the nightly job checks again when the period closes or the account is done, and Finance Team is asked to confirm again.

A write-off itself happens in the accounting system, not in BMS. When Xero arrives (M3), this statement can be replaced by reading the payment status.

## Who asks, and who carries it out

- **Anyone may ask.** The person themselves, on My details ("Ask Bend to remove my data"); a carer for the person they care for; or someone with `remove-personal-data` who records a request made by email or on paper, with how it came in.
- **Two people carry it out.** Someone with the new ability `remove-personal-data` (ticked for the Admin Team) prepares it: BMS shows the blockers, what will be wiped now, and what will wait. A **second, different person** with the same ability confirms it. The person who prepared it can never confirm it, as with policy versions; a system admin is no exception to this person rule.
- **Ending the log-in.** Rule 8 says only a system admin sets the log-in flag, and the leavers job is the one exception. A confirmed removal is a second exception: BMS ends the person's log-in and withdraws their access-group memberships itself (through `AuditTrail::asSystem`), audited as done by BMS for removal request #N. Two people have already agreed, so neither needs to be a system admin. CLAUDE.md's rule 8 and the access-groups design get this exception added. The last-system-admin guard still applies, which is why "the only system admin" is a blocker.
- A request can be withdrawn with a reason before it is confirmed (the person changed their mind, or asked by mistake). After confirmation nothing can be undone.

### The request record

A new table, `removal_requests`, in Core: the contact it is about (by number), when and how it was asked (`on_page`, `email`, `paper`), who asked (the person, their carer, or an officer), who prepared it and when, who confirmed it and when, its state (`asked`, `prepared`, `waiting`, `done`, `withdrawn`), when Finance Team's statement was made and by whom, when the roll keeping period ends, and the dates each part was wiped. It holds no name, email or other personal text, so it never needs wiping itself. Its audit entries say "a person's data was removed on request #12", never who.

## How does the audit trail keep working?

Today an audit entry holds personal text in four places: the summary ("Jane Smith was removed from Residents"), the before and after values (an old and new email), the actor's name and email, and the IP address. All of them are inside the entry's fingerprint, so wiping a single letter breaks the chain from that entry on. We keep the chain and still wipe the text.

**Personal values move into a side table.** A new table, `audit_personal`, holds each piece of personal text of an entry: entry id, a key (`actor_name`, `actor_email`, `ip`, a summary placeholder, or a before/after field), the contact it belongs to, the value, and a random salt. The entry itself keeps only a placeholder:

- the summary is stored as `{p1} was removed from Residents`, with `p1` in `audit_personal`;
- a personal before/after value is stored as `{p2}`;
- `actor_name`, `actor_email` and `ip` are stored as placeholders the same way.

**The fingerprint covers a salted hash of each value**, not the value: `sha256(salt . value)`, kept in the side table row as `digest`. The chain check recomputes each entry's fingerprint from the entry and the digests, so it does not need the values at all. While a value is there, the check also confirms that `sha256(salt . value)` still equals its digest, which catches tampering with the side table.

**Wiping** sets `value` and `salt` to null and keeps the digest. The chain still checks. Without the salt, nobody can guess the value from the digest, even for short values like a first name. The audit trail page shows "Removed person 123" where a wiped value was.

**The trail still shows names as they were at the time** (the earlier decision for renames): the side table keeps the value written then, not the contact's current name, until the person is removed.

**Which values are personal** is decided by the writer: `AuditTrail::record` gets the people an entry names, and `RecordsAudit` marks the model fields that are personal (each module declares them, see below). Everything else stays in the entry as today.

**Entries written before this change** keep their personal text inside the fingerprint and cannot be wiped without breaking the chain. Production starts empty (it gets `migrate:fresh` before go-live) and staging is rebuilt by its seeders, so this only matters for local databases. The migration adds the new structure; it does not convert old entries.

## What about #94?

*Our call:* this is built now, against today's columns: the roll data is the name, email, postal address, ownerships and tenancies (occupancies with a tenant role). When #94 adds the address for service, agents, tenancy details and notices, it adds them to the Register module's declaration as roll data. A person who is someone else's agent on the roll is then roll data too, kept for the keeping period.

## Every module declares its personal data

So a new module cannot forget, each module declares, next to its abilities, where it keeps personal data:

- the contact references in its tables (`occupancies.contact_id`, `wh_entries.worker_contact_id`, …), each marked as "kept, pointing at the de-identified contact" or "blocks removal while current" with the blocker's message and way through;
- the personal fields of its models, for the audit side table;
- its files that show people, and how to delete them;
- its blockers, as a check that returns a list of blockers for a contact.

A test walks every table and fails if a column that points at `contacts` (a foreign key, or a column named `*contact_id` or `*_by`) is not declared by some module. The removal itself runs every module's declaration, so Core never names a module's tables.

## Screens

- **My details:** "Ask Bend to remove my data", with a short explanation of what happens (roll data kept, bills first) and a confirmation. A carer sees it on the page of the person they care for.
- **The contact's page**, for someone with `remove-personal-data`: a folded "Remove this person's data" section with the request's state, the blockers and their ways through, what will be wiped now and what waits, and the Prepare / Confirm buttons.
- **Admin ▾ → Removals:** the list of requests and their states, without names once a person is removed.
- **Finance Team:** the requests waiting for bills, with the "all bills settled" statement.

## Free text other people typed

Officers type free text that can name a person: withdrawal reasons, lot notes, board-job details and check notes, paper-sheet difference reasons, and reasons that end up inside audit summaries ("switched off Jane's log-in: moved to Perth"). BMS cannot tell whom such text is about, so removal does not touch it. Instead, every reason and note field gets a short hint under it: "Don't name people here; it stays after they leave." The goals below are limited accordingly.

## Goals

- A person can ask, and two officers can carry it out, without anyone touching the database.
- After removal, no field BMS knows to be personal (records, lists, audit trail, files) shows who the person was, except roll data still inside its keeping period. Free text that other people typed is not searched (see above).
- Every total, period and report still adds up after a removal.
- The audit chain still checks after any number of removals.
- A new module cannot store personal data that removal misses.

## Non-goals

- Deleting the backups or the mail server's copies of sent mail.
- Removing data from MYOB or Xero.
- Exporting a person's data to them (a right of access, a separate issue if Bend wants it).
- Writing off bills in BMS.

## Anti-goals

- A removal that breaks the audit chain, changes a past period's numbers, or can be undone.
- One person removing someone alone.
- Wiping roll data the Act requires Bend to keep.

## Approaches we considered for the audit trail

1. **Side table with salted digests (chosen).** Personal text lives outside the entry; the fingerprint covers a salted hash. Wiping keeps the chain. The cost is a change to how every entry is written and shown, and to the chain check.
2. **Encrypt each person's text with a key of their own, and throw the key away on removal** (often called crypto-shredding). The fingerprint covers the encrypted text, which stays. It needs a key store, and the keys sit in the same database as the data, so it protects no better than option 1 and is harder to get right.
3. **Rewrite the entries and compute the chain again from the first changed entry,** with an entry saying so. Simple, but then any change can be hidden by "re-chaining", and the trail is no longer evidence that nothing was altered.

## Decisions made with Carsten

- De-identify and keep history; never delete outright.
- Roll data (s166) is kept while on the roll and for `core.roll_keep_years` after; the setting starts empty in production and is 7 in the made-up seed.
- Residents not on the roll are de-identified once their bills are paid or written off.
- A second, different person confirms every removal.
- The blockers and ways through listed above.
- A confirmed removal ends the log-in as BMS, a second exception to rule 8.
- Free text other people typed is out of scope; reason and note fields get a hint not to name people.

## Left to the builder

- The exact names of the new abilities, columns and states, within the meanings above.
- How the side table is indexed and how the audit trail page joins it.
- The wording of screens and messages, following the existing pages.
- Whether `removed_at` on contacts or the request's state is the source of truth for "is removed", as long as both agree.
