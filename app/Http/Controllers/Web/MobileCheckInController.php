<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Attendance\Services\MobileCheckInService;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Support\PermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * P2-1: мобильная отметка только для самого сотрудника.
 *
 * employee_id во входных данных не принимается: цель всегда employee текущего
 * пользователя. Права проверяются и маршрутом, и здесь (перед мутацией).
 */
final class MobileCheckInController extends Controller
{
    public function __construct(
        protected MobileCheckInService $checkIn,
        protected PermissionService $permissions,
    ) {}

    public function index(Request $request): View
    {
        $this->ensureAvailable($request);

        return view('attendance.mobile-checkin', [
            'me' => $this->ownEmployee($request),
            'endpoint' => route('attendance.mobile-check-in.store'),
            'syncTag' => 'corpms-mobile-checkin',
            'geofenceEnabled' => (bool) config('corpms.mobile.geofence.enabled'),
            'maxOfflineAgeHours' => (int) config('corpms.mobile.max_offline_age_hours', 24),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->ensureAvailable($request);
        $me = $this->ownEmployee($request);

        $validated = $request->validate([
            'event_uuid' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'direction' => ['required', 'in:in,out'],
            'timestamp' => ['required', 'date'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'kiosk_device_token' => ['nullable', 'string', 'max:128'],
        ]);

        try {
            $result = $this->checkIn->ingest($me, $validated, $request->user());
        } catch (InvalidArgumentException $exception) {
            $reason = $exception->getMessage();

            return response()->json([
                'status' => 'rejected',
                'reason' => $reason,
                'message' => $reason === 'kiosk_device_token_invalid'
                    ? __('Токен киоска недействителен или принадлежит другой компании')
                    : __('Отметка отклонена'),
            ], $reason === 'kiosk_device_token_invalid' ? 403 : 422);
        }

        // Конфликты — финальное состояние очереди, а не transient-ошибка:
        // клиент удаляет такую запись из локальной очереди и не ретраит её.
        // Отклонённые по времени события — ошибка ввода (422).
        return response()->json($result, $result['status'] === 'rejected' ? 422 : 200);
    }

    private function ensureAvailable(Request $request): void
    {
        if (! (bool) config('corpms.mobile.check_in_enabled')) {
            abort(404);
        }

        $user = $request->user();
        if ($user === null || ! $this->permissions->check($user, 'attendance.view')) {
            abort(403);
        }
    }

    private function ownEmployee(Request $request): Employee
    {
        $user = $request->user();
        $me = $user?->employee;

        if (! $me instanceof Employee || $me->company_id === null || (int) $me->company_id <= 0) {
            abort(403, __('Отметка доступна только сотруднику с привязкой к компании'));
        }

        return $me;
    }
}
