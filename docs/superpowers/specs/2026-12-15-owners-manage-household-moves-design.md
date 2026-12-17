# Owners record who lives on their lot, and see its work hours

Where this stands (16 December 2026): Built. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

Status: draft for review, 15 December 2026. Widens the owner pages of "Owners manage the tenancies on their lot" (`2026-12-14-owner-tenancies-design.md`) and adds household hours to the lot page and to My hours.

## Why we want it

Antonia owns Lot 19 together with Orlando. She lives in House 19 Back with Madeline, who is family; Orlando lives in House 19 Front with Maria, also family. If Madeline moves out next month, Antonia has to ask the secretary to record it, because the owner pages we built on 14 December only reach tenants. She can't even record her own move-out. The secretary becomes the bottleneck for every family change on every lot, and the register is only as current as the secretary's inbox, which is the problem the owner pages were meant to solve for tenants.

The difference between a tenant and a family member matters in one place: the role decides whether someone owes work hours (the roles setting of the Work Contributions policy). That is why the first design kept other roles with the officers. We now think an owner should record their own household's comings and goings, and the Admin Team already sees every owner change on "Changes by owners", so a suspicious role still comes to light.

The same owners pay for their lot's work hours: a shortfall is billed to whoever receives the lot invoice. Today nobody but the officers can see a household's hours; a resident sees only their own, and the people they look after. So Antonia can't tell whether House 19 Front is on track, although she may end up paying for it.

## Goals

- A current owner of a lot can, for that lot:
  - move in a person of any role except owner, through the existing email-first wizard;
  - move out anyone living on the lot who is not a current owner of it;
  - move themselves out of a household on the lot;
  - withdraw any stay on the lot, other than another current owner's, that overlaps their ownership.
- Anyone whose home is in a household can record their own move-out from it.
- Every one of these changes is logged on "Changes by owners" (renamed, see below) for the Admin Team.
- The lot page shows each household's work hours for the current period. An owner sees totals for every household on their lot; anyone sees each person's figures for the household they live in.
- My hours gets a "Households" section with the same figures, for any period the page can already show.
- A "Comings and goings" report lists every move-in and move-out on every lot, whoever recorded it, for a period the reader picks.

## Non-goals

- Owners creating or ending households, changing who receives a household's bills, or ending an ownership. Those stay with the officers.
- Moving another current owner out. Only that owner or an officer ends an owner's stay. (Decided by Carsten.)
- Owners moving someone in as an owner. New owners come through the ownership records, which officers keep.
- Showing a resident the hours of a household they neither live in nor own.
- Money on these pages. They show hours only; what a shortfall costs stays on the invoice and the GM reports.
- Each person's entries (what they worked on, when). The household figures are owed, done and left; the entry list stays on each person's own My hours.

## Anti-goals

- An owner who can end a co-owner's home.
- A resident who learns a neighbour's hours by person, in a household they don't live in.
- A move made by a resident or owner that the Admin Team can't find afterwards.
- A change to the officers' own move-in and move-out behaviour.

## Constraints

- Code checks abilities only and never names an access group (rule 8).
- Every change is audited and nothing is deleted (rules 2, 3, 9, 10). Moves go through `Moves`, as now.
- A missing setting stops with a clear message, with no fallback (rule 1). This covers the roles setting the wizard now needs for every role, and the work-hours settings behind the household figures.
- A leaving user (`leaving_user` log-in) may do none of this and sees no household hours, as elsewhere.
- Residents never see accounting detail (rule 7), which is one more reason the hours show no money.

## Approaches

For the moves we found one sensible way: widen the owner pages and `OwnerTenancies` we already have, and add a self move-out. The alternative, letting owners into the officers' pages, was turned down on 14 December, because a single missed "officers only" check would give an owner an officer's power, and nothing has changed that.

For the hours we considered two places. On the lot page, each household's section gets a "Work hours" line; that is where an owner already looks, and the lot page already reads work-hours settings, but it only fits the current period. On My hours, a "Households" section uses the period switcher the page already has, and keeps the work inside the Work hours module, but an owner who lives elsewhere would not think to look under "My hours" for their lot. Carsten chose both: the lot page for the current period at a glance, My hours for any period.

## How it works

### Who may do what

Two abilities, both ticked for the Residents starter group:

- `manage-own-tenancies` stays, relabelled "Move people in and out of a lot you own", with a description to match. Keeping the key keeps every access group that already holds it. The gate `manage-tenancies-on` (current owner of the lot, not a leaving user) is unchanged.
- `record-own-move-out` is new: "Record that you moved out", self-service. A gate `move-out-self` takes the stay and allows it when the stay is the user's own, current (started, not ended, not withdrawn), and the user is not a leaving user.

An owner moving themselves out may use either; the page is the same.

### Moving someone in

