# Architecture

A race has one parent process (the test) and one worker process per
participant. The parent writes the race plan as JSON, starts one
`php artisan raceproof:worker` process per participant, waits until every
worker reports ready, then writes the start marker. Each worker has booted
Laravel before it reports ready. READY/START lines up request entry and
checkpoints line up named places in the code; neither controls the operating
system or the database lock scheduler after release.

```text
Test -> RaceBuilder -> RaceOrchestrator
                         |
                         +-> plan.json
                         +-> local Symfony processes
                               +-> worker p1 -> HTTP Kernel or Queue Worker -> result
                               +-> worker p2 -> HTTP Kernel or Queue Worker -> result
                               +-> worker pN -> HTTP Kernel or Queue Worker -> result
                         +-> checkpoint releases
                         +-> timeline.jsonl
```

## Coordination files

`FileCoordinatorStore` keeps everything under `raceproof.coordinator.path`,
which must be absolute and not a filesystem root. The parent, the workers,
Doctor and `raceproof:clean` resolve the same store through the container.
Worker arguments carry only the run ID and the participant ID, never the path.

A run directory holds `plan.json`, `start.release`, `timeline.jsonl`,
`participants/pN.ready`, `participants/pN.result.json`,
`checkpoints/<name>/pN.reached` and `checkpoints/<name>/release`.

Next to the directory, `<run-id>.lock` marks the run as running. The parent
creates it and takes an exclusive `flock()` before it creates the directory,
and deletes it when the run finishes or is cleaned up. `raceproof:clean` skips
a run whose lock it cannot take. The operating system drops the lock when the
parent process dies, so a crashed run counts as finished. A lock file without
a directory is the leftover of such a crash and is listed as a run, so
`raceproof:clean` removes it. On a file system without file locks the run goes
ahead without the mark, as in 1.0.

- Run IDs are random 128-bit lowercase hex. The parent generates participant IDs
  `p1` to `p100`; overrides are keyed by them.
- Checkpoint names match `[A-Za-z0-9][A-Za-z0-9._-]{0,127}`.
- Files are written to a random temporary file, set to `0600` where supported,
  and renamed into place. Directories are `0700`.
- Workers only read JSON. Closures and PHP serialization never cross the process
  boundary.
- A run is deleted when it did not time out, every registered checkpoint was
  released, every result is present, none has a worker error or exception, and
  the timeline has no warnings (unless
  `runner.cleanup_successful_runs` is false). Every other run is kept.

## Plans

An HTTP plan has one request spec. The race-wide request, auth and bootstrap
specs are defaults; a participant spec can replace the method and URI (always
together, and with their own payload), the payload, identity and bootstrap, and
merge headers and cookies. The parent runs each `forParticipant()` callback at
once and only its validated JSON result goes into `plan.json`.
Workers pick their spec by participant ID.

A plan can also list query checkpoints: a registered checkpoint name and the
query text to match. After START, `QueryCheckpoints` adds a `beforeExecuting`
callback to every database connection, open or opened later, and calls the same
checkpoint handler as `race_point()` before the first matching query of each.
Laravel cannot remove those callbacks; they do nothing once the worker
deactivates.

With `write_hold_wait_ms` set, the same callback also reads each statement with
`SqlStatement`: it records the tables a `SELECT` reads and, before an `INSERT`,
`REPLACE`, `UPDATE` or `DELETE` on one of them, calls the handler with
`write.<table>.<n>`, the worker's n-th held write to that table. Laravel's
queue tables are skipped. These names are not registered, so the orchestrator
finds them with `reachedCheckpoints()` and releases one when every participant
has reached it or has stopped, or when its arrival count has not changed for
the wait. The release event records which of the three it was. Unlike a
registered checkpoint, a write hold is never reported as unreleased.

A queue plan has the connection, the attempt policy and a participant-to-job
class list. The job factory and job payloads stay in the parent.

A bootstrap is a class name plus JSON configuration. The worker resolves it
through the container after plan validation and before READY.

## Queue execution

`QueueConnectionGuard` accepts only clearable `database` or `redis` connections
and runs `DatabaseSafety` on a database queue's own connection.
`QueueRaceDispatcher` creates `raceproof:<run-id>:pN` per participant, checks it
is empty and pushes one job that `QueueJobValidator` accepted. In the worker,
`QueueJobExecutor` reserves its job before READY, waits for START and runs it
through Laravel's `Worker::process()`. Retries are bounded by the attempt policy
and the run deadline. The run-scoped queues are cleared on every path.

## Worker lifecycle

Workers come from a `WorkerProcessFactory` (Symfony Process in production) and
deadlines from an injectable `RaceClock`; tests use in-memory versions of both.

- A worker is not settled when `isRunning()` turns false; the parent always calls
  `wait()` to drain output and reap it.
- If spawning fails, every worker already started is stopped and waited for.
- On run timeout, all running workers are stopped and waited for before results
  are collected.
- Worker stdout and stderr are capped at `capture.worker_output_bytes`.

A worker is an Artisan command that handles one HTTP request, so Laravel would
terminate the application twice: after the response and when the command ends.
`KernelRequestExecutor` clears the terminating callbacks and listeners after the
first, because the application runs them once per request.

An application response, including a rendered 500, is a participant result. An
exception that escapes the executor is captured with its class and redacted
message. Early exit, spawn timeout, run timeout and exit without a result have
their own messages, with the exit code and capped, redacted output when
available. Parent-side failures throw `RaceExecutionFailed` with a partial
`RaceResult`. So does a run whose workers all stopped while a registered
checkpoint had not been reached by every participant: it never released, so
the run did not race.

## Timeline

`timeline.jsonl` ([format](../reports.md#timeline)) is append-only JSON Lines.
Each event is written whole under an exclusive lock, and event IDs are random,
so concurrent writers need no shared counter. File order is append order.
`occurred_at_ns` is `hrtime(true)` in the process that wrote the event; all
workers run on one host, so these values and the start spread share one clock.
Workers record their start time right before they invoke the HTTP kernel or the
job. The reader streams line by line: a blank, partial, malformed, other-run or
unknown-version line becomes a warning and the lines around it are kept.

## Runtime package

ADR 0001 (accepted 2026-07-18, replacing RFC 0001) split the checkpoint API
into `raceproof/runtime`; [checkpoints](../checkpoints.md#why-a-separate-package)
gives the reasons. It lives in `runtime/`, is published to its own repository
by a subtree split (see [releasing](releasing.md)), and contains only
`Checkpoint::sync()`, `race_point()`, the `CheckpointHandler` contract and
`CheckpointActivation`. It needs only PHP 8.2.

The worker command calls `Checkpoint::activate()` after it has validated its
environment and plan; deactivation needs the exact `CheckpointActivation` it got
back. Nothing in a request, header, environment variable, file or network can
activate it. This does not protect against arbitrary PHP running inside the
application, which already controls the process. Bootstrap classes are trusted
test code. `RuntimePackageTest` checks the runtime manifest and runs a no-op
checkpoint in bare PHP.
