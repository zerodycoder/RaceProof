# Writing tests

## Generate a test

```bash
php artisan make:race-test OversellingRace /api/oversell/fixed --participants=2
php artisan make:race-test OversellingRace /api/oversell/fixed --participants=2 --pest
```

This writes `tests/Feature/OversellingRaceTest.php` (folder:
`raceproof.scaffolding.test_path`). The generated test only checks that every
worker finished without an error, timeout or 5xx response; add your own
invariant. `--force` replaces an existing file. `--pest` writes nothing when
Pest is not installed.

## PHPUnit and Pest

```php
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class OversellingRaceTest extends TestCase
{
    public function test_only_one_order_claims_the_last_unit(): void
    {
        $result = race()
            ->participants(2)
            ->postJson('/api/oversell/fixed')
            ->releaseWhenAllReach('oversell-claim')
            ->run();

        $result
            ->assertAllFinished()
            ->assertNoWorkerFailures()
            ->assertNoTimeouts()
            ->assertStatusCount(201, 1)
            ->assertStatusCount(409, 1)
            ->assertInvariant(
                fn () => DB::table('orders')->count() === 1,
                'Exactly one order may be created.',
            );
    }
}
```

The race body is the same in Pest. RaceProof does not require Pest; install
the Pest version that matches your PHP version.

```php
it('prevents overselling', function (): void {
    $result = race()
        ->participants(2)
        ->postJson('/api/oversell/fixed')
        ->releaseWhenAllReach('oversell-claim')
        ->run();

    $result->assertStatusCount(201, 1)->assertStatusCount(409, 1);

    expect(DB::table('orders')->count())->toBe(1);
});
```

## Rules for every race test

- Seed and commit data before `run()`. Do not use `RefreshDatabase` or
  `DatabaseTransactions`: workers cannot see uncommitted rows.
- Put database and other settings in the environment, not in `config()->set()`
  calls. Workers boot Laravel themselves and only inherit environment variables.
