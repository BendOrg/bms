# Agents as organisation contacts (#105)

Where this stands (16 December 2026): Built. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

Status: approved 14 December 2026. A short design; it changes how #94 (owner's agent) and #103 (household managing agent) store an agent.

## Why change it?

Since #94 and #103 an agent is a line of free text: "Bellingen Realty, 2 Hyde St". The section 166 roll needs the agent's name and address, and in practice we also want the person at the agency, a phone number and an email. One agency often acts for several lots, so as text the same details are typed again and again, and a change of office means finding and editing every copy.

So we store an agent as an organisation contact. A contact already has every field we need, data removal and the audit trail already handle organisations, and a change of address on the contact shows everywhere the agency is linked.

## Approaches

We considered three ways.

1. **Structured text on each record**: five columns on `lot_owners` and five on `household_agents`. Quick to build, but the same agency is still typed on every record, and nothing ties the copies together.
2. **Organisation contacts, found by email first**, as in the owner's tenant wizard. No owner sees which agencies other lots use, but owners must know the agency's exact email.
3. **Organisation contacts, picked from a list** of agencies already in use, or added new. Carsten picked this one: agencies are businesses, the list makes the common case one click, and seeing which agencies other lots use is acceptable.

## What gets built

**Fields.** The pop-up asks for Agency name (required), contact first name, contact last name, service address (required), phone and email. They are the contact's own fields: `organisation_name`, `first_name`, `last_name`, `address_for_service`, `phone`, `email`. The Act asks for the agent's name and address, which is why those two are required.

**Storage.**
- `household_agents` keeps its dates and its withdrawal and gets `agent_contact_id` (nullable) in place of its text. A dated record without a contact still means "no managing agent from this date".
- `lot_owners` gets `agent_contact_id` (nullable) in place of its `agent` text. The ownership already carries its own dates, so a change is an audited update, as today.
- Both text columns are dropped without copying: production has no data yet, and staging is reset after the merge.

**The pop-up.** "Add a managing agent" on a household and "Add an agent" / "Change agent" on an ownership open a native `<dialog>`, opened by a small TypeScript helper (htmx cannot open a modal). It offers:
- **Pick an agency**: every organisation contact that is, or was, linked as an agent, shown as "Agency name (contact person)", sorted by agency name.
- **New agency**: the six fields above. Saving creates the organisation contact and links it in one step.
- For a household, the "from" date, as today.

**Who may do what.**
- Officers (`edit-register`) and the lot's current owners (the `manage-tenancies-on` check from #99) may pick an agency or add a new one.
- An owner may edit an existing agency's details when every current link to it is on a lot they own today. "Current" means in force today or dated ahead; past links do not count. Co-owners of the same lot both count as owners of that lot. Otherwise the owner sees the details read-only, with "Other lots use this agency. Ask the Admin Team to change its details."
- Officers can always edit an agency, in the pop-up or on its contact page.
- Every owner change (pick, add, edit) is audited and goes on "Changes by owners" with the old and new values.

**Where it shows.**
- The lot page: "Managing agent: Bellingen Realty (Jo Smith), 2 Hyde St, since 1 Feb 2027". The owner's agent on the ownership line in the same form, for officers and the lot's owners only (as in #94).
- The NA Roll: the agency name, contact person and service address, or its postal address marked "(postal address)" when no service address is given.
- The agency's contact page: a section "Agent for" listing the lots and households it acts for today.

**Data removal.** One new blocker: an agency that is a current agent of any ownership or household must be replaced there first.

## Left to the builder

- Where the TypeScript helper lives in `resources/ts/` and how it binds to the trigger buttons, within the project's strict TypeScript rules.
- The exact wording of the "Agent for" section and of validation messages, following existing pages.
- Whether the move-in field from #103 ("Managing agent for this household (optional)") becomes a button opening the same pop-up or a select with "New agency" fields inline; either is fine as long as it uses the same rules.
