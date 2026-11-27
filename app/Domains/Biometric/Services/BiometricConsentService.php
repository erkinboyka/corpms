<?php

declare(strict_types=1);

namespace App\Domains\Biometric\Services;

use App\Domains\Audit\Services\AuditService;
use App\Models\BiometricConsent;
use App\Models\BiometricProfile;
use App\Models\Employee;
use App\Models\User;
use App\Support\SettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * P0-4: согласие на биометрию как обязательное условие enroll и дальнейшего
 * использования шаблона. Политика версионируется: после смены версии старое
 * согласие перестаёт действовать и требует повторной фиксации.
 */
final class BiometricConsentService
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly SettingsService $settings,
    ) {}

    public function policyVersion(): string
    {
        $version = trim((string) $this->settings->get('corpms.biometric.consent_policy_version', '1.0'));

        return $version !== '' ? $version : '1.0';
    }

    public function activeFor(Employee $employee): ?BiometricConsent
    {
        return BiometricConsent::query()
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->active()
            ->latest('granted_at')
            ->first();
    }

    public function hasActive(Employee $employee): bool
    {
        $consent = $this->activeFor($employee);

        return $consent !== null && $consent->policy_version === $this->policyVersion();
    }

    /**
     * Выдать согласие: предыдущая активная запись закрывается, новая фиксирует
     * текущую версию политики. Источник (администратор или сотрудник)
     * передаётся явно и попадает в аудит.
     */
    public function grant(
        Employee $employee,
        ?User $actor,
        string $source = 'admin',
        ?string $evidenceRef = null,
        ?string $note = null,
    ): BiometricConsent {
        return DB::transaction(function () use ($employee, $actor, $source, $evidenceRef, $note): BiometricConsent {
            $previous = $this->activeFor($employee);
            if ($previous !== null) {
                $previous->forceFill([
                    'status' => 'revoked',
                    'revoked_at' => now(),
                    'revoked_by' => $actor?->id,
                ])->save();
            }

            $consent = BiometricConsent::query()->create([
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'policy_version' => $this->policyVersion(),
                'status' => 'active',
                'granted_at' => now(),
                'granted_by' => $actor?->id,
                'source' => $source,
                'evidence_ref' => $evidenceRef,
                'note' => $note,
            ]);

            $this->audit->log($actor, 'biometry.consent.granted', 'biometric_consent', $consent->id, null, [
                'employee_id' => $employee->id,
                'policy_version' => $consent->policy_version,
                'source' => $source,
            ], null, (int) $employee->company_id);

            return $consent;
        });
    }

    /** Отзыв согласия: профиль перестаёт использоваться, но журнал сохраняется. */
    public function revoke(Employee $employee, ?User $actor, ?string $reason = null): int
    {
        return DB::transaction(function () use ($employee, $actor, $reason): int {
            $updated = BiometricConsent::query()
                ->where('company_id', $employee->company_id)
                ->where('employee_id', $employee->id)
                ->active()
                ->update([
                    'status' => 'revoked',
                    'revoked_at' => now(),
                    'revoked_by' => $actor?->id,
                    'note' => $reason,
                ]);

            if ($updated === 0) {
                return 0;
            }

            // После отзыва шаблон не должен оставаться пригодным к использованию.
            BiometricProfile::query()
                ->where('employee_id', $employee->id)
                ->where('status', 'enrolled')
                ->update(['status' => 'disabled']);

            $this->audit->log($actor, 'biometry.consent.revoked', 'employee', $employee->id, null, [
                'policy_version' => $this->policyVersion(),
                'reason' => $reason,
                'profiles_disabled' => true,
            ], null, (int) $employee->company_id);

            return $updated;
        });
    }

    /** Enroll без действующего согласия запрещён. */
    public function assertActive(Employee $employee): void
    {
        if (! $this->hasActive($employee)) {
            throw ValidationException::withMessages([
                'employee_id' => __('Сначала зафиксируйте согласие на обработку биометрии по текущей версии политики (:version).', [
                    'version' => $this->policyVersion(),
                ]),
            ]);
        }
    }

    /**
     * Событие терминала допускается, если у сотрудника нет активного шаблона
     * либо согласие действительно. После отзыва профиль деактивируется, и
     * повторное использование биометрии блокируется.
     */
    public function allowsEvent(Employee $employee): bool
    {
        // Важно: после отзыва профиль уже 'disabled', но шаблон физически
        // остаётся — проверяем наличие шаблона, а не только статус 'enrolled'.
        $hasTemplate = BiometricProfile::query()
            ->where('employee_id', $employee->id)
            ->where('status', '!=', 'deleted')
            ->where(static fn ($q) => $q
                ->whereNotNull('vendor_template_ref')
                ->orWhereNotNull('template_hash'))
            ->exists();

        return ! $hasTemplate || $this->hasActive($employee);
    }
}
