<?php

use App\Http\Controllers\Api\TemporaryCourseAccessController;
use Illuminate\Support\Facades\Route;

// Machine request only: signed POST body plus a nonce in a shared Redis store.
Route::post('/internal/temporary-course-access', [TemporaryCourseAccessController::class, 'worker'])
    ->middleware('throttle:120,1');

Route::prefix('instructor/temporary-course-access')
    ->middleware(['auth:sanctum', 'environment.required', 'academy.staff', 'throttle:10,1'])
    ->group(function () {
        Route::post('/confirm', [TemporaryCourseAccessController::class, 'confirm'])->middleware('throttle:4,1');
        Route::post('/approve', [TemporaryCourseAccessController::class, 'approve']);
        Route::post('/revoke', [TemporaryCourseAccessController::class, 'revoke']);
    });
