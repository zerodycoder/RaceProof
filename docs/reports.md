# Reports

## The failure report

A failed RaceProof assertion ends its message with the run's failure report.
`$result->failureReport()` returns the same text:

```text
Expected status 201 1 time(s); observed 3.

RaceProof run c86cb7cefd28793246779b9aef5c2610
Participants: 3/3 finished; 0 failed; timed out: no.
Timing: 96.29 ms total; 0.06 ms start spread.
Statuses: 201 x 3.
Coordination: ready 3/3; oversell-read 3/3 released.
Timeline: 20 event(s); 0 warning(s); ms from the start of the run:
  run  start 332.3, oversell-read released 392.3, completed 469.3
  p1   ready 324.7, reached oversell-read 369.6, finished 444.5 (201)
  p2   ready 324.9, reached oversell-read 369.6, finished 429.5 (201)
  p3   ready 324.9, reached oversell-read 377.6, finished 429.8 (201)
Artifacts: none (successful run was cleaned).
```

`Coordination` shows how many workers got ready and, for each checkpoint, how
many reached it and whether it was `released` or is still `blocked`.

The timeline lines show when each worker got ready, reached a checkpoint and
finished, and when the run released the start and each checkpoint. Here all
three workers read the stock before `oversell-read` was released, so all three
sold the last unit. Queue participants also show their attempts. The report
lists at most 20 participants and 12 entries per line; the full timeline is in
`$result->timeline` and in `timeline.jsonl`. A
`Failure p2: ...` line is added for each participant that got a non-2xx/3xx
status, threw, or crashed. Queue participants also show the job class, attempts
and queue name.

## Run files

Each run writes to its own directory, `<raceproof.coordinator.path>/<run-id>`
(by default under `storage/framework/raceproof`):

- `plan.json`: the race plan, including request headers and cookies;
- `timeline.jsonl`: every event of the run;
- `participants/p1.result.json` and so on: each participant's result.

