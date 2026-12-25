# Data model

All custom tables live in the **site's existing WordPress database** (MySQL; on xneelo this is MariaDB 10.11, a MySQL-compatible server). No separate database is needed. SQL must work on both MySQL 8 and MariaDB 10.11: no engine-specific features, and JSON is stored in `longtext`. Tables use the WordPress table prefix (shown as `wp_` here) and the `adct_pi_` namespace. Every table has an auto-incrementing `bigint(20) unsigned` `id` and UTC `created_at` / `updated_at` columns. Local-time values are stored with the timezone `Africa/Johannesburg`. The table definitions live in `Core\Database\SchemaDefinitions`; `Infra\Database\SchemaInstaller` applies them with `dbDelta` and records the version in `adct_pi_db_version`. Before the first non-prerelease GitHub Release there is one baseline and no migration chain ([ADR 0026](decisions/0026-one-baseline-schema-before-first-release.md)); data that must survive still needs a tested migration, and after that release every schema change needs a versioned migration ([ADR 0016](decisions/0016-pre-release-schema-changes.md)). Scheduled-job checkpoints, locks, and run history are stored in non-autoloaded WordPress options and do not add custom tables.

**Current schema version: 20.** The single pre-release baseline ([ADR 0026](decisions/0026-one-baseline-schema-before-first-release.md)) was version 12; version 13 adds `inbound_messages.attempts` and `started_at`; version 14 adds `event_candidates.source`; version 15 adds `mail_queue.message_id` and `inbound_messages.confirmation_sent_at` / `confirmation_reminded_at` ([ADR 0029](decisions/0029-replies-follow-ups-and-portal-invitations.md)); version 16 adds `parishes.last_received_at` ([ADR 0030](decisions/0030-parish-monitoring-and-reminders.md)); version 17 adds `sources.trusted`, `event_candidates.source_id` and the `source_items` table ([ADR 0031](decisions/0031-calendar-and-pdf-sources.md)); version 18 adds the `provider_usage` table ([ADR 0032](decisions/0032-ai-provenance-re-review-and-usage-report.md)); version 19 renames `source_items.starts_at` to `last_start_at` ([ADR 0034](decisions/0034-bounded-calendar-feeds.md)) and makes `parish_contacts.receives_reminders` default to `0`; version 20 adds `attachments.candidate_id` ([ADR 0037](decisions/0037-posters-uploaded-on-my-events.md)). A fresh install creates the 21 `adct_pi_*` tables below in one step, and there is no migration chain. A database recorded at version 11 to 18 gets the baseline re-applied with `dbDelta` (which adds the new columns) and is re-stamped; any other older pre-release database is reported on the admin screen and left untouched, to be replaced by a fresh install. `adct_event` remains a WordPress custom post type and is not a custom table. JSON is stored in `longtext`, booleans in `tinyint(1)`, and indexed `varchar` columns are no longer than 191 characters for utf8mb4 key limits. The composite mail queue index `(recipient, group_key)` is 1,528 bytes at utf8mb4 (191 characters × 4 bytes × 2 columns), within the 3,072-byte InnoDB index limit for MySQL 8 and MariaDB 10.11. Relationships shown as foreign keys below are logical references; physical foreign-key constraints are intentionally not used. Unless stated otherwise, IDs are unsigned `bigint(20)`, UTC instants are `datetime`, `occurrences.start_local_date` is `date`, and enum-like values use `varchar` rather than database `ENUM`. `attachments.size_bytes` is unsigned `bigint(20)`, `event_candidates.confidence` is `decimal(4,3)`, `mail_queue.subject` is `varchar(255)`, action-token `created_ip` is `varchar(45)`, and event-change snapshots use `before_payload` / `after_payload` `longtext` columns.

A database newer than this build's version is reported and left untouched; downgrading is not supported. Recreate only a disposable isolated test database; never reset an installation containing data to keep.

The prototype table `wp_adct_parish_intake_items` is retained as a legacy table. The schema installer neither alters, drops nor migrates it; the current Manual parser and static report continue using it unchanged. Its future disposition is pending an explicit owner decision: migrate its rows into `inbound_messages` + `event_candidates`, or drop it only after explicit admin confirmation. It must never be dropped silently.

## Entity overview

```mermaid
erDiagram
    DEANERY ||--o{ PARISH : groups
    DEANERY ||--o{ DEANERY_APPROVER : "approved by"
    PARISH ||--o{ PARISH_CONTACT : has
    PARISH ||--o{ SOURCE : has
    SOURCE ||--o| MAILBOX : "connection settings"
    PARISH ||--o{ VENUE : has
    SOURCE ||--o{ INBOUND_MESSAGE : produces
    INBOUND_MESSAGE ||--o{ ATTACHMENT : has
    INBOUND_MESSAGE ||--o{ EVENT_CANDIDATE : "parsed into (1..n)"
    EVENT_CANDIDATE }o--o| EVENT : "creates / updates"
    EVENT ||--o{ OCCURRENCE : expands
    EVENT ||--o{ EVENT_CHANGE : "history"
    EVENT_CANDIDATE ||--o{ ACTION_TOKEN : "confirm / approve / edit"
    PARISH ||--o{ FOLLOW_UP : reminders
```

## Tables

### `adct_pi_deaneries`
| Column | Notes |
|---|---|
| id | PK |
| name, slug | e.g. "Central Deanery" |
| dean_name, vice_dean_name, secretary_name | display only; approval rights come from `deanery_approvers` |
| status | `active`, `inactive` |

The 8 official deaneries are seeded from [`data/seed/deaneries.csv`](../data/seed/README.md). A deanery with **no active approver** still works: its items go to archdiocese reviewers only ([ADR 0008](decisions/0008-approval-by-dean-or-archdiocese-reviewer.md), point 7).

### `adct_pi_deanery_approvers`
| Column | Notes |
|---|---|
| id | PK |
| deanery_id | FK |
| wp_user_id | WordPress user with the `deanery_approver` role |
| email | where approval emails go |
| label | e.g. "Dean", "Assistant" |
| notify_mode | `each` (email per item, default) or `digest` (daily) |
| reminders_enabled | bool |
| active | bool; a deanery can have several active approvers |

Archdiocese reviewers aren't listed here. They are WordPress users with the `adct_pi_review` capability and approve anything.

