# Parish intake project backlog and coordination guide

This is the roadmap for the parish intake plugin. **GitHub Issues are the source of truth for work.** This page says what is done, what is open, and how to work on it. It was re-baselined in December 2026 after the lean rewrite; the review behind that rewrite is [reviews/2026-12-design-review.md](reviews/2026-12-design-review.md), and the original plan review is [reviews/2026-09-initial-plan-review.md](reviews/2026-09-initial-plan-review.md).

Background reading: [architecture](architecture.md), [data model](data-model.md), [hosting environment](hosting-environment.md), [testing](testing.md), [decisions](decisions/README.md).

## Product goal

Parishes send their events the way they already communicate, starting with email to `events@adct.org.za`. The system extracts the events and emails the sender a preview to confirm. After the sender confirms, the parish's **dean** or an **archdiocese reviewer** approves each new event ([ADR 0008](decisions/0008-approval-by-dean-or-archdiocese-reviewer.md)). Approved events appear on a public events page on adct.org.za that can be filtered by **near me**, **type** and **date**, and in an ICS feed. It needs very little admin effort and runs on the existing xneelo shared host, using the site's existing MySQL database.

## Where things stand

| Phase | State |
|---|---|
| 0 – Foundations | Done in code. CI on PHP 8.2–8.4, release zip, Playground previews, one baseline schema, job framework, roles, secrets. |
| 1 – MVP email loop | Built and covered by tests, including a whole-journey check in wp-env (`tests/Integration/JourneyCheck.php`). Still to do: the staging check and a pilot (see [Open before launch](#open-before-launch)). |
| 1.5 – Posters and PDFs | Done. Column-aware PDF text ([ADR 0015](decisions/0015-pure-php-pdf-text-extraction.md)), manual entry beside the poster, browser OCR ([ADR 0018](decisions/0018-client-side-ocr-for-image-posters.md)), opt-in queue OCR ([ADR 0021](decisions/0021-opt-in-server-side-queue-ocr.md)), promoting a poster to the event page ([ADR 0025](decisions/0025-promotion-is-explicit-and-the-media-library-copy-is-the-source-material.md)). |
| 2 – Self-service, monitoring, more inputs | Open. E9 parts A (My events) and B (replies, reminders and expiry, invitations) and E10 (monitoring and parish reminders) are done. |
| 3 – Secondary channels | Open. |

### Done: epics E0–E8

All work items in E0–E8 have shipped, apart from the items listed under [Open before launch](#open-before-launch). In short:

- **E0 Foundations:** Composer, PHPUnit, CI, release zip with prefixed dependencies, Playground previews, wp-env integration harness, roles and capabilities, `wp-config.php` secrets, golden parser fixtures with a score report in CI.
- **E1 Directory:** parishes, deaneries and approvers, venues, contacts with trust states, sender learning, CSV import and export, source registry.
- **E2 Email intake:** IMAP adapter on `directorytree/imapengine` ([ADR 0027](decisions/0027-imap-client-library.md)), mailbox settings with Test connection, polling with de-duplication and Processed/Failed/Too large folders, MIME to clean text, automated-mail and SPF/DKIM/DMARC handling, Inbox with retry, retention.
- **E3 Parsing:** section skipping, block splitting, directory lookup, recurrence to RRULE, event types, confidence scoring, update and duplicate matching, unread date/time surfaced ([ADR 0022](decisions/0022-surface-unparsed-date-time-in-the-notes-column.md)).
- **E4 Confirmation and approval:** single-use action tokens, confirmation preview and resend, confirm/deny routing with self-approval, test mode, approver notices and digests (first to act wins), reminders, the capped mail queue.
- **E5 Events:** post type and taxonomy, occurrence expansion, publishing with a change trail, featured flag and admin editing, change notices with Revert and Unpublish.
- **E6 Public:** listing block and shortcode with date, type, parish and deanery filters, Near me ([ADR 0020](decisions/0020-opt-in-geolocation-near-me-sort.md)), single event page, ICS feed and subscribe links ([ADR 0019](decisions/0019-handwritten-ics-feed-renderer.md)).
- **E7 Review and operations:** review queue with categories and bulk actions, candidate detail screen, audit log and per-record panel, health screen with alerts, operator and approver guides with in-screen help, the dean's front-end queue with magic-link sign-in.
- **E8 Posters and PDFs:** see Phase 1.5 above.
- **E12.1:** the OpenAI-compatible AI fallback with a timeout, daily cap and schema validation.

### Done: the lean rewrite (December 2026)

The [December 2026 design review](reviews/2026-12-design-review.md) found the code larger and more layered than the job needed. The rewrite on `claude/lean-rewrite` kept the parsing, PDF, recurrence, ICS and matching algorithms and rebuilt the rest in thin slices:

| Slice | What changed |
|---|---|
| S0 | The design review recorded. Safety net: the golden parser fixtures and their score report, plus a whole-journey wp-env check (`tests/Integration/JourneyCheck.php`, added with S2). |
| S1 | One baseline schema, no pre-release migration chain ([ADR 0026](decisions/0026-one-baseline-schema-before-first-release.md)). |
| S2 | The service locator replaced by a memoised `Context` and per-feature modules. |
| S3 | Jobs, tokens, mail queue, secrets, audit and storage rebuilt in `src/Infra`. |
| S4 | Intake on `directorytree/imapengine`, moved to `src/Intake`, with the review's intake fixes. |
| S5–S6 | Confirmation in `src/Confirm`; review, approval and sign-in in `src/Review`, with scope and sign-in fixes. |
| S7 | Publishing, the event editor, public pages and OCR in `src/Publish`, `src/Public`, `src/Review/Attachments` and `src/Intake/Ocr`. |
| S8 | Directory and operations screens in `src/Directory` and `src/Ops`; the legacy IMAP client and the old WordPress adapter layer removed ([ADR 0027](decisions/0027-imap-client-library.md)). |
| S9 | Documentation re-baselined (this page, architecture, ADR statuses). |

`src/` went from about 71,100 to about 53,300 lines, and 12 interfaces remain. The hook list is pinned by `HookRegistrationTest`, and `CoreIsolationTest` keeps `src/Core` free of WordPress.

## Open before launch

- **Temporary staging check** ([E0.1](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/18), [ADR 0009](decisions/0009-preview-and-test-environments.md)): run the [pre-launch check](testing.md#pre-launch-check-on-a-temporary-staging-instance) on a temporary xneelo instance, then remove it. The create/remove steps are in [hosting environment](hosting-environment.md#temporary-staging-instance-create-then-remove).
- **Owner actions (no code):** set up the external cron pinger ([ADR 0010](decisions/0010-scheduled-jobs-with-2-hour-cron-limit.md)); give the deans' addresses so they can be set up as approvers (until then reviewers approve everything); keep collecting anonymised samples ([fixture anonymisation](fixture-anonymisation.md)).
- **Owner decision [#200](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/200):** may a verified contact's change publish without review? Until answered, it is reviewed ([ADR 0023](decisions/0023-injected-publication-authority-policy.md)). Phase 1 exit criterion 5 below depends on it.
- **Owner decision:** what to do with the prototype table `wp_adct_parish_intake_items` (migrate or drop after confirmation; see [data model](data-model.md)).
- **Pilot** with a few parishes after the staging check.

### Phase 1 exit criteria (the MVP demo)

1. A parish secretary emails a notice with two events (one once-off, one "every first Friday") to the intake mailbox.
2. Within ~15 minutes she receives a confirmation email showing both events as they will appear. This assumes the external pinger is set up; without it, it can take up to 2 hours ([ADR 0010](decisions/0010-scheduled-jobs-with-2-hour-cron-limit.md)).
3. She confirms both. The dean of her deanery and the archdiocese reviewers each get an approval email. The dean approves from the email.
4. The events appear on the public events page (filterable by date, type, parish and near me) and in the ICS feed. The recurring event shows its upcoming dates.
5. She emails a time change for the once-off event. If #200 allows it, a verified contact's change publishes immediately and the dean gets a change notice with a Revert link; otherwise it goes for approval.
6. An email from an unknown address goes through the same confirm-then-approve steps. The approver sees an "unknown sender" warning and the address is linked to a parish.
7. The health screen shows when the mailbox was last checked, the mail queue size, and any errors.
8. Next week's bulletin repeats the "every first Friday" event unchanged. No new confirmation or approval email is sent.
9. A parish in a deanery with no dean set up still gets its events approved, by an archdiocese reviewer.

## Follow-ups from the rewrite

Found during the rewrite and left for separate issues:

- **Test stubs.** Move the remaining shared WordPress test stub hubs (namespaces `Tests\Doubles\Admin` and `Tests\Doubles\Auth`, in `tests/Support/AdminWordPressStubs.php` and `tests/Support/WordPressAuthDoubles.php`) into per-test loading, as was done for the other stubs in `tests/Support`.
- **Approver role side effects.** Assigning a staff member as a deanery approver grants them the `deanery_approver` role and, with it, the 365-day sign-in cookie. Decide whether staff accounts should be exempt.
- **Deactivating a deanery** does not remove its approvers' `deanery_approver` role.
- **Daily digest overflow.** Check what a daily digest does with more than 20 changes in a day.
- **`adct_pi_login_error` notices** may be dead code; confirm and remove, or wire up.
- **Global `$wpdb`.** `Public\EventListing`, `Public\IcsFeed` and `Publish\Events\EventEditor` still use the global `$wpdb` instead of `DatabaseConnection`.
- **Bundle tesseract.js locally** so the emailed page's CSP can drop the jsDelivr paths.
- **Release bootstrap check.** `scripts/check-release-bootstrap.php` only runs against a built zip; consider running its source checks in the unit suite too.

From the final whole-branch review (the 22 verified findings were fixed; these are the decisions and edges left):

- **Stranded approvals with no way out.** A self-approved or portal-submitted candidate whose publish keeps failing can be retried from the review queue but not edited or rejected there (`ReviewQueueRepository::decide()` still requires `approved_by IS NULL`), and `PortalRepository::submit` still counts it as the event's pending change. Add a reviewer "reject stranded row" action, or treat an authority refusal as final.
- **Contact-change retry scope.** Any reviewer or dean in scope can now retry a `contact_change` row, including feed-sourced ones (`approved_by` = `source:N`). The publisher still re-checks the authority. Confirm this is the policy you want.
- **One revert-token minting route.** `Review\RevertRequest` mints its own `REVERT_CHANGE` token because `Publish\ChangeNoticeJob` was out of that fix's area. Extract a shared `revertLink()` helper and tighten `AdminGuideClaimsTest::testOnlyTheChangeNoticeMintsARevertToken` back to one route.
- **Retention failures are only logged.** `RetentionCleanupJob` now continues past a failing mailbox, but its failure recorder is not wired in `Context`; decide whether a retention failure should count toward a mailbox's health.
- **Sign-in ceiling.** At most 40 sign-in links an hour site-wide (`ActionTokenRateLimiter::LOGIN_HOURLY_LIMIT`), so that a flood cannot use up the 100-an-hour mail cap. It also counts requests for addresses with no account, so a determined flood can briefly stop sign-in links (but not confirmations). Tune the constant or add a CAPTCHA if that ever happens.
- **Hash version 3.** The content hash now includes the subject. Mail stored under version 2 hashes is stored once more if it is re-delivered after the deploy (for example after a UIDVALIDITY change).
- **`last_start_at` holds an end time.** The column kept its name to avoid a schema bump; rename it at the next schema change.
- **Postponement with only a new start date.** `EventCandidateRepository::withMatch` back-fills the end from the earlier notice, so a notice that gives only a new start can end before it starts and needs a reviewer edit.

## Phase 2 – Self-service, monitoring and more inputs

**Exit criteria:** a parish contact signs in with a link, stays signed in, and edits or cancels their own event. Overdue parishes get reminders (when switched on). Archdiocesan Google Calendar events appear in the listing.

### E9 – Parish self-service portal ([E9](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/13))
Part A is done ([ADR 0028](decisions/0028-parish-portal-sessions-and-submissions.md); integration check `tests/Integration/ParishPortalCheck.php`):
- [x] Sign-in and long sessions for `parish_contact` (365 days; deanery approvers 30 days)
- [x] My events: list, edit, cancel, duplicate (edits and cancellations go through approval)
- [x] Submit a new event through a form (source `portal`, counts as the sender's confirmation, 10 an hour)

Part B is done ([ADR 0029](decisions/0029-replies-follow-ups-and-portal-invitations.md); integration check `tests/Integration/ConfirmationFollowUpCheck.php`):
- [x] Reply-with-changes: a reply to our confirmation (In-Reply-To/References → our own Message-ID) changes the draft's date, time or place and gets an updated preview to confirm
- [x] One reminder and then expiry for unanswered confirmations (defaults 3 and 10 days, on Settings; **Expired** review-queue tab)
- [x] Admin: invite a contact to My events, and log out everywhere, from the parish's Contacts table
- [x] Review fixes: a one-event updated preview or resend has no **Confirm all**; at most 5 reply previews per confirmation, and a reply that changed nothing does not restart the clock; expiry at most 14 days after the reminder; editing a contact's address unlinks the old account, and My events counts only rows holding the account's own address; staff with a portal role keep the WordPress session length

Still to build:
- Approver notice emails for portal changes and cancellations (today only new events are emailed; changes reach the queue and reminders)
- Match later email bulletins against events first entered on My events (repeat matching still joins inbound messages)
- A venue picker in the shared edit form (venue is a numeric ID)
- The submitter's **Edit** link from the confirmation email (still inactive)
- A reviewer's **Resend confirmation** does not restart the reminder and expiry clock; decide whether it should
- Reply-with-changes reads only date, time, end and place; a title or description change still needs a new email

### E10 – Monitoring and reminders ([E10](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/12))
Done ([ADR 0030](decisions/0030-parish-monitoring-and-reminders.md); integration check `tests/Integration/ParishReminderCheck.php`). Approval reminders were already done.
- [x] Track the last communication received per parish and contact (`parishes.last_received_at`, `parish_contacts.last_seen_at`; processed email from a linked unknown or verified sender, and My events submissions)
- [x] Overdue report against each parish's expected cadence (**Overdue parishes**, sortable, CSV export with the formula guard; cadence blank = site default 30 days, 0 = not monitored)
- [x] Reminder emails to parishes, with global (off by default) and per-parish switches and frequency limits (one per cadence period and a minimum gap, default 14 days; low priority, daily `parish_reminders` job, 10 parishes a step)
- [x] Follow-up log and outcomes (reminders and manual follow-ups on the parish's **Follow-ups** tab and in the report)
- [x] Review fixes: **Receives reminders** defaults to off (schema and both add-contact forms); a future Date header counts as the time the email was processed

### E11 – Calendar and document inputs ([E11](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/15))
Done ([ADR 0031](decisions/0031-calendar-and-pdf-sources.md); integration check `tests/Integration/FeedSourceCheck.php`).
- [x] ICS source adapter (archdiocese Google Calendar) with UID-based sync: new → review, changed → revised or a change for review, cancelled or vanished → cancellation for review; `sabre/vobject` promoted to a prefixed runtime dependency
- [x] Monthly PDF URL source (download, extract, parse into candidates for review; unchanged files skipped, decided events not re-asked)
- [x] `poll_sources` job with a per-run budget; failures recorded on the source and shown on Health; https only, bounded fetches, conditional GET
- [x] **Trusted** sources (settings managers only, audited): a trusted parish calendar's changes follow the publication authority
- [x] Review fixes ([ADR 0034](decisions/0034-bounded-calendar-feeds.md), [ADR 0035](decisions/0035-outbound-fetch-address-checks.md)): only simple recurrence rules are walked, a 20-second parse budget, a poll that dies blocks no other source, https checked on save (old http rows still load), "still ahead" measured from a series' last occurrence (schema 19), and every resolved address checked and pinned for feed fetches

Still to build:
- Match calendar and PDF candidates against events that came by email or My events (web feeds do this since E13; calendars still match only their own items)
- A **Check now** button per source (today a source is fetched only once its poll interval has passed)
- A poll killed by the server shows a note on the source but does not count as a failure (ADR 0034); count it if this happens in practice

### E12 – Optional AI and OCR ([E12](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/14))
Phase 2 items done ([ADR 0032](decisions/0032-ai-provenance-re-review-and-usage-report.md); integration check `tests/Integration/AiProvenanceCheck.php`).
- [x] Show AI provenance in review (fields the AI filled are marked on the review queue, the dean's queue, the edit form, the candidate page, approval emails and the sender's preview; a field a person changes loses the mark)
- [x] A re-review rule for AI-filled fields (an AI-filled title, date, time or venue is never published by a publication authority; a dean, reviewer or the confirming approver must approve it)
- [x] AI and OCR usage report (**Health**: requests, failures, timeouts, provider rate limits, daily-limit hits and cooldown skips per UTC day, provider and model, 30 or 90 days; `provider_usage` table, schema 18)
- A second OCR provider (vision model) only if the owner asks for it

Still to build:
- Optionally block bulk approval of candidates with AI-filled key fields (today the row names them; ADR 0032)
- A CSV export of the usage report, if the owner wants to compare it with the provider's bill

## Phase 3 – Secondary channels

**Exit criteria:** at least one monitored channel produces "found on X" emails, and items the parish accepts and an approver approves publish without duplicates. Met for web feeds (integration check `tests/Integration/WebFeedCheck.php`). See [ADR 0006](decisions/0006-secondary-channels-approach.md) (Proposed for Facebook and WhatsApp), [ADR 0033](decisions/0033-web-feed-sources-and-found-on-confirmation.md) and the design in [Phase 3 channels](phase-3-channels.md).

### E13 – Secondary channels ([E13](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/16))
- [x] Spike: WhatsApp forwarding and the Business Cloud API (design, costs, risks and checklist in [Phase 3 channels](phase-3-channels.md); disabled `WhatsAppCloudAdapter`)
- [x] Spike: Facebook Page connection (Page token) vs alternatives (same document; disabled `FacebookPageAdapter`)
- [x] Batch scheduler for secondary sources (10 items per poll, oldest first, inside the `poll_sources` 30-second budget)
- [x] "Found on X, publish?" flow for monitored sources (the parish's "yes" counts as confirmation; approval still follows; unanswered after 14 days expires)
- [x] Website/RSS source adapter (RSS and Atom through WordPress's SimplePie; https only, 2 MB, conditional GET)
- [x] Cross-source duplicate detection for web feeds (`EventNoticeMatcher` against every source's queued and published events; repeats are linked, not re-created)

Still to build:
- Facebook (option A, Page token per parish) and WhatsApp (option B, Cloud API number), only once the owner chooses them and the checklists in [Phase 3 channels](phase-3-channels.md) are done
- Match an email that arrives after the same event was found on a website (email still matches only its own mailbox's history)
- Let a reviewer resend a "found on" question (Resend confirmation works for email drafts only)
- Web pages without a feed (`web_page` sources) are recorded but not read

## Deferred parser work

Two items from the September 2026 newsletter defects were deliberately deferred:

- **Deadline typing.** #132 resolves "end of September" and similar phrases to the last day of the month, but a deadline is still published as though it were an attendable event. Giving it its own field or type needs a data-model and publishing change, so it is a separate issue. Tracked in [#132](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/132).
- **Rejection notes for parish-name fragments.** #129 stops a sentence fragment being read as a parish name and falls back to the sender's real parish. Recording a note for each rejected fragment was left out, because a bulletin full of fragments would flood the review queue.

## GitHub Project setup

| Field | Type | Values |
|---|---|---|
| Status | Single select | Backlog, Ready, In Progress, Blocked, Review, Done |
| Priority | Single select | P0, P1, P2, P3 |
| Phase | Single select | Phase 0, Phase 1, Phase 1.5, Phase 2, Phase 3 |
| Area | Single select | Data model, Ingestion, Parsing, Admin UI, Publishing, Notifications, Auth, Operations, Testing/CI |
| Depends on | Text | Issue numbers |
| Outcome type | Single select | Epic, Feature, Enhancement, Bug, Research, Operational task |

Labels mirror these fields (`phase-0`, `priority-P0`, `area-parsing`, `research`, `bug`…), so filtering works without the Project board.

## Issue workflow

- Epics use the `Epic` template; implementation tasks use the `Work item` template.
- Every work item names its epic in "Related epic" and is added as a sub-issue of that epic.
- Acceptance criteria describe what a user sees or can do, and can be checked.
- Leave handoff notes in the issue before ending a session.
- When a phase starts, turn its epic checklist lines into work-item issues.

### Working model for contributors (people or agent sessions)
1. Pick one `Ready` issue whose dependencies are done.
2. Move it to `In Progress`.
3. Implement only that issue. Add or extend tests first, especially fixtures for parser changes.
4. **Never remove or weaken a test just to get a build passing** (see [testing](testing.md)).
5. Update the relevant doc in `/docs` if behaviour or design changes; add an ADR for new decisions.
6. Leave handoff notes, then move the issue to `Review` / `Done`.
7. Epics are for overview only. Don't rely on old chat history once issues exist.
