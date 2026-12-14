# ADR 0030: Parish monitoring, overdue report and reminders

- Status: Accepted; implemented (E10)
- Date: 2026-12-13

## Context
The events page is only as good as what parishes send. Some parishes go quiet for months and nobody notices until a parishioner asks why their parish has nothing listed. The schema already had a cadence and reminder switch on each parish, `last_seen_at` and `receives_reminders` on each contact, and an append-only `follow_ups` log used by approval reminders. Nothing filled `last_seen_at`, nothing read the cadence, and nothing sent a parish reminder.

## Decision
- **Last heard from: stored, not derived.** `inbound_messages` has no parish, and a message's parish is only a parser guess. Mail is also deleted by retention, so a derived answer would forget. `Directory\ParishActivity` therefore writes `parishes.last_received_at` (new column, schema version 16) and the existing `parish_contacts.last_seen_at`. Both only move forward (`GREATEST`), so reprocessing an old message changes nothing. It is not audited: it is a reading, not a decision.
  - **Email.** When the processing job claims a message that is not an auto-reply, the sender's address counts for every parish it is a linked contact of with trust `unknown` or `verified`. Learned (`pending`) and blocked addresses never count. It counts whatever the parser makes of the message, because a "nothing this month" email is still news. A failure is logged and never stops processing.
  - **My events.** After a submission commits, the parish it was made for and the contact's row there count. A failure is logged and never undoes the submission.
- **Cadence.** `expected_cadence_days`: blank uses the site default (30 days, Settings), `0` means not monitored, otherwise 1 to 65535 days. A parish is overdue once *last heard from + cadence* has passed. A parish never heard from counts from when it was added, so a fresh import does not make every parish overdue at once. Inactive parishes are never monitored. The rule is pure (`Core\Directory\ParishCadence`).
- **Overdue report.** **Parish Intake → Overdue parishes** (`adct_pi_manage_directory`) lists overdue parishes with deanery, cadence, last heard from, days overdue, reminder state, last reminder, latest follow-up and its outcome. Every column but two sorts. **Export CSV** gives the same rows in the same order, every cell through `CsvFormulaGuard`.
- **Follow-up log.** `follow_ups` (existing table) gains two kinds: `inactivity_reminder`, written by the job, and `manual`, written from the parish's new **Follow-ups** tab. A manual entry has a channel (email, phone call, visit, other), an outcome from a fixed list (spoke to the parish, left a message, no answer, events promised, no events planned, contact details changed, other) and a staff-only note of up to 1,000 characters. The handler checks the capability and a per-parish nonce, re-reads the parish, and writes a `follow_up_recorded` audit row.
- **Reminder emails.** The daily `parish_reminders` job emails the contacts of an overdue parish who have **Receives reminders** ticked (trust `unknown` or `verified`, at most 5 addresses):
  - **Off by default.** The site switch (**Settings → Parish reminders**) and the parish's own switch must both be on. The job is not even due while the site switch is off.
  - **Frequency cap.** At most one reminder per parish per cadence period, and never closer together than the minimum gap (default 14 days, 1 to 365). The gap is read from the follow-up log, so it holds even if queue rows are pruned. A reminder with nobody to email is logged as `no_recipient`, so the gap still applies and the report shows why.
  - **Mail queue.** Priority 3 (reminders and digests), group key `parish-reminder:{parish}:{UTC date}`, so the queue's unique (recipient, group key) index stops a same-day repeat after **Run now**. Plain words, no links and no tokens: the email asks the parish to send its notices as usual or use My events. Its parish name is escaped in HTML and stripped of line breaks in the subject.
  - **Bounded.** Each step reads 10 parishes in ID order from the checkpoint, so a run is a handful of short queries.
  - Each reminder writes an `inactivity_reminder` follow-up (`queued` or `no_recipient`) and a `parish_reminded` audit row.

## Consequences
- An operator sees which parishes have gone quiet and can record what they did about it, with or without email reminders.
- A message from someone who is not a linked contact (a new secretary, a forwarded bulletin) does not count until the address is linked on the parish. That is deliberate: an unknown address is not evidence that the parish sent it. A spoofed address that is a linked contact could reset the clock; the cost is one missed reminder, so DMARC is not checked here. The time recorded is the email's Date header, but never later than when it was processed, so a wrong clock or a forged date in the future cannot silence reminders for good (review fix).
- A reply to a reminder is ordinary inbound mail: it is processed as a new notice and counts as hearing from the parish.
- Reminders go only to addresses an operator opted in. Learned senders never get one (data model, `receives_reminders`). The column defaults to 0 and both add-contact forms start unticked, so adding a contact is not an opt-in by itself (review fix).
- Not built: reminders by channels other than email, editing or deleting a follow-up entry (the log is append-only), and a per-deanery view of the report.
