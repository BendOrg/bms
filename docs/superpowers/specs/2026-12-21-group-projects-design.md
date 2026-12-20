# A group's projects on its own page

Status: approved 2026-12-21, built (#417)

## What is this for?

A convenor who opens their team's page sees the team's members and convenors, but not its work. To see or add a project they have to go to Task lists and find their group among all the others. We put the group's projects on the group's own page, with the buttons to add one, rename one, add a task and complete a project, so a convenor can look after their team in one place.

## What changes

1. **A Projects section on a team's or focus group's page.** It lists the group's open projects (not completed, not withdrawn), each with its open tasks, the same rows Task lists shows. The committee holds no projects, so its page gets no section.
2. **Add a project** is a button at the top of the section, its form in a pop-up with only a name; the group is the page's group. It posts to the existing `wh.projects.store`, which already checks `manage-group-tasks`.
3. **Each project has Add a task, Rename and Complete the project** behind buttons, in that order. Add a task and Complete use the existing routes.
4. **Rename** is new: `POST /work-hours/projects/{project}/rename` (`wh.projects.rename`). It changes the name only, by an audited save, checked by `manage-group-tasks` on the project's group. It refuses a blank name, a name over 120 characters, and a completed or withdrawn project. It is allowed in any period, billed or not, because a name does not change whose figures count where. This is an exception to rule 10 ("withdrawn, never edited"), recorded in `docs/decisions.md` as the owner's ruling of 2026-12-21.
5. **After a save on the group page**, the person lands back on the group page at that project, not on Task lists. The forms send a `back` field naming the group page; the controller only accepts the group page of the project's own group, so it cannot be used to send anyone elsewhere.

## Who sees what

Anyone who may see the group page sees its projects and tasks. Only those who pass `manage-group-tasks` for the group see the buttons, as on Task lists.

## How it is built

Groups is below Work hours (rule 17), so the group page gets a page slot, `groups.group`, after its member list, and Work hours fills it from `WorkHours/Groups/GroupPages.php` with a view `workhours::groups.projects`. The slot passes the group; Work hours loads the projects and decides the buttons.

## Approaches we considered

- **Rename only (chosen).** Safe in any period, small.
- **Rename and move to another team.** Moving a project moves all its past hours to the other team on the GM summary, billed periods included, so it would need the "unbilled only" guard that blocks nearly every move. Not now.
- **Link to Task lists instead of a section.** Cheapest, but the convenor still has to find their group among the others, which is what this is meant to remove.

## Left to the builder

The exact wording of the help line and empty state ("This group has no open projects."), and reusing Task lists' task row partial rather than drawing a new one.
