# Getting started

This guide turns an endpoint that can sell its last unit twice into a race test:
first a test that shows the bug, then the fix and a test that keeps it fixed.
The endpoint is the [overselling example](../examples/overselling/routes.php).

## 1. Install

`raceproof/laravel` runs the races and goes in `require-dev`. `raceproof/runtime`
holds `race_point()`; require it as a normal dependency when your application
code calls `race_point()`, so it still exists after `composer install --no-dev`:

```bash
composer require raceproof/runtime:^1.0.0-beta.3@beta
composer require raceproof/laravel:^1.0.0-beta.3@beta --dev
php artisan raceproof:install
```

`raceproof:install` publishes `config/raceproof.php` and prints the
`RACEPROOF_*` settings below; it never edits an environment file. Add them to your test
environment, for example `.env.testing`, whose `DB_*` values point at a
database that only these tests use:

```dotenv
APP_ENV=testing
RACEPROOF_ENABLED=true
RACEPROOF_REQUIRE_DATABASE_ALLOWLIST=true
RACEPROOF_ALLOWED_DATABASES=my_app_raceproof_test
```

RaceProof writes to that database from several processes at once, so it refuses
to start unless the database name is in `RACEPROOF_ALLOWED_DATABASES`. See
[database setup](database.md), also for SQLite. Then check the setup.
`--self-test` also boots a second Laravel process the way a race worker does:

```bash
php artisan raceproof:doctor --self-test --env=testing
```

## 2. Add a checkpoint

Put a checkpoint after the read and before the write that depends on it:

```php
$id = 1; // Replace with the route/controller input in your application.
$stock = (int) DB::table('products')->where('id', $id)->value('stock');

race_point('oversell-read');

if ($stock < 1) {
    abort(409);
}

DB::table('products')->where('id', $id)->decrement('stock');
DB::table('orders')->insert(['product_id' => $id]);
```

Outside a race, `race_point()` returns at once. In a race, each worker waits
there until the test releases that name. See [checkpoints](checkpoints.md).

## 3. Show the bug

Workers are separate processes and only see committed rows. Seed the data
before `run()` and do not use `RefreshDatabase` or `DatabaseTransactions`.

```php
DB::table('orders')->delete();
DB::table('products')->where('id', 1)->delete();
DB::table('products')->insert(['id' => 1, 'stock' => 1]);

$result = race()
    ->participants(2)
    ->postJson('/api/oversell/broken')
    ->releaseWhenAllReach('oversell-read')
    ->run();

$result
    ->assertAllFinished()
    ->assertNoTimeouts()
    ->assertNoWorkerFailures()
    ->assertStatusCount(201, 2)
    ->assertInvariant(
        fn () => DB::table('orders')->count() === 2
            && (int) DB::table('products')->where('id', 1)->value('stock') === -1,
        'The controlled schedule must expose the oversell.',
    );
```

Both workers read a stock of one and wait at `oversell-read`. Once both are
there, RaceProof lets them go and both sell the last unit. This test passes
because the bug is there; it is not the test you keep.

## 4. Fix it

Replace the read-then-write with one conditional update:

```php
$id = 1; // Replace with the route/controller input in your application.
$created = DB::transaction(function () use ($id): bool {
    $claimed = DB::table('products')
        ->where('id', $id)
        ->where('stock', '>', 0)
        ->decrement('stock');

    if ($claimed === 0) {
        return false;
    }

    DB::table('orders')->insert(['product_id' => $id]);

    return true;
});

if (! $created) {
    abort(409);
}
```

The transaction keeps the claim and the order insert together. Put the
checkpoint right before the claim (the example route calls it
`oversell-claim`), seed the same data, and change the expectations:

```php
$result = race()
    ->participants(2)
    ->postJson('/api/oversell/fixed')
    ->releaseWhenAllReach('oversell-claim')
    ->run();

$result
    ->assertAllFinished()
    ->assertStatusCount(201, 1)
    ->assertStatusCount(409, 1)
    ->assertInvariant(
        fn () => DB::table('orders')->count() === 1
            && (int) DB::table('products')->where('id', 1)->value('stock') === 0,
        'Exactly one order may claim the final unit.',
    );
```

## 5. Run it

The same test body works in PHPUnit and Pest:

```bash
vendor/bin/phpunit --filter OversellingRaceTest
vendor/bin/pest --filter "prevents overselling"
```

A failed RaceProof assertion ends its message with the run's
[failure report](reports.md); for your own assertions, add
`$result->failureReport()` to the message.
