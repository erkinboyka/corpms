<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ApiToken;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** P2-2a: версионированный контракт, OpenAPI-манифест и JSON-оболочка ошибок. */
final class V1ApiContractTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        $this->company = Company::create(['name' => 'API Co', 'code' => 'apico']);
        $this->user = User::factory()->create(['email' => 'api-admin@corpms.demo']);
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'employee_no' => 'API-1',
            'first_name' => 'Админ',
            'last_name' => 'Апиев',
            'status' => 'active',
        ]);
        EmployeeRole::create([
            'employee_id' => $employee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);

        $this->actingAs($this->user);
    }

    public function test_openapi_json_matches_registered_v1_routes(): void
    {
        $response = $this->getJson('/api/v1/openapi.json')->assertOk();

        $response->assertJsonPath('openapi', '3.0.3');
        $response->assertJsonPath('paths./api/v1/employees.get', fn (mixed $value): bool => is_array($value));
        $response->assertJsonPath('paths./api/v1/payroll/periods/{period}/export.get', fn (mixed $value): bool => is_array($value));
        $response->assertJsonPath('paths./api/v1/webhooks/{subscription}.delete', fn (mixed $value): bool => is_array($value));
        $response->assertJsonPath('paths./api/v1/tokens.post', fn (mixed $value): bool => is_array($value));
    }

    public function test_issue_token_returns_plain_once_and_stores_only_hash(): void
    {
        $response = $this->postJson('/api/v1/tokens', [
            'name' => '1C connector',
            'abilities' => ['employees.view', 'payroll.view'],
        ], ['Idempotency-Key' => 'issue-'.Str::random(12)])->assertCreated();

        $plain = (string) $response->json('token');
        self::assertStringStartsWith('api_', $plain);

        $token = ApiToken::query()->firstOrFail();
        self::assertSame(hash('sha256', $plain), $token->token_hash);
        self::assertDatabaseMissing('api_tokens', ['name' => $plain]);
        self::assertSame(['employees.view', 'payroll.view'], array_keys($token->abilities));
        self::assertSame('company', $token->abilities['employees.view']);
        $response->assertJsonMissingPath('api_token.token_hash');
    }

    public function test_api_errors_use_json_envelope_without_debug_data(): void
    {
        $response = $this->getJson('/api/v1/employees')->assertUnauthorized();

        $response->assertJsonPath('error.code', 'unauthenticated');
        $response->assertJsonMissingPath('exception');
        $response->assertJsonMissingPath('trace');
    }

    public function test_token_management_requires_integrations_manage(): void
    {
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'user_id' => User::factory()->create()->id,
            'employee_no' => 'API-2',
            'first_name' => 'Работник',
            'last_name' => 'Работников',
            'status' => 'active',
        ]);
        EmployeeRole::create([
            'employee_id' => $employee->id,
            'role_id' => Role::query()->where('slug', 'employee')->value('id'),
        ]);
        $user = User::findOrFail($employee->user_id);

        $this->actingAs($user)
            ->getJson('/api/v1/tokens')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'forbidden');
    }
}
