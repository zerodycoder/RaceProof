# Changelog

## [1.1.0] - 2027-01-01

A race can be set up without a `race_point()` call in the application, and
participants can send different requests. Both packages now require PHP 8.3.
[UPGRADING.md](UPGRADING.md) lists the few things to check.
`raceproof/runtime` has no code changes; it is released as 1.1.0 because both
packages share one version.

- `releaseWhenAllReach()` takes an optional `beforeQuery` argument. Each worker
  then stops just before its first query whose SQL contains that text, so a
  race can be set up without a `race_point()` call in the application. An
  unreleased query checkpoint names its query text in the failure. Additive;
  see [checkpoints on a query](docs/checkpoints.md#checkpoints-on-a-query).
- `holdBeforeWrites()` holds every worker before each insert, update or delete
  on a table it read earlier in the same request or job, with no
  `race_point()` call or query text. A hold is released when every worker
  reaches it or has finished, or when no other worker arrives within a wait
  (one second by default), so code that serializes the workers with a lock
  still passes. The failure report names the holds (`write.products.1`) and
  says when one ended after its wait or nothing was held. Additive; see
  [holding before writes](docs/checkpoints.md#holding-before-writes).
- `getJson()`, `putJson()`, `patchJson()` and `deleteJson()` send a race's
  request with that method; before, only `postJson()` existed. Inside
  `forParticipant()`, all five give one participant its own request, so two
  actions can race each other, such as paying and cancelling one order.
  Additive; see
  [different requests per participant](docs/writing-tests.md#different-requests-per-participant).
- Work that a request leaves for after its response runs once per worker:
  `dispatchAfterResponse()` and `dispatch(...)->afterResponse()` jobs,
  `terminating()` callbacks and listeners of Laravel's `Terminating` event.
  Before, each of them ran a second time when the worker process ended, so a
  race could show a duplicate that the application does not have. `defer()` was
  not affected.
- `raceproof:clean` leaves runs that are still running alone and says how many
  it kept. Before, it also deleted the files of a race that was running in
  another process, such as a parallel CI job, and that race then failed with
  `Cannot record timeline event for missing run`. A run whose test process
  died counts as finished and is removed. Each run now has a
  `<run-id>.lock` file next to its directory while it runs.
- Both packages require PHP 8.3 or newer. Security support for PHP 8.2 ended on
  31 December 2026. On PHP 8.2, Composer keeps installing 1.0.1.

## [1.0.1] - 2026-12-13

Two fixes for race tests that passed without racing. Tests that passed only
because of them now fail; see the versioning policy for fixes like these and
[UPGRADING.md](UPGRADING.md) for what to check. `raceproof/runtime` has no code
changes; it is released as 1.0.1 because both packages share one version.

- `assertAllFinished()` fails for a participant with a worker error: a worker
  that crashed, exited early or was stopped at the run timeout, or a queue
  participant that broke the race rules. Before, it only counted results, and
  RaceProof records a result for such a worker too, so a race where only one
  worker really ran could pass. The failure report's `Participants: N/M
  finished` line counts the same way.
- When every worker finished but a checkpoint registered with
  `releaseWhenAllReach()` was not reached by all of them, `run()` throws
  `RaceExecutionFailed` and keeps the run's artifacts. Before, a race whose
  `race_point()` call was removed from the application still passed, without
  the workers waiting for each other. The timeline records a
  `checkpoint.unreleased` event, and the JSON report's `outcome` is `failed`.
- The JSON report's `completed_participants`, the JUnit
  `raceproof.completed_participants` property and the human report count only
  participants that finished. Before, they counted every recorded result, so
  five workers of which four crashed reported five completed.
- The JUnit report adds a `RaceProof.Run` testcase with an `<error>` for each
  checkpoint that was never released, so the run is not green when every
  participant passed.
- A response body longer than `capture.response_body_bytes` is cut on a UTF-8
  character boundary, and a body that is not valid UTF-8 (binary, or another
  encoding) is stored with U+FFFD in place of the invalid bytes. Before, such a
  body failed to encode and the participant became a worker failure. Request
  input in the plan is still encoded strictly, so workers never send other
  bytes than the test gave.
- The README's first test also counts the 409 responses, so a run where the
  losing requests fail with a 500 does not pass.
- Documented that a checkpoint name releases once per run, and that
  `raceproof:clean` also deletes a run that is still running.
- The release audit no longer tracks GitHub issues as release gates. A stable
  tag still needs the verified upgrade from a published release.

## [1.0.0] - 2026-12-13

First stable release. The package code is unchanged since 1.0.0-rc.1.

- The release audit records the verified upgrade from the published
  1.0.0-beta.3 packages to the published 1.0.0-rc.1 packages, so the stable
  release gate no longer blocks 1.0.

## [1.0.0-rc.1] - 2026-12-13

- Rewrote the README around a first test that needs no application changes,
  and removed the generated hero image, demo animation and social preview
  together with the Python script that rendered them.
- The failure report now prints the timeline: one line for the run and one per
  participant, with the time of each start, checkpoint, release, attempt and
  finish in milliseconds from the start of the run. It shows at most 20
  participants and 12 entries per line.
- Removed RaceProof Studio before 1.0 to keep the package small: the local web
  dashboard and its routes, the Studio report archive, the `raceproof:studio`
  and `raceproof:reports` commands, the `--studio` option of `raceproof:clean`,
  the `studio` configuration block with `RACEPROOF_STUDIO_ENABLED`, and the
  `illuminate/routing` dependency it needed. `raceproof:clean` still removes
  retained run artifacts. Inspect failures through the console failure report,
  retained run artifacts, and the JSON and JUnit reporters. See
  [UPGRADING.md](UPGRADING.md).
- Removed remote workers and the Redis coordinator before 1.0 to keep the
  package small: the `raceproof:worker-agent` command, the `worker_transport`
  configuration block with `RACEPROOF_WORKER_TRANSPORT` and every
  `RACEPROOF_REMOTE_*` variable, the `driver` and `redis` keys of the
  `coordinator` block with `RACEPROOF_COORDINATOR_DRIVER` and the
  `RACEPROOF_REDIS_*` coordinator variables, Doctor's `worker-transport` check,
  and the `illuminate/redis` dependency. Workers always run as local processes
  and coordinate through local files. Queue races on database and Redis queue
  connections are unchanged. See [UPGRADING.md](UPGRADING.md).
- Dropped the beta adoption gate (ten invited projects and five adopters): 1.0
  ships after the final audit and a release candidate. Removed the beta
  evidence registry, the `beta:check`, `beta:gate`, and `beta:report` scripts,
  the private-beta runbook and templates, and the adoption gate in the release
  audit. Moved the public API baseline to `tools/api/public-api.json` and the
  release audit definition to `tools/audit/release-audit.json`.
- Rewrote the queue race guide example as a broken and a fixed coupon job. The
  previous invariant counted redeemed coupons on a single row, so it passed even
  when every job redeemed the coupon; the guide now counts redemption records
  (three for the broken job, one for the fixed job).
- The fresh-skeleton check also runs the queue race guide's broken and fixed
  races on PHP 8.4 or newer, against a separate SQLite queue database.
- Merged the documentation into eight guides in `docs/` (getting started,
  writing tests, checkpoints, queue races, reports, database setup,
  troubleshooting, safety and support) and maintainer notes in
  `docs/maintainers/`. The generated release audit moved to
  `docs/maintainers/release-audit.md`, and the runtime package ADR and RFC are
  summarized in the architecture notes.

## [1.0.0-beta.3] - 2026-12-01

- Added bounded Laravel database/Redis queue race orchestration with one
  run-scoped queue and distinct `ShouldQueue` job per participant, native worker
  execution and retries, fail-closed job/connection validation, exact cleanup,
  queue-aware redacted evidence, real consumer/Redis CI, and
  MySQL/PostgreSQL invariants.
- Added a `queue.reservation_timed_out` timeline event that records why a queue
  participant stopped waiting for its job: poll and failure counts, the last
  redacted reservation error, and the queue's pending, delayed, and reserved
  job counts.

## [1.0.0-beta.2] - 2026-11-29

- Allowed `symfony/process` 8 so `raceproof/laravel` installs into a fresh
  Laravel 13 application on PHP 8.4 or newer, where the documented
  `composer require` previously failed against the skeleton's locked Symfony
  Process 8.
- Added a fresh-skeleton CI job that creates the newest Laravel 13 application
  on PHP 8.3 and 8.5, installs both packages with the documented constraints and
  without `--with-all-dependencies`, and runs the five-minute guide's broken and
  fixed overselling races.
- Counted race-result assertions for PHPUnit and Pest, so a test that only
  asserts on the race is no longer reported as risky and passes under
  `failOnRisky`. Generated PHPUnit race tests no longer need
  `addToAssertionCount()`.
- Removed an unreachable `false` check on `SplFileObject::fgets()` in the file
  coordinator timeline reader that newer PHPStan releases reject.
- Added an opt-in authenticated remote worker transport with static agent
  routing, HMAC-signed expiring controls, atomic replay protection, bounded
  capacity/liveness/shutdown/output state, Redis-aligned participant timing,
  Doctor diagnostics, and real two-agent consumer CI evidence while preserving
  local execution as the default and rollback path.
- Added single-node Redis coordination with atomic idempotent lifecycle
  transitions, ordered evidence, bounded TTL retention, credential-safe
  diagnostics, file/Redis contract parity, a real Redis CI service, and an
  independent multi-process consumer check.
- Added a fail-closed coordinator driver boundary that keeps the file backend as
  the safe default, resolves the same backend in parent and worker processes,
  removes backend details from worker command arguments, and exposes
  backend-neutral health, cleanup, and artifact capabilities.
- Added a fail-closed published-upgrade rehearsal that installs the real
  `v1.0.0-beta.1` packages from Packagist, upgrades both packages to distinct
  candidate artifacts, and repeats the same Doctor/runtime/race smoke contract.
- Added a safety-first private-beta onboarding packet with pinned prerelease
  installation, fail-closed preflight, bounded evidence handoff, cleanup
  guidance, and release-status wording aligned across security documentation.
- Expanded the strict mutation gate from four fail-closed boundary classes to
  nine risk-selected safety, orchestration, coordination, and report-projection
  classes, with behavioral lifecycle assertions for exact timeout boundaries,
  checkpoint cohorts, redacted early-exit evidence, and missing-result output.

## [1.0.0-beta.1] - 2026-07-26

- Made the targeted mutation command select the same four release-critical
  files on Windows and POSIX shells, and taught the strict checker to accept
  Pest's compact output without ignoring timeouts or malformed totals.
- Prepared the first shared Laravel/runtime beta metadata with compatible
  prerelease constraints and automatic independent-consumer alignment.
- Added continuous independent-consumer smoke jobs on GitHub-hosted macOS and
  native Windows plus an artifact-backed 80% targeted mutation-quality gate for
  fail-closed environment, database, worker-process, and credential-redaction
  boundaries; its strict score counts timeouts in the denominator instead of
  accepting them as tested mutants.
- Added an idempotent `raceproof:install` workflow and versioned JSON/child
  process modes for `raceproof:doctor`, without automatically changing
  application environment files.
- Made release preparation align copy-ready Laravel and runtime installation
  constraints for beta, release-candidate, and stable versions.
- Added an isolated Laravel 12 consumer application that verifies package
  discovery, participant/authentication modes, a real multi-process database
  invariant, CLI workflows, and Studio HTTP behavior in its own dependency
  tree.
- Fixed the PHPUnit and Pest scaffolds and README example to call the global
  `race()` helper without an invalid namespaced function import.
- Added the opt-in local/testing-only RaceProof Studio with bounded redacted
  report retention, responsive participant/checkpoint timelines, JSON export,
  report inspection commands, and PHPUnit/Pest test scaffolding that keeps
  execution and assertions code-first.
- Prepared the public project surface with a redesigned README, tested demo
  assets, documentation map, MIT licensing guide, citation metadata, and a
  checksum-verified worktree/history secret-scan gate.
- Made external release-gate issue references portable across repository
  migration while preserving the exact gate identities, order, uniqueness,
  evidence status, and fail-closed stable-release behavior.
- Froze the v1 public API candidate with a reflection-backed signature guard and
  published semantic-versioning, deprecation, and upgrade policies.
- Added reproducible dual-package artifacts, clean artifact installation,
  signed-checksum/provenance release automation, ordered runtime splitting,
  Packagist polling, and a fail-closed rollback runbook.
- Added a private-beta invitation/feedback/consent kit, a bounded anonymized
  evidence registry, and fail-closed validation/reporting without claiming
  invitations or adoption that have not occurred.
- Added a dependent pre-release audit job, pinned CI action references,
  compatibility/maintenance/limitations policies, and an executable
  mutation-risk registry while keeping external release blockers explicit.
- Added per-participant payload, header, cookie, token, session, Sanctum identity, and bootstrap overrides with real multi-process authentication coverage.
- Added a stable schema-v1 evidence model with bounded human, JSON, and JUnit reporters.
- Added an executable Pest 3 workflow to the supported PHP/Laravel CI matrix.
- Published a tested five-minute guide, a troubleshooting decision guide, an evidence-based platform matrix, and four executable MySQL/PostgreSQL broken/fixed demonstrations.
- Added deterministic MySQL 8.4 and PostgreSQL 17 CI scenarios with 100/100 critical broken/fixed evidence.
- Added JSON-safe class-based participant bootstrap and the standalone zero-framework `raceproof/runtime` checkpoint package with an accepted packaging ADR.
- Added deterministic worker lifecycle management with injectable process/clock contracts, mandatory wait/reap behavior, bounded worker output, and distinct failure diagnostics.
- Added a versioned append-only event timeline, concurrent/malformed-write recovery, credential redaction, actionable failure reports, and partial evidence on parent-side failures.

- Added professional contribution, security, support, issue, and review workflows.
- Added an enforced 90% coverage gate and expanded CI quality checks.

- Added the technical MVP package foundation.
- Added independent Artisan workers and kernel-mode HTTP execution.
- Added file-backed READY, START, and named checkpoint barriers.
- Added `RacePoint`, result aggregation, assertions, timeout handling, and retained failure artifacts.
- Added environment/database safety checks and doctor/cleanup commands.
- Added real multi-process checkpoint and broken/fixed overselling integration tests.
