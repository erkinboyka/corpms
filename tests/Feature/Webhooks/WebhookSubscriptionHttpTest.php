<?php

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use App\Domains\Integrations\Services\WebhookDispatcher;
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

/** P2-2a: управление подписками через API, endpoint guard и ротация секрета. */
final class WebhookSubscriptionHttpTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        config(['integrations.webhook.allowed_hosts' => ['hooks.example.com']]);

        $company = Company::create(['name' => 'Subs Co', 'code' => 'subsco']);
        $user = User::factory()->create(['email' => 'subs-admin@corpms.demo']);
        $employee = Employee::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'employee_no' => 'SUB-1',
            'first_name' => 'Админ',
            'last_name' => 'Подписчиков',
            'status' => 'active',
        ]);
        EmployeeRole::create([
            'employee_id' => $employee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);

        $this->actingAs($user);
        $this->token = (string) $this->postJson('/api/v1/tokens', [
            'name' => 'subs api',
            'abilities' => ['integrations.manage'],
        ], ['Idempotency-Key' => 'subs-token-'.Str::random(12)])->assertCreated()->json('token');
    }

    /** @param array<string, mixed> $payload */
    private function create(array $payload): TestResponse
    {
        return $this->postJson('/api/v1/webhooks', $payload, [
            'Authorization' => 'Bearer '.$this->token,
            'Idempotency-Key' => 'subs-'.Str::random(12),
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(string $url): array
    {
        return [
            'name' => 'Sink',
            'url' => $url,
            'events' => ['payroll.paid'],
        ];
    }

    public function test_insecure_or_non_allowlisted_endpoints_are_rejected(): void
    {
        foreach ([
            'http://hooks.example.com/payroll',
            'https://127.0.0.1/payroll',
            'https://localhost/payroll',
            'https://internal.example.com/payroll',
            'https://hooks.example.com:8443/payroll',
        ] as $url) {
            $this->create($this->payload($url))
                ->assertUnprocessable()
                ->assertJsonPath('error.code', 'validation_failed')
                ->assertJsonPath('error.errors.url.0', fn (mixed $value): bool => is_string($value));
        }

        self::assertSame(0, WebhookSubscription::query()->count());
    }

    public function test_allowed_https_endpoint_is_accepted_without_secret_in_list_response(): void
    {
        $created = $this->create($this->payload('https://hooks.example.com/payroll'))->assertCreated();
        self::assertStringStartsWith('whsec_', (string) $created->json('secret'));

        $list = $this->getJson('/api/v1/webhooks', [
            'Authorization' => 'Bearer '.$this->token,
        ])->assertOk();

        $list->assertJsonPath('data.0.url', 'https://hooks.example.com/payroll');
        $list->assertJsonMissingPath('data.0.secret');
    }

    public function test_rotate_secret_invalidates_old_signature(): void
    {
        $created = $this->create($this->payload('https://hooks.example.com/payroll'))->assertCreated();
        $id = (int) $created->json('data.id');
        $old = (string) $created->json('secret');

        $rotated = $this->postJson('/api/v1/webhooks/'.$id.'/rotate-secret', [], [
            'Authorization' => 'Bearer '.$this->token,
            'Idempotency-Key' => 'rotate-'.Str::random(12),
        ])->assertOk();

        $new = (string) $rotated->json('secret');
        self::assertNotSame($old, $new);

        $subscription = WebhookSubscription::query()->findOrFail($id);
        $timestamp = (string) now()->getTimestamp();
        $nonce = 'rotate-nonce-123456';
        $body = '{"event":"payroll.paid"}';
        $headers = [
            WebhookDispatcher::HEADER_TIMESTAMP => $timestamp,
            WebhookDispatcher::HEADER_NONCE => $nonce,
            WebhookDispatcher::HEADER_SIGNATURE => WebhookDispatcher::sign($old, $timestamp, $nonce, $body),
        ];

        self::assertFalse(app(WebhookDispatcher::class)->verifyEnvelope($subscription, $headers, $body));

        $headers[WebhookDispatcher::HEADER_SIGNATURE] = WebhookDispatcher::sign($new, $timestamp, $nonce, $body);
        self::assertTrue(app(WebhookDispatcher::class)->verifyEnvelope($subscription, $headers, $body));
    }
}
