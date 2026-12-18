<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use RaceProof\Laravel\Execution\RaceContext;

function raceproofEvidenceParticipant(): string
{
    return (string) app(RaceContext::class)->participantId();
}

/**
 * Answers 503 only for the error the scenario provokes. Any other query error,
 * such as a missing table, is thrown again and becomes a 500, so the scenario
 * cannot pass on it.
 *
 * @param  'deadlock'|'lock_timeout'  $expected
 */
function raceproofEvidenceConflict(QueryException $exception, string $expected): JsonResponse
{
    $sqlState = (string) ($exception->errorInfo[0] ?? '');
    $driverCode = (int) ($exception->errorInfo[1] ?? 0);
    $pgsql = DB::connection()->getDriverName() === 'pgsql';
    $matches = match ($expected) {
        // PostgreSQL deadlock_detected; ER_LOCK_DEADLOCK on MySQL and MariaDB.
        'deadlock' => $pgsql ? $sqlState === '40P01' : $driverCode === 1213,
        // PostgreSQL lock_not_available; ER_LOCK_WAIT_TIMEOUT.
        'lock_timeout' => $pgsql ? $sqlState === '55P03' : $driverCode === 1205,
    };

    if (! $matches) {
        throw $exception;
    }

    return response()->json([
        'conflict' => $expected,
        'sql_state' => $sqlState,
    ], 503);
}

require dirname(__DIR__, 4).'/examples/overselling/routes.php';
require dirname(__DIR__, 4).'/examples/coupon-redemption/routes.php';
require dirname(__DIR__, 4).'/examples/wallet-debit/routes.php';
require dirname(__DIR__, 4).'/examples/quote-acceptance/routes.php';
require dirname(__DIR__, 2).'/routes/query-checkpoints.php';

Route::post('/exchange/market-buy', function (): JsonResponse {
    $participant = raceproofEvidenceParticipant();

    race_point('exchange-before-match');

    $fill = DB::transaction(function () use ($participant): ?array {
        $order = DB::table('exchange_orders')->where('id', 1)->lockForUpdate()->first();

        if ($order === null || (int) $order->remaining_quantity === 0) {
            return null;
        }

        DB::table('exchange_accounts')
            ->whereIn('participant_id', ['seller', $participant])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $quantity = min(3, (int) $order->remaining_quantity);
        $quoteAmount = $quantity * (int) $order->price;
        $remaining = (int) $order->remaining_quantity - $quantity;
        $reference = "fill-{$participant}";

        DB::table('exchange_orders')->where('id', 1)->update([
            'remaining_quantity' => $remaining,
            'status' => $remaining === 0 ? 'filled' : 'open',
        ]);

        DB::table('exchange_accounts')->where('participant_id', $participant)->decrement('quote_balance', $quoteAmount);
        DB::table('exchange_accounts')->where('participant_id', $participant)->increment('base_balance', $quantity);
        DB::table('exchange_accounts')->where('participant_id', 'seller')->decrement('base_balance', $quantity);
        DB::table('exchange_accounts')->where('participant_id', 'seller')->increment('quote_balance', $quoteAmount);

        DB::table('exchange_fills')->insert([
            'order_id' => 1,
            'participant_id' => $participant,
            'quantity' => $quantity,
            'price' => (int) $order->price,
            'quote_amount' => $quoteAmount,
        ]);

        DB::table('exchange_ledger_entries')->insert([
            ['reference' => $reference, 'participant_id' => $participant, 'asset' => 'BTC', 'amount' => $quantity],
            ['reference' => $reference, 'participant_id' => $participant, 'asset' => 'USDT', 'amount' => -$quoteAmount],
            ['reference' => $reference, 'participant_id' => 'seller', 'asset' => 'BTC', 'amount' => -$quantity],
            ['reference' => $reference, 'participant_id' => 'seller', 'asset' => 'USDT', 'amount' => $quoteAmount],
        ]);

        return [
            'quantity' => $quantity,
            'quote_amount' => $quoteAmount,
            'remaining_quantity' => $remaining,
        ];
    });

    return response()->json(
        ['filled' => $fill !== null, 'fill' => $fill],
        $fill === null ? 409 : 201,
    );
});

