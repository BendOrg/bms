# The NA Roll (#94)

Where this stands (16 December 2026): Built. How the owner's agent is stored changed with `2026-12-14-agent-contacts-design.md`. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

Short design, approved 14 December 2026.

## What we want and why

Section 166 of the *Community Land Management Act 2021* requires Bend to keep an NA Roll for every lot. BMS already knows each lot's owners and tenants, but not everything the Act asks for, and there is no page that shows the roll. We want the roll complete and printable by go-live, so that an officer can produce it on request and Bend can show it keeps what the Act requires.

## Goals

- Every owner and tenant on the roll has an address for service, or BMS shows their postal address in its place.
- An owner's agent and a tenancy's managing agent can be recorded.
- One page shows the roll as it is today, lot by lot, and prints cleanly.
- Data removal (#76) keeps the new roll data for as long as it keeps the rest.

## Non-goals

- Association interest notices and subsidiary body notices (sections 166(2)(e) and (f)). Bend keeps them outside BMS until we know more about them.
- A separate tenancy start date. The tenancy started when the tenant moved in; a lease renewed for the same tenant does not change it.
- A roll "as at" a past date, and any CSV. History is in the audit trail.
- Residents seeing the roll.

## Approaches

For the address for service we considered one per person and one per ownership or tenancy. We chose one per person: most people have one address for notices, and an owner of two lots gives it once.

For agents we considered linking an agent as a contact and recording it as text. We chose text on the record: agents are businesses officers type in, and keeping them out of the contact list keeps them out of the resident register and of data removal.

## What was decided

- `contacts.address_for_service`, an optional text of up to 500 characters like `address`. Officers edit it on the contact form; a person edits their own on My details, where they already edit their postal address. It is personal data in the audit trail (a personal slot, like `address`), and roll data for data removal: removal keeps it until the request finishes and wipes it then, together with the name, email and address.
- `lot_owners.agent` and `occupancies.managing_agent`, optional text of up to 500 characters ("name and address"). They are entered when an owner is added or a tenant moves in, and can be changed later by an officer with the right that manages ownerships or stays, through an audited change (like "receives the invoice" today). Removal leaves them alone: they name a business, not the person.
- `managing_agent` applies to tenants only: the form shows it only for the tenant role, and the server refuses it for other roles.
- The roll page, `/register/roll`, lists each lot (in lot number order) with its current owners (name, since, address for service or postal address, email, agent) and current tenants (name, since = moved in, address for service or postal address, managing agent). A line says "postal address" when no address for service is given. The page has a print layout (the `print:` classes the work-hours reports use) headed "NA Roll" with the date printed.
- A new ability `view-roll` ("See the NA Roll"), in the Register module, for Admin Team, Finance Team and Auditors. The Register page links to the roll for those who hold it.

## Left to the builder

- Wording of labels and hints, and where the agent fields sit on the existing forms.
- Whether an organisation's contact person shows on the roll line.
