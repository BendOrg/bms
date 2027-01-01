# Groups: how Bend is organised, and who does what in it

Status: draft for approval, 18 December 2026. Issue #363; the rulings this design rests on are in the issue's comments.

> **Changed on 1 January 2027 (#460).** Nobody asks to join and nobody accepts any more: whoever takes part joins any focus group or team at once, and sets their own start day to any day in the past. The request, its emails, its home-page lines and `receive-join-request-emails` are gone. Where this design says ask, wait, accept or refuse, read join.

## What problem does this solve?

Work hours are recorded against tasks, tasks sit in projects, and projects belong to a group: the Coordination Committee (CC), a focus group, or a team. So before anyone records an hour on 1 January, BMS has to know Bend's groups and who is in them. Today it knows too little. The `groups` table holds a name, a kind and a parent, but a parent must be a top-level group, so the real shape (CC, then focus groups, then teams) does not fit. A membership is either `member` or `convenor`, which cannot say that someone convenes the Technical Team and also represents the Social Focus Group on the CC. And a resident who ticks a group on My details is in it at once, which did not matter while membership carried no rights.

It is about to carry rights, because Carsten ruled that a team's members manage its tasks and projects, and that a convenor accepts new members first. This design gives BMS the tree, plain members with dated memberships, dated roles that any person may hold in any number, and a join request that a convenor accepts. It moves all of that out of Register into a module of its own, which work hours uses now and the budget will use in M2.

## How Bend is organised

The CC sits at the centre. The Act requires it to have a Facilitator, who chairs it, a Secretary and a Treasurer. Its other members are representatives: by convention one or two from each focus group, and one or two from BENCH, the outside organisation that manages the social-housing tenants who live on Bend.

The three focus groups (Land, Social, Built Environment) report to the CC. Each usually has a convenor, who runs its meetings, and a representative on the CC, and often one person is both. Teams sit under a focus group: the Neighbourhood House team under Social; the technical, greywater, fire systems and Care of Ground teams under Built Environment. The CC has teams of its own too, such as the Finance Team, which helps the Treasurer. It also runs special projects, such as the Energy Resilience Project, which is paid from the CC's budget and invites anyone at Bend to take part; in BMS each such project is a team under the CC (ruling of 18 December), so its own people run it. A team's convenor runs the team and reports to its focus group's representative.

All of this is convention, and it changes from year to year. The Built Environment Focus Group has had years with no convenor and no representative, when its teams were so independent that they reported to the CC directly. People belong to several teams across several focus groups, and one person may convene one team and represent another group. So BMS records what is and enforces no pattern: no group needs a convenor, no count of representatives is checked, and nothing stops one person holding many roles. The only seats that must be filled are the three the Act names, and even for those BMS only shows that a seat is empty.

## Goals, non-goals and anti-goals

Goals:

1. Whoever holds `manage-groups` keeps the tree: add, rename, move and withdraw focus groups and teams.
2. Each group has members, with the date each joined and left, and role holders (convenor, CC representative, the three officer seats), each with the date they took the role and the date they stood down.
3. A resident asks to join a group on My details, and the group's convenors accept or refuse.
4. A group's members manage its projects and tasks in work hours.
5. Work hours shows tasks and reports hours by the tree.

Non-goals: budgets for groups (M2; budget lines will hang off any group, and the tree must not get in their way), members sending reports or questions to the CC (later), keeping the tree's history so a report can show how it was in an earlier year, terms of office and elections.

Anti-goals, which would make this a failure even if it worked:

1. A role that grants an ability. Admin and the Finance Team see everything through their access groups; holding the Treasurer seat, or convening a team, gives nothing by itself (rule 8).
2. BMS refusing a real arrangement because it does not fit a pattern: a group with no convenor, three representatives, a team that reports straight to the CC.
3. Rights from a membership nobody accepted.
4. A membership or role deleted or edited away. One that ended keeps its dates; one entered by mistake is withdrawn with a reason.

## Approaches

We considered three ways to build this.

The first extends Register in place. Register already offers groups to the modules above it through `Register/Api/Groups.php` (the current groups, their convenors, whether someone convenes one) and lets them refuse a group's withdrawal through `GroupWithdrawalChecks` (#326), so roles, join requests and the deeper tree could be added behind that interface, and work hours would barely notice. It is the smallest change.

The second moves groups into a module of their own, `Groups`, below Register. It costs more: the models, the API, the withdrawal checks, the membership sync, the listener that removes a withdrawn contact from its groups, the leavers job's use of memberships, the personal-data entry, the seeders and the architecture tests all move or change. In return the groups are one small module with one subject, which work hours uses now, the budget will use in M2, and an outside reviewer can read on its own.

The third would keep members and roles in one table, a row per person, group and position. We dropped it early, because every query would then have to tell "may manage this group's tasks" from "holds a seat", and those answer different questions.

Carsten chose the second, knowing the cost.

## Members and roles

A membership says that a person is in a group, from a date, and until a date once they leave. It is what gives rights: a current member of a group may manage that group's projects and tasks. Rights do not run down the tree, so a member of the Built Environment Focus Group manages its own projects, not those of its teams.

A role says what a person is called in a group, again from a date and until a date. There are five roles:

1. Facilitator, held on the CC.
2. Secretary, held on the CC.
3. Treasurer, held on the CC.
4. Convenor, held on a focus group or a team.
5. Representative, held on the CC, and representing one focus group, one team, or one organisation (BENCH).

A representative's role sits on the CC because a representative is a seat on the CC; the role names whom it speaks for. That is how a Built Environment team that reports to the CC directly is recorded: the team gets its own representative, and the tree stays as it is, so the team's hours still add up into the Built Environment Focus Group.

Holding a role in a group needs a current membership of it, so a convenor is always a member of the group they convene, and a representative is a member of the CC. When someone with `manage-group-roles` gives a role to a person who is not a member, BMS adds the membership at the same time, accepted by them. A representative of a focus group or team also becomes a member of that group, unless they are one already, and stays one when the role ends (#456). When a membership ends, the person's roles in that group end the same day.

A role may have any number of holders, a person may hold any number of roles, and nothing is counted. The CC's page shows an officer seat with nobody in it as empty, because the Act requires all three. The three officer seats are a fixed list in the code, since they come from the Act and not from a policy (builder's call; rule 1 is about values such as hours and rates, and these are names).

Both kinds of record carry a "from" date and, once ended, an "until" date (the last day). The "from" date may be in the past, because an AGM election is often entered a week later, but not in the future. (Until 28 December 2026 it could not be before the group was added to BMS either; see #434.) The "until" date defaults to today and may be back-dated, but not before the "from" date. There is no limit on how far back either may go (builder's call; a limit would be a policy setting, and nobody has asked for one). Ending a membership or a role is a change of state on the record, saved through the model and audited, like a task's steps in work hours; we allow it under rule 10. A record entered by mistake is withdrawn with a reason instead, and then it never counted.

A membership or role is current on a day when it is not withdrawn, it is accepted (memberships only), its "from" date is on or before that day, and its "until" date is empty or on or after it. One scope on each model says this, and the module's API is the only way other modules ask it.

## Joining and leaving

On My details, each focus group and team shows "Ask to join", "Waiting for a convenor" (with a way to cancel the request), or "Leave". Asking creates a membership in the `requested` state, which gives no rights and does not count anywhere. Someone who manages the group's members then accepts it, which makes it current from that day (they may set an earlier "from" date), or refuses it with a note, which withdraws it. Either way the person who asked gets an email. The CC is not offered: its members are the people given a role on it by holders of `manage-group-roles`.

Who manages a group's members follows Carsten's ruling. The convenors of a team, and the convenors of its focus group, manage the team's members; a focus group's convenors manage its own; and the holders of `manage-any-group-members` manage every group's, the CC's included. In a year when a team and its focus group have no convenors, they are left. Nobody accepts their own request, except a system admin (#452).

The email about a new request goes to the convenors who manage the group's members (a team's own, and its focus group's), except the person asking, as long as they have a log-in. The holders of `manage-any-group-members` are not on this list, although they may accept any request. When it leaves nobody, which in the Built Environment years means every request there, it goes to the holders of a new ability, `receive-join-request-emails`, the way new-task emails reach `receive-task-review-emails` today.

Leaving is instant: "Leave" ends the membership today. A person who holds a role in the group cannot leave it from My details; the page says that someone with `manage-group-roles` ends the role first (builder's call, so that nobody steps out of the Treasurer seat by unticking a box). Those who manage a group's members may also add someone directly, for example after a meeting, and end anyone's membership in it. A team's convenors add people to their own team without anyone above them looking at it (ruling of 18 December); we read the ruling to cover the convenors of the team's focus group too, since they manage the team's members already. Someone with `manage-any-group-members` adding groups on a person's contact page adds current memberships, as today. An organisation joins no group, as today; BENCH's representatives are people.

Two things end memberships without anyone pressing "Leave". When the nightly leavers job finds that someone has left Bend, it ends their memberships and roles on the day they left, through the Groups API, and its report lists them as it lists the memberships today. When a contact is withdrawn (a record entered by mistake, or a duplicate), its memberships and roles are withdrawn too, as `LeaveGroupsOnWithdrawal` does today.

## Who may do what

In this design an officer is one of the CC's three seats and nothing else. Holding a seat lets nobody do anything in BMS. Everything a person may do beyond their own groups is an ability, which the Access groups page gives to any access group, so the Admin Team or the Finance Team can approve what the officers would approve at a meeting, and Bend can move a right from one access group to another without a change to the code (ruling of 18 December).

| Ability | What it allows | Who |
|---|---|---|
| `view-groups` | See the tree, and each group's role holders | everyone who takes part (self-service) |
| `view-group-members` | See every group's members | Finance, Admin, Auditors |
| `manage-groups` | Keep the tree: add, rename, move and withdraw groups | Finance, Admin |
| `manage-group-roles` | Give and end roles, the officer seats and convenors included | Finance, Admin |
| `manage-any-group-members` | Manage any group's members: accept and refuse requests, add people directly, end memberships | Finance, Admin |
| `manage-convened-group-members` | Manage members of groups one convenes, and of the teams under a focus group one convenes | everyone who takes part (self-service) |
| `receive-join-request-emails` | Get join requests for groups with nobody else to ask | Finance, Admin |

A group's own members also see its member list, so a team knows who is in it. The right-hand column gives the starter groups' seed values; a system admin changes them on the Access groups page as for any ability. As with every self-service ability, the ability alone does nothing: the code also checks that the person convenes the group, which is how work hours checks convenors today.

Who sees people's names follows the rulings in #285 and #327: a page that lists people by name needs a view ability, and an ability that changes something requires the view abilities of its pages. Role holders' names are shown to everyone with `view-groups`, because they hold public roles and a resident needs to know whom to ask (builder's call, for Carsten to check). Member lists are shown to the group's own members, to those who manage its members, and to holders of `view-group-members`. `manage-convened-group-members` requires `view-groups`, but not `view-group-members`, which would show every group's members to every resident; it goes on `ChangeAbilityPrerequisitesTest`'s exception list with that reason, since its pages show only the convened groups' members. Adding someone directly needs a person to pick, so a convenor's add form offers the current people at Bend by name only, with no contact details, and nowhere else lists them; this is the one place a self-service ability shows names beyond the convenor's own groups, and its test and exception say so. Today the groups pages need `manage-groups` and Register's `view-contacts` (`modules/Register/routes/web.php:160`), the latter for the person picker. Groups sits below Register and cannot use Register's ability, so `manage-group-roles` and `manage-any-group-members` require `view-group-members`, and the builder settles how their person picker may list everyone's names: by a page slot from Register, or by naming `view-contacts` as a prerequisite if the architecture tests allow it.

The Convenors starter access group stays as it is. Roles do not feed access groups, so whoever manages access groups keeps its members by hand, as now; whether it is still needed is a question for later.

Roles, the convenor role included, are given and ended only by holders of `manage-group-roles` (builder's call; Carsten ruled that roles are assigned, and a convenor appointing their successor would not be). The Auditors hold `view-group-members` and nothing that changes anything.

## What changes in work hours

> Changed on 1 January 2027 (#462, `docs/decisions.md`): tasks are not approved and board jobs are not checked any more, `wh.member_tasks_approved` is gone, declining belongs to holders of `review-tasks`, and a convenor steps down by themselves.

Today the `manage-group-tasks` gate lets a group's convenors (with `manage-convened-group-tasks`) and the holders of `manage-any-group-tasks` approve, decline and close tasks, add and complete projects, and check board jobs. The convenor check becomes a membership check: any current member of the group may do these things. The self-service ability that goes with it gets a new key that follows the naming rule, and so does `check-convenor-board-jobs`. The Bookkeepers hold it today, so they can check a board job that a convenor of its own group did. It keeps that job for a board job done by the group's only member: nobody checks a job they did, and when nobody else in the group could, its holders can (the holders of `manage-any-group-tasks` already can). Both old keys leave the exception list in `PersistentNamesTest`; with no production data there is nothing to carry over.

Whether a member's own task is approved as it is added is a Work Contributions Policy setting, `wh.member_tasks_approved` (yes or no), read as it stands on the day the task is added (ruling of 18 December, which replaces the earlier ruling that it always is). With `yes`, a task added by any current member of the group is approved as it is added and sends no email; a member adding a task to their own team is the team deciding, which fits "allow first, review later", and the unapproved-tasks report then shows the work that people outside a group added to it. With `no`, BMS approves a task as it is added only when a convenor of the group or a holder of `manage-any-group-tasks` adds it, which is what `AddTask` and `BoardJobs` do today, and a plain member's task waits for another member to approve it. Either way the hours count from the start, nobody approves a task they added, and a missing value stops with a clear message, as for every setting. The made-up seed data uses `yes`; the real value and its decision are typed in like every other setting. The email about a task that was not approved as it was added goes to the group's convenors, leaving out the person who added it; with none, to its other current members; with none of those either, to the holders of `receive-task-review-emails`, as now.

The CC's special projects are teams under the CC (ruling of 18 December). The Energy Resilience Project becomes the Energy Resilience team, with its own members and convenor, who manage its projects and tasks; its budget is still the CC's, because the team sits under the CC. Anyone at Bend may still add a task to it and record hours against it, as for any group, and people who want to help run it ask to join the team, not the CC. Projects therefore hang off focus groups and teams only, and the CC holds none itself: the page that adds a project does not offer the CC, and the job board's "General jobs" project, which `BoardJobs` makes for a group when its first job is posted, is never made for the CC, so a job is posted to a team. CC membership stays what it says, a seat on the committee (our reading of the ruling).

The record form, the task lists and the printed paper sheet show each task under its path in the tree (Built Environment › Greywater › Pump shed › Replace the float switch), so the same project name in two teams cannot be confused. The GM summary lists hours by group in tree order, and each focus group's figure includes its teams; the CC's figure is the sum of its teams.

A team may move to another focus group, or to the CC, and its projects and tasks go with it. Reports group past hours by where the team sits on the day the report is run, because we keep no history of the tree. A period that has been marked billed keeps its stored figures as now; only the grouping in the summary changes.

## The Groups module

The new module is `modules/Groups/` (namespace `Modules\Groups`, views `groups::`), with one service provider extending `ModuleServiceProvider` and registered in `bootstrap/providers.php`. It is a base module, like Core and Register: always on, with no module switch, listed in `BASE_MODULES`. It takes over the noun "groups" from Register, so its names carry no prefix (`groups`, `group_memberships`, `group_roles`, `view-groups`, `/groups`, route names `groups.*`). CLAUDE.md's "Persistent names" section and rule 17 name it, and the module-switch design's list of modules that cannot be switched off gains it.

In the module layers (`tests/Unit/Architecture/ModulesTest.php`) Groups uses Core only; Register uses Core and Groups; Work hours uses Core, Groups and Register. So rule 17's order becomes Core, then Groups, then Register, then Work hours. `REGISTER_OPEN`, which lets other modules name the `Group` model as the target of a relation (a project belongs to a group), and the test that nobody outside Register queries groups, both in `ModulesTest`, become the same rules for Groups. `ModuleSeamsTest` fixes the order of the demo seeders and of the menus; both gain Groups.

These move from Register to Groups:

1. The `Group` and `GroupMembership` models and their factories.
2. The creation of the `groups` and `group_memberships` tables, from Register's migrations (`create_register_tables`, the foreign keys, and `add_current_name_key_to_groups`) into Groups' own. There is no production data (ruling of 18 December), so the tables are reshaped where they are created, the released-migrations list is updated, and staging is rebuilt from the seeders.
3. `Register/Api/Groups.php` and `GroupWithdrawalChecks`, which become `Groups/Api/`. The API gains what work hours and Register now need: whether someone is a current member, who manages a group's members, and ending a person's memberships and roles on a date.
4. `Register/Contacts/GroupMemberships.php` (the membership relation and the sync the contact page uses) and the `LeaveGroupsOnWithdrawal` listener, which Groups registers against Core's `ContactWithdrawn`.
5. `GroupController` and its views, from `/register/groups` to `/groups`.
6. The `manage-groups` ability, with its key unchanged.
7. The groups part of `RegisterPersonalData`, which becomes `Privacy/GroupsPersonalData.php` with the "choose another convenor" blocker (now: another holder of the role).
8. The groups part of `RegisterSeeder`, and the tests.

Register keeps My details, the contact page, the leavers job and its report. It asks Groups for their group parts: a partial view for the groups on My details and the contact page, and the API for asking to join, cancelling, leaving, setting memberships directly, and ending them when someone leaves Bend.

## Data

`groups` keeps its columns. What changes are the rules a save checks, under a lock on the parent as `GroupController::store` does today:

1. There is exactly one current group of kind `committee`, the CC, and it has no parent. On an empty installation the page offers only "Add the Coordination Committee". The CC can be renamed but not withdrawn.
2. A focus group's parent is the CC.
3. A team's parent is the CC or a focus group, and nothing sits under a team.

Moving a team is an audited edit of its `parent_id`, allowed under rule 10 like a rename. A focus group cannot move. Withdrawing a group still needs it to have no current groups under it and to pass every `GroupWithdrawalChecks` check (work hours refuses while open projects hang off it), and it ends every membership and role in it that day.

`group_memberships` loses `group_role` and gains `state` (`requested` or `current`), `from_date`, `until_date`, `accepted_by` and `accepted_at`, and keeps its withdrawal columns. A person has at most one membership of a group that is requested, or current and not ended.

`group_roles` is new: `contact_id`, `group_id`, `role`, `represents_group_id`, `represents_contact_id` (exactly one of the two for a representative, neither for the other roles), `from_date`, `until_date`, and the withdrawal columns. Like the other two it uses `RecordsAudit` and `NeverDeleted`, and its role names are audit-safe.

## Pages

1. **Groups** (`/groups`), for everyone with `view-groups`: the tree, with each group's convenors and its representative on the CC, and, for those who may see them, member counts and waiting requests. Holders of `manage-groups` add, rename, move and withdraw groups here.
2. **A group's page** (`/groups/{id}`): its role holders with their dates; its members with theirs, for those who may see them; the waiting requests with accept and refuse; add a member and end a membership. Holders of `manage-group-roles` give and end roles here.
3. **The CC's page** is the same page for the CC, led by the three officer seats (an empty one says so) and the representatives, each with whom they represent.
4. **My details** (Register's page, Groups' partial): the tree with ask to join, waiting, cancel and leave, as described above.

## Tests and seed data

Unit tests for the tree rules (one CC, depth, what may sit under what, moving a team), for "current on a day" with back-dated "from" and "until" dates, and for who may manage a group's members (team convenor, focus-group convenor, a holder of `manage-any-group-members`, nobody on their own request). Feature tests for each page and ability; for asking, cancelling, accepting, refusing and leaving, with the emails and the fallback to `receive-join-request-emails`; for a role holder who cannot leave; for ending a membership ending its roles; for the leavers job ending memberships on the leaving date; and in work hours, for a plain member managing tasks, a non-member refused, a member's own task approved as added, the new-task email order, and the summary's grouping by focus group. The architecture tests check the new layer and names.

A seeder in `modules/Groups/Seeders/` builds the tree with Bend's own group names, which are not personal data, and made-up people: the CC with its three officers and representatives (one for a made-up housing organisation standing in for BENCH), the three focus groups with their teams, the Finance Team under the CC, a Built Environment Focus Group with no convenor whose Technical Team has its own CC representative, a person who convenes one team and represents another group, and a waiting join request. It also adds an Energy Resilience team under the CC, and the work-hours seeder gives that team a project. Like every seeder it refuses production.

## Before go-live

On production the holders of `manage-groups` and `manage-group-roles` build the tree by hand on the Groups page, then fill the officer seats and convenor roles, before neighbours start recording on 1 January. That is a note for the release checklist, not a seeder, because the real names of people in roles must not be in the code.

## Left to the builder

Column types and indexes; the wording of pages and emails; how the tree folds on a phone; whether the tree path in the record form is a grouped select or a search; the new keys of the two work-hours abilities; and the order in which the move and the new features land, as long as each pull request leaves the tests passing.
