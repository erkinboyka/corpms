<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Audit\Services\AuditArchiveService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * P2-4: чтение архива аудита только в рамках компании сотрудника.
 * В отличие от AuditController::scopedLogs(), здесь нет «глобальных» событий:
 * company_id архивных строк обязателен и сравнивается строго.
 */
final class AuditArchiveController extends Controller
{
    public function index(Request $request, AuditArchiveService $archive): View
    {
        $me = $request->user()?->employee;
        \assert($me !== null);

        if ($me->company_id === null) {
            abort(403, __('Архив аудита доступен только сотруднику компании'));
        }

        $data = $archive->restorePreview((int) $me->company_id, 20);

        return view('audit.archive', compact('data'));
    }
}
