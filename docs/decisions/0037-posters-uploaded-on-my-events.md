# ADR 0037: A poster uploaded on My events goes live when its event is approved

- Status: Accepted (owner decision, 2026-12-25)
- Date: 2026-12-25
- Amends: [ADR 0025](0025-promotion-is-explicit-and-the-media-library-copy-is-the-source-material.md), for posters uploaded on My events only
- Related: [ADR 0008](0008-approval-by-dean-or-archdiocese-reviewer.md), [ADR 0018](0018-client-side-ocr-for-image-posters.md), [ADR 0028](0028-parish-portal-sessions-and-submissions.md), [ADR 0036](0036-verified-contacts-publish-changes-directly.md)

## Context

A parish contact could type an event on My events but not send its poster; that needed an email. [ADR 0025](0025-promotion-is-explicit-and-the-media-library-copy-is-the-source-material.md) allows no file onto a public page without a separate decision, because an emailed attachment comes from an unauthenticated stranger and may be a logo, an advert or a photograph nobody meant to publish. A poster chosen in a field called "Poster", by a signed-in verified contact, for one named event, is not that. The owner was asked and decided that it should go live with its event.

## Decision

1. **The new-event form takes one optional poster**: JPG, PNG or WebP, up to 15 MB or the server's own limit if that is lower, and at most 40 million pixels. The type is read from the bytes. PDF and HEIC are refused with a sentence saying what to do.
2. **It is stored like an emailed attachment**: in the private store under a random name, with a row in `adct_pi_attachments` that has `message_id` 0 and names its candidate in the new `candidate_id` column (schema version 20). The row, the candidate and the confirmation are one transaction; if it fails the file is deleted.
3. **Whoever decides the event sees the poster first**: on the emailed approval page, in the deans' approval queue and in the wp-admin review queue, each saying that approving also publishes the poster. The deans' image link names the candidate, never a file, and applies the deanery scope again.
4. **Approving the event publishes the poster**, as its `poster` source material and featured image, credited in the audit log to the approver. That is the human decision ADR 0025 asks for, taken once instead of twice. It happens after the publication commits; a failure is logged and leaves the event live without its poster, and staff can add it on the event screen.
5. **Once only.** The event is marked before the copy, so opening an approval link again neither copies twice nor puts back a poster staff have removed.
6. **Not with a change to a live event.** Those go live with nobody looking first (ADR 0036), so the edit form offers no poster and one posted anyway is ignored.
7. **Everything else in ADR 0025 stands.** An emailed attachment is still published only by its own explicit action. `CandidatePublisher` and `PublicationStore` still have no access to the copy.
8. **Retention.** With raw-data cleanup on, the private file is deleted once it is older than the raw-data age and its event has been decided. The published copy is exempt, as before.

## Consequences

- An approver cannot approve the event and refuse the poster in one step. They reject with a reason, or approve and have staff remove the poster on the event screen.
- To change the poster of a live event, a contact still emails it or asks staff.
- WordPress deletes a file it sideloads, so publishing source material used to destroy the stored original and a removed item could not be published again. It now hands WordPress a working copy, for emailed files too.

## Considered and rejected

- **Keep the separate button.** Most uploaded posters would never appear, because deans have no such button.
- **Publish emailed posters the same way.** None of the reasons above hold for them.
- **A separate table for uploads.** Every reader of attachments would need a second path; one nullable column does it.
