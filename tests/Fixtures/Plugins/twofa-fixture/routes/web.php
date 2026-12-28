<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Plugins\TwofaFixture\ChallengeController;

// Loaded by Core (web middleware group, before the frontend catch-all). The challenge only needs a Core-authenticated
// user (cms.admin.challenge); Core also limits factor submissions per user.
Route::middleware('cms.admin.challenge')->prefix('twofa-fixture')->group(static function (): void {
    Route::get('/challenge', [ChallengeController::class, 'show'])->name('twofa-fixture.challenge');
    Route::post('/challenge', [ChallengeController::class, 'verify'])->middleware('throttle:10,1')->name('twofa-fixture.verify');
});
