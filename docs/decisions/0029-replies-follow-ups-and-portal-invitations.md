# ADR 0029: Replies to confirmations, reminders and expiry, and portal invitations

- Status: Accepted; implemented (E9 part B)
- Date: 2026-12-13
- Amends: [0004](0004-trust-and-confirmation-model.md) (what happens to an unanswered preview), [0011](0011-outbound-email-queue-with-hourly-cap.md) (every queued email has its own Message-ID)

## Context
A confirmation preview is a question. Until now there were three gaps. A parish that replied "the time is wrong, it is 19:00" got nothing back; the reply was parsed as a new email and made a second draft. A preview nobody answered stayed a draft for ever, with live links. And My events (ADR 0028) had no way to give a contact an account except creating a WordPress user by hand, and no way to end a lost phone's year-long session.

## Decision
- **Our own Message-ID.** Every mail-queue row gets a random `Message-ID` when it is queued (`<adct-pi.{32 hex}@{site host}>`, column `mail_queue.message_id`, schema version 15). `MailQueue` stamps it on the PHPMailer object for that one send and clears it afterwards, so other mail never inherits it. The ID is unguessable, so finding it in a reply's headers shows the reply answers that email.
- **Reply with changes.** When an inbound email's `In-Reply-To` or `References` names one of our confirmation emails (the preview, a resend, a reminder or an earlier reply preview), the processing job hands it to `Confirm\ReplyWithChanges` instead of storing new candidates:
  - Only from the address the preview went to, or from a verified contact of every parish involved. Auto-replies, a reported DMARC failure, and a confirmation that is no longer `queued`/`sent` with drafts left fall through to normal processing as a new email.
  - The reply is parsed by the normal pipeline (quoted text is already split off). Only the date, time, end date/time and place are taken, and only values the parser read from the reply's own words (origin `explicit`, `labelled`, `context` or a directory match; never a masthead, sender or fallback guess). A directory venue is kept only when it belongs to the event's own parish.
  - With several drafts in the preview, the reply must repeat the event's title; otherwise nothing changes and the sender is told so.
  - The merged fields go through `CandidateEditValidator`, the same check as a reviewer's edit. Invalid values are dropped and recorded.
  - In one transaction: the draft is updated, its old Confirm/Deny/Edit links and the message's Confirm-all link are revoked, and a `submitter_replied` audit row lists the changed fields. The reply does not confirm anything.
  - A fresh preview (group key `confirmation-reply:{message}:{reply}`, threaded to the reply) goes to the reply's sender with a plain-text note of what changed. The sender must still press Confirm. The decision handler accepts a link from any deliverable preview of that message sent to the link's address. A reviewer's resend (group key `confirmation-resend:{candidate}:{time}`) counts the same for its own candidate, and then stands in for the original preview even when the original was suppressed, failed or pruned, which is the usual reason to resend; it vouches for no other candidate, message or address.
  - A preview that shows only some of the message's drafts (a reply about one event, or a reviewer's resend) has no **Confirm all** link, because that link confirms every draft (review fix).
  - At most 5 reply previews per confirmation (counted in the mail queue), so a responder that answers every email cannot loop with us. The cap is checked before the reply is applied: a reply over the cap changes nothing and revokes nothing (the submitter's links keep working) and the audit log records `preview_limit_reached`. A reply that changed nothing still gets an answer, within that cap, but does not restart the reminder and expiry clock (review fix).
- **One reminder, then expiry.** The hourly `confirmation_follow_ups` job counts from `inbound_messages.confirmation_sent_at` (set when the first preview is queued; a reply restarts it and clears `confirmation_reminded_at`):
  - After N days (default 3) it sends one reminder to the original recipient (`confirmation-reminder:{message}:{sent_at}`), only if the first preview was actually sent, and marks the message reminded even when it cannot send, so it never repeats.
  - After M days (default 10) every remaining draft of the message becomes `expired` (decided by `system`), its links are revoked, and a `confirmation_expired` audit row is written. Expired candidates have their own read-only **Expired** tab in the review queue for 30 days.
  - Bounds: N 1–21, M 2–28, later than N and at most N + 14 (the reminder's links last 14 days, so a draft never waits on dead links; review fix). M stays under the 30-day pruning of sent queue rows that the Confirm link still checks. Both are on **Parish Intake → Settings**; a bad pair is refused whole, and a corrupt stored pair falls back to the defaults.
  - Each step expires at most 10 messages, then reminds at most 5, so a run stays far below the 90-second limit.
- **Invite and log out everywhere.** The Contacts table on a parish's edit screen gets a **My events** column (capability `adct_pi_manage_directory` and a per-row nonce, the link re-read from the parish, never trusted from the form):
  - **Invite to My events** (verified contacts only) creates a portal-only account (`parish_contact` role, random password, no WordPress new-user email), or adds the role to an existing deanery approver, links every `parish_contacts` row of the address (`wp_user_id`), and queues a single-use sign-in link that lasts 72 hours instead of 30 minutes. An address that belongs to any other kind of account is refused.
  - **Log out everywhere** destroys every WordPress session of that portal account and revokes its unused sign-in links. It refuses any account that is not portal-only, so it can never reach a staff session.
  - Both are audited (`contact_invited`, `contact_signed_out`).

## Consequences
- A parish can fix a date, time or place by replying, without a reviewer. Anything else (title, description, a different event) still needs a new email or a reviewer.
- A reply from a third address is processed as new mail, which may create a duplicate draft for review. That is the safe side.
- A reviewer's **Resend confirmation** does not restart the reminder and expiry clock.
- Unanswered drafts no longer linger in **Awaiting submitter**; they move to **Expired**. Nothing is ever published by expiry, and nothing expired can be revived from the queue; a parish sends the notice again.
- The Edit link in the preview email is still inactive.
