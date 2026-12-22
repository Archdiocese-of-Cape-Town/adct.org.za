# Phase 3: secondary channels (design)

Status, December 2026: **web feeds (RSS/Atom) are built**; Facebook and WhatsApp are designed here and have disabled placeholder adapters. Decisions: [ADR 0006](decisions/0006-secondary-channels-approach.md) (direction) and [ADR 0033](decisions/0033-web-feed-sources-and-found-on-confirmation.md) (what was built). Backlog: E13 in the [project backlog](parish-intake-project-backlog.md).

Phase 3 exit criterion: at least one monitored channel produces "found on X" emails, and the items a parish accepts and an approver approves are published without duplicates.

## 1. The source adapter shape

Every channel is a row in the existing source registry (`adct_pi_sources`: parish, type, address, role, status, poll interval, health) and is read by the existing `poll_sources` job. Nothing new was generalised beyond the type:

| Step | Shared code (E11, ADR 0031) | Per channel |
|---|---|---|
| Choose what is due | `SourceRepository::findDueFeeds()`: active or unreliable, poll interval passed, oldest ID first | the type is in the due list (`ics`, `pdf_url`, `rss`) |
| Fetch | `HttpClient::get()`: https only, `reject_unsafe_urls`, ≤ 3 re-checked redirects, 15 s, byte cap; ETag / Last-Modified; content hash in the source's checkpoint | the byte cap (2 MB calendar or feed, 15 MB PDF) |
| Read | | `IcsFeedParser` (sabre/vobject), PDF extractor, `RssFeedReader` (WordPress's SimplePie) |
| Remember items | `source_items` (one row per item, keyed per source) | the item key: calendar UID, PDF fingerprint, feed guid/link/title |
| Turn into candidates | the normal parsing pipeline and `EventCandidateStore::candidateRows()`; `FeedStore` writes candidate, item and audit row in one transaction | calendar: `FeedSync` decision table; web feed: "found on" drafts |
| Health | `SourceHealthRecorder` (last error, failures in a row, Unreliable after 5), Health page, alerts | a clear error message |

`FeedPoller::poll(Source)` dispatches on the type. A future channel adds a type to the due list and a branch (or, for a push channel, an endpoint that stores the payload and a job step that reads it). There is no adapter interface until two channels need the same seam (lean rule: no interface without two production implementations).

## 2. Batch scheduler

- `poll_sources` runs every 10 minutes (and on the 2-hourly real cron backstop), one source per step, taking no new source after 30 seconds, so a run stays well under the host's 90 seconds.
- Within a web feed, unseen items are read **oldest first, 10 per poll** (`FoundItems::batch`). An unfinished feed keeps its previous hash and validators, so the next poll (after the source's interval) carries on. Items older than 30 days are only remembered.
- Calendar feeds write at most 200 items per poll (ADR 0031).

## 3. "Found on X, publish?"

1. A parish's web feed yields an event with a date still ahead that the parish does not already have (section 4).
2. It is stored as a **draft** (`source = rss`), noted "Found on parish.example: <post address>".
3. The parish's most recently heard-from **verified contact who receives reminders** gets one email per poll: "Found on parish.example: publish it?", listing each event with **Yes, publish** and **No**. It is low priority in the mail queue (after sign-in links, confirmations and approver mail, under the hourly cap).
4. The links are the existing single-use Confirm and Deny tokens, bound to that contact: opening one shows a page; only the button (POST) acts.
5. **Yes is the parish's confirmation, not an approval.** The event moves to the approval queue marked "the parish confirmed it", and the dean or archdiocese approves as usual. **No** rejects it.
6. No answer in 14 days (when the links expire): the draft expires, like an unanswered email confirmation.
7. Nobody to ask (no verified contact with reminders on, or an archdiocese-wide feed), or the email could not be queued: the event goes straight to the approval queue marked "nobody has confirmed it".

## 4. Cross-source duplicate detection

The existing `Core\Matching\EventNoticeMatcher` (title similarity, same date or overlapping rule, same details) is run against the parish's queued and live published events **from every source**. An unchanged repeat is **linked, not re-created**: the feed item is stored as `linked` to the existing candidate or event, and a "Web feed item linked to an existing event" row is added to that record's audit trail. A possible change, or an uncertain repeat, is queued with the matcher's note for manual review, exactly as for email.

Not yet covered: an email that arrives after the same event was found on a website is still matched only against its own mailbox's history (backlog).

## 5. Website / RSS (built)

Add the source on the parish's **Sources** tab, type **RSS**, with the `https://` address of the site's RSS or Atom feed (WordPress sites: the site address followed by `/feed/`). Most posts are news and are skipped; only posts in which the parser finds an upcoming date are asked about. A web page without a feed (`web_page`) is not read.

## 6. Facebook

Status: **not configured**. `FacebookPageAdapter` is registered and disabled; a Facebook Page source is never polled and, polled by hand, fails with "Facebook Page sources are not configured".

**Options**

| Option | What it reads | What the archdiocese must obtain | Risks |
|---|---|---|---|
| A. Page access token per parish (preferred, ADR 0006) | Posts of Pages whose admin connected them once | A Meta developer app; Meta Business verification; App Review for `pages_read_engagement` and `pages_show_list` (needed once Pages outside the app's own roles connect); a privacy policy URL and a data-deletion instruction for the app; a parish Page admin who completes a one-time "Connect your Page" sign-in | Review can be refused or take weeks; a token stops working when the admin leaves the Page, changes password or removes the app; Graph API versions retire after about two years |
| B. Page Public Content Access | Public posts of any Page | The same app plus the PPCA feature, which needs its own App Review and Business verification and is granted sparingly | Most likely to be refused; reading Pages that did not consent is the least defensible use |
| C. No API | — | Ask parishes to post to their website (picked up by RSS) or email the notice, or forward the post link to the intake mailbox | Depends on parish habit; nothing to maintain |

Costs: the Graph API itself is free; the cost is set-up and review time, a yearly re-check of the app (data use checkup), and keeping up with API versions. Scraping Facebook is against Meta's terms and is ruled out.

**Facebook checklist (before building option A)**

- [ ] Decide option A or C (owner).
- [ ] Create a Meta developer app owned by the archdiocese's Meta Business account; complete Business verification.
- [ ] Publish a privacy policy and data-deletion instructions that cover Page posts.
- [ ] Request `pages_show_list` and `pages_read_engagement` in App Review with a screencast of the connect flow.
- [ ] Add a Meta app ID and app secret to **Settings** (stored like the other secrets); never in code.
- [ ] Build: a "Connect your Page" OAuth flow on My events (parish contact only, state nonce, https redirect), storing the long-lived Page token encrypted per source; the adapter reads `/{page-id}/posts` with `since=` the checkpoint through `HttpClient` (https, timeout, byte cap) and hands each post to the same path as a web feed item ("found on Facebook").
- [ ] Health: an expired or revoked token marks the source failing with "reconnect your Page".

## 7. WhatsApp

Status: **forwarding works today**; the Cloud API is **not configured**. `WhatsAppCloudAdapter` is registered and disabled; a WhatsApp source is never polled.

**Options**

| Option | How it works | What the archdiocese must obtain | Costs and risks |
|---|---|---|---|
| A. Forward to the intake mailbox (today) | A parish contact forwards or shares the message or poster to `events@` by email; it is attributed to their address like any email | Nothing | Free; depends on someone forwarding; WhatsApp groups themselves are never read |
| B. WhatsApp Business Cloud API number | People send or forward a message to an archdiocese business number; Meta calls our webhook; the plugin stores it and asks "found on WhatsApp, publish?" in the same chat | A Meta Business account (verified for higher limits); a phone number not used on the ordinary WhatsApp app; a WhatsApp Business Account and app; a permanent system-user token; an https webhook on the site with a verify token and `X-Hub-Signature-256` checking with the app secret | Receiving messages and replying within 24 hours of the person's last message is free under Meta's current per-message pricing; template messages outside that window are charged per message (check Meta's pricing page before deciding). The number can be restricted if people report it; groups cannot be read; media links expire, so posters must be fetched promptly |

Unofficial clients that read groups (whatsapp-web.js, Baileys) break WhatsApp's terms, risk the number being banned and need an always-on process the host cannot run. They are ruled out.

**WhatsApp checklist (before building option B)**

- [ ] Decide whether forwarding (A) is enough (owner); measure how many notices arrive by WhatsApp first.
- [ ] Obtain a dedicated phone number and register it in a verified Meta Business account's WhatsApp Business Account.
- [ ] Create a permanent system-user token and add it, the app secret and a webhook verify token to **Settings** as secrets.
- [ ] Build: a REST webhook (`GET` verification, `POST` with signature check, rate limit, body cap) that only stores the payload; a job step that attributes the sender's number to a verified parish contact, downloads media through `HttpClient`, and runs the same parse, match and "found on" path; replies only within the 24-hour window.
- [ ] Add phone numbers to parish contacts (schema change in the baseline, ADR 0026).
- [ ] Privacy notice for people messaging the number.

## 8. What this means for ADR 0006

ADR 0006 stays **Proposed** for Facebook and WhatsApp. ADR 0033 accepts its direction for web feeds: one registry, batching, "found on X, publish?" with the parish's yes as confirmation and approval still following, and manual entry or forwarding always as the fallback.
