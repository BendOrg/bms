# Access groups: who may do what in BMS

Where this stands (16 December 2026): Built. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

Status: design, 2026-12-13. Replaces the ten fixed access levels.

## What problem does this solve?

Today every log-in has exactly one access level (Treasurer, Secretary, Bookkeeper, Convenor, Neighbour, House-sitter, Auditor, Former resident, or None for no log-in). Each module defines its abilities in code, such as `edit-register`, `view-wh-reports` or `review-policies`, and each ability names the levels that may use it, written straight into the code. About twenty-five other places check a level directly, most of them to stop the auditor from changing anything.

This means that every change to who may do what is a code change and a release. A person can only hold one level, so the treasurer who also convenes a focus group has to pick one. And the levels carry Bend's committee titles, which change more often than the software does.

We want the code to ask only one kind of question ("may this person do X?"), and the answer to come from configuration that a system admin keeps in BMS. Bend's people then decide who does what, and the developers decide only what can be done.

## How does the model look?

There are three parts, and a flag on the log-in.

1. **Abilities** are defined in code by each module, and they are fine-grained: one for each page or action that needs guarding, such as `edit-register`, `view-wh-reports`, `record-for-others`. Read and change are always separate abilities, so a group can be given reading without writing. Each ability has a key, a label, a one-line description, the module it belongs to, and whether it only reads or also changes something.
2. **Access groups** are kept in BMS by system admins: Finance Team, Admin Team, Residents, Auditors and so on. A system admin ticks the abilities each group has.
3. **Memberships.** A person joins one or more access groups and has every ability of every group they are in.

Next to this, every log-in is either a **user** or a **system admin**. A user can do exactly what their groups allow. A system admin passes every ability check. Everything a system admin does is audited like everyone else's work.

So the code is gated by abilities only. Configuring access means mapping abilities to groups and people to groups; nothing in the code names a group.

### Why "access group" and not "group" or "role"?

Both words are taken. `Group` in the Register is a Bend focus group or team, and work hours hangs tasks off it. "Role" already means a household role (owner, tenant, family), as in the setting `wh.roles_owing`. So the model is `AccessGroup` in the code, and the screens say "Access groups", which keeps them apart from the focus groups a resident sees in the Register. There is no layer of roles between abilities and groups: the user asked for abilities to be ticked on groups directly.

## What did we consider?

We looked at three ways of building it.

The first keeps the ten levels and moves the level-to-ability mapping from code into configuration. It is the smallest change, but it gives neither groups nor more than one group per person, which is the reason for the work. We dropped it.

The second uses the `spatie/laravel-permission` package, which is widely used and has roles (our groups) and permissions (our abilities) out of the box. But it deletes rows outright, keeps its own cache, and has no audit trail and no withdraw. We would have to wrap it to meet the rules that every change is audited (rule 2), that nothing is deleted (rule 3), and that every record is withdrawn rather than edited (rule 10), and the wrapping is close to the work of writing our own.

The third, which the user chose, is our own small model in Core. It is about three to four days of work including moving every level check over, and it follows the audit, withdraw and module-switch rules we already have.

## What does each part do?

### Abilities in code

Each module declares its abilities once, in its service provider, through a registry in Core (`AbilityRegistry`, next to `ModuleRegistry` and `PolicyRegistry`). The registry is what the admin page lists, grouped by module, and it replaces the `abilities` list that `ModuleDefinition` carries today for the module switch: the switch now asks the registry which abilities belong to an off module.

Some checks depend on the object as well as the person: "your own entry, or you have `withdraw-any-entry`", or "a convenor of this focus group". These stay as `Gate::define` rules in code. They are not tickable; they combine tickable abilities with facts about the object, and they ask for a tickable ability through the same check as everything else.

Rules about *people* rather than abilities stay in the services that enforce them today, and apply to system admins too. The reviewer of a policy draft must be someone other than its author; nobody changes their own log-in or memberships. A system admin passes every ability check, but none of these.

### The one central check

One `Gate::before` in Core answers every tickable ability in this order:

1. If the ability, tickable or object rule, belongs to a module that is switched off: no, for everyone, system admins included.
2. If it is an object rule: no opinion, so its `Gate::define` runs, for system admins too.
3. If the person is a system admin: yes.
4. If one of the person's current groups has the ability ticked: yes.
5. Otherwise: no.

So a system admin skips only the tickable checks. An object rule always checks its object: a system admin cannot withdraw an entry that is already withdrawn or check a board job they did themselves. Managing the tasks of a withdrawn focus group is different: as the Treasurer and Secretary could, holders of `manage-any-group-tasks` (and so system admins) may still settle a withdrawn group's tasks. Inside an object rule, "has `withdraw-any-entry`" is answered by the same check, so a system admin has it. The registry therefore knows two kinds of ability, tickable abilities and object rules, both with their module, and only tickable ones appear on the admin page.

