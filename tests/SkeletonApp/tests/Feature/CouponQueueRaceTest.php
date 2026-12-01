<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RedeemCoupon;
use App\Jobs\RedeemCouponBroken;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use Tests\TestCase;

/**
 * The broken and fixed races from docs/queue-races.md, executed inside a fresh
 * laravel/laravel skeleton by `composer skeleton:check`.
 */
final class CouponQueueRaceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (PHP_VERSION_ID < 80400) {
            self::markTestSkipped('SQLite queue races need immediate transactions, which Laravel supports on PHP 8.4+.');
        }
    }

    public function test_the_broken_job_redeems_the_coupon_three_times(): void
    {
        $coupon = $this->freshCoupon();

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
    }

    public function test_the_atomic_claim_redeems_the_coupon_once(): void
    {
        $coupon = $this->freshCoupon();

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
    }

    private function freshCoupon(): Coupon
    {
        CouponRedemption::query()->delete();
        Coupon::query()->delete();

        return Coupon::query()->create();
    }
}