RaceProof deletes the directory when the run did not time out, every
registered checkpoint was released, and every participant returned a result
without a worker error or exception. That means a
run with fine responses is deleted even when your invariant fails. Other runs
are kept, and the failure report prints their path. To keep every run, set
`'cleanup_successful_runs' => false` under `runner` in `config/raceproof.php`.
`php artisan raceproof:clean` deletes all kept runs. From 1.1 it leaves runs
that are still running alone, so it is safe to run while race tests run; the
run of a test process that crashed counts as finished. These files can hold
credentials; see [safety](safety.md#what-raceproof-writes-to-disk).

## Timeline

Each line of `timeline.jsonl` is one event (shown here across several lines):

```json
{
  "schema_version": 1,
  "event_id": "8f65d3d910c1490c8a630a8ea3809ca2",
  "run_id": "5df8e3efb8eb49d19e26a6423f7d57e7",
  "type": "checkpoint.reached",
  "occurred_at_ns": 3819204412345,
  "participant_id": "p2",
  "checkpoint": "after-read",
  "data": {}
}
```

`occurred_at_ns` comes from a monotonic clock on the machine that ran the race:
use it for order and durations, not as a time of day. `data` holds only scalar
values. The types are `run.created`, `run.spawn_timed_out`, `run.timed_out`,
`run.completed`, `run.failed`, `run.cleanup_started`, `participant.spawned`,
`participant.bootstrap_started`, `participant.bootstrap_completed`,
`participant.bootstrap_failed`, `participant.ready`, `participant.finished`,
`participant.early_exit`, `participant.exited`, `barrier.start_released`,
`checkpoint.reached`, `checkpoint.released` and `checkpoint.unreleased`
(`data.reached` of `data.expected` participants reached it). The release of a
[write hold](checkpoints.md#holding-before-writes) has `data.reason`:
`all_reached`, `others_finished` or `wait_ended`, and `run.created` has
`data.write_hold_wait_ms` when the race holds before writes. Queue races add
`queue.job_reserved`, `queue.participant_started`, `queue.attempt_started`,
`queue.attempt_failed`, `queue.attempt_completed`, `queue.participant_completed`
and `queue.reservation_timed_out`.

In PHP, `$result->timeline` holds the parsed events: `events`, `warnings`, and
`ofType('checkpoint.reached')` to filter. A broken or partial line is skipped
and listed in `warnings`. When the run itself cannot finish, or every worker
finished while a registered checkpoint was never released, RaceProof throws
`RaceExecutionFailed`; its `result` property holds what was collected.

## JSON and JUnit

```php
use RaceProof\Laravel\Reports\JsonReporter;
use RaceProof\Laravel\Reports\JUnitReporter;

file_put_contents(base_path('build/raceproof/report.json'), $result->report(app(JsonReporter::class)));
file_put_contents(base_path('build/raceproof/junit.xml'), $result->report(app(JUnitReporter::class)));
```

Create the directory first. `HumanReporter` gives a text version. A custom
reporter implements `RaceProof\Laravel\Contracts\Reporter`.

The JSON report has `schema_version` 1:

```json
{
  "schema_version": 1,
  "run": {
    "run_id": "5df8e3efb8eb49d19e26a6423f7d57e7",
    "outcome": "failed",
    "expected_participants": 2,
    "completed_participants": 2,
    "failed_participants": 1,
    "statuses": { "201": 1, "409": 1 },
    "start_spread_ms": 0.42,
    "duration_ms": 8.17,
    "timed_out": false,
    "artifact_path": null
  },
  "participants": [
    {
      "participant_id": "p2",
      "outcome": "http_failure",
      "status": 409,
      "started_at_ns": 3819204412420,
      "finished_at_ns": 3819204420170,
      "duration_ms": 7.75,
      "diagnostic": "HTTP 409",
      "body": "{\"conflict\":true}",
      "body_truncated": false,
      "headers": {},
      "headers_truncated": false,
      "exception_class": null
    }
  ],
  "coordination_summary": "ready 2/2; after-read 2/2 released",
  "timeline": {
    "event_count": 14,
    "events": [
      { "type": "checkpoint.released", "occurred_at_ns": 3819204415000, "participant_id": null, "checkpoint": "after-read", "data": {} }
    ],
    "events_truncated": true,
    "warning_count": 0,
    "warnings": [],
    "warnings_truncated": false
  }
}
```

The run `outcome` is `passed`, `failed` or `timed_out`; a run with a registered
checkpoint that was never released is `failed`. `completed_participants` counts
the participants that finished, by the same rule as `assertAllFinished()`: a
response with any status or an application exception counts, a worker error or
a missing result does not. Each expected
participant appears once, with outcome `success`, `http_failure`,
`application_exception`, `worker_error` or `missing`; a missing result is never
counted as a success. Removing a key or changing its type or meaning needs a
new `schema_version`.

The JUnit file has one testcase per participant. A non-2xx/3xx status becomes a
`<failure>`; exceptions, worker errors and missing results become an `<error>`; a
timed-out run adds a `RaceProof.Run` testcase with an `<error>`, and so does
each checkpoint that was never released (`checkpoint <name>`). Headers and
bodies go into `<system-out>`. JUnit does not know which statuses your test
expects, so a 409 is a failure there even when the test wanted it.

### Queue participants

Queue participants add `execution` (`"queue"`), `attempts`, `job_class`,
`queue_connection` and `queue_name` (for example
`raceproof:5df8e3efb8eb49d19e26a6423f7d57e7:p1`) to their JSON entry and to
`<system-out>`. Job payloads are never included.

## Limits

Reports are cut to size by the `reporting` block of `config/raceproof.php`:
`human_output_bytes` caps the whole text report, and the JSON and XML reports
cap each field and list (`diagnostic_text_bytes`, `response_body_bytes`,
`header_limit`, `timeline_event_limit`, `timeline_event_data_limit`,
`timeline_warning_limit`) so the output stays valid. Known secrets are redacted
first; see [safety](safety.md#what-raceproof-writes-to-disk).
