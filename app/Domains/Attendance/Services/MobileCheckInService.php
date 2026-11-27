<?php

declare(strict_types=1);

namespace App\Domains\Attendance\Services;

use App\Domains\Audit\Services\AuditService;
use App\Domains\Biometric\Services\BiometricService;
use App\Domains\Notifications\Services\NotificationService;
use App\Models\AttendanceRecord;
use App\Models\BiometricDevice;
use App\Models\BiometricEvent;
use App\Models\Employee;
use App\Models\MobileCheckInQueueItem;
use App\Models\User;
use App\Shared\Enums\EmployeeStatus;
use App\Support\Concurrency;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * P2-1: приём офлайн-отметок с durable-очередью и разрешением конфликтов.
 *
 * Правила:
 *  - идемпотентность по (company_id, event_uuid);
 *  - конфликт never-overwrite: при расхождении направления/порядка/дубля
 *    AttendanceService::applyEvent() не вызывается вообще;
 *  - при_success применяем только существующий AttendanceService, пишем аудит
 *    и уведомление сотрудника;
 *  - токен киоска проверяется существующим BiometricService и обязан
 *    принадлежать той же компании.
 */
class MobileCheckInService
{
    private const REASON_STALE = 'stale_event';

    private const REASON_FUTURE = 'future_event';

    private const REASON_NO_LOCATION = 'geofence_location_missing';

    private const REASON_NO_GEOFENCE_CONFIG = 'geofence_not_configured';

    private const REASON_OUTSIDE_GEOFENCE = 'geofence_outside_radius';

    private const REASON_DUPLICATE_IN = 'already_clocked_in';

    private const REASON_DUPLICATE_OUT = 'already_clocked_out';

    private const REASON_OUT_BEFORE_IN = 'out_before_in';

    private const REASON_IN_AFTER_OUT = 'in_after_out';

    private const REASON_MISSING_IN = 'missing_clock_in';

