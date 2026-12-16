# Security

BMS holds the personal details of Bend's residents, so we want to hear about any weakness in it.

## Reporting a problem

Report it privately, never in a public issue or pull request:

- on GitHub, in this repository's Security tab, "Report a vulnerability" (private vulnerability reporting; to confirm it is switched on for the repository), or
- by telling one of the developers or a member of the committee directly.

Say what you found, where, and how to see it happen. Do not try it on the live site beyond what shows the problem, and never look at or copy residents' data to prove it. Staging (`phoenix.bend.org.au`) holds made-up data only and is the place to try things.

We answer within a week, and tell you what we will do and when it is fixed.

## What we do with it

The developers fix it on a branch and release it as usual (`CONTRIBUTING.md`). If residents' data may have been exposed, we follow "After a suspected breach" in `docs/operations.md`, and the committee decides whom to tell.

Only the newest release, the one on `bms.bend.org.au`, gets fixes.
