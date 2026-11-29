<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\PayrollPeriod;
use App\Models\Role;
use App\Models\User;
use App\Models\WebhookSubscription;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** P2-2a: межтенантная изоляция публичного API по сотрудникам и зарплате. */
final class ApiTenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Company $mine;

    private Company $foreign;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);

        $this->mine = Company::create(['name' => 'Tenant A', 'code' => 'tenanta']);
        $this->foreign = Company::create(['name' => 'Tenant B', 'code' => 'tenantb']);

        $user = User::factory()->create(['email' => 'tenant-admin@corpms.demo']);
        $employee = Employee::create([
            'company_id' => $this->mine->id,
            'user_id' => $user->id,
            'employee_no' => 'T-A-1',
            'first_name' => 'Админ',
            'last_name' => 'Тенантов',
            'status' => 'active',
        ]);
        EmployeeRole::create([
            'employee_id' => $employee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);

        $this->actingAs($user);
        $this->token = (string) $this->postJson('/api/v1/tokens', [
            'name' => 'tenant api',
            'abilities' => ['employees.view', 'payroll.view'],
        ], ['Idempotency-Key' => 'tenant-'.Str::random(12)])->assertCreated()->json('token');
    }

    /** @param array<string, string> $extra */
    private function getJsonWithToken(string $url, array $extra = []): TestResponse
    {
        return $this->getJson($url, array_merge([
            'Authorization' => 'Bearer '.$this->token,
        ], $extra));
    }

    public function test_foreign_employee_id_is_not_visible(): void
    {
        $foreignEmployee = Employee::create([
            'company_id' => $this->foreign->id,
            'user_id' => User::factory()->create()->id,
            'employee_no' => 'T-B-1',
            'first_name' => 'Чужой',
            'last_name' => 'Сотрудник',
            'status' => 'active',
        ]);

        $this->getJsonWithToken('/api/v1/employees/'.$foreignEmployee->id)->assertNotFound();
        $this->getJsonWithToken('/api/v1/employees')
            ->assertOk()
            ->assertJsonMissing(['employee_no' => 'T-B-1']);
    }

    public function test_foreign_payroll_period_is_not_visible_or_counted(): void
    {
        $mine = PayrollPeriod::create([
            'company_id' => $this->mine->id,
            'period_start' => '2026-10-01',
            'period_end' => '2026-10-31',
            'status' => 'calculated',
            'gross_amount' => 100,
            'net_amount' => 100,
        ]);
        $foreign = PayrollPeriod::create([
            'company_id' => $this->foreign->id,
            'period_start' => '2026-10-01',
            'period_end' => '2026-10-31',
            'status' => 'calculated',
            'gross_amount' => 9999,
            'net_amount' => 9999,
        ]);

        $this->getJsonWithToken('/api/v1/payroll/periods/'.$foreign->id)->assertNotFound();

        $response = $this->getJsonWithToken('/api/v1/payroll/periods')->assertOk();
        self::assertSame(1, $response->json('meta.total'));
        self::assertSame([$mine->id], array_column($response->json('data'), 'id'));
    }

    public function test_foreign_webhook_subscription_id_is_not_visible(): void
    {
        $this->actingAs($this->actingUser());
        config(['integrations.webhook.allowed_hosts' => ['hooks.example.com']]);

        $manageToken = (string) $this->postJson('/api/v1/tokens', [
            'name' => 'webhook manage',
            'abilities' => ['integrations.manage'],
        ], ['Idempotency-Key' => 'wh-manage-'.Str::random(12)])->assertCreated()->json('token');

        $foreignSubscription = WebhookSubscription::query()->create([
            'company_id' => $this->foreign->id,
            'name' => 'foreign',
            'url' => 'https://hooks.example.com/foreign',
            'events' => ['payroll.paid'],
            'enabled' => true,
            'secret_encrypted' => encrypt('whsec_foreign'),
        ]);

        $this->getJson('/api/v1/webhooks/'.$foreignSubscription->id, [
            'Authorization' => 'Bearer '.$manageToken,
        ])->assertNotFound();
    }

    private function actingUser(): User
    {
        return User::query()->where('email', 'tenant-admin@corpms.demo')->firstOrFail();
    }
}