A person's abilities are worked out once per request and kept for the rest of it.

### Log-in kind

`contacts.access_level` is replaced by `contacts.login`, with four values: `none` (no log-in), `user`, `system_admin` and `leaving_user`. Today's "Former resident" is renamed `leaving_user`, so that the name says what it is: a log-in that will soon be switched off. A leaving user signs in to their own pages only, as former residents do today, and is in no access groups. An organisation can still never have a log-in.

Only a system admin sets the log-in flag: giving someone a log-in, making them a system admin or a user, and ending a log-in. There are two exceptions. The nightly leavers job also sets `leaving_user` (see "Leaving users" below). And a confirmed removal of a person's data ends that person's log-in, which BMS does itself. Nobody can change their own log-in flag. BMS refuses to remove the last system admin, so nobody can lock everyone out.

### What if the system admins are locked out?

We considered a root log-in whose email and hashed password sit in the server's `.env`, and decided against it. It would be a second way in next to the normal log-in, outside the lock-outs, Turnstile and IP blocks; the audit trail would name "root" instead of a person; and its secret would sit in a file for years. It would also add nothing, because anyone who can edit `.env` already has SSH.

Instead the lock-out cases are covered like this:

1. A system admin who forgets their password uses "Forgot your password?" on the log-in page, like everyone else, and needs no other system admin and no SSH (see `2026-12-13-forgot-password-design.md`). If the only system admin has lost access to their mailbox, someone with SSH runs `bms:make-system-admin` (case 3) for another log-in.
2. A system admin is never treated as a leaver, and the last one cannot be removed.
3. If every system admin is gone for good, someone with SSH runs `php artisan bms:make-system-admin <email>`. It makes an existing, active log-in a system admin and writes an audit entry saying it was done from the server. It refuses an email with no log-in, an organisation, and a leaving user. `bms:first-login` stays for the very first system admin on an empty database.

Bend should keep at least two system admins. While there is only one, every system admin sees a warning at the top of the Admin pages: "BMS has only one system admin. Make a second one so that nobody is locked out."

### Access groups and memberships

An access group has a short key (such as `auditors`, used by settings and the CSV import), a name, a description, and can be withdrawn with a reason but never deleted. Ticking an ability on a group is a row; unticking it withdraws that row. Adding a person to a group is a row; removing them withdraws it. All of these use `RecordsAudit`, so the audit trail shows who gave which group which ability, and who added whom to which group, and when.

Only system admins create, rename or withdraw access groups and tick their abilities. Changes take effect straight away; there is no second-person review, because only system admins can make them and every one is audited.

Adding and removing members is itself an ability, `manage-group-members`, which a system admin can tick for a group such as Admin Team, so that the Admin Team can put a new resident into Residents without being system admins. Someone with this ability can fill any access group; the audit trail records every addition and removal. The notification work (#77) can later raise an alert when someone joins a group that holds a sensitive ability. Nobody can add themselves to a group or remove themselves from one.

### Own pages and log-ins without groups

Any log-in may sign in and read its own pages (My details) without holding an ability. Changing your own details needs `edit-my-details`, which every starter group has except Auditors, so the auditor still reads and never changes (CLAUDE.md rule 8). A user in no group can therefore sign in and read their own details, and nothing else. A leaving user keeps exactly the limits former residents have today, which stay in code (`FormerResidentLimits`, renamed to match): their own pages, and the confirmation they may still send.

### Inviting and ending log-ins

Inviting someone sets the log-in flag, so only a system admin can do it, and `manage-logins` goes away. The same holds for the CSV import: a row that creates a log-in needs a system admin, while rows without a log-in stay with whoever may add contacts today. A system admin picks the new log-in's access groups on the same form. Ending a log-in (flag `none`), or the leavers job making someone a leaving user, withdraws all their memberships in the same step.

The Admin Team can still onboard a new resident in two steps: a system admin gives the person a log-in, and the Admin Team, holding `manage-group-members`, puts them into Residents.

### Who "holds" an ability

When code needs a list of people rather than a yes or no, for example the task notifier emailing everyone who holds `review-tasks`, the list is the members of groups that have the ability ticked. System admins are not included because they hold everything; a system admin who wants those emails joins the group.

### Leaving users

The nightly job `register:leavers` sets `leaving_user` when a person's last connection to Bend has ended: they no longer live in a household, own a lot, or care for someone who does (today's `Connection` rule). This is the only change to the log-in flag that does not need a system admin. Becoming a leaving user withdraws all access-group memberships, and the log-in is switched off a set number of months later, as former residents are today.

