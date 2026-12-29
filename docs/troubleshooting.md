# Troubleshooting

Start with the first thing that fails. Later errors are often caused by an
earlier setup problem.

## Run Doctor

```bash
php artisan raceproof:doctor --self-test --env=testing
```

Doctor checks the environment and database guards, `proc_open`, the PHP binary
and that the run directory (`raceproof.coordinator.path`) can be written.
`--self-test` also boots a second Laravel process the way a worker does, so it
catches problems with the PHP binary, package discovery or configuration that
only show up in child processes. `--json` prints check IDs and redacted
messages, without environment values:

```json
{
  "schema_version": 1,
  "ok": true,
  "checks": [
    {
      "id": "laravel-child-process",
      "label": "Laravel child process",
      "status": "pass",
      "message": null
    }
  ]
}
```

The check IDs are `environment-safety`, `database-safety`, `proc-open`,
`php-binary`, `coordinator-writable` and, with `--self-test`,
`laravel-child-process`.

## RaceProof refuses to start

`RaceProof is disabled.` or `RaceProof only runs in testing by default.` The
process does not run with `APP_ENV=testing`. Run the tests or Doctor with the
testing environment and set `RACEPROOF_ENABLED=true`. In production RaceProof
never runs. See [safety](safety.md).

`RaceProof cannot start while the test connection has an open transaction.`
Remove `RefreshDatabase`, `DatabaseTransactions` or any open transaction from
the test and commit your setup first.

`Database [...] is not in RACEPROOF_ALLOWED_DATABASES.` Compare `DB_DATABASE`
with the allowlist character by character; for SQLite, use the file path. Do
not turn the check off to make a test pass. See [database setup](database.md).

`SQLite in-memory databases cannot be shared by RaceProof worker processes.`
Use a SQLite file or a server database.

`could not find driver` Enable `pdo_mysql` or `pdo_pgsql` for the PHP binary
that runs the tests.

## Workers do not get ready

`Worker [p1] exited before the start barrier` ends with the worker's output,
cut to `capture.worker_output_bytes`. If that is not enough, run Doctor with
`--self-test`, which starts a child process the same way, and check the
application log.

`Only 0/2 workers became ready before the spawn timeout.` Check that
`proc_open` is enabled, the PHP binary works, Composer dependencies are
installed, and nothing (antivirus, process policy) blocks new processes.
`raceproof.runner.spawn_timeout_ms` is 10 seconds by default.

`Race plan [...] does not exist.` The worker looked in another run directory.
Clear Laravel's config cache (`php artisan config:clear`) and make sure the test
and the workers load the same environment and `raceproof.coordinator.path`.

On Windows, use an absolute PHP path and reproduce with Doctor first. Windows
support is experimental.

## Workers do not reach the checkpoint

The route may return, throw or fail authorization before `race_point()`. Look
at each participant's status in the failure report. Checkpoint names must match
exactly, and the runtime package must be installed in the application that
calls `race_point()`. A run that waits at a checkpoint until it times out shows
the checkpoint as `blocked` in the failure report.

If every worker finished but not all of them reached a registered checkpoint,
`run()` throws `RaceExecutionFailed` with `Checkpoint [...] was reached by N/M
participants, so it was never released.` Either `race_point()` no longer runs
on that path, or the participants left the route before it: the statuses in
the report show where they stopped. When only some of them leave early, the
ones at the checkpoint wait there until the run times out.

For a query checkpoint the message names the query text. If no worker reached
it, compare that text with the SQL the endpoint runs, for example from
`DB::listen()` or Telescope; see
[checkpoints on a query](checkpoints.md#checkpoints-on-a-query).

A checkpoint after a lock is taken times out the same way: the worker holding
the lock waits at the checkpoint and the others wait for the lock. Move it
before the lock; see [checkpoints and locks](checkpoints.md#checkpoints-and-locks).

With `holdBeforeWrites()` no hold fails the run: a hold not every worker
reaches ends after its wait. If broken code passes anyway, read the
`Coordination:` line of the report. `no write to a table read before was held`
means the endpoint wrote nothing to a table it read first; a hold `released
when no other participant came` on broken code means the workers reached it
further apart than the wait. See
[holding before writes](checkpoints.md#holding-before-writes).

## Workers do not see the same data

If the test sees rows and the workers do not, an open transaction or a
`RefreshDatabase` trait is hiding them. If workers use different settings than
the test, the settings came from `config()->set()`; move them to the
environment or a [bootstrap class](writing-tests.md#bootstrap-a-participant).
The same goes for fakes such as `Storage::fake()`; see
[jobs, files and fakes](writing-tests.md#jobs-files-and-fakes).
If a database in Docker is reachable from your shell but not from the workers,
test the exact `DB_HOST` and port from PHP.

## The broken test sometimes passes

Move the checkpoint directly after the read that goes stale, and make sure
every participant reaches it. Do not use `sleep()` instead of a checkpoint.
If the fixed test has the right statuses but wrong data, assert the database
state and every side effect, not only status codes.

## Authentication does not work in workers

Sessions, guard tokens and Sanctum tokens must be saved in shared storage before
`run()`. Check the participant's request settings in
[writing tests](writing-tests.md#authentication). Do not log raw cookies or
tokens.

## Queue races

`Queue races require an explicitly configured database or redis queue
connection.` The connection, or `queue.default`, uses another driver.
`Queue jobs must not define their own ...` The job sets its own connection,
queue, delay, retry or timeout policy; see [queues](queues.md#rules). A job that
is never reserved usually means the `jobs` table is missing, the workers use
another database, or an outside `queue:work` took the `raceproof:<run-id>:pN`
job.

## Limits

RaceProof holds workers at the start and at checkpoints. After release, the
operating system and the database decide the order. It does not search an
application for races: it runs the requests and jobs you give it, and
`holdBeforeWrites()` only finds read-then-write points in the database inside
them. It cannot replay an exact schedule or prove that a race does not exist.
It is a tool for regression tests, not for load tests or benchmarks.

All workers run on the machine that runs the test and share one local run
directory. If the host dies during a run, remove what is left with
`php artisan raceproof:clean`.

Queue races support Laravel's `database` and single-node `redis` queues only,
with the job rules in [queues](queues.md#rules). Queue statuses such as `204`
are RaceProof's own outcome codes, not HTTP responses.

Redaction catches known credential patterns, not every secret in your
application. See [what RaceProof writes to disk](safety.md#what-raceproof-writes-to-disk).

If you still cannot find the cause, open a GitHub issue with the RaceProof, PHP
and Laravel versions, the OS, the PHP binary path, whether the project sits on a
network drive, the database, the failure report with secrets removed, and a
small route and test that show the problem.
