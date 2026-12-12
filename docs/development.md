# Development guide

How to work on the parish intake plugin: local setup, commands, rules, and the order of the first build session. Coding agents should also read [`.github/copilot-instructions.md`](../.github/copilot-instructions.md).

## Local setup (Windows, no PHP install needed)

PHP isn't installed on the development PC, but Docker Desktop is. Run PHP and Composer in containers from the repository root in PowerShell (the path contains spaces, so keep the quotes):

```powershell
# PHP 8.2, the same version as production (xneelo runs 8.2.33)
docker run --rm -v "${PWD}:/app" -w /app php:8.2-cli php tests/parser_smoke_test.php

# Composer (the composer:2 image runs a newer PHP, so composer.json must pin
# "config": { "platform": { "php": "8.2.0" } } to resolve packages for PHP 8.2)
docker run --rm -v "${PWD}:/app" -w /app composer:2 install --no-interaction --no-progress

# All tests (PHPUnit + prototype smoke test), the same as CI; use php:8.3-cli / php:8.4-cli to try other versions
docker run --rm -v "${PWD}:/app" -w /app composer:2 validate --no-check-publish
docker run --rm -v "${PWD}:/app" -w /app php:8.2-cli sh -c "vendor/bin/phpunit && php tests/parser_smoke_test.php"

# Lint every PHP file
docker run --rm -v "${PWD}:/app" -w /app php:8.2-cli sh -c 'find src tests -name "*.php" -print0 | xargs -0 -n1 php -l > /dev/null && php -l adct-parish-intake.php && php -l uninstall.php && echo lint-ok'

# WordPress integration tests (requires Node.js/npm and Docker Desktop)
npm ci
docker run --rm -v "${PWD}:/app" -w /app composer:2 sh scripts/build-release.sh
npm run test:integration
```

These commands were checked on 2026-09-24: the smoke test passes, lint is clean, and PHPUnit 11 runs on `php:8.2-cli` with the platform pin. Use **PHPUnit 11** (PHPUnit 12 needs PHP 8.3). The integration command checks its environment configuration, starts a dedicated `wp-env` Docker environment, installs the built zip with WP-CLI, and runs the public-behaviour checks through WP-CLI; it never activates the raw checkout. Its default disposable Docker data directory is distinct for each checkout. For parallel runs, set an unused absolute `WP_ENV_HOME` path (prefer a short path on Windows) and distinct `WP_ENV_PORT` and `WP_ENV_TESTS_PORT` values before running the command. Never point it at an environment another session is using. **Local runs leave their environment running**, even on failure: record the home and ports for later approved cleanup. CI (`CI=true`) stops the environment after the run. Set `ADCT_PI_KEEP_WP_ENV_RUNNING=1` to keep it running even in CI, or `0` to explicitly opt into stopping it locally after approval. Run `npm run test:integration-config` to check the isolated-home and cleanup settings without starting or stopping containers.

