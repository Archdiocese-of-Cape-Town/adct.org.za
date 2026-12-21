# ADR 0036: A verified contact's change to a published event goes live at once

- Status: Accepted (owner decision, #200)
- Date: 2026-12-19
- Supersedes the default in: [ADR 0023](0023-injected-publication-authority-policy.md) (the port itself is unchanged)
- Related: [#200](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/200), [ADR 0008](0008-approval-by-dean-or-archdiocese-reviewer.md), [ADR 0028](0028-parish-portal-sessions-and-submissions.md), [ADR 0032](0032-ai-provenance-re-review-and-usage-report.md)

## Context

[ADR 0023](0023-injected-publication-authority-policy.md) made "may a verified contact's change publish without review?" an injected policy and shipped the conservative answer, pending the owner. The owner has answered: yes, with the administrators told and able to undo it.

## Decision

1. **`Context::publicationAuthority()` returns `VerifiedContactPublicationAuthority`.** A change to an event that is already published, sent by a sender whose directory trust is `verified` for that event's parish, publishes on receipt with `approved_via = contact_change` and the contact as `approved_by`.
2. **Only changes, never new events.** `CandidatePublisher` still refuses the contact route for a candidate that creates an event; a new event waits for a dean or reviewer. Cancellations and postponements are changes and take the same route.
3. **Verification is live, and for the event's own parish.** The sender must be verified for the candidate's parish and, read under the event's lock, for the parish the live event has now; an event moved to another parish since it was matched goes to review. The directory is read again at publication, so a contact whose trust was withdrawn between sending and publishing is refused; the portal also lists only parishes of a currently verified contact.
4. **Administrators are told and can undo it.** Every published change writes an `event_changes` row. `ChangeNoticeJob` mails the parish's approvers (per item or in the daily digest, per their notify mode) with Revert and Unpublish links, and the change shows in the event trail. Nothing waits in the approval queue for a change that has already published.
5. **What still needs a person.** The ADR 0032 re-review rule is untouched: a candidate whose title, date, time or venue the AI filled in never takes this route. A trusted feed source (ADR 0031) follows the same authority as a verified contact, because its sender resolves as `verified`.

## Consequences

- A verified contact is now an editorial voice for their own parish's published events: their edit appears on the events page and in the ICS feed immediately. The safety net is the notice and one-click revert, not prior review.
- The ADR 0023 test shape is kept: the publisher tests run against both policies, and the integration check covers the instant path, the notice row and the withdrawn-verification case.
- By email the contact still confirms the preview first (ADR 0004). Confirming an `update`, `cancellation` or `postponement` of a published event, from the original sender, verified for the parish, with no DMARC failure, no match left to review and no AI-filled key field, records `approved_via = contact_change` and publishes. Anything else waits for a dean or reviewer. The portal and a trusted feed use the same route.

- A change email with no readable date (for example a bare "CANCELLED") still goes to a reviewer, because the confirmation step requires a title and date before approving anyone outright.

## Considered and rejected

- **Also letting a verified contact publish new events.** Not asked for, and a new event has nothing to revert to.
- **A queue entry for every instant change.** The notice and revert link tell the same people sooner, and a queue row for something already live would read as work to do.
