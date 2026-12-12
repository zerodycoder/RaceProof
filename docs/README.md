# RaceProof documentation

1. [Getting started](getting-started.md): install, configure, and write your first race test.
2. [Writing tests](writing-tests.md): PHPUnit and Pest, assertions, per-participant requests, authentication and bootstrap classes.
3. [Checkpoints](checkpoints.md): `race_point()`, and how to ship it in production code.
4. [Queue races](queues.md): race queued jobs instead of HTTP requests.
5. [Reports](reports.md): the failure report, run files, the timeline, JSON and JUnit.
6. [Database setup](database.md): MySQL, PostgreSQL, SQLite and the database allowlist.
7. [Troubleshooting](troubleshooting.md): common errors and what RaceProof cannot do.
8. [Safety and support](safety.md): environment and database guards, supported versions and platforms.

## Examples

Each example has a broken and a fixed endpoint that the test suite runs:

- [Overselling the last unit](../examples/overselling/README.md)
- [Redeeming one coupon twice](../examples/coupon-redemption/README.md)
- [Concurrent wallet debits](../examples/wallet-debit/README.md)
- [Quote acceptance](../examples/quote-acceptance/README.md)

Upgrading between versions: [UPGRADING.md](../UPGRADING.md).

Maintainers: `docs/maintainers/` has the [architecture](maintainers/architecture.md), [testing](maintainers/testing.md), [releasing](maintainers/releasing.md) and [API and versioning](maintainers/api-and-versioning.md) notes.
