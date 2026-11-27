<?php

declare(strict_types=1);

namespace App\Domains\DashboardGen\Services;

use App\Models\BiDashboard;

/**
 * Контекст инструментального вызова Bumi внутри BI-дашборда.
 *
 * Дашборд фиксируется маршрутом и не принимается от модели в аргументах —
 * это убирает возможность подменить ID чужого дашборда. Сюда же инструменты
 * пишут undo-снимки: сервис чата сохраняет их в bi_chat_messages.payload.
 *
 * HITL (P0-3): отпечатки подтверждённых действий добавляются только сервером
 * после явного подтверждения пользователя. '*' — внутренний режим для прямых
 * вызовов из тестов/админских сценариев, никогда не приходит от модели.
 */
final class BiToolContext
{
    /** @var list<array<string, mixed>> */
    public array $undo = [];

    /** @param list<string> $approved */
    public function __construct(public readonly BiDashboard $dashboard, public array $approved = []) {}

    public function approve(string $fingerprint): void
    {
        if (! in_array($fingerprint, $this->approved, true)) {
            $this->approved[] = $fingerprint;
        }
    }

    public function isApproved(string $fingerprint): bool
    {
        return in_array('*', $this->approved, true) || in_array($fingerprint, $this->approved, true);
    }

    /** @param array<string, mixed> $snapshot */
    public function capture(array $snapshot): void
    {
        $this->undo[] = $snapshot;
    }
}
