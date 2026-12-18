<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use RaceProof\Runtime\Checkpoint;

Route::post('/checkpoint', function () {
    race_point('inside-request');

    return response()->json(['released' => true]);
});

Route::post('/crash', function () {
    if (request()->header('X-Crash') === 'yes') {
        exit(3);
    }

    return response()->json(['crashed' => false]);
});

Route::post('/body', function () {
    return match (request()->header('X-Body')) {
        // One ASCII byte, then two-byte characters: a 16384-byte cut lands
        // in the middle of a character.
        'persian' => response('a'.str_repeat('سلام دنیا ', 2_000), 200, ['Content-Type' => 'text/plain; charset=UTF-8']),
        'binary' => response("\x89PNG\r\n\x1a\n\xff\xfe\x00\x80", 200, ['Content-Type' => 'image/png']),
        default => response('plain'),
    };
});

Route::post('/optional-checkpoint', function () {
    match (request()->header('X-Checkpoint')) {
        'yes' => race_point('inside-request'),
        'briefly' => race_point('inside-request', 500),
        default => null,
    };

    return response()->json(['checkpoint' => request()->header('X-Checkpoint')]);
});

Route::post('/bootstrap', function () {
    return response()->json([
        'environment' => getenv('RACEPROOF_BOOTSTRAP_ENV'),
        'configuration' => config('raceproof.fixture.bootstrap'),
        'user_id' => auth()->id(),
        'checkpoint_active' => Checkpoint::active(),
    ]);
});

Route::post('/participant-spec', function () {
    $token = request()->bearerToken();

    return response()->json([
        'payload' => request()->string('payload')->toString(),
        'header' => request()->header('X-Participant'),
        'cookie' => request()->cookie('participant'),
        'token_hash' => is_string($token) ? hash('sha256', $token) : null,
        'user_id' => auth()->id(),
        'bootstrap' => config('raceproof.fixture.bootstrap'),
    ]);
});

// Holds the request until the test writes a release file, so the test can act
// while the race is still running.
Route::post('/held', function () {
    $hold = request()->string('hold')->toString();
    touch($hold.'/'.getmypid().'.entered');
    $deadline = microtime(true) + 30;

    while (! is_file($hold.'/release') && microtime(true) < $deadline) {
        usleep(10_000);
    }

    return response()->json(['released' => is_file($hold.'/release')]);
});
