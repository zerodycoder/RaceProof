# Queue races

A queue race runs one `ShouldQueue` job per participant through Laravel's own
queue worker code, so middleware, events, exception handling and retries behave
as in your application. RaceProof only runs jobs it dispatched itself, on
queues it created for the run; it never attaches to a running `queue:work`.

## Configure a queue connection

Add a connection that only race tests use, with the `database` or `redis`
driver (Redis on a single node):

```php
// config/queue.php
'connections' => [
    'raceproof_database' => [
        'driver' => 'database',
        'connection' => 'raceproof_queue_database',
        'table' => 'jobs',
        'queue' => 'default',
        'retry_after' => 30,
        'after_commit' => false,
    ],
],
```

Pass its name to `queue()`. Without it, RaceProof uses `queue.default`, which
must also be `database` or `redis`. For `database`, migrate the `jobs` table
first. A queue on its own database connection must pass the same
[checks](database.md) as the main one, so list both database names in
`RACEPROOF_ALLOWED_DATABASES`.

On SQLite, set `'transaction_mode' => 'IMMEDIATE'` on the queue's database
connection. In SQLite's default mode, Laravel's release of a retried job fails
at once with "database is locked" when another worker wrote first, and the job
stays stuck until `retry_after`. The setting needs PHP 8.4 or newer; on older
PHP, run queue races on MySQL, PostgreSQL or Redis.

## Show the bug

The broken job decides from a value it read before the checkpoint.
`CouponRedemption` stores one row per redemption, so the test can count them.

```php
use App\Models\Coupon;
use App\Models\CouponRedemption;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class RedeemCouponBroken implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public int $couponId,
        public int $userId,
    ) {}

    public function handle(): void
    {
        $coupon = Coupon::query()->findOrFail($this->couponId);

        race_point('coupon-read');

        if ($coupon->redeemed_by !== null) {
            return;
        }

        $coupon->update(['redeemed_by' => $this->userId]);
        CouponRedemption::query()->create([
            'coupon_id' => $coupon->getKey(),
            'user_id' => $this->userId,
        ]);
    }
}
```

`$coupon` is a row committed before `run()`:

```php
$result = race()
    ->participants(3)
    ->queue(
        fn (string $participantId) => new RedeemCouponBroken(
            couponId: $coupon->getKey(),
            userId: 100 + (int) substr($participantId, 1),
        ),
        connection: 'raceproof_database',
    )
    ->releaseWhenAllReach('coupon-read')
    ->run();

$result
    ->assertAllFinished()
    ->assertNoWorkerFailures()
    ->assertNoTimeouts()
    ->assertStatusCount(204, 3)
    ->assertInvariant(
        fn () => CouponRedemption::query()->where('coupon_id', $coupon->getKey())->count() === 3,
        'The controlled schedule must expose the triple redemption.',
    );
```

All three jobs see an unredeemed coupon and redeem it. The test passes because
of the bug.

## Fix it

Claim the coupon with one conditional update:

```php
use App\Models\Coupon;
use App\Models\CouponRedemption;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class RedeemCoupon implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public int $couponId,
        public int $userId,
    ) {}

    public function handle(): void
    {
        race_point('coupon-claim');

        DB::transaction(function (): void {
            $claimed = Coupon::query()
                ->whereKey($this->couponId)
                ->whereNull('redeemed_by')
                ->update(['redeemed_by' => $this->userId]);

            if ($claimed === 1) {
                CouponRedemption::query()->create([
                    'coupon_id' => $this->couponId,
                    'user_id' => $this->userId,
                ]);
            }
        });
    }
}
```

Reset the coupon and run the fixed job:

```php
$result = race()
    ->participants(3)
    ->queue(
        fn (string $participantId) => new RedeemCoupon(
            couponId: $coupon->getKey(),
            userId: 100 + (int) substr($participantId, 1),
        ),
        connection: 'raceproof_database',
    )
    ->queueAttempts(maxAttempts: 3, backoffSeconds: 1)
    ->releaseWhenAllReach('coupon-claim')
    ->run();

$result
    ->assertAllFinished()
    ->assertNoWorkerFailures()
    ->assertNoTimeouts()
    ->assertStatusCount(204, 3)
    ->assertInvariant(
        fn () => CouponRedemption::query()->where('coupon_id', $coupon->getKey())->count() === 1,
        'Exactly one queued job may redeem the coupon.',
    );
```

Every job finishes with status `204`. Losing the claim is a normal outcome,
not an exception.

## Rules

The factory runs in the test process once per participant, gets `p1` to `pN`,
and must return a new `ShouldQueue` object each time. Only the job class goes
into the run's plan. `forParticipant()` may only set a bootstrap.
`queueAttempts()` defaults to one attempt with no backoff and accepts 1 to 5
attempts and 0 to 60 seconds of backoff, within the run timeout.

Jobs that would change how many jobs run, when they run, or who owns retries are
rejected before dispatch: unique, encrypted, chained, batched and after-commit
jobs, and jobs that set their own connection, queue, delay, tries, max
exceptions, backoff, timeout, retry-until or retry-for, crash counting,
fail-on-timeout or delete-when-missing-models, by property, method or Laravel 13
queue attribute.

A job that throws on its last attempt is reported with its exception class and
redacted message. A missing job, a job of another class, and a job that releases
or fails itself count as worker failures. [Reports](reports.md#queue-participants)
lists the extra queue fields. Don't use `Queue::fake()`: the point is to run the
real worker code.

## Isolation and cleanup

Each participant gets its own queue, `raceproof:<run-id>:p1` and so on, holding
exactly one job. Each worker reserves its job before it reports ready, so all
jobs start together. Afterwards RaceProof clears only those queues, never the
default queue, failed jobs or other work. If that fails, the run throws
`RaceExecutionFailed` and keeps its files; clear that run's queues by hand. The
backend holds the jobs' data during the race, so use fixture data and a private
test queue.
