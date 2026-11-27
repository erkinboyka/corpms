<?php

declare(strict_types=1);

use App\Http\Controllers\Web\AuditArchiveController;
use Illuminate\Support\Facades\Route;

// P2-4: архив аудита подключается из routes/web.php (вне общей auth-группы).
Route::middleware(['auth', 'permission:audit.view@company', 'throttle:60,1'])
    ->get('/audit/archive', [AuditArchiveController::class, 'index'])
    ->name('audit.archive.index');
