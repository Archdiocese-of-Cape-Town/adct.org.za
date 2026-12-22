# Design and code review (December 2026)

This review looks at the code as of `50be1d7` and at the 25 decision records in [`docs/decisions`](../decisions/README.md). It explains why the `claude/lean-rewrite` branch exists and what it is meant to change.

## Summary

- The early decisions (0001–0011) are sound. Most of them should stay as they are.
- The code is safe and well tested: 2,573 PHPUnit tests pass. The problem is its size. There are 72k lines of source in 480 files and 92k lines of tests, built before the main journey has ever run from start to finish. That journey is email → submitter confirms → dean or reviewer approves → published.
- Little of the code is copy-paste (about 3%). Most of the weight is structure:
  - 82 interfaces. About 40 of them have exactly one implementation, and 6 are never used.
  - Many tiny value and exception classes.
  - A 1,605-line `Plugin.php` that builds every object in the plugin.
  - Admin screens of 1,700–2,200 lines that each repeat the same small helpers.
  - Explanatory comments that read like essays.
- The structure hides real bugs. One example: `Plugin.php` builds the review screen before the mail queue and token service it needs. As a result, the review screen's **Resend confirmation** panel never appears on a real site. The tests did not catch this because they build the screen by hand.

## Decisions that hold up

| ADR | Verdict |
|---|---|
| 0001 WordPress plugin on shared hosting | Right for the people and budget involved. |
| 0002 IMAP polling behind an adapter | Right. Polling is the only option that needs no third party. |
| 0003 Own event post type and ICS feed | Right. It gives the filters the archdiocese asked for without a paid plugin. |
| 0004 Confirmation model (points 1–3, 5–8) | Strong. A GET request only shows a page and only a POST changes anything, which keeps link scanners from acting. Tokens are hashed, single-use and tied to one subject. |
| 0005 Offline-first parsing, AI optional | Right. It also states that AI never decides whether something is published. |
| 0008 Dean or reviewer approves every new event | Right. The "first to act wins" rule is a single conditional update, so two approvers clicking at once cannot both act. Approval never waits on a dean who isn't set up yet. |
| 0010 Cron every 2 hours plus a pinger | A sensible fit for xneelo's limits. |
| 0011 Mail queue with an hourly cap | Right. Login links and confirmations are sent first. |
| 0014, 0015 MIME parser 4.x; PDF extraction with hard limits | Good decisions: they treat incoming files as hostile and set budgets for them. |
| 0020 "Near me" with the location kept only in the URL | Careful handling of privacy under POPIA. |

## Problems

1. **Status labels have drifted.**
   - 0019 and 0021–0025 are implemented but still say *Proposed*.
   - 0017 says to replace the IMAP client and the HTML tokenizer, and neither has been done.
   - Readers cannot tell from the index what is actually in force.
   - Fix: mark each record Accepted or Deferred when its code lands or is removed.
2. **0013 and 0017 contradict each other.**
   - 0013 measured the cost of an IMAP library: 21–22 extra packages and 1.6–2.1 MB more in the release zip.
   - 0017 overruled it on principle, with no new measurement.
   - The owner has now chosen the library route (directorytree/imapengine). The record that makes that change must carry its measured size and its Strauss risks (for example, global helper functions such as `collect()`).
3. **Two OCR systems solve one problem.**
   - 0018 runs tesseract.js in the reviewer's browser.
   - 0021 sends images to OCR.space from the server.
   - Each has its own interface, settings, endpoints and tests.
   - Only the server-side one helps emails that arrive with nobody watching. Keep one.
4. **0023 builds structure for a question nobody has answered.**
   - Issue #200 asks whether a verified contact's change may go live without review.
   - The answer is one boolean, but the code has an interface and three implementations, one of which only tests use.
   - A setting, read in one place, is enough until #200 is decided.
5. **0007's 365-day sessions are too generous for approvers.**
   - Deanery approvers can publish to the public site.
   - A shared or lost device stays signed in for a year.
   - Recommended: about 30 days for approvers, keeping 365 days for parish contacts, who can only submit.
