<?php

declare(strict_types=1);

use Illuminate\Foundation\Events\Terminating;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

// Every way an application can leave work for after the response.
Route::post('/after-response', function (): JsonResponse {
    $record = static function (string $source): void {
        DB::table('after_response')->insert(['pid' => getmypid(), 'source' => $source]);
    };

    dispatch(static fn () => $record('job'))->afterResponse();
    defer(static fn () => $record('deferred'));
    app()->terminating(static fn () => $record('terminating callback'));
    Event::listen(Terminating::class, static fn () => $record('terminating event'));

    return response()->json(['pid' => getmypid(), 'recorded' => DB::table('after_response')->where('pid', getmypid())->count()]);
});