- Reset the rows, files and jobs your endpoint creates before `run()`, and put
  fakes in a bootstrap class. See
  [jobs, files and fakes](#jobs-files-and-fakes).
- Check the final data with `assertInvariant()`. Status counts alone do not
  show that the data is right.

`participants()` takes 2 to 100 and defaults to `raceproof.runner.participants`
(5). Participants are named `p1` to `pN`. Send the request with `postJson()`, or
from 1.1 with `getJson()`, `putJson()`, `patchJson()` or `deleteJson()`. The URI
starts with `/`; put a query string in it. `getJson()` takes no payload.

## Assertions

```php
$result->assertAllFinished();          // every participant returned a result without a worker error
$result->assertNoWorkerFailures();     // no worker error (crash, early exit, queue rule broken)
$result->assertNoServerErrors();       // no 5xx status
$result->assertNoTimeouts();
$result->assertStatusCount(201, 1);
$result->assertExactlySuccessful(1);   // 2xx and 3xx count as successful
$result->assertStartSpreadBelow(10);   // milliseconds
$result->assertInvariant(fn () => true, 'Invariant failed.');
```

Each call counts as one assertion in PHPUnit and Pest, so a race-only test is
not marked risky. A failed one throws `RaceAssertionFailed` with the failure
report in its message; the runner shows it as an error, not a failure.

## Different requests per participant

`forParticipant()` overrides the defaults for one participant:

```php
use RaceProof\Laravel\ParticipantBuilder;

$result = race()
    ->participants(3)
    ->postJson('/api/checkout', ['sku' => 'default'])
    ->withHeaders(['X-Tenant' => 'acme'])
    ->actingAs($defaultUser)
    ->forParticipant('p1', fn (ParticipantBuilder $participant) => $participant
        ->withPayload(['sku' => 'first'])
        ->withHeaders(['X-Tenant' => 'north'])
        ->withCookies(['locale' => 'en'])
        ->withToken($firstToken)
        ->actingAs($firstUser)
        ->withBootstrap(CheckoutParticipantBootstrap::class, [
            'tenant' => 'north',
        ]))
    ->forParticipant('p2', fn (ParticipantBuilder $participant) => $participant
        ->withPayload(['sku' => 'second'])
        ->withHeaders(['X-Tenant' => 'south']))
    ->run();
```

From 1.1, a participant can also send its own request, for a race between two
actions, such as paying an order while it is cancelled:

```php
$result = race()
    ->participants(2)
    ->postJson("/api/orders/{$order->id}/pay")
    ->forParticipant('p2', fn (ParticipantBuilder $participant) => $participant
        ->deleteJson("/api/orders/{$order->id}"))
    ->holdBeforeWrites()
    ->run();

$result->assertExactlySuccessful(1);
```

`getJson()`, `postJson()`, `putJson()`, `patchJson()` and `deleteJson()` replace
the method, the URI and the payload for that participant; without a payload it
sends an empty one, not the default. Headers, cookies, login and bootstrap still
come from the race. The race itself needs a request too, for the participants
without their own. A checkpoint named in `releaseWhenAllReach()` has to be
reached by every participant, so put it in both endpoints.
`holdBeforeWrites()` needs no change: both are held before they write a table
they read. Compare the outcome per participant with
`$result->participant('p2')`.

`withPayload()` replaces the whole default payload, even with `[]`.
`withHeaders()` and `withCookies()` merge over the defaults by name.
`withToken()` sets that participant's `Authorization` header. `actingAs()` and
`withBootstrap()` replace the defaults.

The callback runs once, in the test process; only its result reaches the
workers, as JSON. Payloads and bootstrap settings may hold only null, booleans,
finite numbers, strings, lists and string-keyed arrays. Models, objects,
closures and participant IDs outside `p1` to `pN` are rejected.

## Authentication

`actingAs($user, $guard)` records the model class, primary key and guard. Each
worker loads the user from the database. The user must be saved, have an
integer or string key and implement `Authenticatable`; a factory model that was
never saved does not work.

`withToken()` sends `Authorization: Bearer <token>`; the second argument
changes the scheme. This works for Laravel token guards and Sanctum API tokens,
for example `$user->createToken('raceproof')->plainTextToken`.

For session logins (also Sanctum SPA logins), create the session through your
application in a store every worker can read (file, database or Redis, not
`array`), and pass the encrypted cookie value a browser would send with
`withCookies()`. Routes that block on the session run one request at a time, so
give each participant its own session when the requests should overlap.

Avoid `actingAs()` and a token on the same participant unless you are testing
which guard wins. Headers and cookies are written to disk for the workers; see
[what RaceProof writes to disk](safety.md#what-raceproof-writes-to-disk).

## Bootstrap a participant

A bootstrap class runs inside each worker before the race starts. Use it for
setup that only lives in one process: config values, the authenticated user,
tenant context, fakes.

```php
use Illuminate\Contracts\Config\Repository as Config;
use RaceProof\Laravel\Contracts\ParticipantBootstrap;
use RaceProof\Laravel\Data\ParticipantContext;

final readonly class CheckoutParticipantBootstrap implements ParticipantBootstrap
{
    public function __construct(private Config $config) {}

    public function bootstrap(ParticipantContext $context, array $configuration): void
    {
        $this->config->set('services.inventory.tenant', $configuration['tenant']);
        auth()->guard()->setUser(User::query()->findOrFail($configuration['user_id']));
    }
}
```

Register it with `->withBootstrap(CheckoutParticipantBootstrap::class, ['tenant'
=> 'acme', 'user_id' => 42])` on the race, or on one participant inside
`forParticipant()`. Laravel's container builds the class in each worker. The
configuration follows the same JSON rules as payloads, so pass IDs and load
models inside `bootstrap()`. Checkpoints are not active while it runs. If it
throws, the worker never reports ready and the run fails with a
`participant.bootstrap_failed` event.

Bindings, fakes and config changes made in the test itself never reach the
workers. Use a bootstrap class for those, and the database for state every
participant must see.

## Jobs, files and fakes

RaceProof deletes its own run files and the queues it creates for a
[queue race](queues.md). Rows, files and jobs that your endpoint creates stay.
`run()` returns only after every worker process has exited, so no worker is
still writing when the test continues. Reset them at the start of each test, not
at the end, so that a crashed run cannot affect the next one.

- **Jobs.** Workers inherit `QUEUE_CONNECTION` from the test process. With
  `sync`, which Laravel's default `phpunit.xml` sets, a dispatched job runs
  inside the worker and is done when `run()` returns. With `database`, it stays
  in the `jobs` table: assert on it there and delete it like any other row.
  Jobs sent with `dispatchAfterResponse()` run inside the worker on any
  connection and are done when `run()` returns too.
- **Files.** Workers write to the real disk. Fake the disk as shown below, or
  empty the folder before `run()`.
- **Fakes.** `Queue::fake()`, `Storage::fake()` or `Http::fake()` in the test
  does not reach the workers. The job runs, the file is written and the HTTP
  request is sent, while `Queue::assertNothingPushed()` and
  `Http::assertNothingSent()` still pass in the test.

Call the fakes in a [bootstrap class](#bootstrap-a-participant) instead:

```php
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RaceProof\Laravel\Contracts\ParticipantBootstrap;
use RaceProof\Laravel\Data\ParticipantContext;

final class FakeExternalServices implements ParticipantBootstrap
{
    public function bootstrap(ParticipantContext $context, array $configuration): void
    {
        Storage::fake('local');
        Http::fake(['*' => Http::response(['ok' => true])]);
    }
}
```

What a queue or HTTP fake records stays in its worker, so the test cannot assert
on it. A storage fake writes to a folder on disk, which the test can read if it
fakes the same disk before the race:

```php
Storage::fake('local');

$result = race()
    ->participants(2)
    ->postJson('/api/exports')
    ->withBootstrap(FakeExternalServices::class)
    ->run();

$result->assertInvariant(
    fn () => count(Storage::disk('local')->allFiles('exports')) === 1,
    'Exactly one export must be written.',
);
```

Keep the call in the test even if you do not read the files. It empties the
folder first; without it, workers can fail while they all delete the same old
files.

`Storage::fake()` empties the folder on every call, in a worker too. Workers do
this before the race starts, so they never delete each other's files, but a file
that the test puts on the disk before `run()` is gone. If the endpoint needs such
a file, call `Storage::persistentFake('local')` in the bootstrap class instead.
It uses the same folder and does not empty it. This does not work with
`php artisan test --parallel`: `Storage::fake()` then uses one folder per test
process and `persistentFake()` does not, so the test cannot see the workers'
files.
