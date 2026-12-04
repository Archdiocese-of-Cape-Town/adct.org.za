# ADR 0026: One baseline schema until the first release

- Status: Accepted
- Date: 2026-12-04
- Supersedes: points 1–3 of [ADR 0016](0016-pre-release-schema-changes.md). Point 4 still applies (after the first release, every schema change needs a tested migration that keeps data).

## Context
ADR 0016 kept the step-by-step migration runner and its eleven steps for pre-release work. It also required new steps for any installation whose data had to survive. That machinery came to 22 source files plus migration tests, a 600-line test that only checked version numbers in prose, and about 600 lines of upgrade-path checks in the integration harness. All of it protected upgrades between pre-release builds.

In December 2026 the owner confirmed that no installation holds data that must survive: every test, preview and staging site can be rebuilt. The step-by-step chain was therefore protecting nothing.

## Decision
- `Core\Database\SchemaDefinitions` is the only schema. `SchemaDefinitions::VERSION` is **12**: the folded baseline after the retired steps 1–11.
- `WordPress\Database\SchemaInstaller` runs `dbDelta` over every definition on activation and on `admin_init`, then records the version in `adct_pi_db_version`. It behaves as follows:
  - **Version 0 or no table:** fresh install.
  - **Version 11:** the final shape of the retired chain, which equals the baseline. The tables are re-applied without loss and the site is re-stamped as 12.
  - **Any other version:** reported in an admin notice and left untouched. The operator installs on a fresh database. Nothing is ever dropped or altered.
- Until the first non-prerelease release, a schema change edits `SchemaDefinitions` and raises `VERSION`. It needs no migration class. A site on the previous number gets the notice.
- From the first release on, ADR 0016 point 4 applies again. The released schema becomes the baseline, and ordered, tested, data-keeping migrations are added. The migration runner is brought back then, built for the real upgrade paths, not the pre-release ones.

## Consequences
- 22 source files and about 2,500 lines of migration code and tests are removed.
- Disposable sites on any version except 11 must be rebuilt after updating. The notice says so in plain language.
- If any site starts holding data that must survive before the first release, this ADR no longer fits. That site needs a tested migration before its next schema change, exactly as ADR 0016 point 3 required.
