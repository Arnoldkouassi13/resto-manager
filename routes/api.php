<?php

declare(strict_types=1);

use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\SyncController;
use App\Http\Controllers\Api\TokenController;
use Illuminate\Support\Facades\Route;

Route::get('/v1/health', HealthController::class)->name('api.health');
Route::get('/v1/me', MeController::class)
    ->middleware(['auth:sanctum', 'mfa', 'throttle:api'])
    ->name('api.me');

Route::middleware(['auth:sanctum', 'mfa', 'first-party', 'throttle:api'])->group(function (): void {
    Route::get('/v1/tokens', [TokenController::class, 'index'])->name('api.tokens.index');
    Route::post('/v1/tokens', [TokenController::class, 'store'])->name('api.tokens.store');
    Route::delete('/v1/tokens/{token}', [TokenController::class, 'destroy'])
        ->whereNumber('token')
        ->name('api.tokens.destroy');
});

Route::post('/v1/sync/sales', [SyncController::class, 'store'])
    ->middleware(['auth:sanctum', 'mfa', 'throttle:sync', 'api.tenant'])
    ->name('api.sync.sales');
