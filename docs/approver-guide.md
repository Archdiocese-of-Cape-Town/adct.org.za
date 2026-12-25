# Approving an event

This guide is for a dean, vice-dean or archdiocese reviewer who decides
whether a parish's event goes on the public events page.

You need a WordPress account and an email address. That is all.

## The short version

| Stage | What you see | What you do |
|---|---|---|
| An event arrives | An email with **Approve**, **Reject** and **Edit** links | Open the **Approve** link |
| The link opens | A page showing the event, with buttons | Check it, then press the button |
| The button works | The page confirms your decision | Nothing more to do |
| The event is live | It is on the events page and in the calendar | Nothing more to do |

**Opening a link decides nothing.** The link only shows you the page. A
decision is made when you press a button on that page. This is on purpose: it
means a virus scanner or a mail system that follows links cannot approve
anything on your behalf.

## Approving from an email

1. Open the email from the archdiocese. It lists each event with an
   **Approve**, **Reject** and **Edit** link beside it.
2. Click **Approve**. The page opens and shows the event's title, date, time
   and place.
3. Check those four things against the notice the parish sent:
   - Is the date right?
   - Is the start time right?
   - Is the place right, and the right parish?
   - Is this an event, rather than Mass times, the collection list or the
     sick list?
4. If it is all correct, press **Approve**. If it is not, press **Edit**.

Approval emails, reminders and the decision page show the submitter's email
address and, when supplied, their display name. A display name is not proof of
identity: check the address and heed any unknown-sender or reported DMARC
warnings on the decision page before approving. A name that only repeats the
address is shown as no separate name.

## Fields filled in by AI

