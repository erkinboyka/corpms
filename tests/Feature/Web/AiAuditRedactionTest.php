<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Domains\Ai\Services\AiToolRegistry;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * P0-1: Audit Log AI-инструментов не содержит PII, секретов и лишних полей.
 */
class AiAuditRedactionTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Employee $admin;

    protected Employee $worker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        $this->company = Company::create(['name' => 'Audit Co', 'code' => 'auditco']);

        $adminUser = User::factory()->create();
        $workerUser = User::factory()->create();
        $this->admin = $this->employee('A-1', $adminUser->id, 'super_admin');
        $this->worker = $this->employee('W-1', $workerUser->id, 'employee');

        $this->actingAs($adminUser);
    }

    protected function employee(string $no, int $userId, string $roleSlug): Employee
    {
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'user_id' => $userId,
            'employee_no' => $no,
            'first_name' => 'Тест',
            'last_name' => $no,
            'status' => 'active',
        ]);
        EmployeeRole::create([
            'employee_id' => $employee->id,
            'role_id' => Role::query()->where('slug', $roleSlug)->value('id'),
        ]);

        return $employee;
    }

    public function test_denied_tool_redacts_pii_and_secrets_in_arguments(): void
    {
        $result = app(AiToolRegistry::class)->execute($this->worker, 'create_task', [
            'title' => 'Позвонить ivan@example.com +7 999 123-45-67',
            'description' => 'Ключ sk-abcdefgh1234',
        ]);

        self::assertFalse($result['ok']);

        $entry = AuditLog::query()->where('action', 'ai.tool.denied')->sole();
        $json = (string) json_encode($entry->new_value, JSON_UNESCAPED_UNICODE);

        self::assertStringNotContainsString('ivan@example.com', $json);
        self::assertStringNotContainsString('+7 999 123-45-67', $json);
        self::assertStringNotContainsString('sk-abcdefgh1234', $json);
        self::assertStringContainsString('[email]', $json);
        self::assertStringContainsString('[phone]', $json);
        self::assertStringContainsString('[secret]', $json);
    }

    public function test_arguments_outside_tool_schema_are_not_audited(): void
    {
        app(AiToolRegistry::class)->execute($this->admin, 'search_documents', [
            'query' => 'бюджет',
            'evil_secret' => 'should-not-be-stored',
        ]);

        $entry = AuditLog::query()->where('action', 'ai.tool.invalid')->sole();
        $args = (array) ($entry->new_value['args'] ?? []);

        self::assertSame(['query'], array_keys($args));
        self::assertSame('бюджет', $args['query']);
        self::assertArrayNotHasKey('evil_secret', $args);
    }

    public function test_successful_call_redacts_free_text_query(): void
    {
        $result = app(AiToolRegistry::class)->execute($this->admin, 'search_documents', [
            'query' => 'ivan@example.com',
        ]);

        self::assertTrue($result['ok']);

        $entry = AuditLog::query()->where('action', 'ai.tool.called')->sole();
        self::assertSame('[email]', $entry->new_value['args']['query'] ?? null);
    }
}
