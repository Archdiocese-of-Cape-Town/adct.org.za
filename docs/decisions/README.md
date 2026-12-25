# Architecture decision records

Short records of important decisions: what was decided, why, and what follows from it. Add a new numbered file for each new decision. Don't rewrite accepted ADRs; supersede them with a new one. When code moves and a class name in an ADR goes stale, add a short dated note at the end rather than editing the text.

| # | Decision | Status |
|---|---|---|
| [0001](0001-wordpress-plugin-on-shared-hosting.md) | WordPress plugin on the existing shared host | Accepted |
| [0002](0002-email-intake-via-imap-adapter.md) | Email intake via IMAP polling behind a mailbox adapter | Accepted |
| [0003](0003-own-event-post-type-and-ics-output.md) | Own event post type + ICS feed; Google Calendar becomes an input | Accepted |
| [0004](0004-trust-and-confirmation-model.md) | Trust and confirmation model | Accepted; point 4 superseded by 0008; unanswered previews amended by 0029 |
| [0005](0005-offline-first-parsing-with-pluggable-ai.md) | Offline-first parsing with pluggable AI and OCR | Accepted |
| [0006](0006-secondary-channels-approach.md) | Approach to secondary channels | Proposed; taken for web feeds by 0033, Facebook and WhatsApp not built |
| [0007](0007-auth-with-wordpress-users-and-magic-links.md) | Auth with WordPress users, custom roles and magic links | Accepted; session lengths amended by 0028 |
| [0008](0008-approval-by-dean-or-archdiocese-reviewer.md) | Every new event approved by a dean or archdiocese reviewer | Accepted |
| [0009](0009-preview-and-test-environments.md) | Playground PR previews, test sites from the CI zip, temporary staging only | Accepted |
| [0010](0010-scheduled-jobs-with-2-hour-cron-limit.md) | Scheduled jobs with a 2-hour cron limit: WP-Cron + 2-hourly backstop + optional external pinger | Accepted |
| [0011](0011-outbound-email-queue-with-hourly-cap.md) | Outbound email queue with an hourly cap and priorities | Accepted; own Message-ID per email added by 0029 |
| [0012](0012-pure-php-mime-parser.md) | Pure-PHP MIME parsing with a prefixed Composer dependency | Accepted; version line superseded by 0014, HTML tokenizer choice by 0017 |
| [0013](0013-built-in-pure-php-imap-client.md) | Built-in pure-PHP IMAP client | Superseded by 0017; client choice replaced by 0027 (directorytree/imapengine) |
| [0014](0014-mail-mime-parser-4-x.md) | MIME parser 4.x to keep wide transitive constraints | Accepted |
| [0015](0015-pure-php-pdf-text-extraction.md) | Pure-PHP PDF text extraction with hard limits | Accepted |
| [0016](0016-pre-release-schema-changes.md) | Pre-release schema changes on disposable installations; migrations after first release | Points 1–3 superseded by 0026; point 4 accepted |
| [0017](0017-library-first-protocol-and-format-handling.md) | Library-first protocol and format handling | Accepted; IMAP part carried out by 0027, HTML tokenizer not yet replaced |
| [0018](0018-client-side-ocr-for-image-posters.md) | Opt-in client-side OCR for image posters; server-side OCR still out of scope | Accepted |
| [0019](0019-handwritten-ics-feed-renderer.md) | Handwritten ICS feed renderer, validated by a test-only library (ADR 0017 exception) | Accepted; implemented; library made a runtime dependency (for reading feeds) by 0031 |
| [0020](0020-opt-in-geolocation-near-me-sort.md) | Opt-in geolocation "Near me" sort with a suburb fallback | Accepted |
| [0021](0021-opt-in-server-side-queue-ocr.md) | Opt-in server-side queue OCR for image posters, with unconditional fallback | Accepted; implemented |
| [0022](0022-surface-unparsed-date-time-in-the-notes-column.md) | Surface unparsed date/time in the notes column, with no schema change | Accepted; implemented |
| [0023](0023-injected-publication-authority-policy.md) | Publication authority is an injected policy, defaulting to review | Accepted; default changed by [0036](0036-verified-contacts-publish-changes-directly.md) |
| [0024](0024-runtime-resolution-of-prefixed-dependency-classes.md) | Resolve prefixed dependency classes by name at runtime; release checks must exercise behaviour | Accepted; implemented |
| [0025](0025-promotion-is-explicit-and-the-media-library-copy-is-the-source-material.md) | Promotion is explicit and human; the media-library copy is the source material | Accepted; implemented; amended by [0037](0037-posters-uploaded-on-my-events.md) for posters uploaded on My events |
| [0026](0026-one-baseline-schema-before-first-release.md) | One baseline schema until the first release; no pre-release migration chain | Accepted |
| [0027](0027-imap-client-library.md) | IMAP client library: directorytree/imapengine, with measured cost and Strauss mitigations | Accepted; legacy client removed |
| [0028](0028-parish-portal-sessions-and-submissions.md) | Parish portal sessions and submissions (My events); amends 0007 | Accepted; implemented (E9 part A) |
| [0029](0029-replies-follow-ups-and-portal-invitations.md) | Replies to confirmations, reminders and expiry, and portal invitations; amends 0004 and 0011 | Accepted; implemented (E9 part B) |
| [0030](0030-parish-monitoring-and-reminders.md) | Parish monitoring: last heard from, overdue report, follow-up log and reminder emails | Accepted; implemented (E10) |
| [0031](0031-calendar-and-pdf-sources.md) | Calendar (ICS) and PDF URL sources: UID sync into review, bounded fetches, trusted feeds; sabre/vobject becomes a runtime dependency (amends 0019) | Accepted; implemented (E11) |
| [0032](0032-ai-provenance-re-review-and-usage-report.md) | AI provenance shown in review, AI-filled key fields never publish without a person, and an AI and OCR usage report on Health | Accepted; implemented (E12 phase 2) |
| [0033](0033-web-feed-sources-and-found-on-confirmation.md) | Web feed (RSS/Atom) sources with "found on X, publish?", cross-source duplicate linking, and disabled Facebook and WhatsApp adapters | Accepted; implemented (E13) |
| [0034](0034-bounded-calendar-feeds.md) | Bounded reading of untrusted calendar feeds: only simple rules walked, a parse time budget, a poll that dies blocks nothing, https checked on save, "still ahead" from the last occurrence | Accepted; implemented (review fixes) |
| [0035](0035-outbound-fetch-address-checks.md) | Outbound feed fetches check every resolved A/AAAA address and pin cURL to it | Accepted; implemented (review fix) |
| [0036](0036-verified-contacts-publish-changes-directly.md) | A verified contact's change to a published event goes live at once | Accepted; implemented (#200) |
| [0037](0037-posters-uploaded-on-my-events.md) | A poster uploaded on My events goes live when its event is approved; amends 0025 | Accepted; implemented |

Template:

```markdown
# ADR NNNN: Title

- Status: Proposed | Accepted | Superseded by NNNN
- Date: YYYY-MM-DD

## Context
## Decision
## Consequences
```