Sometimes the computer cannot read a detail from the parish's email, and an
AI service is asked to fill it in. A detail filled in this way is marked
**(filled in by AI, please check)** in the email and on the page that opens,
and the review screens list them ("Filled in by AI, not read by the parser:
Date, Venue") and mark them in yellow.

Check a marked detail against the parish's original notice before you
approve. The AI can guess wrong. If you correct it, the mark goes away.

An event whose title, date, time or place was filled in by AI is **never
published without a person approving it**, even where a parish's changes
would otherwise go live on their own. It always comes to you.

## Correcting an event before approving it

**Edit** opens a form with the title, date, time and description. You can
change any of them and press **Save**. Saving does **not** publish the event;
you still have to approve it afterwards.

You can change:

- the title
- the date
- the start time
- the description

You cannot change the parish or the venue from an email. If either is wrong,
press **Reject** and say what it should be. An archdiocese reviewer will fix
it and publish it.

A good correction is small. Fix the date and time, leave the parish's own
wording alone.

## Rejecting an event

Press **Reject** and give a short reason for the parish, for example
"The date should be 19 October, not 12." The parish sees the reason and can
send a corrected email. A rejection is not a black mark; sending it back is
the normal way to fix a mistake.

## Problems and what to do about them

| Problem | What to do |
|---|---|
| The link says it has expired | Links last 14 days. Ask the archdiocese to send the event again, or approve it from **Parish Intake → Review queue**. |
| The link says it has already been used | Each link works once. Somebody else may already have decided. The page tells you who and when. |
| The page shows no buttons | You are no longer the approver for that parish. Ask the archdiocese. |
| The date is wrong | Press **Edit**, correct the date, save, then approve. |
| The parish or venue is wrong | Press **Reject** with the correct parish or hall. |
| The event is really Mass times or a collection list | Press **Reject**. This should be rare; telling the archdiocese helps them fix the settings. |
| Two events look like the same one | Reject the duplicate with a note, and approve the better one. |
| You approved something by mistake | Tell the website administrator what you approved. An approval cannot be undone from an email, and nothing is sent to you to undo it with; the archdiocese makes the correction. |
| You approved it but it is not on the events page | Ask the website administrator to look at **Parish Intake → Health**. The decision was recorded; publishing it separately may have failed. |
| No email arrived at all | Check the spam folder, then check **Parish Intake → Review queue** in WordPress. |
| You want one email a day instead of one per event | Press **Change how often we email you** at the top of an approver email. A reviewer can also switch between **As events arrive** and **Daily digest** on their WordPress profile page, and an administrator can set it for a dean on **Parish Intake → Deaneries**. |

## Digests instead of one email per event

If you chose **daily digest**, you get one email a day listing everything
waiting, not one email per event. Digests are sent in the morning, so an
event that arrives at 14:00 is usually in that evening's digest rather than
being mailed straight away.

An archdiocese reviewer sets this on their WordPress profile page, under **Event
approval emails**. A dean changes it with **Change how often we email you** at the
top of an approver email; the link is only offered when the address the mail went
to belongs to exactly one active approver. An administrator can set it per deanery
assignment on **Parish Intake → Deaneries**.

## How this is kept safe

These are the rules the buttons follow. You do not have to know them to
approve an event, but they explain what you may see.

- **A link only shows. A button acts.** Nothing is approved by opening a
  link.
- **A link works once.** After you use it, it cannot be reused, even by you.
- **The first decision counts.** If you and somebody else both open the page,
  whoever presses a button first is recorded, and the other person is told who
  decided and when.
- **A link stops working after 14 days.** A used or expired link leaves the
  event in the queue for the next person.
- **Your access is checked again every time you open or press something.**
  If a deanery reassignment has removed your approval for that parish since
  the email was sent, the buttons disappear and a later press is refused. The
  event stays in the queue for whoever can decide it.

## Approving inside WordPress instead

If you have a WordPress login, you can work without email at all.

1. Open **Review queue** in the admin menu. A dean who is not an archdiocese
   reviewer sees **Review queue** as its own top-level menu.
2. Choose **Awaiting approval** to see everything waiting for you.
3. Tick up to 25 events and approve or reject them together.
4. Open one event first if you want to check it in detail.

The WordPress queue is always open. The email link is the short way in.

## Changes and cancellations sent from My events

A verified parish contact's **change or cancellation** of an event that is
already published goes live straight away. That is so whether they use their
**My events** page or email it and confirm the preview. You get a change
notice (one by one or in your daily digest) with **Revert** and **Unpublish**
links. If the change is wrong, press **Revert**.

New events from **My events** arrive in your queue under **Awaiting
approval** like any other event. They have already been confirmed by the
person who sent them, so they never wait for an emailed preview. Some changes
still come to the queue too, for example when the sender is not verified or
an AI service filled in the date. A line under the title says what is asked:

- *A change to published event #N.* The event is already live. Approving
  publishes the change; until then the old details stay on the events page.
- *A cancellation of published event #N; approving it marks the event
  cancelled.* Approving marks the event **Cancelled** on the events page and
  in calendars. Rejecting leaves it as it is.
- *Sent from My events by* the address of the person who sent it.

A new event from **My events** can come with a **poster**. You see it on the
approval page your email opens, and in the approval queue under **View the
poster** and **Edit before deciding**. Approving the event also puts that
poster on its page. If the event is right but the poster is not, reject it and
say so in the reason, or approve it and ask the archdiocese to remove the
poster. A poster that came by email is not published this way; the archdiocese
adds it separately.

Only new events get an approval email. Changes and cancellations that need
your approval are in the queue, and later in the reminder email, which for these offers only
**Reject** (Approve and Edit work for new events only), so open the queue to
approve or edit them.
Approve, reject and **Edit before deciding** work as for any other event. An
event can have only one change waiting at a time.

You sign in to the approval queue page by link (no password). Your session
lasts 30 days; after that, ask for a new link from the same page.

See [Operator guide](operator-guide.md) for the full operating instructions.
## Events from a calendar or a PDF

Some events are read from a calendar (such as the archdiocese's Google
Calendar) or from a parish's monthly PDF programme. Nobody has confirmed
these, so check them as carefully as an email from someone you do not know.
A line under the title says where they came from:

- *From calendar source #N; nobody has confirmed it.*
- *Read from PDF source #N; nobody has confirmed it.*

New events from a calendar or PDF get the usual email notice and digest.
When the calendar later changes or cancels an event that is already live,
that arrives in the queue as *A change to published event #N* or *A
cancellation of published event #N*. (If staff marked the parish's calendar
as trusted, it goes live at once and you get a change notice.) Approve
it to update or cancel the live event; reject it to leave the event as it is.
A change or cancellation only alters what it states: the live event's venue,
contact, featured flag, description and the rest are kept. A cancellation
changes nothing but the status, and a postponement only the date and time.
A repeating event that the events page cannot store comes with its dates for
the next few months listed, and a note asking you to check them.

## Events found on a parish website

Some parishes' websites are watched for events ([Phase 3 channels](phase-3-channels.md)).
When one is found, the parish is first asked by email "Found on …: publish
it?". Only events the parish said **Yes** to reach you, marked *Found on web
feed source #N; the parish confirmed it (address).* The parish's yes is a
confirmation, not an approval: check and approve it as you would an email
from that parish. If the parish could not be asked (nobody verified to ask),
the line says *nobody has confirmed it*; check it as carefully as an email
from someone you do not know. An event the parish already sent by email, on
My events or in a calendar is not queued a second time; the candidate's
history shows **Web feed item linked to an existing event** instead.

## Events the parish corrected by replying

A parish can reply to its preview email to correct the date, time or place
before it confirms. The parish then confirms the updated preview, so what
reaches you is what the parish last saw. The event's history on the candidate
page shows a **Submitter replied with changes** entry listing the fields that
changed. A reply never confirms or publishes anything on its own. An updated
preview, like a preview a reviewer resends, shows one event and so has no
**Confirm all** button; the parish's confirmation covers only what it saw.

Events a parish never confirms are not sent to you. After a reminder they
expire (10 days by default) and are listed, read-only, under **Expired** in the
review queue.
