#!/usr/bin/env bash
# Sets up labels, milestones, the BMS project board and the phase/task issues
# on BendOrg/bms. Safe to run again: anything that exists is skipped.
set -euo pipefail

REPO="BendOrg/bms"
OWNER="BendOrg"
README="https://github.com/$REPO/blob/develop/For%20Carsten/prototype/README.md"

say() { echo "$*" >&2; }

ensure_label() { # name colour description
  local have; have=$(gh api "repos/$REPO/labels?per_page=100" --paginate --jq '.[].name')
  if grep -Fxq "$1" <<<"$have"; then
    say "label $1: exists, skipped"
  else
    gh label create "$1" --repo "$REPO" --color "$2" --description "$3" >/dev/null
    say "label $1: created"
  fi
}

ensure_milestone() { # title due-date
  local have; have=$(gh api "repos/$REPO/milestones?state=all&per_page=100" --jq '.[].title')
  if grep -Fxq "$1" <<<"$have"; then
    say "milestone $1: exists, skipped"
  else
    gh api "repos/$REPO/milestones" -f title="$1" -f due_on="${2}T12:00:00Z" >/dev/null
    say "milestone $1: created"
  fi
}

ISSUE_CACHE=""   # lines of "number<TAB>title", loaded once (see "issues" below)
issue_number() { # exact title -> number, or empty
  awk -F'\t' -v t="$1" '$2 == t { print $1; exit }' <<<"$ISSUE_CACHE"
}

ensure_issue() { # title body labels milestone -> prints number
  local n
  n=$(issue_number "$1")
  if [ -n "$n" ]; then
    say "issue #$n $1: exists, skipped"
  else
    local url
    url=$(gh issue create --repo "$REPO" --title "$1" --body "$2" --label "$3" --milestone "$4")
    n=${url##*/}
    ISSUE_CACHE="$ISSUE_CACHE$n"$'\t'"$1"$'\n'
    say "issue #$n $1: created"
  fi
  echo "$n"
}

ALL_ISSUES=""

link_sub() { # parent child
  local cid have
  have=$(gh api "repos/$REPO/issues/$1/sub_issues" --paginate --jq '.[].number')
  if grep -Fxq "$2" <<<"$have"; then
    say "sub-issue #$2 of #$1: exists, skipped"
  else
    cid=$(gh api "repos/$REPO/issues/$2" --jq .id)
    gh api -X POST "repos/$REPO/issues/$1/sub_issues" -F sub_issue_id="$cid" >/dev/null
    say "sub-issue #$2 of #$1: linked"
  fi
}

# --- labels ---------------------------------------------------------------
for m in core:0b5394 register:1d76db workhours:0e8a16 electricity:fbca04 budget:d93f0b \
         capitalworks:b60205 sapphs:5319e7 debtors:c2e0c6 tax:bfd4f2 reporting:f9d0c4 \
         xero:13b6e7 foundation:6f42c1 groups:006b75; do
  ensure_label "module:${m%%:*}" "${m##*:}" "Module: ${m%%:*}"
done
ensure_label "type:phase"   "0052cc" "A phase: a group of tasks"
ensure_label "type:feature" "1d76db" "A feature or task"
ensure_label "type:bug"     "d73a4a" "Something is wrong"
ensure_label "type:chore"   "cfd3d7" "Housekeeping"
ensure_label "needs-spec"   "e99695" "Waiting for documents before it can be specified"
ensure_label "stretch"      "fef2c0" "Can slip past go-live if time runs short"

# --- milestones -----------------------------------------------------------
ensure_milestone "M1 Go-live" 2027-01-01
ensure_milestone "M2 Budget season" 2027-03-01
ensure_milestone "M3 Full system" 2027-05-01

# --- project board --------------------------------------------------------
PNUM=$(gh project list --owner "$OWNER" --format json --jq '.projects[] | select(.title=="BMS") | .number' | head -n1)
if [ -z "$PNUM" ]; then
  # "gh project create" fails on some gh versions, so call the API directly.
  OID=$(gh api "orgs/$OWNER" --jq .node_id)
  gh api graphql -f query='mutation($o:ID!){createProjectV2(input:{ownerId:$o,title:"BMS"}){projectV2{number}}}' -f o="$OID" >/dev/null
  PNUM=$(gh project list --owner "$OWNER" --format json --jq '.projects[] | select(.title=="BMS") | .number' | head -n1)
  say "project BMS #$PNUM: created"
else
  say "project BMS #$PNUM: exists, skipped"
fi
LINKED=$(gh api graphql -f query='query($o:String!,$n:Int!){organization(login:$o){projectV2(number:$n){repositories(first:50){nodes{nameWithOwner}}}}}' \
     -f o="$OWNER" -F n="$PNUM" --jq '.data.organization.projectV2.repositories.nodes[].nameWithOwner')
if grep -Fxq "$REPO" <<<"$LINKED"; then
  say "project link: exists, skipped"
else
  gh project link "$PNUM" --owner "$OWNER" --repo "$REPO" >/dev/null
  say "project link: created"
fi

# Status field: Todo, In progress, In review, Done
FIELD_JSON=$(gh api graphql -f query='query($o:String!,$n:Int!){organization(login:$o){projectV2(number:$n){id field(name:"Status"){... on ProjectV2SingleSelectField{id options{name}}}}}}' -f o="$OWNER" -F n="$PNUM")
PID=$(echo "$FIELD_JSON" | jq -r .data.organization.projectV2.id)
FID=$(echo "$FIELD_JSON" | jq -r .data.organization.projectV2.field.id)
if jq -r '.data.organization.projectV2.field.options[].name' <<<"$FIELD_JSON" | grep -Fxq "In review"; then
  say "status option In review: exists, skipped"
else
  gh api graphql -f query='mutation($f:ID!){updateProjectV2Field(input:{fieldId:$f,singleSelectOptions:[
    {name:"Todo",color:GRAY,description:"Not started"},
    {name:"In progress",color:YELLOW,description:"Being worked on"},
    {name:"In review",color:ORANGE,description:"Waiting for review"},
    {name:"Done",color:GREEN,description:"Finished"}]}){projectV2Field{... on ProjectV2SingleSelectField{options{name}}}}}' -f f="$FID" >/dev/null
  say "status options: set to Todo, In progress, In review, Done"
