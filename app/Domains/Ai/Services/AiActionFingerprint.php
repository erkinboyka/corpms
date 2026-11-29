<?php

declare(strict_types=1);

namespace App\Domains\Ai\Services;

/**
 * Стабильный отпечаток конкретного действия ИИ и ключ его выполненной копии.
 *
 * Порядок ключей аргументов не влияет на отпечаток; порядок элементов массивов
 * значим (список исполнителей — не множество). Отпечаток связывает действие с
 * компанией, планом и шагом, поэтому подтверждение нельзя перенести на другой
 * tenant, план или шаг. Ключ идемпотентности дополнительно фиксирует approver
 * и момент решения: повторное согласование того же шага даёт новый ключ,
 * но никогда не создаёт вторую запись с тем же ключом.
 */
final class AiActionFingerprint
{
    /** @param array<string, mixed> $args */
    public static function forStep(
        int $companyId,
        int $planId,
        int $stepId,
        string $tool,
        array $args,
    ): string {
        return self::hash([
            'company' => $companyId,
            'plan' => $planId,
            'step' => $stepId,
            'tool' => $tool,
            'args' => self::canonical($args),
        ]);
    }

    /** @param array<string, mixed> $args */
    public static function idempotencyKey(
        int $companyId,
        int $planId,
        int $stepId,
        string $tool,
        array $args,
        int $approverId,
        string $decisionAt,
    ): string {
        return self::hash([
            'company' => $companyId,
            'plan' => $planId,
            'step' => $stepId,
            'tool' => $tool,
            'args' => self::canonical($args),
            'approver' => $approverId,
            'decided_at' => $decisionAt,
        ]);
    }

    /**
     * Рекурсивно сортирует ключи ассоциативных массивов; порядок списков сохранён.
     *
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    public static function canonical(array $value): array
    {
        $result = [];

        foreach ($value as $key => $item) {
            $normalizedKey = is_int($key) ? $key : (string) $key;
            $result[$normalizedKey] = is_array($item) ? self::canonical($item) : $item;
        }

        ksort($result, SORT_STRING);

        return $result;
    }

    /** @param array<string, mixed> $payload */
    private static function hash(array $payload): string
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return hash('sha256', $encoded === false ? '' : $encoded);
    }
}