Route::post('/unique/broken', function (): JsonResponse {
    $exists = DB::table('claims_broken')->where('claim_key', 'alpha')->exists();

    race_point('unique-check');

    if ($exists) {
        return response()->json(['claimed' => false], 409);
    }

    DB::table('claims_broken')->insert(['claim_key' => 'alpha']);

    return response()->json(['claimed' => true], 201);
});

Route::post('/unique/fixed', function (): JsonResponse {
    race_point('unique-insert');

    $inserted = DB::table('claims_fixed')->insertOrIgnore(['claim_key' => 'alpha']);

    return response()->json(['claimed' => $inserted === 1], $inserted === 1 ? 201 : 409);
});

Route::post('/lock/broken', function (): JsonResponse {
    $counter = DB::table('lock_counters')->where('id', 1)->lockForUpdate()->first();

    race_point('lock-read');

    DB::table('lock_counters')->where('id', 1)->update(['version' => (int) $counter->version + 1]);

    return response()->json(['updated' => true], 201);
});

Route::post('/lock/fixed', function (): JsonResponse {
    race_point('before-lock');

    DB::transaction(function (): void {
        $counter = DB::table('lock_counters')->where('id', 1)->lockForUpdate()->first();
        DB::table('lock_counters')->where('id', 1)->update(['version' => (int) $counter->version + 1]);
    });

    return response()->json(['updated' => true], 201);
});

Route::post('/deadlock/broken', function (): JsonResponse {
    $first = raceproofEvidenceParticipant() === 'p1' ? 1 : 2;
    $second = $first === 1 ? 2 : 1;

    try {
        DB::transaction(function () use ($first, $second): void {
            DB::table('deadlock_rows')->where('id', $first)->lockForUpdate()->first();

            race_point('deadlock-first-lock');

            DB::table('deadlock_rows')->where('id', $second)->lockForUpdate()->first();
            DB::table('scenario_metrics')->where('metric', 'deadlock_completed')->increment('value');
        });
    } catch (QueryException $exception) {
        return raceproofEvidenceConflict($exception, 'deadlock');
    }

    return response()->json(['completed' => true], 201);
});

Route::post('/deadlock/fixed', function (): JsonResponse {
    race_point('before-ordered-locks');

    DB::transaction(function (): void {
        DB::table('deadlock_rows')->whereIn('id', [1, 2])->orderBy('id')->lockForUpdate()->get();
        DB::table('scenario_metrics')->where('metric', 'deadlock_completed')->increment('value');
    });

    return response()->json(['completed' => true], 201);
});

// broken: p2 waits for the lock with a short timeout and gives up.
// fixed: p2 waits long enough to get the lock.
// unexpected: p2 fails on a missing table instead; that must end as a 500.
Route::post('/timeout/{mode}', function (string $mode): JsonResponse {
    $broken = $mode !== 'fixed';

    if (raceproofEvidenceParticipant() === 'p1') {
        DB::transaction(function () use ($broken): void {
            DB::table('timeout_rows')->where('id', 1)->lockForUpdate()->first();

            race_point('timeout-lock-held');

            if ($broken) {
                // Hold the lock until p2 has given up. A fixed sleep raced the
                // engine's timeout: MariaDB before 10.6 checks lock waits only
                // once per second, so p2 sometimes got the lock.
                race_point('timeout-gave-up');
            } else {
                usleep(100_000);
            }

            DB::table('scenario_metrics')->where('metric', 'timeout_completed')->increment('value');
        });

        return response()->json(['completed' => true], 201);
    }

    race_point('timeout-lock-held');
    $response = response()->json(['completed' => true], 201);

    try {
        DB::transaction(function () use ($broken, $mode): void {
            $driver = DB::connection()->getDriverName();

            if ($driver === 'pgsql') {
                $timeout = $broken ? '250ms' : '3s';
                DB::statement("SET LOCAL lock_timeout = '{$timeout}'");
            } else {
                DB::statement('SET SESSION innodb_lock_wait_timeout = '.($broken ? '1' : '3'));
            }

            if ($mode === 'unexpected') {
                DB::table('timeout_missing_table')->first();
            }

            DB::table('timeout_rows')->where('id', 1)->lockForUpdate()->first();
            DB::table('scenario_metrics')->where('metric', 'timeout_completed')->increment('value');
        });
    } catch (QueryException $exception) {
        $response = raceproofEvidenceConflict($exception, 'lock_timeout');
    } finally {
        // Also on an error that is thrown again, or p1 would hold the lock
        // until the run times out.
        if ($broken) {
            race_point('timeout-gave-up');
        }
    }

    return $response;
})->whereIn('mode', ['broken', 'fixed', 'unexpected']);

