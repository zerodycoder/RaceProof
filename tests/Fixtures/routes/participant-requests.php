<?php

declare(strict_types=1);

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

// Two different actions on one order, for races between endpoints. The broken
// ones check the status they read, the fixed ones claim it in the update.
Route::post('/orders/{id}/pay/broken', function (int $id): JsonResponse {
    if (DB::table('orders')->where('id', $id)->value('status') !== 'pending') {
        return response()->json(['paid' => false], 409);
    }

    DB::table('orders')->where('id', $id)->update(['status' => 'paid']);
    DB::table('payments')->insert(['order_id' => $id]);

    return response()->json(['paid' => true]);
});

Route::delete('/orders/{id}/broken', function (int $id): JsonResponse {
    if (DB::table('orders')->where('id', $id)->value('status') !== 'pending') {
        return response()->json(['cancelled' => false], 409);
    }

    DB::table('orders')->where('id', $id)->update(['status' => 'cancelled']);
    DB::table('cancellations')->insert(['order_id' => $id]);

    return response()->json(['cancelled' => true]);
});

Route::post('/orders/{id}/pay/fixed', function (int $id): JsonResponse {
    $paid = DB::transaction(function () use ($id): bool {
        if (DB::table('orders')->where('id', $id)->where('status', 'pending')->update(['status' => 'paid']) === 0) {
            return false;
        }

        return DB::table('payments')->insert(['order_id' => $id]);
    });

    return response()->json(['paid' => $paid], $paid ? 200 : 409);
});

Route::delete('/orders/{id}/fixed', function (int $id): JsonResponse {
    $cancelled = DB::transaction(function () use ($id): bool {
        if (DB::table('orders')->where('id', $id)->where('status', 'pending')->update(['status' => 'cancelled']) === 0) {
            return false;
        }

        return DB::table('cancellations')->insert(['order_id' => $id]);
    });

    return response()->json(['cancelled' => $cancelled], $cancelled ? 200 : 409);
});

// What the worker's request looked like to the application.
$echo = static fn (Request $request): JsonResponse => response()->json([
    'method' => $request->method(),
    'path' => $request->path(),
    'input' => $request->all(),
    'header' => $request->header('X-Race'),
]);

Route::get('/echo/get', $echo);
Route::post('/echo/post', $echo);
Route::put('/echo/put', $echo);
Route::patch('/echo/patch', $echo);
Route::delete('/echo/delete', $echo);
