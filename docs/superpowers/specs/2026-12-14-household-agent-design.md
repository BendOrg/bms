# The managing agent belongs to the household

Where this stands (16 December 2026): Built. How the agent is stored changed with `2026-12-14-agent-contacts-design.md`. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

Issue #103. A short design, approved on 14 December 2026.

## Why

Section 166 of the Community Land Management Act asks the NA Roll to record each tenant's managing agent, the real estate agency that manages the tenancy. Since #94 BMS keeps that agent as free text on each tenant's stay. But one agency manages a household's tenancy whoever lives there, so two tenants in one household could carry two different texts, and every new tenant starts with a blank one. We move the agent to the household, as a dated record, so the roll shows the same agent for every tenant of a household and the history of agents is kept.

## What we build

1. **A dated record, the household's managing agent.** It holds the household, the agent's name and address as free text (up to 500 characters, or empty for "no managing agent from this date"), and the date it applies from. The agent in force on a day is the latest record that applies from that day or earlier. A new record therefore ends the one before it without changing it, and nothing is deleted: a wrong record is withdrawn with a reason, like every other record.
2. **The lot page, per household.** The household's section shows "Managing agent: Bellingen Realty, 2 Hyde St (since 1 Feb 2027)", or "No managing agent", to the people who see agents today (officers, auditors and the lot's current owners). Officers with `edit-register` and the lot's current owners (gate `manage-tenancies-on`) can record a new agent with a from-date. An owner's change goes on the "Changes by owners" list as "Changed a managing agent", naming the household.
3. **The NA Roll** shows, on each tenant's row, the household's agent in force today.
4. **Moving a tenant in.** The officers' move-in form and the owner's wizard offer "Managing agent for this household (optional)" when the household has no agent in force on the moving-in date. Filled in, it records a household agent from the moving-in date.
5. **The stay's own field goes:** the `occupancies.managing_agent` column, its routes, forms and the role-help swap. Production has no data yet; staging gets a reset.

## Constraints

- A from-date may be in the past (owners keep their records late) and at most a year ahead, the same window as a move-in.
- Two records for one household with the same from-date are refused: "This household already has a managing agent from that date. Withdraw it first."
- The agent is an agency, not a resident. It is not personal data for removal (#76). The record's `withdrawn_by` points at a contact and is declared as an actor, like the other `*_by` columns.
- Every change is audited; records are withdrawn, never edited or deleted.

## Approaches

We considered keeping the agent on each stay and copying it to new tenants, which keeps the duplicates that caused the problem. A single undated column on the household is simpler, but loses the history the roll may need for a past date. The dated record keeps both the single source and the history, and was approved.

## Calls left to the builder

- Showing the full history of agents on the lot page is not needed; the audit trail has it.
- Whether the officers' move-in form also offers the household agent was our call: it does, so both paths work the same.
