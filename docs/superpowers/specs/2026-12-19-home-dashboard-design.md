# Home page: what you owe, what needs doing, and quick actions

Design for #396, 19 December 2026. Approved by the owner on 19 December 2026.

> **Changed on 1 January 2027 (#460).** Nobody asks to join a group any more, so the home page has no join request lines: neither "Your request to join" nor "Land · join requests".

## Why a dashboard?

When a resident logs in today, BMS shows a card that says "Welcome to Bend BMS" and two buttons. Everything they came for sits behind the menu: how many hours they still owe sits on My hours, a join request waiting for them as convenor sits on the group's page, a paper sheet waiting to be entered sits on Paper sheets. Someone who logs in twice a year to record a working bee has to know where each of these lives.

We want the page a person lands on to answer two questions at once, without opening a menu: what do I owe, and what is waiting for me? The everyday actions, Record time first, should be one click away: a row of quick buttons for everyday jobs, then cards. This design covers the parts that BMS can fill today.

## Goals, non-goals, anti-goals

Goals:

1. The home page (`/`, route `home`) shows a greeting, a row of quick actions, a **You** card and a **For your groups and roles** card.
2. The You card leads with the person's hours left in the current period and when they are due, then their personal to-dos.
3. The roles card lists only jobs that are waiting for the viewer, each with a count and a link to the page where the job is done.
4. It works on a phone: the actions wrap, the cards stack.
5. Each module adds its own parts; a module that is switched off adds nothing.

Non-goals, for now:

- Messages, the calendar, Neighbourhood House bookings and documents: the proposal's "hub basics", which the NA decides on later.
- Any money balance. BMS holds none yet: electricity billing is not built, and household statements come with Xero in M3. The You card gains a balance when there is one.
- Arranging your own dashboard (ruling of 19 December: a fixed layout first). Every person sees the same structure, filled with their own facts.
- Replacing My hours. The dashboard shows the headline and links there for the detail.

Anti-goals, which would make it a failure even if it worked:

- A line that sends someone to a job they may not do. Every line is shown only to a viewer who holds the ability that the target page checks.
- A slow home page. It is the page everyone opens; each count must be one cheap query.
- Naming access groups, or showing accounting detail (rules 7 and 8).
- Other people's personal data. The roles card shows counts, not names; the names are on the page it links to.

## Constraints

- **Rule 17: a lower module never calls a higher one.** Core owns the home page and may not ask Groups, Register or Work hours for anything. This rules out a home controller that collects the facts itself.
- **Abilities only** decide who sees what (rule 8), never a group or a role.
- **The welcome step and two-step set-up stay.** `WelcomeFirst` (Register) already sends anyone who has not confirmed their details to My details before any other page, and `RequireTwoStep` (Core) sends anyone who must set up two-step log-in to its set-up page first. Neither can reach the home page with that job undone, so neither is a to-do here.
- **A leaving user** (`isLeavingUser()`) sees only their own hours elsewhere in BMS; the dashboard follows suit.
- **Front end rules:** Blade and htmx, Tailwind only, shared components in `resources/views/components/` with a `/styleguide` entry for each new one or new variant.

## How we build it

We considered three ways.

1. **A dashboard registry in Core**, like the menu: modules register structured items (quick actions, to-dos, waiting jobs with counts) and Core draws them in one style. Uniform, but a second mechanism beside page slots.
2. **Page slots only.** Core's home view names slots; each module adds its own views from its service provider, through the existing `PageSlots`. A contribution's data closure returns `null` when it has nothing to show, so Core can render a slot, see that nothing came back, and hide the card or show an empty state.
3. **A home controller that asks each module.** Dropped: it breaks rule 17.

We chose page slots (2), the owner's choice of 19 December. It adds no new mechanism to Core. The one thing the registry offered over slots, knowing when a card is empty, comes from the contributions returning `null`. The cost is that the modules must draw their lines alike; shared components (below) keep them so.

## The page

```
Good afternoon, Ines                     Saturday 19 December
[ Record time ] [ Job board · 3 open ] [ Task lists ] [ My details ]

┌ You ───────────────────────────┐  ┌ For your groups and roles ───────┐
│ Hours left this period          │  │ Land · join requests          2  │
│ 16.5 h of 24 · due 31 December  │  │ Land · tasks to approve       1  │
│ House 1: 57 h left of 72        │  │ Paper sheets to enter         1  │
│                                 │  │ Board jobs to check           2  │
│ To do                           │  │ Policy draft to review        1  │
│ · Your request to join          │  └──────────────────────────────────┘
│   Technical is waiting          │
└─────────────────────────────────┘
```

The greeting uses the person's first name and the day's date in Bend's time zone. Below it, from top to bottom:

1. **Quick actions**, slot `home.actions`: a row of `<x-action-tile>` tiles, the component My hours already uses, wrapping on a phone.
2. **You**, a card holding two slots. `home.you.summary` holds summary blocks (today only the hours block). `home.you.todo` holds the person's own to-dos, one line each with a link. When `home.you.todo` draws nothing, the card shows "Nothing to do right now."; when both slots draw nothing, the card is not shown.
3. **For your groups and roles**, slot `home.roles`: one line per kind of waiting job, with a count and a link. When it draws nothing, the card is not shown, so a resident with no roles never sees it.

Core renders each slot to a string before drawing its card and decides from an empty result. Whether that is done with a new method on `PageSlots` (such as one that returns `null` for an empty slot) or in the view is the builder's call.

Two new shared components keep the lines alike across modules: a to-do line (sentence, link) and a waiting-job line (label, count, link). Both go in the styleguide. Their names are the builder's call.

The order inside a slot today is the order the providers added to it, and the providers boot Core, Groups, Register, Work hours. That would put My details before Record time. Record time must come first, so contributions to `home.actions` need an order. Whether that is an optional position argument on `PageSlots::add` or something else is the builder's call.

## What each module adds

Each line names the slot, what it shows, who sees it, and where it links. "Who sees it" is the ability the target page checks; the builder confirms each against the controller.

**Core**

- `home.roles`: policy drafts waiting for a second person's review, for holders of `review-policies`, leaving out drafts the viewer wrote (they may not review their own). Links to the policies page.
- `home.roles`: data removal requests waiting, for holders of `remove-personal-data`: those asked and not yet prepared, and those prepared by someone else and waiting to be confirmed (the one who prepared a request may not confirm it). Links to the removals page. *(Our call: both stages count, leaving out the viewer's own prepared requests, as the policy line leaves out their own drafts.)*

**Groups**

- `home.you.todo`: each of the person's own join requests still waiting, "Your request to join Technical is waiting." Information only; it links to the group.
- `home.roles`: join requests waiting in the groups the viewer may answer for: those they convene (`manage-convened-group-members`), or every group for holders of `manage-any-group-members`. One line per group, "Land · join requests 2", linking to that group's page.

**Register**

- `home.actions`: My details, for everyone, a leaving user included (they may still open `/me`).
- `home.roles`: final accounts waiting to be marked done, for holders of `mark-final-accounts`. Links to the final accounts page.

**Work hours**

- `home.actions`: Record time (holders of `record-own-hours` or `record-for-others`), first; Job board with the open-jobs count My hours already works out (`use-board`); Task lists; Paper sheets (`manage-paper-sheets`). A leaving user gets no work-hours tiles, as on My hours.
- `home.you.summary`: hours left this period for the viewer, out of the hours owed, and the period's last day as "due". When the viewer lives in a household, a second line gives the household's hours left out of owed, worked out as My hours does (`HouseholdHours`, own households only). The block links to My hours. Someone who owes no hours (an exemption, or no obligation) sees "No hours owed this period".
- `home.roles`: tasks waiting for approval in the groups the viewer may approve for (the same rule as the Task lists page's "Not yet approved" section, including `manage-any-group-tasks`), one line per group, linking to Task lists; paper sheets waiting to be entered (`manage-paper-sheets`), linking to Paper sheets; board jobs claimed and waiting to be checked (`check-board-job`), linking to the job board.

The hours figure must match My hours to the cent. The builder moves the figure's calculation out of `MyHoursController` into a class both use, so the two can never disagree. That class reads the period with `PeriodFactsReader`, as My hours does today, which loads the whole period's facts for every resident. *(Our call: we accept that cost. Bend has well under a hundred households, My hours already does the same work on every load, and a narrower reader for one person would be a second calculation that could drift. If the page is slow in practice, that is a later change.)*

When Work hours cannot work out the period, because no period has been minted yet (`NoPeriodBefore`) or a setting is missing (`MissingPolicySetting`), the hours block shows nothing and the rest of the home page carries on, as the lot page's hours do (`WorkHours/Register/LotHours.php`). The Work hours pages themselves still stop with the clear message rule 1 asks for. *(Our call: the landing page must not stop for everyone because of one module's setting.)*

**How the lines decide who sees them.** Each line uses the same checks as the page it links to, the real Gates, so the two cannot disagree: `manage-group-tasks` per group for tasks to approve, `manage-members-of` per group for join requests, `check-board-job` per claimed job. That means a loop over the groups (Bend has about fifteen) or over the claimed board jobs (a handful at a time), with a query or two per item. *(Our call: correctness over a fixed query count. We do not write bulk copies of these rules for the dashboard. A loop bounded by the number of groups or of claimed jobs is fine; a loop over entries, people or tasks is not.)*

## Tests

- For every line: shown to a viewer who holds the ability and has something waiting; not shown without the ability; not shown when nothing waits; the count is right; the link goes where the job is done.
- The You card shows "Nothing to do right now." with no to-dos, and the roles card is missing for a resident with no roles.
- With Work hours switched off, the page shows no work-hours tiles, no hours block and no work-hours lines, and still loads.
- The hours block agrees with My hours for a person and their household, including a shared-hours household (`wh.household_offset` on).
- A leaving user sees their hours and the My details tile, and no work-hours tiles.
- With no period minted, or a work-hours setting missing, the home page still loads, without the hours block.
- The home page stays under a ceiling of queries for a viewer who sees every line, with the demo data's groups (a test that counts them). The ceiling leaves room for the per-group checks above, and catches a contribution that loops over entries, people or tasks.
- The Browser suite opens the home page and checks it with axe.

## Left to the builder

- How Core learns a slot is empty (a `PageSlots` method or the view), and how `home.actions` contributions are ordered.
- The names and exact look of the two new components, within the Bend tones already in `App\View\Tone`.
- The greeting's wording by time of day.
- Where each module keeps its home-page views and data closures, following the code layout (a `Pages` folder in each module).
