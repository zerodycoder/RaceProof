<?php

declare(strict_types=1);

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

// The overselling endpoints without race_point(): the query checkpoint and
// write hold tests hold the workers before a query instead. Loaded by the
// SQLite and the MySQL/PostgreSQL fixture apps.
Route::post('/query/oversell/broken', function (): JsonResponse {
    $stock = (int) DB::table('products')->where('id', 1)->value('stock');

    if ($stock < 1) {
        return response()->json(['created' => false], 409);
    }

    DB::table('products')->where('id', 1)->decrement('stock');
    DB::table('orders')->insert(['product_id' => 1]);

    return response()->json(['created' => true], 201);
});

Route::post('/query/oversell/fixed', function (): JsonResponse {
    $created = DB::transaction(function (): bool {
        $claimed = DB::table('products')
            ->where('id', 1)
            ->where('stock', '>', 0)
            ->decrement('stock');

        if ($claimed === 0) {
            return false;
        }

        DB::table('orders')->insert(['product_id' => 1]);

        return true;
    });

    return response()->json(['created' => $created], $created ? 201 : 409);
});

// Correct with a row lock. Hold it before the locked read; held before the
// update, the worker holding the lock waits there and the run times out.
Route::post('/query/oversell/locked', function (): JsonResponse {
    $created = DB::transaction(function (): bool {
        $stock = (int) DB::table('products')->where('id', 1)->lockForUpdate()->value('stock');

        if ($stock < 1) {
            return false;
        }

        DB::table('products')->where('id', 1)->decrement('stock');
        DB::table('orders')->insert(['product_id' => 1]);

        return true;
    });

    return response()->json(['created' => $created], $created ? 201 : 409);
});

// Correct with a cache lock, which also serializes the workers on SQLite,
// where lockForUpdate() does nothing. Waiting workers never reach a write, so
// holdBeforeWrites() lets the worker holding the lock go after its wait.
Route::post('/query/oversell/cache-locked', function (): JsonResponse {
    $created = Cache::store('file')->lock('raceproof-oversell-product-1', 10)->block(10, function (): bool {
        $stock = (int) DB::table('products')->where('id', 1)->value('stock');

        if ($stock < 1) {
            return false;
        }

        DB::table('products')->where('id', 1)->decrement('stock');
        DB::table('orders')->insert(['product_id' => 1]);

        return true;
    });

    return response()->json(['created' => $created], $created ? 201 : 409);
});