GitHub Actions (added in [#17](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/17)) runs the unit tests on PHP 8.2, 8.3 and 8.4 and the WordPress integration suite on PHP 8.2 for every PR. A PHP 8.5 job runs the same lint and tests for information only: 8.5 is not a supported target yet, so its job is `continue-on-error` and can never fail a PR. CI is the final judge.

### PDF fixture integrity on Windows

`.gitattributes` marks `*.pdf binary` (`-text -diff -merge`), preventing Git's
end-of-line conversion on future checkouts/adds. It cannot repair bytes already
converted by an older checkout, an editor or text-mode shell redirection.
Git's cached worktree metadata can still report **clean** with wrong bytes
([#246](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/246)).
Do not treat `git status`, a matching size, or `git ls-files --eol` as an integrity check.

From **your own** repository worktree, Node 22+ and Git suffice (no npm install):

```powershell
node scripts\check-pdf-fixtures.mjs
node --test tests\Node\pdf-fixtures.test.mjs
```

The read-only check compares all nine fixture PDFs with raw indexed blobs and
the indexed SHA-256 manifest, bypassing Git's stat cache and shell text
conversion. It fails on missing files, same-size edits, or CRLF expansion and
prints byte counts and hashes. PHPUnit also checks the manifest through
`tests/bootstrap.php` before running any tests, using PHP alone: it works inside
Docker without Git or on a source archive. Neither check repairs anything.

**Non-destructive recovery:** after inspecting the mismatch, explicitly export
verified indexed copies into a **new, nonexistent** directory whose parent
already exists:

```powershell
node scripts\check-pdf-fixtures.mjs --export "$env:TEMP\adct-pdf-recovery-246"
```

An existing destination is refused. The export verifies every indexed PDF
against the indexed manifest before writing, writes binary bytes exclusively,
and verifies the exported bytes. It never changes the original files or index,
even for intentional local edits. A successful export means the copies are
valid, **not** that the worktree is repaired. Preserve the originals in a
separate backup, review any edits (including staged changes), and get explicit
owner approval before manually replacing only the confirmed corrupt fixtures.
Then rerun both the byte check and the extractor test. Never reset/clean a
worktree, blindly run the generator, or use `git show ... > file.pdf` through
a text-decoding PowerShell pipeline to fix this. Never repair another session's
checkout.

For intentional fixture changes, run `tests/fixtures/pdfs/generate.php` only in
an isolated disposable copy, review the PDFs and generated `sha256.json`
together, then bring the approved changes into your branch. Do not recalculate
checksums from suspect worktree bytes just to make tests pass. The checker uses
the **index**, not HEAD: newly approved fixture and manifest changes must be
staged together before it can verify them. If both indexed bytes and manifest
have been deliberately rewritten, a checksum cannot prove their provenance;
review remains necessary.

## Build the release zip

Build the installable package from the repository root in PowerShell:

```powershell
docker run --rm -v "${PWD}:/app" -w /app composer:2 sh scripts/build-release.sh
```

This creates `dist/adct-parish-intake.zip`. The script installs production dependencies with `composer install --no-dev` in a temporary directory, copies them into `vendor-prefixed/`, removes dependency documentation and `.github/` metadata, then runs the pinned Strauss release in that directory so generated Composer paths remain package-relative. It packages the plugin bootstrap, `uninstall.php`, `src/`, `templates/`, and the prefixed runtime dependencies. Strauss is used instead of PHP-Scoper because it directly prefixes Composer dependencies into one directory and generates the autoloader the plugin uses. The current plugin does not read `data/seed/` at runtime, so seed data is not shipped.

Inbound RFC 822 parsing uses the pre-approved pure-PHP `zbateson/mail-mime-parser` 4.x package (PHP 8.1+, BSD-2-Clause; see [ADR 0012](decisions/0012-pure-php-mime-parser.md) and [ADR 0014](decisions/0014-mail-mime-parser-4-x.md)). It and its runtime dependencies are included in the Strauss-prefixed release; no `ext-imap` or `ext-dom` is needed. Stay on 4.x: the 3.0.8 and 3.0.9 releases narrow `guzzlehttp/psr7` to `^2.5` and force a major-version downgrade of the transitive set, and 3.0.7 is delisted from Packagist.

Mailbox access uses `Intake\Imap\ImapEngineMailbox` over `directorytree/imapengine` behind `Intake\Imap\MailboxInterface` ([ADR 0027](decisions/0027-imap-client-library.md)); no `ext-imap` is needed. TLS peer verification is enabled by default; plain IMAP and disabled peer verification require an explicit test-only configuration. Messages larger than the configurable 30 MiB default are rejected before their bodies are fetched.

The IMAP protocol tests (`tests/Unit/Intake/Imap`) use a scripted transport and are part of PHPUnit's regular unit suite. The separate GreenMail integration test is in the `greenmail` group and is not part of `composer test`:

```powershell
docker network create adct-imap-test
docker run -d --name adct-imap-greenmail --network adct-imap-test --network-alias greenmail -p 3025:3025 -p 3143:3143 -p 3993:3993 -e GREENMAIL_OPTS="-Dgreenmail.setup.test.all -Dgreenmail.hostname=0.0.0.0 -Dgreenmail.users=intake:greenmail-test-password@example.test,connection-test:greenmail-test-password@example.test,polling:greenmail-test-password@example.test -Dgreenmail.users.login=EMAIL" greenmail/standalone:2.1.13
docker run --rm --network adct-imap-test -e IMAP_TEST_HOST=greenmail -v "${PWD}:/app" -w /app php:8.2-cli vendor/bin/phpunit --group greenmail tests/Integration/Imap
docker stop adct-imap-greenmail
docker rm adct-imap-greenmail
docker network rm adct-imap-test
```

GreenMail's standalone image provides a throwaway local IMAP/SMTP server. Tests send only invented `example.test` mail and opt into unencrypted IMAP solely in test configuration. Its three accounts isolate the adapter, connection-test service and polling-job tests. The adapter tests also check that an unverifiable TLS certificate and plain IMAP are refused by default, that a 31 MiB message is refused from its size, that UIDVALIDITY changes when a folder is recreated, and that a move receipt points at the moved message. The polling test exercises resumable UID polling, a checkpoint reset after a UIDVALIDITY change, de-duplication, attachment storage, oversized-message handling and folder moves. The CI job pins `greenmail/standalone:2.1.13` and runs this group independently of the existing PHP matrix and WordPress integration job.

The build pins Strauss 0.30.0 and verifies the official [release asset](https://github.com/BrianHenryIE/strauss/releases/download/0.30.0/strauss.phar) against SHA-256 `08c1a8e553594745c22294e158129005fd11ed09ed452d7d4f48566f38c66c96` before running it. To upgrade Strauss, calculate the SHA-256 of the chosen official release asset and update both `STRAUSS_VERSION` and `STRAUSS_SHA256` in `scripts/build-release.sh`, then rebuild the zip locally.

The build validates the zip by unpacking it, checking its contents (including the small public event block script and stylesheet in `assets/`, the `ocr.js`/`ocr-settings.js`/`ocr.css` trio that backs on-demand client-side OCR, and the `assets/release-check/two-column-bulletin.pdf` fixture the bootstrap check reads), linting every packaged PHP file, and loading the plugin bootstrap and Core autoloader under plain PHP. The zip's small `WordPress\Autoloader` loads the plugin's `src/` classes; Composer's generated PSR-4 autoloader is used in development and tests. CI runs this same build on every PR and `v*` tag; PRs receive an `adct-parish-intake.zip` artifact.

### Never import a dependency class by its unprefixed name in `src/`

Strauss prefixes the dependency packages under `vendor-prefixed/`, but it does **not** rewrite `use` statements in our own `src/`. A hard `use PrinsFrank\PdfParser\PdfParser;` therefore compiles in development and throws `Error: Class not found` in every release, where the class exists only as `ADCT\ParishIntake\Dependencies\PrinsFrank\PdfParser\PdfParser`. Issue [#239](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/239) shipped exactly that: every PDF failed, and the adapter's catch-all reported it as `The file could not be read as a PDF.` — blaming the file instead of the code.

Resolve dependency classes **by string**, never with a hard `use` statement. The MIME parser is resolved once by `Core\Ingestion\MimeParserClassResolver`, which prefers the prefixed class used by releases and keeps the unprefixed class as a development-only fallback. The PDF adapter below retains its own development-first order:

```php
private const PDF_PARSER_CLASSES = [
    'PrinsFrank\\PdfParser\\PdfParser',
    'ADCT\\ParishIntake\\Dependencies\\PrinsFrank\\PdfParser\\PdfParser',
];

$parserClass = $this->resolveClass(self::PDF_PARSER_CLASSES);
```

The MIME parser's unprefixed fallback keeps development working against plain `vendor/`; the release guard verifies the prefixed class and rejects an unprefixed dependency copy. In `@param` and `@return` docblocks, describe dynamically resolved dependencies as `object` or `string` — there is no class to name at compile time. See [ADR 0024](decisions/0024-runtime-resolution-of-prefixed-dependency-classes.md).

`scripts/check-release-bootstrap.php` enforces this two ways, and both run in CI on every PR:

- It **extracts text** from the packaged fixture PDF and fails unless the text is non-empty. Checking that classes load is not enough — that is precisely what stayed green while #239 shipped.
- It tokenises every shipped `src/**/*.php` and fails if any name token starts with a dependency namespace (`PrinsFrank\`, `ZBateson\`). Tokenising means a namespace-qualified *string* — the supported pattern above — is correctly ignored, not flagged.

**When you add a dependency**, add its namespace to `$vendorNamespaces` in that script, or its imports ship unguarded.

Because that plain-PHP step runs `Plugin::boot()` and then builds every `Context` service except those in `Context::NEEDS_WORDPRESS` with no WordPress loaded, no constructor and no `Context` getter may call an unguarded WordPress function — a `plugins_url()` call there is a fatal error at install time, not a test-only failure. `src/Context.php` builds every service once, on first use; each feature's module (`src/<Feature>/<Feature>Module.php`, listed in `Plugin::boot()`) registers its hooks, resolving each service when its hook fires. `HookRegistrationTest` pins the full hook list in `tests/fixtures/hook-registrations.txt`, so moving a hook between modules cannot change a name, priority or argument count unnoticed. Anything that needs WordPress (asset URLs, enqueueing, `get_option()` reads that are not `function_exists`-guarded) stays in a getter that only a hook reaches. `PluginBootWithoutWordPressTest` reproduces the bootstrap in a subprocess, builds every `Context` getter except those listed in `Context::NEEDS_WORDPRESS`, and fails with the fatal if that rule is broken, so run `vendor/bin/phpunit` rather than relying on the slower release build.

Release tags must match the plugin header version exactly after removing the leading `v`. The build fails on a mismatch; it never edits the plugin header. To exercise that check locally without creating a tag or release:

```powershell
docker run --rm -e RELEASE_TAG=v0.1.0 -v "${PWD}:/app" -w /app composer:2 sh scripts/build-release.sh
```

## Where things are

| Path | What |
|---|---|
| `adct-parish-intake.php` | Plugin bootstrap (WordPress entry point) |
| `src/Core/` | Domain parsing pipeline, stages, value objects, pure-PHP helpers and ports; no WordPress functions, classes or globals |
| `src/Infra/Jobs/` | Job base class, runner, budgets, checkpoint and run-state values, option-backed state store and lock, WP-Cron scheduler |
| `src/Infra/Tokens/` | Action tokens: issue/inspect/consume service, token and rate-limit tables, renewal mail, handler registry and the emailed-link endpoint (its poster image is served from `src/Review/Attachments/`) |
| `src/Infra/Mail/` | The capped outbound mail queue (`MailQueue`: enqueue, test-mode suppression, priorities, group-key dedupe, hourly cap, `wp_mail()` delivery), its table repository, the `send_mail` job and test-mode settings |
| `src/Infra/Settings/` | `Secrets`: API keys and mailbox passwords (wp-config constant over a non-autoloaded option, stored exactly as typed) |
| `src/Infra/Audit/` | The append-only audit log: actions, subject types, queries, the table repository, the actor resolver and the settings-diff recorder |
| `src/Infra/Storage/` | `PrivateStorage`: raw inbound mail and attachments in a web-denied uploads directory |
| `src/Infra/Http/` | `HttpClient` (the only `wp_remote_post()` caller: no redirects, capped response) and `CallGate`, the daily call cap and cooldown shared by the AI fallback and poster OCR |
| `src/Infra/Admin/` | `AdminScreen`: base class for the wp-admin screens (capability guard, request text, page URLs and redirects, UTC timestamps, pagination rows) |
| `src/Directory/` | The parish directory: parish, deanery and sender screens (`ParishesPage`, `DeaneriesPage`, `SendersPage` on `AdminScreen`), CSV import/export (`DirectoryImport`), venues (`Venues`), contacts and sender trust (`ContactService`, with its audit rows), deanery approver assignment (ADR 0008, in `DeaneryApproverRepository`), the repositories, and the versioned snapshot cache the parser reads (`DirectorySnapshots`, `DirectoryVersion`) |
| `src/Confirm/` | The submitter's confirmation: the preview job (one email per inbound message, group key `confirmation:<message>`), composer and renderer, the reviewer's resend with its hourly cooldown, the repository they read from, and the confirm/deny link handler (including self-approval, ADR 0008) |
| `src/Review/` | The reviewer's wp-admin queue and candidate screen (`ReviewQueuePage` on `AdminScreen`, `CandidateDetailView`), the dean's front-end queue (`FrontEndApprovalQueue`), the edit form both share (`CandidateEditForm`), the shared save/decide/acknowledgement flow (`CandidateReview`) and the scoped repository (`ReviewQueueRepository`: first-to-act-wins `decide()`, deanery scope on every read and write, including a new parish or venue in an edit) |
| `src/Review/Attachments/` | Showing a stored poster to a browser already allowed to see it (ADR 0018): `PosterImages` (a message's or a token's browser-readable images), `PreviewableImage` (one validated image and how it is streamed), the wp-admin `AttachmentImageEndpoint`, the emailed-page `ActionTokenImageEndpoint` and `OcrControl` (the client-side OCR button, settings panel, assets and the extra CSP sources the token page needs for them) |
| `src/Review/Approval/` | The dean's approval by email (ADR 0008): the notice and reminder jobs, the approve/reject and edit link handlers (first to act wins, role and scope re-checked on use), recipients, the reviewer's notice preference, the shared preview text and the reminder settings |
| `src/Review/Login/` | Magic-link sign-in for deans (ADR 0007): the request form (`admin_post_nopriv_`, per-address cooldown, per-IP limit, neutral answer) and the `login` link handler, which refuses every account that is not portal-only |
| `src/Publish/` | Publishing an approved candidate (`CandidatePublisher`, `PublicationStore`), promoted source material, the change trail and its notices, and the token handlers that revert a change or unpublish an event |
| `src/Publish/Events/` | The `adct_event` post type, taxonomy and meta (`EventPostType`), type keywords, the event edit screen and admin list (`EventEditor`), the occurrence index (`Occurrences`), the hooks and daily job that keep it in step, and the listing cache generation |
| `src/Public/` | What visitors see: the `[adct_events]` listing, block and REST refresh (`EventListing`), the single event page (`EventPage`, rendered by `templates/single-adct_event.php`), the `?adct_ics=1` feed (`IcsFeed`) and the suburb coordinate lookup for Near me |
| `src/Infra/Auth/` | `RoleInstaller`: the versioned, additive role and capability installer |
| `src/Intake/Admin/` | The Sources, Mailboxes and Inbox screens (`SourcesPage`, `MailboxesPage`, `InboundMessagesPage` on `AdminScreen`) |
| `src/Intake/Ai/` | `OpenAiCompatibleProvider`, the AI fallback adapter behind the core AI port |
| `src/Plugin.php`, `src/Context.php`, `src/Module.php` | Plugin bootstrap, the composition root and the base class of the per-feature hook modules |
| `src/Infra/Database/` | `DatabaseConnection` (the one door to `$wpdb`), `AbstractRepository`, the schema installer and the prototype parser table |
| `src/Intake/Ocr/` | Opt-in server-side poster OCR in the queue (ADR 0021): `OcrTextEnrichmentService`, the OCR.space adapter (`OcrSpaceProvider`), its daily cap (`Infra\Http\CallGate`), the attachment-row store (`ImageExtractionStore`) and `OcrSettings` |
| `src/Ops/` | Operations: the health, scheduled-jobs, outbound-email and audit-log screens, the top-level menu with Settings and the Manual parser (`ParserPage`), the audit panel mounted on the review and publish screens (`SubjectAuditPanel`), the Help tabs and guide URLs (`AdminHelp`), health alerts, the static report, and retention (`RetentionSettings`, the daily `RetentionCleanupJob` and the `RetentionStore` it runs through) |
| `composer.json` | PSR-4 autoloading for `ADCT\ParishIntake\Core\…`, `ADCT\ParishIntake\Infra\…`, the feature namespaces (`Intake`, `Confirm`, `Review`, `Publish`, `Public`, `Directory`, `Ops`) under one root (`ADCT\ParishIntake\` → `src/`); development/tests load through Composer |
| `src/Autoloader.php` | Small PSR-4 source loader included in the release zip, where Composer's development autoloader is not shipped |
| `tests/parser_smoke_test.php` | Prototype smoke test; keep it until its cases are ported to PHPUnit with equal or stronger assertions ([#17](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/17)). |
| `tests/Unit/Architecture/CoreIsolationTest.php` | Token-based check that keeps WordPress APIs out of `src/Core/` |
| `tests/Integration/` | WP-CLI integration checks against the plugin installed from the release zip; separate from `composer test`. |
| `.wp-env.json` | Isolated wp-env configuration that exposes the built zip and integration tests without mapping/activating the raw plugin checkout. |
| `data/seed/` | Deaneries and parishes CSVs for the directory import and preview sample data |
| `src/Core/Parsing/Confidence/` | `FieldEvidence` (how each value was obtained) and `CandidateScorer` (turns evidence into the per-field and overall scores) |
| `docs/` | Design, decisions (ADRs), backlog, testing |

## Rules for every change

1. **One issue per PR.** Branch from `main`, reference the issue (`Closes #N`) and follow its acceptance criteria. If the issue is unclear, comment on it instead of guessing big design changes.
2. **Tests first for bugs**, and every feature ships with tests. **Never remove or weaken a test because the implementation fails it.** If an expectation really is wrong, change it in a separate commit that explains why ([testing](testing.md)).
3. **PHP 8.2 is the minimum, and nothing deprecated in PHP 8.3 or later may be used.** Write code that runs on 8.2 and stays clean on 8.3, 8.4 and 8.5: no deprecated functions, features or behaviour, and no 8.3+ syntax (e.g. typed class constants, `json_validate`). The version is a floor, never a ceiling — do not add an upper bound to `composer.json`, because that would refuse to install on a newer host. No `ext-imap`.
4. **Core stays WordPress-free.** Code under `src/Core` (once #20 lands) must not call WordPress functions; use the ports (interfaces) and inject adapters.
5. **Portable SQL** that works on MySQL 8 and MariaDB 10.11, through `$wpdb` with prepared statements. Before the first non-prerelease GitHub Release, change the canonical fresh-install schema and test a fresh installation; a new migration is not required solely for disposable test databases. Preserve the existing migrations and tests. Data that must survive always requires a safe, tested migration, and after the first release every schema change uses a versioned migration ([ADR 0016](decisions/0016-pre-release-schema-changes.md)).
6. **Shared-hosting limits** ([hosting environment](hosting-environment.md)): jobs default to a 60 s / 100-item budget with a 180 s lock lease and a checkpoint after each item; the runner's constructor and per-run arguments configure the budgets. No command line (no WP-CLI) is needed for any operation; all plugin email goes through the mail queue.
7. **Privacy (POPIA), and the repository is public:** never commit real parish emails, bulletins, posters, personal names, phone numbers, personal email addresses or secrets. Fixtures must be anonymised ([parser findings](parser-samples.md#fixture-guidance)). Secrets come from `wp-config.php` constants.
8. **Security:** capabilities + nonces on every admin action; escape output; action links are GET-shows-page / POST-acts with hashed single-use tokens ([ADR 0004](decisions/0004-trust-and-confirmation-model.md)).
9. **Docs in the same PR** when behaviour or design changes. New design decisions become an ADR in `docs/decisions/`.
10. Commit messages: short imperative summary line, then a body explaining why.
11. **Library first for common utilities** ([ADR 0017](decisions/0017-library-first-protocol-and-format-handling.md)): prefer maintained, PHP 8.2-compatible, appropriately licensed pure-PHP libraries for standard protocols and formats (including IMAP and HTML-to-text), rather than writing or extending custom implementations. Check extensions, security maintenance, resource limits and release prefixing; package size alone does not justify handwritten parsing. Keep domain-specific logic in the plugin. Document any necessary exception in an ADR and get owner approval before adding a paid service or a non-pure-PHP dependency. The existing IMAP client and HTML tokenizer have not yet been replaced.

## Confidence settings

Two thresholds are editable under **Parish Intake → Settings**; both are safe to change on a live site and take effect on the next parse.

| Option | Default | Effect |
|---|---|---|
| `adct_parish_intake_confidence_threshold` | `0.55` | Overall candidate score below which a parse is routed to human review instead of publishing. |
| `adct_parish_intake_field_confidence_threshold` | `0.60` | Per-field score below which a value is marked as uncertain in the submitter's preview email and in the review queue. |

The review threshold is deliberately independent of the AI-enrichment threshold, so enabling or disabling AI does not move the point at which a candidate is routed to a person. Lowering a threshold sends more candidates to reviewers and lengthens queues; raising it does the reverse. See [architecture](architecture.md#confidence-scoring) for the scoring model.

## Definition of done (per PR)

- Acceptance criteria of the issue met, and ticked in the PR description.
- Tests added or updated; unit tests pass in CI on PHP 8.2–8.4, with the advisory PHP 8.5 job reported but never blocking, and the separate WordPress integration job passes on PHP 8.2 using the built zip.
- No new WordPress calls in the core; lint clean.
- Docs updated where affected; no personal data or secrets in the diff.
- For schema changes, verify the built zip installs the expected tables, columns and indexes on a fresh database. Upgrade tests remain required when preserving existing data or changing a released schema ([ADR 0016](decisions/0016-pre-release-schema-changes.md)).
- The plugin still activates and the existing **Parish Intake → Manual parser** screen still works (check in the Playground preview once #27 is in).

## First build session

Merge the planning PRs first so `main` has the current docs. Then build Phase 0 in this order, **one PR per issue**, each merged (CI green) before starting the next one that depends on it:

| Order | Issue | Why this order |
|---|---|---|
| 1 | [#17](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/17) E0.2 Composer, PHPUnit, CI | Everything else needs tests and CI. Port the smoke test cases with equal or stronger assertions. |
| 2 | [#21](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/21) E0.5 Date parsing fix | Small, well-defined, test-first; proves the test setup. Write the failing tests (e.g. `12/10/2026` → 12 October) before the fix. |
| 3 | [#20](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/20) E0.3 Core/WordPress split | A refactor with no behaviour change; the tests from 1 and 2 must stay green unchanged. |
| 4 | [#24](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/24) E0.8 Release zip | Needed by the preview button and every test site. |
| 5 | [#27](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/27) E0.9 Integration tests + Playground PR preview | After this, every PR has a one-click preview. The publish workflow only runs once merged to `main`. |
| 6 | [#19](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/19) E0.4 Fixture corpus harness | Harness plus anonymised fixtures; needs a person to anonymise real samples (never commit originals). |
| 7 | [#22](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/22), [#23](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/23), [#25](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/25), [#26](https://github.com/Archdiocese-of-Cape-Town/adct.org.za/issues/26) | Migrations/schema, job framework, roles, secrets: the base for Phase 1. |

Stop and ask the project owner before: changing an accepted ADR, adding a paid service, adding a dependency that isn't pure PHP, or anything that sends real email or touches the live site.
