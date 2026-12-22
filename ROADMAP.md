# Roadmap

RaceProof 1.0 runs HTTP and queue races in separate Laravel worker processes
against one test database, holds the workers at checkpoints you place, and
reports the result in PHPUnit or Pest, with human, JSON and JUnit output. It
works with MySQL, PostgreSQL and SQLite files, on Laravel 12 and 13. What
shipped in each release is in the [changelog](CHANGELOG.md).

The items below are plans without dates. If one of them matters to you, or
something you need is missing, open an issue.

## 1.1

- `raceproof/laravel` requires PHP 8.3 or newer. Security support for PHP 8.2
  ends on 31 December 2026, and the
  [versioning policy](docs/maintainers/api-and-versioning.md) allows dropping
  it in a minor release after that.

## Later

- Release the same checkpoint name more than once in a run, for a
  `race_point()` inside a loop or a retry.
- An option to tell the JUnit report which statuses the test expects, so an
  expected 409 is not listed as a failure.
- Control over the order in which workers continue after a checkpoint. Today
  the operating system and the database decide it; see the
  [limits](docs/troubleshooting.md#limits).

## Not planned

- Load testing and benchmarks.
- Searching an application for races. RaceProof runs the requests and jobs you
  point it at, reproduces the race there and keeps the fix under test;
  `holdBeforeWrites()` finds the read-then-write points inside them.