Route::post('/critical/broken', function (): JsonResponse {
    $stock = (int) DB::table('products')->where('id', 1)->value('stock');
    $couponUses = (int) DB::table('coupons')->where('id', 1)->value('remaining_uses');
    $balance = (int) DB::table('wallets')->where('id', 1)->value('balance');
    $quoteStatus = (string) DB::table('quotes')->where('id', 1)->value('status');
    $claimExists = DB::table('claims_broken')->where('claim_key', 'alpha')->exists();
    $counter = DB::table('lock_counters')->where('id', 1)->lockForUpdate()->first();

    race_point('critical-read');

    if ($stock > 0) {
        DB::table('products')->where('id', 1)->decrement('stock');
        DB::table('orders')->insert(['product_id' => 1]);
    }

    if ($couponUses > 0) {
        DB::table('coupons')->where('id', 1)->decrement('remaining_uses');
        DB::table('redemptions')->insert(['coupon_id' => 1]);
    }

    if ($balance >= 80) {
        DB::table('wallets')->where('id', 1)->update(['balance' => $balance - 80]);
        DB::table('ledger_entries')->insert(['wallet_id' => 1, 'amount' => 80]);
    }

    if ($quoteStatus === 'pending') {
        DB::table('quotes')->where('id', 1)->update(['status' => 'accepted']);
        DB::table('acceptances')->insert(['quote_id' => 1]);
    }

    if (! $claimExists) {
        DB::table('claims_broken')->insert(['claim_key' => 'alpha']);
    }

    DB::table('lock_counters')->where('id', 1)->update(['version' => (int) $counter->version + 1]);

    return response()->json(['completed' => true], 201);
});

Route::post('/critical/fixed', function (): JsonResponse {
    race_point('critical-claim');

    if (DB::table('products')->where('id', 1)->where('stock', '>', 0)->decrement('stock') === 1) {
        DB::table('orders')->insert(['product_id' => 1]);
    }

    if (DB::table('coupons')->where('id', 1)->where('remaining_uses', '>', 0)->decrement('remaining_uses') === 1) {
        DB::table('redemptions')->insert(['coupon_id' => 1]);
    }

    if (DB::table('wallets')->where('id', 1)->where('balance', '>=', 80)->decrement('balance', 80) === 1) {
        DB::table('ledger_entries')->insert(['wallet_id' => 1, 'amount' => 80]);
    }

    if (DB::table('quotes')->where('id', 1)->where('status', 'pending')->update(['status' => 'accepted']) === 1) {
        DB::table('acceptances')->insert(['quote_id' => 1]);
    }

    DB::table('claims_fixed')->insertOrIgnore(['claim_key' => 'alpha']);

    DB::transaction(function (): void {
        $counter = DB::table('lock_counters')->where('id', 1)->lockForUpdate()->first();
        DB::table('lock_counters')->where('id', 1)->update(['version' => (int) $counter->version + 1]);
    });

    return response()->json(['completed' => true], 201);
});
