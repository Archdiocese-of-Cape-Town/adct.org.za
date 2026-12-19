# ADR 0034: Bounded reading of untrusted calendar feeds

- Status: Accepted; implemented (review fixes to E11). Amends 0031. Amended (final review) below.
- Date: 2026-12-14

## Context
A review of E11 (ADR 0031) found four problems:

- A hostile or broken calendar could hang the `poll_sources` job. sabre/vobject's recurrence iterator loops for ever on some rules (`FREQ=YEARLY;INTERVAL=400;BYYEARDAY=1;BYDAY=MO`, or `BYHOUR=25` on a daily or weekly rule; both reproduced). No exception is thrown, so the request just dies. The checkpoint never moved past that source, so every later run hung on it, and no source with a higher ID was ever polled.
- One stored row that no longer loaded blocked the job in the same way. An `http://` feed saved before https became the rule was one example: the https rule was checked whenever a row was loaded, not only when an address was saved.
- When a published recurring series vanished from the feed, often no cancellation was queued. "Still ahead" compared the *next* instance found at the last poll with now, and for a daily series that instance is usually already past.
- A published event that the feed marked `STATUS:CANCELLED` after it had happened still produced a cancellation candidate for review.

## Decision
- **Only simple rules are walked.** sabre's iterator is given only rules made of `FREQ` (hourly to yearly), `INTERVAL`, `COUNT`, `UNTIL`, `BYDAY`, `BYMONTHDAY`, `BYMONTH`, `BYSETPOS` and `WKST`. A rule with any other part (`BYYEARDAY`, `BYWEEKNO`, `BYHOUR`, ...) is skipped unread and counted as unreadable. Its key is still listed, so the event does not look vanished. No parish calendar needs those parts, and our recurrence model cannot store them anyway.
- **A time budget for each parse.** `IcsFeedParser` stops after 20 seconds and the poll fails with "The calendar took too long to read". Nothing is changed or cancelled.
- **A poll that dies is visible and does not block other sources.** Before polling, the job marks the source checked and writes "The last poll of this source did not finish ..." as its last error. A poll that finishes replaces that note. If the request is killed, the source is not due again until its interval has passed, so the sources after it still run, and the note shows on **Sources**.
- **The job loads each source inside its own error handling.** `findDueFeedIds()` returns IDs only. A row that does not load is recorded as that source's failure, and the job moves past it.
- **https is checked when a feed address is saved**, that is, when it is new or changed (`SourceType::assertHttpsFeed`). It is not checked when a row is loaded. An older `http://` row still loads: its fetch fails ("Only https addresses are fetched") and the error is recorded on it. It can still be paused or edited.
- **"Still ahead" is measured from the item's last occurrence.** `source_items.starts_at` becomes `last_start_at`: the start of a single event, or of a series' last instance when `COUNT` or `UNTIL` ends it within 500 instances. It is NULL for a series with no end, which always counts as ahead. A vanished *or* cancelled published item asks for a cancellation only while its last occurrence is still ahead. For an item still in the feed, the feed's own fresh value is used.

## Consequences
- Schema version 19 (the baseline is edited in place, ADR 0026): `source_items.last_start_at` replaces `starts_at`.
- An exotic rule (for example "the Monday of week 1") is no longer read at all. Before, it would have been offered as expanded dates. The parish can enter it by hand.
- A published series with no end that disappears from the feed always asks for a cancellation; a reviewer rejects it if the series had in fact ended.
- A poll killed by the server is not counted as a failure (only the note shows), so it does not mark the source Unreliable on its own.

## Amendment: final whole-branch review
- **"Still ahead" means "not over yet".** The stored value (still the column `source_items.last_start_at`, to avoid a schema change) is now when the item's last occurrence *ends*: the end time, or for an all-day event the end of its last day in the site's time zone; an event with no end ends when it starts. An all-day fete deleted on its own morning, or a three-day retreat cancelled on day two, still asks for a cancellation. Rows written before this change hold starts and are refreshed the next time their content changes.
- **One unreadable `RECURRENCE-ID` skips one event.** Its conversions are inside the per-event handling. The event is counted as skipped and its key (made from the raw value) is listed, so it does not look vanished and the calendar still syncs.
- **An approved but unpublished candidate owns its item.** If a person approved a feed candidate and the publish failed (it is in the review queue's "failed" tab), a later change to the item no longer queues a second candidate: `FeedSync` answers `hold`, the poll is left unfinished (the old hash is kept, so the next poll looks again) and the change is applied once the candidate is published or rejected. Otherwise a retry would have published two events for one item and the second would never be cancelled.
- **Items are looked up by key, not capped.** `FeedStore::items()` loads the items whose keys are in the document just read, plus (for a calendar) every item not yet gone, instead of the oldest 10,000 rows. A source with more rows than that no longer fails on a duplicate key. Old rows are not pruned.
