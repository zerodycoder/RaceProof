# Safety and support

## Where RaceProof runs

RaceProof writes to a database from several processes at once, so it checks
where it is before it starts anything:

- with `APP_ENV=production` it never runs, whatever else is set;
- `RACEPROOF_ENABLED` (`raceproof.enabled`) is on by default only when
  `APP_ENV=testing`;
- in any environment other than `testing` it also needs
  `RACEPROOF_ALLOW_NON_TESTING=1`. Use that only on an isolated local setup.

Then it checks the database: no open transaction on the test connection, no
in-memory SQLite, and the name allowlist. The settings are in the `database`
block of `config/raceproof.php`; see [database setup](database.md).

The worker command, `raceproof:worker`, is hidden. It accepts only a run ID and
a participant ID and reads the run directory from configuration, never from its
arguments. Checkpoints in production code do nothing; see
[checkpoints](checkpoints.md#what-a-checkpoint-does-in-production).

## What RaceProof writes to disk

Each run has a directory under `raceproof.coordinator.path`. Files are created
with mode `0600` and directories with `0700` where the operating system
supports it. [Reports](reports.md#run-files) lists the files.

`plan.json` holds every participant's request headers and cookies unchanged,
because the workers have to send them. Failed runs keep this file. Use
throwaway, low-privilege tokens and sessions in race tests, and delete kept runs
with `php artisan raceproof:clean` when you are done.

From responses, RaceProof keeps the body up to `capture.response_body_bytes`
(cut on a UTF-8 character boundary; bytes that are not valid UTF-8 are stored
as U+FFFD) and only the headers listed in `capture.headers`; the headers in
`capture.redact_headers` (`authorization`, `cookie`, `set-cookie`) are redacted
even if you list them. Exception messages and worker output are cleaned of
bearer tokens, authorization and cookie headers, and values under the keys in
`capture.redact_keys` before they are cut to size. Reports apply the same
redaction. It only catches known patterns. Response bodies and kept runs can
still hold application data, so keep them and CI report files private and
delete them soon. Queue job payloads are never written to run files or reports.

## Supported versions

| | Supported | Tested in CI |
| --- | --- | --- |
| PHP | 8.2 and newer | 8.2 and 8.5 |
| Laravel | 12 and 13 | 12 on PHP 8.2, 13 on PHP 8.5 |
| Databases | MySQL and PostgreSQL; SQLite files for trying things out | MySQL 8.4, PostgreSQL 17, SQLite |
| Queues | `database` and single-node `redis` | database queues, Redis 7.4 |

RaceProof uses `symfony/process` 7.2 or 8; Composer picks 8 only on PHP 8.4 or
newer. Other combinations that Composer resolves within these ranges are
supported but not each tested; report a bug on one with a small reproduction.
Other database versions may work but are not tested.

## Platforms

| Platform | Level | What CI runs |
| --- | --- | --- |
| Ubuntu Linux | continuous | everything, including MySQL, PostgreSQL and Redis |
| WSL2 | development | no separate job |
| macOS | best effort | the consumer app on PHP 8.4 with a SQLite file |
| Native Windows | experimental | the consumer app on PHP 8.4 with a SQLite file |

Every platform needs `proc_open`, a working PHP CLI binary, a writable local run
directory and a database that every worker can reach. Check `proc_open` with:

```bash
php -r "exit(function_exists('proc_open') ? 0 : 1);"
```

All workers run on the machine that runs the test. Network file systems,
containers, antivirus software and database networking can change timing.

## Versions and upgrades

`raceproof/laravel` and `raceproof/runtime` follow semantic versioning and share
one version number. Changes between releases are listed in
[UPGRADING.md](../UPGRADING.md). Support for a PHP, Laravel, database or
operating system version is dropped only in a major release, unless that
version is no longer supported upstream or keeping it would be a security risk.
Report security problems as described in [SECURITY.md](../SECURITY.md).
