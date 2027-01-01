# Contacts: one record for every person and organisation

Where this stands (16 December 2026): Built. Who may do what changed later to access groups (`2026-12-13-access-groups-design.md`). This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

Status: design, waiting for approval. Replaces the separate log-ins list, the register's people and the organisations table.

Today the Secretary keeps two lists of the same people. The log-ins page holds a name, an email, a password and an access level. The register holds the same person again with their first and last name, email, phone, address and birthdate, and links to the log-in if there is one. An organisation that owns a lot is a third kind of record again: a name and a pointer to one register person. Keeping the two lists in step is work, the email exists twice and has to be kept the same by hand, and it is hard to explain to anyone which list a change belongs in.

We replace all three with one **contact**. A contact is a person, or an organisation reached through a person. It is what people log in with, and it is what lot owners, residents, carers, group members and work-hours entries point to. Because every log-in at Bend belongs to someone who owns or rents a lot, nothing is lost by making the log-in a property of the contact.

## What does a contact hold?

A contact has these fields:

| Field | Required | Notes |
|---|---|---|
| Organisation name | no | Set only when the contact stands for an organisation, for example BENCH. |
| First name | yes | For an organisation, the person we write to. |
| Last name | yes | As above. |
| Birthdate | no | Decides when a person starts and stops owing work hours. |
| Email | only for a log-in | Children and others without email are contacts too. |
| Address | no | Postal address. |
| Phone | no | |
| Mobile | no | |
| Log-in level | yes | One of the access levels, or "none". |
| Notes | no | As the register has today; staff only. |

A contact with log-in level "none" has no password and cannot sign in. Setting any other level needs an email, and that email must not belong to another contact with a log-in. Two contacts without a log-in may share an email, which is what lets one person be both themselves and an organisation's contact (see below).

Contacts are never deleted. A contact entered by mistake is withdrawn with a reason, as every other record is.

## Which log-in levels are there?

The eight levels stay as they are: Treasurer, Bookkeeper, Secretary, Convenor, Neighbour, House-sitter, Auditor and SAPPHS keeper. We add two:

1. **None**: the contact has no log-in. Every new contact starts here unless the Secretary or Treasurer gives it a level.
2. **Former resident**: a read-only log-in for someone who has left Bend. It sees only that person's own details, their own work hours and (once billing exists) their own bills. It sees no register, no group, no task list, no job board, no budget and no report.

The existing rules hold: nobody changes their own level, and the Auditor reads and never changes anything.

## Who can change what?

People change their own name, date of birth, email, phone, mobile and address directly, on their "My details" page. Every change goes into the audit trail. A change of email on a contact with a log-in also changes the address they sign in with, so the old address is told about it, as today.

The Secretary and Treasurer change everything else: organisation name, log-in level and notes, and every field of a contact without a log-in. We first kept names and birthdates with them too, because a birthdate changes what a person owes in work hours, but people need to correct their own, so they now can; every change is in the audit trail, where the Secretary can see it.

This replaces the change requests the register has today, where a resident asked the Secretary to make a change for them. That feature goes. A resident who finds where they live wrong asks the Secretary in person or by email.

## Carers and parents

A contact can have any number of **carers/parents**: other contacts who look after them. The usual case is a child with two parents, but it also covers a grandparent, or a support worker for an adult who needs help with their affairs. A carer does not have to live in the same household, or at Bend at all; they only need to be a contact.

A carer can change the same details for the person they look after as that person could change for themselves: name, date of birth, email, phone, mobile and address. Their own "My details" page lists the people they look after, with a link to each. A carer changes the email only of someone without a log-in, because a log-in's email is where its password links go (our call).

Some residents never use the system themselves. A tenant may have no email and no log-in, with a carer who lives off Bend and manages their affairs. So a carer acts for the person they look after wherever that person could act for themselves:

1. They see the person's work hours on "My hours", where they can switch between their own hours and those of each person they look after.
2. They record hours that count for that person.
3. They receive the emails meant for that person when the person has no email of their own, and later their bills. When there are several carers with an email, each of them gets a copy.

The carer signs in as themselves, with their own log-in, and every change they make is recorded in the audit trail under their name. A carer who lives off Bend keeps their log-in while they look after someone who is still connected (see "What happens when someone leaves?" below), and has the level the Secretary gives them, usually Neighbour (our call).

The Secretary and Treasurer add and end carer links. A link is dated like an ownership or a stay: it runs from a start date to an end date, and only a current link gives a carer any rights. A link entered by mistake is withdrawn with a reason instead (our call). The links replace today's single `carer_person_id` on a person; anything that used it (who may see a person's details, children listed under their carer in the work-hours overview, hours credited to someone you care for) uses the new links instead. In the work-hours overview a child is listed in the household they live in, as their stay says, and any current carer may record hours that count for them (our call).

## Organisations that own lots

When an organisation owns a lot, the owner is a contact whose organisation name is set. Its first name, last name and email are the person we write to, and where invoices go: "BENCH, attention Jane Smith". If BENCH appoints a new contact person, the Secretary changes the names and email on that contact; the lot ownership does not change.

