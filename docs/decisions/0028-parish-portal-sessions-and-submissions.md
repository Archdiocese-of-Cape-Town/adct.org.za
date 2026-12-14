# ADR 0028: Parish portal sessions and submissions (My events)

- Status: Accepted; implemented (E9 part A)
- Date: 2026-12-12
- Amends: [0007](0007-auth-with-wordpress-users-and-magic-links.md) (session lengths, who signs in by link)

## Context
E9 lets a parish contact manage their parish's events on the front end. ADR 0007 already makes contacts WordPress users with the `parish_contact` role and signs them in by emailed link. It gives every portal account the same 365-day session. Deans approve other parishes' events, so their sessions should be shorter. Until now, a contact's submissions came only by email: the sender confirmed an emailed preview, then a dean or reviewer approved it (ADR 0008).

## Decision
- **Sessions.** A `parish_contact` keeps a 365-day session (`ADCT_PI_AUTH_COOKIE_LIFETIME_DAYS`). A `deanery_approver` keeps a 30-day session (`ADCT_PI_APPROVER_COOKIE_LIFETIME_DAYS`), even if they are also a parish contact. An invalid value is logged and the default is used. Staff keep the WordPress default: the long lifetimes apply only to portal-only accounts, by the same test the sign-in link uses (`LoginHandler::portalOnly`: portal roles only, no capability granted to the account itself, no staff capability). An administrator or editor who also holds a portal role therefore keeps the default (review fix).
- **Sign-in.** The existing magic link signs in a portal-only account (only the `parish_contact` and/or `deanery_approver` roles, no staff capability, no capability granted to the account directly). The request answer stays the same whether or not the address exists.
- **Scope.** The contact's parishes are re-read on every request from verified `parish_contacts` rows. A row counts if it holds the account's address and is linked to that account or to none. Changing a contact's address also unlinks the row's account, so the old person loses the parish at once (review fix). Posted event, parish and venue IDs are only looked up inside that set.
- **Submissions are candidates.** New events, duplicates, edits and cancellations from My events become rows in `event_candidates` with `source = 'portal'` (schema version 14). They use the same store, edit form and `CandidateEditValidator` as a reviewer edit. An edit or cancellation starts from the live event, not from an old candidate, and has `match_kind` `update` or `cancellation` with `match_event_id` set. A contact cannot feature an event or set its status in the form. Cancelling is its own request.
- **The submission is the confirmation.** The contact is signed in, so the email preview step is skipped. `confirmed_by`/`confirmed_at` are set and a `submitter_confirmed` audit row (`source: portal`) is written in the same transaction. The candidate goes straight to `awaiting_approval` and is listed under the primary approval tab.
- **Publication authority.** Nothing is published from the portal unless the injected publication authority (ADR 0023) allows a contact's change to an existing event. The default authority never does. New events always wait for approval.
- **One pending change per event.** A change locks the event row and is refused (409) while another undecided change to the same event is waiting.
- **Rate limit.** Each user may make 10 portal submissions per hour, counted in the existing HMAC rate-limit buckets.

## Consequences
- Approvers decide portal changes in the queues they already use. A sentence under the title says what is asked ("A cancellation of published event #N…") and who sent it.
- `ApprovalNoticeJob` still emails only new events, so portal changes and cancellations do not get a notice email. They are covered by the queue and by `ApprovalReminderJob`.
- Repeat matching still joins inbound messages, so an emailed bulletin is not matched against events first entered on My events.
- There is no admin screen yet to invite a contact or link an account (`parish_contacts.wp_user_id`). An operator creates the user with the Parish contact role and the contact's verified address.
