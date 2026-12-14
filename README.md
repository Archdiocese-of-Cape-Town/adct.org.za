# ADCT Parish Intake

A WordPress plugin that collects parish event notices by email and shows upcoming events on the Archdiocese of Cape Town site. It runs on the existing shared host (PHP 8.2, the WordPress database and WP-Cron), with no separate server.

**Status:** the email-to-publication journey works end to end in tests: poll the mailbox, extract events, the sender confirms, a dean or archdiocese reviewer approves, the event is published to the listing and the ICS feed. It has **not** yet had its staging check or a parish pilot, so it is **not ready for live use**.

## What it does

- **Intake:** polls an IMAP mailbox, stores mail privately, reads PDF text (and, if switched on, poster OCR and an AI fallback), and turns notices into draft events. The **Manual parser** works without a mailbox.
- **Confirmation and approval:** the sender gets a preview to confirm; deans and archdiocese reviewers then approve from email, the wp-admin review queue or a front-end queue (deans sign in with an emailed link). The first to act decides.
- **Publishing:** `adct_event` posts with recurring dates, a filterable listing (`[adct_events]` or the **Upcoming events** block, with Near me), single event pages and an ICS feed (`/?adct_ics=1`). Changes to published events are emailed to approvers with a Revert link.
- **Operations:** directory of parishes, deaneries, venues and contacts; scheduled jobs that fit a 2-hour cron; a capped mail queue with a test mode; health, audit log and retention.

## Try it on a test site

1. On a **test** WordPress site (PHP 8.2+, MySQL or MariaDB), upload `adct-parish-intake.zip` under **Plugins → Add New → Upload Plugin**. Use a GitHub Release zip or build one (below), not GitHub's source-code zip.
2. Open **Parish Intake → Manual parser** and paste a fictional notice.
3. To test email, add a **test** source and mailbox under **Parish Intake → Sources** and **Mailboxes**, press **Test connection**, and run jobs from **Parish Intake → Scheduled jobs**. Never connect the live mailbox to a test site, and switch on outbound **Test mode** with an allow-list.

Guides: [operator guide](docs/operator-guide.md) (setup, cron, passwords, daily routine), [parish submission guide](docs/parish-submission-guide.md), [approver guide](docs/approver-guide.md). The same help is on the **Help** tab of each Parish Intake screen.

## Run the tests

With PHP 8.2 and Composer on your machine:

```sh
composer install
vendor/bin/phpunit                  # unit tests
php tests/parser_smoke_test.php     # prototype parser smoke test
composer fixture-score              # parser fixture score report
npm run -s test:assets              # Node tests for the browser OCR assets
```

Without local PHP, run the same commands in Docker, for example `docker run --rm -v "${PWD}:/app" -w /app php:8.2-cli vendor/bin/phpunit` after a `composer:2 install`.

The WordPress integration tests install the built zip into wp-env and need Node.js and Docker: `npm ci`, then `npm run test:integration`. Build the zip with `sh scripts/build-release.sh` (or in the `composer:2` image). See the [development guide](docs/development.md) and [testing](docs/testing.md).

## Code layout

Feature folders under `src/` (`Intake`, `Confirm`, `Review`, `Publish`, `Public`, `Directory`, `Ops`, `Infra`), each with a module that registers its WordPress hooks, and `src/Core` for WordPress-free algorithms (parsing, PDF, recurrence, ICS, matching). See [architecture](docs/architecture.md).

## What is still to come

A staging check and a small parish pilot before live use. Then the rest of Phase 2 (the My events portal, parish inactivity monitoring, and Google Calendar and monthly-PDF inputs are built): the optional AI and OCR follow-ups, and secondary channels such as Facebook and forwarded WhatsApp (Phase 3). See the [backlog](docs/parish-intake-project-backlog.md) and the [documentation index](docs/README.md).