The wizard at `/my-lots/{lot}/tenants/new` becomes "Someone is moving in" (builder's call on whether the URL changes; the old one should still answer). Step 1 is unchanged. Step 2 gains a role choice: tenant, family or partner, visitor, house-sitter, other. Owner is not offered and a posted `owner` is refused. Visitors and house-sitters need an expected end date, as on the officers' form, because they are the temporary roles.

The refusals stay exactly as they are, at step 1 and for every role: a known person who already has a home at Bend is refused with "Ask the Admin Team", even if the owner means them as a visitor. (My call.) Letting them through for a visit would mean showing their name before the role is known, and trying "family" and then "visitor" would tell the owner that the person lives elsewhere at Bend, which the 14 December design was careful never to say. Nothing is lost by it, since a resident who visits or house-sits records that stay themselves under My details (`/me/stays`), as they can today.

The role help next to the choice shows which roles owe work hours, using the roles setting, while the work hours module is on. A missing setting stops the form with the same message the officers see.

The button on the lot page reads "Someone is moving in".

### Moving someone out

On the lot page, the "Move out" link appears on every current, started stay on the lot for an owner who may manage it, except a stay of another current owner of the lot. The owner's own stay gets it too. The rules of the move-out itself are unchanged: date on or after the moving-in date and at most today, an optional note, a final account where one is due, and the bills tick passed on when the person leaving held it.

For someone who is not an owner, the same "Move out" link appears on their own stay only, through `move-out-self`, at a route of its own (builder's call, for example `/me/homes/{occupancy}/move-out`). The page and the rules are the same as the owner's.

`move-out-self` covers homes only: stays as owner, tenant or family, and "other" without an expected end. Visitor and house-sitter stays, and "other" with an expected end, keep the "leave" button residents already have under My details (`StayController::leave`, ability `edit-my-details`), which is not logged for the Admin Team. (My call.) Ending a visit is routine and would only fill the officers' list; ending a home can raise a final account and move the bills, so the Admin Team should see it.

If the person leaving is the last one in the household, the household is left empty as it is today when an officer does it; the Admin Team sees it on the overview's empty-households tile.

### What a stay a resident records themselves counts for

Added 17 December 2026 (#180). A stay a resident records under My details is marked self-declared until an officer confirms it with "Confirm the stay" on the list of changes by owners and residents. It never opens a lot page before then. What else it counts for before then is a setting of the BMS Application Policy, `register.declared_stays_count`, because Bend is a trusting community and wants as little officer work as possible, but may one day want more care:

- `at_once`: the stay counts from the moment it is recorded. It keeps the resident's log-in connected (the leavers job does not make them a leaving user while it runs), it makes them a housemate of the people in that household, who can then record work hours for each other, and the resident may record another stay whenever they like. Officers check it afterwards; nothing waits for them. This is how BMS has worked so far, and the value the starter policy holds.
- `once_confirmed`: the stay counts for none of these until an officer confirms it, and the resident cannot record another stay of their own while one is unconfirmed and not yet ended.

A confirmed stay, or one an officer or the lot's owner entered, always counts, whatever the setting. The existing versions of the policy got the setting blank (as every setting added later does, #171), so where a self-declared stay would change an answer, BMS stops with a message naming the setting until a new, reviewed version gives a value.

### Withdrawing a stay

An owner can withdraw any stay on their lot that overlaps their ownership, whatever its role, except a stay of another current owner. A resident who is not an owner cannot withdraw anything; a mistake in their own stay goes to the Admin Team. (My call: withdrawing is a correction tool, and a resident who could withdraw their own stay could undo a move an owner recorded.)

### The officers' list

"Changes by owners" becomes "Changes by owners and residents", since a resident's own move-out lands there too. The kinds in `OwnerChange::KINDS` lose "a tenant": "Moved someone in", "Moved someone out", "Withdrew a stay or a managing agent record". Each row already names the person; the list gains a column for the role, so an officer can spot a role that looks wrong. A resident's own move-out is recorded with the resident as the one who acted (the column that holds the owner today). Builder's call whether that column is renamed.

### Household hours on the lot page

Each household's section on the lot page gets a "Work hours" line for the current period, while the work hours module is on. It reads, for example:

```
Work hours    1 Jul – 31 Dec 2026, so far: 24 h owed, 15.5 h done, 8.5 h left
              Madeline Fahey   12 h owed, 9 h done, 3 h left
              Antonia D'Amore  12 h owed, 6.5 h done, 5.5 h left
              Earlier periods on My hours
```

Who sees what:

- An owner of the lot sees the totals line for every household on it.
- Anyone living in a household (an owner or not) also sees the per-person lines for that household.
- Someone who can see the GM reports (`view-wh-reports`) sees both for every household, as they can already find them there.
- Anyone else who can see the lot (a house-sitter, say) sees nothing here.

The figures come from the period overview the GM reports already use (`ObligationCalculator::overview`), so they always agree with the bill. A household's totals are the sum of its people's lines (`PersonLine::householdId`). Where a lot was vacant for part of the period and its owners owe that share, the owners see one more line, "Vacant lot share", with that share's owed hours. When hours are shared within a household, the person lines show each person's share as the reports do.

"So far" matters: the figures for the current period are what is known today, and "left" can still change as people move in and out.

"Left" is the hours not yet worked: owed less done, and never below zero, for each person and for the household. It is not the hours that will be billed. (My call.) The two differ on organisation lots, where `wh.org_billing` set to `all_hours` or `none` makes the overview's `short` and `billed` zero for every person; summing those would show "0 h left" for a household that has worked nothing. So the lines take owed and done from the overview and work out "left" themselves. Where a household shares its hours, "left" is the household's owed less its done, and each person's line shows their own owed and done.

Hours belong to people, so no household is switched off: the household "does work hours" tick was removed on 16 Dec 2026 (#124), and the only way out is an exemption for a person. The lot page shows what the calculator says.

### Households on My hours

My hours gets a "Households" section under the person's own figures, for the period shown. It lists the households of every lot the viewer owns, and the household the viewer lives in, with the same lines and the same rule about who sees per-person figures. Moving between periods works as it does for one's own hours. A household is listed for a period when the viewer owned its lot or lived in it at some point in that period (builder's call on the exact query, as long as a former owner does not see periods after they sold).

A leaving user sees no Households section, as they already get no switch to other people.

### Comings and goings

Once owners and residents record moves themselves, an officer can no longer assume that every move went through the Admin Team's hands. "Changes by owners and residents" is a to-do list: a row drops out of view once someone ticks "Checked", and it never shows what the officers recorded. Someone on the Admin Team who was away for a fortnight, or who doesn't keep up with their email, has no single place to see what happened. (Asked for by Carsten.)

So the register gets a report, "Comings and goings", for anyone with `view-register`. Among the starter groups that is the Admin Team, the Finance Team, the Bookkeepers, the Convenors and the Auditors; the report changes nothing, so the Auditors may read it. It lists every move-in and move-out on every lot, whoever recorded it (an officer, an owner, or the resident themselves), with these columns:

1. when it was recorded;
2. the lot and household;
3. the person;
4. their role;
5. moved in or moved out, and the date of the move;
6. who recorded it, and whether as an officer, an owner or the resident.

The reader picks a period; it opens on the last 30 days, ending today. The report goes by when a move was recorded, not by the date of the move, so a move entered late with an earlier date still turns up for the next person who looks. A move recorded and later withdrawn stays on the list, struck through, with the withdrawal's reason, so the reader sees that something was entered and taken back.

Like the other reports it is a live page with a print version and no CSV export. It reads what is already stored and adds no table. A move-in's recording is the audit entry that created the stay, and a move-out's is the audit entry that set its moving-out date. Who acted comes from the same entries (`actor_name`, shown through `actorShown()` so a removed person reads as one), and whether they acted as an owner or resident from the matching `owner_changes` row. A move made without a log-in (a seeder or a scheduled job) shows "BMS" as the one who recorded it. (My call.) Builder's call on how to query this efficiently, as long as it stays one query over the trail plus the stays, not a second record of moves.

Each person's name links to their contact page for those who may see it, as elsewhere in the register. The report sits under the Register entry of the top menu. (Decided by Carsten.) Today that entry is a plain link to `/register`, so it becomes a fold-out (`x-nav-menu`, as Work hours and Admin are) for holders of `view-register`, with two items: "Overview", the page the link opens now, and "Comings and goings". Builder's call whether other register pages that are reached only from the overview today (the NA Roll, for example) join it.

## Left to the builder

- URLs, controller names, and whether the owner routes move or keep their names.
- How the hours query is shared between the lot page and My hours, as long as it uses the overview and not a second calculation.
- Wording of buttons and messages, in the voice of the existing register pages.
- Audit summaries, which must never contain a name, email or address.
- Tests, written first, covering at least: an owner moving in each role, and a posted `owner` refused; a known person with a home elsewhere refused at step 1 whatever role the owner means; an owner moving out family, a tenant and themselves; an owner refused on a co-owner's stay (move-out and withdraw); a resident moving themselves out of their home, refused on someone else's stay, and sent to the existing "leave" for their own visit; a leaving user refused for both; the officers' list showing each with its role; the household hours for an owner, a resident, a house-sitter and a GM-report reader, including totals-only for the other household; the vacant share; the My hours section across two periods, including a former owner; the comings-and-goings report showing moves by an officer, an owner and a resident, a back-dated move listed by when it was recorded, a withdrawn move struck through, and refused to someone without `view-register`; the officers' existing move-in and move-out tests unchanged.
