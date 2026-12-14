# Documentation

Design and knowledge for the ADCT parish intake plugin. The code is the source of truth; these pages explain it.

| Document | What it covers |
|---|---|
| [Architecture](architecture.md) | The flow, the feature folders under `src/`, jobs, mail, the security model |
| [Data model](data-model.md) | Tables, the event post type, state machines, retention |
| [Development guide](development.md) | Local setup, building the zip, rules, where things are, definition of done |
| [Testing](testing.md) | Test layers, fixtures, integration checks, release checks |
| [Decisions (ADRs)](decisions/README.md) | Why things are built the way they are |
| [Backlog](parish-intake-project-backlog.md) | What is done, what is open (Phases 2 and 3), follow-ups |
| [Phase 3 channels](phase-3-channels.md) | Web feeds (built), Facebook and WhatsApp (designed): adapter shape, batching, "found on X, publish?", duplicate linking, what each channel needs |
| [Hosting environment](hosting-environment.md) | xneelo limits and what follows from them |
| [Operator guide](operator-guide.md) | For administrators and intake staff: setup, the daily routine, what to do about each problem |
| [Approver guide](approver-guide.md) | One page for a dean or archdiocese reviewer |
| [Parish submission guide](parish-submission-guide.md) | One page for whoever writes the parish's event email |
| [Parser findings from real samples](parser-samples.md) | What real bulletins and posters showed; fixture and privacy rules |
| [Anonymising parser fixtures](fixture-anonymisation.md) | How to turn a real message into a safe fixture |
| [Seed data](../data/seed/README.md) | Deaneries and parishes (124) for the directory import |
| [Reviews](reviews/) | Dated reviews, kept as records: [2026-09 initial plan review](reviews/2026-09-initial-plan-review.md), [2026-12 design and code review](reviews/2026-12-design-review.md) (the review that led to the lean rewrite) |

When behaviour or design changes, update the matching document in the same PR. Record new decisions as an ADR.
