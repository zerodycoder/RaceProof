# Database setup

Every worker is its own process with its own database connection. That is what
lets a race hit real transactions and locks, and it changes a few habits from
normal Laravel tests.

## Use a database only for race tests

```dotenv
APP_ENV=testing
RACEPROOF_ENABLED=true
RACEPROOF_REQUIRE_DATABASE_ALLOWLIST=true
RACEPROOF_ALLOWED_DATABASES=my_app_raceproof_test
```

`RACEPROOF_ALLOWED_DATABASES` is a comma-separated list of database names. When
it is set, or `RACEPROOF_REQUIRE_DATABASE_ALLOWLIST=true`, RaceProof refuses to
start unless the connected database name is in the list, exactly. For SQLite
the name is the database file path. A database queue on another connection has
to be listed too.

The check compares names only. Give the test database its own user with no
access to anything else.

## Commit data before the race

Workers cannot see rows that the test inserted inside an open transaction.
RaceProof refuses to start while the test's connection has an open transaction,
so `RefreshDatabase` and `DatabaseTransactions` do not work in race tests. Run
migrations (for example with `DatabaseMigrations`) and reset your rows at the
start of each test:

```php
DB::table('orders')->delete();
DB::table('products')->where('id', 1)->delete();
DB::table('products')->insert(['id' => 1, 'stock' => 1]);
```

## Configure through the environment

Workers boot Laravel themselves. They inherit environment variables from the
test process, but not `config()->set()` calls made in the test. Put `DB_*`
settings in `.env.testing` or `phpunit.xml`. For other per-worker setup, use a
[bootstrap class](writing-tests.md#bootstrap-a-participant).

When PHPUnit or Pest runs tests in parallel, give each runner process its own
database. All workers of one test use their runner's database. Never let two
runner processes migrate or empty the same database at the same time.

## SQLite

An in-memory database (`:memory:`, or an empty name) cannot be shared between
processes, so RaceProof rejects it. Laravel's default `phpunit.xml` sets
`DB_DATABASE` to `:memory:`; remove that line or point it at a file.

A SQLite file works for trying RaceProof and for checking that workers, the
barrier and checkpoints behave. SQLite locks the whole database for writes, so
it does not behave like MySQL or PostgreSQL under contention. Run the races you
rely on against the engine you use in production. For queue races on SQLite,
see [queues](queues.md#configure-a-queue-connection).

## Assert the final state

Status counts alone do not show that the data is right. Check it too:

```php
$result->assertInvariant(
    fn () => Product::query()->findOrFail($id)->stock === 0
        && Order::query()->where('product_id', $id)->count() === 1,
    'Exactly one item must be sold.',
);
```

## MySQL and PostgreSQL

- Both engines pick a deadlock victim, but the error code and message differ.
  Assert the outcome (one conflict, one commit), not the message text. Turn only
  the error you expect into the conflict response, so that another query error,
  such as a missing table, cannot pass as the conflict. On MySQL and MariaDB
  compare the driver code in `$exception->errorInfo[1]` (1213 deadlock, 1205
  lock wait timeout); `getCode()` is the SQLSTATE there. On PostgreSQL compare
  the SQLSTATE in `errorInfo[0]` (`40P01`, `55P03`).
- MySQL's `innodb_lock_wait_timeout` is in whole seconds. PostgreSQL's
  `lock_timeout` takes milliseconds; set it with `SET LOCAL` so it ends with the
  transaction.
- To test a lock timeout, let the worker that holds the lock wait at a second
  checkpoint that the blocked worker reaches after it gives up. Do not hold the
  lock with `sleep()`: an engine can end the wait late (MariaDB before 10.6
  checks lock waits once per second), so the blocked worker sometimes gets the
  lock.
- For "only one may claim this" rules, keep a unique index as the guard. A check
  before the insert is not enough. `insertOrIgnore` uses each engine's own
  conflict handling.
- Take several locks in the same order everywhere. A longer timeout does not fix
  a deadlock cycle.
- On MySQL, use InnoDB tables. Do not run lock tests through a proxy that pools
  connections per transaction.

The [examples](README.md#examples) show broken and fixed versions of common
races: overselling, coupon redemption, wallet debits and quote acceptance.
