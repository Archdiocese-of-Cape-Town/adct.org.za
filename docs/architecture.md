# Architecture

The parish intake system is one WordPress plugin (`adct-parish-intake`) on the existing adct.org.za site, hosted on xneelo shared hosting. It reads parish notices from an email inbox, extracts the events in them, asks the sender to confirm, has a dean or an archdiocese reviewer approve them, and publishes them to a public events page with an ICS feed.

This page describes how the code is laid out and why. The reasons behind individual choices are in the [decision records](decisions/README.md); history is in the issues and in git.

## Goals

- **Non-technical operators.** No extra servers, no daemons, no command line in day-to-day use.
- **Shared-hosting limits.** PHP 8.2, a 90-second request limit, cron at most every 2 hours, no WP-CLI, an outbound mail cap ([hosting environment](hosting-environment.md)).
- **Offline first.** Parsing is deterministic. AI and OCR are optional and always fall back ([ADR 0005](decisions/0005-offline-first-parsing-with-pluggable-ai.md)).
- **A person decides.** The sender confirms by email; then a dean or an archdiocese reviewer approves, from the email or a screen ([ADR 0004](decisions/0004-trust-and-confirmation-model.md), [ADR 0008](decisions/0008-approval-by-dean-or-archdiocese-reviewer.md)).
- **Testable.** The algorithms in `src/Core` run without WordPress.

## The flow

```mermaid
flowchart LR
    subgraph Inputs
        E[events@adct.org.za<br/>IMAP]
        L[Planned: Google Calendar ICS,<br/>monthly PDF, secondary channels]
    end

    subgraph Plugin["WordPress plugin"]
        P[Poll mailbox<br/>store raw mail]
        X[Process: MIME, PDF text,<br/>optional OCR/AI, parse]
        C[(Event candidates)]
        T{Sender confirms}
        Q[Dean + archdiocese reviewers<br/>first to act wins]
        EV[(adct_event posts<br/>+ occurrences)]
    end

    subgraph Outputs
        W[Events listing<br/>and event page]
        F[ICS feed]
        N[Emails via the mail queue]
    end

    E --> P --> X --> C --> T
    L -.-> P
    T -- confirmed --> Q
    T -- sender is an approver --> EV
    Q -- approved --> EV
    EV -- change notice, revert link --> N
    T & Q --> N
    EV --> W & F
```

1. **Poll.** `Intake\MailboxPollingJob` reads the intake mailbox over IMAP, stores each raw message and its allowed attachments in private storage, de-duplicates, and moves the mail to a Processed folder.
2. **Process.** `Intake\InboundMessageProcessingJob` decodes the stored message, adds PDF text (and poster OCR text when switched on), runs the parsing pipeline and writes draft event candidates. It never publishes or sends mail.
3. **Confirm.** `Confirm\ConfirmationPreviewJob` queues one preview email per inbound message, listing all its candidates, with Confirm / Deny links. The sender's answer is handled by `Confirm\ConfirmationDecisionHandler`.
4. **Approve.** A confirmed candidate becomes `awaiting_approval`. It appears at the same time in the queue of the parish's deanery approvers and of the archdiocese reviewers. `Review\Approval\ApprovalNoticeJob` emails them Approve / Reject / Edit links (per item or as a daily digest). The first decision wins; it can also be made on the wp-admin review queue or the dean's front-end queue.
5. **Publish.** `Publish\CandidatePublisher` creates or updates an `adct_event` post, its occurrence rows and a change-trail row, in one transaction.
6. **Show.** `Public\EventListing` (shortcode `[adct_events]`, block `adct/events`), `Public\EventPage` and `Public\IcsFeed` (`?adct_ics=1`) read only published events.

Special cases:

