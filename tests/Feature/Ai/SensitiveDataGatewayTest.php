<?php

declare(strict_types=1);

namespace Tests\Feature\Ai;

use App\Domains\Ai\DTO\AiExecutionContext;
use App\Domains\Ai\Services\SensitiveDataGateway;
use App\Models\Employee;
use Tests\TestCase;

final class SensitiveDataGatewayTest extends TestCase
{
    public function test_gateway_masks_pii_secrets_and_long_identifiers_with_stable_tokens(): void
    {
        $messages = app(SensitiveDataGateway::class)->prepare([
            ['role' => 'user', 'content' => 'Пишите anna@example.test, повтор anna@example.test, +998 90 123 45 67, api_key=super-secret-value и 12345678901234'],
            ['role' => 'tool', 'content' => 'Контакт anna@example.test'],
        ], null);

        self::assertNotNull($messages);
        $payload = (string) json_encode($messages, JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('anna@example.test', $payload);
        self::assertStringNotContainsString('super-secret-value', $payload);
        self::assertStringNotContainsString('12345678901234', $payload);
        self::assertSame(3, substr_count($payload, '[EMAIL_1]'));
        self::assertStringContainsString('[PHONE_1]', $payload);
        self::assertStringContainsString('[SECRET_1]', $payload);
        self::assertStringContainsString('[IDENTIFIER_1]', $payload);
    }

    public function test_gateway_blocks_external_llm_for_restricted_context(): void
    {
        $employee = Employee::make([
            'id' => 15,
            'user_id' => 12,
            'company_id' => 4,
            'employee_no' => 'AI-15',
        ]);
        $employee->setRelation('user', null);
        $context = AiExecutionContext::forEmployee($employee, 'documents.show', 'restricted');

        self::assertNull(app(SensitiveDataGateway::class)->prepare([
            ['role' => 'user', 'content' => 'Не отправлять наружу'],
        ], $context));

        self::assertNull(app(SensitiveDataGateway::class)->prepare([
            ['role' => 'user', 'content' => 'Не отправлять наружу'],
        ], $context, ['data_classification_ceiling' => 'restricted', 'is_local' => false]));
        self::assertNotNull(app(SensitiveDataGateway::class)->prepare([
            ['role' => 'user', 'content' => 'Разрешено в выделенном контуре'],
        ], $context, ['data_classification_ceiling' => 'restricted', 'is_local' => true]));
    }
}