The person behind an organisation usually has their own contact too. Jane, who lives on lot 12 and is also BENCH's contact, has two contacts: "Jane Smith" with her Neighbour log-in, and "BENCH (Jane Smith)" with no log-in. They share an email, and Jane's own work hours and bills never mix with BENCH's. An organisation contact never has a log-in (our call: the person behind it logs in as themselves). When a contact with a log-in turns out to be an organisation, a system admin types the organisation's name on its edit page and saves: the log-in ends in the same step, and the email stays (#447). Being an organisation's contact person does not by itself connect someone to Bend, so a representative who lives elsewhere has no log-in, or loses it like anyone who leaves; they get BENCH's emails and invoices, which is all they need.

Lot owners point to one contact, which replaces the choice between a person and an organisation that `lot_owners` has today. The work-hours rules for organisation lots (`wh.org_billing` and the pass-on) treat a lot as organisation-owned when its paying owner's contact has an organisation name.

## What happens when someone leaves?

A contact is still connected to Bend while at least one of these is true:

1. They own a lot today.
2. They live on a lot today, in any role (owner, tenant, family, visitor, house-sitter, other).
3. They are a current carer of someone who is still connected.

The third point keeps the log-in of a parent who lives elsewhere, so they can still keep their child's details up to date.

Some log-ins belong to people from outside Bend by the nature of the job, such as the external auditor or a paid bookkeeper. Log-ins at the levels listed in the policy setting `core.levels_not_leaving` are never treated as having left, whatever the register says. The setting is dated like every rule; today's value is `auditor,bookkeeper`.

When a contact with a log-in stops being connected, their level changes to Former resident and they are taken out of every Bend group, each membership withdrawn with the reason "left Bend". The audit trail records the level they had. A set number of months after the day they stopped being connected, their log-in is switched off; they can no longer sign in, and the log-in page tells them to contact the Secretary. The number of months is a policy setting, `core.former_resident_months`, dated like every other rule, so it can change by decision. Today's value is 3.

A scheduled job checks every night. It works from the dates in the register, so an ownership or tenancy that ends on a future date is acted on when that date has passed. If someone comes back (buys again, or moves back in), their level is not restored by itself: the Secretary gives them a level again, as for a new contact, and that switches the log-in back on.

Switched off and level are two separate things, as on today's log-ins page (our call). Switched off means the contact cannot sign in, whatever their level; the Secretary can switch a log-in off or on by hand, and the nightly job switches off former residents. Level "none" means there is no log-in at all.

A former resident can still change their own name, date of birth, email, phone, mobile and address, because we need them current for final bills (our call). "Their own work hours" are the entries where they are the worker or the person the hours count for.

Withdrawing a contact that has a log-in sets its level to "none" first, so a withdrawn contact never holds a log-in and its email no longer counts against another log-in's (our call).

## How we build it

We considered three ways.

The first keeps the two lists and only shows them on one screen. It is the least work, but organisations stay a separate thing and the duplicated email stays, so we dropped it.

The second keeps a small log-in table (password and level) attached to a contact. It would leave Laravel's sign-in and the audit trail's user numbers untouched, which matters once real data exists. We are still in development and no data has to survive until go-live on 1 January 2027, so this protection buys nothing.

We chose the third: one `contacts` table that is also the model people sign in with. The `users`, `people` and `organisations` tables go, and so does `change_requests`. Every column that pointed at a user (`created_by`, `entered_by`, `withdrawn_by`, the audit trail's `user_id` and so on) or at a person (`person_id`, `worker_person_id`, `carer_person_id` and so on) points at a contact. A log-in "without a person record", which several work-hours pages handle today, can no longer happen, so those special cases go too.

We rewrite the existing migrations instead of adding migrations that convert one shape into the other. That means staging and production are rebuilt from scratch (`migrate:fresh`) when this is deployed. Staging has a reset workflow for this. Production has none, so its rebuild is a one-off step that someone with access to the server has to run before go-live.

## Which pages change?

1. **Contacts** (`/contacts`) replaces the Log-ins page and the register's person pages. It lists contacts with a search by name, organisation and email, and a filter by log-in level. A contact's page shows their details, log-in level and its controls (send an invitation or a new password link, switch off, switch on), their carers and the people they look after, and the lots they own or live on.
2. **Add contacts** keeps today's bulk invitation, one contact per line ("first name, last name, email, level"), all checked before any is created. Giving a contact a log-in level sends the invitation email.
3. **My details** (`/me`) lets people edit their own name, date of birth, email, phone, mobile and address, and lists the people they look after. The first-log-in welcome, where people confirm their details, stays.
4. **The register** keeps its lots, ownerships, households and stays; wherever it picked a person or an organisation, it now picks a contact.

## Goals and limits

The goal is that the Secretary keeps one record per person, that people keep their own details current, and that leaving Bend closes a log-in without anyone having to remember to.

This change does not touch billing, the electricity module or the home dashboard, which are still to be built; they will use contacts when they come. It does not merge duplicate contacts, and it does not let people add contacts themselves.

It would be a failure if a former resident could see anything but their own data, if someone could change their own log-in level, or if two log-ins could share an email.

## What is left to the builder

These are ours to decide while building, and none of them changes what the Secretary or a resident sees:

1. How "unique among log-ins" is enforced in MariaDB. A generated column holding the email only when the level is not "none", with a unique index on it, would do it in the database.
2. Where the `Contact` model lives. It is used by every module and signs people in, so the shared Core area is the natural place, with the contact pages there too.
3. How the many tests and factories that build users and people are rewritten; a single contact factory with states for a log-in level, a child with a carer, and an organisation.
4. The exact wording of the former-resident and switched-off messages.
