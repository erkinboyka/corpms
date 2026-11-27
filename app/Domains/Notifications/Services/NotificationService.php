<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Services;

use App\Models\AppNotification;
use App\Models\Employee;
use App\Models\NotificationDigestItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Центральная шина уведомлений (п.13, 71 ТЗ):
 *  - in-app: attendance_notifications читаются в UI (колокольчик);
 *  - telegram: http-запрос в Bot API, если канал выбран и у сотрудника есть chat_id.
 *
 * P1-3: все одиночные доставки проходят через пользовательские настройки.
 * Критические типы (OTP, блокировка 2FA) доставляются независимо от настроек.
 */
class NotificationService
{
    public const CHANNEL_APP = 'app';

    public const CHANNEL_TELEGRAM = 'telegram';

    public const CHANNEL_EMAIL = 'email';

    public function __construct(protected NotificationPreferenceService $preferences) {}

    /**
     * @return AppNotification|null null — доставка подавлена настройками,
     *                              отложена в дайджест, задублирована или rate-limited.
     */
    public function notify(
        Employee $recipient,
        string $type,
        string $title,
        ?string $body = null,
        ?object $subject = null,
        string $channel = self::CHANNEL_APP,
    ): ?AppNotification {
        $decision = $this->preferences->decision($recipient, $channel, $type);

        if ($decision['action'] === 'skip') {
            return null;
        }

        $critical = $this->preferences->isCritical($type);

        // Идентичное событие не должно дублироваться ни в ленте, ни в очереди дайджеста.
        if (! $critical && $this->preferences->isDuplicate($recipient, $channel, $type, $title, $body, $subject)) {
            return null;
        }

        if ($decision['action'] === 'digest' && $decision['available_at'] !== null) {
            $this->preferences->queueDigest($recipient, $channel, $type, $title, $body, $subject, $decision['available_at']);

            return null;
        }

        if (! $critical && $this->preferences->rateLimited($recipient, $channel)) {
            return null;
        }

        $notification = AppNotification::create([
            'recipient_id' => $recipient->id,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'subject_type' => $subject !== null ? $subject::class : null,
            'subject_id' => $subject?->getKey(),
            'channel' => $channel,
        ]);

        if ($channel === self::CHANNEL_TELEGRAM) {
            $this->sendTelegram($recipient, $title, $body);
        }

        return $notification;
    }

    /** Массовая рассылка в Telegram (шедуляр/события). */
    public function broadcastTelegram(iterable $employees, string $title, ?string $body = null): int
    {
        $sent = 0;

        foreach ($employees as $employee) {
            try {
                if ($this->sendTelegram($employee, $title, $body)) {
                    $sent++;
                }
            } catch (Throwable $e) {
                Log::warning('telegram broadcast failed', ['employee_id' => $employee->id, 'error' => $e->getMessage()]);
            }
        }

        return $sent;
    }

    /**
     * Доставка отложенных сводок. Вызывается hourly-шедуляром; берём только
     * те записи, время которых уже наступило (тихие часы / daily digest).
     */
    public function flushDigests(): int
    {
        $due = NotificationDigestItem::query()
            ->where('available_at', '<=', now())
            ->orderBy('employee_id')
            ->orderBy('channel')
            ->get();

        $sent = 0;

        foreach ($due->groupBy(static fn (NotificationDigestItem $item): string => $item->employee_id.'|'.$item->channel) as $group) {
            /** @var Collection<int, NotificationDigestItem> $group */
            $first = $group->first();
            if ($first === null) {
                continue;
            }

            $employee = Employee::query()->find($first->employee_id);
            if ($employee === null) {
                NotificationDigestItem::query()->whereKey($group->pluck('id'))->delete();

                continue;
            }

            $channel = (string) $first->channel;
            $wildcard = $this->preferences->effective($employee, $channel, NotificationPreferenceService::WILDCARD);
            if ($wildcard !== null
                && (! $wildcard->enabled || ($wildcard->muted_until !== null && $wildcard->muted_until->isFuture()))) {
                // Пользователь отключил канал уже после постановки в очередь.
                NotificationDigestItem::query()->whereKey($group->pluck('id'))->delete();

                continue;
            }

            // Критические типы никогда не попадают в дайджест: они идут instant.
            $items = $group->reject(fn (NotificationDigestItem $item): bool => $this->preferences->isCritical($item->type));
            if ($items->isEmpty()) {
                NotificationDigestItem::query()->whereKey($group->pluck('id'))->delete();

                continue;
            }

            $lines = $items->take(20)->map(static function (NotificationDigestItem $item): string {
                $line = '• '.$item->title;
                if ($item->body !== null && $item->body !== '') {
                    $line .= ' — '.Str::limit($item->body, 120);
                }

                return Str::limit($line, 180);
            })->implode("\n");

            $title = __('Сводка уведомлений');
            $body = $lines.($items->count() > 20 ? "\n".__('и ещё :count.', ['count' => $items->count() - 20]) : '');

            AppNotification::create([
                'recipient_id' => $employee->id,
                'type' => 'notification.digest',
                'title' => $title,
                'body' => $body,
                'channel' => $channel,
            ]);

            if ($channel === self::CHANNEL_TELEGRAM) {
                $this->sendTelegram($employee, $title, $body);
            }

            NotificationDigestItem::query()->whereKey($group->pluck('id'))->delete();
            $sent++;
        }

        return $sent;
    }

    /** Telegram Bot API: sendMessage. Сотрудники без chat_id пропускаются. */
    public function sendTelegram(Employee $employee, string $title, ?string $body = null): bool
    {
        $chatId = $employee->telegram_chat_id;

        if ($chatId === null || $chatId === '') {
            return false;
        }

        $token = config('corpms.telegram.bot_token');

        if ($token === null || $token === '') {
            // не сконфигурировано: отложено (не роняем основной поток)
            return false;
        }

        $response = Http::timeout(5)
            ->post("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $body === null ? $title : $title."\n\n".$body,
                'parse_mode' => 'HTML',
            ]);

        if ($response->successful()) {
            return true;
        }

        Log::warning('telegram sendMessage failed', [
            'employee_id' => $employee->id,
            'status' => $response->status(),
        ]);

        return false;
    }

    /** Пометить прочитанным (проверка владельца — на уровне контроллера). */
    public function markRead(AppNotification $notification): void
    {
        $notification->forceFill(['read_at' => now()])->saveQuietly();
    }

    public function unreadCount(Employee $recipient): int
    {
        return AppNotification::query()
            ->where('recipient_id', $recipient->id)
            ->whereNull('read_at')
            ->count();
    }

    public function recentFor(Employee $recipient, int $limit = 20): Collection
    {
        return AppNotification::query()
            ->where('recipient_id', $recipient->id)
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }
}
