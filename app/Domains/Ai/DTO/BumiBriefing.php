<?php

declare(strict_types=1);

namespace App\Domains\Ai\DTO;

use App\Shared\Enums\BumiMood;

/**
 * Утренний брифинг Bumi: не набор плиток, а осмысленный порядок действий.
 *
 * Каждый пункт — факт из уже собранных данных дашборда и явная причина,
 * почему Bumi вообще обратил на него внимание. Настроение привязано к
 * наличию срочных действий, а не к таймеру.
 */
final readonly class BumiBriefing
{
    /**
     * @param  list<array{icon: string, label: string, value: string, url: string, tone: string, hint: string, reason: string, confidence: float, action: array{label: string, url: string}|null}>  $items
     * @param  array{name: string, count: int, url: string}|null  $topContributor
     */
    public function __construct(
        public BumiMood $mood,
        public string $reason,
        public string $line,
        public string $summary,
        public array $items,
        public ?array $topContributor = null,
        public float $confidence = 0.0,
        public string $explanation = '',
    ) {}

    public function urgent(): bool
    {
        return $this->items !== [];
    }

    public function confidenceLabel(): string
    {
        return match (true) {
            $this->confidence >= 0.8 => __('Уверенность: высокая'),
            $this->confidence >= 0.55 => __('Уверенность: средняя'),
            default => __('Уверенность: низкая'),
        };
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'mood' => $this->mood->value,
            'reason' => $this->reason,
            'line' => $this->line,
            'summary' => $this->summary,
            'items' => $this->items,
            'top_contributor' => $this->topContributor,
            'confidence' => $this->confidence,
            'explanation' => $this->explanation,
        ];
    }
}
