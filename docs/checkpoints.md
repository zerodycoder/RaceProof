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
write that depends on it; see [where to put a checkpoint](#where-to-put-a-checkpoint).
If a participant returns or throws before the checkpoint, the others wait until the run timeout (`raceproof.runner.run_timeout_ms`,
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

## Where to put a checkpoint

Good places:

- Right after the read whose value can go stale and before the write that
  depends on it, such as the stock, balance or coupon count the code checks.
- In the action, controller or job that owns that read and write, so only the
  races for that flow pass through it.
- Before a lock is taken, when the code uses one. See
  [checkpoints and locks](#checkpoints-and-locks).

Places to avoid:

- Code that holds a lock, such as a `lockForUpdate()` read inside a transaction
  or a held `Cache::lock()`. The run times out even when the code is correct.
- Shared code that many requests or jobs pass through: middleware, a base
  controller, a model event, a global helper. A worker that reaches a name its
  race did not register throws `InvalidRacePlan`, so every race test through
  that code would have to register the name.
- A branch that not every participant takes, or code after an early return.
  The workers that get there wait for the others until the run timeout.
- A loop, or a job that is retried, when the overlap should happen on a later
  pass. A name releases once per run, so only the first pass meets.
- A checkpoint that no test registers any more. It does nothing, but it reads
  as if a test covered that code. Remove the call together with its last test.

Outside a race a checkpoint costs a function call and a null check (see
[what a checkpoint does in production](#what-a-checkpoint-does-in-production)),
so a busy code path is not a problem by itself. To keep the application code
unchanged, use a [checkpoint on a query](#checkpoints-on-a-query) or
[hold before writes](#holding-before-writes) instead.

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

## Holding before writes

Added in 1.1. `holdBeforeWrites()` needs neither a `race_point()` call nor
query text:

```php
race()
    ->participants(5)
    ->postJson('/api/checkout', ['product_id' => $product->id])
    ->holdBeforeWrites()
    ->run();
```

Each worker notes the tables it reads. Before each insert, update or delete on
a table it read earlier in the same request or job, it stops until the other
workers reach the same write. That is where a read-then-write race happens: the
read goes stale while the others write. The holds are named after the table,
as it appears in the SQL with any table prefix, and counted: `write.products.1`
is a worker's first held write to `products`, `write.products.2` its second.

A hold is released when every worker has reached it or has finished, or when no
other worker has arrived for one second. The wait keeps correct code passing.
With a lock, the worker holding it is held before its write, and the others
wait for the lock and never get there. After the wait it goes on, and the race
runs as it would without RaceProof. The failure report shows that hold as
`released when no other participant came`.

To change the wait, pass it in milliseconds, for example
`holdBeforeWrites(waitMs: 300)`. It must be at least 10 and shorter than the run
timeout. A worker that gets to a write more than the wait after the others is
too late: they have gone on, and the run may miss the race. Keep the wait well
above the time a request takes to reach its write.

What counts:

- Reads are `SELECT` statements, `lockForUpdate()` reads included, with tables
  taken from `FROM` and `JOIN`. Writes are `INSERT`, `REPLACE`, `UPDATE` and
  `DELETE`. Schema prefixes are ignored.
- A write to a table the worker did not read first is not held, such as an
  atomic `where('stock', '>', 0)->decrement('stock')`. When nothing was held,
  the failure report says `no write to a table read before was held`.
- Laravel's own reads and writes count too, such as Sanctum updating a token's
  `last_used_at`, or a database session or cache store. Those holds release as
  soon as every worker reaches them. The tables of the database queue, failed
  jobs and job batches are left out, with the table prefix of their database
  connection.
- Races outside the database are not seen: cache values, files, or calls to
  other services. Use `race_point()` for those.
- Queries in the test itself and in bootstrap classes are not held.

It can be combined with `releaseWhenAllReach()`. While a race holds before
writes, a registered checkpoint name cannot start with `write.`.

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
query that reads the table. [Holding before writes](#holding-before-writes)
does not time out here: the hold ends after its wait.

A checkpoint before the lock does not force the read-then-write overlap the way
one right after the read does. If the lock is removed later, the workers still start the
read together, but the test may not fail on every run.

## When the first request rolls back

A lock test usually checks that the second request is turned away. The opposite
case matters too: when the first request fails while the second waits for the
lock, the second one should get the item. RaceProof has no option for this. Make
the first attempt fail in a
[bootstrap class](writing-tests.md#bootstrap-a-participant), for example with a
fake payment gateway:

```php
use App\Payments\PaymentDeclined;
use App\Payments\PaymentGateway;
use Illuminate\Support\Facades\Cache;
use RaceProof\Laravel\Contracts\ParticipantBootstrap;
use RaceProof\Laravel\Data\ParticipantContext;

final class DeclineFirstPayment implements ParticipantBootstrap
{
    public function bootstrap(ParticipantContext $context, array $configuration): void
    {
        app()->bind(PaymentGateway::class, fn () => new class extends PaymentGateway
        {
            public function charge(int $productId): void
            {
                if (Cache::store('file')->add('first-payment', true, 60)) {
                    usleep(500_000);

                    throw new PaymentDeclined;
                }
            }
        });
    }
}
```

The workers are separate processes, so they need a shared place to agree on who
was first. `add()` succeeds for one worker only. The `file` store is shared; the
`array` store that Laravel's default `phpunit.xml` sets is not. The pause gives
the other worker time to get to the lock.

```php
Cache::store('file')->forget('first-payment');

$result = race()
    ->participants(2)
    ->postJson('/api/checkout', ['product_id' => $product->id])
    ->withBootstrap(DeclineFirstPayment::class)
    ->run();

$result->assertAllFinished();
$result->assertStatusCount(402, 1);
$result->assertStatusCount(201, 1);
$result->assertInvariant(
    fn () => $product->fresh()->stock === 0 && Order::query()->count() === 1,
    'The second customer must get the last item.',
);
```

This passes when the payment and the stock update are in the same transaction.
It fails for code that commits the stock update first and gives the item back
when the payment fails: the second customer gets a 409, although the item is
back in stock a moment later. If that is what you want, assert the 409 instead.

When the code updates the stock before it charges,
[`holdBeforeWrites()`](#holding-before-writes) gives the other worker the same
time without `usleep()`. It does not help when the charge comes first, because
the request fails before any write is held.

Run this test on MySQL or PostgreSQL. SQLite ignores `lockForUpdate()`.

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
needs only PHP 8.3. It has no Laravel code and no commands, starts no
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