    public function __construct(
        protected AttendanceService $attendance,
        protected BiometricService $biometric,
        protected AuditService $audit,
        protected NotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  уже валидированные controller'ом поля
     * @return array<string, mixed>
     */
    public function ingest(Employee $employee, array $payload, ?User $actor = null): array
    {
        if (! (bool) config('corpms.mobile.check_in_enabled')) {
            throw new LogicException('Мобильная отметка отключена');
        }

        if ($employee->company_id === null || (int) $employee->company_id <= 0) {
            throw new InvalidArgumentException('employee_without_company');
        }
        if ($employee->status !== EmployeeStatus::Active) {
            throw new InvalidArgumentException('employee_inactive');
        }

        $companyId = (int) $employee->company_id;
        $uuid = (string) $payload['event_uuid'];
        $direction = (string) $payload['direction'];
        $occurredAt = Carbon::parse((string) $payload['timestamp']);
        $deviceId = $this->resolveKioskDevice($companyId, $payload, $actor);

        return DB::transaction(function () use ($employee, $actor, $companyId, $uuid, $direction, $occurredAt, $deviceId, $payload): array {
            $companyUuidQuery = MobileCheckInQueueItem::query()
                ->where('company_id', $companyId)
                ->where('event_uuid', $uuid);

            $existing = (clone $companyUuidQuery)->lockForUpdate()->first();
            if ($existing !== null) {
                $this->writeAudit($actor, $companyId, 'duplicate', $existing, [
                    'event_uuid' => $uuid,
                    'queue_status' => $existing->status,
                ]);

                return $this->result('duplicate', $existing, __('Событие уже обработано (идемпотентность по event_uuid)'));
            }

            $rejectionReason = $this->timeRejectionReason($occurredAt);
            if ($rejectionReason !== null) {
                [$item, $created] = $this->queue([
                    'company_id' => $companyId,
                    'employee_id' => $employee->id,
                    'event_uuid' => $uuid,
                    'direction' => $direction,
                    'occurred_at' => $occurredAt,
                    'lat' => $payload['lat'] ?? null,
                    'lng' => $payload['lng'] ?? null,
                    'accuracy' => $payload['accuracy'] ?? null,
                    'kiosk_device_id' => $deviceId,
                    'status' => 'rejected',
                    'conflict_reason' => $rejectionReason,
                    'created_by' => $actor?->id,
                    'updated_by' => $actor?->id,
                ], $companyId, $uuid);

                if (! $created) {
                    return $this->result('duplicate', $item, __('Событие уже обработано (идемпотентность по event_uuid)'));
                }

                $this->writeAudit($actor, $companyId, 'rejected', $item, [
                    'event_uuid' => $uuid,
                    'reason' => $rejectionReason,
                ]);

                return $this->result('rejected', $item, __('Событие вне допустимого окна времени'), ['reason' => $rejectionReason]);
            }

            $conflictReason = $this->geofenceConflictReason($payload)
                ?? $this->attendanceConflictReason($employee, $occurredAt, $direction);

            if ($conflictReason !== null) {
                [$item, $created] = $this->queue([
                    'company_id' => $companyId,
                    'employee_id' => $employee->id,
                    'event_uuid' => $uuid,
                    'direction' => $direction,
                    'occurred_at' => $occurredAt,
                    'lat' => $payload['lat'] ?? null,
                    'lng' => $payload['lng'] ?? null,
                    'accuracy' => $payload['accuracy'] ?? null,
                    'kiosk_device_id' => $deviceId,
                    'status' => 'conflict',
                    'conflict_reason' => $conflictReason,
                    'created_by' => $actor?->id,
                    'updated_by' => $actor?->id,
                ], $companyId, $uuid);

                if (! $created) {
                    return $this->result('duplicate', $item, __('Событие уже обработано (идемпотентность по event_uuid)'));
                }

                $this->writeAudit($actor, $companyId, 'conflict', $item, [
                    'event_uuid' => $uuid,
                    'reason' => $conflictReason,
                ]);
                $this->notify($employee, 'attendance.mobile_checkin.conflict', __('Мобильная отметка: конфликт'), $item);

                return $this->result('conflict', $item, __('Отметка не применена: конфликт'), ['conflict_reason' => $conflictReason]);
            }

            // Резервируем UUID в очереди ДО применения к табелю: параллельный
            // replay с тем же UUID получит существующую запись и не перезапишет табель.
            [$item, $created] = $this->reserve($companyId, $employee, $uuid, $direction, $occurredAt, $payload, $deviceId, $actor);
            if (! $created) {
                $this->writeAudit($actor, $companyId, 'duplicate', $item, [
                    'event_uuid' => $uuid,
                    'queue_status' => $item->status,
                ]);

                return $this->result('duplicate', $item, __('Событие уже обработано (идемпотентность по event_uuid)'));
            }

            $event = new BiometricEvent([
                'company_id' => $companyId,
                'employee_id' => $employee->id,
                'event_uuid' => $uuid,
                'occurred_at' => $occurredAt,
                'direction' => $direction,
                'device_id' => $deviceId,
            ]);

            $record = $this->attendance->applyEvent($employee, $event);

            $item->forceFill([
                'status' => 'synced',
                'conflict_reason' => null,
                'synced_at' => now(),
                'updated_by' => $actor?->id,
            ])->save();

            $this->writeAudit($actor, $companyId, 'synced', $item, [
                'event_uuid' => $uuid,
                'direction' => $direction,
                'occurred_at' => $occurredAt->toDateTimeString(),
                'attendance_id' => $record->id,
            ]);
            $this->notify($employee, 'attendance.mobile_checkin.synced', __('Мобильная отметка принята'), $item);

            return $this->result('synced', $item, __('Отметка синхронизирована'), [
                'attendance' => [
                    'date' => $record->date?->toDateString(),
                    'status' => $record->status?->value,
                    'clock_in_at' => $record->clock_in_at?->toDateTimeString(),
                    'clock_out_at' => $record->clock_out_at?->toDateTimeString(),
                ],
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolveKioskDevice(int $companyId, array $payload, ?User $actor): ?int
    {
        $token = $payload['kiosk_device_token'] ?? null;
        if ($token === null || $token === '') {
            return null;
        }

        $device = $this->biometric->deviceByToken((string) $token);
        if (! $device instanceof BiometricDevice || (int) $device->company_id !== $companyId) {
            // Токен в аудит не пишем (AuditService маскирует подобные имена,
            // но здесь он вообще не нужен).
            $this->audit->log(
                $actor,
                'attendance.mobile_checkin.denied',
                'MobileCheckInQueueItem',
                null,
                null,
                ['reason' => 'kiosk_token_invalid_or_cross_tenant'],
                null,
                $companyId,
            );

            throw new InvalidArgumentException('kiosk_device_token_invalid');
        }

        return (int) $device->id;
    }

    private function timeRejectionReason(Carbon $occurredAt): ?string
    {
        $maxHours = max(1, (int) config('corpms.mobile.max_offline_age_hours', 24));

        if ($occurredAt->lt(now()->subHours($maxHours))) {
            return self::REASON_STALE;
        }

        // Небольшой допуск на рассинхрон часов телефона, но не «будущие» отметки.
        if ($occurredAt->gt(now()->addMinutes(5))) {
            return self::REASON_FUTURE;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function geofenceConflictReason(array $payload): ?string
    {
        if (! (bool) config('corpms.mobile.geofence.enabled')) {
            return null;
        }

        $lat = $payload['lat'] ?? null;
        $lng = $payload['lng'] ?? null;
        if ($lat === null || $lng === null) {
            return self::REASON_NO_LOCATION;
        }

        $centerLat = config('corpms.mobile.geofence.lat');
        $centerLng = config('corpms.mobile.geofence.lng');
        if (! is_numeric($centerLat) || ! is_numeric($centerLng)) {
            return self::REASON_NO_GEOFENCE_CONFIG;
        }

        $radius = max(10.0, (float) config('corpms.mobile.geofence.radius_meters', 200));
        $distance = $this->haversineMeters(
            (float) $lat,
            (float) $lng,
            (float) $centerLat,
            (float) $centerLng,
        );

        return $distance <= $radius ? null : self::REASON_OUTSIDE_GEOFENCE;
    }

    private function haversineMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadius = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $earthRadius * atan2(sqrt($a), sqrt(max(0.0, 1 - $a)));
    }

    /** Проверка до вызова applyEvent(): при конфликте табель не трогаем. */
    private function attendanceConflictReason(Employee $employee, Carbon $occurredAt, string $direction): ?string
    {
        $day = $occurredAt->copy()->startOfDay();
        $record = AttendanceRecord::query()
            ->where('employee_id', $employee->id)
            ->whereDate('date', $day->toDateString())
            ->first();

        if ($record === null) {
            return null;
        }

        $clockIn = $record->clock_in_at === null ? null : Carbon::parse($record->clock_in_at);
        $clockOut = $record->clock_out_at === null ? null : Carbon::parse($record->clock_out_at);

        if ($direction === 'in') {
            // Повторный приход (в том числе с тем же временем, но новым UUID)
            // не должен перезаписать уже зафиксированную запись.
            if ($clockIn !== null) {
                return self::REASON_DUPLICATE_IN;
            }
            if ($clockOut !== null) {
                return self::REASON_IN_AFTER_OUT;
            }

            return null;
        }

        if ($clockOut !== null) {
            return self::REASON_DUPLICATE_OUT;
        }
        if ($clockIn === null) {
            return self::REASON_MISSING_IN;
        }
        if ($occurredAt->lessThanOrEqualTo($clockIn)) {
            return self::REASON_OUT_BEFORE_IN;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{MobileCheckInQueueItem, bool}
     */
    private function reserve(
        int $companyId,
        Employee $employee,
        string $uuid,
        string $direction,
        Carbon $occurredAt,
        array $payload,
        ?int $deviceId,
        ?User $actor,
    ): array {
        try {
            $item = MobileCheckInQueueItem::query()->create([
                'company_id' => $companyId,
                'employee_id' => $employee->id,
                'event_uuid' => $uuid,
                'direction' => $direction,
                'occurred_at' => $occurredAt,
                'lat' => $payload['lat'] ?? null,
                'lng' => $payload['lng'] ?? null,
                'accuracy' => $payload['accuracy'] ?? null,
                'kiosk_device_id' => $deviceId,
                'status' => 'pending',
                'created_by' => $actor?->id,
                'updated_by' => $actor?->id,
            ]);

            return [$item, true];
        } catch (QueryException $exception) {
            if (! Concurrency::isUniqueViolation($exception)) {
                throw $exception;
            }

            $existing = MobileCheckInQueueItem::query()
                ->where('company_id', $companyId)
                ->where('event_uuid', $uuid)
                ->first();

            if ($existing === null) {
                throw $exception;
            }

            return [$existing, false];
        }
    }

    /**
     * Создаёт окончательную запись очереди; при гонке по UUID возвращает
     * существующую запись и признак «новая ли она».
     *
     * @param  array<string, mixed>  $attributes
     * @return array{MobileCheckInQueueItem, bool}
     */
    private function queue(array $attributes, int $companyId, string $uuid): array
    {
        try {
            return [MobileCheckInQueueItem::query()->create($attributes), true];
        } catch (QueryException $exception) {
            if (! Concurrency::isUniqueViolation($exception)) {
                throw $exception;
            }

            $existing = MobileCheckInQueueItem::query()
                ->where('company_id', $companyId)
                ->where('event_uuid', $uuid)
                ->first();

            if ($existing === null) {
                throw $exception;
            }

            return [$existing, false];
        }
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function writeAudit(?User $actor, int $companyId, string $action, MobileCheckInQueueItem $item, array $details): void
    {
        $this->audit->log(
            $actor,
            'attendance.mobile_checkin.'.$action,
            'MobileCheckInQueueItem',
            (int) $item->id,
            null,
            $details,
            null,
            $companyId,
        );
    }

    private function notify(Employee $employee, string $type, string $title, MobileCheckInQueueItem $item): void
    {
        $body = $item->status === 'synced'
            ? __('Отметка :direction зафиксирована', ['direction' => $item->direction === 'in' ? __('приход') : __('выход')])
            : __('Причина: :reason. Табель не изменён.', ['reason' => (string) $item->conflict_reason]);

        $this->notifications->notify($employee, $type, $title, $body, $item);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function result(string $status, MobileCheckInQueueItem $item, string $message, array $extra = []): array
    {
        return array_merge([
            'status' => $status,
            'queue_id' => (int) $item->id,
            'queue_status' => (string) $item->status,
            'event_uuid' => (string) $item->event_uuid,
            'message' => $message,
        ], $extra);
    }
}
