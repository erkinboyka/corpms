<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Services;

use App\Domains\Audit\Services\AuditService;
use App\Models\AppNotification;
use App\Models\Employee;
use App\Models\NotificationDigestItem;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Support\SettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * P1-3: пользовательские настройки центральной шины NotificationService.
 *
 * Правила применяются в notify(): сначала конкретный (channel, type), затем
 * wildcard канала ('*'), затем безопасный default. Критические типы
 * (signature.otp, security.2fa_locked) настройками не перекрываются никогда.
 */
class NotificationPreferenceService
{
    public const WILDCARD = '*';

    public const DIGEST_INSTANT = 'instant';

    public const DIGEST_DAILY = 'daily';

    public const CHANNEL_APP = 'app';

    public const CHANNEL_TELEGRAM = 'telegram';

    public const CHANNEL_EMAIL = 'email';

    public const TYPE_SIGNATURE_OTP = 'signature.otp';

    public const TYPE_2FA_LOCKED = 'security.2fa_locked';

    /** Не более N уведомлений на канал сотрудника в окне rate-limit. */
    private const RATE_LIMIT = 20;

    private const RATE_WINDOW_MINUTES = 60;

    /** Одинаковое событие с тем же subject в коротком окне считается дублем. */
    private const DEDUPE_SECONDS = 60;

    public function __construct(
        protected AuditService $audit,
        protected SettingsService $settings,
    ) {}

    /** @return array<string, string> */
    public function channels(): array
    {
        return [
            self::CHANNEL_APP => __('В приложении'),
            self::CHANNEL_TELEGRAM => __('Telegram'),
        ];
    }

    /**
     * @return array<string, array{label: string, critical: bool}>
     */
    public function types(): array
    {
        return [
            'attendance.late' => ['label' => __('Моё опоздание'), 'critical' => false],
            'attendance.late_director' => ['label' => __('Опоздание в отделе'), 'critical' => false],
            'attendance.offsite.requested' => ['label' => __('Заявка на удалённую работу'), 'critical' => false],
            'attendance.offsite.approved' => ['label' => __('Решение по удалённой работе'), 'critical' => false],
            'attendance.offsite.rejected' => ['label' => __('Отклонение удалённой работы'), 'critical' => false],
            'attendance.correction.decided' => ['label' => __('Решение по корректировке табеля'), 'critical' => false],
            'employee.history_recorded' => ['label' => __('Кадровое изменение'), 'critical' => false],
            'task.reminder' => ['label' => __('Напоминание о задаче'), 'critical' => false],
            'task.recurrence_generated' => ['label' => __('Создана повторяющаяся задача'), 'critical' => false],
            'purchase.requisition.status' => ['label' => __('Статус закупочной заявки'), 'critical' => false],
            'lms_bumi_scenario' => ['label' => __('Сценарий Bumi в обучении'), 'critical' => false],
            'support.ticket_created' => ['label' => __('Новый тикет поддержки'), 'critical' => false],
            'support.assigned' => ['label' => __('Тикет назначен вам'), 'critical' => false],
            'support.message' => ['label' => __('Сообщение в тикете'), 'critical' => false],
            'support.status_changed' => ['label' => __('Смена статуса тикета'), 'critical' => false],
            'support.automation' => ['label' => __('Автоматизация по тикету'), 'critical' => false],
            'support.sla_breached' => ['label' => __('Нарушение SLA тикета'), 'critical' => false],
            'marketing.prepared' => ['label' => __('Кампания подготовлена'), 'critical' => false],
            'ai.action.approved' => ['label' => __('План действий Bumi согласован'), 'critical' => false],
            'ai.action.rejected' => ['label' => __('План действий Bumi отклонён'), 'critical' => false],
            'ai.action.succeeded' => ['label' => __('Действие Bumi выполнено'), 'critical' => false],
            'ai.action.failed' => ['label' => __('Ошибка действия Bumi'), 'critical' => false],
            self::TYPE_SIGNATURE_OTP => ['label' => __('Код для подписи'), 'critical' => true],
            self::TYPE_2FA_LOCKED => ['label' => __('Блокировка 2FA'), 'critical' => true],
        ];
    }

    /** @return list<string> */
    public function criticalTypes(): array
    {
        return array_keys(array_filter($this->types(), static fn (array $meta): bool => $meta['critical']));
    }

