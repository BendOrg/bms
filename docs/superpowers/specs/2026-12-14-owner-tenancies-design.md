# Owners manage the tenancies on their lot

Where this stands (16 December 2026): Built. The owner pages were widened by `2026-12-15-owners-manage-household-moves-design.md`. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

Status: draft for review, 14 December 2026. Builds on the NA Roll (#94, PR 98): it uses the address for service and the managing agent that work adds.

## Why we want it

A lot owner who rents out their lot signs the lease, chooses the agency and knows when a tenant arrives and leaves. Today none of that reaches BMS unless an officer enters it: moving a tenant in, moving them out and the managing agent all need `edit-register`, which only the Admin Team and the Finance Team hold. The officers become a bottleneck for every change of tenant, and the NA Roll (section 166 of the Community Land Management Act) is only as current as their inbox.

We also do not want tenants to enter the agent. The tenancy is the owner's arrangement, so the owner enters it.

So an owner can move a tenant in and out of a lot they own, and enter or change the tenancy's managing agent. Their change counts straight away; the Admin Team sees every such change on a list and checks it afterwards.

## Goals

- A current owner of a lot can, for that lot only:
  - move a tenant in, through a two-step wizard that starts with the tenant's email;
  - move a tenant out;
  - enter or change a tenant's managing agent;
  - withdraw any tenant stay on their lot that overlaps their ownership, with a reason.
- Each change takes effect at once, is audited, and appears on a list for the Admin Team to check.
- An owner learns as little as possible about people already in BMS.

## Non-goals

- Owners adding other roles (family, visitors, house-sitters, "other"). Those stay with officers.
- Owners changing who receives a household's bills, creating or ending households, or ending their own ownership.
- Owners acting on any lot they don't own today, or on a tenant's stay in another lot.
- Agents acting in BMS. An agent is free text on the record (#94); it has no log-in.
- Giving a new tenant a log-in. Only a system admin gives log-ins (CLAUDE.md rule 8).
- Emailing officers about each change. The notification system (#77) can add that later.

## Anti-goals

These would make the feature a failure even if it worked:

- An owner who can browse or search Bend's contacts.
- An owner who can change a person's details other than the ones they typed for a new tenant.
- An owner who ends a stay in someone else's household, which today's officer move-in can do when the person moving in lives elsewhere.
- A change by an owner that leaves no trace an officer can find.

## Constraints

- Code checks abilities only and never names an access group (rule 8).
- Every change is audited and nothing is deleted (rules 2, 3, 9, 10). Records are saved through model instances.
- Residents never see another person's data beyond what this design allows (the wizard's name and address for service).
- A missing setting stops with a clear message; nothing falls back to a default (rule 1). This applies to the work-hours role help the move-in already checks.
- `contacts.email` is not unique: contacts without a log-in may share an email. Emails are kept in lower case.

## Approaches

We considered three ways to build it, all resting on the same rule: an owner acts only on a lot they own today.

1. **Separate owner pages plus a new ability (chosen).** Owners get their own small pages. A new ability, `manage-own-tenancies`, is ticked for the Residents starter group, and code checks the ability and the ownership. The move-in and move-out rules move into one shared class used by the officers' pages and the owners' pages, so both follow the same rules and write the same audit entries. Owners never see officer controls, and the ability can be switched off for a group on the Access groups page.
2. **Open the officers' pages to owners.** The existing pages would accept "has `edit-register`, or owns this lot". It needs less new code, but every officer-only control (roles, receives bills, other households, moving someone out of another home) would need an "if officer" around it, and one missed check gives an owner an officer's power.
3. **Ownership alone, no ability.** Like the first, but every owner could do it automatically. The rule is the simplest, but it can't be switched off without a code change, and it breaks rule 8's "code checks abilities".

Carsten chose the first.

## What was decided

These come from the conversation and are not up to the builder:

1. An owner's change counts straight away; officers are told afterwards on a list.
2. Moving a tenant in is a two-step wizard. Step 1 asks for the tenant's email. Step 2 shows the details form:
   - if the email belongs to a person BMS knows, their **name and address for service** are shown, **read-only**;
   - otherwise a blank form creates a new contact.
3. Owners keep their lot's tenancy records accurate. They may make any change to the tenant stays on their lot (including withdrawing any of them and back-dating a move-in) as long as it is logged; the Admin Team watches the log and talks to the owner when something looks wrong.
4. The design is approach 1: separate owner pages and the ability `manage-own-tenancies`.

## How it works

### Who may act

A person may manage the tenancies on a lot when both are true:

- they hold `manage-own-tenancies` ("Move tenants in and out of a lot you own"), ticked for the Residents starter group;
- they are a current owner of that lot (ownership not withdrawn, `owned_from` on or before today, `owned_to` empty or after today, the same day rule as `WhoLivesWhere::ownersOf`).

Every current owner of the lot may act, not only the one who receives the invoice. An organisation that owns a lot acts through whoever holds its log-in, if it has one. A leaving user (`leaving_user` log-in) may not act. A system admin passes the ability check as everywhere else, but still has to own the lot to use the owner pages; officers use their own pages.

The check is one gate, `manage-tenancies-on`, taking the lot. Every owner route uses it.

### Where owners find it

Owners already see the lot page through "Where I live" (`see-lot`). For an owner who may manage tenancies, the lot page shows a "Move a tenant in" button and, under each current tenant stay, "Move out" and "Change managing agent". They lead to the owner pages under `/my-lots/{lot}/…`. Builder's call: the exact URLs.

### Moving a tenant in

Step 1, "Tenant's email": one field, required, a valid email.

On "Next", BMS looks for current people (not withdrawn, not removed, not waiting for removal, not organisations) with that email, case ignored:

- **None:** step 2 shows a blank form for a new person.
- **Exactly one:** step 2 shows their name and address for service (or "No address for service given"), read-only, with the words "Already in BMS". An audit entry records the look-up: "An owner of Lot 7 looked up a tenant by email (person #123)".
- **More than one, or the one found is an organisation, withdrawn, removed or waiting for removal:** the wizard stops with "We can't add this person here. Ask the Admin Team." It doesn't say which case applies. A refusal is also audited, so fishing shows up.

Step 2 always has:

- moving-in date, which may be any date in the past (owners often enter tenants late) or at most a year ahead, the same rule as the officers' form;
- expected end date, optional;
- managing agent, optional, free text up to 500 characters;
- household: the lot's current households; if there is only one, it is chosen and not shown.

Owner pages are offered only when the lot has at least one current household; with none, the lot page shows no "Move a tenant in" button (an officer creates the household first). With several, the owner picks freely among them. (My call.)

For a new person, step 2 also has first name and last name (required), and address for service (optional). The email from step 1 is carried over and shown, not editable; to change it the owner goes back to step 1.

The role is always tenant. An owner can't choose another. As on the officers' form, the work-hours role help and its setting check apply only while the work hours module is on. (My call.)

If the household has nobody receiving its bills, the new tenant takes the tick automatically, as with any move-in today; owners have no control over the tick.

The move-in is refused, with "Ask the Admin Team", when the known person:

- already lives in this household;
- lives in any other household as a home (a stay that is not a visit or house-sit), because moving in would mean ending that stay;
- is a current owner of this lot (an owner who rents to themselves is the officers' business).

A visit or house-sit elsewhere doesn't stop the move-in, matching today's rule that visits and house-sits are no reason to stop.

Creating a new person happens in a transaction that locks on the email, so two owners posting the same new email at the same moment create one contact, not two. A second owner who later enters that email finds exactly one person and sees them, as for any known person. (My call.)

Look-ups are throttled: at most 10 per owner per day, refusals included; the eleventh is refused with "Too many look-ups today. Try again tomorrow, or ask the Admin Team." The number is a security limit, kept in `config/bms.php` beside the log-in limits, not a policy setting. (My call.)

The step-1 result must not be trusted from the form. When step 2 is posted, BMS looks the email up again and re-checks everything, so a changed or forged post gets the same answers.

### Moving a tenant out

For a current tenant stay in one of the lot's households: moving-out date (on or after the moving-in date, at most today) and an optional note. This is the same rule as the officers' move-out, including raising a final account where one is due, and handing the bills tick on automatically when the tenant who leaves held it. Owners get no limit on how far back the date may go beyond the officers' rule (on or after the moving-in date). (My call.)

An owner can move out only tenants. Family, visitors and other roles are refused.

### Withdrawing a tenant stay

Owners are responsible for keeping accurate records of their lot and its tenants. So an owner can withdraw any tenant stay on their lot, with a required reason, whoever entered it and whether or not it has started or ended. Withdrawing is the ordinary withdrawal every register record has (reason, audited, never deleted): the stay disappears from the lot page, the roll and the bills. To correct a stay (a wrong person, date or household) the owner withdraws it and enters it again; records are withdrawn, never edited (rule 10).

The one limit is time: an owner can withdraw only stays that overlap their own ownership of the lot, so a new owner can't rewrite tenancies from before they owned it. (My call.) Stays of other roles stay out of reach, as everywhere in this design.

Every withdrawal appears on the officers' list. The Admin Team watches that list and talks to the owner if anything looks wrong. (Decided by Carsten: owners may make any change to the tenancies on their lot as long as it is logged.)

A future tenant stay is listed on the lot page with "Withdraw" and "Change managing agent". It has no "Move out" until its moving-in date has passed, because a move-out can't be dated after today.

### Changing the managing agent

For a current tenant stay on the lot: free text up to 500 characters, empty to clear. The same targeted, audited update as the officers' change (#94). Ended and withdrawn stays are refused.

### The shared class

The move-in and move-out rules that today live in `OccupancyController` move into one class in the Register module (builder's call on the name, for example `Moves`). The officers' controller and the owners' controller both call it. The owners' controller passes a flag, or calls separate methods, so that:

- the role is fixed to tenant;
- moving out of other homes is never offered or done;
- the person's details are never changed when the person is known.

The officers' behaviour must not change; their existing tests are the guard.

### The officers' list

Admin ▾ → "Changes by owners", for holders of `edit-register`, lists each change an owner made: when, which lot, which owner, what (moved in, moved out, withdrew a stay, changed managing agent, looked up an email, refused a look-up), and the tenant. Each row has a "Checked" button. The Admin fold-out shows the count of unchecked rows as a badge, like the blocked-address badge.

Each change writes one row in a new table, `owner_changes` (`RecordsAudit`): lot, owner (contact), kind, the occupancy it concerns (nullable), the person it concerns (nullable), created at, and `checked_by` / `checked_at`. A refused look-up stores neither a person nor the email typed, since that may be anybody's; officers see which owner refused how often and when, which together with the throttle is enough to spot fishing. (My call.) Marking a row checked is a targeted, audited update of those two columns, set once and never cleared; we rule this an exception to "withdrawn, never edited" in the same way as receives-invoice. Rows are never deleted.

A new contact created by an owner is an ordinary contact. If the person turns out to be known under another email, an officer handles it as they would any duplicate today.

### Data removal (#76)

The new table points at contacts (the owner and the tenant), so its columns must be declared in the module's personal-data declaration (the test that fails on undeclared columns will insist). The rows are history: after a removal they show "Removed person N", like other history.

## Left to the builder

- URLs and controller names for the owner pages, and the shared class's name and shape.
- Where the wizard keeps the email between steps (a hidden field is fine, since step 2 re-checks everything).
- The exact wording of buttons and messages, within the voice of the existing register pages.
- The audit summaries, as long as they never contain a name, email or address (use the personal slots, as the rest of the register does).
- Tests, written first, covering at least: the gate (owner, former owner, non-owner, leaving user, without the ability); each wizard branch (none, one, several, organisation, removed, waiting); the refusals (lives elsewhere, already here, is an owner); a forged step-2 post; owners can't choose a role; move-out of a non-tenant refused; the managing-agent change; withdrawing a stay (started, ended, entered by someone else) and the refusal for one before the owner's ownership; a back-dated move-in; the officers' list and badge; the officers' existing move-in and move-out tests unchanged.
