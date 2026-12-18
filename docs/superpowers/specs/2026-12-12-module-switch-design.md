# Switching modules on and off

Where this stands (16 December 2026): Built. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

Issue: #75. Status: design, waiting for approval.

## Why we want it

Bend's general meeting may one day decide to stop tracking work contribution hours. When that happens, BMS should simply stop offering work hours: no menu entry, no pages, no reports, no emails, no tick boxes on other pages that only make sense while work hours exist. If the meeting later changes its mind, everything comes back exactly as it was.

The same switch lets another community run BMS and pick the modules it wants. So we build it once, for every optional module, and work hours is the first module to use it. Electricity and finance will use it too when they arrive.

The general meeting's decision is not recorded in BMS. The switch is part of how an installation is set up, not one of Bend's dated rules, so it is not a policy setting. It is still a change, though, and every change in BMS is audited.

## Goals

- The Treasurer switches an optional module on or off on a Modules page, with a short note.
- A module that is off is gone from everywhere a person could see it: its menu entry, its pages (which answer "not found"), its permissions, its policy settings, its emails, its scheduled jobs, and the parts of other modules' pages that belong to it.
- Switching back on shows everything again as it was. Nothing is deleted or changed while a module is off.
- Every switch is audited and the page shows the history.
- A new module, or one added to an installation later, works the same way without changes to the switch.

## Non-goals and anti-goals

