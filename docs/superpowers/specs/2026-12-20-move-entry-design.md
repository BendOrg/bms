# Moving an entry to another task

Design, 20 December 2026. A small change, built (#417).

## Why do we need it?

Some people file their hours under the wrong task, or under no task at all, and are not savvy enough to fix it themselves. The import of the old BMS adds 257 entries (647 hours) that had no category and now sit in a focus group called "Uncategorised". As long as the number of hours does not change, the people concerned do not mind a work-hours admin filing their entries in the right place. The General Meeting then sees real figures for each focus group and team.

## What may change, and when?

An entry's task, and nothing else: the person who did the work, the person credited, the date and the hours stay as they are. A move is an audited change to the entry itself, not a withdrawal and a new entry (owner's ruling, 20 December 2026). This is an exception to rule 10, and `docs/decisions.md` records it.

A move is allowed only in a period that is not billed. To fix an entry in a billed period, the Treasurer withdraws the period's billing mark first, and marks the period billed again afterwards. Most of the imported "Uncategorised" entries are in billed periods (2016 to June 2026), so this is the way to file them.

The new task must be approved and not declined or completed, so the entry keeps counting and no lot's figures change. A withdrawn entry cannot be moved.

## Approaches

We considered three ways, and the owner chose the first:

1. A "Move" button on each row of the period's task page, opening a pop-up with the task picker. One entry at a time, each move deliberate.
2. Ticking several rows and moving them together. Faster for a pile, but more to build, and one wrong pick moves all of them.
3. A page only for the "Uncategorised" entries. It would not help with an entry filed in the wrong place next year.

## How it works

The period's task page (`/work-hours/periods/{start}/tasks/{task}`) gets a "Move" button on each current entry, for someone holding the new ability `move-wh-entries` ("Move entries to another task"; granted in the starter groups to the Finance Team and the Admin team, which for this also gets `view-wh-periods`, since the move requires it; a system admin can add it to any other access group). The button opens a pop-up (`<x-dialog ... button>`) with the same focus group, project and task choice that Record time uses, listing only approved, open tasks. Saving moves the entry and returns to the same page, where the entry is gone from the list. A refused save opens the pop-up again with its message.

The move is one audited save of the entry through its model, which writes the audit entry with the old and new task. No mail goes to anyone.

## Where do admins find the entries?

Today nothing lists the tasks a period's hours were done on: a task's entries page is reached only from the report of hours on unapproved tasks and from the possible doubles. So the change adds a page of its own, "Tasks this period" (`/work-hours/periods/{start}/tasks`, route `wh.periods.tasks`, for someone holding `view-wh-periods`). It lists every task with hours that count in the period, approved or not, grouped by focus group (the committee and each focus group as a heading, most hours first, like the GM summary), each row naming team, project and task with its hours and number of entries, and linking to that task's entries page. "Uncategorised" appears there like any other group. The page has the same period picker as the GM summary, beside its heading, and the period overview links to it next to "Hours on unapproved tasks". The task's entries page links back to it.

## The period overview's menu

The owner asked, with this change, for the row of links at the top of the period overview (previous and next period, Shortfall list, Hours on unapproved tasks, GM summary, Possible doubles, Print) to become a menu of buttons that is easier to read and use. The period is chosen with the same picker the GM summary has, beside the page heading on the right, in place of the previous and next links (owner's ruling: the same switcher on every period page). Below the heading, the period's pages are each a secondary button (`<x-button variant="secondary" size="sm" href=...>`): Shortfall list, Tasks this period, Unapproved tasks, Possible doubles and GM summary, with Print as the outline button at the end of the row. Unapproved tasks shows its hours and Possible doubles its count as a badge on the button, amber while there is something to look at, grey at nothing. Each button shows only to someone who may open its page, as the links do today.

## Builder's calls

- The page's buttons sit in a new last column; a withdrawn entry shows none.
- The person whose entry moved sees the new task on My hours. Nothing else tells them.

## Not in this change

Moving several entries at once, moving hours between people, and changing the hours or date of an entry.
