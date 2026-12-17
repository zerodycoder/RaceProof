# Checkpoints

```php
race_point('oversell-read');

// The same call:
RaceProof\Runtime\Checkpoint::sync('oversell-read');
```

A checkpoint is a named place in your application code. In a race, each worker
stops there until every participant has reached it, then all of them continue:

```php
race()
    ->participants(2)
    ->postJson('/api/oversell/broken')
    ->releaseWhenAllReach('oversell-read')
    ->run();
```

Without `releaseWhenAllReach()`, workers only start together. Call it once for
each checkpoint name a race uses. A worker that reaches a name the race did not
register throws `InvalidRacePlan` (`Checkpoint [...] was reached but not
registered with releaseWhenAllReach().`). In an HTTP race, Laravel's exception
handler renders that like any other exception, usually as a 500 response.

Put the checkpoint right after the read whose value can go stale and before the
write that depends on it. If a participant returns or throws before the
checkpoint, the others wait until the run timeout (`raceproof.runner.run_timeout_ms`,
15 seconds by default). `race_point()` takes an optional second argument, a
timeout in milliseconds for that checkpoint. Names may contain letters, digits,
`.`, `_` and `-`. After release, the operating system and the database decide
the order; a checkpoint makes the overlap happen, it does not replay a schedule.

Each name releases once per run. A later `race_point()` with the same name, in
a loop or a queue retry, is recorded but returns at once, so use a separate
name for each place the workers should meet.

If every worker finishes while a registered checkpoint was not reached by all of
them, the run fails: `run()` throws `RaceExecutionFailed` (`Checkpoint [...] was
reached by 0/5 participants, so it was never released.`) and keeps the run's
artifacts. That catches a `race_point()` call that was removed or moved off the
path, which would otherwise pass without racing. If some workers reached the
checkpoint and are still waiting there, the run times out instead, and
`assertAllFinished()` and `assertNoTimeouts()` fail.

## Checkpoints on a query

Added in 1.1. Instead of a `race_point()` call, a checkpoint can be the first
query in each worker whose SQL contains a piece of text:

```php
race()
    ->participants(5)
    ->postJson('/api/checkout', ['product_id' => $product->id])
    ->releaseWhenAllReach('stock-write', beforeQuery: 'update products')
    ->run();
```

Each worker stops just before it runs that query, so the application needs no
change. The rest works as with `race_point()`: the checkpoint releases when
every worker has reached it, the report shows it under its name, and the run
fails if not every worker got there, which also catches a typo in the query
text.

The text is matched against the SQL Laravel sends, with `?` placeholders instead
of values. Case, identifier quotes and repeated whitespace are ignored, so
`update products` matches the same query on MySQL, PostgreSQL and SQLite. It
must match whole words: `update products` does not match `update
products_archive`. Use the table name as it appears in the SQL, with its table
prefix if you have one. Queries on every database connection count, including
Laravel's own, such as a database session or cache store.

A worker stops at the first matching query only; later matching queries run
without stopping. Choose the query right after the read that can go stale,
usually the write that depends on it. A name holds one query: registering it
again with different text throws `InvalidRacePlan`.

## Checkpoints and locks

Keep a checkpoint out of code that holds a lock. A worker that reaches it after
a `lockForUpdate()` read inside `DB::transaction()`, or while it holds a
`Cache::lock()`, waits there with the lock held. The other workers wait for
that lock or give up on it, so they never reach the checkpoint, and the run
times out even though the code is correct.

Put the checkpoint before the lock is taken. The workers meet there and then
compete for the lock, so the test checks the lock under real contention:

```php
race_point('before-lock');

DB::transaction(function () use ($id) {
    $product = Product::query()->lockForUpdate()->findOrFail($id);

    // check the stock, then write
});
```

With a query checkpoint, choose the locked read instead of the write that
follows it, for example `beforeQuery: 'from products'` when that is the first
query that reads the table.

A checkpoint before the lock does not force the read-then-write overlap the way
one right after the read does. If the lock is removed later, the workers still start the
read together, but the test may not fail on every run.

## Install the runtime in production

`race_point()` and `Checkpoint` live in `raceproof/runtime`, a separate package
from `raceproof/laravel`. If your application code calls them, require the
runtime directly:

```bash
composer require raceproof/runtime:^1.0
composer require raceproof/laravel:^1.0 --dev
```

Do not rely on `raceproof/laravel` pulling the runtime in. `composer install
--no-dev` removes packages that only a dev dependency needs, and production
would then fail on an undefined function. Applications without checkpoints only
need `raceproof/laravel` in `require-dev`.

## What a checkpoint does in production

Nothing. Outside a RaceProof worker, `race_point()` returns at once. The runtime
needs only PHP 8.2. It has no Laravel code and no commands, starts no
processes, opens no files or network connections, and does not read
environment variables, headers or request input.

Only the RaceProof worker command turns checkpoints on, by installing a handler
in its own process memory after it has checked its environment and plan. A
header or an environment variable cannot turn them on. `Checkpoint::active()`
tells you whether a handler is installed.

To check a deployment, run `composer install --no-dev` and call a code path that
contains a checkpoint. It must load and return immediately.

## Why a separate package

Installing all of `raceproof/laravel` in production would work, since it does
nothing unless enabled, but it ships process handling and console commands an
application does not need there. Guarding every call with
`function_exists('race_point')` is easy to get wrong, and a helper copied into
the application would drift. Both packages are released together with the same
version, and `raceproof/laravel` requires that runtime version or a later
compatible one.

If application code still calls the old `RaceProof\Laravel\Facades\RacePoint`
facade, replace it with `race_point()` or `Checkpoint::sync()`, require the
runtime, and then move `raceproof/laravel` to `require-dev`. Calls guarded with
`function_exists('race_point')` can drop the guard once the runtime is required.
