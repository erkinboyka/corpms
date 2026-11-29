<?php

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use App\Domains\Integrations\Jobs\DeliverWebhook;
use App\Domains\Integrations\Services\WebhookDispatcher;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\PayrollPeriod;
use App\Models\Role;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookSubscription;
use App\Shared\Enums\PayrollPeriodStatus;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** P2-2a: подписанная доставка payroll.approved, HMAC/replay и журнал. */
final class OutboundWebhookTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        config(['integrations.webhook.allowed_hosts' => ['hooks.example.com']]);

        $this->company = Company::create(['name' => 'Webhook Co', 'code' => 'webhookco']);
        $user = User::factory()->create(['email' => 'hook-admin@corpms.demo']);
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'user_id' => $user->id,
            'employee_no' => 'HOOK-1',
            'first_name' => 'Админ',
            'last_name' => 'Хуков',
            'status' => 'active',
        ]);
        EmployeeRole::create([
            'employee_id' => $employee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);

        $this->actingAs($user);
        $this->token = (string) $this->postJson('/api/v1/tokens', [
            'name' => 'webhook api',
            'abilities' => ['integrations.manage'],
        ], ['Idempotency-Key' => 'hook-token-'.Str::random(12)])->assertCreated()->json('token');
    }

    /** @return array{0: int, 1: string} id подписки и однократный secret */
    private function subscribe(): array
    {
        $response = $this->postJson('/api/v1/webhooks', [
            'name' => 'Payroll sink',
            'url' => 'https://hooks.example.com/payroll',
            'events' => ['payroll.approved'],
        ], [
            'Authorization' => 'Bearer '.$this->token,
            'Idempotency-Key' => 'hook-sub-'.Str::random(12),
        ])->assertCreated();

        return [(int) $response->json('data.id'), (string) $response->json('secret')];
    }

    private function period(): PayrollPeriod
    {
        return PayrollPeriod::query()->create([
            'company_id' => $this->company->id,
            'period_start' => '2026-10-01',
            'period_end' => '2026-10-31',
            'status' => PayrollPeriodStatus::Calculated,
            'gross_amount' => 5000,
            'net_amount' => 5000,
        ]);
    }

    public function test_approval_dispatches_signed_delivery_and_verifies_envelope(): void
    {
        [$subscriptionId, $secret] = $this->subscribe();
        self::assertStringStartsWith('whsec_', $secret);

        Http::fake([
            'hooks.example.com/*' => Http::response(['ok' => true], 200),
        ]);

        $period = $this->period();
        $period->update(['status' => PayrollPeriodStatus::Approved]);

        $delivery = WebhookDelivery::query()->firstOrFail();
        self::assertSame('payroll.approved', $delivery->event);
        self::assertSame('delivered', $delivery->status);
        self::assertSame(1, $delivery->attempts);

        Http::assertSent(function (ClientRequest $request) use ($secret, $subscriptionId): bool {
            $timestamp = (string) $request->header(WebhookDispatcher::HEADER_TIMESTAMP)[0];
            $nonce = (string) $request->header(WebhookDispatcher::HEADER_NONCE)[0];
            $signature = (string) $request->header(WebhookDispatcher::HEADER_SIGNATURE)[0];
            $body = $request->body();

            self::assertSame(
                WebhookDispatcher::sign($secret, $timestamp, $nonce, $body),
                $signature,
            );

            $subscription = WebhookSubscription::query()->findOrFail($subscriptionId);

            return app(WebhookDispatcher::class)->verifyEnvelope($subscription, [
                WebhookDispatcher::HEADER_TIMESTAMP => $timestamp,
                WebhookDispatcher::HEADER_NONCE => $nonce,
                WebhookDispatcher::HEADER_SIGNATURE => $signature,
            ], $body);
        });
    }

    public function test_subscription_secret_is_not_written_to_audit(): void
    {
        [, $secret] = $this->subscribe();

        $log = AuditLog::query()->where('action', 'webhook.subscription.created')->firstOrFail();
        self::assertStringNotContainsString($secret, (string) json_encode($log->new_value));
    }

    public function test_delivery_job_retries_three_times_with_backoff(): void
    {
        $job = new DeliverWebhook(1);

        self::assertSame(3, $job->tries);
        self::assertSame([5, 30, 120], $job->backoff());
    }

    public function test_draft_transition_does_not_dispatch_webhook(): void
    {
        $this->subscribe();
        Http::fake();

        $period = $this->period();
        $period->update([
            'status' => PayrollPeriodStatus::Draft,
            'gross_amount' => 100,
        ]);

        self::assertSame(0, WebhookDelivery::query()->count());
        Http::assertNothingSent();
    }
}