**The two places a notification preference lives (#169), and why there are two.** The choice is one concept with two different actors, and the two actors authenticate in different worlds:

- **Deanery approvers** are stored per assignment in this column. They authenticate by emailed link and have no wp-admin account ([ADR 0007](decisions/0007-auth-with-wordpress-users-and-magic-links.md)), so until #169 an administrator on the Deaneries screen was the only party who could set it.
- **Archdiocese reviewers** store the same choice as user meta (`adct_pi_approval_notify_mode`, with `adct_pi_approval_reminders`) because they already sign in to wp-admin for the review queue and set it on their own profile screen.

The split is deliberate and is not being merged. The two roles are resolved by different tables and different routes, they can hold both roles at once, and collapsing them would mean either giving deans a wp-admin account (contradicting ADR 0007) or making the per-item notice job read user meta for a user who may never sign in. What #169 adds is not a third store: it is a **write path** to the existing column, reached from the link in the approver's own email, which changes only the row belonging to the person who clicked it. #169 needed **no schema migration and no `db_version` bump** — the column it writes was already in the canonical CREATE TABLE set.

A person who approves for more than one deanery has more than one row here. The self-service link therefore applies the chosen mode to **every assignment that is live at the moment the button is pressed** — assignment `active = 1` and its deanery still `status = 'active'` — read inside the transaction rather than taken from the token. A dean moved to a single deanery between receiving the mail and pressing the button changes only the one assignment they still hold. Per-deanery modes remain available to an administrator on the Deaneries screen for anyone who needs them to differ, and the confirmation page says so when it detects that the current rows disagree.

The approval-route resolver reads a parish, its deanery status and all of its approver assignments in one repository call. It routes only active assignments in an active deanery; a missing deanery, inactive deanery or deanery with no active approver returns an empty approver list and sends the item to archdiocese reviewers only. Deactivating an approver preserves its row for later reactivation.

Approver WordPress accounts are created with a random password and no notification email. Assigning an existing user adds the `deanery_approver` role without replacing other roles. The role is removed only after the user has no active approver assignments in any deanery.

### `adct_pi_parishes`
| Column | Notes |
|---|---|
| id | PK |
| name, slug | e.g. "Woodstock: St Mary's" (the directory uses "Area: Church") |
| area, church | e.g. "Woodstock", "St Mary's"; the parser matches both |
| kind | `parish`, `outstation`, `mass_centre`, `group`, `archdiocese`, `school`, `other` |
| parent_parish_id | FK → parishes; set for outstations, mass centres and parishes administered by another parish. Contacts of the parent parish may submit for them. |
| deanery_id | FK → deaneries; null for groups/offices without a deanery (their events go to archdiocese reviewers only) |
| address, suburb | |
| latitude, longitude | decimal(9,6); used for "near me" distance sorting and to give a suburb visitor a starting point |
| website, phone | |
| official_source_id | FK → sources; the parish's current official source (kept in sync with `sources.role`) |
| expected_cadence_days | days between expected notices; null = the site default (30, Settings), `0` = not monitored ([ADR 0030](decisions/0030-parish-monitoring-and-reminders.md)) |
| reminders_enabled | per-parish on/off for overdue reminders; the site switch (off by default) must also be on |
| last_received_at | last email from a linked contact (trust `unknown` or `verified`, not an auto-reply) or My events submission; only moves forward; null = never |
| status | `active`, `inactive` |
| notes | admin notes |

The 124 parishes, outstations and mass centres are seeded from [`data/seed/parishes.csv`](../data/seed/README.md) (public directory data; only official `@adct.org.za` office emails, which become `verified` contacts on import).

### `adct_pi_venues`
| Column | Notes |
|---|---|
| parish_id | FK → the parish that owns this venue |
| source_parish_id | nullable unique FK → an imported outstation or mass-centre parish; supports idempotent directory imports |
| name, aliases | aliases are a JSON list in `longtext`; each can also be entered as a comma-separated or newline-separated value |
| address, suburb | the venue's own location description |
| latitude, longitude | optional `decimal(9,6)` coordinates |
| is_default | bool; one active default per parish whenever it has active venues |
| status | `active`, `inactive`; inactive venues are not lookup candidates |

Selecting a default clears the flag from the parish's other venues. Deactivating a default promotes another active venue; the final active venue cannot be deactivated. Names and aliases are matched case- and punctuation-insensitively, treating `St`/`Saint`, apostrophe variants, and trailing `Church`/`Hall` as equivalent for lookup. Imports create a provisional default from the parish church/name when needed and create a parent-parish venue for linked outstations and mass centres without changing their child-parish records. Automatically generated defaults should be reviewed by an operator.

### `adct_pi_parish_contacts` (sender registry)
| Column | Notes |
|---|---|
| id | PK |
| parish_id | `0` for an unlinked pending sender; otherwise a parish link (one email can be linked to several parishes via repeated rows) |
| email | normalised to lower-case, unique per parish |
| display_name, role_label | e.g. "Fr John", "Secretary", "Office" |
| trust | `unknown`, `pending`, `verified`, `blocked` |
| suggested_parish_id | nullable best guess only; never a parish link or trust evidence |
| suggestion_source | nullable `signature`, `parser`, `body` or `domain` evidence label |
| verified_at | set when the contact confirms via token or an admin links them |
| wp_user_id | set when a portal account exists; **Invite to My events** sets it on every row of the address ([ADR 0029](decisions/0029-replies-follow-ups-and-portal-invitations.md)); changing the row's email clears it, and My events only counts a row whose email is the account's own |
| last_seen_at | last message (not an auto-reply) or My events submission from this address at this parish; only moves forward |
| receives_reminders | bool, default `0`; a learned `pending` sender is always stored as `0`, and confirming it keeps `0` |

Reminder opt-in: `receives_reminders` is `0` for every address the plugin learns on its own, and stays `0` when an
administrator later confirms it on the Senders screen. A learned address has never agreed to receive reminders, so
neither learning nor confirmation may opt it in. Only an operator ticking **Receives reminders** when linking an
address, or saving that checkbox on the parish contact, enables it. Reminder work (#70) must treat anything other than
an explicit opt-in as "do not send".

Trust belongs to the **normalised email address**, not an individual parish link. The schema represents an address linked to several parishes as one row per `(parish_id, email)`; the Core contact service keeps `trust` and `verified_at` consistent across every row for that address. Blocking an address therefore blocks it at every linked parish, and verifying it verifies every link.

Learning rule: when a non-automated message from an unknown From address produces an event candidate, create or reuse a `pending` contact with `parish_id = 0`, even when no parish can be guessed. A unique signature, parser, body-text or verified-contact-domain match is stored separately in `suggested_parish_id` and `suggestion_source`, never as a parish link or trust evidence; ambiguity leaves the suggestion empty. Retries use the exact normalised email and preserve the first suggestion. An administrator must choose the parish in Unknown Senders and explicitly confirm the link; confirmation verifies the address but does not approve any new event. Printed bulletin addresses are **not** From senders and are never auto-created as contacts. Blocked addresses remain blocked across all parish links. Verified senders can fill in parish/venue on future mail; instant changes to published events belong to #71. Verification does **not** skip approval under [ADR 0008](decisions/0008-approval-by-dean-or-archdiocese-reviewer.md). The deanery-scoped approval-page action awaits #50 and must enforce the approver's active deanery assignment; only directory managers can use the current Senders admin action.

### `adct_pi_sources`
| Column | Notes |
|---|---|
| id | PK |
| parish_id | nullable (archdiocese-wide sources) |
| type | `email`, `ics`, `pdf_url`, `facebook_page`, `whatsapp_forward`, `rss`, `web_page`, `manual` |
| identifier | normalised email address for `email`; `https://` URL for `ics` and `pdf_url`; HTTP(S) URL for `facebook_page`, `rss` and `web_page`; free label for `whatsapp_forward` and `manual` |
| role | `official` or `monitored` |
| status | `active`, `paused`, `unreliable`, `disabled` |
| trusted | 0/1. Set only by a settings manager, and cleared when someone else changes the address. A trusted parish `ics` source's changes and cancellations are put to the publication authority; new events are always reviewed ([ADR 0031](decisions/0031-calendar-and-pdf-sources.md)) |
| poll_interval_minutes | at least 10 for pollable types; defaults to 1,440 (24 hours), or 10 for a source created by adding a mailbox. `manual` sources are not polled and store NULL. These limits are provisional. |
| checkpoint | JSON (e.g. `{"uidvalidity":12345,"last_uid":67,"scan_complete":false}` for mailbox polling, plus `message_failures` while a message is being retried; `{"etag":…,"last_modified":…,"hash":<SHA-256 of the last fully handled file>}` for `ics` and `pdf_url`) |
| last_checked_at, last_success_at, last_item_at | health tracking |
| consecutive_failures, last_error | |

The mailbox poller checks `last_checked_at` against the source's `poll_interval_minutes`. `scan_complete` remains false until a full UID scan finds no further unattempted messages. With no consecutive failures, an incomplete checkpoint resumes immediately even if the configured interval has not elapsed; old mailbox checkpoints without this field are treated as incomplete once so an interrupted scan is not delayed. Failed checks use a provisional retry delay of 10 minutes, doubled for each consecutive failure and capped at 6 hours, measured from `last_checked_at` instead of the regular source interval. A run a person starts (**Check now**, **Run now**) skips the regular interval but not the retry delay.

Parish-scoped `(parish_id, type, identifier)` values are unique. Saving an official parish source locks the parish row, demotes its previous official source to `monitored`, then updates `parishes.official_source_id` in the same transaction. A parish can have no official source until one is selected; at most one is official at a time. Archdiocese-wide sources (`parish_id IS NULL`) may have multiple official sources, including multiple sources of the same type (provisional; there is no cross-source uniqueness rule).

Source health is changed only by `Intake\SourceHealthRecorder`, not by the admin form. A success updates check/success times, resets failures and clears the last error; its item time changes only when a new item time is supplied. A failure increments the count and marks an active source `unreliable` after five consecutive failures (provisional), without overriding `paused` or `disabled`. A later success resets the failure count but does not reactivate an unreliable source; an operator must change its status. Last errors are technical diagnostics, limited to 500 characters, with email addresses redacted; adapters must not pass fetched content or personal data into the recorder.

For an email source, the checkpoint records the mailbox UIDVALIDITY and highest durably handled UID. The poller saves a UID only after its message row/files are stored (or an existing duplicate is found) and the IMAP move succeeds. If UIDVALIDITY changes, it resets the UID to zero and safely rescans; the source-scoped Message-ID/content-hash de-duplication prevents normal messages from being stored again. The checkpoint also keeps `message_failures` (`{"<uid>": {"attempts": n, "error": "<exception class>"}}`) for UIDs above `last_uid` that have not yet been handled. An attempt is counted before the message is read, so a fatal error still counts. A message that cannot be fetched or parsed is retried on later runs without blocking the rest; after 3 failed attempts it is recorded as `skipped` ("Unreadable message") and moved unread to the `Failed` folder, and it does not count against the source's health. Connection, TLS, timeout and login failures, and failures to store files or rows or to create or move to a folder, count against the source's health and leave the message's attempt count unchanged (a connection lost while fetching the message counts both).

`ics`, `pdf_url` and `rss` sources are fetched by the `poll_sources` job ([ADR 0033](decisions/0033-web-feed-sources-and-found-on-confirmation.md) for `rss`; `facebook_page` and `whatsapp_forward` are never polled, their adapters are disabled) when `last_checked_at` is older than their poll interval, with paused and disabled sources skipped ([ADR 0031](decisions/0031-calendar-and-pdf-sources.md)).

### `adct_pi_source_items`
One row per item of an `ics` source: a VEVENT's `UID`, or `UID` plus `RECURRENCE-ID` for a moved instance of a series. An `rss` source has one row per feed item read once ([ADR 0033](decisions/0033-web-feed-sources-and-found-on-confirmation.md)): `item_key` is the SHA-256 of its guid (else link, else title), `uid` its link, `content_hash` the hash of its title and text, and `status` `active` (it produced candidates; `candidate_id` is the first), `linked` (it repeated an event already queued or published from any source; `candidate_id` or `event_id` points at it) or `skipped` (older than 30 days, or no upcoming event in it).

| Column | Notes |
|---|---|
| source_id | FK → sources; unique with item_key |
| item_key | SHA-256 of the UID and RECURRENCE-ID |
| uid | the UID as sent, cut to 191 characters (display only) |
| content_hash | SHA-256 of the mapped fields, recurrence and cancelled flag; DTSTAMP and SEQUENCE are not part of it |
| sequence | the feed's SEQUENCE, for reference |
| last_start_at | when the item's last occurrence is over (UTC; the column name predates the change, [ADR 0034](decisions/0034-bounded-calendar-feeds.md)): a single event's end (for an all-day event, the end of its last day in the site's time zone; an event with no end ends when it starts), or the end of a series' last instance when COUNT or UNTIL ends it; NULL for a series with no end (always ahead). A vanished or cancelled published item asks for a cancellation only while this is ahead |
| status | `active`, `cancelled` (STATUS:CANCELLED in the feed) or `gone` (no longer in the feed); for `rss` also `linked` or `skipped` |
| candidate_id | the latest candidate this item produced |
| event_id | the published event, once its candidate was published |
| last_seen_at | when this item last changed |

During a parish directory import, a verified office email is also registered as that parish's official `email` source only when the parish has no official source. This is idempotent on repeat imports and provisional; an existing official source is not replaced.

### `adct_pi_mailboxes`
| Column | Notes |
|---|---|
| source_id | unique logical link to one archdiocese-wide `email` source; the source identifier is the mailbox username/address |
| label | operator-facing mailbox name |
| host, port, encryption, username | IMAP connection settings; the UI offers SSL/TLS or STARTTLS only |
| inbox_folder, processed_folder | server folder names; defaults are `INBOX` and `Processed` |
| max_message_size_bytes | maximum accepted message size; defaults to 30 MiB and is configurable from 1–30 MiB |
| active | operator-controlled mailbox enablement flag |

Mailbox connection settings are kept separately from source identity and health. Passwords are not stored in this table: a saved mailbox uses the non-autoloaded `adct_parish_intake_imap_password_mailbox_<ID>` option unless a scoped `ADCT_PI_IMAP_PASSWORD_MAILBOX_<ID>` constant, or the default `ADCT_PI_IMAP_PASSWORD` constant, applies. A scoped constant takes precedence over the default constant, and either non-empty constant takes precedence over the stored option. Each password is tied to the account fingerprint, the SHA-256 of the lower-cased host and the username. The default constant applies only once an administrator (`manage_options`) approved it for that fingerprint (`adct_parish_intake_imap_shared_approval_mailbox_<ID>`); the scoped constant only once an administrator saved the mailbox, which records the fingerprint in `adct_parish_intake_imap_constant_approval_mailbox_<ID>`; the stored option holds `<fingerprint>:<password>` and is ignored for any other fingerprint (a password saved before this binding must be entered again). Changing a mailbox's host or username withdraws both approvals and deletes its saved password before the new host is saved, unless a new password is typed in the same save. Option-backed passwords are not encrypted by the plugin. The Mailboxes screen never renders a saved password. Production connections always verify the TLS certificate; disabling verification remains test-only.

### `adct_pi_processed_mail_ownership`
source_id, `mailbox_identity` (SHA-256 of the mailbox endpoint, account and processed-folder name), destination `uid_validity`, destination `uid`, and the message's IMAP `internal_date`. A row is recorded only when the successful plugin move returns an exact IMAP `COPYUID` mapping. Retention deletes only these exact UIDs when the mailbox identity and current folder UIDVALIDITY still match; pre-existing folder contents, untracked moves and messages with no mapping are left untouched. Safe UID-scoped deletion also requires server UIDPLUS support; without it, cleanup fails closed and leaves mail in place. Changing the endpoint, folder or UIDVALIDITY discards stale ownership metadata without deleting mailbox messages. Ownership records survive completed job runs so mail that ages into the retention window later can still be pruned.

### `adct_pi_inbound_messages`
| Column | Notes |
|---|---|
| id | PK |
| source_id | FK |
| external_id | Normalised `Message-ID` header, or an IMAP UID/UIDVALIDITY fallback when no header exists; unique with source_id. The sender controls the header, so a reused Message-ID with different content is stored as a new message under `<Message-ID>#<first 16 hex of content_hash>`; only a matching `content_hash` makes a message a duplicate. |
| content_hash | SHA-256 of version-3 canonical JSON (`version`, `body`, `attachments`, `sender`, `subject`): decoded body text with CRLF/CR converted to LF, horizontal whitespace collapsed, line-edge spaces trimmed, runs of 3+ newlines reduced to 2 and outer whitespace trimmed; the sorted SHA-256 hashes of all attachment contents; the lower-cased sender address; and the subject with whitespace collapsed and case folded. This catches re-sends with a new Message-ID (same subject), while the same content from another sender, or the same body and poster under a different subject (for example a postponement notice), is stored as its own message. (Version 1, without the sender, and version 2, without the subject, were used before; such rows do not match version-3 hashes, so one re-delivery of mail stored under an older version is stored once more.) |
| sender_email, sender_name, subject | `sender_name` is the `From` display name, nullable and often empty: most parish mail carries none, and `RawMessageInspector::sender()` falls back to the address when the header's name part is blank, so a non-empty value means a display name really was present. Both are identity only and are never trust evidence (see `auth_results`); they are rendered to approvers beside each other, with the address as the stable identifier — see [architecture.md](architecture.md#confirmation-review-and-approval) |
| received_at | |
| raw_path | Relative path to the protected, unguessably named raw `.eml` under the private uploads directory |
| body_text | Extracted plain text; the poller leaves this `NULL`, and the bounded processing job fills it after parsing the stored raw message. The retention job clears it together with `raw_path` for terminal, no-review-needed rows once raw data is eligible for deletion; rows still awaiting review or retry keep it. |
| auth_results | Nullable version-1 JSON: `version`, plus `spf`, `dkim` and `dmarc` lists of `{authserv_id, result, trusted}` verdicts. Only recognized values are stored; raw header text is not. `trusted` is true only for an explicitly allowlisted authserv-id (the default allowlist is empty). |
| is_auto_reply | bool; set for declared or likely auto-reply/list signals and blocks confirmations, including to mailing lists |
| status | `received`, `extracting`, `parsed`, `failed`, `ignored`, or `skipped`; see state machine |
| error | Safe operator-facing processing, screening or size-limit reason, or a count-only parser warning on a `parsed` or automated/list `ignored` message; never a copy of raw message content |
| attempts | How often processing claimed the row (`received`/abandoned `extracting` → `extracting`); reset to 0 by an authorized reprocess. At 3 the next run marks the row `failed` instead of retrying it. |
| started_at | When the current claim started. An `extracting` row whose claim is older than 10 minutes is treated as abandoned (PHP died mid-message); a newer one is left to the run holding it, so the queue moves on. |
| retention_until | raw data is eligible after this date and the configured age limit; this per-message floor is written at ingest from the configured day limit, so shorter later settings do not shorten existing rows. When a terminal row is cleaned up, the job removes the raw file, attachment files and normalized body text together; attachment and candidate metadata stay in place. |
| confirmation_sent_at, confirmation_reminded_at | when the latest preview was queued (the first preview, or the updated preview after a reply with changes) and when its one reminder was sent; the follow-up job counts the reminder and expiry periods from `confirmation_sent_at`, and a reply clears `confirmation_reminded_at` ([ADR 0029](decisions/0029-replies-follow-ups-and-portal-invitations.md)) |
| confirmation_status, confirmation_reason | nullable outcome (`queued`, `sent`, `suppressed`, `failed`) and safe reason code (`no_candidates`, `duplicate`, `blocked_sender`, `automated_or_list`, `no_safe_recipient`, `test_mode`, `delivery_failed`, `queue_conflict`, `raw_message_unavailable`); this marker is separate from the inbound processing status |

### `adct_pi_attachments`
`message_id` (0 for a poster uploaded on My events), `candidate_id` (nullable; set only for such a poster, [ADR 0037](decisions/0037-posters-uploaded-on-my-events.md)), filename, declared `mime_type`, `size_bytes`, private `storage_path`, SHA-256 `content_hash`, `extracted_text`, `extraction_method` (`pdf_text`, `ocr_external`, `ai_vision`, `manual`, `none`), status. When a message is processed again (operator reprocess, a retaken stale claim), the `extracted_text` of its attachments already `extracted` is appended to the body again, ahead of text from files read in that run, so the poster's text is not lost and no file is read, or sent to paid OCR, twice.

The poller stores an attachment only when its declared MIME type is on the provisional allowlist (PDF, JPEG, PNG, WebP, HEIC and HEIF), its file signature matches, and it is no larger than 15 MiB. Unsupported, oversized and signature-mismatched attachments retain metadata and a skip status but no stored file. The allowlist is centralized in `AttachmentStoragePolicy`; skipped items are shown to administrators on the Mailboxes screen.

A stored picture whose shape suggests a logo gets the status `likely_logo`: under 200 pixels on its short side, or, when the email shows it inside its text (where signatures live), under 400 pixels or more than three times as long as it is wide. It keeps its file and stays in the candidate's attachment list, but is never offered as the poster and never sent to OCR. The rest of a message's attachments are stored with attached files first, then pictures shown in the text. A poster uploaded on My events is never marked. Messages stored before this rule are unchanged.

A stored PDF's `extraction_method` and `status` are set during processing (ADR 0015). `extraction_method` is `pdf_text` when text was read and `none` otherwise; `status` is one of `extracted`, `no_text_layer` (a scan, which needs OCR or manual entry), `skipped_size`, `skipped_page_limit`, `skipped_timeout`, `failed`, or the three storage-policy values above. Only the first group is new — the existing `varchar(20)` status column holds all of them, so no migration was required. PDFs that did not yield text are listed on the Manual parser screen.

The Inbox shows received, extracting, parsed, failed and ignored messages to users with intake review permission. Its Ignored filter also includes oversized and unreadable messages stored with the `skipped` status. It does not select `body_text`, `raw_path`, raw headers or attachments. A failed message can be requeued only after an authorized, nonce-protected admin action; reprocessing uses the same row and protected raw file, preserves attachments and mailbox checkpoints, and does not publish events or send email.

Normal intake persists `possible_missed_event_after_skipped_section` as a generic count-only warning in the existing `error` operator-note column, including when no candidate is created. The warning and normalized body are written together in the guarded `extracting` → `parsed` transition; a write failure remains a processing failure. A clean retry clears the old note, while candidate replacement and non-draft preservation are unchanged. No new schema or migration is needed.

Browser OCR writes nothing here (ADR 0018). tesseract.js runs in the reviewer's browser and populates the description field on screen; the text is never posted back, so `extracted_text` and `extraction_method` are left exactly as ingestion and PDF extraction set them (an image keeps `none`), and OCR itself adds no schema. The only new server-side effect of showing a poster is that `Review\Attachments\PosterImages` reads the existing row — selecting the fields needed to validate and serve it — without modifying it.

### `adct_pi_event_candidates`
| Column | Notes |
|---|---|
| id | PK |
| message_id | FK (nullable for manual/portal entries) |
| block_index | zero-based position of the source block in the message (a bulletin can yield several candidates) |
| parish_id | best guess or known |
| fields | JSON: title, description, start, end, all_day, parish_id, venue_id / venue_text, venue coordinates, contact, event_type, featured, and the trimmed source snippet (maximum 2,000 characters). **No attachment id lives here.** A promoted media id is recorded on the event post (see [Promoted source material](#promoted-source-material)), because it does not exist until a human promotes something |
| field_confidence | JSON: per-field evidence and scoring (see below) |
| recurrence | JSON: normalized supported RRULE, human-readable source phrase, RRULE parts, and optional `ambiguous` / `anchor_inferred` flags |
| confidence | 0–1 |
| parser_version, strategies, notes | provenance. `notes` is a JSON list of `reason:payload` diagnostics; `unparsed_date_candidate:<phrase>` and `unparsed_time_candidate:<phrase>` record a date or time that was found but could not be read, capped at 40 characters so no raw notice text is carried ([ADR 0022](decisions/0022-surface-unparsed-date-time-in-the-notes-column.md)) |
| ai_used, ai_provider, ai_model | provenance; `fields.ai_fields_filled` lists only the accepted keys AI actually filled (the AI only fills fields the parser left empty, so this is everything it supplied), never credentials. A field a reviewer, dean or the sender's reply changes leaves the list. A change whose title, date, time or venue is still on it never publishes on a publication authority's word (ADR 0032) |
| match_event_id, match_kind | `new`, `update`, `duplicate`, `cancellation`, `postponement`; an unpublished duplicate has no event ID and records `fields.matched_candidate_id` instead; `fields.match_review_required` flags uncertain matches and prevents self-approval |
| source | `email` (parsed from intake mail, the default), `portal` (typed by a signed-in parish contact on the My events page; no `message_id`, `confirmed_by` is the contact's address, [ADR 0028](decisions/0028-parish-portal-sessions-and-submissions.md)), or `ics` / `pdf_url` (from a calendar or PDF source; no `message_id` and no `confirmed_by`, [ADR 0031](decisions/0031-calendar-and-pdf-sources.md)), or `rss` (found on a parish website; no `message_id`; a `draft` until the parish's verified contact answers "found on X, publish?", then `confirmed_by` is that contact, [ADR 0033](decisions/0033-web-feed-sources-and-found-on-confirmation.md)) |
| source_id | FK → sources for `ics` and `pdf_url` candidates; null otherwise |
| status | see state machine |
| confirmed_by, confirmed_at | submitter confirmation (email or user) |
| approved_by, approved_at | approver (user id or email) |
| approved_via | `dean`, `reviewer`, `self`, `contact_change` (instant change to a published event; `approved_by` is `source:<id>` for a trusted feed's change, ADR 0031) |
| decided_by, decided_at, decision_note | audit (reject/other decisions) |

A hand-typed event ([#63](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/63)) uses these same columns and adds none: `ReviewQueueRepository::createManualCandidate()` writes `fields` as `{}`, `notes` as `[]`, `confidence` `0`, `match_kind` `new`, `status` `awaiting_approval`, and leaves every `confirmed_*`, `approved_*` and `decided_*` column empty, so an empty value can never be mistaken for a low-confidence parsed one and no approver is recorded by typing. The row is anchored to the inbound message the reviewer is already looking at and takes that message's next free `block_index`; it creates no new message, attachment, status or `match_kind`, so the schema version stays at 11 and no migration accompanies it.

The rule parser represents the start as `event_date` / `event_time` and only adds `event_end_date` / `event_end_time` when it finds a date or time range. Single dates and times omit the end fields. If a range's end is before its start, the parser adds a note and lowers confidence rather than silently reordering it. An ambiguous "next <weekday>" also produces a note and a small confidence reduction.

Directory lookup adds `parish_id` and, when a venue resolves, `venue_id`, `venue_latitude` / `venue_longitude` (when available), and `venue_address` / `venue_suburb`. The `parish_match` and `venue_match` field objects record the match source and confidence; they are additional JSON keys and require no schema migration. Parish source is `sender`, `text` or `context`; venue source is `label`, `text` or `default`.

### Per-field confidence

`fields.field_confidence` records where each value came from, so a value the parser invented is never indistinguishable from one it read from the notice ([#43](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/43), [#130](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/130)). It is an additional JSON key inside the existing `fields` longtext column and requires no schema migration. The candidate's scalar `confidence` column is derived from it, so existing review-queue SQL keeps working unchanged.

```json
{
  "score": 0.467,
  "coverage": 0.667,
  "fields": {
    "event_date": { "score": 0.98, "origin": "explicit", "flags": [] },
    "parish_name": { "score": 0.0, "origin": "unsupported", "flags": ["unanchored_parish_match"] }
  }
}
```

Each entry has a `score` from 0 to 1, an `origin` describing how the value was obtained, and zero or more `flags` naming specific weaknesses. `origin` is one of `directory_verified`, `labelled`, `explicit`, `directory_text`, `context`, `inferred`, `ai`, `unsupported` or `manual`. **`unsupported` is the fabrication marker**: the value is not stated in the notice and the parser fell back to a guess, so it scores 0 and additionally penalises the overall score. `flags` are a closed allow-list (`masthead_fallback`, `masthead_subject`, `sentence_fragment`, `unanchored_parish_match`, `bare_time_match`, `sender_fallback`, `no_date_context`, `weekday_mismatch`, `end_before_start`, `next_weekday_ambiguous`, `recurrence_ambiguous`, `ocr`).

`ocr` marks a value read out of an image attachment by the optional server-side OCR step ([ADR 0021](decisions/0021-opt-in-server-side-queue-ocr.md)). It is a flag rather than a weaker `origin` on purpose: a date printed plainly on a poster really was stated, so the origin is left as earned and only the "these characters came out of a photograph" doubt is charged. Values carrying it are routinely flagged uncertain in the submitter's preview and held for review.

The top-level `score` is the candidate's overall confidence and `coverage` is the share of the field weight that carries any value at all. Both are recomputed on every parse; the stored column is the authoritative value for querying, and the payload is for display and for per-field highlighting.

`field_confidence` is written by the scoring stage, not by extraction stages. Candidates parsed before this key existed simply omit it, and every reader tolerates its absence rather than failing.

The parser stores a validator-approved RFC 5545 subset rule at `recurrence.rrule` and the matching source phrase at `recurrence.text`; its legacy frequency/day fields remain available for compatibility. The recurring series' start is `fields.event_date`. If the notice has no explicit start date, deterministic rules anchor to the first matching occurrence on or after the same reference date used by date parsing (bulletin range when available, otherwise received date or injected clock), add the `recurrence_anchor_inferred` note, and reduce confidence by 0.05. A yearless `UNTIL` date resolves to the next such month/day on or after that anchor and adds a note. For "daily during Lent/Advent", the parser does not guess a season date or start anchor and emits no RRULE; it adds `recurrence_ambiguous_season`, sets the confirmation/reprocess flag and applies the ambiguity confidence penalty. These are candidate JSON changes only and require no schema migration.

The parser's `ParseOutcome` returns every event candidate and block metadata. The compatibility `parse()` API and the legacy prototype table use only the first candidate; the Manual parser shows all candidates. The source snippet is candidate provenance, not the full message body, which remains in `inbound_messages.body_text` under the retention policy.

Reprocessing replaces or removes only `draft` candidate rows for the same `message_id` and `block_index` inside a transaction. The unique message/block key prevents duplicate candidates after a retry; candidates that have moved beyond draft are left unchanged. Inbound parsing only creates draft candidates: event publishing and confirmation/approval messages belong to later workflow stages.

Candidate matching locks the inbound source row and compares at most 200 recent candidates from the **same source and parish**, so simultaneous bulletins cannot both create reviewable copies. Matching uses normalized titles (60% of the score) and matching dates or overlapping occurrences under identical normalized RRULEs (40%). Recurrence overlap is checked by expanding both rules for a bounded 12-month window beginning at the later series anchor; a rule match without a shared occurrence is not enough. A changed date only qualifies with an explicit change/cancellation/postponement phrase, title similarity of at least 0.95, and a 60-day bound; this evidence scores 0.8 in the date component. Matches need a score of at least 0.88 and a lead of 0.08 over the runner-up; otherwise the candidate remains `draft` with `fields.match_review_required` and a review note. Published targets must still be the current published `adct_event` with matching parish, source candidate, title, description, start and recurrence metadata. Unchanged notices are retained as audited `status = duplicate`, `match_kind = duplicate` candidates rather than removed; repeated unpublished candidates link via `fields.matched_candidate_id`. Changes to unpublished candidates retain their change kind and pending-candidate link but remain drafts with `fields.match_review_required`; they are not publishable updates without a published event ID. Explicit changes to published events remain drafts with `match_event_id` and must pass the normal confirmation and approval workflow. A notice saying it was postponed/rescheduled/moved **to** a replacement schedule extracts that schedule rather than the preceding original date/time. If no usable replacement date or time follows, `fields.replacement_schedule_unresolved` blocks automatic event matching and flags the candidate for manual review. Original inbound raw mail remains governed by its existing retention policy.

A parsed message with only duplicate candidates gets `confirmation_status = suppressed`, `confirmation_reason = duplicate`; it queues no action tokens or mail. Mixed messages preview only their new or changed `draft` candidates. This is a narrow exception for verified unchanged repeats, not a change to the confirmation rule for new candidates in ADR 0004.

#61 adds no columns and no migration. The candidate detail screen reads one candidate row plus its `message_id`'s `inbound_messages` row and `adct_pi_attachments` rows, and it edits only the existing `fields` and `recurrence` JSON columns. `ReviewQueueRepository::updateFields()` merges the edited keys into `fields` (never replacing the object, so parser provenance such as `venue_match` and `source_snippet` survives), rewrites `recurrence` when a recurrence control changed, and bumps `updated_at` inside one transaction. The merge is limited to the 14 keys in `CandidateFieldSet::EDITABLE_KEYS`; any other posted key is discarded rather than written, and the submitter's `contact` object is read-only by design because re-pointing an event to another sender is a manual-review decision, not an approver correction. The `parish_id` column is realigned with the JSON, because `assignParish()` keeps the two in step, but an edit that carries no `parish_id` preserves the stored one rather than clearing it: the edit form renders no parish field, so `absent` is every ordinary text correction, and clearing it would drop the candidate out of every dean's scope predicate and out of the published event's parish. #177's match-resolution panel does render a parish, but it is a separate form with its own action and nonce that writes through `assignParish()`, never `updateFields()`, so it cannot become a second way to change the parish by accident. A candidate with no parish at all is written as a real SQL `NULLIF(%s, '')`, because the column is `bigint unsigned` and an empty string would be stored as `0`, a parish that does not exist. Assigning or clearing a parish is `assignParish()`'s audited action, not a side effect of a save. Dates are stored as ISO `YYYY-MM-DD` after a strict day-first `DD/MM/YYYY` parse. A save that changes nothing is reported as `unchanged` and writes no audit row; a real edit writes one `candidate_edited` audit row whose `details` JSON is `{"role":"dean"|"reviewer","changed_fields":[…]}`, so the trail names the fields that actually moved rather than the whole form. The screen's history column reads the same `adct_pi_audit_log` rows E4.2/E4.5 already write, so Save, Save and approve, Reject and the emailed approval links all appear in one chronological list.
#61 adds no columns and no migration. The candidate detail screen reads one candidate row plus its `message_id`'s `inbound_messages` row and `adct_pi_attachments` rows, and it edits only the existing `fields` and `recurrence` JSON columns. `ReviewQueueRepository::updateFields()` merges the edited keys into `fields` (never replacing the object, so parser provenance such as `venue_match` and `source_snippet` survives), rewrites `recurrence` when a recurrence control changed, and bumps `updated_at` inside one transaction. The merge is limited to the 14 keys in `CandidateFieldSet::EDITABLE_KEYS`; any other posted key is discarded rather than written, and the submitter's `contact` object is read-only by design because re-pointing an event to another sender is a manual-review decision, not an approver correction. The `parish_id` column is realigned with the JSON, because `assignParish()` keeps the two in step, but an edit that carries no `parish_id` preserves the stored one rather than clearing it: so "absent" is every correction that does not touch the parish. When an edit does change the parish (or names a venue), `updateFields()` checks the new parish against the caller's scope exactly as `assignParish()` does — a dean may only choose a parish in their own active deaneries, and a venue must belong to that parish — and refuses the edit otherwise, writing nothing; the audit row then records `from_parish_id` and `to_parish_id`, and clearing it would drop the candidate out of every dean's scope predicate and out of the published event's parish. A candidate with no parish at all is written as a real SQL `NULLIF(%s, '')`, because the column is `bigint unsigned` and an empty string would be stored as `0`, a parish that does not exist. Assigning or clearing a parish is `assignParish()`'s audited action, not a side effect of a save. Dates are stored as ISO `YYYY-MM-DD` after a strict day-first `DD/MM/YYYY` parse. A save that changes nothing is reported as `unchanged` and writes no audit row; a real edit writes one `candidate_edited` audit row whose `details` JSON is `{"role":"dean"|"reviewer","changed_fields":[…]}`, so the trail names the fields that actually moved rather than the whole form. The screen's history column reads the same `adct_pi_audit_log` rows E4.2/E4.5 already write, so Save, Save and approve, Reject and the emailed approval links all appear in one chronological list.

### `adct_event` (WordPress custom post type)
The public `adct_event` post type has an `/events` archive and REST representation; its title, content, excerpt and featured image hold the public text. The hierarchical `adct_event_type` taxonomy is REST-enabled and seeded idempotently with Social, Spiritual, Formation, Liturgy/Mass, Youth, Outreach, Fundraising, Meeting, Pilgrimage and Other. Existing Fundraising and Meeting terms are retained; no term is renamed or deleted. Each default term receives a versioned, editable `adct_pi_type_keywords` term-meta list only when it has no list yet, so upgrades preserve site edits (including an intentionally empty list). Custom terms can have their own lists.

Registered post meta holds `parish_id`, `venue_id`, `start_local`, `end_local`, `all_day`, `rrule`, `exdates`, `rdates`, `featured`, `status_flag` (`scheduled`, `cancelled`, `postponed`), `source_candidate_id` and `contact`. `start_local` and `end_local` use the strict local format `Y-m-d\TH:i`; all-day values are normalized to local midnight and an end date is inclusive. `exdates` and `rdates` are lists of local datetimes stored as WordPress metadata arrays. RRULE values are checked against and expanded from the supported RFC 5545 subset (DAILY/WEEKLY/MONTHLY/YEARLY, INTERVAL, COUNT, UNTIL, BYDAY, BYMONTHDAY, BYMONTH and BYSETPOS).

The private post meta `_adct_pi_featured_override` records that an editor explicitly set or cleared Featured in the event form or REST edit. For subsequent approved candidate updates, the publisher keeps that value instead of replacing it with a parser suggestion. New candidates still require the usual approval, and unedited events can accept new suggestions. No table or migration is needed.

`contact` stores the contact name, email and phone for authorized event editors only and is deliberately absent from public REST responses. `source_candidate_id` is internal provenance, not an editor field. Parish and venue IDs are checked against the directory adapter when metadata is saved; a venue must belong to the selected parish. A parish or venue may be omitted for an archdiocese-wide event; the REST API represents an omitted ID as `0`.

A post type (rather than only custom tables) gives WordPress revisions, search, REST, theme templates and editor familiarity for admins.

#### Promoted source material

An event's link to the poster or bulletin it came from is **not a column**. It is two things written together, both on the `adct_event` post ([#172](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/172), [ADR 0025](decisions/0025-promotion-is-explicit-and-the-media-library-copy-is-the-source-material.md)):

| Where | What | Why |
|---|---|---|
| `post_parent` of the media attachment | the event post's id | Ownership, and the relationship WordPress itself already understands |
| `source_attachment_ids` post meta | ordered list of `{"media_id": int, "role": "poster"\|"bulletin"\|"document", "original_filename": string, "attachment_id": int}` | Role and display order, which `post_parent` cannot express |

`post_parent` records *that* a file belongs to an event. It cannot record *which* of three files is the poster — a bulletin PDF parented to an event and its poster image parented to the same event are indistinguishable to WordPress — so the ordered meta key carries the role. Both are written on promotion and cleared together on removal, and the front end reads **only** the meta key. A broad `get_children()` over the event would render whatever happened to be attached, promoted or not, so it is never used ([ADR 0025](decisions/0025-promotion-is-explicit-and-the-media-library-copy-is-the-source-material.md) decision 6).

The `poster` role is the only one that calls `set_post_thumbnail()`, which is what fills the existing `<figure class="adct-event__poster">` in `templates/single-adct_event.php` and the JSON-LD `image` in `Public\EventPage::jsonLd()`.

The media copy is a real file in `wp-content/uploads`, named `adct-source-<hex>.<ext>` by the plugin. `original_filename` is the parish-supplied name kept as **display text only**: no path component of the stored file derives from it, and it is escaped on every render. Parish filenames are attacker-controlled and land in a web-servable directory.

Promotion and removal are both audited — see the audit-log section for the action names. Removal detaches the item, clears the featured-image role and **leaves the stored file alone**; re-promoting restores it. A media-library copy is exempt from intake retention, because once promoted it is a site asset on a public page rather than inbox ephemera; the exemption is structural, because `PrivateStorage` only accepts a 64-hex-character name and the copy is `adct-source-…` in a different directory.

No migration accompanies this: `source_attachment_ids` is post meta on an existing post type, and attribution reuses `adct_pi_audit_log`. The schema version is unchanged.

### `adct_pi_occurrences`
`event_id`, `start_utc`, `end_utc`, `start_local_date`, `parish_id` (nullable), `event_type_term_id`, `latitude`, `longitude`, `is_cancelled`, `created_at`, `updated_at`. Only published events have rows. Manual editor and REST saves replace an event's rows immediately; status changes away from Published and deletion remove them. The daily job re-expands published events for the inclusive local-date window from today through the same date next year. A leap-day end boundary clamps to February 28. The occurrence expander keeps DTSTART as the first RRULE instance and counts it once even if it does not match the filters; COUNT is applied before EXDATE, RDATE does not consume COUNT or inherit UNTIL, and EXDATE removes a matching RRULE or RDATE start. These semantics are provisional. A row's end is exclusive for all-day events (the next local midnight); timed events retain their duration on each generated start. Parish and venue coordinates are copied for filtering, with venue coordinates preferred and parish coordinates as fallback; both coordinates are NULL when the event has no location. An archdiocese-wide event has `parish_id = NULL`. The lowest assigned event-type term ID is stored when more than one term is assigned. Cancelled events retain their occurrence dates with `is_cancelled = 1`; postponed events retain their dates with `is_cancelled = 0`, and their status remains on `adct_event`. Event replacement is transactional, so failed inserts roll back the deletion and preserve prior rows. All public listing queries read from this table.

The `latitude` / `longitude` pair is also what makes the public "near me" sort work: the distance is computed from these occurrence columns in SQL and a row with either one NULL is excluded from a distance sort. Because these coordinates are already copied from the parish or venue at expansion time, the feature needed **no new table and no schema migration**; a visitor's own coordinates are never written to the database ([ADR 0020](decisions/0020-opt-in-geolocation-near-me-sort.md)).

### `adct_pi_event_changes`
event_id, candidate_id (nullable), actor (user id / email), kind (`update`, `contact_change`, `cancel`, `postpone`, `revert`, `unpublish`), before_payload JSON, after_payload JSON, notified_at, reverted_by, reverted_at. The JSON snapshots are stored as `longtext`. Every change to a published event is written here, so approvers can see what changed and **revert with one click** ([ADR 0008](decisions/0008-approval-by-dean-or-archdiocese-reviewer.md)).

`notified_at` is written by the `queue_change_notices` job, not by the change itself: it records that the before/after notice reached the people entitled to read it, which is a fact about mail and not about the event. A NULL there means the change is still owed a notice, which is what lets the job resume after a crash without mailing twice — the write is the checkpoint. The trail is also readable in the admin: `ChangeHistoryBox` selects this table's newest 25 rows for one event and renders them on the event edit screen, so a dean answering "what did this look like before?" reads the event rather than searching an old inbox. Both sides of a row must decode before anything is diffed; a row whose payloads cannot be read says so rather than reporting every field as cleared, which is what `ChangeDiff` would otherwise do ([ADR 0023](decisions/0023-injected-publication-authority-policy.md)). The box is read-only by design: a revert or unpublish button there would be a second, unaudited path to the same transitions that the mailed token flow already performs permissioned.

### `adct_pi_action_tokens`
token_hash, purpose, subject_type/subject_id, normalized email, expires_at, used_at, created_ip. The link contains 32 cryptographically random bytes encoded as unpadded base64url; only its SHA-256 hash is stored here. Tokens are single-use and bound to all four values: hash, purpose, subject and email. `created_ip` is NULL; rate limits use keyed hashes rather than storing raw IP addresses.

`purpose` is a `varchar(32)`, and a value only becomes usable when a handler is registered for it in `Context::actionTokenHandlers()`. A value with no handler still mints a token, but opening the link reports that the action is not available and does nothing, and the endpoint writes one `error_log` line naming the purpose. The values are therefore not a flat set of interchangeable options:

- **Handled.** `confirm`, `deny`, `edit`, `approve_event` and `reject_event` are registered in `Plugin` and act on a candidate from an emailed link. `revert_change` is registered too, and acts on one row of `adct_pi_event_changes` by restoring the `before_payload` the change recorded and appending a `revert` row, so the history reads forwards rather than losing the amended state. `unpublish_event` is registered as the other half of [ADR 0008](decisions/0008-approval-by-dean-or-archdiocese-reviewer.md) point 4: it moves one `adct_event` to `adct_unpublished`, rebuilds its occurrences so it leaves the ICS feed, and appends an `unpublish` row holding the state that was live. It is a separate handler and a separate token from `revert_change` because only one of the two can be walked back from the trail, and it writes the `event_unpublished` audit verb rather than reusing `change_reverted`, whose name promises the old state returns. Both are refused when a later row exists for the same event, so a link minted against one change cannot act on an event a later change has since amended. `revert_change` is additionally refused when the event's snapshot no longer equals the change's `after_payload`, which catches a wp-admin edit (those write no trail row). Default expiry is 14 days.
- **`change_notify_mode` is a preference link, not a decision (#169).** It is registered to `NotifyModeChangeHandler` and its lifetime is **7 days**, not the 14-day event default: it arrives with the next notice the recipient reads and only ever has to be walked from the inbox once. Its `subject_type` is `approval_preference` and its `subject_id` is a **WordPress user ID**, not a plugin row — a dean may hold assignments in several deaneries, so there is no single row to name. The link goes only into the per-item mail, never the digest: someone already on the digest has nothing to switch away from. It grants no authority at all. `perform()` throws unconditionally, so a GET renders a radio form and writes nothing, and only a nonce-checked, transactional POST can save; the POST re-resolves the live account (still existing, not deactivated, still holding `APPROVE_DEANERY`, account email still the one the token was minted for) and the live assignments inside the transaction, then consumes the token and writes one `approver_notify_mode_changed` audit row per save.
- **A token is scoped to a recipient who may stop being entitled to it.** The row binds `normalized_email`, but binding identity is not authority: a revert link goes out to whoever held authority over the parish when the change was published, and a dean moved between deaneries, a reviewer de-roled or a deactivated account is not entitled to it afterwards. Every handler therefore re-resolves the live relationship at act time rather than trusting the row, and `RevertChangeHandler` re-resolves it inside its transaction, so a reassignment landing between the preview and the POST refuses the action and leaves the token `valid` for a recipient who is still entitled.
- **`login` is the magic link, and it is handled.** #72 reserved it with no handler; `LoginHandler` now consumes it. Its lifetime is the 30-minute one specified in [ADR 0007](decisions/0007-auth-with-wordpress-users-and-magic-links.md), not the 14-day event default, and the two lifetimes are separate constants rather than one number with exceptions. It is not a candidate decision: the handler resolves the address to a live WordPress user who may still sign in, marks the token used and issues that user's auth cookie, and a GET shows a confirmation page while only the POST signs anybody in. A suspended account, one with no portal role, or one that also holds a staff role or capability (`edit_posts`, `manage_options`, review, settings or directory) is refused on the same live lookup the GET made, and the request form never issues a link to such an account, so a dean removed from their deanery loses the session as well as the queue.
- **Reserved, no handler yet.** Nothing is. Every case on the enum is registered in `Context`; a new one fails `ActionTokenPurposeTest` until it is wired to a handler.
- **Removed.** `publish_found` was removed in #173. No code, issue, ADR or schema comment referenced it, and nothing could ever have actioned it.

`ActionTokenPurpose` is the single source of truth for these values, and `ActionTokenPurposeTest` fails if a case has no handler or if this list drifts from the enum.

### `adct_pi_action_token_rate_limits`
`scope_hash` is the primary key and contains an HMAC-SHA256 of an email or canonical remote IP using the WordPress auth salt; the remaining columns are `window_started_at` (fixed UTC hour), `hit_count`, `created_at`, and `updated_at`. There is no auto-increment column so generated row IDs cannot overwrite the connection-local atomic admission marker. The limiter allows 3 new-link requests per email and 20 per IP per hour; a sign-in link request uses its own `login-email:` scope with a 60-second window and a limit of one, plus the same per-IP hourly scope. The counter stops at one above its limit so admission fails closed without relying on affected-row behavior. No email address or IP is stored in this table; inactive rows are pruned after 48 hours.

### `adct_pi_provider_usage`
One row per UTC day (the day the AI and OCR daily caps count), service (`ai` or `ocr`), provider (cut to 50 characters) and model (cut to 100; empty for OCR), unique on those four, with counters `calls` (a cap unit was spent and a request sent), `failures`, `timeouts`, `rate_limited` (the provider answered 429), `cap_hits` (our daily cap was spent, nothing sent) and `cooldown_skips` (nothing sent while backing off), and `updated_at`. `CallGate` upserts one counter per outcome; a database error is logged and never fails the call. Rows older than 100 days are deleted on each write. The Health page shows the last 30 or 90 days ([ADR 0032](decisions/0032-ai-provenance-re-review-and-usage-report.md)). No message text, sender or key is stored.

### `adct_pi_follow_ups`
parish_id, kind (`approval_reminder`, `inactivity_reminder`, `manual`; `found_on_secondary` and `unknown_sender` are reserved), channel (`email`, `phone`, `visit`, `other`), sent_at, outcome, note. `inactivity_reminder` rows are written by the `parish_reminders` job with outcome `queued` or `no_recipient`; `manual` rows by a directory manager on the parish's Follow-ups tab, with an outcome from a fixed list and a staff-only note ([ADR 0030](decisions/0030-parish-monitoring-and-reminders.md)). The log is append-only. `parish_id` is nullable because an approval reminder may need to name a candidate whose parish has since been unlinked; `$wpdb` substitutes `0` for a null `%d`, which would have attributed the follow-up to a parish that does not exist, so the repository writes an explicit `NULL` in the statement shape rather than passing null as a placeholder. `approval_reminder` rows are written by the `monitoring` job and record that a nudge was queued, not that it was delivered: delivery is the mail queue's own record.

### `adct_pi_mail_queue`
recipient, subject, body_html, body_text, priority (1 = login/confirmation, 2 = approver/change notice, 3 = reminder/digest), group_key, `thread_headers`, `payload_fingerprint`, `message_id` (our own random `<adct-pi.{32 hex}@{site host}>`, set at enqueue and used as the sent email's Message-ID, so a reply's `In-Reply-To`/`References` finds the row; ADR 0029), status (`queued`, `sending`, `sent`, `failed`, `suppressed`), attempts, next_attempt_at, sent_at, error. Each row is one validated recipient; outbound messages have no BCC or attachments. Confirmation previews store validated `In-Reply-To` / `References` values as JSON and a SHA-256 fingerprint of the composed input; both are nullable for other mail. The sender respects an hourly cap (default 100, configurable from `wp-config.php`, bounded to 1–500) because the host allows 500 recipients per hour for the whole account ([ADR 0011](decisions/0011-outbound-email-queue-with-hourly-cap.md)). Test mode is an option-backed, off-by-default queue policy; it is checked at enqueue and send time, and blocked rows retain the `suppressed` status and a safe error code. The settings-only Outbound email screen shows at most 20 escaped previews, each limited to 2,000 body characters; this is not exposed through REST. Sent rows are pruned after 30 days, and the status API exposes pending count, oldest pending age, successful sends in the preceding hour and terminal failure count without exposing message bodies.

`group_key` is a per-recipient idempotency key for one already-composed message, not a content bucket. Callers compose a complete message before enqueueing; an identical retry returns the existing row, while changed content under the same recipient/key is an error so distinct notices are never silently dropped. The unique `(recipient, group_key)` index allows multiple `NULL` keys. Fresh installs include it in the canonical schema; v5 verifies it and skips DDL when present, while v4 upgrades add it only after checking for duplicate legacy pairs. A `sending` row reserves one slot against the rolling 60-minute cap using its `updated_at` as the reservation time. Successful sends are counted from `sent_at`; an interrupted claim or delivery exception with unknown outcome holds its reservation for the full hour, then retries with backoff. A crash after SMTP accepted a message but before `sent_at` was saved can produce one duplicate after that hour; the queue preserves the cap rather than risking a burst. The `error` field contains only a safe error code, never the message body or SMTP details.

The confirmation-preview job uses `confirmation:<inbound-message-id>` as its group key and records `queued`, `sent`, `suppressed` or `failed` plus a safe reason on the inbound message. Before applying current sender-trust, automated-mail or safe-recipient suppression to a retry, it checks up to two queue rows with that group key across all recipients. A single existing row is authoritative: the job verifies the current safe recipient route and payload fingerprint, then reuses its persisted status without minting tokens. This prevents a marker-write retry from changing a queued or sent outcome to suppressed after trust or automation flags change. For an eligible new preview, it checks the fixed group key again before issuing tokens. An unresolved or changed recipient, changed payload, or multiple matching rows is a terminal `queue_conflict`; the job never silently enqueues a second confirmation to another address. A transient job failure before the inbound marker is written is retried on a later run; an existing row with a matching fingerprint is reused. Queue-level test-mode suppression and terminal delivery failure are recorded and are not automatically requeued. Permanently missing, corrupt or oversized raw headers are recorded as `raw_message_unavailable` and the bounded job continues with the next inbound message; transient storage and database failures still retry. `queued` means the queue accepted the email; `sent` means WordPress accepted it for delivery, not that it reached the recipient's inbox.

The confirmation marker does not change candidate state. Candidate action handling is a separate workflow step; enqueuing a preview alone cannot confirm, deny or publish candidates.

The E4.3 confirmation handler enables **Confirm**, **Deny** and **Confirm all** (Edit remains inactive). Only a nonce-checked POST using the bound, unexpired confirmation token can act; the message's original preview row must be deliverable (`queued`/`sending`/`sent`) and at least one deliverable preview of that message (the original, a reminder or an updated preview after a reply, ADR 0029) must have gone to the link's address, and the inbound confirmation marker must be `queued` or `sent`. Suppressed or failed previews cannot act. A transaction locks all selected candidates, consumes the token, changes each draft state and inserts one audit record per candidate; a competing or replayed action cannot decide the same candidate twice. Confirmed candidates enter `awaiting_approval` for the parish's deanery approvers (when assigned and active) and archdiocese reviewers; queue screens and notifications are separate issues. Denial stores the optional reason in `decision_note` and the audit details. `unknown_sender` and reported `dmarc_fail` flags are appended to candidate review notes and audit details for approvers. Confirm-all skips candidates already decided individually, while a per-event action cannot act on a previously decided candidate.

### `adct_pi_approval_notices`
One row per candidate/recipient with a unique `(candidate_id, recipient)` key, a grouped mail-queue `group_key`, notification mode and `queued_at`. The bounded approver job writes assignments before composing each email and recovers unfinished groups first; a queue row under the same recipient/key is reused after a crash rather than minting new action links. Daily digests use a per-recipient local-date key and newly confirmed candidates after that day's digest wait until the next day. Digest mail is also held back until the site's digest hour, `07:00` `Africa/Johannesburg` by default and configurable with the `ADCT_PI_APPROVAL_DIGEST_HOUR` constant, so a candidate confirmed mid-afternoon is mailed that evening rather than immediately; a candidate still waiting when the gate is closed is left un-notified and picked up by a later run. Approvers on `each` are never held back by this gate. The job never sends attachments. Approve/reject actions verify that the notice has a deliverable queue row and that the approver is still active and authorized. Decisions write `decided_by` / `decided_at` and an audit entry atomically, then approval calls the idempotent publisher; failed publication is recoverable with the winning token. Submitter live/rejection mail uses fixed per-candidate queue keys.

For **new** events, self-approval additionally requires the bound confirmation recipient to equal the inbound sender, an active WordPress user at that address with reviewer capability or an active deanery assignment for the candidate's parish, no blocked contact or reported DMARC failure, and no pending-match review flag. Sender verification by itself is never sufficient. Ambiguous matches remain in approval. A matched change, cancellation or postponement of a published event is never self-approved; a verified contact's own confirmation approves it as `contact_change` instead ([ADR 0036](decisions/0036-verified-contacts-publish-changes-directly.md)). `ApprovalNoticeJob` suppresses candidates whose JSON fields require match review or contain `matched_candidate_id`; `ApprovalDecisionHandler` rechecks those fields before consuming an approval token, while rejection remains available. `CandidatePublisher` independently enforces the same rule before creating or updating an event, even if an approval was previously recorded. Publication after the committed self decision uses the existing publisher; an interrupted publish can be retried with the same nonce-protected POST, which repairs only that actor's pending self-approval and never records a second decision.

### `adct_pi_audit_log`
actor (user id / email / `system`), action, subject_type, subject_id, details JSON, created_at, updated_at.

The table, its indexes and `ReviewQueueRepository::audit()` predate #58 and are
unchanged by it. #58 adds no columns and no migration. What it adds is a read
path and a screen over rows that were already being written.

`actor` holds the acting person's **email address** (or `system`), not a user ID.
`subject_type` is one of `event_candidate`, `event_change`, `parish_contact`,
`parish`, `event`, `settings` or `approval_preference`; `subject_id` is the row
ID in that table, or `0` for `settings`. `source_material_promoted` and
`source_material_removed` are the POPIA answer to "who made this bulletin
public": the actor is the person who pressed the control, the subject is the
event, and `details` names the media id, role and intake attachment id. There is
no row for material that was never promoted, which is correct — nothing was made
public. `approval_preference` is the exception
the name has to carry: its `subject_id` is a **WordPress user ID**, because #169
gives an approver's own preference change a subject and the change is not about
one assignment row. `details` is a JSON object written by the caller and is never
interpreted by storage — the log records what happened, it does not drive
behaviour.

Actions are declared once as `AuditAction` cases so the catalogue, the screen's
filter dropdown and the tests cannot drift apart:

| Action | Subject | Written by |
| --- | --- | --- |
| `approver_approved`, `approver_rejected` | event candidate | `ApprovalDecisionHandler`, `ReviewQueueRepository` |
| `approver_edited` | event candidate | `ApprovalDecisionHandler`, `ReviewQueueRepository` |
| `submitter_confirmed`, `submitter_denied` | event candidate | confirmation handler |
| `candidate_parish_assigned` | event candidate | review queue assignment (bulk manual resolution) |
| `candidate_match_resolved` | event candidate | `ReviewQueueRepository::assignParish()` with `$resolvingMatch = true`, i.e. #177's match-resolution panel |
| `candidate_edited` | event candidate | candidate detail save |
| `candidate_created_by_hand` | event candidate | `ReviewQueueRepository::createManualCandidate()` |
| `change_reverted` | event change | `RevertChangeHandler` |
| `approver_notify_mode_changed` | approval preference | `NotifyModeChangeHandler`, in the save transaction |
| `event_published` | event | `PublicationStore`, in the publish transaction |
| `source_material_promoted` | event | `SourceMaterialStore`, at promotion time, naming the media id, role and intake attachment id |
| `source_material_removed` | event | `SourceMaterialStore`, on removal, naming the same three values |
| `contact_verified`, `contact_blocked`, `contact_unblocked`, `contact_linked`, `contact_confirmed`, `contact_edited`, `contact_removed` | parish contact | `ContactService::record()` on the Senders and parish screens; the subject is the address's link to that parish |
| `settings_updated` | settings | `SettingsAuditRecorder` |

#61's data-model note above calls the candidate-detail row `update_fields`; the
code has always written `candidate_edited`. The constant is `candidate_edited`
and this section is the correction.

#177 adds no columns and no migration. The two blocking keys
(`match_review_required`, `matched_candidate_id`) live only inside the existing
`fields` JSON, so clearing a block is a write to `fields` and not a schema
change. `MatchReviewPolicy::requiresManualReview()` treats **any** present
`matched_candidate_id` as an ambiguity — `0` and `null` included — so resolution
**`unset()`s both keys** rather than writing `false` or `0`, which the next match
attempt would read as an answer again. `assignParish()` then writes exactly one
`candidate_match_resolved` audit row, distinct from `candidate_parish_assigned`,
whose `details` JSON is
`{"role":"reviewer","from_parish_id":3,"to_parish_id":21,"venue_id":null,"left_unassigned":false,"sender_trust_changed":false,"match_review_cleared":true}`.
`left_unassigned` is what distinguishes a deliberate "leave it for the archdiocese"
from a routing change. When a `duplicate` candidate is resolved the details also
carry `"from_status":"duplicate","to_status":"awaiting_approval"` — see the #218
note below. #177's claim that a resolved duplicate "drops out of the queue
listing" described the defect this issue fixes, not a design: the resolution
panel could be shown for a duplicate and its write refused.

#218 adds no columns and no migration, and reuses the existing `status` column. A
`duplicate` candidate is now resolvable rather than terminal: `assignParish()` with
`$resolveMatch = true` accepts `duplicate` as well as `awaiting_approval`, and
writes the row back to `awaiting_approval` in the same transaction that clears the
ambiguity keys. The status change is written **only** when the status can actually
move, so resolving an ordinary ambiguous candidate leaves the column — and
`updated_at`'s meaning — untouched. The bulk form passes `$resolveMatch = false`
and keeps its narrower rule: it has no panel, so it cannot say which match was
wrong, and it still refuses a duplicate with "Only an undecided candidate can be
assigned a parish."

The status transition is not cosmetic. `where()` surfaces a `duplicate` row **only**
while `fields` carries `matched_candidate_id > 0` or `match_review_required = true`,
and resolution `unset()`s both keys — so a resolved duplicate that kept its status
would leave the listing entirely and never be seen or approved again. Returning it
to `awaiting_approval` keeps it visible, routable and approvable, which is also the
honest reading: a notice a person has just shown is unresolvable has stopped being a
duplicate. One consequence is documented rather than hidden: a resolved duplicate
becomes an ordinary `awaiting_approval` candidate and starts counting toward
`countOverdueApprovals()`.

The `candidate_match_resolved` audit row gains `from_status` and `to_status`, but
**only** on a resolution that moved the status. An ordinary unblock — and every
plain parish assignment — records neither, because naming a status that did not
change would be a lie in the trail.

## State machines

### Inbound message
```mermaid
stateDiagram-v2
    [*] --> received
    [*] --> skipped: too large to fetch, or unreadable after 3 attempts
    received --> extracting
    received --> failed: sender check or safe-ignore failure
    received --> ignored: blocked sender
    extracting --> extracting: reclaim after the claim went stale (10 min)
    extracting --> parsed
    extracting --> failed
    extracting --> failed: claimed 3 times without finishing
    extracting --> ignored: blocked sender or automated/list mail without candidate
    failed --> received: authorized reprocess of the same row and file
    parsed --> [*]
    ignored --> [*]
    skipped --> [*]
```

Automated/list messages with event candidates move to `parsed` and remain draft candidates; they never trigger confirmation email during ingestion. A DMARC failure remains a review flag and does not make a sender trusted. The Inbox's `ignored` filter groups the separate `skipped` status for operator convenience.

### Event candidate
```mermaid
stateDiagram-v2
    [*] --> draft
    draft --> awaiting_submitter: confirmation email sent
    draft --> awaiting_approval: no usable reply address (auto-reply, noreply), or manual entry by an admin
    draft --> published: change to a published event by a verified contact (instant, approvers notified)
    awaiting_submitter --> awaiting_approval: submitter confirms
    awaiting_submitter --> published: submitter is an approver for this parish (self-approval)
    awaiting_submitter --> rejected: submitter denies
    draft --> draft: submitter replies with a new date, time or place (fresh preview, old links revoked)
    draft --> expired: no confirmation within M days of the latest preview (one reminder after N days)
    awaiting_approval --> published: dean or reviewer approves (first to act wins)
    awaiting_approval --> rejected: dean or reviewer rejects
    draft --> duplicate: matches existing or pending event, no changes (silent, no emails)
        duplicate --> awaiting_approval: a reviewer resolves the match by hand (#218)
        published --> superseded: a newer candidate updated the event, or its change was reverted
        superseded --> published: a revert restored the event to this candidate
```

`awaiting_approval` items appear in the queue of every active approver of the parish's deanery **and** in the archdiocese reviewers' queue. The move out of `awaiting_approval` is a single conditional update (`… SET status = 'published' WHERE id = ? AND status = 'awaiting_approval'`), so only the first approver's action takes effect. Later clicks show "already decided by …".

The candidate publisher accepts only a recorded `dean`, `reviewer` or `self` approval with an approver and approval time; submitter confirmation alone never authorizes publication. A hand-typed candidate is approved through that same conditional update and the same allow-list as any other: it has no approval route of its own, so typing an event cannot bypass the dean or reviewer. The `contact_change` label by itself is not proof of a verified contact, so publication of one is routed through the injected `PublicationAuthorityInterface` and is decided by the wired `VerifiedContactPublicationAuthority`: a contact verified now for the event's parish publishes a change to a published event without review, never a new event ([ADR 0023](decisions/0023-injected-publication-authority-policy.md), [ADR 0036](decisions/0036-verified-contacts-publish-changes-directly.md), #200 answered). `ReviewRequiredPublicationAuthority` remains as the way back. Publishing locks the candidate and, for changes, its matched event; post/meta, before/after revision, occurrences and candidate state commit together. Retries of an already-published candidate return the linked event without writing a second revision. New events have no change row; updates, cancellations and postponements each keep a complete before/after payload. Approval and publication must be coordinated by the calling approval flow so a failed publication does not acknowledge a completed approval.

**What a change publishes.** An update, cancellation or postponement of a live event starts from the live event's own values (`CandidateFieldSet::fromEvent`, read under the event lock) and overlays only what the notice stated (`Core\Events\NoticeOverlay`): a cancellation changes only the status; a postponement only the date and time fields it states; an update each field it states non-empty (a free-text contact line is not a contact record, and a notice never moves the parish). Venue, contact, featured flag, description, event type and recurrence it did not restate are kept. Portal changes (`source = 'portal'`) are exempt because they already start from the live event (ADR 0028) and state every field. A feed or email update that drops its recurrence therefore leaves the live recurrence in place; edit the event to remove it.

**Event text is sanitised where the post is written.** Descriptions and titles are untrusted (email, feeds, RSS, portal), and WordPress filters a post on save only for a user without `unfiltered_html`, which every administrator and editor approving in wp-admin has. `PublicationContent` therefore runs the description through `wp_kses_post` and the title through `wp_strip_all_tags` in `PublicationStore::writePost`, whoever publishes; a value identical to the live one (a cancellation carrying it through) is not rewritten. kses normalises a bare `&` to `&amp;`, so a description containing one is stored as `&amp;`.

**Revert and candidate states.** A revert restores the event to the snapshot before the change, so the candidate states follow it in the same transaction: the candidate whose change was undone moves `published` → `superseded` (it no longer describes the live event, and the review queue hides `superseded`), and the candidate the event is restored to (the restored `source_candidate_id`) moves `superseded` → `published`. Exactly one candidate is published per event, and intake matching, which accepts a published candidate only while it equals the event's `source_candidate_id`, finds the event again. A revert is refused when the event's current snapshot differs from the change's `after_payload`, because wp-admin edits write no trail row.

When a candidate explicitly supplies an `event_type`, publication resolves it to an existing event-type term or fails; an update without `event_type` retains the existing term assignment (new events use the taxonomy default). A failed publication must leave both SQL data and WordPress post/term caches showing the previous event, including when the same PHP request retries.

The listing cache generation is a random, option-backed `adct_pi_event_listing_generation` token. The publisher changes it **after** the event transaction commits, including on an idempotent retry, so an old-key transient populated by a concurrent pre-commit reader is unreachable. If the option write fails after commit, the publisher reports that the event was already committed and asks the caller to retry the same candidate; the retry repairs the generation without a second revision. The events listing reads this generation as part of its transient key, and manual/REST occurrence refreshes also bump it after the underlying writes.

### Published event
`scheduled` → `cancelled` / `postponed` (still visible, clearly marked) → the event is trashed only by an admin. Past events stay visible in an archive view.

## Retention (POPIA)

- Raw `.eml` files and attachments: opt-in; the configured day limit defaults to **365 days** after receipt. Extracted candidates and published events stay.
- **Promoted media copies are exempt.** A copy made at promotion time is a site asset on a public page, not inbox ephemera, so deleting the private original after the retention window must not break or unpublish it. The exemption is structural rather than a flag: `RetentionStore` can only delete through `PrivateStorage`, which accepts exactly one shape of name — 64 hex characters plus a known extension — while a promoted copy is named `adct-source-…` and lives in `wp-content/uploads` rather than the private inbound directory. `PromotedMediaRetentionTest` puts real files in real directories, promotes one for real, runs the real retention store over the same message, and then checks the public file is still there and the event still points at it.
- Processed-folder mail: opt-in; only exact plugin-move receipts matching source, mailbox identity, Processed folder and destination UIDVALIDITY are eligible. Existing or otherwise untracked messages are never pruned by this job.
- Action tokens: deleted 30 days after expiry.
- Bulletin sections with personal information (Mass intentions, sick lists, finances) are skipped by the parser and never copied into candidates, events or AI prompts ([E3.7](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/74)).
- Event change history (`event_changes`): kept while the event exists, then deleted with it.
- Audit log: 24 months.

The audit log is append-only. There is no screen, button, capability or code
path that edits or deletes a single audit row, and #58 deliberately adds none:
the log is the evidence for who approved, changed or rejected what, so a way to
change it after the fact would defeat its purpose. Rows are removed only by the
retention job, in bounded steps, and only once they are past the 24-month horizon
described above.

**#58 adds no columns and no migration.** The per-record panel added on the
candidate detail screen, the event editor and the parish row reads the same
`adct_pi_audit_log` rows through the existing `Infra\Audit\AuditLogRepository`, filtered on
`subject_type` and `subject_id` together. No new table, column or index is
introduced, because the pair is exactly the existing `KEY subject
(subject_type,subject_id)` on that table. The panel shows at most 25 rows
within the same 24 months retention prunes at, so it can never offer an
operator a window the data has already left.

The **Audit log** screen (`Parish Intake → Audit log`, capability
`adct_pi_view_reports`) is read-only. Its default window is the last 3 months,
with a bounded choice of 1, 3, 6, 12 or 24 months and 25 rows per page; an
unbounded scan of the table would not finish inside the 90-second host limit.
The window may not be stretched past the 24-month retention period, because
anything older has already been pruned and a wider window can only return a
misleading partial answer.

The daily `retention_cleanup` job uses the existing `retention_until`
timestamp on each inbound message, set at receipt from the configurable
raw-data day limit (default 365 days). Only `parsed`, `ignored` and
`skipped` messages can lose their raw `.eml` and attachment files, and never
while a candidate from them is still a draft, awaiting the submitter,
awaiting approval (including one approved whose publish failed), approved or
failed, or is a `duplicate` the review queue lists for a decision (one with
`fields.matched_candidate_id` or `fields.match_review_required`). An unchanged
repeat of a published event is never listed, so it does not hold files. The job leaves the message, attachment
metadata, parsed candidates, events and `event_changes` in place; it clears
`raw_path`, normalized `body_text`, attachment file paths and extracted
attachment text. Existing rows keep their saved deadline when the setting
changes. The cleared pointers are committed before any file is deleted, so a
failed or rolled-back transaction leaves rows and files as they were. A file
that cannot be deleted after the commit (a symlink, a permissions error) is
logged and queued in the `adct_pi_retention_pending_files` option, and the
next run retries it; the row is never pointed back at it. Missing files are
safe to retry.

Processed-folder copies use a configurable day limit (default 30). The job
deletes only UIDs mapped by successful plugin moves and matching the source,
mailbox identity, Processed folder and destination UIDVALIDITY. Mailbox
deletion requires UIDPLUS and uses UID SEARCH against the server's
INTERNALDATE plus UID STORE / UID EXPUNGE for one UID, never mailbox-wide
EXPUNGE. The cutoff day itself is retained. The Inbox and Too large folders
are untouched. Mailboxes are pruned one at a time in source order; one that
fails (no password, unreachable server, unreadable folder) is logged and passed
over, so the mailboxes after it are still pruned, and it is tried again from the
start on the next daily run. Expired tokens and audit records are pruned in bounded steps
without touching event revisions.
- Outgoing emails show the archdiocese's contact details for questions about personal information.
