# ADCT Parish Intake operator guide

How to run parish event intake: what to do each day, and what to do when
something looks wrong. This guide is for whoever looks after the website. You
do not need to be a programmer.

**Where the help actually is.** Every screen under **Parish Intake** carries
its own **Help** tab, on the same screen, at the top right next to **Screen
Options**. Press **Help** on any page and it says what that screen is for and
which button to press. You do not need this guide to use the plugin day to
day.

Two shorter guides exist for other people:

- **[Sending a parish event in](parish-submission-guide.md)** — for parish
  staff. How to email a notice so that it is read correctly.
- **[Approving an event](approver-guide.md)** — for deans and archdiocese
  reviewers. How to decide on an event, from an email or from WordPress.

## Your daily routine

If you do nothing else, do these five things.

1. **Look at Health.** Open **Parish Intake → Health**. If everything is
   green, you are finished for the day. If something is red, the problems
   table below says which button to press.
2. **Look at Review queue.** Open **Parish Intake → Review queue**. Anything
   waiting there is an event a parish has sent that nobody has decided about.
   It does not go on the events page until somebody decides.
3. **Check that confirmations are going out.** The Review queue does not show
   events that are waiting for the parish to confirm. **Health** shows
   outgoing email waiting to be sent.
4. **Nothing else needs doing.** The plugin reads the mailbox, reads the
   saved messages and sends the email by itself. How often depends on the
   mailbox's interval and on
   [what starts the scheduled jobs](#keep-scheduled-jobs-running).
5. **Once a week, look at Scheduled jobs.** If a job has not run for more
   than two hours, follow
   [Keep scheduled jobs running](#keep-scheduled-jobs-running).

### Problems and what to do

| What you see | What it means | What to do |
|---|---|---|
| **Health** shows a job that has not run for over 2 hours 15 minutes | The background work has stopped. Nothing will be read or sent until it restarts. | Follow [Keep scheduled jobs running](#keep-scheduled-jobs-running). |
| **Health** shows saved mail waiting, and the number is growing | The mailbox is not being read, or a backlog is building. | Press **Test connection** on **Parish Intake → Mailboxes**. Then **Run now** beside the mailbox job on **Scheduled jobs**; its result says whether the mailbox was read and, if not, why. |
| **Health** shows outgoing email waiting, and the number is growing | Mail is queued but not going out. Usually an SMTP problem on the site. | Ask the website administrator to check the SMTP plugin. See [Outbound email and hourly cap](#outbound-email-and-hourly-cap). |
| **Review queue** shows **Failed** items | An event was approved but could not be published. The decision itself was recorded. | Fix the event details, then select the item again and approve it. See [Review, approve and correct](#review-approve-and-correct). |
| **Parishes** shows a parish marked **Reviewers only** | Nobody at the archdiocese is set up to approve that parish's events. | Assign an approver on **Parish Intake → Deaneries**, or let an archdiocese reviewer handle it for now. |
| **Sources** shows a source as **Unreliable** | That source failed five times in a row. A mailbox has stopped being read; a calendar or PDF source is still tried. | Fix the connection, then set the source back to **Active**. |
| **Outbound email** lists suppressed messages | Test mode is on, or the recipient is not allowed to receive mail. | See [Outbound email and hourly cap](#outbound-email-and-hourly-cap). Turn Test mode off on the live site. |
| A parish says their event never arrived | The sending address may not be a registered contact for that parish. | Look the address up on **Parish Intake → Senders**. See [Manage parish contacts and senders](#manage-parish-contacts-and-senders). |
| An event shows the wrong date | Usually the notice used an ambiguous date such as `12/10`, or no year. | Correct the event, or reject it so the parish can resend it. See [Review, approve and correct](#review-approve-and-correct). |
| An error message appears at the top of any screen | WordPress itself is reporting a problem. | Screenshot it and give it to the website administrator. |

## Install and upgrade

You need a WordPress administrator account that is allowed to install plugins. Use the `adct-parish-intake.zip` file attached to the GitHub Release. Do not download GitHub's source-code archive or unzip the plugin package yourself.

### First installation

1. Sign in to the WordPress admin area.
2. Open **Plugins → Add New** (sometimes labelled **Add New Plugin**) and select **Upload Plugin**.
3. Choose `adct-parish-intake.zip`, then select **Install Now**.
4. When WordPress says the installation is complete, select **Activate Plugin**.
5. Return to **Plugins → Installed Plugins** and check that **ADCT Parish Intake** is marked **Active**.
6. Open **Parish Intake → Manual parser** and check that the page loads.

### Upgrade an existing installation

1. Make sure there is a recent backup of the website before upgrading.
2. Download the new `adct-parish-intake.zip` from its GitHub Release.
3. In WordPress, open **Plugins → Add New** (sometimes labelled **Add New Plugin**) and select **Upload Plugin**. Choose the zip and select **Install Now**.
4. If WordPress asks what to do with the existing plugin, select **Replace current with uploaded**.
5. Return to **Plugins → Installed Plugins** and check that **ADCT Parish Intake** is marked **Active**. If WordPress asks you to activate it, select **Activate**.
6. Open **Parish Intake → Manual parser** and check that the page loads.

The upload replaces the plugin files; it is not an instruction to delete the plugin from the Installed Plugins page. If WordPress reports an error or the plugin is no longer active, stop and contact the person who looks after the website rather than deleting files manually.

## Roles and access

Parish Intake adds these WordPress roles and capabilities:

| Role | Parish Intake access |
|---|---|
| Administrator | All five Parish Intake capabilities: settings, directory, review, reports and deanery approval; full event management. |
| Intake manager (`adct_pi_intake_manager`) | Settings, directory, review, reports and event management. |
| Intake reviewer (`adct_pi_intake_reviewer`) | Review, reports and event management. |
| Editor | Review, reports and event management. The Parish Intake review access is **provisional** and the project owner may change it. |
| Parish contact (`parish_contact`) | Their own parishes' events on the **My events** page; cannot use `wp-admin` or the admin bar. |
| Deanery approver (`deanery_approver`) | Deanery approval only; can open their scoped Review queue in `wp-admin`, but not other admin screens or the admin bar. |

Assign a role from **Users → All Users → Edit** (or while adding a user). Role changes are additive: upgrades add missing Parish Intake capabilities and do not replace other capabilities already assigned to a role.

A deanery approver must also have an active assignment to one or more deaneries. Manage these assignments from **Parish Intake → Deaneries**; a role without an active assignment cannot approve deanery items, so do not attempt direct database edits. An archdiocese reviewer with the `adct_pi_review` capability can approve items from any deanery, including parishes with no deanery.

Parish contacts and deanery approvers sign in by emailed link (see below). Parish contacts still cannot use `wp-admin`; assigned deanery approvers can open only their Review queue.

## Review, approve and correct

This is the screen to spend the day on. Every event a parish emails arrives
here as a draft, and stays here until somebody decides about it.

**Who sees it.** Reviewers open **Parish Intake → Review queue**. A dean who
is not an archdiocese reviewer sees **Review queue** as its own top-level
menu. Either way it is the same screen. A deanery approver sees only
candidates for parishes in their active deaneries, and the badge beside that
menu counts all their awaiting-approval candidates, including flagged ones.

**What to do with an item.** Open it and check four things against the notice
the parish sent: the date, the start time, the place, and whether it is
really an event rather than Mass times or a collection list. If all four are
right, approve it. If the date, time or title is wrong, correct it and then
approve it. If the parish or venue is wrong, reject it with a note saying
what it should be; you cannot change those from the queue.

Approving puts the event on the public events page and in the calendar feed.

If somebody decides by email instead, they do not need the queue. See
[Approving an event](approver-guide.md).

**How to find things.** Use the sender, parish or event-title search to
narrow results; counts then reflect that search. **Awaiting approval** is a
scoped all-items view, while **Unknown senders** and **Low confidence** are
disjoint priority categories (unknown sender takes precedence). **Failed**
includes failed previews, unusual states and approvals still awaiting
publication; **Awaiting submitter** includes unsent drafts and is read-only.
**Expired** lists events the parish never confirmed (see
[Reminders and expiry](#reminders-and-expiry-for-unanswered-previews)); it is
read-only and, like **Recently published** and **Recent decisions**, shows
only the past 30 days. **Recent changes** is empty for now: the admin tab is a reserved
placeholder, and the change trail lives on each event&rsquo;s own edit screen
instead (see [Change history on an event](#change-history-on-an-event)).

Select up to 25 pending items to approve or reject. The first decision wins; subsequent attempts cannot overwrite it, and the row displays the deciding address and UTC time. If publishing fails after an approval is recorded, the item stays in the queue's **Failed** category, and the same approver can select it again to retry publication without another decision or audit record. Dean retries are matched to the active deanery assignment, even when its email differs from the WordPress account email. The same applies to an event a parish contact changed on the portal and that published instantly, and to an approver's own confirmation (self-approval) whose publication failed: both stay in **Failed** and can be retried from there (a portal change by any reviewer or dean in scope). A self-approval is only offered to an event with a title and a readable date; otherwise the confirmation goes to a reviewer like any other. Fix invalid event details before retrying. Ambiguous matches and pending duplicates cannot be bulk-approved: open the candidate and use the **Resolve this match** panel at the top of its page to set the parish and venue yourself (#177); an undecided item still in awaiting approval can instead be rejected. The candidate link opens a bounded read-only preview, not an editor.

**Fields filled in by AI.** When the optional AI fallback read a field the parser could not, the queue row says which ("Filled in by AI, not read by the parser: Date, Venue"), the candidate page marks those rows "(filled in by AI)" with a yellow background, and **How this was parsed** names the model, the provider and the fields. Check those fields against the original message before approving. A field you correct loses the mark. A candidate whose title, date, time or venue was filled in by AI is never published automatically, whatever the publication setting; it always waits for a dean, reviewer or the confirming approver ([ADR 0032](decisions/0032-ai-provenance-re-review-and-usage-report.md)).

When the parser flags a potentially missed event after a private section, the queue shows only a generic warning and the count, never the skipped source text. Normal incoming mail also shows this warning in the Inbox, even if no candidate was found.

Reviewers may assign selected *undecided awaiting-approval* candidates to an active parish. This updates the candidate and approval route, **not** the sender's trust; verify or link the sender separately on **Parish Intake → Senders**. If the candidate has a venue from a different parish, assignment stops until the venue is resolved. A deanery approver cannot reassign a parish. Each successful decision or assignment creates a candidate audit record. Nothing on this screen sends email or changes the live site without an operator's action.

### Read the audit log

Anyone who can view reports opens **Parish Intake → Audit log** to see who
approved, rejected, edited, reverted, assigned or published what, and when. The
screen defaults to the **last 3 months** and shows 25 rows per page. Narrow it
with the action, record type, record ID, actor and window filters; combining them
is useful, for example *action: Approver approved* with *record type: Event
candidate* to review one decision stream, or an actor address to trace one
person's activity.

Each row shows the time (SAST), the actor's email address, what they did, and
which record it happened to. The details column shows the extra context the
step recorded — the fields an approver changed, the roles involved in a
decision, and so on.

Two things to know:

- **The screen is read-only.** There is no edit or delete button anywhere in
  wp-admin, and that is deliberate. The log is the record asked for when
  something needs checking, so it is kept append-only: rows are added by the
  actions listed above and removed only by the 24-month retention cleanup. If a
  row is wrong, the answer is to find out why through the log's other columns,
  not to remove the row.
- **Older than 24 months is gone.** The retention job prunes the trail on the
  same schedule as the rest of the personal data, so the oldest selectable window
  is 24 months and anything older will not appear.

The **Audit trail** panel on the candidate detail screen reads the same rows and
is usually the faster way to answer "what happened to *this* event". The same
panel now appears on the event editor and on the parish row, so "what happened
to *this* event?" or "what has been done to *this* parish?" can be answered
without opening the Audit log screen and typing an ID into a filter.

The panel is the same read-only list, capped at the most recent 25 rows over the
last 24 months. It shows only rows about **that one record**: a different
candidate, event or parish is never mixed in. Where nothing has been recorded
yet, it says so rather than showing an empty table. When the count reaches 25 it
does not claim to be complete — the Audit log screen, filtered by record type
and record ID, is the way to read further back.

### Create and edit events

Users with event-management access can open **Events → Add New**. Enter the public title and description in the standard WordPress editor, then complete the **Event details** box. A parish may be selected, or left blank for an archdiocese-wide event. Venue choices are filtered to the selected parish. Start and end values use the site's local timezone (`Africa/Johannesburg`); an end is optional but cannot be earlier than the start. For an all-day event, the saved times are normalized to local midnight and the selected end date is inclusive.

The recurrence builder supports no recurrence, weekly on a weekday, monthly on the first/second/third/fourth/last weekday, monthly on day 1–31, or a custom RRULE. The custom rule accepts `FREQ`, `INTERVAL`, `COUNT`, `UNTIL`, `BYDAY`, `BYMONTHDAY`, `BYMONTH` and `BYSETPOS`; `COUNT` and `UNTIL` cannot be used together. Enter one local date and time per line in **Excluded dates** or **Additional dates**. Saving a published event immediately replaces its occurrence rows; REST writes do the same. Draft, pending and private posts have no occurrence rows.

Under **Events → All Events**, use the Parish, Next date, Recurring, Featured and event status filters together to find a post; the list also shows these columns. Next date is the next stored occurrence from now, not the series' original start. Open an event to change its content, event types, parish, venue, schedule, recurrence, featured checkbox, status and private contact details. The featured checkbox is an explicit editor choice, including when left unchecked: later parser suggestions cannot replace it. The offline parser only suggests Featured for once-off conference, pilgrimage, jubilee or ordination notices; confirmation and approval remain required before any new event is published.

Occurrences use the inclusive site-local date window from today through the same date one year later. A leap-day window anniversary ends on February 28; a yearly February 29 event has no instance in non-leap years. UNTIL includes its boundary. DTSTART is retained and counts as the first RRULE occurrence even if it does not match its filters. COUNT is applied before exclusions; additional dates do not consume COUNT and can be later than UNTIL; excluded dates remove matching RRULE or additional-date starts. Negative BYDAY ordinals count backward from the end of the month or year: `-1SU` is the last Sunday and `-1FR` the last Friday. A missing fifth weekday in a month is skipped, not moved into the next month. These are provisional, reversible expansion defaults. The daily **Occurrence expansion** job refreshes the window in bounded batches and resumes from a saved checkpoint; use **Parish Intake → Scheduled jobs → Run now** to retry it manually.

The status flag is separate from WordPress's Draft/Published post status: it records Scheduled, Cancelled or Postponed. Publishing an event makes the post public; changing it away from Published or deleting it removes its occurrence rows. Cancelled occurrences remain stored and are marked cancelled; postponed occurrences remain stored and are not marked cancelled, while the event's Postponed status remains available for display. If occurrence rebuilding fails, the previous rows are preserved; the REST save reports an error, or the event editor shows an admin notice with a retry/contact instruction. A failed REST create has still saved the event and its error includes the event ID; update that saved event instead of repeating the create request. Contact name, email and phone are private event metadata, available only to users who can edit the event and never exposed by the public REST API. The starter event types (Social, Spiritual, Formation, Liturgy/Mass, Youth, Outreach, Fundraising, Meeting, Pilgrimage and Other) are **provisional**. Administrators and Editors can manage terms under **Events → Event Types**; event editors can assign existing terms. Edit a type's **Classification keywords** there, one word or phrase per line (up to 25 phrases, at most 100 bytes each and 3 KB total). A blank list disables automatic matching for that type; new custom types can have keywords too. The next parsed message uses the edited list without a deployment. The parser compares whole words/phrases in each event's cleaned title and body, weights title matches twice, and chooses a unique highest-scoring type. Ties and no match use Other with low *type* confidence (0.2); general parser confidence remains independent. Keyword matches are not copied into public event descriptions or diagnostic notes. Review the proposed type before approval: automatic types are assigned to new events, but subsequent automatically typed updates do not replace a type already chosen on the event. If several types are assigned, the occurrence row stores the lowest term ID for index compatibility; public listing filters match any assigned type.

### Undoing a change

Whoever is notified about a change to an event is emailed a **change notice**
showing the field-by-field before and after, so they can see exactly what
changed without opening anything. The same notice offers two ways to put it
back.

**Revert** undoes one change and restores the details the event had
immediately before it: title, description, dates and times, venue, parish,
recurrence, featured image and event type. Occurrences are rebuilt and the
public listing is refreshed before the revert is recorded. The link works once
and expires like the other mailed links, and the recipient's approval rights
are checked again at the moment they press it, not when the mail was sent —
someone moved to another deanery keeps the right to act on their old parish
only if they still hold it, and not otherwise. Nothing is restored if a later
change has already amended the event, because a link minted against one change
must not act on an event that has since moved on; the notice then says the
change is no longer the current one. The same goes for an edit made by hand in
wp-admin after the change (including attaching or removing a poster): revert
compares the event with the state the change left and, if they differ, refuses
and names the fields that differ, so the later edit is never thrown away.
Edit the event directly in that case. If the event has been unpublished in the
meantime, revert is refused as well.

A revert also keeps the candidates consistent with the event: the candidate
whose change was undone stops being listed as published (it is marked
superseded, as it no longer describes the live event), and the earlier candidate
the event is restored to is published again, so a later repeat of the notice
still matches this event instead of creating a duplicate.

**Unpublish** takes a published event off the public events page and out of
the calendar feed without deleting it. The stored occurrences stay, marked
cancelled, so the history stays readable. The parish contact is told, because
an event disappearing from the calendar is something they will notice.

Both actions add their own row to the trail, so the history reads forwards and
nothing is erased. To undo an unpublish, edit the event back to Published in
the ordinary way and rebuild its occurrences; unpublish itself has no mailed
undo link.

Every revert and unpublish appears in the **Audit log** with the acting
address, whether it succeeded or was refused, and which event it concerned.

### Change history on an event

An event's edit screen carries an **Event change history** box listing the 25
most recent changes to that event, newest first, with who made each one, when,
and what changed. It is there to answer "how did this event get like this?";
it is deliberately read-only, because undoing a change is done through the
permissioned emailed links above rather than from a screen where anyone with
edit access could undo anyone's work without a token or an audit trail. If you
can see the box, you can also see the changes themselves; the box appears only
for someone allowed to edit that event.

### Public event listing

Visitors can subscribe to the public calendar at `https://<site>/?adct_ics=1`, or to one parish with `&parish=<parish ID>` or one event type with `&type=<event type ID or slug>` (both may be combined). The feed uses Africa/Johannesburg time, a rolling year of published events, recurrence rules and cancellations. To keep shared hosting safe, a feed with more than 500 distinct events returns a temporary error rather than an incomplete calendar; use a parish or type feed. The public events listing now shows a **Subscribe** block directly under the result count, so visitors do not have to know the URL. It offers each feed twice: a normal link you can copy or bookmark, and an **Add to calendar app** link that uses the `webcal:` scheme. On an unfiltered or parish-filtered listing the block links to the whole matching calendar; when the visitor has ticked event types it links to one calendar per selected type instead of the full feed, so a subscription always matches what is on screen. The filter, sort and pagination links deliberately drop the subscribe parameter, so using them never cancels or disturbs a subscription you set up in another tab.

Insert the **Upcoming events** block in the block editor, or put `[adct_events]` in a page. The optional shortcode attribute `period="week"` or `period="month"` selects a preset; the default lists the next year. Visitors can choose This week, This month or a custom **From / Through** date range, select several types (Ctrl/Command-click), and select a parish and/or deanery. Submit **Apply filters**; this works without JavaScript. With JavaScript, the same public listing refreshes without reloading via the read-only `GET /wp-json/adct-parish-intake/v1/events` endpoint. Dates are ISO `YYYY-MM-DD` in the URL; ranges must intersect today through one year from today, and requests are limited to 20 events per page and 100 pages (2,000 entries). At the cap, a notice asks visitors to narrow their dates if more events remain. The URL uses `adct_types[]`, `adct_parish`, `adct_deanery` and date/page parameters, so bookmarked filters and next/previous page links keep the selection, including sites using plain `?page_id=` or `?p=` permalinks. All chosen types match any assigned event type; parish and deanery together require both to match. The listing and its REST response only display published event posts and public title/date/location/type/recurrence/featured/status fields; they never include contact details or source emails. Place the block or shortcode on a page with an appropriate permalink and link to that page from the site's navigation when ready; the existing Google Calendar embed remains unchanged until separately replaced.

Featured cards have a distinct highlight; recurring cards show their repeat pattern and next visible date. The optional **Show only the next date of each recurring event** checkbox collapses a series to its first occurrence within the selected date range. The optional **Show featured events first** checkbox pins featured occurrences ahead of routine ones on every page. Both options work with or without JavaScript, survive pagination, and are encoded as `adct_collapse=1` and `adct_pin=1` in shareable URLs. Without these options, the listing remains chronological with every occurrence visible.

### Find events near you

Visitors can put the events in order of how far away they are, in two ways. They press **Use my location** and their browser asks whether to share their position — nothing happens until they press that button themselves, and the browser's own wording is shown. Or they type a suburb into the box underneath and pick it from the list. People who would rather not share their location, or who open the page on a browser or phone that cannot, use the suburb box in exactly the same way and get exactly the same result.

Once a near-me sort is on, each event card says how far away it is, for example "3,2 km away", and the listing says what it is measuring from — either the place the visitor shared, or the suburb they typed. **Show all events by date instead** puts the usual date order back. There is also a **Within** dropdown to narrow the search to 5, 10, 25, 50 or 100 km, which really does hide anything further away rather than just pushing it down the page.

We take this seriously because a person's location is private information under POPIA. What the site does with it is deliberately short: the visitor's choice is kept in the address of the page they are looking at, and nowhere else. It is not written down, not emailed to anybody, and not sent to any outside service. Closing the tab loses it. Sharing the page you are looking at also shares your suburb or location, so staff should send the plain events page link rather than a link copied while a near-me sort is active.

No setup is needed. There is nothing for you to switch on and no coordinates for visitors to enter. It only works for parishes and venues that already have a latitude and longitude saved on **Parish Intake → Parishes**, so events from a place without coordinates simply do not appear in a distance sort rather than appearing as "very far away". If you want your parish's events to show up when people sort by distance, fill in its coordinates on the parish form; **Parish Intake → Parishes** explains how to copy them from the map helper.

## Manage deaneries and approvers

An Administrator or Intake manager with the `adct_pi_manage_directory` capability can open **Parish Intake → Deaneries**. Add, edit or deactivate a deanery; its dean, vice-dean and secretary names are display-only and do not grant approval access. The seeded deanery CSV can still be imported from **Parish Intake → Parishes**; it imports no approver accounts or email addresses.

Edit a deanery to assign several approvers. Select an existing WordPress user or create a new account, then set the approval email, label, per-item or daily-digest notifications, reminders and active status. The approval email is separate from the WordPress account email. A newly created account receives a random password and **no WordPress new-user notification or other email**. Existing users keep their other WordPress roles when `deanery_approver` is added. Deactivating an assignment preserves its row; the role is removed only when that user has no other active deanery assignments.

The per-item/daily-digest field here is a **starting value, not the only way it can be set**. A deanery approver can now change it themselves, from a **Change how often we email you** link in their own per-item approval email &mdash; see [Approvers choose their own email frequency](#approvers-choose-their-own-email-frequency). Leave this field alone when you have no reason to; setting it here is still how you set a digest for a dean who will never open the mail, and the only way to set different modes for different deaneries. Setting it here for someone who will use the link themselves is harmless: whichever they choose last wins.

A parish in an inactive deanery, a parish with no deanery, or a parish whose deanery has no active approver is clearly marked **Reviewers only**. Its events remain reviewable by archdiocese reviewers; they never wait for a dean to be set up.

After a submitter confirms, run **Parish Intake → Scheduled jobs → Queue approver decisions and digests** if you need to send notices before the next scheduled run. Each eligible deanery approver and reviewer receives at most one grouped email of up to 20 events per run; a reviewer can switch between grouped notices and a daily digest on their WordPress profile, while deanery assignments set that preference for deans. A digest is sent at most once per local day; new items after it was queued wait for the next day. Links show the preview on GET, and only pressing the POST button records a decision. The first approver wins; later visitors see who decided and when. The Edit link lets an approver correct title, date, time and description without publishing; parish or venue corrections and ambiguous matches need manual attention. Rejection may include a short reason for the submitter. The submitter gets a queued live link after successful publication. All mail passes through the same capped outbound queue without attachments.

## Deans approve without wp-admin

A deanery approver can work from a public page instead of `wp-admin`. Create one page, insert the **Approval queue** block, or put `[adct_approval_queue]` in the page content. Put `[adct_approval_queue_login]` on the same or a separate page: it shows the sign-in form for anyone not yet signed in. Neither needs a page template, a menu item or a capability; whoever holds the page can reach the page.

A signed-out visitor sees only the sign-in form. There is no password and no account to create. The visitor enters their own email address and the plugin sends a sign-in link. The link works once, expires after **30 minutes**, and a GET only shows a confirmation page &mdash; signing in happens when the visitor presses the button on that page, so a link scanner that follows mail links cannot sign anyone in. Only an account whose roles are Deanery approver and/or Parish contact, and nothing else, with no capability granted to the account itself (as role-editor plugins can), can sign in by link. Archdiocese staff &mdash; anyone who can edit posts, manage options, review intake, manage settings or manage the directory &mdash; must sign in with their password (and two-factor authentication), and a link is neither sent to them nor honoured if one exists. Every request gets the same neutral "if that address belongs to a deanery approver or a parish contact" answer whether or not the account exists, so the form cannot be used to test for accounts. One device (IP address) can request 20 links an hour, and one address one link per clock minute; a request refused for the device does not count against the address. An IPv6 device counts as its whole /64 network. All sign-in links together are limited to 40 an hour, so a flood of requests can never use up the outbound mail allowance that confirmations and approval notices share; in that rare case the page asks the visitor to try again in a few minutes.

The device limit reads `REMOTE_ADDR`. If the site sits behind a reverse proxy or CDN, every visitor then looks like the proxy and shares one limit. Name the proxy's addresses in `wp-config.php` so the plugin reads the visitor's address from `X-Forwarded-For` instead, and only when the request came from one of them:

```php
define('ADCT_PI_TRUSTED_PROXIES', '10.0.0.0/8, 203.0.113.7');
```

The value is a comma-separated list of IP addresses or CIDR ranges (IPv4 or IPv6). Leave it undefined when visitors connect directly; never list a range you do not control, or anyone in it could choose the address they are limited under.

Once signed in, a dean sees only the candidates, decisions and changes belonging to the parishes in their own active deaneries. A dean of another deanery sees none of them: the list query, the item lookup and the approve, reject, save and revert actions each re-resolve that scope at the moment of use, so removing a dean from a deanery, deactivating their assignment, deactivating the deanery or suspending the account takes effect immediately, including on a page they had already left open. An archdiocese reviewer with `adct_pi_review` sees every deanery as well.

The queue offers the same actions as the admin Review queue: approve, reject, and correct title, date, time and description before publishing. Selecting up to 25 items approves or rejects them together. **Recent changes** lists changes to the dean's own events, and each row has an **Ask to revert** button rather than a revert link: pressing it never changes an event: it emails you a single-use confirmation link (valid 14 days, one request a day per change), and you revert from that link. The page says the email is on its way only when it was queued, and says so if it could not be. Every action is re-checked on submit, and every request carries a nonce that is refused if it does not match.

Parish contacts' sign-in sessions last **365 days**, so a parish office is not asked for a link every week. Deanery approvers' sessions last **30 days**, because a dean decides for other parishes too; an account with both roles gets the shorter one (ADR 0028). Administrators and Editors keep the WordPress default, even if they are also given a portal role or an extra capability: the long sessions are only for accounts that hold nothing but the portal roles. A technical operator can change them in `wp-config.php`: `ADCT_PI_AUTH_COOKIE_LIFETIME_DAYS` for parish contacts and `ADCT_PI_APPROVER_COOKIE_LIFETIME_DAYS` for deanery approvers, each a whole number of days of 1 or more. If one is absent its default stands, and a value that is not a number, or fewer than 1 day, is written to the PHP error log and ignored in favour of the default. There is no upper limit in the code, so set a sensible figure yourself — a very large one leaves a signed-in person signed in indefinitely:

```php
define('ADCT_PI_AUTH_COOKIE_LIFETIME_DAYS', 365);
define('ADCT_PI_APPROVER_COOKIE_LIFETIME_DAYS', 30);
```

Every sign-in link mail passes through the same capped outbound queue as all other plugin mail, and no details of the queue are shown on the public pages.

## Parish contacts manage their events (My events)

Create one page and insert the **My parish events** block, or put `[adct_my_events]` in the page content. A signed-out visitor sees the same sign-in form as the approval queue; the sign-in mail for a parish contact is titled "Your sign-in link for My events".

To give a parish office access, open the parish in **Parish Intake → Parishes**, find the contact in the **Contacts** section, and press **Invite to My events** in its **My events** column. The address must be **verified** first. The invitation:

- creates a WordPress account with only the **Parish contact** role (or adds that role to an existing deanery approver's account), with no WordPress welcome email;
- links every parish where that address is a contact to the account;
- emails a sign-in link titled "You are invited to My events". It works once and lasts **72 hours**; after that the contact asks for a new link on the My events page.

A contact can add one **poster** (JPG, PNG or WebP, up to 15 MB or the server's own upload limit if that is lower) to a new event. It stays private until the event is approved, then goes live with it ([ADR 0037](decisions/0037-posters-uploaded-on-my-events.md)). To take a poster off again, open the event in **Events** and press **Remove** beside it under the source material; approving again does not put it back. If an approved event shows no poster, publish it from the same box. Emailed attachments are never published automatically.

An address that already belongs to a staff account (an editor, a reviewer, an administrator) cannot be invited; use another address for My events. **Send a new invitation** sends a fresh link to an existing account.

Changing a contact's address in the Contacts table also unlinks that row from the previous person's My events account, so they lose the parish at once; invite the new address if it should have My events. **Log out everywhere** (same column) ends every session of the contact's account on every device and cancels their unused sign-in links. Use it when a phone or laptop is lost or a person leaves the parish office; block or remove the address as well if they should not sign in again. It only ever acts on a My events account, never on a staff account. Both buttons are recorded in the parish's Activity tab.

A parish contact's parishes belong to the account that **Invite to My events** linked, not to whoever holds a matching email. A user created by hand with the **Parish contact** role has **no parishes** until a staff member presses **Invite to My events** for the address (the invitation links the existing account). A My events account cannot change its own email address, in the profile screen or otherwise: the old address is kept. To change it, an administrator edits the account, and then **Invite to My events** is pressed again for the new address.

On the page the contact sees their parishes' published events from the last 30 days onwards, and their submissions still waiting for approval or confirmation. They can:

- **Submit a new event** with the same form a reviewer uses to correct an event (no Featured or Status fields).
- **Edit** a published event. The change goes live at once ([ADR 0036](decisions/0036-verified-contacts-publish-changes-directly.md)). The parish's approvers get a change notice with **Revert** and **Unpublish** links.
- **Cancel** a published event. The event shows as cancelled on the events page and in calendars at once, with the same notice to the approvers.
- **Duplicate** an event, which opens the submit form filled in from it.

Every submission is recorded as the contact's own confirmation (in the audit log and on the candidate), so it skips the emailed preview. A new event goes straight to the approval queue and is not published without approval. If publishing a change fails, it stays in the queue for a reviewer to retry. An event can have only one change waiting at a time, and each account can send 10 submissions an hour. Every request re-checks that the account is a parish contact of that event's parish.

## Add or change a parish

An Administrator or Intake manager with the `adct_pi_manage_directory` capability can open **Parish Intake → Parishes**. The list searches name, slug, area and suburb, and can be filtered by kind, deanery and status. Use **Add parish** or select a parish name to edit it. The form includes its deanery and parent parish, address, coordinates, website, phone, expected cadence, reminders, status and notes. Expected cadence and reminders are explained under [Follow up quiet parishes](#follow-up-quiet-parishes).

The map helper opens OpenStreetMap at saved coordinates, or searches the saved address in Google Maps when coordinates are blank. Copy the latitude and longitude from the map into the form; geocoding is not automatic.

To change several assignments at once, select parish rows on the current list page, choose a deanery (or **No deanery**) and select **Assign to selected parishes**. The list and each parish edit screen show **Reviewers only** whenever no active deanery approver can receive the item.

### Manage parish venues

On a parish's edit screen, open the **Venues** tab to add, edit or deactivate a church, hall or other named place. Each venue has a name, optional aliases (one per line or comma-separated), address, suburb and optional latitude/longitude. Coordinates are range-checked. Mark one active venue as the default; selecting it clears the default flag from the parish's other venues. Deactivating the default promotes another active venue, and the final active venue cannot be deactivated.

Venues generated by an import are **provisional**. Check their names, addresses and coordinates before relying on them for event locations. Parish and venue coordinates are entered manually; the plugin does not geocode addresses.

### Import parishes

1. If the directory has no deaneries yet, upload `deaneries.csv` first using **Import deaneries**. Its columns are `slug`, `name`, `dean`, `vice_dean` and `secretary`; the names are display-only and do not assign approvers.
2. Upload a parish CSV using **Import parishes**. The seed file `data/seed/parishes.csv` is accepted as-is. For private files, download the template first. Its columns are `slug`, `name`, `area`, `church`, `kind`, `is_mother_parish`, `parent_slug`, `deanery_slug`, `address`, `office_email`, `latitude`, `longitude`, `suburb`, `website`, `phone`, `expected_cadence_days`, `reminders_enabled`, `status` and `notes`.
3. Review the preview. Each row is marked **Create**, **Update**, **Unchanged** or **Error**. Rows match existing parishes by slug; re-importing updates matching records and never deletes a parish. Parent references resolve even if the parent row appears later in the CSV.
4. If any row has an error, no rows are imported. Fix the CSV and upload it again. Common errors include a missing name or slug, an unsupported kind, coordinates outside latitude `-90..90` or longitude `-180..180`, an unknown deanery or parent slug, a slug repeated in the file, or an invalid office email. Import the deaneries before using their slugs; a blank deanery or parent slug is allowed.
5. Select **Confirm import** only after the preview is correct. The uploaded content and parsed preview are held in a user-bound admin transient for 15 minutes; the plugin does not save the uploaded file to its own filesystem.
6. After a parish import, each parish with no venue receives a provisional default named from its `church` value, or its parish name when `church` is blank. Each outstation or mass centre with a `parent_slug` also creates one venue on its parent parish, with the child parish's name as an alias. The child parish row is unchanged, and re-imports do not duplicate linked venues. On existing installations, use **Set up venue records → Create missing venue records** on the Parishes page; it is safe to repeat.

The parish directory stores known parent relationships through `parent_slug`/`parent_parish_id`; it does not store the seed's separate `is_mother_parish` flag. That column is accepted for seed-file compatibility, but an export leaves it blank when no parent relationship is recorded.

An `office_email` in the CSV is added as a verified parish contact with a verification timestamp if the address has no existing links. If that address is already linked, its current trust is retained and shared with the new parish link. Existing contact details are left untouched. Use the import to add new official office addresses; contact management is available on each parish's edit screen and on the Senders screen.

For a parish with no official source, the import also registers that office email as its official `email` source. Re-importing is safe: it does not duplicate the source or replace a different official source. This source seeding is provisional.

**Export parishes CSV** downloads the current directory using the template's columns. **Download CSV template** provides the same header with no data rows. The export includes a verified office email when one is available; it does not include unknown, pending or blocked contacts. To protect spreadsheet users, cells beginning with `=`, `+`, `-`, `@`, a tab or a carriage return are prefixed with a single quote, except a value in the phone column that matches a phone-number pattern (for example, `+27 00 000 0000`). The importer removes that export-added prefix so an exported file can be imported again. Keep private contact details out of the public repository.

### Manage parish contacts and senders

1. Open **Parish Intake → Parishes**, select a parish, and use the **Contacts** section on its edit screen to add, edit or remove an email link. Each parish link can have its own display name, role label and reminder setting. Adding the same address to the same parish again updates that link rather than creating a duplicate.
2. Open **Parish Intake → Senders** to search by email address or contact name, filter by trust, see all linked parishes, and link an address to another parish. Trust is shared by the address across all of its parish links.
3. Use **Verify address** only after checking the contact with the parish. Verification fills in the sender's linked parish information and permits immediate changes to already-published events; every new event still needs approval by a dean or archdiocese reviewer.
4. **Block address** stops intake for that email address across every linked parish. An administrator can use **Unblock address** to return it to `unknown`; verify it again before treating it as trusted. A blocked address cannot lose its final parish link until an administrator explicitly unblocks it, so removing one of several links does not change trust for the remaining links.
5. **Invite to My events** and **Log out everywhere**, in the **My events** column, give a verified contact a My events account or end its sessions. See [Parish contacts manage their events](#parish-contacts-manage-their-events-my-events).
6. Learned senders listed under **Pending senders** start with reminders switched **off**, and **Confirm sender** leaves them off. That is deliberate: a learned address has not agreed to receive reminders, so the plugin never opts it in on its own. Turn reminders on deliberately by editing the contact on **Parish Intake → Parishes** and ticking **Receives reminders**; that checkbox is the only opt-in. It starts unticked when you add a contact too, so adding someone does not sign them up for reminders or "found on" emails. Before you switch on **Send parish reminders**, check which contacts have the box ticked.

### Manage sources

An Administrator or Intake manager with `adct_pi_manage_directory` can open **Parish Intake → Sources** to see sources across the archdiocese. Filter by parish (including archdiocese-wide), type, role or status, and review the last check, last success, last item, consecutive failures and last error. Use **Add archdiocese-wide source** to create or edit a source that is not tied to a parish. Parish-bound sources are edited from that parish's **Sources** tab; the global list links back to the parish tab.

On a parish's Sources tab, add or edit a source and select its type, identifier, role, status and polling interval. Email identifiers are normalized to lowercase; ICS, PDF and RSS identifiers must be `https://` addresses when you add or change them (an older `http://` source still shows, can be paused or edited, and its polls fail with "Only https addresses are fetched"); Facebook Page and web-page identifiers must be HTTP(S) URLs; forwarded-WhatsApp and manual sources use a short label. A parish can have no official source, but it can have at most one: selecting another as **Official** demotes the previous one to **Monitored** in the same transaction. Archdiocese-wide sources can have multiple Official entries without a uniqueness limit (provisional).

Pollable sources default to 1,440 minutes (24 hours) and cannot be set below 10 minutes; both values are provisional. A mailbox you add under **Mailboxes** starts at 10 minutes instead, so parish email is read soon; saving it again never changes its interval, and an email source that already existed keeps the interval it had. To see or change it, edit the mailbox's email source here. The interval is only when a mailbox *may* be read again: it is read by the first scheduled run after that, so without frequent triggers a 10-minute mailbox can still wait up to two hours ([Keep scheduled jobs running](#keep-scheduled-jobs-running)), and a mailbox set to 24 hours waits a day however often the jobs run. Manual sources are not polled and have no poll interval. Health fields are read-only. The mailbox job is scheduled every 10 minutes but opens IMAP only when an active source's `last_checked_at` is absent or its configured interval has elapsed; the interval is measured from `last_checked_at`. An incomplete UID scan resumes promptly on the next run instead of waiting for the full interval. After a failed poll, a provisional retry backoff starts at 10 minutes, doubles with each consecutive failure and is capped at 6 hours; it is also measured from `last_checked_at` and takes precedence over the source interval. The mailbox poller marks an active email source **Unreliable** after five consecutive failures (provisional); **Paused** and **Disabled** sources are not changed by failures. Only active email sources with active mailbox settings and a configured password are polled. An Unreliable source is not polled again until an operator investigates the connection and changes its status back to **Active**. A successful poll clears the failure count and last error. Last errors are technical diagnostics only; do not put message contents or personal information in them.

### Calendar (ICS) and PDF sources

Calendar, PDF and web feed sources are read by the **Poll calendar, PDF and web feed sources** job ([ADR 0031](decisions/0031-calendar-and-pdf-sources.md)). It runs every 10 minutes and fetches a source when its poll interval (default 24 hours) has passed since its last check. Paused and Disabled sources are skipped. Nothing from these sources is published by itself: every new event goes to the review queue and the usual approver emails, marked **From calendar source #…** or **Read from PDF source #…; nobody has confirmed it**.

- **Add the archdiocese's Google Calendar** with **Add archdiocese-wide source**, type **ICS**. Use its address in iCal format: in Google Calendar, open the calendar's **Settings and sharing → Integrate calendar → Public address in iCal format** (or the secret address). Change a `webcal://` link to `https://`. A parish's own calendar goes on that parish's **Sources** tab, so its events are filed under the parish.
- **Calendar events are kept in step.** Each event is followed by its UID. A new event is queued for review. When the calendar changes an event, the pending item is updated in place, or, once it is published, a change to the published event is queued for review. When the calendar cancels or removes an event that is published and still ahead, a cancellation is queued for review. A repeating event keeps its repeat rule. If the events page cannot store the rule (for example "every 12 hours"), its dates for 120 days from the 1st of the month are listed instead, with a note to check them; they refresh monthly. A rule built from unusual parts (day of the year, week number or hour lists) is not read at all, because such rules can make the calendar reader run for ever; enter that event by hand. A cancellation is queued only until the event is over (an all-day event is over at the end of its last day, so one deleted on its own day is still cancelled): for a repeating event with no end date, that is always, so reject the cancellation if the series really had finished ([ADR 0034](decisions/0034-bounded-calendar-feeds.md)). Times follow the calendar's time zone, and times without one are read as Johannesburg time.
- **A calendar that suddenly lists no events** is treated as broken: the poll fails and nothing is cancelled.
- **PDF sources** suit a parish that publishes a monthly programme at a fixed `https://` address. When the file changes, its text is read and parsed like an emailed bulletin, and the events go to the review queue. Pending items from the previous version are withdrawn. Events already published, approved or rejected from an earlier version (same title, date and time) are not asked about again. A changed event shows up as a new one, so reject or edit the old one by hand. A scanned PDF with no text, or a file with no events, is recorded as a failure.
- **Limits.** Only `https://` addresses are fetched, never private, local, link-local or carrier-internal network addresses. Every address the name resolves to is checked, IPv6 included, and the connection is held to the address that was checked ([ADR 0035](decisions/0035-outbound-fetch-address-checks.md)). There are at most 3 redirects, a 15-second timeout, and at most 2 MB for a calendar or 15 MB for a PDF. Unchanged files are skipped (the server's ETag or Last-Modified, or the same file contents). Each run handles sources for at most about 30 seconds and carries on in the next run. A calendar that takes more than 20 seconds to read fails with "The calendar took too long to read". If the server stops a run in the middle of a source, that source shows "The last poll of this source did not finish" and is tried again after its interval; the other sources carry on.
- **Failures** are recorded on the source (last error and failures in a row), shown on **Health**, and alerted after 3 in a row like a mailbox. After 5 in a row the source is marked **Unreliable**. Unlike a mailbox it is still tried, so its events keep coming once the address works again; set it back to **Active** once you have checked it.
- **Trusted.** An administrator with settings access may tick **Trusted** on a parish's own calendar or PDF source (it has no effect on web feeds). Changes and cancellations from a trusted parish calendar to events it created are then put to the site's publication rule for verified contacts ([ADR 0023](decisions/0023-injected-publication-authority-policy.md)), which publishes them without review ([ADR 0036](decisions/0036-verified-contacts-publish-changes-directly.md)); the approvers get a change notice. New events are always reviewed. Changing a trusted source's address without settings access clears **Trusted**, and each change of trust is in the audit log as **Source trust changed**.

### Web feed (RSS) sources: "found on X, publish?"

A parish website's RSS or Atom feed can be watched for events ([ADR 0033](decisions/0033-web-feed-sources-and-found-on-confirmation.md), design in [Phase 3 channels](phase-3-channels.md)). Add it on the parish's **Sources** tab, type **RSS**, with the feed's `https://` address (WordPress sites: the site address followed by `/feed/`). The same job, limits (2 MB, 15 seconds, no private addresses), conditional GET and failure handling as calendar sources apply.

- **What is read.** New posts, oldest first, at most 10 per poll; the rest follow on the next poll. Posts older than 30 days are ignored, and so are posts in which the parser finds no date still ahead (most news).
- **The parish is asked first.** Each event found becomes a draft (review tab **Awaiting submitter**), and the parish's most recently heard-from verified contact with **Receives reminders** ticked gets one email per poll: **Found on (site): publish it?**, with **Yes, publish** and **No** per event (low priority in the outbound queue). Yes moves the event to the approval queue marked *the parish confirmed it*; it is never an approval. No rejects it. Unanswered events expire after 14 days, when their links do.
- **Nobody to ask.** With no such contact, or for an archdiocese-wide feed, or when the email could not be queued, events go straight to the approval queue marked *nobody has confirmed it*.
- **Duplicates are linked.** An event the parish already has queued or published from any source (email, My events, calendar, PDF, another website) is not queued again; the existing record's history shows **Web feed item linked to an existing event**. A possible change or an uncertain repeat is queued with a note, as for email.
- **Facebook and WhatsApp** source types can be recorded but are **not configured**: they are never polled, and the reasons and the steps to set them up are in [Phase 3 channels](phase-3-channels.md). Forwarded WhatsApp messages arrive by email as usual.

## Follow up quiet parishes

Every parish is expected to send news every so often: its **Expected cadence** on the parish's edit screen. Leave it blank to use the site default (30 days, under **Parish Intake → Settings → Parish reminders**), or enter `0` for a parish you do not want monitored. Inactive parishes are never monitored.

A parish is **heard from** when an email from one of its linked contacts is processed (an auto-reply does not count), or when a contact submits, changes or cancels an event on My events. The Contacts table shows **Last heard from** for each address. An email from an address that is not linked to the parish, or from a learned (pending) or blocked sender, does not count: link the address first. A parish that has never been heard from counts from the day it was added.

**Parish Intake → Overdue parishes** (`adct_pi_manage_directory`) lists the parishes we have not heard from within their cadence, most overdue first. Select a column heading to sort by it. Each row shows the deanery, cadence, last heard from, days overdue, whether reminders can go out, the last reminder, and the latest follow-up with its outcome. **Export CSV** downloads the same rows in the same order; cells that a spreadsheet could run as a formula are prefixed with a quote. Select a parish name to open its **Follow-ups** tab.

The **Follow-ups** tab on a parish's edit screen shows where the parish stands and every reminder and follow-up logged for it, newest first. After phoning, visiting or emailing a parish yourself, use **Record a follow-up**: choose how (email, phone call, visit, other), the outcome (spoke to the parish, left a message, no answer, events promised, no events planned, contact details changed, other) and an optional note. The note is for staff and is never shown to the parish. Entries cannot be edited or deleted, and each is recorded in the audit log as **Parish follow-up recorded**.

### Reminder emails to overdue parishes

Reminder emails are **off** until you tick **Send parish reminders** under **Parish Intake → Settings → Parish reminders**. When on, the daily **Remind overdue parishes** job emails "Any events coming up at …?" to the contacts of each overdue parish who have **Receives reminders** ticked (at most five addresses). A parish is skipped when its own **Email this parish's opted-in contacts** box is unticked. The email asks the parish to send its notices as usual, or to use My events; it has no links.

- A parish gets **at most one reminder per cadence period**, and never two closer together than **Minimum gap between reminders** (default 14 days). A weekly parish is therefore reminded at most every 14 days.
- Reminders are low priority in the outbound queue, so sign-in links and confirmations go first under the hourly cap.
- Each reminder appears on the parish's Follow-ups tab as **Reminder email** with outcome **Queued**, or **Nobody to email** when no contact has reminders ticked (the gap still applies, and the report says **Nobody opted in**). It is also in the audit log as **Overdue parish reminded**.
- A reply to a reminder is processed like any other email from the parish.

## Check intake health

Open **Parish Intake → Health** (requires report access). The background jobs table shows the last run, whether cron or a person started it, and the last success. Mailboxes and sources show their last check, last success, last item, consecutive failures and, while failing, the last error; open **Sources** for more detail. The waiting work section shows saved inbound mail waiting to parse, messages currently extracting, and outbound email waiting or permanently failed. Mail waiting on the IMAP server has not been downloaded yet and cannot be counted here.

If a job has not run for **more than 2 hours 15 minutes**, check that WP-Cron is enabled, the xneelo two-hour HTTP backstop is still configured and the optional pinger can reach `wp-cron.php`. See [Keep scheduled jobs running](#keep-scheduled-jobs-running). If a mailbox fails repeatedly, inspect **Parish Intake → Mailboxes**, verify its password/connection and check its source status; an Unreliable source needs an operator to reactivate it after the connection is fixed. If mail accumulates, check the SMTP plugin and the hourly allowance below. If a deanery has no active approver, use **Parish Intake → Deaneries** to assign one; meanwhile archdiocese reviewers can handle its items.

**Check now** requires settings access and runs mailbox polling, parsing and the outbound queue in three batches of at most 25 seconds each, using the normal locks and checkpoints. It can send *queued* mail, so enable outbound Test mode first on non-production sites. The page never runs a job just by being viewed.

**Check now** and **Run now** read an active mailbox even when its interval has not passed; scheduled runs still keep the interval. They do not skip the waiting time after a failed check, and they do not read a mailbox that is switched off or whose source is not **Active**. The result says how many mailboxes were checked and, for each of the others, whether it could not be read, is waiting to try again, was not reached before the run ended, or is switched off. If another run is in progress, it says that no mailbox was checked.

After **3 consecutive failures** of a source or job, or a stalled heartbeat, the plugin queues one alert per incident to the configured administrator email. A recurrence after recovery is limited to **one alert per 24 hours per source/job**. Alerts share the same test-mode rules, queue, priorities and 100-recipient/hour default cap as other plugin mail; they cannot be delivered while the mail sender or cron is stopped, but the dashboard remains visible. Set `ADCT_PI_HEALTH_ALERT_EMAILS` to an array of administrator addresses in `wp-config.php` to override the site's administrator email; never put addresses in the repository. Alerts do not contain source identifiers, error details or message content.

**AI and OCR usage** at the bottom of the page counts the requests the plugin made to the AI provider and to the poster OCR service, for the last 30 days (or 90; use the links beside the heading). **Totals** has one row per service, provider and model, busiest first; **By day** has the same counts for each UTC day, the same day the daily limits use. The columns are: **Requests** (calls actually sent), **Failed** (an error, a bad or oversized answer), **Timed out**, **Provider rate limit** (the provider answered 429 and the plugin backed off), **Daily limit reached** (a call was skipped because the day's limit was used up) and **Skipped while cooling down** (a call was skipped during a back-off after an error). Many failures or timeouts point at the provider or the model; many daily-limit rows mean the limit is too low for the mail volume, or a noisy sender. The counts are what this site asked for, not the provider's bill. Rows are kept for 100 days.

The SMTP warning detects common active SMTP plugins (FluentSMTP, WP Mail SMTP, Post SMTP); activation alone does not prove SMTP is configured. Verify authenticated SMTP and DKIM separately. A warning with no recognised plugin is a prompt to check the site's actual delivery path, not proof that mail has failed.

## Outbound email and hourly cap

All plugin email is stored in `adct_pi_mail_queue` and delivered one recipient at a time through WordPress `wp_mail()`. The site-wide FluentSMTP configuration routes it through xneelo's authenticated SMTP; Parish Intake stores no SMTP credentials. Outbound mail has no BCC recipients or attachments.

The queue sends login links and confirmations first, approver and change notices second, then reminders and digests. It counts successfully sent recipients in the preceding 60 minutes and reserves capacity for active sends so overlapping workers cannot exceed the cap. The default is **100 per hour**, leaving room for the rest of adct.org.za under xneelo's shared 500-recipient limit.

There is no admin setting for the cap yet. A technical operator can set `ADCT_PI_MAIL_HOURLY_CAP` in `wp-config.php` to an integer from `1` to `500`; if it is absent, the cap stays at 100. **Keep 100 unless the site owner has reviewed other site mail volume. A value of 500 can consume the whole shared allowance.** An invalid value is logged and safely falls back to 100.

```php
define('ADCT_PI_MAIL_HOURLY_CAP', 100);
```

Failed deliveries retry with exponential backoff and become terminally failed after five attempts. A thrown delivery exception or interrupted send with unknown outcome conservatively holds its cap reservation for 60 minutes before retrying; in the rare case that SMTP accepted it just before the process stopped, that retry may deliver a duplicate. The status API exposes pending count, oldest pending age, successful sends in the preceding hour and terminal failure count for the health screen, and **Parish Intake → Outbound email** shows Test mode settings and the suppressed-mail log. There is no screen that lists the queue itself row by row, so a delivery that fails terminally has to be diagnosed from the audit log and the error log rather than by reading the queue.

`group_key` is an idempotency key for one fully composed message to one recipient. Repeating the same key and payload does not create another row; changing content under the same recipient/key is an error, not a silent merge or drop. Compose a complete approver digest before enqueueing it, then use a recipient-specific key.

Use **Parish Intake → Outbound email** to enable Test mode before sending mail from an InstaWP, TasteWP or temporary staging site. Test mode is **off by default** for production. When it is on, only the exact addresses and exact domains in the allow-list can receive Parish Intake queue mail. Enter one entry per line: a full email address such as `test-inbox@example.test`, or an exact domain prefixed with `@` such as `@example.test`. A domain does not include subdomains. This setting applies only to Parish Intake's queue and never forwards, rewrites or blocks mail from other WordPress plugins.

The admin banner remains visible while Test mode is on. A message to a non-allow-listed recipient is recorded as **suppressed** and never reaches `wp_mail()`. Messages already queued are checked against the current settings again before delivery, so enabling Test mode or changing the allow-list also protects rows waiting in the queue. A message already recorded as suppressed is not automatically requeued if the allow-list changes; enqueue it again only if it should be sent. An empty allow-list while Test mode is on, or any invalid setting, blocks all Parish Intake queue delivery and displays a clear admin error. The Outbound email screen shows the latest suppressed messages with escaped, bounded subject/body previews; only users with settings access can open it.

### Confirmation preview emails

The **Queue event confirmation previews** job runs every 10 minutes. For each parsed inbound message with draft event candidates, it composes one HTML and plain-text email containing every draft candidate, then enqueues that message through the outbound queue. It addresses a safe sender or a verified, safe Reply-To. The preview uses table-based email markup, highlights uncertain details, and replies with sanitized `In-Reply-To` and `References` headers when the original Message-ID is valid.

The **Manual parser** is diagnostic-only: it saves the test parse in the legacy prototype table, but does not create an inbound-message/candidate record, issue action tokens or enqueue confirmation email. Only the background jobs process stored inbox mail for confirmation.
The Mailboxes screen's **Recent message screening and confirmation** summary shows the latest confirmation outcome without displaying the sender, subject, raw headers or message body:

- **Queued for delivery** means the outbound queue accepted the message; delivery may still be pending.
- **Accepted by the mail transport** means WordPress accepted the send request, not that the email reached the recipient's inbox.
- **Suppressed** includes a safe reason, such as a blocked sender, automated/list message, unsafe address or Test mode. With no existing confirmation queue row, this outcome is terminal for that inbound message and is not retried if the allow-list later changes.
- A terminal queue failure is recorded on the inbound message. A transient error before the outcome is recorded leaves it eligible for the next bounded job run. On retry, the job checks the fixed confirmation key before applying current sender-trust, automation or safe-recipient suppression. If one row has the same recipient and payload, it records that row's persisted status without enqueueing again or issuing tokens, even if those flags changed after the first enqueue.
- A missing, corrupt or oversized stored message header is marked **delivery failed: stored message headers are unavailable**; that message is not sent and the scheduled job continues with later messages. Temporary storage or database errors remain retryable.
- If the recipient is no longer safe or has changed, the payload has changed, or multiple rows use the same inbound key, it is marked **delivery failed: confirmation queue conflict** rather than sent a second time.

The **Edit** link in these preview emails is not active yet. Do not edit the database or assume a suppressed message will be resent; contact the site owner if a confirmation needs recovery. Once the mail problem is fixed, a reviewer can press **Resend confirmation** on the event: the Confirm and Deny links in that email work even though the original preview was suppressed or failed.

#### Replies with changes

Every email the plugin sends carries its own random Message-ID. When a parish replies to a preview (or to a reminder or an updated preview), the reply is not read as a new notice. Instead:

- Only the date, time, end and place are taken from the reply, and only what the reply itself states (quoted text below it is ignored). The preview asks the parish to always include the date, for example `Date: 14/03/2027`, `Time: 18:00`, `Venue: Parish hall`.
- The change goes through the same checks as a reviewer's correction. If the preview listed several events, the reply must repeat the event's title.
- The old links in the earlier preview stop working, and an **updated preview** goes back to whoever replied, saying what changed. A confirmation gets at most 5 updated previews; a reply after that is not applied, the earlier links keep working, and the candidate's history records that the limit was reached. The parish must still press Confirm; a reply never confirms or publishes anything.
- Only the address the preview went to, or a verified contact of the event's parish, can change it this way. A reply from anyone else, an auto-reply, a reply that fails DMARC, or a reply to an event that was already confirmed or denied is processed as an ordinary new email.
- The reply shows in the Inbox as parsed with a note such as "Reply to the confirmation email for message #12: changed event_time on event #34", and the candidate's history has a **Submitter replied with changes** entry.

#### Reminders and expiry for unanswered previews

The hourly **Remind and expire unanswered confirmations** job sends **one** reminder ("Reminder: please confirm your event") when nobody has answered a preview after **3 days**, and **expires** the events after **10 days**. Both periods count from the latest preview, so a reply with changes restarts them; a reviewer's **Resend confirmation** does not. An expired event:

- can no longer be confirmed: every link in its emails stops working;
- appears in the review queue's read-only **Expired** tab for 30 days, with a **Confirmation expired** history entry;
- is never published. The parish sends the notice again if it still wants it.

Change the periods under **Parish Intake → Settings → Unanswered confirmations**: the reminder after 1 to 21 days, expiry after 2 to 28 days, later than the reminder and no more than 14 days after it (the reminder's links last 14 days). A pair that breaks these rules is refused and nothing on the page is saved. Expiry stops at 28 days because sent emails are pruned after 30 days and a Confirm link needs its email.

### Approver emails and daily digests

The **Queue approver decisions and digests** job emails the dean and archdiocese reviewers when a new event needs approval. Each email gives an **Approve**, **Reject** and **Edit** link for each event. Opening a link only shows a confirmation page; nothing is decided by clicking the link in the email itself — the decision is made by submitting that page, so a link scanner that follows mail links cannot approve or reject an event by accident. Links expire after 14 days and can be used once, and the first decision wins.

Approvers who choose **daily digest** rather than **each event** receive one email a day listing everything waiting. Digests are not sent before the digest hour, so an event that arrives at 14:00 is included in that evening's digest rather than being mailed straight away. There is no admin screen for this; a technical operator can change the hour in `wp-config.php` with `ADCT_PI_APPROVAL_DIGEST_HOUR`, an integer from `0` to `23` in `Africa/Johannesburg` time. If it is absent, digests go out from **07:00**. An invalid value is logged and safely falls back to 07:00.

```php
define('ADCT_PI_APPROVAL_DIGEST_HOUR', 7);
```

Choosing **each event** instead of **daily digest** is unaffected by this hour — those approvers are emailed as soon as the job runs.

### Approvers choose their own email frequency

A **deanery approver** can change between per-item notices and the daily digest without an administrator doing it for them. Every per-item approval email carries a **Change how often we email you** link at the top. Following it shows a page with the two choices and their current setting; only pressing **Save my choice** changes anything. The link works once and expires after **7 days**, so a dean who never saw it is unaffected — set the field for them on **Parish Intake → Deaneries** as before.

Archdiocese **reviewers** keep their existing route: they sign in to `wp-admin` and choose on their own WordPress profile, so no link appears in their mail. Nothing about a reviewer's preference changed.

A few things worth knowing as an operator:

- **A GET never changes the setting.** Opening the link shows the page; the save happens only when the button is posted. A mail link scanner cannot switch anyone's notifications.
- **A dean approves for several deaneries changes all of them.** The page says so, and says when their deaneries are currently set differently. If someone genuinely needs different frequencies per deanery, set them on **Parish Intake → Deaneries** and treat the self-service link as a last resort — it will make them all the same again.
- **Entitlement is checked at the moment they save, not when the mail went out.** A dean who has since been moved to no active deanery, had their assignment or account deactivated, had the `deanery_approver` role removed, or had their account email address changed sees a refusal instead of the form, and nothing is written. This is the same rule as every other emailed approval link: holding the link is not authority.
- **The change applies from the next event that needs them.** An event already waiting does not move mail queues around, and nothing already queued is re-sent or withdrawn.
- **Every save is audited.** It writes one `approver_notify_mode_changed` row to the audit log under the **Reports** screen, naming the person, the mode before and after, every deanery affected and how many rows actually changed.

## Configure parser safeguards

An Administrator or Intake manager with settings access can open **Parish Intake → Settings** and edit the non-event section phrases. Enter one heading or leading phrase per line in each category. Matching ignores case and punctuation. A standalone category phrase or a match formatted as a Markdown/underlined, all-caps or colon-terminated heading skips through the next heading, even when that section contains dates or times. A phrase at the start of running text skips only its block when there is no explicit date plus time or event noun. If that event signal is present, the candidate is kept with a text-free `section_keyword_overridden: <category>` note and its confidence is reduced by 0.1 for closer review. Weekly Mass-times tables with weekday/time rows that identify Mass or Service are also skipped automatically.

These safeguards cover Mass times and intentions, sick lists, deceased, anniversaries, raffle winners, collections/finances, banking details and readings. Keep recognizable phrases in each category so these sections stay out of event candidates and AI enrichment. A blank category uses its built-in defaults. Select **Reset section keywords to defaults** to restore all built-in lists; **Save settings** saves the current lists.

To investigate a possible false skip or keyword override, paste the source into **Parish Intake → Manual parser**. The latest outcome reports each skipped block's zero-based `block_index` and category in its `reason`; use the index to find the section in the raw text you supplied. The `section_keyword_overridden` note identifies retained candidates that need a closer look. Skipped text is deliberately absent from the parse outcome. The Mailboxes screen shows recent automated/list flags and structured SPF/DKIM/DMARC summaries, but does not show sender addresses, subjects, raw headers or message bodies. A full viewer for stored inbound messages is not part of the current admin screens.

If an event after a Mass-intentions or prayer list is missed, give the events their own heading (e.g. EVENTS).

## Configure API keys and mailbox passwords

### Connect the events mailbox on xneelo

An Administrator or Intake manager with settings access can open **Parish Intake → Mailboxes** and select **Add mailbox**. For the Archdiocese events mailbox, use:

| Field | Value |
|---|---|
| Label | `Archdiocese events` |
| IMAP host | `<IMAP hostname from xneelo konsoleH>` (placeholder; use the exact server hostname shown for the mailbox, not a custom alias) |
| Port | `993` |
| Encryption | `SSL/TLS` |
| Username / email address | `events@adct.org.za` |
| Inbox folder | `INBOX` |
| Processed folder | `Processed` |
| Maximum message size | `30` MB |

TLS certificate and hostname verification is always on for production connections. If **Test connection** reports a secure-connection or certificate error, follow this instruction: **Use the mail server name shown on the certificate (for xneelo, the server hostname from your hosting control panel) instead of a custom alias.** Do not change the hostname to an unverified alias.

Enter the mailbox password in the write-only field, or use a password constant described below. The Mailboxes screen never shows a saved password. When a password is saved in the database, leave the field blank to keep it; select **Remove saved password** to delete it. Database-stored passwords are not encrypted by this plugin.

Select **Test connection** on the mailbox row to sign in, count unseen messages in the inbox and check that the Processed folder exists. If the folder is missing, select **Create processed folder** in the test result. The check does not download message bodies or start polling. An active mailbox linked to an active email source, with a configured password, is polled by the scheduled `poll_mailboxes` job; open **Parish Intake → Scheduled jobs** and select **Run now** to start a bounded poll immediately, without waiting for the mailbox's interval. Each run stops at 60 seconds or 100 mailbox steps and resumes from the saved UID checkpoint. New messages are stored as raw `.eml` files with eligible attachments, de-duplicated, screened for automated/list signals, then moved to Processed. Declared automation (such as `Auto-Submitted: auto-replied` or a delivery-status report) is distinguished from likely signals (such as list headers, a null `Return-Path` or a no-reply-style address), but both set the no-confirmation flag. SPF/DKIM/DMARC verdicts are saved as structured data. Polling itself does not parse events, publish or modify them, or send email; a separate bounded job processes stored messages.

### Review the inbox and reprocess failures

Users with intake review permission can open **Parish Intake → Inbox**. Filter messages by Received, Extracting, Parsed, Failed or Ignored. The Inbox shows the sender, subject, processing status and a plain-language note, but never the email body or attachments. Oversized messages recorded as `skipped` are included in the Ignored filter and cannot be reprocessed.

A **Parsed** message can still carry a **Parser warning**: an event notice may have followed a private section without its own heading and been skipped. The note gives only a count; check the original email privately and use the normal manual-entry/review workflow if needed. It does not create an event or send confirmation for the skipped notice. Ask the submitter to put an EVENTS heading above event notices. The privacy-first boundary is unchanged pending representative anonymised samples and owner review.

The same warning can appear on an **Ignored** automated or mailing-list message with no candidates. It stays ignored and cannot send confirmation; the warning follows the usual no-event reason when the parser detected a possible missed event. Messages without that warning retain their existing ignored reason.

Fix the reported problem first, then select **Reprocess** beside one failed message or select up to 20 failures and choose **Reprocess selected failed messages**. Only rows still marked Failed are requeued. Reprocessing runs through the normal bounded processing job, reads the same private `.eml` file and updates the same inbound-message record; it does not reconnect to IMAP, change a mailbox checkpoint, replace stored attachments, publish an event or send confirmation email. The job can pause at its 60-second/100-item safety limit; remaining messages stay queued for a later scheduled run. A parsed message's event details remain draft candidates for the usual review workflow. If a DMARC failure was reported, it remains a review flag; reprocessing does not make the sender trusted or publish the candidate.

Admin-triggered reprocessing and Manual parser requests stay local even when AI is enabled; the scheduled cron inbox job uses the optional AI fallback. Review the setting before leaving stored messages for the next scheduled run if message text must remain fully local.

If the same message still fails after you have checked the note, ask the website administrator to check the PHP error log using the message ID. It records the processing step and exception type, not the email content.

### Review authentication summaries

The Mailboxes screen labels authentication verdicts from an unconfigured or unknown authserv-id as **unverified claims**. By default no authserv-id is trusted, so an attacker-supplied `Authentication-Results` header cannot establish a verified pass or make a sender trusted.

`ADCT_PI_TRUSTED_AUTHSERV_IDS` must be a list of ids. A value that is not (for example a plain string) is logged once and ignored, so no authserv-id is trusted; the site keeps running. Only configure `ADCT_PI_TRUSTED_AUTHSERV_IDS` after confirming that the receiving mail server removes or safely rewrites sender-supplied `Authentication-Results` headers before stamping its own result. Use the exact authserv-id assigned by that trusted receiving server; a matching header value on its own is not proof that the server generated it. The default is an empty list:

```php
define('ADCT_PI_TRUSTED_AUTHSERV_IDS', []);
```

If the MTA behavior has been verified, an operator may configure its exact authserv-id (example only):

```php
define('ADCT_PI_TRUSTED_AUTHSERV_IDS', ['mx.example.test']);
```

The screen shows verdicts and their configured trust status, not raw headers or message contents. A reported DMARC fail is visibly flagged for review, and it stops a confirming approver's self-approval for that message. Inbox processing leaves candidates as drafts for review and does not send confirmation or approval email.

Raw mail and accepted attachments are kept in a private uploads subdirectory protected by `.htaccess` deny rules and an `index.php` guard. Attachment storage is provisional: PDF, JPEG, PNG, WebP, HEIC and HEIF files are accepted only when the declared MIME type matches the file signature and the file is no larger than 15 MiB. Other attachments are not stored; their metadata and skip reason appear as a warning on the Mailboxes screen. Messages over the mailbox's configured size limit are recorded as skipped, moved to a `Too large` folder created by the poller, and listed with an administrator-visible warning. A message that cannot be read on 3 polls is recorded the same way and moved to a `Failed` folder; inspect it in the mail client before moving it back to the inbox. A message whose processing stops the server 3 times is marked failed in the Inbox. For processing failures, use the Inbox's stored reason, fix the issue, then reprocess that message there; check Scheduled jobs if the bounded run itself fails.

### Configure retention cleanup

Retention cleanup is **off by default**. On **Parish Intake → Settings**, the raw-data and Processed-folder options are separate switches with separate day limits, and action-token cleanup plus audit-log cleanup have their own off-by-default switches. Enable them only when the parish no longer needs the original `.eml` files, attachment files or mailbox copies for review. When enabled, the daily retention job deletes only data that is past retention and keeps the message/candidate metadata needed for idempotency, failed retries and health checks.

Raw-data retention removes the stored raw message, attachment files and normalized body text after the configured age, but only once the per-message `retention_until` floor written at ingest has also passed, so shortening the setting later does not make existing rows disappear sooner. The underlying message row stays in place, including candidate, audit and attachment metadata for terminal rows. Messages still waiting for review or retry keep their raw file and body text; that includes a candidate waiting for a reviewer's duplicate decision. A poster uploaded on My events follows the same switch and age, once its event has been decided. If one mailbox's Processed-folder cleanup fails (for example its password is missing), it is logged and the other mailboxes are still cleaned. Processed-folder pruning removes only UIDs recorded from successful plugin moves with an exact IMAP `COPYUID` mapping and matching mailbox identity and UIDVALIDITY. Pre-existing or untracked old messages are never deleted; if the server does not provide an exact mapping, that copy remains in the folder. Ownership records are kept across daily runs so a message is still eligible when it ages past the configured limit. Both cleanup modes are irreversible; if you need to keep evidence for audit or reprocessing, leave them disabled or choose a longer retention period. Invalid settings are shown as a warning on the settings page, and cleanup never runs when the configuration is unsafe.

Safe IMAP deletion also requires server UIDPLUS support. If UIDPLUS is unavailable, cleanup fails closed, leaves processed-folder mail in place and records a job error.

**PDF posters.** When a message carries a PDF attachment, the plugin reads its text layer in pure PHP and feeds it to the parser, so a notice sent only as a PDF still produces candidates. It stops at 15 MB, 10 pages or 10 seconds, reads at most 5 PDFs per message, and does not do OCR. One email's PDFs also share a 30 second budget: once that is spent the remaining PDFs are listed as unread for manual entry rather than being opened, so a message can never spend more than half the processing job's time on extraction. A PDF that produces no text — a scan, an oversized file, too many pages, a slow or damaged file — is listed as a **PDF posters that could not be read** warning on the **Parish Intake → Manual parser** screen, with the reason for each. Enter those events by hand; the email around them was still processed, so any event described in the text of the email already appears normally. A *scanned* poster inside a PDF is not read by the optional image OCR described below, which works on image attachments; it still needs manual entry.

**Signature logos.** A small picture, or a wide or smallish one inside the text of the email, is taken for a logo. It is not offered as the poster and not read by OCR. If a real poster was taken for a logo, it is still under the event's attachments, where you can download it or add it as source material. Asking the parish to send the poster as an attachment avoids this.

### Read an image poster with the OCR button

An email that carries only a **photo or image poster** (JPEG, PNG or WebP) has no text for the parser, so it produces no candidate until someone types the event in. Where a stored image is available, the plugin now shows it next to the edit form, on the **Manual parser** screen and on the emailed approval page, with a **Read text from image** button.

Clicking the button runs OCR **in the reviewer's own browser** ([ADR 0018](decisions/0018-client-side-ocr-for-image-posters.md)) and puts the text into the description box. Practical notes for operators:

- **Nothing is stored.** The recognised text stays on the screen; it is never sent back to the site and is never written to the database. Whatever the reviewer saves is the edited text they approved, exactly as if they had typed it. Nothing needs to be purged, and no personal data is captured beyond what the reviewer chooses to save.
- **The first click is slow** (a few seconds to tens of seconds) because the OCR library and its language data are downloaded on demand from jsDelivr. Later clicks reuse the browser's cache. The page sends **no parish content** to that CDN; it does make the request, so jsDelivr sees the reviewer's IP address and timing, which the project owner has judged acceptable. A locked-down or offline workstation may block the request, in which case the button reports the failure and the reviewer types the event as before.
- **It never overwrites typed text** and never approves anything. Reading a poster is optional, and the reviewer still confirms before anything is published.
- **Accuracy is not guaranteed.** OCR misreads names, dates and times, and it can miss text entirely. Treat the result as a first draft: check the details against the poster and the email before approving. If the text comes back empty or looks wrong, ignore it and type the details manually.
- Posters larger than 15 MB, and formats the browser cannot read (HEIC/HEIF photographs from some phones), are not offered. Convert to JPEG and resend if that is the only copy.

#### The settings hidden under “Advanced”

Under the **Read text from image** button there is a small **Advanced** disclosure, folded away so that a reviewer only sees the button. **Open it only when the text comes back obviously wrong** — approving an event should not mean making decisions about how a page is read. Inside are two controls. **You do not need to touch either one**; the defaults behave exactly as described above, and most posters read fine.

- **How is the poster laid out?** If the poster comes back with the lines jumbled, half a line missing, or words running together, the poster's design is being read with the wrong assumption. Pick a different entry and the poster is read again automatically. **Start here when there is text but it is in the wrong order.** Try **Automatic — works for most posters** (the default) first; **Words spread across the page** suits a poster with a few scattered words; **One tall column** suits a tall list; **One block of text** suits a square poster with one paragraph; **A single line** suits a banner; **A single word** and **A single character** suit shop signs and single-word notices.
- **Hide text the reader is unsure of.** This is a slider from 0 to 100, at **0** by default. Moving it up hides every line the OCR engine was less sure about, which is a quick way to strip out noise. It re-draws the text immediately from the reading already in the browser, so it costs nothing and does not re-read the poster. Use it when the result is padded with nonsense; keep it at **0** when you would rather see everything and judge for yourself.

The numbers behind the settings are not a secret, only a detail. Hovering over **Advanced**, over a layout in the list, or over the current layout in the **Advanced** label shows the underlying Tesseract *page segmentation mode* (PSM) — for example the default is **PSM 3**. It is there so that a technically minded reviewer, or somebody reporting a problem, can name the setting they are looking at without guessing. You never need to look it up in order to use the control.

Both controls change only what is on screen. Neither is remembered between page loads, nothing is sent to the site, and the result is still only ever a first draft to check against the poster. Changing the layout makes the browser read the image again, so it takes a moment.

### Read posters automatically in the background (optional)

The button above needs a person. **Poster image OCR** is a separate, optional setting that does the same job inside the background inbox job, so a poster arriving at 18:00 is already read before anyone opens a screen ([ADR 0021](decisions/0021-opt-in-server-side-queue-ocr.md)).

It is **off by default**, and turning it on is a decision to send parish posters to a third party. Read this before ticking the box.

**What leaves this site:** the image attachment itself, and nothing else. It is sent to **OCR.space** at `https://api.ocr.space/parse/image`. The sender's name, email address, subject line, the body text of the email, the Message-ID and every other header **stay on this server** and are never sent with it. The API key travels in a request header, so it is not in the request body. To stop it, untick the box — no poster content leaves the site again from that moment.

**What it does not do.** It cannot approve, publish or send anything. The recognised text is fed to the same local parser as any other email, so the result is scored as evidence and still goes to the ordinary approval step; OCR output is never published on its own.

On **Parish Intake → Settings**, the **Poster image OCR** section has three controls:

- **Read posters automatically** — the opt-in itself.
- **Poster OCR API key** — optional. Without a key the free OCR.space endpoint is used at a lower rate limit. A key is never shown again after saving; the screen shows only that one is saved, and **Remove saved key** deletes it. A key in `wp-config.php` takes precedence, exactly as for the AI provider key.
- **Daily poster OCR limit** — how many posters a day may be read, 20 by default. Once the day's posters are read, the rest are skipped and listed for manual entry until tomorrow. This limit is counted separately from the AI fallback's, so neither consumes the other's budget.

**It never breaks intake.** If the provider is slow, busy, unreachable, has no key configured, returns nothing readable, or the poster is too large or in a format the provider does not accept, that one poster is simply skipped: the email is still processed, anything written in the email text is still parsed, and nothing is lost. Each such poster is listed as a **Posters that could not be read** warning on the **Parish Intake → Manual parser** screen with its reason, so a broken provider is visible rather than silent. At most 3 posters per email are sent, and the whole message shares a 30-second budget, so one bulletin full of posters cannot hold up the job.

Both settings are off by default and independent: turning the AI fallback on does not turn OCR on, and vice versa.

### Configure keys and password constants

AI is **off by default**. On **Parish Intake → Settings**, choose OpenRouter, Groq, local Ollama or a custom OpenAI-compatible endpoint; configure its API base URL (the plugin appends `/chat/completions`) and its provider-specific model. Only an administrator can change the API base URL, because the saved API key is sent to it; for anyone else the field is read-only. The initial OpenRouter example/default is `qwen/qwen3.8-27b:free` (an existing `openrouter/auto` setting is treated as this free default). The [OpenRouter model page](https://openrouter.ai/qwen/qwen3.8-27b:free) lists this free chat model; availability may change. Check availability and pricing with the provider: `:free` models have quotas, and Groq, local hardware and other providers are **not guaranteed free**. A non-`:free` model shows a conspicuous cost warning. AI is used only below the confidence threshold in the cron inbox job, never in Manual parser or an admin-triggered web request. Calls have a 20-second timeout and a default 50-call UTC-day cap shared across jobs and retries; 429 backs off ten minutes, 5xx five minutes. Failures leave the deterministic candidate intact and produce safe diagnostic notes. A reserved call counts even if it times out or returns invalid data. Email data goes to the configured provider, so enable only after reviewing its privacy terms.

The provider API key can be stored in the WordPress options database or supplied as `ADCT_PI_AI_API_KEY`. A non-empty constant takes precedence. Optional `ADCT_PI_AI_BASE_URL` and `ADCT_PI_AI_MODEL` constants override their admin fields; both are non-secret. On **Parish Intake → Settings**, a configured key constant is shown only as **Set in wp-config.php**; a saved database key is never displayed, and leaving its password field blank keeps it. Select **Remove saved key** to delete a database key, including one overridden by a constant. Local Ollama on `http://localhost:11434/v1` needs no key; remote endpoints require HTTPS and an API key. The server running WordPress must be able to reach the local endpoint. Mailbox passwords are managed from **Parish Intake → Mailboxes**. The OCR API key is managed from the **Poster image OCR** section of **Parish Intake → Settings**, and is handled by the same rules: a saved key is never displayed, a blank password field keeps it, and **Remove saved key** deletes it.

To keep secrets out of the database, edit `wp-config.php` and add the needed definitions above the line that says `That's all, stop editing!`:

```php
define('ADCT_PI_AI_API_KEY', 'replace-with-your-provider-api-key');
define('ADCT_PI_IMAP_PASSWORD', 'replace-with-the-events-mailbox-password');
define('ADCT_PI_OCR_API_KEY', 'replace-with-your-ocr-api-key');
```

The values above are placeholders; replace them with the site's credentials and do not commit those values to a repository. The default `ADCT_PI_IMAP_PASSWORD` constant is used for a mailbox without a per-mailbox constant only after an administrator ticks **Use the shared password for this host and username** on its form. After saving a mailbox, its form shows the exact per-mailbox constant name; it uses the stable mailbox ID (for example, mailbox ID `12` uses `ADCT_PI_IMAP_PASSWORD_MAILBOX_12`). A per-mailbox constant is used once an administrator saves the mailbox form after defining it; that save approves it for the mailbox's host and username. A saved password is likewise kept with the host and username it was entered for. Changing the host or username withdraws both approvals and removes any saved password, so enter the password again (or have an administrator save the form). A per-mailbox constant takes precedence over the default constant, and either non-empty constant takes precedence over a stored database password. Add the constant to `wp-config.php` above the stop-editing line; do not store its value in the repository.

## Check database installation and upgrade (staging)

Do this on an isolated staging site with a recent database backup; do not change schema options on the live site. Before the first non-prerelease GitHub Release, use a **new disposable database** for fresh-install checks when a schema change has no historical upgrade path. Do not reset a staging copy whose data must be retained; ask for a tested, data-preserving migration instead ([ADR 0016](decisions/0016-pre-release-schema-changes.md)).

1. On a fresh, isolated staging install, activate the plugin and use the site's database manager to confirm `adct_pi_db_version` matches the [current schema version](data-model.md) and that the 19 documented `adct_pi_*` tables and their indexes exist. Confirm `adct_pi_occurrences.parish_id` and `adct_pi_follow_ups.parish_id` are nullable. If **Parish Intake** shows a notice that the database was created by an older pre-release build, install on a fresh database instead; pre-release databases are not upgraded.
2. If checking a **supported** upgrade path on a staging copy with data to retain, make a backup, update/activate the plugin and visit a WordPress admin page. Verify the expected schema version, required columns and indexes, unchanged row counts and no database-upgrade error notice. Never force the version option forward or treat a pre-release version number alone as proof that a changed canonical schema was applied.
3. Confirm the prototype `wp_adct_parish_intake_items` table and its row count are unchanged, then open **Parish Intake → Manual parser** and verify that recent stored parses still appear when testing an existing installation.

## Keep scheduled jobs running

WP-Cron must remain enabled. Do not add `DISABLE_WP_CRON` to `wp-config.php`; normal site visits trigger due jobs.

1. Sign in to xneelo konsoleH, open the site's hosting package, and go to its **Cron Jobs** section.
2. Add one job and set its frequency to **every 2 hours** (the maximum supported by this hosting account).
3. Have it make an HTTPS GET request to:

```text
https://<site>/wp-cron.php?doing_wp_cron
```

If the cron screen accepts a command, use either:

```sh
curl -fsS --max-time 60 'https://<site>/wp-cron.php?doing_wp_cron' >/dev/null
```

or:

```sh
wget -q -O - 'https://<site>/wp-cron.php?doing_wp_cron' >/dev/null
```

Replace `<site>` with the site's hostname. This uses one of the account's ten cron jobs; do not create a separate xneelo cron entry for each plugin job. WP-Cron dispatches the registered jobs, and each job decides whether it is due.

For more timely triggers, optionally create a free cron-job.org job that sends a GET request to the same URL every **5–10 minutes**. No secret or WordPress login is needed for this public `wp-cron.php` backstop. Check the service's execution history for successful HTTP responses.

To start a registered job manually, an Administrator or Intake manager can open **Parish Intake → Scheduled jobs** and select **Run now** beside it. The action requires the settings-management capability, is protected by a nonce, and uses the same time limit, item limit, lock, and checkpoint as cron. A run that reaches a budget saves its checkpoint so the next run can continue. **Queue event confirmation previews** processes parsed messages with draft candidates; **Remind and expire unanswered confirmations** sends one reminder and then expires unanswered previews (at most 10 expiries and 5 reminders per step); **Occurrence expansion** is due daily and refreshes only Published events. **Framework heartbeat** only checks the framework; it does not read parish email or send messages.

## Uninstall and data retention

Use **Parish Intake → Settings** to configure retention; all cleanup
options are off by default. The daily `retention_cleanup` job runs in
bounded batches and appears under **Parish Intake → Scheduled jobs**.
See [Configure retention cleanup](#configure-retention-cleanup) above for
the day limits, per-message deadline, receipt ownership, and UIDPLUS
requirements. Never use the plugin against a live mailbox as a dry-run test.

Uninstalling the plugin removes its custom roles and Parish Intake capabilities from the built-in Administrator and Editor roles. It does **not** drop Parish Intake tables or delete plugin data. Data deletion requires a separate owner decision.
