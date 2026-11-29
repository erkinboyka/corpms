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
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** P2-2a: bearer-аутентификация без сессии, abilities, expiry и revoke. */
final class ApiTokenAuthTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        $this->company = Company::create(['name' => 'Auth Co', 'code' => 'authco']);
        $this->user = User::factory()->create(['email' => 'auth-admin@corpms.demo']);
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'employee_no' => 'AUTH-1',
            'first_name' => 'Админ',
            'last_name' => 'Токенов',
            'status' => 'active',
        ]);
        EmployeeRole::create([
            'employee_id' => $employee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);

        $this->actingAs($this->user);
    }

    private function issue(array $abilities): string
    {
        $response = $this->postJson('/api/v1/tokens', [
            'name' => 'auth test',
            'abilities' => $abilities,
        ], ['Idempotency-Key' => 'auth-'.Str::random(12)])->assertCreated();

        return (string) $response->json('token');
    }

    /** @param array<string, string> $headers */
    private function getWithToken(string $url, string $token): TestResponse
    {
        return $this->getJson($url, ['Authorization' => 'Bearer '.$token]);
    }

    public function test_valid_api_token_reads_employees(): void
    {
        Employee::create([
            'company_id' => $this->company->id,
            'user_id' => User::factory()->create()->id,
            'employee_no' => 'AUTH-2',
            'first_name' => 'Иван',
            'last_name' => 'Петров',
            'status' => 'active',
        ]);

        $token = $this->issue(['employees.view']);

        $response = $this->getWithToken('/api/v1/employees', $token)->assertOk();

        $numbers = array_column($response->json('data'), 'employee_no');
        self::assertContains('AUTH-1', $numbers);
        self::assertContains('AUTH-2', $numbers);
        $response->assertJsonPath('meta.total', 2);
    }

    public function test_missing_invalid_and_non_api_tokens_are_rejected(): void
    {
        $this->getJson('/api/v1/employees')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'unauthenticated');

        foreach (['bio_wrong', 'api_wrong'] as $bad) {
            $this->getWithToken('/api/v1/employees', $bad)
                ->assertUnauthorized()
                ->assertJsonPath('error.code', 'unauthenticated');
        }
    }

    public function test_missing_ability_is_forbidden(): void
    {
        $token = $this->issue(['payroll.view']);

        $this->getWithToken('/api/v1/employees', $token)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'forbidden');
    }

    public function test_revoked_token_cannot_be_used(): void
    {
        $token = $this->issue(['employees.view']);
        $record = ApiToken::query()->firstOrFail();

        $this->deleteJson('/api/v1/tokens/'.$record->id, [], [
            'Idempotency-Key' => 'revoke-'.Str::random(12),
        ])->assertOk()->assertJsonPath('revoked', true);

        $this->getWithToken('/api/v1/employees', $token)->assertUnauthorized();
    }

    public function test_expired_token_is_rejected(): void
    {
        $token = $this->issue(['employees.view']);
        ApiToken::query()->firstOrFail()->forceFill([
            'expires_at' => now()->subMinute(),
        ])->save();

        $this->getWithToken('/api/v1/employees', $token)->assertUnauthorized();
    }
}