- **Self-approval.** If the sender is an approver for that parish, their confirmation publishes directly.
- **No dean.** A parish with no deanery, or a deanery with no active approver, goes to archdiocese reviewers only.
- **Routine repeats.** An unchanged event seen again (for example in every weekly bulletin) is matched to the existing event and not sent out again (`Core\Matching\EventNoticeMatcher`).
- **Changes by a verified contact.** The publisher asks an injected `Publish\PublicationAuthorityInterface` whether a verified contact's change may publish without review. The wired policy, `VerifiedContactPublicationAuthority`, says yes for a contact verified for that event's parish; approvers get a change notice with a revert link ([ADR 0023](decisions/0023-injected-publication-authority-policy.md), [ADR 0036](decisions/0036-verified-contacts-publish-changes-directly.md)). `ReviewRequiredPublicationAuthority` remains as the one-line way back.
- **Unknown senders.** The address is recorded as a pending contact. Approvers see an "unknown sender" warning; a directory manager links the address to a parish or blocks it. Confirming does not make a sender trusted.
- **Automated mail.** Auto-replies, bounces and list mail are flagged when polled and never get a confirmation email.

## Code layout

One PSR-4 root, `ADCT\ParishIntake\` → `src/`. The release zip ships `src/Autoloader.php` alongside the namespace-prefixed dependency loader; development and tests use Composer's autoloader.

**Bootstrap.** `adct-parish-intake.php` calls `Plugin::boot()`. That builds one `Context` (the composition root: one memoised getter per service, built on first use) and asks seven `Module` subclasses to register their hooks. A hook resolves its service only when it fires. `tests/fixtures/hook-registrations.txt` lists every hook, priority and argument count, and `tests/Unit/Architecture/HookRegistrationTest.php` fails if the modules drift from it. `PluginBootWithoutWordPressTest` builds every `Context` getter except those in `Context::NEEDS_WORDPRESS` with no WordPress loaded, so a constructor cannot call WordPress.

**Feature folders.** Each folder may call WordPress. One line each:

| Folder | What it holds |
|---|---|
| `src/Infra` | Shared plumbing: `Jobs` (runner, lock, scheduler), `Mail` (queue, sender job, test mode), `Tokens` (emailed action links and their endpoint), `Audit` (append-only log), `Settings/Secrets`, `Storage/PrivateStorage`, `Http` (`HttpClient`, `CallGate`), `Database` (connection, schema installer), `Auth/RoleInstaller`, `Admin/AdminScreen`. `InfraModule`. |
| `src/Intake` | Polling and processing jobs and their stores; `Imap` (adapter on `directorytree/imapengine`, [ADR 0027](decisions/0027-imap-client-library.md)); `Pdf` (text extraction); `Ocr` (opt-in OCR.space); `Ai` (OpenAI-compatible provider); `Feeds` (calendar, PDF and web feed sources; disabled Facebook and WhatsApp adapters); `Admin` (Sources, Mailboxes, Inbox screens). `IntakeModule`. |
| `src/Confirm` | The sender's preview email, its composer and renderer, the confirm/deny handler, the reviewer's resend, replies with changes, and the reminder/expiry job. Hooked from other modules. |
| `src/Review` | The wp-admin review queue and candidate screen, the dean's front-end queue, the shared edit form and save/decide rules (`CandidateReview`), the scoped repository; `Approval` (notice and reminder jobs, approve/reject/edit handlers, recipients); `Login` (magic links); `Portal` (the parish contact's My events page, ADR 0028); `Attachments` (poster preview, client-side OCR control). `ReviewModule`. |
| `src/Publish` | `CandidatePublisher`, `PublicationStore`, promoted source material, the change trail and its notices, revert and unpublish handlers; `Events` (post type, editor, occurrence index and its daily job). `PublishModule`. |
| `src/Public` | Listing, single event page, ICS feed, suburb lookup for Near me. `PublicModule`. |
| `src/Directory` | Parishes, deaneries, venues, contacts and senders: screens, CSV import, repositories, deanery approvers, the snapshot cache the parser reads, parish activity, follow-ups and parish reminders. `DirectoryModule`. |
| `src/Ops` | Health screen and alerts, scheduled-jobs screen, outbound-email screen, overdue-parishes report, audit log screen and per-record panel, the Manual parser and Settings screen, Help tabs, the static report, retention. `OpsModule`. |

**`src/Core`** holds pure algorithms only, with no WordPress functions, classes or globals: `Parsing` (the stage pipeline and confidence scoring), `Pdf` (column-aware text assembly), `Events` (RRULE validation, occurrence expansion, ICS rendering, listing ranges, distance), `Matching`, `Review` (edit validation, queue policy), `Directory` (CSV import, parish/venue/sender lookup), `Ingestion` (MIME parsing, headers, automated-mail detection, content hashing), `Approval` (route resolution), `Auth` (the role and capability map), `Database` (`SchemaDefinitions`), `Ocr`, `Sources`, `Support` (text cleanup, clock) and `Ports`. `tests/Unit/Architecture/CoreIsolationTest.php` enforces the rule by tokenising every Core file.

**Interfaces.** Twelve remain, each with a real reason (more than one implementation, or a test seam at a boundary): `Core\Ports\AiProviderInterface`, `ApprovalRouteRepositoryInterface`, `ClockInterface`, `DirectorySnapshotProviderInterface`, `EventTypeKeywordProviderInterface`, `PlaceCoordinateLookupInterface`; `Core\Parsing\Contracts\StageInterface`; `Intake\Imap\MailboxInterface`; `Infra\Mail\MailerInterface`; `Infra\Tokens\ActionTokenActionHandlerInterface` and `AtomicActionTokenHandlerInterface`; `Publish\PublicationAuthorityInterface`.

**Database.** Custom tables live in the site's WordPress database and are reached through `Infra\Database\DatabaseConnection` (`EventListing`, `IcsFeed` and `EventEditor` still use the global `$wpdb` directly). There is one baseline schema and no pre-release migration chain ([ADR 0026](decisions/0026-one-baseline-schema-before-first-release.md)); `SchemaDefinitions::VERSION` is the schema version. Tables, columns and state machines are in the [data model](data-model.md).

**Dependencies.** Library first ([ADR 0017](decisions/0017-library-first-protocol-and-format-handling.md)): `zbateson/mail-mime-parser` for MIME, `prinsfrank/pdfparser` for PDF, `directorytree/imapengine` for IMAP, `sabre/vobject` for reading calendar feeds ([ADR 0031](decisions/0031-calendar-and-pdf-sources.md)); RSS and Atom are read with the SimplePie that WordPress ships, so it is not bundled ([ADR 0033](decisions/0033-web-feed-sources-and-found-on-confirmation.md)). They are namespace-prefixed into the release zip with Strauss, and our code resolves their classes by name at runtime ([ADR 0024](decisions/0024-runtime-resolution-of-prefixed-dependency-classes.md)). The ICS writer is handwritten and checked by the same library in tests ([ADR 0019](decisions/0019-handwritten-ics-feed-renderer.md)).

## Intake

**Polling** (`MailboxPollingJob`). Mailboxes are polled by UIDVALIDITY and UID, within the job budget. Each raw RFC 822 message and its eligible attachments are stored before the checkpoint moves. Messages are de-duplicated by source plus Message-ID or a content hash; a reused Message-ID with different content is stored under a new identifier. The adapter checks the advertised `RFC822.SIZE` before fetching a message and enforces the limit again on the length actually received (a body whose length differs from the advertised size is accepted, since some servers estimate it); oversized mail is recorded and moved to a Too large folder. A message that cannot be fetched or parsed is retried on later runs and, after three attempts, moved to a Failed folder; it does not count against mailbox health, so one bad email cannot mark a mailbox unreliable. Connection, TLS, login, storage and folder failures do count. `SourceHealthRecorder` records checks and failures.

**Storage.** Raw mail and attachments go to `Infra\Storage\PrivateStorage`: an unguessable directory under uploads with deny rules, names of 64 hex characters, symlinks refused. Attachments are kept only when both the declared type and the file signature are allowed (PDF, JPEG, PNG, WebP, HEIC, HEIF; 15 MiB each).

**Calendar and PDF sources** (`Intake\Feeds`, [ADR 0031](decisions/0031-calendar-and-pdf-sources.md)). `SourcePollingJob` hands each due `ics` or `pdf_url` source to `FeedPoller`, which fetches it with `HttpClient::get()` (https only, no private hosts, redirects re-checked, timeout and byte cap, conditional GET). `IcsFeedParser` reads the calendar with `sabre/vobject` into `Core\Sources\FeedEvent`s in the site timezone, keeping a storable `RRULE` or expanding any other for 120 days. `Core\Sources\FeedSync` decides per UID whether to queue a new candidate, revise an undecided one, or ask to change or cancel a published event, and `FeedStore` writes that with its `source_items` row and audit row. A PDF goes through the existing extractor and parsing pipeline into candidates. Everything is `awaiting_approval`; a trusted parish feed's changes are put to the publication authority. Failures go to `SourceHealthRecorder`.

**Web feed sources** (`Intake\Feeds`, [ADR 0033](decisions/0033-web-feed-sources-and-found-on-confirmation.md), design in [Phase 3 channels](phase-3-channels.md)). The same poller fetches an `rss` source and `RssSync` reads it: `RssFeedReader` (WordPress's bundled SimplePie, given the body only), `Core\Sources\FoundItems` (10 unseen items per poll, oldest first; only upcoming dated events), the normal pipeline, then `EventNoticeMatcher` against the parish's queued and published events from every source. A repeat is linked (`source_items.status = linked`, `feed_item_linked` audit row); anything else is a `draft` and `Confirm\FoundOnEmail` asks the parish's verified contact "found on X, publish?" with the usual Confirm and Deny tokens, which `ConfirmationDecisionHandler` accepts as the parish's confirmation (never an approval). `FacebookPageAdapter` and `WhatsAppCloudAdapter` are registered with the poller but disabled.

**Processing** (`InboundMessageProcessingJob`). Each claim counts an attempt; a claim older than 10 minutes is taken back, and a row claimed three times without finishing is marked failed, so a message that kills PHP cannot block the queue. Failures are stored as operator-facing reasons; the Inbox screen can requeue failed rows. Blocked senders are ignored; automated mail with candidates stays as drafts for review.

**Text.** `Core\Ingestion\MimeMessageParser` decodes the message; `Core\Support\EmailTextCleaner` separates quoted replies, signatures and forwarded headers. `Intake\Pdf\PdfTextEnrichmentService` adds each PDF's text layer as a marked section, read column by column by `Core\Pdf\ColumnAwareTextAssembler` within size, page and time limits ([ADR 0015](decisions/0015-pure-php-pdf-text-extraction.md)). When an operator has switched it on, `Intake\Ocr\OcrTextEnrichmentService` does the same for image posters through OCR.space, in the queue only, with a per-message time budget and a daily cap ([ADR 0021](decisions/0021-opt-in-server-side-queue-ocr.md)). A reviewer can also run OCR in their own browser ([ADR 0018](decisions/0018-client-side-ocr-for-image-posters.md)). None of these can fail a message: an unreadable file is recorded and listed for manual entry.

**Parsing** (`Core\Parsing\Pipeline`). The stages are: skip non-event sections (Mass times, intentions, sick lists, finances and so on; `SectionSkipper`), split the bulletin into blocks (`BulletinBlockSplitter`), extract title, date, time and venue (`RuleBasedExtractionStage`), look up parish and venue in the directory (`DirectoryLookupStage`), detect recurrence and emit a validated RRULE (`RecurrenceDetectionStage`), classify the event type from editable keyword lists (`EventTypeClassifier`), score confidence, and optionally ask the AI provider to fill gaps. `Pipeline::parseAll()` returns a `ParseOutcome` with at most 50 candidates. A date or time that was found but could not be read is kept as a note and shown to every reviewer; an unread date blocks approval until acknowledged ([ADR 0022](decisions/0022-surface-unparsed-date-time-in-the-notes-column.md)).

### Confidence scoring

Each stage records how it got each value (`FieldEvidence`: read from the notice, from the directory, inferred, from AI, or unsupported). `CandidateScorer` turns that into per-field and overall scores once, at the end. Defaults: overall review threshold 0.55, field warning threshold 0.60, both editable under Settings. The score decides what a person is asked to check; it never ranks events and never publishes anything. See [development guide](development.md#confidence-settings).

### AI

`Intake\Ai\OpenAiCompatibleProvider` is off by default. It is called only from the cron-driven processing job, within a per-message and per-run time budget below the job lock, and behind `Infra\Http\CallGate` (an atomic daily cap with cooldown after 429 or 5xx, shared with OCR). Email text is untrusted in the prompt; output is schema-validated and never decides publishing. Only an administrator may change the API base URL, because the stored key is sent there.

The AI only fills fields the parser left empty, and lists them in `fields.ai_fields_filled`. `Core\Review\AiFilledFields` reads that list for the review queue, the dean's queue, the edit form, the detail page, approval emails and the sender's preview; an edit or a reply that changes a field removes it from the list. `Publish\CandidatePublisher` never lets a publication authority publish a candidate whose title, date, time or venue is AI-filled ([ADR 0032](decisions/0032-ai-provenance-re-review-and-usage-report.md)). `Infra\Http\ProviderUsage` counts AI and OCR requests, failures, timeouts, rate limits, cap hits and cooldown skips per UTC day, provider and model: `CallGate::reserve()` counts the request or the skip, and the provider reports the outcome through `CallGate::record()`. The **Health** page shows 30 or 90 days.

## Confirmation, review and approval

- **Confirmation.** One email per inbound message, HTML and plain text, priority 1. The sender may confirm all, or confirm or deny each event. Low-confidence and unsupported values are marked in the preview. A reviewer who corrects a candidate can resend the preview from the candidate screen (`Confirm\ConfirmationResendService`). A reply to any of our previews (matched by our own Message-ID in `In-Reply-To`/`References`) from the recipient or a verified contact of the parish changes the draft's date, time or place through the reviewer's edit validator and gets an updated preview (`Confirm\ReplyWithChanges`); `Confirm\ConfirmationFollowUpJob` sends one reminder and later expires what nobody confirmed ([ADR 0029](decisions/0029-replies-follow-ups-and-portal-invitations.md)).
- **Routing.** `Core\Approval\ApprovalRouteResolver` finds the parish's deanery and its active approvers. Deanery approvers and archdiocese reviewers see the item at the same time.
- **First to act wins.** `Review\ReviewQueueRepository::decide()` is one conditional `UPDATE`; a second decision finds nothing to change. Emailed links (`Review\Approval\ApprovalDecisionHandler`), the wp-admin queue (`ReviewQueuePage`) and the dean's front-end queue (`FrontEndApprovalQueue`) all go through it and write the same audit rows.
- **Scope.** A dean sees and acts only on parishes in their own active deanery assignments. Scope is re-read from the database on every request and every write, including a changed parish or venue in an edit. Reviewers (`adct_pi_review`) act across all deaneries.
- **Sender identity.** Approver notices, reminders and the emailed link pages show `Submitted by: <address> (<display name>)`. The display name is identity only, never trust evidence; a missing name reads `(no name supplied)`. The trust signals are the unknown-sender and DMARC warnings.
- **Live authority.** Every emailed handler re-resolves the recipient's current approver role when the link is used, on both the preview and the action, so a dean who has moved deanery cannot act on an old link.
- **Edits.** Reviewers and deans share one edit form (`CandidateEditForm`) and one set of rules (`CandidateReview`, `Core\Review\CandidateEditValidator`). Dates are day-first and validated strictly.
- **Ambiguous matches and duplicates** must be resolved by a person before approval; they cannot be bulk-approved.
- **Reminders.** `ApprovalReminderJob` (job `monitoring`) emails approvers once per event after a configurable idle period (default 3 days), with global and per-approver switches.
- **Parish monitoring** ([ADR 0030](decisions/0030-parish-monitoring-and-reminders.md)). `Directory\ParishActivity` moves `parishes.last_received_at` and `parish_contacts.last_seen_at` forward when a linked contact's mail is processed (auto-replies excepted) or a contact submits on My events. `Core\Directory\ParishCadence` decides who is overdue (parish cadence, or the site default of 30 days; 0 = not monitored). `Ops\OverdueParishesPage` is the sortable report with CSV export and the parish's **Follow-ups** tab, where staff log calls and visits with an outcome (`Directory\FollowUpRepository`). `Directory\ParishReminderJob` (job `parish_reminders`) emails opted-in contacts of overdue parishes, off until switched on, at most once per cadence period and minimum gap.
- **Change notices and revert.** `Publish\ChangeNoticeJob` mails approvers a before/after summary of each change to a published event, with Revert and Unpublish links. The handlers re-check live authority and refuse if a later change exists. Revert also refuses when the event no longer equals the change's `after_payload` (a later wp-admin edit writes no trail row), and moves the candidate states back with the event. `ChangeHistoryBox` shows the same trail read-only on the event screen.
- **Notice frequency.** A dean picks per-item notices or a daily digest from a link in the notice (`NotifyModeChangeHandler`); reviewers set it on their profile.

## Publishing and public output

- `adct_event` is a custom post type with an editable `adct_event_type` taxonomy (`Publish\Events\EventPostType`). Admins can also create and edit events directly (`EventEditor`).
- An occurrence table holds each dated instance in a rolling 12-month window (`Publish\Events\Occurrences`, expanded by `Core\Events\OccurrenceExpander` in `Africa/Johannesburg`). Rows exist only for published events and are replaced in one transaction.
- `PublicationStore::publish()` writes the post, its occurrences, an `event_changes` row and the `event_published` audit row in one transaction.
- **Source material.** A reviewer may promote an intake attachment (a poster or bulletin) to the media library, from the review queue or the event screen. It is never automatic, the stored name is generated, and each promotion or removal is audited ([ADR 0025](decisions/0025-promotion-is-explicit-and-the-media-library-copy-is-the-source-material.md)).
- **Listing.** Server-rendered, filterable by date range, type, parish and deanery, with plain GET links so JavaScript is optional. Short-lived transients cache only fixed preset pages; a generation number invalidates them on any event change.
- **Near me.** Opt-in browser location or a typed suburb, resolved against stored parish and venue coordinates; no geocoding service is called and the visitor's location is never stored ([ADR 0020](decisions/0020-opt-in-geolocation-near-me-sort.md)).
- **ICS.** `?adct_ics=1`, optionally by parish or type, rendered by `Core\Events\IcsCalendar` with `TZID=Africa/Johannesburg` and a `VTIMEZONE`, escaped and folded per RFC 5545. The listing offers subscribe links (`Core\Events\IcsFeedLinks`).
- **Event page.** A theme-overridable template (`templates/single-adct_event.php`) with an add-to-calendar download and promoted source material.

## Scheduled jobs

Jobs live on the framework in `src/Infra/Jobs` ([ADR 0010](decisions/0010-scheduled-jobs-with-2-hour-cron-limit.md)). A job says whether it is due and processes one item per step. `JobRunner` takes a lock, resumes from the saved checkpoint, and stops at a **60-second** or **100-item** budget, saving the checkpoint after each item. The lock lease is 180 seconds. `JobLock` takes the lock with `INSERT IGNORE` and takes over an expired lock only with a compare-and-swap, so two runs cannot both hold it. Job state (last run, last success, last error, item count, checkpoint) is kept in non-autoloaded options. `JobScheduler` registers one ten-minute WP-Cron event per job.

| Job | Due every | Work |
|---|---|---|
| `framework_heartbeat` | 10 min | Exercises the scheduler; no other work. |
| `poll_mailboxes` | 10 min | Poll mailboxes, store raw mail, file it. |
| `poll_sources` | 10 min | Fetch due calendar (ICS), PDF and web feed (RSS) sources, one per step, for at most 30 s; sync calendar and PDF events into the review queue (ADR 0031), and ask the parish about web feed events (ADR 0033). |
| `process_inbound_messages` | 10 min | Parse stored mail into draft candidates. |
| `queue_confirmation_previews` | 10 min | Queue one preview email per parsed message. |
| `confirmation_follow_ups` | hourly | One reminder after N days, then expiry after M days, for unanswered previews (ADR 0029). |
| `queue_approval_notices` | 10 min | Queue approver notices (at most 20 events each) or daily digests after the digest hour (default 07:00). |
| `queue_change_notices` | 10 min | Queue change notices or digests for published events. |
| `send_mail` | 10 min | Send queued mail within the hourly cap. |
| `expand_occurrences` | daily | Rebuild occurrence rows for the rolling window. |
| `monitoring` | daily | Approval reminders. |
| `parish_reminders` | daily | "Any events?" emails to overdue parishes, 10 parishes a step, when switched on (ADR 0030). |
| `retention_cleanup` | daily | Delete opted-in raw mail, attachments, Processed-folder mail the plugin moved, expired tokens and old logs. |

**The 2-hour constraint.** xneelo cron can run at most every 2 hours and there is no WP-CLI. Jobs therefore have several triggers: WP-Cron on site visits; a 2-hourly xneelo cron job that requests `wp-cron.php` over HTTP; an optional external pinger every 5–10 minutes; and **Run now** on the Scheduled jobs screen and **Check now** on the Health screen, which also read a mailbox before its own interval (`Job::beginManualRun()`) and report what was not read (`Intake\MailboxCheckReport`). The intervals above are "due" times: a job runs on the first trigger after it is due, so without the pinger a step may wait up to 2 hours. The health screen warns when nothing has run for 2 h 15 min (`Ops\HealthAlerts`).

## Outbound mail

All plugin mail goes through `Infra\Mail\MailerInterface`, implemented by `MailQueue` ([ADR 0011](decisions/0011-outbound-email-queue-with-hourly-cap.md)). Nothing in a web request sends directly.

- One recipient per message, fully composed before it is queued.
- Each row gets its own random Message-ID at enqueue (`mail_queue.message_id`), stamped on that one send only, so a reply can be traced to the email it answers (ADR 0029).
- Priorities: 1 login and confirmation, 2 approver and change notices, 3 reminders and digests.
- **Hourly cap.** At most 100 successfully sent recipients in any rolling 60 minutes by default; `ADCT_PI_MAIL_HOURLY_CAP` in `wp-config.php` sets 1–500. Claims reserve capacity atomically. A delivery with an unknown outcome holds its reservation for the full window before retrying.
- Up to 5 attempts with exponential back-off. A `(recipient, group_key)` unique index makes queueing idempotent; changed content under the same key is an error.
- **Test mode** (`TestModeSettings`) suppresses mail to anyone not on an exact address or domain allow-list. Empty or invalid settings fail closed.
- Delivery uses `wp_mail()`, which the site routes through FluentSMTP.

## Security model

- **Capabilities.** Screens and actions check dedicated capabilities (`adct_pi_manage_settings`, `adct_pi_manage_directory`, `adct_pi_review`, `adct_pi_view_reports`, `adct_pi_approve_deanery`, plus the `adct_event` post capabilities). The map is in `Core\Auth\Capabilities`; `Infra\Auth\RoleInstaller` adds roles and missing capabilities without removing others. Every admin action also checks a nonce.
- **Portal roles.** `parish_contact` and `deanery_approver` are read-only roles. They are kept out of wp-admin and the admin bar, except for AJAX and `admin-post.php` (`OpsModule::restrictWpAdminForPortalRoles()`).
- **Action tokens** (`src/Infra/Tokens`). 32 random bytes, base64url; only the SHA-256 hash, purpose, subject, email and expiry are stored. Event links last 14 days, sign-in links 30 minutes. A token is **single-use**: only a nonce-checked POST consumes it. **GET never changes state**, so link scanners are harmless. Expiry is checked before use. Requests for a fresh link are limited per email and per IP, and the limiter stores no raw address.
- **Emailed pages.** Responses are `no-store`, `no-referrer` and `noindex`, and carry a strict **Content-Security-Policy** (`default-src 'none'`, `form-action 'self'`, `frame-ancestors 'none'` and so on). A page that shows a poster with the OCR control adds only the exact plugin asset URLs and the pinned tesseract.js paths it loads (`OcrControl::contentSecurityPolicy()`).
- **Magic links** (ADR 0007). Only portal-only accounts can get one: an account with any staff capability, `edit_posts`, `manage_options` or a per-user capability grant is refused, both when the link is issued and when it is used (`LoginHandler::portalUser()`). The link shows a confirmation page; only the POST signs in. The request form gives the same answer for every address, is limited per IP (20 an hour) and per address (one a minute), and sends through the mail queue. Portal roles get a long auth cookie: parish contacts 365 days (`ADCT_PI_AUTH_COOKIE_LIFETIME_DAYS`), deanery approvers 30 days (`ADCT_PI_APPROVER_COOKIE_LIFETIME_DAYS`, ADR 0028).
- **My events** (ADR 0028, `Review\Portal`). A signed-in parish contact's parishes are re-read from verified `parish_contacts` rows on every request, and posted event, parish and venue IDs are looked up only inside them. Every handler checks its nonce. Submissions become `awaiting_approval` candidates with `source = 'portal'`, through the reviewer's edit validator. They count as the sender's confirmation (audit row in the same transaction), are limited to 10 an hour per user, and allow one pending change per event. They are published only by approval, or by a contact change the injected publication authority allows; the wired one allows a verified contact's changes at once (ADR 0023, 0036). A directory manager invites a verified contact (creating or linking a portal-only account and queuing a 72-hour single-use link) or logs the account out everywhere (all WordPress sessions destroyed, unused login tokens revoked) from the parish's Contacts table (`Directory\PortalAccounts`, ADR 0029).
- **Untrusted input.** Email bodies, headers, filenames and AI output are untrusted. Output is escaped; email HTML is never rendered. `Authentication-Results` headers are trusted only from an explicitly configured receiving-server ID (none by default); a DMARC failure is shown to reviewers and stops self-approval.
- **Secrets** (`Infra\Settings\Secrets`). A `wp-config.php` constant (`ADCT_PI_AI_API_KEY`, `ADCT_PI_OCR_API_KEY`, `ADCT_PI_IMAP_PASSWORD`, `ADCT_PI_IMAP_PASSWORD_MAILBOX_<ID>`) overrides the stored option. Stored secrets are never autoloaded and never shown again. A mailbox password is bound to the mailbox's host and username; changing either drops it, so a settings manager cannot redirect a password to another server.
- **IMAP.** TLS with peer and hostname verification always; plain or unverified connections are test-only options.
- **Audit.** Decisions, publications, contact changes, settings changes and source-material promotions write to the append-only `adct_pi_audit_log`. The Audit log screen and the per-record panel (`SubjectAuditPanel`) are read-only.
- **Uninstall** removes the plugin's roles and capabilities. Tables and data stay until the owner decides otherwise.

## More

- [Data model](data-model.md): tables, state machines, retention.
- [Testing](testing.md): test layers, fixtures, integration checks, release checks.
- [Development guide](development.md): setup, rules, where things are.
- [Operator guide](operator-guide.md) and [approver guide](approver-guide.md): how people use it.
- [Hosting environment](hosting-environment.md): xneelo limits.
- [Decision records](decisions/README.md).
- [Backlog](parish-intake-project-backlog.md).
