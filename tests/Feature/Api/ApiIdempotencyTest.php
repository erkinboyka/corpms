<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ApiIdempotencyKey;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\Role;
use App\Models\User;
use App\Models\WebhookSubscription;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** P2-2a: Idempotency-Key, канонический hash тела и 409 при robot-conflict. */
final class ApiIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        config(['integrations.webhook.allowed_hosts' => ['hooks.example.com']]);

        $company = Company::create(['name' => 'Idem Co', 'code' => 'idemco']);
        $user = User::factory()->create(['email' => 'idem-admin@corpms.demo']);
        $employee = Employee::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'employee_no' => 'IDEM-1',
            'first_name' => 'Админ',
            'last_name' => 'Идемпотентов',
            'status' => 'active',
        ]);
        EmployeeRole::create([
            'employee_id' => $employee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);

        $this->actingAs($user);
        $this->token = (string) $this->postJson('/api/v1/tokens', [
            'name' => 'idem',
            'abilities' => ['integrations.manage'],
        ], ['Idempotency-Key' => 'idem-token-'.Str::random(12)])->assertCreated()->json('token');
    }

    /** @param array<string, mixed> $payload */
    private function createSubscription(array $payload, string $key): TestResponse
    {
        return $this->postJson('/api/v1/webhooks', $payload, [
            'Authorization' => 'Bearer '.$this->token,
            'Idempotency-Key' => $key,
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(string $name = 'Payroll sink'): array
    {
        return [
            'name' => $name,
            'url' => 'https://hooks.example.com/payroll',
            'events' => ['payroll.approved'],
        ];
    }

    public function test_same_key_and_body_replays_saved_response_without_duplicate(): void
    {
        $key = 'sub-'.Str::random(12);
        $first = $this->createSubscription($this->payload(), $key)->assertCreated();
        $second = $this->createSubscription($this->payload(), $key)->assertCreated();

        self::assertSame($first->json('data.id'), $second->json('data.id'));
        self::assertSame(1, WebhookSubscription::query()->count());

        $record = ApiIdempotencyKey::query()->where('key', $key)->firstOrFail();
        self::assertSame(201, $record->response_status);
        // Однократный секрет не сохраняется в сохранённом ответе.
        self::assertSame('••••••', $record->response_body['secret']);
    }

    public function test_same_key_with_different_body_is_conflict(): void
    {
        $key = 'sub-'.Str::random(12);
        $this->createSubscription($this->payload(), $key)->assertCreated();

        $this->createSubscription($this->payload('Another sink'), $key)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'conflict');

        self::assertSame(1, WebhookSubscription::query()->count());
    }

    public function test_key_is_scoped_to_company(): void
    {
        $key = 'sub-'.Str::random(12);
        $this->createSubscription($this->payload(), $key)->assertCreated();

        $otherCompany = Company::create(['name' => 'Other Co', 'code' => 'otheridemco']);
        $otherUser = User::factory()->create(['email' => 'idem-other@corpms.demo']);
        $employee = Employee::create([
            'company_id' => $otherCompany->id,
            'user_id' => $otherUser->id,
            'employee_no' => 'IDEM-2',
            'first_name' => 'Другой',
            'last_name' => 'Администратор',
            'status' => 'active',
        ]);
        EmployeeRole::create([
            'employee_id' => $employee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);

        $this->actingAs($otherUser);
        $otherToken = (string) $this->postJson('/api/v1/tokens', [
            'name' => 'idem-other',
            'abilities' => ['integrations.manage'],
        ], ['Idempotency-Key' => 'idem-token-'.Str::random(12)])->assertCreated()->json('token');

        $response = $this->postJson('/api/v1/webhooks', $this->payload(), [
            'Authorization' => 'Bearer '.$otherToken,
            'Idempotency-Key' => $key,
        ])->assertCreated();

        self::assertNotSame($response->json('data.id'), $this->firstId($key));
        self::assertSame(2, WebhookSubscription::query()->count());
    }

    private function firstId(string $key): int
    {
        $record = ApiIdempotencyKey::query()->where('key', $key)->firstOrFail();

        return (int) $record->response_body['data']['id'];
    }
}
