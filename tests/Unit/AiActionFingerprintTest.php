<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domains\Ai\Services\AiActionFingerprint;
use PHPUnit\Framework\TestCase;

final class AiActionFingerprintTest extends TestCase
{
    public function test_canonical_form_sorts_keys_recursively_and_keeps_list_order(): void
    {
        $canonical = AiActionFingerprint::canonical([
            'z' => 1,
            'a' => [
                'y' => 2,
                'x' => 3,
            ],
            'items' => [
                ['b' => 2, 'a' => 1],
                ['a' => 3],
            ],
        ]);

        self::assertSame(['a', 'items', 'z'], array_keys($canonical));
        self::assertSame(['x' => 3, 'y' => 2], $canonical['a']);
        self::assertSame([['a' => 1, 'b' => 2], ['a' => 3]], $canonical['items']);
    }

    public function test_fingerprint_is_stable_for_argument_key_order_but_scoped_to_tenant_plan_and_step(): void
    {
        $args = ['title' => 'Отчёт', 'priority' => 'high'];
        $reordered = ['priority' => 'high', 'title' => 'Отчёт'];

        $base = AiActionFingerprint::forStep(10, 20, 30, 'create_task', $args);

        self::assertSame($base, AiActionFingerprint::forStep(10, 20, 30, 'create_task', $reordered));
        self::assertNotSame($base, AiActionFingerprint::forStep(11, 20, 30, 'create_task', $args));
        self::assertNotSame($base, AiActionFingerprint::forStep(10, 21, 30, 'create_task', $args));
        self::assertNotSame($base, AiActionFingerprint::forStep(10, 20, 31, 'create_task', $args));
        self::assertNotSame($base, AiActionFingerprint::forStep(10, 20, 30, 'send_email', $args));
        self::assertNotSame($base, AiActionFingerprint::forStep(10, 20, 30, 'create_task', ['title' => 'Другой', 'priority' => 'high']));
    }

    public function test_idempotency_key_binds_approver_and_decision_time(): void
    {
        $args = ['title' => 'Отчёт'];
        $base = AiActionFingerprint::idempotencyKey(10, 20, 30, 'create_task', $args, 7, '2026-11-29T10:00:00+05:00');

        self::assertSame(64, strlen($base));
        self::assertSame($base, AiActionFingerprint::idempotencyKey(10, 20, 30, 'create_task', ['title' => 'Отчёт'], 7, '2026-11-29T10:00:00+05:00'));
        self::assertNotSame($base, AiActionFingerprint::idempotencyKey(10, 20, 30, 'create_task', $args, 8, '2026-11-29T10:00:00+05:00'));
        self::assertNotSame($base, AiActionFingerprint::idempotencyKey(10, 20, 30, 'create_task', $args, 7, '2026-11-29T10:00:01+05:00'));
    }
}
