# Picking a place in the groups tree a step at a time

Status: approved 2026-12-21 (#417)

## What is this for?

Posting a job, recording time and moving an entry each start with one long select: every group with every project, or every group, project and task, over a hundred lines once all teams have work. Finding "Building Team: Gutters" in that list means scrolling past every other team's. We split the choice into steps that each show only what is under the step before.

## What changes

1. **Three forms get a step picker:** Post a job (Group, Team, Project), Record time's task (Group, Team, Project, Task) and the Move pop-up's task (Group, Team, Task).
2. **The steps** are the Coordination Committee or a focus group; then "On the group itself" or one of its teams; then the project, "General jobs", or the task ("Project › Task" in the Move pop-up). On Record time the last step lists the project's tasks and "Something not on the list"; picking that shows the fields for the new task's name and scope, and the separate project field is not shown, since the steps already chose the project. The form sends it as `new:<project>`, which the request turns into "new" on that project (owner's correction, 2026-12-21).
3. **A step with only one choice is picked by itself**, so a focus group without teams goes straight to its projects.
4. **After a refused save** the pop-up or page comes back with all the steps set as they were.
5. **Without JavaScript** the page keeps today's single long select, so nothing breaks.

## How it is built

The form keeps its one real `<select>`, which is what it sends. It carries `data-picker="Group|Team|Project"`, and each option `data-steps`, a JSON list of its step names (`["Land","Greywater","Reed beds"]`) written by `Modules\WorkHours\Tasks\PickerSteps`. A shared script, `resources/ts/picker.ts`, hides the real select and draws one select per step in its place, labelled from `data-picker`, and fills in the real select's value when the last step is chosen. It runs on page load and on content htmx brings in, since the Move pop-up loads its list on demand. It is TypeScript because htmx would need a round trip and a route per step.

## Approaches we considered

- **Script in the browser over the options already on the page (chosen).** No waiting between steps, one small shared script, and the server and its validation stay as they are.
- **htmx fragments per step.** Server-rendered, but two new routes per form and a request for every step, and harder to restore after a refused save.
- **A search box over the long list.** Quick for someone who knows the name, no help for someone who does not.

## Left to the builder

The step selects copy the real select's classes. The first step keeps the form's existing label, renamed to the first step's name.
