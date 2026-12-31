# Upgrading RaceProof

RaceProof 1.0.0 is the first stable release. Signed packages from
`v1.0.0-beta.1` on are published on GitHub and Packagist.

## Before you upgrade

- Application checkpoints belong to `raceproof/runtime` in production
  `require`; keep `raceproof/laravel` in `require-dev`.
- Use `race_point()` or `RaceProof\Runtime\Checkpoint::sync()` in application
  code. The Laravel facade and internal activation bridge are not part of the
  frozen v1 contract.
- Treat JSON and timeline `schema_version` independently from the Composer
  package version.
- Review [the frozen public API](docs/maintainers/api-and-versioning.md), [versioning policy](docs/maintainers/api-and-versioning.md#versioning),
  and [checkpoint guide](docs/checkpoints.md) before upgrading.

Every future release section must list required code/configuration changes,
deprecated paths, and safe rollback constraints. "No migration required" must
be stated explicitly when true.

### From 1.0.1 to 1.1.0

1.1 needs PHP 8.3 or newer; on PHP 8.2, stay on 1.0.1. Update both packages,
the runtime first, because `raceproof/laravel` 1.1 needs `raceproof/runtime`
1.1:

```bash
composer require raceproof/runtime:^1.1
composer require raceproof/laravel:^1.1 --dev
```

Configuration and application code stay as they are, and the new methods are
optional. Check these points:

- Work that a request leaves for after its response, such as a job from
  `dispatchAfterResponse()`, now runs once per worker instead of twice. A test
  that expects the second run has to expect one now.
- `raceproof:clean` leaves runs that are still running alone. A script that
  calls it while another test run is active no longer removes that run's files.
- `1.0.x` gets no more fixes; see the [security policy](SECURITY.md).
- Deprecated paths: none.
- Rollback: remove calls to the methods and arguments added in 1.1 (listed in
  the [changelog](CHANGELOG.md)), then require `raceproof/laravel:1.0.1` first
  and `raceproof/runtime:1.0.1` after it.

### From 1.0.0 to 1.0.1

No code or configuration change is required. Update both packages together:

```bash
composer require raceproof/runtime:^1.0
composer require raceproof/laravel:^1.0 --dev
```

1.0.1 fixes race tests that passed without racing, so a test that passed on
1.0.0 may now fail. That failure is real: the race did not run as written.

- `assertAllFinished()` fails when a worker crashed, exited early, was stopped
  at the run timeout, or broke the queue race rules. The failure names the
  participant and its error.
- `run()` throws `RaceExecutionFailed` when every worker finished but a
  checkpoint registered with `releaseWhenAllReach()` was not reached by all of
  them. Check that the application still calls `race_point()` with that name
  and that every participant gets that far; the statuses in the message show
  where they stopped. The run's artifacts are kept.
- The JUnit report adds a `RaceProof.Run` testcase with an error for each such
  checkpoint, so CI that counts testcases sees one more per checkpoint.
- The JSON report's `completed_participants` and the JUnit property of the same
  name no longer count participants with a worker error.
- A response body that is not valid UTF-8 is stored with U+FFFD in place of the
  invalid bytes instead of making the participant a worker failure.
- Deprecated paths: none.
- Rollback: require both packages at `1.0.0` again. The tests that 1.0.1 fails
  will pass again without racing, so treat a rollback as temporary.

### From 1.0.0-rc.1 to 1.0.0

No migration required: the code is unchanged. Update both packages together:

```bash
composer require raceproof/runtime:^1.0
composer require raceproof/laravel:^1.0 --dev
```

- Deprecated paths: none.
- Rollback: require both packages at `1.0.0-rc.1` again.

### From 1.0.0-beta.3 to 1.0

RaceProof Studio, the remote worker transport, and the Redis coordinator are
removed to keep the package small. These changes ship in 1.0.0 (and in
1.0.0-rc.1); update both packages together:

```bash
composer require raceproof/runtime:^1.0
composer require raceproof/laravel:^1.0 --dev
```

#### Studio

- Required changes: remove `raceproof:studio`, `raceproof:reports`, and
  `raceproof:clean --studio` from scripts and CI steps. These commands and the
  option no longer exist. `raceproof:clean` without options still removes
  retained run artifacts.
- Configuration: delete the `studio` block from a published
  `config/raceproof.php` and remove `RACEPROOF_STUDIO_ENABLED` from `.env`,
  `.env.testing`, and CI settings. Both are ignored now.
- The `/raceproof` routes are no longer registered, and the old archive
  directory (`storage/framework/raceproof-studio` by default) is no longer read
  or written. Delete it.
- Inspect failures in the console failure report, the retained run artifacts,
  and the [JSON and JUnit reporters](docs/reports.md).

#### Remote workers and the Redis coordinator

- Required changes: stop every `raceproof:worker-agent` process and remove it
  from scripts, CI steps, and process supervisors. The command no longer
  exists. Workers always run as local processes on the machine that runs the
  test, and they always coordinate through local files under
  `raceproof.coordinator.path`.
- Configuration: delete the `worker_transport` block and the `driver` and
  `redis` keys of the `coordinator` block from a published
  `config/raceproof.php`. Remove `RACEPROOF_COORDINATOR_DRIVER`,
  `RACEPROOF_REDIS_CONNECTION`, `RACEPROOF_REDIS_NAMESPACE`,
  `RACEPROOF_REDIS_TTL_SECONDS`, `RACEPROOF_REDIS_POLL_INTERVAL_MS`,
  `RACEPROOF_WORKER_TRANSPORT`, and every `RACEPROOF_REMOTE_*` variable from
  `.env`, `.env.testing`, and CI settings. They are ignored now, so a setup
  that still selects `redis` or `remote` runs with local files and local
  workers instead of failing.
- RaceProof no longer reads, cleans, or writes the keys that the Redis
  coordinator and remote agents stored. They expire at the TTL that was
  configured for them.
- Doctor no longer reports a `worker-transport` check. Drop that ID from any
  script that reads `raceproof:doctor --json`.
- Queue races are unchanged. A `redis` queue connection is configured in
  `config/queue.php`, not through the removed coordinator settings, and keeps
  working. The package no longer requires `illuminate/redis`; Laravel
  applications already include it.

#### Deprecation and rollback

- Deprecated paths: none. Studio, remote workers, and the Redis coordinator are
  removed without a deprecation period.
- Rollback: require both packages at `1.0.0-beta.3` again. A published
  configuration without the `studio` and `worker_transport` blocks stays valid
  there. If the published `coordinator` block no longer has its `driver` key,
  put back `'driver' => env('RACEPROOF_COORDINATOR_DRIVER', 'file'),` or
  republish the configuration, because 1.0.0-beta.3 fails every race without
  it.

### From 1.0.0-beta.2 to 1.0.0-beta.3

Update both packages together:

```bash
composer require raceproof/runtime:^1.0.0-beta.3@beta
composer require raceproof/laravel:^1.0.0-beta.3@beta --dev
```

- Required changes: none. The published configuration is unchanged since
  beta.2.
- No migration required for [queue race orchestration](#queue-race-orchestration),
  which is additive: HTTP races are unchanged and queue races need their own
  dedicated connection.
- Deprecated paths: none.
- Rollback: require both packages at `1.0.0-beta.2` again after removing any
  queue races from the test suite.

### Queue race orchestration

Queue races are additive and require no migration for existing HTTP races.
Applications that use them must provide an explicitly named clearable
`database` or `redis` connection in `config/queue.php`; RaceProof does not
publish or select one automatically. Database queues also require Laravel's
normal committed jobs table in a disposable database visible to child workers.

Replace neither application queue workers nor production queue configuration.
Pass the dedicated connection to `RaceBuilder::queue()` and keep job-owned
connection, queue, delay, uniqueness, encryption, chain/batch, after-commit,
retry, and timeout policy out of the participating jobs. Configure the bounded
RaceProof policy with `queueAttempts()` instead. Review
[the queue race guide](docs/queues.md) before enabling a Redis queue.

To roll back, stop creating queue races, allow active runs to settle, clear only
recorded run-scoped queues if automated cleanup failed, and return those tests
to the HTTP builder. No RaceProof database migration or queue-wide purge is
required.

### From 1.0.0-beta.1 to 1.0.0-beta.2

Update both packages together:

```bash
composer require raceproof/runtime:^1.0.0-beta.2@beta
composer require raceproof/laravel:^1.0.0-beta.2@beta --dev
```

- Required when `config/raceproof.php` was published from beta.1: add the
  coordinator `driver` key described in
  [coordinator driver configuration](#coordinator-driver-configuration), or
  republish the file. Without it every race fails closed with
  `Configuration [raceproof.coordinator.driver] must be a string.`
- No migration required for
  [Symfony Process 8](#symfony-process-8),
  [counted race assertions](#counted-race-assertions), or the default local
  [worker transport](#worker-transport-configuration).
- Deprecated paths: none.
- Rollback: require both packages at `1.0.0-beta.1` again. A published
  configuration file with the extra `driver`, `redis`, and `worker_transport`
  keys remains valid for beta.1, which ignores them. Clean retained Redis runs
  first if the Redis coordinator was selected.

### Symfony Process 8

No migration required. `raceproof/laravel` now accepts `symfony/process`
`^7.2 || ^8.0`. Existing applications keep their locked Symfony Process 7
release until they choose to update it; Composer resolves Symfony Process 8 only
on PHP 8.4 or newer. Applications that installed the beta with
`--with-all-dependencies` only to downgrade Symfony Process can drop that
workaround. To roll back, require `symfony/process:^7.2` in the application.

### Counted race assertions

No migration required. Race-result assertions now reach the PHPUnit assertion
counter, which Pest also uses, and failures still throw
`RaceAssertionFailed`. Tests generated by an earlier `make:race-test` contain
`$this->addToAssertionCount(4);`; it still works but now counts those
assertions twice, so it can be deleted. Rolling back the package restores the
previous count and the risky report for race-only tests.

### Coordinator driver configuration

This section applies up to 1.0.0-beta.3. The `driver` and `redis` keys were
removed before 1.0; see [From 1.0.0-beta.3 to 1.0](#from-100-beta3-to-10).

The default coordinator remains local files and requires no application change
when the published configuration is current:

```php
'coordinator' => [
    'driver' => env('RACEPROOF_COORDINATOR_DRIVER', 'file'),
    'path' => storage_path('framework/raceproof'),
    'redis' => [
        'connection' => env('RACEPROOF_REDIS_CONNECTION', 'default'),
        'namespace' => env('RACEPROOF_REDIS_NAMESPACE', 'raceproof'),
        'ttl_seconds' => (int) env('RACEPROOF_REDIS_TTL_SECONDS', 86_400),
        'poll_interval_ms' => (int) env('RACEPROOF_REDIS_POLL_INTERVAL_MS', 5),
    ],
],
```

Applications with a previously published configuration file must add the
`driver` key before adopting a version that includes pluggable coordination.
Add the nested `redis` keys before selecting that driver. Missing, malformed,
empty, or unknown values fail closed. The file path must be absolute and cannot
target a filesystem root.

Redis coordination requires a named single-node connection under
`database.redis` and either `ext-redis` or `predis/predis`. Selecting Redis alone
does not enable remote execution. Existing file runs are not migrated. To roll
back, clean retained Redis runs, select `file`, clear Laravel's configuration
cache, and rerun Doctor; otherwise the Redis keys expire at their bounded TTL.

### Worker transport configuration

This section applies up to 1.0.0-beta.3. The remote worker transport was
removed before 1.0; see [From 1.0.0-beta.3 to 1.0](#from-100-beta3-to-10).

The default worker transport remains local Symfony processes, so existing
applications require no migration:

```php
'worker_transport' => [
    'driver' => env('RACEPROOF_WORKER_TRANSPORT', 'local'),
    'remote' => [
        // Publish the complete current configuration before selecting remote.
    ],
],
```

Remote execution is opt-in and requires the Redis coordinator, a strong secret,
and a static agent list. Older published configuration files must be republished
or manually aligned with `config/raceproof.php` before setting
`RACEPROOF_WORKER_TRANSPORT=remote`; every missing or malformed bound fails
before orchestration. The remote worker guide that described the complete keys,
agent startup, secret rotation, timing limits, and CI preflight was removed
with the transport.

To roll back worker placement, stop new runs, let active remote workers settle,
set `RACEPROOF_WORKER_TRANSPORT=local`, stop agents, clear configuration caches,
and rerun Doctor. Coordinator data does not require migration; remote control
state expires at its configured TTL.

## Published upgrade rehearsal

Maintainers can exercise the current upgrade control with:

```bash
composer release:upgrade-dry-run
```

The command creates an isolated Laravel application without RaceProof path
repositories, installs exact `v1.0.0-beta.1` packages (or
`RACEPROOF_UPGRADE_BASELINE`) from Packagist, records their immutable
source/dist references, and runs a bounded Doctor/runtime/race smoke. It then
builds candidate archives from the current source commit, upgrades both packages
together through a Composer artifact repository, and repeats the same smoke. The
candidate version is `RACEPROOF_UPGRADE_CANDIDATE`, else
`RACEPROOF_RELEASE_DRY_RUN_VERSION` (the release workflow sets it to the tag's
version), else the version `prepare.php` wrote into `composer.json`.

Bounded machine-readable output is written to
`build/release/upgrade/<candidate>/evidence.json`. Generated applications,
archives, locks, and evidence stay outside version control.

This is a repeatable rehearsal of the control, not release evidence by itself.
The release PR must rerun it on the exact candidate commit and version, review
the applicable migration and rollback notes, and only then update the
[release audit](docs/maintainers/release-audit.md). Repackaging one source tree as both
the baseline and candidate remains prohibited.
