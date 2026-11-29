<?php

declare(strict_types=1);

namespace App\Domains\Biometric\Services;

use App\Domains\Audit\Services\AuditService;
use App\Models\BiometricDevice;
use App\Models\TerminalAcceptance;
use App\Models\User;
use App\Shared\Enums\TerminalAcceptanceStatus;
use App\Support\TenantGuard;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * HR-03: приёмка терминала в эксплуатацию.
 *
 * Приёмка привязана к компании, устройству и серийному номеру; event_id
 * позволяет безопасно повторить запрос. Включение обязательной проверки —
 * `corpms.hr.require_terminal_acceptance` (по умолчанию выключено, чтобы не
 * ломать уже работающие интеграции до целевой приёмки).
 */
class TerminalAcceptanceService
{
    public function __construct(protected AuditService $audit) {}

    /**
     * @param  array<string, bool>  $checklist
     */
    public function accept(
        BiometricDevice $device,
        User $actor,
        array $checklist,
        ?string $notes = null,
        ?string $eventId = null,
    ): TerminalAcceptance {
        TenantGuard::ensure($device, $actor->employee);

        if ($checklist === [] || in_array(false, $checklist, true)) {
            throw new LogicException('Терминал не принят: чек-лист не пройден');
        }

        if ($eventId !== null) {
            $replay = TerminalAcceptance::query()
                ->where('company_id', $device->company_id)
                ->where('event_id', $eventId)
                ->first();
            if ($replay !== null) {
                return $replay;
            }
        }

        return DB::transaction(function () use ($device, $actor, $checklist, $notes, $eventId): TerminalAcceptance {
            $fresh = BiometricDevice::query()->whereKey($device->id)->lockForUpdate()->firstOrFail();
            TenantGuard::ensure($fresh, $actor->employee);

            $accepted = TerminalAcceptance::query()
                ->where('company_id', $fresh->company_id)
                ->where('device_id', $fresh->id)
                ->where('serial_number', $fresh->serial_number)
                ->where('status', TerminalAcceptanceStatus::Accepted->value)
                ->first();
            if ($accepted !== null) {
                return $accepted;
            }

            $acceptance = TerminalAcceptance::create([
                'company_id' => $fresh->company_id,
                'device_id' => $fresh->id,
                'serial_number' => $fresh->serial_number,
                'status' => TerminalAcceptanceStatus::Accepted,
                'checklist' => $checklist,
                'notes' => $notes,
                'accepted_by' => $actor->employee?->id,
                'accepted_at' => now(),
                'event_id' => $eventId,
            ]);

            $this->audit->log(
                $actor,
                'terminal.accepted',
                'terminal_acceptance',
                (int) $acceptance->id,
                null,
                ['device_id' => (int) $fresh->id, 'serial_number' => $fresh->serial_number, 'checklist' => $checklist],
            );

            return $acceptance;
        });
    }

    public function isAccepted(BiometricDevice $device): bool
    {
        return TerminalAcceptance::query()
            ->where('company_id', $device->company_id)
            ->where('device_id', $device->id)
            ->where('serial_number', $device->serial_number)
            ->where('status', TerminalAcceptanceStatus::Accepted->value)
            ->exists();
    }
}
