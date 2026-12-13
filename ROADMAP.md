# RaceProof roadmap

## Mission

RaceProof aims to become the default Laravel toolkit for turning real intermittent race conditions into controlled, reproducible regression tests.

The north-star metric is the number of real race conditions converted into stable regression tests in real Laravel applications.

## Release gates

A stable v1 requires all of the following:

- a first useful race test can be written in under five minutes;
- independent Laravel workers share a dedicated test database safely;
- explicit checkpoints reliably expose broken behavior and verify the fix;
- failures include actionable participant, timing, status, exception, and artifact evidence;
- MySQL and PostgreSQL run as first-class CI targets;
- critical broken scenarios fail 100/100 repetitions and their fixes pass 100/100;
- the supported matrix, public API, upgrade policy, and security policy are documented;
- at least four complete broken/fixed demonstrations exist.

1.0.0 follows the final audit below and the `1.0.0-rc.1` release candidate.

## Milestones

### v0.1 — quality foundation

- [x] Technical MVP with independent workers, barriers, results, and safety guards
- [x] Enforced 90% line coverage
- [x] Contribution, security, support, review, and issue workflows
- [x] Evidence-backed quality policy and release checklist

### v0.2 — reliable core

- [x] Worker liveness, orphan cleanup, and crash diagnostics
- [x] Actionable console and retained timeline reporting
- [x] Participant bootstrap contract
- [x] Resolve runtime checkpoint packaging without requiring the dev package in production

### v0.3 — database fidelity

- [x] MySQL CI and deterministic broken/fixed scenarios
- [x] PostgreSQL CI and deterministic broken/fixed scenarios
- [x] Coupon, wallet, quote, constraint, lock misuse, and timeout/deadlock examples
- [x] 100-repetition reliability evidence for release-critical scenarios

### v0.4 — developer experience

- [x] Per-participant payload, headers, identity, and setup
- [x] Session, token, and Sanctum authentication coverage
- [x] PHPUnit and Pest documentation
- [x] Human, JSON, and JUnit-compatible reports
- [x] Five-minute guides and troubleshooting playbook
- [x] Idempotent installer and machine-readable child-process diagnostics

### v0.5 — visual evidence

RaceProof Studio and its report archive shipped in this milestone and were
removed before 1.0 to keep the package small. Failures are inspected through the
console failure report, retained run artifacts, and the JSON and JUnit
reporters.

- [x] ~~Opt-in local/testing-only report archive with bounded retention~~ (removed before 1.0)
- [x] ~~Browser-validated responsive Studio dashboard and participant/checkpoint lanes~~ (removed before 1.0)
- [x] Safe PHPUnit/Pest test scaffolding and report inspection commands (the Studio report inspection commands were removed before 1.0)
- [x] ~~Production route, read, and write rejection with redacted JSON export~~ (removed before 1.0 with Studio)
- [x] Isolated Laravel consumer acceptance for installation, auth, CLI, and Studio DX (the Studio checks were removed before 1.0)
- [x] Continuous macOS/Windows consumer smoke and targeted mutation-quality gates

### v1.0 — trusted stable release

- [x] Stable public API and semantic-versioning policy
- [x] Automated tagged releases and Packagist publication
- [x] Four polished end-to-end demonstrations
- [ ] ~~Public beta evidence and adoption gates~~ (dropped before 1.0; 1.0 ships after the final audit and a release candidate instead)
- [x] Final security, compatibility, reliability, and documentation audit ([release audit](docs/maintainers/release-audit.md))

### Enterprise foundations - pre-adoption hardening

Redis coordination and the remote worker transport shipped in 1.0.0-beta.2
and were removed before 1.0 to keep the package small. Workers run as local
processes and coordinate through local files.

- [x] Backend-neutral coordinator lifecycle with fail-closed driver selection (driver selection was removed before 1.0 with the Redis coordinator)
- [x] ~~Redis coordination with atomic operations, namespaces, TTLs, and CI~~ (removed before 1.0)
- [x] ~~Remote worker transport with authenticated, bounded control messages~~ (removed before 1.0)
- [x] Queue race orchestration with explicit job and retry invariants
- [ ] Interleaving exploration and exact schedule controls with honest limits

This track hardens the architecture but does not replace the final audit. Each
new capability requires its own evidence before support claims expand.

## Enterprise sequencing

Bounded database/Redis queue races share orchestration, worker boot,
diagnostics, cleanup, and evidence semantics with HTTP races. Schedule
exploration remains separate so it can be reviewed, rolled back, and evidenced
independently.