6. **0016 should be replaced now that nothing needs upgrading.**
   - No installation holds data that must be kept, as the owner confirmed in December 2026.
   - So the 11 migration steps can be folded into one fresh-install schema until the first release.
   - This is recorded as ADR 0026.
7. **The records have grown too long.**
   - 0001–0011 are 16–35 lines each.
   - 0018–0025 run 900–1,800 words and include UI detail: `<details>` elements, `title` attributes, PSM numbers.
   - The same essay style fills the code's comments.
   - Suggested budget: about 400 words per record. Put the decision and its trade-offs in the record, and implementation detail in code and tests.
8. **The README and backlog no longer match the code.**
   - The README says received emails do not yet trigger confirmation.
   - In fact the confirmation job, the confirm/deny handlers and the approval notices are all wired up.
   - What is missing is a test that drives the whole journey.
9. **The priorities have run backwards.**
   - Side features were finished before the main journey was proven: two OCR paths, near-me, per-record audit panels, revert/unpublish notices and source-material promotion.
   - Each one adds code that every later change has to work around.

## What the rewrite branch does

See the plan that this review came out of. In short:

- **Safety net first.** Record a per-fixture parser-score baseline that CI enforces, and add a whole-journey test that runs in wp-env.
- **One schema** (ADR 0026), with no migration chain.
- **One composition root.** Replace the `Plugin.php` locator with a context object that builds each service once, on first use, plus one module class per feature.
- **Rebuild the plumbing in thin slices along the journey,** in this order: jobs, mail queue, tokens, intake on the IMAP library, confirmation, review and approval, publishing, then the directory and operations screens.
- **Keep the proven algorithms untouched:** parsing, PDF, occurrences and ICS, matching, edit validation.
- **Side features** stay until the owner decides which to put aside. Candidates: both OCR paths, change notices and revert, near-me, and the small extras.

## Code findings

These come from three focused read-only passes over `50be1d7`: public and auth surfaces, the data layer and admin screens, and ingestion robustness. Each finding was traced through the code. The magic-link role check, the processing-queue re-entry and the resend wiring were also re-read by hand.

Each fix belongs to the slice that rewrites that area. The **High** items, and any **Medium** that is already live, are also worth fixing on `main`.

