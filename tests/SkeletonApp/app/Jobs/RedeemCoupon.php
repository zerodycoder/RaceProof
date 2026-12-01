<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Coupon;
use App\Models\CouponRedemption;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/** The fixed job from docs/queue-races.md. */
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
