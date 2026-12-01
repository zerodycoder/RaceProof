<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Coupon;
use App\Models\CouponRedemption;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** The broken job from docs/queue-races.md. */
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