    public function isCritical(string $type): bool
    {
        return in_array($type, $this->criticalTypes(), true);
    }

    /** @return list<string> */
    public function timezoneOptions(Employee $employee): array
    {
        $options = ['UTC', 'Europe/Moscow', 'Europe/Kyiv', 'Asia/Almaty', 'Asia/Tashkent'];
        $companyTz = $employee->company?->timezone;
        if (is_string($companyTz) && $companyTz !== '') {
            $options[] = $companyTz;
        }
        $current = NotificationPreference::query()
            ->where('employee_id', $employee->id)
            ->whereNotNull('timezone_override')
            ->distinct()
            ->pluck('timezone_override');
        foreach ($current as $tz) {
            $options[] = (string) $tz;
        }

        return array_values(array_unique($options));
    }

    /**
     * @return array{channels: array<string, string>, types: array<string, array{label: string, critical: bool}>, defaults: array<string, ?NotificationPreference>, rows: array<string, array<string, array{specific: ?NotificationPreference, effective: ?NotificationPreference, enabled: bool}> >}
     */
    public function settingsFor(Employee $employee): array
    {
        $prefs = NotificationPreference::query()
            ->where('employee_id', $employee->id)
            ->get()
            ->keyBy(static fn (NotificationPreference $p): string => $p->channel.'|'.$p->type);

        $channels = $this->channels();
        $types = $this->types();
        $defaults = [];
        $rows = [];

        foreach (array_keys($channels) as $channel) {
            /** @var NotificationPreference|null $wildcard */
            $wildcard = $prefs->get($channel.'|'.self::WILDCARD);
            $defaults[$channel] = $wildcard;

            foreach (array_keys($types) as $type) {
                /** @var NotificationPreference|null $specific */
                $specific = $prefs->get($channel.'|'.$type);
                $effective = $specific ?? $wildcard;
                $rows[$channel][$type] = [
                    'specific' => $specific,
                    'effective' => $effective,
                    'enabled' => $this->isCritical($type) || (bool) ($effective?->enabled ?? true),
                ];
            }
        }

        return [
            'channels' => $channels,
            'types' => $types,
            'defaults' => $defaults,
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(Employee $employee, array $input, ?User $actor): void
    {
        if ($actor !== null && (int) $actor->id !== (int) $employee->user_id) {
            abort(403, __('Можно менять только свои настройки уведомлений'));
        }

        $channels = $this->channels();
        $types = $this->types();
        $validated = [];
        $errors = [];

        foreach ($input as $channel => $typesInput) {
            if (! array_key_exists($channel, $channels) || ! is_array($typesInput)) {
                $errors['preferences.'.$channel] = __('Недопустимый канал уведомлений.');

                continue;
            }

            foreach ($typesInput as $type => $fields) {
                if (! is_array($fields)) {
                    $errors['preferences.'.$channel.'.'.$type] = __('Некорректная настройка.');

                    continue;
                }
                if ($type !== self::WILDCARD && ! array_key_exists($type, $types)) {
                    $errors['preferences.'.$channel.'.'.$type] = __('Неизвестный тип уведомления.');

                    continue;
                }
                if ($this->isCritical((string) $type)) {
                    $errors['preferences.'.$channel.'.'.$type] = __('Критические уведомления нельзя отключать.');

                    continue;
                }

                // Для конкретного типа форма шлёт только enabled; режим доставки
                // задаётся на уровне канала ('*'). Остальные поля допустимы,
                // но необязательны — это оставляет путь для будущих точечных правил.
                $rules = [
                    'enabled' => ['required', 'boolean'],
                    'digest_mode' => ['sometimes', 'string', 'in:'.self::DIGEST_INSTANT.','.self::DIGEST_DAILY],
                    'quiet_from' => ['nullable', 'string', 'date_format:H:i'],
                    'quiet_to' => ['nullable', 'string', 'date_format:H:i'],
                    'muted_until' => ['nullable', 'date', 'after:now'],
                    'timezone_override' => ['nullable', 'string', 'max:64'],
                ];
                if ($type === self::WILDCARD) {
                    $rules['digest_mode'] = ['required', 'string', 'in:'.self::DIGEST_INSTANT.','.self::DIGEST_DAILY];
                }

                $validator = Validator::make($fields, $rules);
                if ($validator->fails()) {
                    $errors['preferences.'.$channel.'.'.$type] = $validator->errors()->first();

                    continue;
                }

                $data = $validator->validated();

                if ((bool) ($data['quiet_from'] ?? false) !== (bool) ($data['quiet_to'] ?? false)) {
                    $errors['preferences.'.$channel.'.'.$type] = __('Укажите оба времени тихого периода.');

                    continue;
                }
                $timezone = $data['timezone_override'] ?? null;
                if (is_string($timezone) && $timezone !== '' && ! in_array($timezone, timezone_identifiers_list(), true)) {
                    $errors['preferences.'.$channel.'.'.$type] = __('Неизвестный часовой пояс.');

                    continue;
                }

                $validated[] = [
                    'channel' => (string) $channel,
                    'type' => (string) $type,
                    'enabled' => (bool) $data['enabled'],
                    'digest_mode' => (string) ($data['digest_mode'] ?? self::DIGEST_INSTANT),
                    'quiet_from' => $data['quiet_from'] ?? null,
                    'quiet_to' => $data['quiet_to'] ?? null,
                    'muted_until' => $data['muted_until'] ?? null,
                    'timezone_override' => $timezone,
                ];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        if ($validated === []) {
            throw ValidationException::withMessages(['preferences' => __('Нечего сохранять.')]);
        }

        $old = NotificationPreference::query()
            ->where('employee_id', $employee->id)
            ->get()
            ->map(static fn (NotificationPreference $p): array => $p->only([
                'channel', 'type', 'enabled', 'digest_mode', 'quiet_from', 'quiet_to', 'muted_until', 'timezone_override',
            ]))
            ->values()
            ->all();

        DB::transaction(function () use ($employee, $validated): void {
            foreach ($validated as $row) {
                NotificationPreference::query()->updateOrCreate(
                    [
                        'employee_id' => $employee->id,
                        'channel' => $row['channel'],
                        'type' => $row['type'],
                    ],
                    [
                        'enabled' => $row['enabled'],
                        'digest_mode' => $row['digest_mode'],
                        'quiet_from' => $row['quiet_from'],
                        'quiet_to' => $row['quiet_to'],
                        'muted_until' => $row['muted_until'],
                        'timezone_override' => $row['timezone_override'],
                    ],
                );
            }
        });

        $new = NotificationPreference::query()
            ->where('employee_id', $employee->id)
            ->get()
            ->map(static fn (NotificationPreference $p): array => $p->only([
                'channel', 'type', 'enabled', 'digest_mode', 'quiet_from', 'quiet_to', 'muted_until', 'timezone_override',
            ]))
            ->values()
            ->all();

        $this->audit->log(
            $actor,
            'notification.preferences.updated',
            'employee',
            $employee->id,
            $old,
            $new,
            null,
            (int) $employee->company_id,
        );
    }

    /**
     * @return array{action: string, preference: ?NotificationPreference, available_at: ?CarbonImmutable, reason: string}
     */
    public function decision(Employee $employee, string $channel, string $type): array
    {
        if ($this->isCritical($type)) {
            return ['action' => 'send', 'preference' => null, 'available_at' => null, 'reason' => 'critical'];
        }

        $preference = $this->effective($employee, $channel, $type);

        if ($preference === null) {
            return ['action' => 'send', 'preference' => null, 'available_at' => null, 'reason' => 'default'];
        }
        if (! $preference->enabled) {
            return ['action' => 'skip', 'preference' => $preference, 'available_at' => null, 'reason' => 'disabled'];
        }
        if ($preference->muted_until !== null && $preference->muted_until->isFuture()) {
            return ['action' => 'skip', 'preference' => $preference, 'available_at' => null, 'reason' => 'muted'];
        }

        $quietEndsAt = $this->quietEndsAt($employee, $preference);
        if ($quietEndsAt !== null) {
            return ['action' => 'digest', 'preference' => $preference, 'available_at' => $quietEndsAt, 'reason' => 'quiet_hours'];
        }

        if ($preference->digest_mode === self::DIGEST_DAILY) {
            return [
                'action' => 'digest',
                'preference' => $preference,
                'available_at' => $this->nextDigestAt($employee, $preference),
                'reason' => 'daily_digest',
            ];
        }

        return ['action' => 'send', 'preference' => $preference, 'available_at' => null, 'reason' => 'instant'];
    }

    public function effective(Employee $employee, string $channel, string $type): ?NotificationPreference
    {
        return NotificationPreference::query()
            ->where('employee_id', $employee->id)
            ->where('channel', $channel)
            ->whereIn('type', [$type, self::WILDCARD])
            ->get()
            ->sortByDesc(static fn (NotificationPreference $p): int => $p->type === $type ? 1 : 0)
            ->first();
    }

    public function rateLimited(Employee $employee, string $channel): bool
    {
        return AppNotification::query()
            ->where('recipient_id', $employee->id)
            ->where('channel', $channel)
            ->where('created_at', '>=', now()->subMinutes(self::RATE_WINDOW_MINUTES))
            ->count() >= self::RATE_LIMIT;
    }

    public function isDuplicate(
        Employee $employee,
        string $channel,
        string $type,
        string $title,
        ?string $body,
        ?object $subject,
    ): bool {
        $since = now()->subSeconds(self::DEDUPE_SECONDS);
        $subjectType = $subject !== null ? $subject::class : null;
        $subjectId = $subject?->getKey();

        $sent = AppNotification::query()
            ->where('recipient_id', $employee->id)
            ->where('channel', $channel)
            ->where('type', $type)
            ->where('title', $title)
            ->where('body', $body)
            ->where('created_at', '>=', $since);
        if ($subjectType === null) {
            $sent->whereNull('subject_type')->whereNull('subject_id');
        } else {
            $sent->where('subject_type', $subjectType)->where('subject_id', $subjectId);
        }
        if ($sent->exists()) {
            return true;
        }

        $queued = NotificationDigestItem::query()
            ->where('employee_id', $employee->id)
            ->where('channel', $channel)
            ->where('type', $type)
            ->where('title', $title)
            ->where('body', $body)
            ->where('created_at', '>=', $since);
        if ($subjectType === null) {
            $queued->whereNull('subject_type')->whereNull('subject_id');
        } else {
            $queued->where('subject_type', $subjectType)->where('subject_id', $subjectId);
        }

        return $queued->exists();
    }

    public function queueDigest(
        Employee $employee,
        string $channel,
        string $type,
        string $title,
        ?string $body,
        ?object $subject,
        CarbonImmutable $availableAt,
    ): void {
        NotificationDigestItem::query()->create([
            'employee_id' => $employee->id,
            'channel' => $channel,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'subject_type' => $subject !== null ? $subject::class : null,
            'subject_id' => $subject?->getKey(),
            'available_at' => $availableAt->utc()->toDateTimeString(),
            'created_at' => now(),
        ]);
    }

    private function localNow(Employee $employee, ?NotificationPreference $preference): CarbonImmutable
    {
        $timezone = $preference->timezone_override
            ?? $employee->company?->timezone
            ?? config('app.timezone', 'UTC');

        try {
            return CarbonImmutable::now(is_string($timezone) && $timezone !== '' ? $timezone : 'UTC');
        } catch (Throwable) {
            return CarbonImmutable::now('UTC');
        }
    }

    /** Конец тихого периода; null — сейчас не тихое время. */
    private function quietEndsAt(Employee $employee, NotificationPreference $preference): ?CarbonImmutable
    {
        if ($preference->quiet_from === null || $preference->quiet_to === null
            || $preference->quiet_from === '' || $preference->quiet_to === '') {
            return null;
        }

        $now = $this->localNow($employee, $preference);
        $from = CarbonImmutable::today($now->getTimezone()->getName())->setTimeFromTimeString($preference->quiet_from);
        $to = CarbonImmutable::today($now->getTimezone()->getName())->setTimeFromTimeString($preference->quiet_to);

        if ($from->equalTo($to)) {
            return null;
        }

        if ($from->lt($to)) {
            return $now->greaterThanOrEqualTo($from) && $now->lessThanOrEqualTo($to) ? $to : null;
        }

        // Период переходит через полночь (например, 22:00–07:00).
        if ($now->greaterThanOrEqualTo($from)) {
            return $to->addDay();
        }
        if ($now->lessThanOrEqualTo($to)) {
            return $to;
        }

        return null;
    }

    private function nextDigestAt(Employee $employee, NotificationPreference $preference): CarbonImmutable
    {
        $hour = (int) $this->settings->get('corpms.notifications.daily_summary_hour', 8);
        $hour = max(0, min(23, $hour));
        $now = $this->localNow($employee, $preference);
        $next = $now->setTime($hour, 0, 0);

        return $next->lessThanOrEqualTo($now) ? $next->addDay() : $next;
    }
}
