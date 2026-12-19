# ADR 0032: AI provenance in review, a re-review rule for AI-filled fields, and an AI and OCR usage report

- Status: Accepted; implemented (E12 phase 2). Builds on 0005, 0021 and 0023.
- Date: 2026-12-14

## Context
The optional AI fallback (ADR 0005, E12.1) fills fields the rule-based parser could not read, and opt-in OCR (ADR 0021) reads poster images. Both are paid, capped third-party calls through `CallGate`. Before this change:

- The candidate already recorded `ai_used`, `ai_provider` and `ai_model` columns and an `ai_fields_filled` list inside `fields`. The AI stage merges only into empty fields (`mergeFields(..., onlyEmpty: true)`), so that list is complete: the AI never overwrites a value the parser read. But no screen showed the list; the detail screen showed only "AI used: model".
- Nothing stopped a publication authority (ADR 0023) from publishing a contact change whose date or time the AI had guessed.
- The only usage record was the `CallGate` daily bucket: one count per service per UTC day, kept for 48 hours, with no provider, model or outcome.

## Decision
- **Provenance stays where it is.** `fields.ai_fields_filled` is the per-field record; no new column. `Core\Review\AiFilledFields` reads it (only fields that still hold a value), names the key fields (title, date, time, venue) and words the warning. A value a person changes leaves the list: the reviewer and dean editor (`CandidateEditValidator`), and the sender's reply with changes (`ReplyWithChanges`). Choosing a directory venue replaces the AI's venue text.
- **Shown everywhere someone decides.** The review queue list and the dean's front-end queue carry the sentence "Filled in by AI, not read by the parser: …"; the shared edit form shows it above the form and marks each AI row "(filled in by AI)"; the detail screen also marks rows of the extracted-fields table and adds "Filled in by AI" and the provider to "How this was parsed". Approval emails, reminders and the emailed approve page label each AI line "(filled in by AI, please check)" (`ApprovalPreview::lines`). The sender's confirmation email and the Confirm page mark the same fields, so a sender (or a dean approving their own event by confirming it) checks the AI's reading of their own message.
- **Re-review rule.** `CandidatePublisher` refuses the publication-authority route (`approved_via = contact_change`) for any candidate whose title, date, time or venue is AI-filled, before the authority is asked. It applies whatever authority is injected, the shipped `ReviewRequiredPublicationAuthority` and the permissive `VerifiedContactPublicationAuthority` alike, and to trusted feeds (ADR 0031). Such a candidate stays in the queue for a dean or reviewer; a recorded dean, reviewer or self decision still publishes it. Bulk approval is not blocked: the list row names the AI fields the approver is ticking.
- **Usage report from a small table, not audit rows or the cap bucket.** The cap bucket has no provider, model or outcome and is pruned after 48 hours; an audit row per call would bloat the audit log and still need aggregation. `adct_pi_provider_usage` holds one row per UTC day (the cap's day), service, provider and model with six counters: requests, failures, timeouts, provider rate limits (HTTP 429), daily-cap hits and cooldown skips. `CallGate::reserve()` counts the request, cap hit or cooldown skip itself; the providers count how a request ended through `CallGate::record()`. `HttpClient::post()` now tells a timeout (cURL error 28) from other transport failures by its exception code. Each count is one upsert; rows older than 100 days are deleted on write; a database error is logged and never fails the call. The **Health** page shows totals per provider and model, then each day, for the last 30 or 90 days.

## Consequences
- Schema version 18 adds `provider_usage` (21 tables).
- When issue #200 lets verified contacts' changes publish, AI-guessed key fields still wait for a person.
- A field the AI filled stays marked until a person changes it; an approver who agrees with the AI's value approves it as it is.
- The report counts what this site asked for. It is not the provider's bill: free models and providers count differently, and a request that timed out may still have been charged.
- OCR has no model, so its rows show the provider only.
