# Testing RaceProof

## Local checks

```bash
composer validate --strict
composer check
composer consumer:check
composer skeleton:check
```

`composer check` validates the runtime manifest and runs PHPUnit, the Pest suite
(`composer test:pest`, which drives three real worker processes through a
checkpoint), Pint, PHPStan at level max, `api:check` and `release:audit`.

`composer consumer:check` installs the separate Laravel 12 application in
[`tests/ConsumerApp`](../../tests/ConsumerApp/README.md) and runs its tests. It
has its own Composer graph, bootstrap, users, Sanctum tokens, file sessions,
SQLite application and queue databases, and storage. Package discovery must
register RaceProof; nothing registers the provider by hand. The tests cover
session, token, Sanctum and `actingAs` identities, participant overrides and
bootstrap, a coupon claimed once by three HTTP participants and by three queued
jobs, the scaffolding and cleanup commands, and Doctor in a child process. CI
installs the consumer before the root dev dependencies, so the package's own
`vendor` and Testbench cannot make it pass, and fails if the run leaves tracked
files changed.

`composer skeleton:check` needs network access. It creates the newest
`laravel/laravel` 13 application in `build/skeleton`, requires both packages from
this checkout with the constraints from [getting started](../getting-started.md)
and updates only those two, so a conflict with the skeleton's locked packages
fails as it would for a new user. It then runs `raceproof:install`, migrates a
SQLite file and a separate SQLite queue database, allowlists both, runs Doctor's
self-test, and runs the guide's broken and fixed overselling races from the
[skeleton overlay](../../tests/SkeletonApp/README.md) with `--fail-on-risky`. On
PHP 8.4 or newer it also runs the [queue guide](../queues.md)'s coupon races.
The last step checks the JUnit result, that both packages came from the
checkout, and that PHP 8.4+ resolved Symfony Process 8 and older PHP resolved 7.
The overlay repeats the guides' code, so change both together.

## Database suite

The `Database` suite runs on MySQL 8.4 and PostgreSQL 17 in CI. It migrates only
after `DatabaseSafety` confirms that `RACEPROOF_ALLOWED_DATABASES` holds exactly
the connected database. Each scenario has a broken version, forced at a
checkpoint, and a fixed one: oversell, coupon, wallet, quote, unique claim, lock
misuse, deadlock, lock timeout and exchange matching. The first four are the
published [examples](../README.md#examples), whose route files the fixture
requires directly. CI repeats the combined critical race 100 times per engine
and uploads the JSON as `database-evidence-mysql` and `database-evidence-pgsql`.
Pull requests also release 10 and 25 market orders at one checkpoint; the weekly
`exchange-soak` workflow runs 50 and 100.

```bash
docker compose up -d mysql postgres

DB_CONNECTION=mysql \
DB_HOST=127.0.0.1 \
DB_PORT=33060 \
DB_DATABASE=raceproof_test \
DB_USERNAME=root \
DB_PASSWORD=raceproof \
RACEPROOF_REQUIRE_DATABASE_ALLOWLIST=true \
RACEPROOF_ALLOWED_DATABASES=raceproof_test \
composer test:database
```

PostgreSQL uses port `54320`, `DB_CONNECTION=pgsql` and `DB_USERNAME=postgres`.
`RACEPROOF_EVIDENCE_ITERATIONS=100` repeats the critical race as CI does, and
`RACEPROOF_EXCHANGE_PARTICIPANTS=50,100` runs the larger exchange cohorts (raise
the connection limit above 100 first). The services use tmpfs, so
`docker compose down` drops their data.

## What CI requires

Every pull request must pass the PHP 8.2 / Laravel 12 and PHP 8.5 / Laravel 13
jobs, at least 90% line coverage (`composer test:coverage`), the consumer app on
Linux, macOS and Windows, the skeleton check on PHP 8.3 and 8.5, the Redis queue
job, the release dry run, MySQL, PostgreSQL and, last, the `release-audit` job,
which depends on all of them. The PHP 8.2 job runs without Pint: Pint 1.32.2 and
later need PHP 8.3, and Composer blocks older versions because of a security
advisory. The PHP 8.5 job checks formatting.

The targeted mutation run takes about 20 minutes, so it runs on every push to
`main`, every Monday, and on demand (`gh workflow run tests.yml`), but not on
pull requests. Check that it passed on `main` before tagging a release.

`composer test:mutation` needs Xdebug or PCOV. It mutates twelve chosen files
(the environment, database and redaction guards, worker and orchestration
lifecycle, file coordination, the queue classes and report projection), counts
covered lines only and fails below 80%. A second checker reads the report and
counts timed-out mutants as not killed. It is a targeted score, not a
repository-wide one; never annotate production code to silence a mutant.

## Changes and review

- Add a failing broken case before changing concurrency behavior, and a fixed
  case. Release-critical scenarios must break on 100 of 100 runs and pass on
  100 of 100; a timeout, missing result or worker crash is a failure, not a
  retry.
- Keep pull requests to one reviewable change, and update user docs and
  `CHANGELOG.md` with it.
- Merge only with green CI and resolved review findings. With a single
  maintainer, GitHub does not allow approving your own pull request; leave a
  `COMMENT` review with the same checklist instead.
