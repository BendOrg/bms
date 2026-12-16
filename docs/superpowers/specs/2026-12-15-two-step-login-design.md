# Two-step log-in (design)

Where this stands (16 December 2026): Built. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

Status: approved, 15 December 2026. Builds on the log-in, access-groups and forgot-password work (#88, #90).

Organisations in Australia are being broken into at a rate we have not seen before, and BMS holds sensitive information about the residents of Bend: names, addresses, phone numbers, tenancies, the NA Roll and the audit trail of every change. Today a password is all anyone needs to see it. Passwords get reused, guessed and stolen, and the mailbox that "Forgot your password?" sends its link to can be broken into as well. With this change a log-in also asks for a six-digit code from an authenticator app on the person's phone, so a stolen password, or a stolen password together with a stolen mailbox, is no longer enough to get in. Everyone who can see or change other people's details must use it; every other resident may.

## What do we want, and what must it never do?

We want as many people as possible on two-step log-in, and the system as safe as we can make it before go-live. That shapes three rules which go further than most sites:

1. Once a person has two-step log-in, they keep it. Nobody switches it off for themselves, whether or not they still need it. A resident who leaves Finance Team for Residents keeps it.
2. Who must use it follows from what they can do. Every ability needs two-step log-in unless it is marked as self-service, and anyone holding an ability that is not self-service, through any group, must use it. System admins always must. There is no switch on an access group.
3. The second step never goes through email. "Forgot your password?" already sends its link to the person's mailbox, so a code sent there would give anyone who has the mailbox both steps.

It must never be a way around the hardening already in place (Turnstile, the per-address pause, IP blocks), and it must never let a log-in reach any page before the second step is done. A resident for whom it is optional should not be nagged: they see it only on My details.

These are outside this change: passkeys (fingerprint or face unlock), which few residents know and which we may add later; codes by SMS or email; "remember this computer"; and a switch on access groups.

## Which ways did we consider?

There were two questions: what kind of second step, and how to build it.

For the second step we looked at an authenticator app (TOTP, the six-digit code that changes every 30 seconds), at passkeys, and at both. Passkeys are the strongest, because a fake log-in page cannot capture them, but they need a WebAuthn library, they behave differently on shared family computers and old phones, and most residents have never heard of them. An authenticator app works on any phone, offline, and stops the attacks we are worried about: reused passwords, password lists tried in bulk, and stolen mailboxes. We chose the authenticator app alone. Emailed codes were ruled out by rule 3 above.

For deciding who must use it we looked at a switch on each access group, at a mark on each ability, and at both. A switch is simple, but someone can tick "See the contacts" on a group and forget the switch, and that group then reads resident details with a password alone. A mark on the ability cannot be forgotten. We chose the mark alone. Our first list marked ten sensitive abilities, but checking it against the rule "reads or changes other people's details" turned up ten more that fit and were missing, such as "See exemptions", whose reasons can be health matters. A list kept by hand will drift like that again with every new module, so we turned the mark around: every ability needs two-step log-in by default, and only abilities marked as self-service do not. An ability someone forgets to mark is then locked, which is the safe way to fail.

For a lost phone we looked at a system admin resetting it, at two officers agreeing as they do for a data removal, and at a reset only over SSH. We chose a reset by one system admin, with a reason, an audit entry and a mail to the person, so that a reset nobody asked for is noticed.

For building it we looked at Laravel Fortify's two-factor feature, at writing the TOTP check ourselves, and at two small libraries with our own screens. Fortify brings its own log-in pipeline, so we would lose or rebuild the Turnstile check, the pause, the IP blocks and the audit entries that `LoginController` has, and its "disable two-factor" action goes against rule 1. Writing TOTP ourselves is about forty lines, but they would be security code nobody else has tested, and we would still need a QR library. We chose the libraries: `pragmarx/google2fa` checks the codes and `bacon/bacon-qr-code` draws the QR code on our own server. Both are pure PHP and run on the shared host. Everything else is ours, in the Core module.

## Who must use it?

`AbilityDefinition` gets a new flag, `selfService`, false unless a definition says otherwise. An ability is self-service when it touches only the person's own records, or those of people they look after or rent to. Every other ability needs two-step log-in. Today six abilities are self-service:

- Core: `edit-my-details` (Change my own details).
- Register: `manage-own-tenancies` (Move tenants in and out of a lot you own).
- Work hours: `record-own-hours`, `add-task`, `use-board`, `manage-convened-group-tasks`.

Object rules (`see-person`, `see-lot` and the like) are checked per record and cannot be ticked, so they play no part. A later module that adds an ability gets the lock without doing anything, and marks it self-service only when it fits the rule above; a reviewer checks that mark like any other access decision.

A contact needs two-step log-in when they are a system admin, or when they hold an ability that is not self-service and that they can actually use. An ability whose module is switched off counts for nobody, because the central `Gate::before` check already refuses it to everyone. A leaving user's abilities do not count either, because `LeavingUserLimits` keeps them to their own pages. Switching a module on opens no window for a password alone: the need is checked on every request, so a person who needs two-step log-in because of the module is sent to set-up on their next click, before they reach anything. A leaving user who has had two-step log-in keeps it like everyone else, so `LeavingUserLimits` lets them reach the set-up pages after a reset. With today's starter groups everyone in Finance Team, Admin Team, Bookkeepers, Convenors and Auditors needs it. Residents and House-sitters hold only self-service abilities, so for them it is optional.

Wherever abilities are listed (the access group's page, the tick list), an ability that needs two-step log-in shows a small yellow lock after its name, with the text "Needs two-step log-in" for screen readers and as a tooltip. An access group's page says, when it holds such abilities, "Members must use two-step log-in because of: See the contacts, See the NA Roll". The lock is an inline SVG coloured with Tailwind, since we add no CSS of our own.

## How does a person set it up?

My details gets a section "Two-step log-in". For someone who does not have it, it says what it is in two sentences and has a button "Set up two-step log-in". For someone who has it, it says "On since 15 December 2026", how many recovery codes are left, and "If you lose your phone, ask a system admin to reset it." There is no button to switch it off.

Set-up is one page. It shows the QR code, the same secret as text for typing in by hand, and names a few free authenticator apps (Google Authenticator, Microsoft Authenticator, 2FAS). The person types the code their app shows, and only when that code is right does BMS save the secret. The next page shows ten recovery codes, once, with a button to print them and a box to tick, "I have saved these codes", before going on. Each recovery code works once, in place of a six-digit code.

A person who has two-step log-in may make new recovery codes on My details by typing a current code. The old ones stop working.

A person who needs two-step log-in and does not have it yet is sent to the set-up page on every request until they finish. Only the set-up pages and "Log out" work for them. There is no grace period, and it does not wait for their next log-in: a resident who joins Bookkeepers in the middle of a session is sent there on their next click.

## How does the log-in change?

The password step stays as it is. When the password is right and the person has two-step log-in, BMS does not log them in. It keeps their contact id and the time in the session and shows a page asking for the six-digit code, with a link "Use a recovery code instead". Only a right code logs them in: the session is regenerated, `login` is audited as today, and they go where they were heading. The half-done step lasts 5 minutes; after that they start again with the password.

A wrong code counts exactly as a wrong password does: towards the pause for that email and address (`bms.login_max_attempts`, `bms.login_lockout_minutes`) and towards the IP block. A code that has already been used is refused, so a code seen over someone's shoulder cannot be used again in the same 30 seconds. We accept one 30-second step either side of the server's clock, because phone clocks drift.

When the password is right and the person has no two-step log-in, they are logged in as today. If they need it, the set-up rule above takes over at once.

Setting a password from a forgot link changes nothing here: that page already sends the person to the log-in page, where both steps apply.

## What happens when a phone is lost?

The person uses a recovery code. When those are gone too, a system admin opens the person's contact page, which shows the state of their two-step log-in ("On since …, 7 recovery codes left", "Not set up", or "Required because of: …"), and presses "Reset two-step log-in". It asks for a reason. BMS withdraws the person's two-step record with that reason, writes an audit entry, and mails the person: "Your two-step log-in was reset by {name} on {date}. If you did not ask for this, tell a system admin straight away." At their next log-in the person must set it up again, whether or not they need it, because they had it before.

A system admin cannot reset their own. A system admin who has lost their phone and their codes asks another system admin, and if there is none, someone with SSH runs `php artisan bms:reset-two-step <email> "<reason>"`. Like `bms:make-system-admin`, it writes an audit entry saying it was done from the server, and it sends the same mail.

There is one gap we know of. Whoever has the password at the moment a person sets up (the first time, or after a reset) can set up their own phone instead. To make that visible, BMS mails the person whenever two-step log-in is set up on their log-in: "Two-step log-in was set up for your BMS log-in on {date}. If this was not you, tell a system admin straight away."

## How is it stored?

Two new tables in Core, both with `RecordsAudit`:

1. `two_step_logins`: `contact_id`, `secret` (encrypted with Laravel's `encrypted` cast, so it is unreadable without `APP_KEY`), `confirmed_at`, `last_used_step` (the 30-second step of the last accepted code, for refusing a code twice), and the usual `withdrawn_at`, `withdrawn_by`, `withdrawal_reason`. A contact has at most one current row. A reset withdraws it; set-up after a reset makes a new one.
2. `two_step_recovery_codes`: `two_step_login_id`, `code_hash` (hashed like a password; the codes themselves are never stored), `used_at`, and the withdrawal columns. Making new codes withdraws the old ones.

This change is the ruling that two fields may be written in place: `last_used_step` on `two_step_logins` and `used_at` on `two_step_recovery_codes`, each in the way `AccessGroup` allows a rename. Everything else is withdrawn, never edited.

The audit entries never contain the secret, a code or a hash. The models keep these out of what `RecordsAudit` writes.

When a data removal ends a person's log-in, it withdraws their two-step record and recovery codes too, and `CorePersonalData` lists the new tables so the removal knows of them.

The few numbers this needs sit in `config/bms.php` next to the other log-in limits: `two_step_recovery_codes` (10), `two_step_pending_minutes` (5) and `two_step_window` (1 step either side). They are security settings like `login_max_attempts`, not rules of the organisation, so they are not policy settings.

## What goes in the audit trail?

Every entry is under module `core` and linked to the person:

- `two_step_set_up`: "{person} set up two-step log-in."
- `login`, as today, now saying "{person} logged in with two-step log-in" or "… with a recovery code". A log-in without two-step log-in keeps today's text.
- `two_step_failed`: "Wrong two-step code for {email}."
- `two_step_recovery_used`: "{person} used a recovery code; {n} left."
- `two_step_codes_renewed`: "{person} made new recovery codes."
- `two_step_reset`: "{admin} reset {person}'s two-step log-in: {reason}." From the server: "… reset from the server: {reason}."

## What does this mean for staging and the tests?

Staging and local log-ins are made up, and the seeders leave two-step log-in off. A tester logging in as `finance-team@example.test` is sent to set-up and uses their own authenticator app, which is how a real officer will meet it on go-live day.

In the feature tests, `actingAs()` skips the log-in page, so a test that acts as a contact who needs two-step log-in would be sent to set-up. The tests get a helper that gives the contact a confirmed two-step record and marks the session as having passed the second step. The log-in tests themselves use a known secret and `google2fa` to compute the right code.

## What is left to the builder?

The exact wording of the pages and mails, within the voice of the existing log-in pages; where on My details and on the contact page the sections sit; the routes and controller names; and how the "needs two-step" check is cached per request alongside `Access`. The work goes in one GitHub issue with sub-issues, on a branch of its own from `develop`.
