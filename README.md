# RaceProof

[![Tests](https://github.com/zerodycoder/RaceProof/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/zerodycoder/RaceProof/actions/workflows/tests.yml)
![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777BB4.svg)
![Laravel 12 and 13](https://img.shields.io/badge/Laravel-12%20%7C%2013-FF2D20.svg)
[![MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

RaceProof sends requests from several real Laravel processes at the same time,
against one test database, inside a normal PHPUnit or Pest test. Race
conditions like selling the last item twice or redeeming one coupon twice show
up in your test suite instead of in production.

## Why

A Laravel feature test runs in one process, usually inside a database
transaction, so two requests never overlap. Firing requests in parallel with a
load tool sometimes hits the race and sometimes doesn't, so it can't guard a
fix in CI. RaceProof starts separate worker processes that share your test
database and can hold them at a line you choose, so a broken endpoint fails
every time and the fix stays under test.

## Install

```bash
composer require raceproof/laravel:^1.0 --dev
php artisan raceproof:install
```

`raceproof:install` publishes the config and prints the settings for your test
environment. It doesn't edit any file. Put them in `.env.testing`, with `DB_*`
values for a database that only these tests use:

```dotenv
APP_ENV=testing
RACEPROOF_ENABLED=true
RACEPROOF_REQUIRE_DATABASE_ALLOWLIST=true
RACEPROOF_ALLOWED_DATABASES=my_app_race_test
```

Use MySQL or PostgreSQL to match production. A SQLite file works too; SQLite
`:memory:` can't be shared between processes. Don't use `RefreshDatabase` or
`DatabaseTransactions` in a race test: the workers only see committed rows.

## A first test

No change to your application code:

```php
public function test_the_last_item_is_sold_only_once(): void
{
    $product = Product::factory()->create(['stock' => 1]);

    $result = race()
        ->participants(5)
        ->postJson('/api/checkout', ['product_id' => $product->id])
        ->run();

    $result->assertAllFinished();
    $result->assertStatusCount(201, 1);
    $result->assertStatusCount(409, 4);
    $this->assertSame(0, $product->fresh()->stock);
}
```

All five workers send the request at the same moment. That finds many races,
but not on every run: against the broken endpoint in
[the overselling example](examples/overselling/README.md), five workers
oversold in 19 of 20 runs on one machine, and two workers in 6 of 20.

`assertAllFinished()` fails if a worker crashed or never returned a result.
Count the losing responses too: a test that only counts the 201 would still
pass if the other four requests ended in a 500.

## Make it fail every time

Add a checkpoint where the race happens, usually between a read and the write
that depends on it:

```php
$stock = Product::query()->whereKey($id)->value('stock');

race_point('checkout-read');

if ($stock < 1) {
    abort(409);
}
```

```php
$result = race()
    ->participants(5)
    ->postJson('/api/checkout', ['product_id' => $product->id])
    ->releaseWhenAllReach('checkout-read')
    ->run();
```

Every worker stops at `checkout-read` until all of them are there, then they go
on together, so all of them act on the same stock. `race_point()` comes from the
small `raceproof/runtime` package, which your application requires as a normal
dependency (`composer require raceproof/runtime:^1.0`). Outside a
race it returns at once and does nothing. If the workers finish without all of
them reaching `checkout-read`, for example because the call was removed,
`run()` throws instead of passing without a race. See
[checkpoints](docs/checkpoints.md).

From 1.1, a checkpoint can also sit just before a query, with no change to the
application:

```php
$result = race()
    ->participants(5)
    ->postJson('/api/checkout', ['product_id' => $product->id])
    ->releaseWhenAllReach('stock-write', beforeQuery: 'update products')
    ->run();
```

Each worker reads the stock, then stops before its first query that updates
`products` until all of them are there. See
[checkpoints on a query](docs/checkpoints.md#checkpoints-on-a-query).

Or call `holdBeforeWrites()` instead, and each worker stops before every write
to a table it read earlier in the request, with no name or query text; see
[holding before writes](docs/checkpoints.md#holding-before-writes).

## When it fails

A failed assertion prints what each worker did and when, in milliseconds from
the start of the run. This is the broken endpoint of the overselling example
with three workers:

```text
Expected status 201 1 time(s); observed 3.
...
  run  start 332.3, oversell-read released 392.3, completed 469.3
  p1   ready 324.7, reached oversell-read 369.6, finished 444.5 (201)
  p2   ready 324.9, reached oversell-read 369.6, finished 429.5 (201)
  p3   ready 324.9, reached oversell-read 377.6, finished 429.8 (201)
```

All three read the stock before the checkpoint was released, and all three got
201. JSON and JUnit reports for CI are in [reports](docs/reports.md).

## Queued jobs

Run one job per participant through Laravel's queue worker instead of an HTTP
request:

```php
$result = race()
    ->participants(3)
    ->queue(
        fn (string $participantId) => new RedeemCoupon($coupon->id),
        connection: 'database',
    )
    ->releaseWhenAllReach('coupon-read')
    ->run();
```

Database and Redis queues work. See [queue races](docs/queues.md).

## Assertions

```php
$result->assertAllFinished();
$result->assertNoWorkerFailures();
$result->assertNoServerErrors();
$result->assertNoTimeouts();
$result->assertStatusCount(201, 1);
$result->assertExactlySuccessful(1);
$result->assertInvariant(fn () => Order::count() === 1, 'Only one order may be created.');
```

Each participant can have its own payload, headers, cookies, token or logged-in
user through `forParticipant()`. From 1.1 it can also send its own request, to
race two actions such as paying and cancelling one order, and requests can be
GET, PUT, PATCH or DELETE as well as POST. See
[writing tests](docs/writing-tests.md#different-requests-per-participant).

## Commands

- `php artisan raceproof:doctor --self-test --env=testing` checks the setup.
- `php artisan make:race-test CheckoutRace /api/checkout --participants=3` writes a test (`--pest` for Pest).
- `php artisan raceproof:clean` deletes the files kept from failed runs. From 1.1 it leaves runs that are still running alone.

## Limits

RaceProof decides when the workers start and where they wait. After that, the
database and the operating system decide the order, as they do in production.
It tests the races you point it at; it doesn't prove there are no others. It
refuses to run in production, and outside `APP_ENV=testing` unless you allow it
explicitly. See [safety](docs/safety.md).

## Documentation

[Getting started](docs/getting-started.md) ·
[Writing tests](docs/writing-tests.md) ·
[Checkpoints](docs/checkpoints.md) ·
[Queue races](docs/queues.md) ·
[Reports](docs/reports.md) ·
[Database setup](docs/database.md) ·
[Troubleshooting](docs/troubleshooting.md) ·
[Safety](docs/safety.md) ·
[Upgrading](UPGRADING.md)

The latest release is `1.0.1`; see the [changelog](CHANGELOG.md) and the
[roadmap](ROADMAP.md).

## Contributing

Issues and pull requests are welcome; see [CONTRIBUTING.md](CONTRIBUTING.md).
Report security problems as described in [SECURITY.md](SECURITY.md), not in a
public issue.

## License

[MIT](LICENSE)
