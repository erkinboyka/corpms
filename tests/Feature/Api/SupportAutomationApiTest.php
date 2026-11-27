<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Domains\Integrations\Services\ApiTokenService;
use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\AutomationRuleRun;
use App\Models\Company;
use App\Models\CrmClient;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\MarketingCampaign;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Публичный API поддержки: abilities, идемпотентность, tenant-изоляция, аудит и OpenAPI. */
final class SupportAutomationApiTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Company $foreign;

    private User $admin;

    private Employee $employee;

    private CrmClient $client;

    private string $token;

    private string $readToken;

    private string $foreignToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);

        $this->company = Company::create(['name' => 'Support API Co', 'code' => 'supportapico']);
        $this->foreign = Company::create(['name' => 'Support API Foreign', 'code' => 'supportapiforeign']);

        $this->admin = User::factory()->create(['email' => 'support-api-admin@corpms.demo']);
        $this->employee = $this->employee($this->company, 'SAPI-1', 'Админ', 'Поддержки', $this->admin);
        $this->client = CrmClient::create([
            'company_id' => $this->company->id,
            'name' => 'Клиент API поддержки',
            'kind' => 'company',
            'status' => 'active',
            'email' => 'api-client@corpms.demo',
        ]);

        $foreignUser = User::factory()->create(['email' => 'support-api-foreign@corpms.demo']);
        $this->employee($this->foreign, 'SAPI-F1', 'Чужой', 'Админ', $foreignUser);

        $this->actingAs($this->admin);
        $this->token = $this->issueToken($this->admin, [
            'support.view', 'support.manage', 'automation.manage', 'marketing.view', 'marketing.manage',
        ]);
        $this->readToken = $this->issueToken($this->admin, ['support.view', 'marketing.view']);
        $this->foreignToken = $this->issueToken($foreignUser, ['support.view', 'support.manage', 'automation.manage']);
    }

    public function test_ticket_mutation_requires_idempotency_key_and_is_replay_safe(): void
    {
        $payload = [
            'subject' => 'API тикет',
            'description' => 'Заявка через публичный API',
            'channel' => 'telegram',
            'priority' => 'high',
            'client_id' => $this->client->id,
            'assignee_id' => $this->employee->id,
        ];

        $this->api('POST', '/api/v1/support/tickets', $payload)->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed');

        $key = $this->key('ticket');
        $created = $this->api('POST', '/api/v1/support/tickets', $payload, $key)
            ->assertCreated()->assertJsonPath('data.status', 'new');
        $ticketId = (int) $created->json('data.id');

        $this->api('POST', '/api/v1/support/tickets', $payload, $key)
            ->assertCreated()->assertJsonPath('data.id', $ticketId);
        self::assertSame(1, SupportTicket::query()->where('company_id', $this->company->id)->count());

        self::assertSame(8, (int) SupportTicket::findOrFail($ticketId)->sla_hours);
        self::assertTrue(AuditLog::query()->where('action', 'support.ticket_created')
            ->where('company_id', $this->company->id)->exists());
        self::assertTrue(AppNotification::query()->where('recipient_id', $this->employee->id)
            ->where('type', 'support.ticket_created')->exists());

        $this->api('GET', '/api/v1/support/tickets')->assertOk()
            ->assertJsonPath('data.items.0.id', $ticketId);
        $this->api('GET', '/api/v1/support/tickets/'.$ticketId)->assertOk()->assertJsonPath('data.id', $ticketId);
        $this->api('GET', '/api/v1/support/tickets/'.$ticketId.'/history')->assertOk()
            ->assertJsonPath('data.0.kind', 'created');

        $this->api('POST', '/api/v1/support/tickets/'.$ticketId.'/messages', [
            'body' => 'Первый ответ',
        ], $this->key('message'))->assertCreated();
        self::assertNotNull(SupportTicket::findOrFail($ticketId)->first_response_at);
    }

    public function test_abilities_and_tenant_isolation_are_enforced(): void
    {
        $ticket = SupportTicket::query()->create([
            'company_id' => $this->company->id,
            'number' => 'TK-API-1',
            'subject' => 'Внутренний тикет',
            'description' => 'Не для чужой компании',
            'channel' => 'website',
            'status' => 'new',
            'priority' => 'medium',
            'sla_hours' => 24,
        ]);

        $this->api('GET', '/api/v1/support/tickets', token: $this->readToken)->assertOk();
        $this->api('POST', '/api/v1/support/tickets', [
            'subject' => 'Запрещено',
            'description' => 'Нет права наRecord',
            'channel' => 'website',
        ], $this->key('denied'), $this->readToken)->assertForbidden();

        $this->api('GET', '/api/v1/support/tickets/'.$ticket->id, token: $this->foreignToken)->assertNotFound();
        $this->api('POST', '/api/v1/support/tickets/'.$ticket->id.'/status', [
            'status' => 'open',
        ], $this->key('foreign'), $this->foreignToken)->assertNotFound();

        $this->api('GET', '/api/v1/support/automation', token: $this->readToken)->assertForbidden();
        $this->api('GET', '/api/v1/marketing/campaigns', token: $this->readToken)->assertOk();
    }

    public function test_automation_rules_apply_internal_actions_and_are_tenant_scoped(): void
    {
        $ruleResponse = $this->api('POST', '/api/v1/support/automation', [
            'name' => 'API правило',
            'trigger' => 'ticket_created',
            'conditions' => ['channel' => 'website'],
            'actions' => [
                ['type' => 'set_priority', 'value' => 'urgent'],
                ['type' => 'notify', 'value' => [$this->employee->id]],
            ],
            'sort_order' => 1,
            'is_active' => true,
        ], $this->key('rule'))->assertCreated();
        $ruleId = (int) $ruleResponse->json('data.id');

        $this->api('GET', '/api/v1/support/automation')->assertOk()
            ->assertJsonPath('data.items.0.id', $ruleId);

        $this->api('POST', '/api/v1/support/tickets', [
            'subject' => 'Автоматизация API',
            'description' => 'Проверка правил',
            'channel' => 'website',
        ], $this->key('ticket-auto'))->assertCreated();

        $ticket = SupportTicket::query()->where('subject', 'Автоматизация API')->firstOrFail();
        self::assertSame('urgent', $ticket->priority->value);
        self::assertSame(2, (int) $ticket->sla_hours);
        self::assertSame(1, AutomationRuleRun::query()->where('ticket_id', $ticket->id)->where('status', 'applied')->count());
        self::assertTrue(AppNotification::query()->where('type', 'support.automation')->exists());

        $this->api('PATCH', '/api/v1/support/automation/'.$ruleId, [
            'name' => 'API правило 2',
        ], $this->key('rule-update'))->assertOk()->assertJsonPath('data.name', 'API правило 2');
        $this->api('POST', '/api/v1/support/automation/'.$ruleId.'/toggle', [], $this->key('rule-toggle'))
            ->assertOk()->assertJsonPath('data.is_active', false);
        $this->api('POST', '/api/v1/support/automation/'.$ruleId.'/toggle', [], $this->key('rule-toggle-foreign'), $this->foreignToken)
            ->assertNotFound();
    }

    public function test_campaign_prepares_audience_without_email_delivery(): void
    {
        Mail::fake();

        $campaign = $this->api('POST', '/api/v1/marketing/campaigns', [
            'name' => 'API кампания',
            'subject' => 'Тема',
            'body' => 'Текст',
            'audience' => [$this->client->id],
        ], $this->key('campaign'))->assertCreated();
        $campaignId = (int) $campaign->json('data.id');
        self::assertSame(1, $campaign->json('data.recipients.planned'));

        $this->api('PATCH', '/api/v1/marketing/campaigns/'.$campaignId, [
            'subject' => 'Новая тема',
        ], $this->key('campaign-update'))->assertOk()->assertJsonPath('data.subject', 'Новая тема');

        $this->api('GET', '/api/v1/marketing/campaigns/'.$campaignId, token: $this->readToken)->assertOk()
            ->assertJsonPath('data.recipients.0.status', 'planned');
        $this->api('POST', '/api/v1/marketing/campaigns/'.$campaignId.'/prepare', [], $this->key('campaign-prepare'))
            ->assertOk()->assertJsonPath('data.status', 'prepared');

        self::assertSame('prepared', MarketingCampaign::findOrFail($campaignId)->status->value);
        self::assertTrue(AuditLog::query()->where('action', 'marketing.campaign_prepared')->exists());
        Mail::assertNothingSent();
    }

    public function test_openapi_exposes_new_paths_and_abilities(): void
    {
        $response = $this->getJson('/api/v1/openapi.json')->assertOk()
            ->assertJsonPath('paths./api/v1/support/tickets.post', fn (mixed $v): bool => is_array($v))
            ->assertJsonPath('paths./api/v1/support/tickets/{ticket}/history.get', fn (mixed $v): bool => is_array($v))
            ->assertJsonPath('paths./api/v1/support/automation/{rule}/toggle.post', fn (mixed $v): bool => is_array($v))
            ->assertJsonPath('paths./api/v1/marketing/campaigns/{campaign}/prepare.post', fn (mixed $v): bool => is_array($v));

        $abilities = $response->json('paths./api/v1/tokens.post.requestBody.content.application/json.schema.properties.abilities.items.enum');
        foreach (['support.view', 'support.manage', 'automation.manage', 'marketing.view', 'marketing.manage'] as $ability) {
            self::assertContains($ability, $abilities);
            self::assertContains($ability, ApiTokenService::ABILITIES);
        }
    }

    private function employee(Company $company, string $number, string $first, string $last, User $user): Employee
    {
        $employee = Employee::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'employee_no' => $number,
            'first_name' => $first,
            'last_name' => $last,
            'hired_at' => '2025-01-01',
            'status' => 'active',
        ]);
        EmployeeRole::create([
            'employee_id' => $employee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);

        return $employee;
    }

    /** @param list<string> $abilities */
    private function issueToken(User $user, array $abilities): string
    {
        $this->actingAs($user);

        return (string) $this->postJson('/api/v1/tokens', [
            'name' => 'support api test',
            'abilities' => $abilities,
        ], ['Idempotency-Key' => 'support-token-'.Str::random(12)])
            ->assertCreated()->json('token');
    }

    /** @param array<string, mixed> $payload */
    private function api(string $method, string $uri, array $payload = [], ?string $key = null, ?string $token = null): TestResponse
    {
        $headers = ['Authorization' => 'Bearer '.($token ?? $this->token)];
        if ($key !== null) {
            $headers['Idempotency-Key'] = $key;
        }

        return $this->json($method, $uri, $payload, $headers);
    }

    private function key(string $prefix = 'support'): string
    {
        return $prefix.'-'.Str::random(14);
    }
}
