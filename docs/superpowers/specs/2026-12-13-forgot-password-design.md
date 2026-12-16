# Forgot your password? (design)

Where this stands (16 December 2026): Built. This is a dated snapshot; `docs/current-state.md` lists the documents that are current.

Status: approved, 13 December 2026 (#90). Builds on the access-groups work (#88).

Today only a system admin can get someone a new password. They press "Send a new password link" on the contact's page, and BMS mails a one-time link that works for 7 days. A resident who forgets their password has to find a system admin and wait. A lone system admin who forgets theirs needs someone with SSH to run `php artisan bms:make-system-admin` for a second log-in, who then sends the link. With this change everybody with a log-in helps themselves. The log-in page gets a "Forgot your password?" link, the person types their email, and BMS mails them a link that works once, for 24 hours. The same flow sets the first password of a new log-in, so invitations no longer carry a link at all.

## What do we want, and what must it never do?

We want every working log-in to recover its password without an admin and without SSH. That includes users, system admins and leaving users. A leaving user still logs in to see their own pages and send their confirmation, and a lost password should not stop them.

We want one way to get a password link instead of three. Today there are invitation links and admin-sent links, and this change would add a third. After it there is only the forgot-password link. An invitation tells the new person to go to the log-in page and use "Forgot your password?" with the email it was sent to.

The flow must never reveal whether an email has a log-in. That holds for the page text, the response time, the status code and the IP blocks. It must never be a way around the log-in hardening that is already in place: Cloudflare Turnstile, per-address blocking and the `BMS_IP_WHITELIST`. And nobody may use it to flood a resident's inbox.

These are outside this change: a mail telling someone their password was changed, two-factor log-in, and ending a person's other sessions when they reset their password.

## Which ways did we consider?

There was one question of how to build it. Laravel keeps password links in one token store (`password_reset_tokens`) with one lifetime, set in `config/auth.php`, and admin links lasted 7 days. Self-service links should be short, because anyone who can read the inbox can use them.

We considered three ways. A second token store just for forgot-password links would have kept admin links at 7 days and forgot links at 24 hours. A custom token store with a lifetime per token would have done the same with more code of our own in the part that checks tokens. Or we keep one store and make every link last 24 hours.

We chose the single store with 24-hour links. Then the user decided that invitations carry no link and that the admin's "Send a new password link" button goes, which leaves the forgot-password link as the only link BMS sends. A single store with one lifetime is all that needs.

## How does it work for the person?

The log-in page gets a link, "Forgot your password?", under the log-in button. It leads to `/password/forgot`, a page with one email field, the Turnstile widget and a button "Send me a link". It uses the guest layout and the same form components as the log-in page.

After a valid submission the page always shows the same answer: "If this email has a BMS log-in, we have sent it a link to choose a new password. The link works once, for 24 hours. Check your spam folder if nothing arrives." It shows this whether or not the email has a log-in, whether or not a link was really sent, and whether or not the mail failed.

The mail's button leads to the existing `/password/set/{token}` page, which sets the password and sends the person to the log-in page. When a link is refused there (used, expired or wrong), its message now says to ask for a new one with "Forgot your password?" and links to the forgot page, instead of sending people to a system admin.

## Who gets a link?

BMS looks up the email among log-ins the same way the log-in itself does: `login_email` (lowercase, unique among log-ins), not withdrawn, a log-in flag of `user`, `system_admin` or `leaving_user`, and switched on (`active`). Only such a log-in gets a mail. A contact without a log-in, a switched-off log-in or a withdrawn contact gets nothing, and the page says the same as always.

A new log-in that has never set a password is a log-in like any other, so the person can use the flow straight after the invitation arrives.

## How do we keep it from leaking or being abused?

The forgot page sits behind the same guards as the log-in page: `RefuseBlockedIp`, the `throttle:login` limiter (30 requests a minute per address), Turnstile, and the `TurnstileNotConfigured` check on the page itself.

BMS sends mail straight away (there is no queue worker), and sending takes long enough that a timer could tell a real log-in from an unknown email. Making the token takes time too, because Laravel hashes it with bcrypt. Sending after the response, in a terminating callback, would only help where PHP runs under PHP-FPM or LiteSpeed, and we do not know that the host does. So the request does neither. It puts a job on a database queue (Laravel's `database` driver and the `jobs` table that is already there) and answers. The scheduler cron job, which already runs every minute, empties the queue with `queue:work --stop-when-empty`, without overlapping runs. The job makes the token and sends the mail. A forgot mail therefore arrives up to about a minute after the request, and every submission answers in about the same time whether or not the email has a log-in. `docs/hosting.md` describes the new scheduled task.

Only the forgot mail goes through the queue. Invitations and the other notices are still sent straight away, as today.

Two limits keep the flow from being used for flooding. Their values sit in `config/bms.php` next to the other log-in limits.

1. Per log-in, at most one link every 15 minutes (`bms.forgot_link_minutes`). The request marks the log-in in the cache for that long when it queues the job, because the token itself is only made later, in the job. A request inside that window queues nothing, is audited, and gets the usual answer. If the job cannot send the mail, it deletes the token and clears the mark, so the person can try again straight away.
2. Per address, at most 5 requests an hour (`bms.forgot_max_per_ip_hour`). The next request gets "Too many requests from your internet address. Please try again in an hour." This tells the visitor nothing about any email. A whitelisted address skips this limit, because many residents may share Bend's own internet connection. The per-log-in limit still applies to it.

A forgot request never counts as a failed log-in for the IP blocks. If it did, a block would leak which addresses tried unknown emails, and a resident who mistypes their email would be counted. A refused link on the set-password page still counts, as it does today.

## What goes in the audit trail?

Every request writes one entry under module `core`, and the job writes one more when it has sent the mail or failed to:

- `password_forgot_requested`, linked to the log-in, from the request: "Forgot-password link requested for {email}."
- `password_forgot_sent`, linked to the log-in, from the job once the mail has gone: "A forgot-password link was sent to {email}."
- `password_forgot_unknown`, with no link to a contact: "Forgot-password request for {email}: no log-in." The log-in page already records typed emails in `login_failed`, so this follows the same practice.
- `password_forgot_throttled`, linked to the log-in: "Forgot-password request for {email} within 15 minutes of the last one: no mail sent."
- `password_link_failed`, linked to the log-in, from the job when the mail could not be sent.

A request refused by the per-address limit, by Turnstile or by an IP block writes nothing new, as with the log-in page. Setting the password writes the existing `password_set` entry ("{name} set a password from a one-time link."), and a refused link writes the existing `password_link_refused`.

## What happens to invitations and admin links?

All links last 24 hours: `auth.passwords.users.expire` becomes 1440, and `bms.password_link_days` becomes `bms.password_link_hours` = 24. The test that keeps the two equal stays, in hours.

The invitation mail loses its button and link. It says who invited the person, gives the address of the log-in page, and tells them to use "Forgot your password?" there with the email the invitation was sent to. `InviteUser::send` no longer makes a token. `bms:first-login` still sends the invitation to the very first system admin, who then sets a password the same way.

The "Send a new password link" button on the contact's log-in panel goes, with its route (`POST /contacts/{contact}/password-link`), the controller action and `sendNewLink`. The `PasswordLink` mail stays and becomes the forgot-password mail; its closing line points to "Forgot your password?" instead of a system admin. The messages that pointed at that button, on the contact's log-in panel and after adding contacts in bulk, now say: "Tell them to use Forgot your password? on the log-in page." The "invitation not yet used" badge stays.

The button was also the only way to reach someone whose invitation went to a mistyped address. A system admin can correct the email of a log-in whose invitation is not yet used (`ContactController::update` and `ChangeLoginEmail`). When they do, BMS now sends the invitation to the new address by itself, writes the existing `invite_resent` entry, and sets `invited_at`. The old address still gets the `LoginEmailChanged` notice. A log-in that has already set a password gets no invitation when its email changes; its owner can use "Forgot your password?" with the new address.

## Where does a first log-in go?

After someone's first successful log-in they should land on My details (`/me`). BMS already does this: the `WelcomeFirst` middleware sends every page request to `/me` until the person has confirmed their details, and a new log-in has not. We first planned a separate check against the audit trail, found `WelcomeFirst` while planning, and dropped the check. So nothing new is built here. A test pins that an invited person who sets their password through the forgot flow and logs in lands on `/me`. People someone else looks after, and log-ins that only read their own details, are not welcomed today and stay that way.

## What changes in the docs?

`docs/hosting.md` step 5 and "If every system admin is gone" lose the statement that BMS has no forgot-password email. A system admin who forgets their password uses "Forgot your password?" like everyone else, and `bms:make-system-admin` is only for the case where every system admin is gone for good or has lost access to their mailbox. The access-groups design (`2026-12-13-access-groups-design.md`) gets the same correction in its lock-out case 1, with a pointer to this document.

## Calls made in this design

The user decided: leaving users may use the flow; links last 24 hours; one token store, so every link lasts 24 hours; invitations carry no link and point to "Forgot your password?"; a first log-in goes to My details, through the existing `WelcomeFirst` welcome and not a new check; the "Send a new password link" button is removed, and people help themselves; the forgot mail goes through a database queue that the scheduler cron empties, to hide timing on any host; correcting the email of an unused invitation sends the invitation to the new address by itself.

These are the designer's calls, to correct if wrong: the page path `/password/forgot` and its wording; who gets a link (the same log-ins that may log in); only the forgot mail is queued; the 15-minute window kept in the cache and cleared when the mail fails; one link per log-in every 15 minutes and 5 requests per address an hour, with whitelisted addresses exempt from the second; forgot requests never count towards IP blocks; the four audit actions and their wording; the limits in `config/bms.php` and not in a policy, like the other log-in limits.

## What is left to the builder

The exact wording of the invitation mail and the forgot mail within the existing mail style, the job's class and retry settings, the tests, and the order of the work.