Its two settings stay in the BMS Application Policy and are renamed to match. `core.former_resident_months` becomes `core.leaving_user_months`. `core.levels_not_leaving` becomes `core.groups_not_leaving`, a list of access-group keys, for example `auditors,bookkeepers`: people in any of those groups keep their log-in when they have no connection to Bend. System admins are never treated as leavers. A key in the setting that names no access group stops the job with a clear message, like any other bad setting.

## How do screens change?

**Admin ▾ → Access groups** lists the groups with their member counts. Anyone with `view-access-groups` sees it; system admins change it.

```
Access groups
Finance Team    3 members   Budgets, final accounts, work-hours reports …
Admin Team      2 members   Register, contacts, exemptions, group members …
Residents      54 members   Record own hours, job board, my details …
Auditors        1 member    Reads everything, changes nothing
[New access group]          (system admins only)
```

A group's page shows its abilities by module, each with its label, description and a "reads" or "changes" tag, ticked or not; system admins can tick and untick. Below that are its members, which anyone with `manage-group-members` can add to or remove from.

**A contact's log-in panel** shows the log-in kind and the person's access groups instead of a level. The invitation form and the "add many" CSV import ask for access groups (one or more keys in the CSV column, separated by spaces) instead of a level. The contacts list filters by access group instead of level.

## How do today's level checks move over?

Every direct check of a level becomes an ability. The auditor checks are most of them: today they stop anyone at the Auditor level from writing. They become write abilities that residents have and auditors do not, for example `record-own-hours`, `add-task`, `post-board-job`, `edit-my-details` and `mark-final-account`. `AuditorReadsOnly` goes away: an Auditors group is read-only because it holds only reading abilities.

The work-hours task notifier, which today emails everyone at the Secretary level, emails everyone who holds `review-tasks` instead. `bms:first-login` creates a system admin instead of a Treasurer or Secretary.

## What happens to existing data?

Production has no data yet: before go-live it gets `migrate:fresh` and `bms:first-login`. Staging and local copies are rebuilt by their seeders. So no migration converts levels into memberships.

The seeders create starter groups that reproduce today's mapping exactly, so every existing test that signs in "as the treasurer" means "as a member of Finance Team" and passes unchanged in meaning: Finance Team (Treasurer), Admin Team (Secretary), Bookkeepers, Convenors, Residents (Neighbour), House-sitters and Auditors. Work-hours billing in both currencies belongs to Finance Team. The seven made-up log-ins each join the matching group, and one of them is also a system admin. On production, `bms:first-login` offers to create the same starter groups when none exist, so the first system admin does not have to build them by hand.

## Goals, non-goals and anti-goals

The goal is that who may do what is configured in BMS by system admins, that a person can be in several groups, and that nothing in the code names a group.

Not in this work: automatic membership (for example, joining Residents by moving into a household; residents are added by hand, as levels are today); time-limited memberships; tying access groups to the Register's focus groups; a second-person review for access changes.

It would be a failure if a system admin could bypass the person rules (approve their own policy draft, change their own log-in), if a switched-off module's pages came back for anyone, or if any change to groups, abilities or memberships left no audit entry.

## Calls made in this design

The user decided: fine-grained abilities in code with no role layer; access groups configured in BMS; several groups per person; user or system admin on each log-in, with system admins passing every ability check; no root log-in in `.env`, recovery by `bms:make-system-admin` over SSH, and a warning while there is only one system admin; only a system admin sets the log-in flag, except `leaving_user`, which the leavers job sets; "Former resident" renamed `leaving_user`; work-hours billing in both currencies belongs to Finance Team; only system admins configure groups; membership managed through the `manage-group-members` ability, for any group, audited; our own model in Core.

These are the designer's calls, to correct if wrong: the names `AccessGroup` and "Access groups"; the `contacts.login` column with four values; system admins still bound by person rules and the module switch; the last system admin cannot be removed; the leaver settings become `core.leaving_user_months` and a list of group keys; starter groups reproduce today's mapping; no data migration because production has no data yet; ability keys keep today's kebab-case names; system admins skip tickable checks but never object rules; own pages need no ability, editing them needs `edit-my-details`; leaving users keep former residents' limits in code; `manage-logins` goes away; ending a log-in withdraws its memberships; "who holds an ability" lists group members only, never system admins.

## What is left to the builder

The full list of abilities, including the new write abilities that replace the auditor checks, and the starter groups' exact ticks, worked out from today's `Abilities`, `RegisterAbilities` and `WorkHoursAbilities` so that behaviour does not change. The order of moving modules over, the exact page layout within the existing card style, and the tests.