fi

add_to_board() { # issue number
  local url="https://github.com/$REPO/issues/$1"
  if grep -Fxq "$1" <<<"$BOARD_CACHE"; then
    say "board item #$1: exists, skipped"
  else
    gh project item-add "$PNUM" --owner "$OWNER" --url "$url" >/dev/null
    BOARD_CACHE="$BOARD_CACHE$1"$'\n'
    say "board item #$1: added"
  fi
}

# --- issues ---------------------------------------------------------------
ISSUE_CACHE=$(gh api "repos/$REPO/issues?state=all&per_page=100" --paginate \
  --jq '.[] | select(.pull_request | not) | "\(.number)\t\(.title)"')$'\n'
# (gh project item-list trips GitHub's query-cost limit with many items, so ask for just the numbers)
BOARD_CACHE=$(gh api graphql --paginate -f query='query($o:String!,$n:Int!,$endCursor:String){organization(login:$o){projectV2(number:$n){items(first:100,after:$endCursor){pageInfo{hasNextPage endCursor}nodes{content{... on Issue{number}}}}}}}' \
  -f o="$OWNER" -F n="$PNUM" --jq '.data.organization.projectV2.items.nodes[].content.number')$'\n'

# phase "Title" milestone "module labels (comma)" extra-labels "summary"
# then task lines on stdin: title|anchor|stretch|summary[|module label overriding the parent list]
# Issues are found by their exact title, so never change a title here (the Core
# phase's "Eight access levels" stays, though access groups replaced the levels):
# a new title makes a second issue on the next run.
phase() {
  local title="$1" ms="$2" mods="$3" extra="$4" summary="$5" labels parent n body line
  labels="type:phase,$mods"; [ -n "$extra" ] && labels="$labels,$extra"
  parent=$(ensure_issue "$title" "$summary

Milestone: $ms. The tasks are linked below as sub-issues." "$labels" "$ms")
  add_to_board "$parent"
  while IFS='|' read -r t anchor stretch desc own; do
    [ -z "$t" ] && continue
    labels="type:feature,${own:-$mods}"; [ -n "$extra" ] && labels="$labels,$extra"
    [ "$stretch" = "stretch" ] && labels="$labels,stretch"
    if [ -n "$anchor" ]; then
      body="$desc

Prototype: [README, relevant section]($README#$anchor)
Part of #$parent."
    else
      body="$desc

Waiting for documents.
Part of #$parent."
    fi
    n=$(ensure_issue "$t" "$body" "$labels" "$ms")
    link_sub "$parent" "$n"
    add_to_board "$n"
  done
}

M1="M1 Go-live"; M2="M2 Budget season"; M3="M3 Full system"

phase "Foundation" "$M1" "module:foundation" "" \
"Get the project running so everything else can be built on it: the Laravel app, front-end tooling, tests, deployment and the team conventions." <<'T'
Laravel + Sail skeleton|how-its-built||Laravel app running in Docker with Sail, so both of us work the same way.
Vite with Tailwind, TypeScript, htmx|how-its-built||Front-end build set up with Vite, Tailwind, TypeScript and htmx.
CI tests|checks||Tests run automatically on every pull request.
Deploy to staging and production|how-its-built||Deploy workflow to the cPanel servers, staging first, then production.
CLAUDE.md and conventions|how-its-built||Write CLAUDE.md and the team conventions so Claude and people follow the same rules.
T

phase "Electricity calculation engine" "$M1" "module:electricity" "" \
"Port the treasurer's factor-method electricity calculation. It needs neither the database nor log-ins, so it can run alongside the foundation." <<'T'
Port the factor-method calculation|electricity||Port the treasurer's Python calculation to PHP with no database needed.
Fixture test of 142 figures against the Oct 2026 quarter|electricity||Test the port against the prototype's fixture: all 142 expected figures must match.
T

phase "Core" "$M1" "module:core" "" \
"Log-ins, access groups, policy settings, the audit trail and backups: what every other module relies on." <<'T'
Log-ins and bulk invitations|log-ins||Members log in; the Secretary can invite many people at once.
Eight access levels|who-sees-what||Who sees what: access groups, which replaced the eight access levels.
Dated policy settings|policy-settings-no-rules-in-the-code||Rules live in settings with effective dates, not in code.
Audit trail with fingerprint chain, nightly check and fingerprint email|audit-trail-for-the-finance-team-and-the-external-auditor||Every change is recorded in a fingerprint chain, checked nightly, with the fingerprint emailed.
Nightly backups|backups||Automatic nightly backups of the database.
T

phase "Register" "$M1" "module:register" "" \
"Contacts, lots and households, and the screens the Secretary types the register in through." <<'T'
People, lots and households|who-lives-where-register||The data model for contacts, lots and households.
Entry screens for the Secretary|who-lives-where-register||Screens for the Secretary to enter and change the register.
My details|who-lives-where-register||Contacts see and update their own details.
Stays as visitor or house-sitter|who-lives-where-register|stretch|Record stays as a visitor or house-sitter.
T

phase "Work hours" "$M1" "module:workhours" "" \
"Recording time, group task lists, the period overview and the shortfall CSV." <<'T'
Recording time|work-hours||Members record the hours they work.
Group task lists and approvers|work-hours-carry-over-and-group-approvals||Groups keep task lists and have approvers who sign hours off.
Period overview and shortfall CSV|work-hours||Overview of hours per period, and a CSV of shortfalls.
Paper sheets|work-hours-on-paper|stretch|Support for hours recorded on paper sheets.
Double-entry checks|double-entries-work-hours|stretch|Catch hours entered twice.
Carry-over|work-hours-carry-over-and-group-approvals|stretch|Carry unused hours over to the next period.
Job board|projects-and-the-job-board-work-hours|stretch|A board of projects and jobs members can pick up.
T

phase "Electricity screens" "$M1" "module:electricity" "" \
"The screens around the electricity calculation: readings, quarter run, sign-off, bills and the MYOB file." <<'T'
Meter readings by phone|electricity||Enter meter readings from a phone.
Starting readings and credits|net-producers-electricity-credit||Enter the starting readings and credits for each meter.
Quarter calculation and second-person sign-off|electricity||Run the quarter calculation; a second person signs it off.
Household bills|electricity||Produce the electricity bill for each household.
Invoice lines CSV for MYOB|electricity||Export the invoice lines as a CSV that MYOB can import.
T

phase "Budget & levies" "$M2" "module:budget" "needs-spec" \
"Budget entry for focus groups and the levies that follow from it. Waiting for documents." <<'T'
Budget & levies (needs-spec placeholder)|||Placeholder: draft from the prototype's budget module once documents arrive.
FY26 budget import|||Import the FY26 budget as a starting point.
Budget line to Xero account mapping|||Table that maps each budget line to one Xero account.
T

phase "Capital works plan" "$M2" "module:capitalworks" "needs-spec" \
"The capital works plan that budget lines link to. Waiting for documents." <<'T'
Capital works plan (needs-spec placeholder)|||Placeholder until the documents arrive.
T

phase "Xero API integration" "$M3" "module:xero" "needs-spec" \
"Full Xero integration through its API: invoices, payments and reimbursements. Waiting for documents." <<'T'
Xero API: invoices, payments, reimbursements (needs-spec)|||Placeholder until the documents arrive.
T

phase "Sapphs, money owed, tax, GM reports" "$M3" "module:sapphs,module:debtors,module:tax,module:reporting" "needs-spec" \
"Sapphs, money owed, tax and the reports for the general meeting. Waiting for documents." <<'T'
Sapphs (needs-spec placeholder)|||Placeholder until the documents arrive.|module:sapphs
Money owed (needs-spec placeholder)|||Placeholder until the documents arrive.|module:debtors
Tax (needs-spec placeholder)|||Placeholder until the documents arrive.|module:tax
GM reports (needs-spec placeholder)|||Placeholder until the documents arrive.|module:reporting
T
