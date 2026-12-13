# Release audit status

This reproducible audit runs before every release. It inventories executable controls, supported evidence, policies, artifact checks, and external gates from [`tools/audit/release-audit.json`](../../tools/audit/release-audit.json). It does not approve a release by itself: a stable tag also needs `composer release:gate` and the release workflow to pass.

Audit definition prepared: 2026-12-13

## Automated controls and mutation-risk hotspots

| Control | Mutation hotspot | Scope | Test methods |
| --- | --- | --- | ---: |
| `environment-database-safety` | yes | Production refusal, explicit local opt-in, open transactions, shared SQLite, and exact database allowlists. | 11 |
| `worker-lifecycle` | yes | Spawn failures, early exits, timeouts, stop/wait ordering, orphan prevention, cleanup, and retained failure evidence. | 13 |
| `redaction-reporting` | yes | Credential patterns, invalid UTF-8, byte bounds, response/report projection, and valid JSON/XML after redaction. | 12 |
| `coordination-integrity` | yes | Parent and worker processes share one file coordinator, credential-safe process arguments, atomic file transitions, ordered timeline recovery, and cleanup boundaries. | 12 |
| `queue-race-orchestration` | yes | Fail-closed database/Redis queue selection, distinct job cardinality, native bounded retries, reservation-before-release, exact run-scoped cleanup, redacted evidence, and real engine/consumer CI. | 29 |
| `production-runtime-boundary` | yes | Capability-scoped activation and a framework-free, process-free production no-op runtime. | 2 |
| `release-supply-chain` | yes | Reproducible consumer archives, a real published-beta upgrade rehearsal, pinned workflow actions, runtime-first publication, signatures, provenance, and clean artifact installation. | 4 |
| `published-contracts` | no | Frozen API signatures, documentation links, executable examples, and package-content boundaries. | 2 |
| `consumer-acceptance` | no | Clean Laravel installation, idempotent setup, child-process diagnostics, package discovery, participant identity, authentication, CLI workflows, and real HTTP/database/Redis queue races. | 4 |

These entries identify mutation-sensitive branch, timeout, cleanup, redaction, serialization, and packaging decisions and bind each one to named tests. CI additionally enforces an 80% strict covered-code mutation score for twelve selected safety, redaction, worker-lifecycle, orchestration, file-coordination, queue-lifecycle, and report-projection classes through `composer test:mutation`; timeouts remain in its denominator and are never accepted as tested mutants. This remains targeted evidence, so do not claim a repository-wide mutation score.

## Compatibility evidence

| Dimension | Continuously verified evidence |
| --- | --- |
| PHP | 8.2, 8.5 |
| Laravel | 12, 13 |
| Database | mysql:8.4, pgsql:17 |

Platform levels:

- Ubuntu Linux: continuous.
- WSL2: development.
- macOS: best-effort.
- Native Windows: experimental.

GitHub-hosted macOS and native Windows runners continuously execute the independent PHP 8.4 consumer smoke. Database release evidence remains specific to Ubuntu.

The exact meaning and boundaries of these levels are in [the compatibility policy](../safety.md#platforms).

## Published policies

| Policy | Document |
| --- | --- |
| compatibility | [`docs/safety.md`](../safety.md) |
| upgrade | [`UPGRADING.md`](../../UPGRADING.md) |
| security | [`SECURITY.md`](../../SECURITY.md) |
| maintenance | [`docs/maintainers/releasing.md`](releasing.md) |
| known limitations | [`docs/troubleshooting.md`](../troubleshooting.md) |

## Artifact paths

- Fresh install from deterministic Laravel/runtime ZIP artifacts: **automated** by `composer release:dry-run`.
- Upgrade from a previously published artifact: **verified-from-published-artifacts**. An application upgraded both packages from the published `v1.0.0-beta.3` to the published `v1.0.0-rc.1` from Packagist and passed the same Doctor, runtime no-op and race smoke before and after the upgrade.

## External release gates and outcome

| Gate | Tracking issue | Status |
| --- | ---: | --- |
| `public-package-publication` | [#2](https://github.com/zerodycoder/RaceProof/issues/2) | verified |
| `stable-release` | [#4](https://github.com/zerodycoder/RaceProof/issues/4) | blocked |

Package publication gate #2 is **verified**. A stable tag needs a verified upgrade from a published release, which `composer release:gate` checks. Issue #4 tracks the 1.0 release and is closed after it is published; it is reported here but is not a pre-publication check.
