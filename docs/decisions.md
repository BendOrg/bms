# Decisions

Where to find the rulings that shape BMS. A ruling settles a question the code cannot answer by itself: what to build, a rule from Bend's policies, an exception to a rule in `CLAUDE.md`. Most of them live in the dated designs and plans under `docs/superpowers/` and in GitHub issues; this file lists them in one place, newest first, with a line each and a link to where it is argued.

Add a line when a ruling is made: the date, the decision in a sentence, and a link to the issue, design or pull request that records it. Never change a line; when a ruling is overturned, add a new one that says so. Keep personal data out, and link only to the repository and its issues.

Bend's own rules (hours owed, rates, keeping periods) are not recorded here. They are settings in a policy version, with the decision that adopted them (`docs/superpowers/specs/2026-12-12-policies-design.md`).

| Date | Decision | Where |
| --- | --- | --- |
| 2026-12-17 | No automatic rollback when the smoke test after a deploy fails, for now: by then the migrations have run, and putting the old code back onto a migrated database can do more harm than staying in maintenance mode. To be looked at again with the production set-up (#291). | #291 |
| 2026-12-17 | On the officer's move-in form, as on the owner's, a visitor or house-sitter needs an expected end date (#279). | #279, `modules/Register/Http/Controllers/OccupancyController.php` |
| 2026-12-17 | A lot billed per person or per household shows on the overview the sum of its bills, each priced on its own, not its short × rate, so "To invoice" matches the shortfall list to the cent (#288). | `docs/superpowers/specs/2026-12-04-work-hours-design.md`, "How the hours owed are worked out", rule 6 |
| 2026-12-17 | A mover's owed and done hours on each lot are rounded on their own, and the lot where their latest stay in an owing role began takes the leftover hundredth of each, so the lots add up to "My hours" and to the hours done exactly (#288). | `docs/superpowers/specs/2026-12-04-work-hours-design.md`, "How the hours owed are worked out", rule 1 |
| 2026-12-17 | Every ability that changes something requires the view abilities of the pages it acts on; a group ticks them first. A change ability with no such view ability is listed, with the reason, in `tests/Unit/Architecture/ChangeAbilityPrerequisitesTest.php` (#285). | #285, `docs/release-notes.md`, "Change abilities need their view abilities" |
| 2026-12-17 | The audit fingerprint now covers who owns each personal slot. The formula was changed outright before go-live, with no older form kept, and staging is reset; once production holds a trail, the formula must never change without a versioned one (#175). | #175, `modules/Core/Audit/AuditTrail.php` |
| 2026-12-17 | The recipient of a bill is stamped on it when it is made: each billed work-hours line keeps the contact it went to, and a final account who received the household's bills when it was raised. The "receives bills" and "receives invoice" ticks stay undated; live figures read them as they are today (#191). | #191, `docs/superpowers/specs/2026-12-04-work-hours-design.md`, "How the hours owed are worked out", rule 5 |
| 2026-12-17 | A system admin can change someone else's log-in email after they have set a password, with a reason; it counts at once, is audited, tells the old and the new address and ends their sessions. Nobody does it for their own log-in (#313, amends ruling G3). | #313, `modules/Register/Http/Controllers/ContactController.php`, `modules/Core/Logins/ChangeLoginEmail.php` |
| 2026-12-17 | Who signs a policy can never be changed once a version of it is accepted (#177). | #177, `modules/Core/Http/Controllers/PoliciesController.php` |
| 2026-12-17 | No nightly audit-check email; `bms:audit-check` and the *Audit trail* page run the check on demand (#55, closed). | #55 |
| 2026-12-17 | Invoiced work-hour records keep the payers' names; a data removal leaves `wh_period_bill_lines` alone (#202). | #202 |
| 2026-12-17 | A vacant lot's hours are split by the days each owner held it; a seller owes for their days, a buyer from the day they bought, and days with no owner fall on nobody. Carry-over follows the same rule (#209). | `docs/superpowers/specs/2026-12-04-work-hours-design.md`, "How the hours owed are worked out", rule 3 |
| 2026-12-17 | With `wh.household_offset` on, a person who owes nothing still counts towards their housemates; each person's spare hours are spent once, on a housemate or a vacant lot (#197). | `docs/superpowers/specs/2026-12-04-work-hours-design.md`, "How the hours owed are worked out", rules 2 and 3 |
| 2026-12-16 | Released migrations are frozen: a change to the schema is a new migration, and a test holds the released ones to their SHA-256 (#242). | `CLAUDE.md` rule 15, `CONTRIBUTING.md` |
| 2026-12-16 | Hours belong to people, not households; a household cannot be switched off from work hours, only a person exempted. | `docs/superpowers/specs/2026-12-04-work-hours-design.md`, "How the hours owed are worked out" |
| 2026-12-16 | The migrations were squashed into one baseline before go-live (#174). | `docs/release-notes.md`, "The migration baseline" |
| 2026-12-15 | Two fields may be written in place, an exception to rule 10: `two_step_logins.last_used_step` and `two_step_recovery_codes.used_at`. | `docs/superpowers/specs/2026-12-15-two-step-login-design.md`, "How is it stored?" |
| 2026-12-15 | Owners record who lives on their lot, and see its work hours. | `docs/superpowers/specs/2026-12-15-owners-manage-household-moves-design.md` |
| 2026-12-14 | An owner's change to the tenancies on their lot counts at once; officers check it afterwards on a list. | `docs/superpowers/specs/2026-12-14-owner-tenancies-design.md`, "What was decided" |
| 2026-12-14 | The NA Roll page, with an address for service and managing agents (#94). | `docs/superpowers/specs/2026-12-14-na-roll-design.md`, "What was decided" |
| 2026-12-14 | Managing agents are organisation contacts, and the agent belongs to the household (#105). | `docs/superpowers/specs/2026-12-14-agent-contacts-design.md`, `docs/superpowers/specs/2026-12-14-household-agent-design.md` |
| 2026-12-13 | BMS keeps no dates of birth; children are exempted instead (#95). | `docs/superpowers/specs/2026-12-13-no-birth-dates-design.md`, "What was decided" |
| 2026-12-13 | Fine-grained abilities in code, access groups set up in BMS, no root log-in in `.env`; recovery is `bms:make-system-admin` over SSH. | `docs/superpowers/specs/2026-12-13-access-groups-design.md`, "Calls made in this design" |
| 2026-12-13 | "Forgot your password?" links last 24 hours, and invitations point to it instead of carrying a link. | `docs/superpowers/specs/2026-12-13-forgot-password-design.md`, "Calls made in this design" |
| 2026-12-13 | How a person's data is removed, and why the audit trail shows names as they were at the time. | `docs/superpowers/specs/2026-12-13-data-removal-design.md` |
| 2026-12-12 | Policies come in versions: a version holds every setting, is reviewed by a second person and carries three dates. | `docs/superpowers/specs/2026-12-12-policies-design.md`, "What we decided" |
| 2026-12-12 | A module is switched off and on with an audited switch row, never by configuration. | `docs/superpowers/specs/2026-12-12-module-switch-design.md`, "Approaches we considered" |
| 2026-12-07 | One `contacts` table for every person and organisation, which is also what people log in with. | `docs/superpowers/specs/2026-12-07-contacts-design.md`, "How we build it" |
| 2026-12-04 | Work hours are set per period, not per month, with one rate per hour. | `docs/superpowers/specs/2026-12-04-work-hours-design.md`, "Settings" |
| 2026-12-03 | The rulings made while planning Core and the register (some since replaced by access groups and contacts). | `docs/superpowers/plans/2026-12-03-core.md` and `docs/superpowers/plans/2026-12-03-register.md`, "Rulings made while planning" |
| 2026-12-03 | The rebuild follows the real dependencies between modules, in phases, with rules as dated policy settings. | `docs/superpowers/specs/2026-12-03-bms-rebuild-design.md` |

Which design is current for each part is in `docs/current-state.md`.
