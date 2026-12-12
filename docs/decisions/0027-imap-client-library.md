# ADR 0027: IMAP client library (directorytree/imapengine)

- Status: Accepted. The legacy client was removed in S8.
- Date: 2026-12-05
- Supersedes: the client choice in 0013. Carries out the IMAP part of 0017.

## Context
0017 called for an IMAP library but named none. The owner chose `directorytree/imapengine` (MIT, pure PHP, no `ext-imap`). The mailbox port's rules stay: verified TLS, no plaintext outside tests, a size check before downloading, UIDVALIDITY checkpoints and exact `COPYUID` receipts.

## Decision
- Require `directorytree/imapengine:^1.27`. `Intake\Imap\ImapEngineMailbox` (first `Infra\Imap`) implements the mailbox and retention ports; move receipts are part of `MailboxInterface`.
- ImapEngine frames commands and parses responses. Our `StreamTransport` keeps the socket: TLS verification, timeouts and a 1 MiB line cap. A literal over the size limit closes the connection before it is read.
- ImapEngine tokenizes the free text of status replies, so an unbalanced `"`, `<`, `[`, `{` or `(` in a server's message would make it read on into the next lines (a rejected login reported as a timeout). `ImapEngineStream` blanks those characters in the text of `OK`/`NO`/`BAD`/`BYE`/`PREAUTH` and `+` lines, keeping a well-formed leading response code; literals are never touched. A server that closes the connection is a `ConnectionFailed`, not a `ProtocolError`, and an unsolicited `FETCH` without a UID is skipped.
- The adapter uses ImapEngine's connection layer. Its Folder/Message API cannot refuse a message by `RFC822.SIZE` before download. It also reads `COPYUID` only from the tagged reply, but Dovecot sends it untagged after `UID MOVE` (RFC 6851). The adapter reads both.
- The adapter finds library classes by name (ADR 0024). `ImapEngine::alias()` points a local name at the prefixed or plain class, so the adapter can extend and implement them.
- ImapEngine is the only client. The old built-in client stayed selectable through `define('ADCT_PI_IMAP_CLIENT', 'legacy')` while the scripted unit tests and the GreenMail tests ran against both; S8 deleted it. A constant still set to `'legacy'` is logged once per connection and ignored.

## Measured cost
Strauss 0.30.0 on dist-equivalent archives:
- 22 more packages (18 → 40). Including `illuminate/collections`, `nesbot/carbon`, `symfony/mime` and `symfony/translation`.
- Prefixed vendor zip: 1,285,548 → 2,939,482 bytes (+1.65 MB). On disk: 4.2 → 10.1 MB.
- Release zip: 2,119,799 → 3,852,175 bytes (+1.73 MB), close to 0013's estimate.

## Strauss risks and mitigation
- **Global helpers.** `illuminate/collections` defines `collect`, `value`, `data_get`, `data_set`, `data_fill`, `data_has`, `data_forget`, `head`, `last` and `when`. `symfony/deprecation-contracts` defines `trigger_deprecation`. All are `function_exists`-guarded, so no fatal redeclare is possible, but another plugin's copy could silently win. Strauss 0.30 renames them and their callers to `adct_parishintake_dependencies_*`. The namespaced functions `now`, `t` and `enum_value` take the namespace prefix.
- **Polyfill constants (fatal).** `constant_prefix` renamed the uses of `IDNA_*` and `ICONV_MIME_DECODE_CONTINUE_ON_ERROR`. The polyfills define them only when the extension is missing, so hosts with `intl` or `iconv` would fail with an undefined constant. `extra.strauss.exclude_constants` lists every `symfony/polyfill-*` package, so the real names are kept.

## Consequences
- The adapter relies on ImapEngine's protected connection API, which a minor release could change. The unit tests, the GreenMail job and the release check (a scripted fetch and move through the prefixed library) would catch that.
- The release check now also rejects hard references to `DirectoryTree\`, `Illuminate\` and `Carbon\`.