| Severity | Where | Problem | Fix |
|---|---|---|---|
| High | `MailboxPollingJob.php:244-268`, `SourceHealthRecorder.php:64-71` | One email that fails on every read counts as a failure of the whole source. A good message later in the same run does not reset the count. After 5 runs (about 2.5 h) the mailbox is marked `unreliable` and polling stops. Anyone can send such an email. | Count failures per message. After N attempts, move the message to a "Failed" folder (as "Too large" already does). |
| High | `InboundMessageRepository.php:86-94, 248-257` | `findNextForProcessing` picks `extracting` rows first, and nothing limits retries or spots a stale row. A message whose processing kills PHP (out of memory or time limit) is picked again on every run, and blocks every message behind it. | Add `attempts` and `started_at`. Mark the message failed when either limit is reached. |
| Medium (not live yet) | `WordPressLoginSubjectResolver.php:40-41`, `LoginHandler.php:111-114` | Login links are issued to any account with `adct_pi_review`, which includes administrators and editors. That gives a passwordless admin session and bypasses 2FA, against ADR 0007. It is not live yet only because the request form is never processed (see below). | Issue login links only to portal-only roles. Refuse any account with `edit_posts` or `manage_options`. |
| Medium | `FrontEndApprovalQueue.php:800`, `ReviewQueueRepository.php:903, 959` | A dean's edit form accepts `parish_id`/`venue_id` without checking them against the dean's scope. The scope check only looks at the old parish, so a dean can move an item into another deanery. | Send parish changes through `assignParish()` and check the new parish against the caller's scope. |
| Medium | `ParserPage.php:416-417`, `OpenAiCompatibleProvider.php:100` | A settings manager (not an administrator) can change the AI base URL to any HTTPS host. The API key, including one set in `wp-config.php`, is then sent there. | Require `manage_options` to change the host, or clear the key whenever the host changes. |
| Medium | `MailboxesPage.php:124-160`, `WordPressSecretResolver.php:23-34` | The same applies to IMAP. Changing a mailbox's host keeps its password, and a new mailbox falls back to the shared `ADCT_PI_IMAP_PASSWORD`. "Test connection" then sends that password to the new host. | Drop the saved password when the host or username changes. Use the shared constant only for mailboxes an administrator has approved. |
| Medium | `WordPressJobLock.php:34`, `AiEnrichmentStage.php` | The lock uses `add_option()`, which is check-then-insert, so two runs can both get it. Separately, one message can call the AI up to 50 times at 20 s each, which outlives the 180 s lock. Timeouts do not trigger back-off. | Take the lock with a plain `INSERT` and check it affected one row (or use `GET_LOCK`). Give AI a per-message time budget, and back off on timeouts. |
| Medium | `ImapMailbox.php:221-225` | `COPYUID` after `UID MOVE` is read only from the tagged reply. Dovecot sends it untagged (RFC 6851), so moves are never recorded and retention never deletes processed mail. | Also read the untagged responses. |
| Low | `ParserPage.php:436, 459` | AI and OCR keys are saved with autoload on, so they load on every request (and into any object cache). `sanitize_text_field` can also quietly change a key. | Pass `autoload=false` and store the key exactly as typed. |
| Low | `ActionTokenService.php:62`, `ActionTokenImageEndpoint` | A used token returns USED before expiry is checked. Old approve/reject links therefore keep showing event details and the submitter's email until retention removes them, and the poster is served for used tokens of every purpose. | Require that a used token has not expired. Serve the poster for used approve/reject tokens only. |
| Low | `ActionTokenEndpoint.php:367` | On the non-atomic path, `perform()` is not inside a try/catch. A revoked user who clicks a login link gets a 500 error after the token is already used up. | Wrap it the same way as the atomic path. |
| Low | `ActionTokenRateLimiter`, `MagicLinkLoginRequestPage.php:82` | The per-email limit lets anyone stop a dean's login links. Behind a proxy, `REMOTE_ADDR` puts every visitor in one shared limit. | Use a per-email cooldown, and read the client IP from a trusted proxy header. |
| Low | `MessageIdentifier.php`, `MailboxPollingJob.php:419-424` | Messages are de-duplicated on a Message-ID the sender controls. A later message with a reused ID is moved without being stored. | Treat it as a duplicate only when the content hash also matches. |
| Low | `WordPressRetentionStore.php:53-69` | Files are deleted before the database update commits. | Commit first, then delete. |

**Things that don't work as designed (not security issues):**
- The review screen's **Resend confirmation** panel never renders (`Plugin.php:619`; explained above).
- The magic-link request form posts to the current page. Its handler is hooked only to `admin_post_` (no `nopriv`), so logged-out visitors never reach it and no login email is sent.
- The CSP on emailed link pages (`default-src 'none'`) blocks the OCR control's stylesheet, scripts and poster image.

**Checked and found sound:**
- **SQL:** every value is passed through `prepare`, identifiers come from fixed lists, and `LIKE` input is escaped.
- **Admin handlers:** all 29 admin-post handlers check both a capability and a nonce.
- **Output:** escaping is consistent.
- **CSV:** import checks the upload, and export guards against formula injection.
- **Tokens:** 32 random bytes, stored as SHA-256 hashes, compared with `hash_equals`, single use enforced atomically. GET never changes anything.
- **Mail queue:** `GET_LOCK` plus a status check-and-set before each send.
- **IMAP:** commands are quoted, TLS verification is on by default, and reads are capped.
- **AI output:** it can only fill empty fields and cannot skip review.
- **ICS:** output is escaped and folded.
- **Dates:** only `DateTimeImmutable` is used.
