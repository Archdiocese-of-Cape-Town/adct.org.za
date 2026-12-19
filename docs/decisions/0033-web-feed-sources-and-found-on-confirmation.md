# ADR 0033: Web feed (RSS/Atom) sources, "found on X, publish?", cross-source linking, and disabled Facebook and WhatsApp adapters

- Status: Accepted; implemented (E13, Phase 3). Takes ADR 0006's direction for web feeds; Facebook and WhatsApp stay as ADR 0006 describes until a channel is chosen. Fetching amended by 0035.
- Date: 2026-12-14

## Context
ADR 0006 set the direction for secondary channels: one source registry, batching, and a "found on X, publish?" question to the parish before anything is approved. E11 (ADR 0031) built the bounded fetcher, the `source_items` table and the `poll_sources` job for calendar and PDF sources. Many parish websites (most run WordPress) publish an RSS or Atom feed of their news, and some of that news is events. Feed text is untrusted, and most posts are not events. The same event often arrives twice: by email and on the website, or on two websites.

Reading RSS and Atom well (namespaces, encodings, dates, entities, relative links) is the kind of format work ADR 0017 says to leave to a library. WordPress already ships one, SimplePie, for its own feed widgets.

Facebook and WhatsApp cannot be read without accounts and approvals the archdiocese does not have yet (see [Phase 3 channels](../phase-3-channels.md)).

## Decision
- **The adapter shape is the E11 poller, generalised only by type.** `FeedPoller::poll()` takes any polled source; `rss` joins `ics` and `pdf_url` (`Source::isFeed()`, the `poll_sources` due query, https only). It reuses the same `HttpClient::get()` fetch (https only, `reject_unsafe_urls`, at most 3 re-checked redirects, 15 s, 2 MB for a feed), conditional GET and content hash, `SourceHealthRecorder`, and the job's 30-second run budget. No interface: one production implementation per type.
- **Reader.** `RssFeedReader` hands the fetched body to WordPress's bundled SimplePie (`set_raw_data`, cache off; it never fetches anything itself). This adds nothing to the release zip. `simplepie/simplepie` is a `require-dev` package only so unit tests run without WordPress. Titles and text become capped plain text (`FeedEvent::plainText`); a link that is not http(s) is dropped.
- **Batch rule** (`Core\Sources\FoundItems`): unseen items oldest first, **10 per poll**; an unfinished feed keeps its old hash and carries on next poll. Items older than 30 days are only remembered. Each item is read once (`source_items`, keyed by guid, else link, else title): status `active` (it produced candidates), `linked` (it repeated an event we have) or `skipped` (too old, or no event in it).
- **Parsing.** The post title is the subject and its text the body, through the normal parsing pipeline (AI only within the run's existing AI time budget). Only events with a date still ahead are kept: a news post without one is not asked about.
- **Cross-source duplicates are linked, not re-created.** Each parsed event is put to the existing `EventNoticeMatcher` against the parish's queued and live published events **from every source** (email, My events, calendar, PDF, web). An unchanged repeat is not queued again: the item is stored as `linked` to that candidate or event, with a `feed_item_linked` audit row on it. A possible change or an uncertain repeat is queued with the matcher's note, as for email (`EventCandidateRepository::withMatch`, now shared).
- **"Found on X, publish?"** New events from a parish's feed are `draft`s, and the parish's most recently heard-from verified contact who receives reminders gets one email per poll (`FoundOnEmail`, low priority in the mail queue, group key `found-on:<source>:<first candidate>`). Its Yes and No are the existing single-use Confirm and Deny tokens (GET shows a page, POST acts). `ConfirmationDecisionHandler` accepts them for a web feed draft only from a contact who is still verified for that parish and to whom a `found-on:<source>:…` email was deliverably queued. **Yes is the parish's confirmation, never an approval**: the draft moves to `awaiting_approval` with `confirmed_by`, and a dean or reviewer decides as usual (self-approval does not apply). No rejects it.
- **Nobody to ask.** With no such contact (or an archdiocese-wide feed), the events go straight to review marked "nobody has confirmed it". If the email cannot be queued, the drafts go to review the same way. Unanswered drafts expire after 14 days, when their links expire, like unanswered email confirmations (ADR 0029).
- **Trust.** **Trusted** keeps its ADR 0031 meaning for calendar and PDF sources only; a web feed is never presented to the publication authority.
- **Facebook and WhatsApp** have adapters (`FacebookPageAdapter`, `WhatsAppCloudAdapter`) registered with the poller but disabled (`ENABLED = false`): the job never selects these source types, and polling one directly fails with a "not configured" message that names the checklist. Forwarded WhatsApp messages keep arriving as email.

## Consequences
- No schema change (version stays 18): `source_items.status` gains the values `linked` and `skipped`; one audit action is added (`feed_item_linked`).
- An event the parish emailed and also posted is asked about once. The reverse direction is not covered: an email arriving after a web feed item is still matched only against that mailbox's own history (backlog).
- If a site's feed is noisy, its contact gets at most one "found on" email per poll interval (default daily) with at most 10 posts' events.
- The parish can be asked about an event a reviewer could have approved alone; that is ADR 0006's intent (the parish decides what is theirs).
- WordPress removing SimplePie would break web feeds; the reader fails with a clear source error, and a prefixed copy could then be bundled.
