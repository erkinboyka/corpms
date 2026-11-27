<?php

declare(strict_types=1);

use App\Http\Controllers\PwaManifestController;
use App\Http\Controllers\Web\MobileCheckInController;
use Illuminate\Support\Facades\Route;

// P2-1: публичный манифест PWA и защищённая мобильная отметка.
// Файл подключается из routes/web.php, поэтому web-слой (CSRF, сессии) уже применён.
Route::get('/manifest.webmanifest', [PwaManifestController::class, 'show'])
    ->middleware('throttle:60,1')
    ->name('pwa.manifest');

Route::middleware(['auth', 'permission:attendance.view', 'throttle:30,1'])->group(function (): void {
    Route::get('/attendance/mobile-check-in', [MobileCheckInController::class, 'index'])
        ->name('attendance.mobile-check-in');
    Route::post('/attendance/mobile-check-in', [MobileCheckInController::class, 'store'])
        ->name('attendance.mobile-check-in.store');
});