- No dates in the future and no "off from the end of the period". A switch takes effect when it is made.
- No partial states such as "history readable but nothing new". Off means fully hidden.
- Core, Groups and Register can never be switched off; every other module stands on them (Groups since #365).
- It is not a failure that records stay in the database while a module is off. It is a failure if anything of an off module can still be reached through a URL, a menu, an email or a nightly job.

## Approaches we considered

We looked at three places the switch could live.

1. **A line in the server's `.env`** (`BMS_MODULES_OFF=workhours`), set over SSH like the database password. Simple and never missing, but not audited, not visible in BMS, and each change needs SSH and a config cache rebuild.
2. **A switch inside BMS**, on a Modules page, kept in the database. Audited, visible, no SSH. One wrong click could hide a module for everyone, which the confirmation step guards against.
3. **Leaving a module's code out of the installation** (removing its service provider). Other modules' pages that reach into it would break, and every community would need its own copy of the code.

We chose the second, because it is audited.

## The design

### Each optional module declares itself

Every optional module registers itself once, in its service provider, with a `ModuleRegistry` in Core:

- a key (`workhours`), the same one used in its namespace and view names;
- a name for people ("Work hours") and a one-line description;
- a list of what it owns, in plain words, for the confirmation step ("Recording hours, hours owed, reports, the job board, the `wh.` policy settings, task emails, …");
- its menu: one top-level entry with the items beneath it (see "The menu");
- the names of its abilities (`view-wh-periods`, …), so the switch can refuse them;
- its policy settings, through the module field of their `SettingDefinition` (see below).

Core, Groups and Register are listed on the Modules page as always on, but they do not register a switch.

### How a switch is kept

A new Core table, `module_switches`, holds one row per switch: the module key, `on` or `off`, who switched it, when, and the note. Rows are only ever added; the newest row for a module decides its state. The model uses `RecordsAudit`, so each row writes its own audit entry. Rows are never edited or withdrawn: the next switch supersedes the last, and "newest" means the highest id, so two switches in the same second cannot tie. A module with no row at all is **on**: a fresh installation, or a module added later, starts on, and a community switches off what it does not use. No seeder writes a row, and the tests, which assume work hours is on, need none.

The question "is this module on?" is answered by `ModuleRegistry::isOn('workhours')`, which reads the latest rows once per request and keeps them for the rest of it. There is also a Blade directive, `@module('workhours') … @endmodule`, for views.

### What "off" does, piece by piece

- **Pages.** The server caches its routes at deploy, so routes cannot be left unregistered. Instead each optional module's route group gets a `ModuleOn:workhours` middleware that answers 404 while the module is off. This covers htmx partials and CSV downloads too, since they are routes of the module.
- **Menu.** The module's menu entry is drawn only while it is on.
- **Permissions.** The module's declared abilities (`view-wh-periods` and the rest) answer "no" for everyone while it is off, through a `Gate::before` check in the module registry. The check returns `false` only for abilities an off module declared and `null` for every other ability, so Core's and Register's abilities are untouched. Anything that asks the gate, including other modules, then behaves as if the person lacked the right.
- **Policy settings.** The settings page leaves out every setting whose `SettingDefinition` names an off module in its module field (work hours' settings say `workhours`). The settings page's label for each module group comes from the registry instead of a fixed list. The settings stay in the database, untouched, and reappear when the module is on.
- **Emails.** Work hours sends emails only from its own pages and actions, which are unreachable while it is off. No extra check is needed today; a module that sends mail from a scheduled job must check the switch in that job.
- **Scheduled jobs and console commands.** A module's scheduled jobs are registered with a `->when(fn () => ModuleRegistry::isOn('…'))` condition. Work hours has none today.
- **Other modules' pages.** Register's views wrap their work-hours parts in `@module('workhours')`: the owners' work-hours currency on the lot page and the role help that reads `wh.roles_owing`. Register's controllers skip the matching reads and validation while work hours is off, so no work-hours setting is ever asked for (a missing `wh.` setting would otherwise stop the page).
- **Work hours' parts that live in Register today.** The `wh.roles_owing` setting definition moves from Register's provider to the work hours module, with `workhours` as its module. The currency-choice table stays where it is (moving tables is not worth it), but only work hours' parts of the pages use it. (The household "does work hours" tick was removed on 16 Dec 2026, because hours belong to people; its column stays, unused.) The whole currency choice (the lot-page lines, the partial, recording and withdrawing a choice, and `OwnershipController`'s read of `wh.alt_currency_name`) counts as work hours. So do the move-in form's role help and `OccupancyController`'s read of `wh.roles_owing`.
- **Saving while off keeps work-hours values.** A record saved while work hours is off keeps its work-hours values: the controller only reads such a field while the module is on.
- **Former residents.** `FormerResidentLimits` keeps allowing `GET work-hours`; while the module is off that page answers 404 like for everyone, and a former resident sees only My details.

### The Modules page

The page sits under Admin, at `/modules`. Everyone who can see Policy settings can see it (the existing `view-settings` ability: Treasurer, Bookkeeper, Auditor); only the Treasurer can switch (the existing `manage-settings` ability).

```
Modules
Core            always on   Log-ins, access levels, settings, audit trail
Groups          always on   Focus groups, teams and committees, and their members
Register        always on   Lots, households, contacts
Work hours      ● On        Recording, hours owed, reports, job board
                [Switch off…]

History
12 Mar 2027  Work hours switched off by Pat Treasurer: "GM 3 March 2027"
```

**Switch off…** opens a confirmation that lists what will disappear (the module's own list) and asks for the note. Switching on needs only the note. The note is required both ways, at most 200 characters.

### The menu

The top menu gets fold-out sub-menus, and the Modules page goes under a new Admin entry.

```
Register  Contacts  My details  Work hours ▾  Admin ▾          Name (Treasurer)  Log out
                                │             ├ Policy settings
                                │             ├ Audit trail
                                │             ├ Modules
                                │             └ Blocked addresses (2)
                                ├ My hours
                                ├ Hours periods
                                ├ GM reports
                                ├ Exemptions
                                └ Paper sheets
```

- Each optional module has one top-level entry with its pages beneath it, so switching it off removes exactly one entry.
- Each person sees only the items they may open. An entry with no items left (Admin for a resident, say) is not drawn.
- Blocked addresses moves under Admin and is always listed for the Secretary and Treasurer (`manage-logins`), with the count added only while a block is in force.
- A fold-out is a `<details>` element styled with Tailwind, so it opens by click and by keyboard without any script. A few lines of TypeScript close an open fold-out when you click elsewhere or press Escape, and keep only one open at a time.
- The menu entries come from the module registry for optional modules; Core's and Register's stay in the layout.

## Testing

- A switch row writes an audit entry; the newest row wins; no row means on.
- With work hours off: every work-hours route answers 404 (walk the route list for the module's routes, so a new route cannot be forgotten); its menu entry and Admin's settings list show nothing of it; the gate refuses its abilities; the lot page, household page and move-in form show no work-hours parts and need no `wh.` setting to render.
- With work hours switched back on, everything shows again, including records made before it was switched off.
- Only the Treasurer can switch; a note is required.
- The menu shows each person only what they may open, and hides an empty Admin.

## Left to the builder

- Names of classes, the middleware alias, and the exact wording on the page and in the confirmation.
- Whether the module registry holds the menu definition itself or the module passes a view partial for its fold-out.
- How the fold-out looks, within the existing Tailwind styles.
