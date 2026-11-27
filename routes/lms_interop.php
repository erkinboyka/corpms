<?php

declare(strict_types=1);

use App\Http\Controllers\Web\LmsImportController;
use App\Http\Controllers\Web\LrsController;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dedicated bearer guard for machine-to-machine LRS callbacks. Defined here so
 * the interop module stays self-contained (routes/web.php is not modified).
 */
if (! class_exists('LmsInteropLrsBearerGuard')) {
    class LmsInteropLrsBearerGuard
    {
        public function handle(Request $request, \Closure $next): Response
        {
            $secret = (string) config('lms.lrs.secret', '');
            abort_unless($secret !== '', 503, __('LRS секрет не настроен'));

            $token = (string) $request->bearerToken();
            abort_unless($token !== '' && hash_equals($secret, $token), 401, __('Неверный LRS токен'));

            return $next($request);
        }
    }
}

Route::aliasMiddleware('lrs.bearer', 'LmsInteropLrsBearerGuard');

// P2-3: SCORM/xAPI/LRS/CAPTIVATE и mastery подключаются из routes/web.php.
Route::prefix('lms/interop')->group(function (): void {
    Route::middleware(['auth', 'permission:lms.manage|lms.teach', 'throttle:60,1'])->group(function (): void {
        Route::get('/imports', [LmsImportController::class, 'index'])->name('lms.interop.imports.index');
        Route::get('/imports/{package}', [LmsImportController::class, 'show'])->name('lms.interop.imports.show');
        Route::post('/imports/run', [LmsImportController::class, 'run'])->name('lms.interop.imports.run');
    });

    Route::middleware(['auth', 'permission:lms.join', 'throttle:60,1'])->group(function (): void {
        Route::get('/courses/{course}/mastery', [LmsImportController::class, 'masterySummary'])
            ->name('lms.interop.mastery.show');
        Route::post('/courses/{course}/mastery', [LmsImportController::class, 'recalculateMastery'])
            ->name('lms.interop.mastery.recalculate');
        Route::post('/lessons/{lesson}/xapi', [LmsImportController::class, 'emitLessonXapi'])
            ->name('lms.interop.xapi.lesson');
        Route::post('/submissions/{submission}/xapi', [LmsImportController::class, 'emitSubmissionXapi'])
            ->name('lms.interop.xapi.submission');
    });
});

// Внешний LRS не имеет сессии: только bearer + throttle, CSRF не применим.
Route::post('/lms/interop/lrs/statements', [LrsController::class, 'store'])
    ->middleware(['lrs.bearer', 'throttle:60,1'])
    ->withoutMiddleware(VerifyCsrfToken::class)
    ->name('lms.interop.lrs.statements');
