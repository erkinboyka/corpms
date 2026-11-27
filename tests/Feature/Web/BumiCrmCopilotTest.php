<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Domains\Ai\Services\AiToolRegistry;
use App\Models\AiConversation;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CrmActivity;
use App\Models\CrmClient;
use App\Models\CrmDeal;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Shared\Enums\CrmActivityKind;
use App\Shared\Enums\CrmDealStage;
use App\Shared\Enums\PermissionScope;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Bumi CRM copilot: только чтение tenants и текстовые черновики без отправки.
 * Проверяем инструменты, локальные намерения панели и серверную роль Bumi.
 */
final class BumiCrmCopilotTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Company $foreign;

    private User $admin;

    private Employee $adminEmployee;

    private User $viewer;

    private Employee $viewerEmployee;

    private CrmClient $client;

    private CrmClient $foreignClient;

    private CrmDeal $staleDeal;

    private CrmDeal $freshDeal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);

        $this->company = Company::create(['name' => 'Bumi CRM Co', 'code' => 'bumicrmco']);
        $this->foreign = Company::create(['name' => 'Bumi CRM Foreign', 'code' => 'bumicrmforeign']);

        $this->admin = User::factory()->create(['email' => 'bumi-crm-admin@corpms.demo']);
        $this->adminEmployee = $this->employee($this->company, 'BC-1', 'Админ', 'Копилот', $this->admin, 'super_admin');

        $this->viewer = User::factory()->create(['email' => 'bumi-crm-viewer@corpms.demo']);
        $this->viewerEmployee = $this->employee($this->company, 'BC-2', 'Наблюдатель', 'CRM', $this->viewer, 'department_director');

        $this->client = CrmClient::create([
            'company_id' => $this->company->id,
            'name' => 'ООО Альфа',
            'kind' => 'company',
            'status' => 'active',
        ]);
        $this->foreignClient = CrmClient::create([
            'company_id' => $this->foreign->id,
            'name' => 'ООО Чужая компания',
            'kind' => 'company',
            'status' => 'active',
        ]);

        $this->staleDeal = CrmDeal::create([
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'title' => 'Старая сделка',
            'amount' => 10000,
            'stage' => CrmDealStage::Negotiation,
            'probability' => 75,
            'owner_id' => $this->adminEmployee->id,
            'created_by' => $this->admin->id,
            'created_at' => now()->subDays(40),
            'updated_at' => now()->subDays(30),
        ]);
        $this->freshDeal = CrmDeal::create([
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'title' => 'Свежая сделка',
            'amount' => 20000,
            'stage' => CrmDealStage::Negotiation,
            'probability' => 75,
            'owner_id' => $this->adminEmployee->id,
            'created_by' => $this->admin->id,
        ]);
        CrmDeal::create([
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'title' => 'Выигранная сделка',
            'amount' => 5000,
            'stage' => CrmDealStage::Won,
            'probability' => 100,
            'closed_at' => now()->toDateString(),
            'created_by' => $this->admin->id,
        ]);
        CrmDeal::create([
            'company_id' => $this->foreign->id,
            'client_id' => $this->foreignClient->id,
            'title' => 'Чужая сделка',
            'amount' => 999999,
            'stage' => CrmDealStage::Negotiation,
            'probability' => 75,
        ]);

        CrmActivity::create([
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'deal_id' => $this->freshDeal->id,
            'owner_id' => $this->adminEmployee->id,
            'kind' => CrmActivityKind::Call,
            'subject' => 'Звонок по сделке',
            'due_at' => now()->subDay(),
            'completed_at' => now()->subDay(),
        ]);
        CrmActivity::create([
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'kind' => CrmActivityKind::Task,
            'subject' => 'Подготовить предложение',
            'due_at' => now()->addDay(),
        ]);

        $this->actingAs($this->admin);
    }

    private function employee(Company $company, string $number, string $first, string $last, User $user, string $role): Employee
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
            'role_id' => Role::query()->where('slug', $role)->value('id'),
        ]);

        return $employee;
    }

    private function override(Employee $employee, string $slug, PermissionScope $scope): void
    {
        EmployeePermissionOverride::create([
            'employee_id' => $employee->id,
            'permission_id' => Permission::query()->where('slug', $slug)->value('id'),
            'scope' => $scope->value,
        ]);
    }

    private function toolNames(array $tools): array
    {
        return array_map(static fn (array $tool): string => $tool['function']['name'], $tools);
    }

    private function enableAi(): void
    {
        config([
            'corpms.ai.base_url' => 'https://llm.example.com/v1',
            'corpms.ai.api_key' => 'secret-key',
            'corpms.ai.allowed_hosts' => ['llm.example.com'],
        ]);
    }

    /** Чтение доступно по crm.view, черновик — только по crm.manage. */
    public function test_copilot_tools_are_permission_filtered(): void
    {
        $registry = app(AiToolRegistry::class);

        $adminNames = $this->toolNames($registry->toolsFor($this->adminEmployee));
        foreach (['crm_pipeline_insights', 'crm_stale_deals', 'crm_client_history', 'crm_follow_up_draft'] as $tool) {
            self::assertContains($tool, $adminNames);
        }

        $viewerNames = $this->toolNames($registry->toolsFor($this->viewerEmployee));
        self::assertContains('crm_client_history', $viewerNames);
        self::assertNotContains('crm_follow_up_draft', $viewerNames);

        $denied = $registry->execute($this->viewerEmployee, 'crm_follow_up_draft', ['client_id' => $this->client->id]);
        self::assertFalse($denied['ok']);
        self::assertSame('forbidden', $denied['error']);
        self::assertSame(1, AuditLog::query()->where('action', 'ai.tool.denied')->count());
    }

    /** Воронка считается по настроенным вероятностям стадий, stale — по 14 дням. */
    public function test_pipeline_insights_and_stale_deals_are_company_scoped(): void
    {
        $registry = app(AiToolRegistry::class);

        $insights = $registry->execute($this->adminEmployee, 'crm_pipeline_insights', []);
        self::assertTrue($insights['ok']);
        self::assertSame(2, $insights['result']['open_deals']);
        self::assertSame(30000.0, $insights['result']['open_amount']);
        self::assertSame(22500.0, $insights['result']['weighted_forecast']);
        self::assertSame(1, $insights['result']['stale_deals']);
        self::assertContains('negotiation', array_column($insights['result']['stages'], 'code'));
        self::assertStringContainsString('/crm/deals', $insights['result']['url']);

        $stale = $registry->execute($this->adminEmployee, 'crm_stale_deals', ['limit' => 5]);
        self::assertTrue($stale['ok']);
        self::assertSame(1, $stale['result']['count']);
        self::assertSame('Старая сделка', $stale['result']['items'][0]['title']);
        self::assertGreaterThanOrEqual(29, $stale['result']['items'][0]['days_stale']);
        self::assertStringContainsString('/crm/deals', $stale['result']['items'][0]['url']);
    }

    /** История клиента даёт факты и ссылки; чужой ID отклоняется TenantGuard. */
    public function test_client_history_has_deep_links_and_rejects_foreign_tenant(): void
    {
        $registry = app(AiToolRegistry::class);

        $history = $registry->execute($this->adminEmployee, 'crm_client_history', ['client_id' => $this->client->id]);
        self::assertTrue($history['ok']);
        self::assertSame('ООО Альфа', $history['result']['client']['name']);
        self::assertSame(2, $history['result']['metrics']['deals_open']);
        self::assertContains('Свежая сделка', array_column($history['result']['deals'], 'title'));
        self::assertContains('Звонок по сделке', array_column($history['result']['activities'], 'subject'));
        self::assertStringContainsString('/crm/clients/'.$this->client->id, $history['result']['url']);
        self::assertNotEmpty($history['result']['items']);

        $foreign = $registry->execute($this->adminEmployee, 'crm_client_history', ['client_id' => $this->foreignClient->id]);
        self::assertFalse($foreign['ok']);
        self::assertNull($foreign['result']);
        self::assertSame(1, AuditLog::query()->where('action', 'ai.tool.invalid')->count());
    }

    /** Черновик — только текст: ни активности, ни уведомления, ни отправки. */
    public function test_follow_up_draft_writes_nothing(): void
    {
        $registry = app(AiToolRegistry::class);

        $activityCount = CrmActivity::query()->count();
        $dealCount = CrmDeal::query()->count();

        $result = $registry->execute($this->adminEmployee, 'crm_follow_up_draft', ['client_id' => $this->client->id]);
        self::assertTrue($result['ok']);
        self::assertFalse($result['result']['sent']);
        self::assertStringContainsString('ООО Альфа', $result['result']['draft']);
        self::assertStringContainsString('Свежая сделка', $result['result']['draft']);
        self::assertStringContainsString('не отправлено', $result['result']['message']);
        self::assertStringContainsString('/crm/clients/'.$this->client->id, $result['result']['confirm_url']);

        self::assertSame($activityCount, CrmActivity::query()->count());
        self::assertSame($dealCount, CrmDeal::query()->count());
        self::assertSame(0, AuditLog::query()->where('action', 'crm.activity_created')->count());
    }

    /** Локальное намерение панели показывает воронку без вызова LLM. */
    public function test_panel_answers_pipeline_intent_locally(): void
    {
        $response = $this->postJson('/ai/message', ['question' => 'Покажи воронку CRM']);

        $response->assertOk()->assertJsonPath('ok', true);
        self::assertStringContainsString('открытых сделок', (string) $response->json('reply'));
        $types = collect($response->json('blocks'))->pluck('type')->all();
        self::assertContains('chart', $types);
        self::assertContains('table', $types);
        self::assertContains('actions', $types);
        self::assertStringContainsString('/crm/deals', (string) $response->json('blocks_html'));
    }

    /** Застарелые сделки и история клиента приходят с source-блоками. */
    public function test_panel_shows_stale_and_client_history_sources(): void
    {
        $stale = $this->postJson('/ai/message', ['question' => 'Какие сделки CRM давно без движения?']);
        $stale->assertOk();
        self::assertStringContainsString('Старая сделка', (string) $stale->json('blocks_html'));
        self::assertContains('sources', collect($stale->json('blocks'))->pluck('type')->all());

        $history = $this->postJson('/ai/message', ['question' => 'Покажи историю клиента ООО Альфа']);
        $history->assertOk();
        self::assertStringContainsString('ООО Альфа', (string) $history->json('reply'));
        self::assertStringContainsString('/crm/clients/'.$this->client->id, (string) $history->json('blocks_html'));
        self::assertContains('sources', collect($history->json('blocks'))->pluck('type')->all());
    }

    /** Панель готовит черновик текстом и не создаёт активность. */
    public function test_panel_prepares_text_only_follow_up_draft(): void
    {
        $before = CrmActivity::query()->count();

        $response = $this->postJson('/ai/message', ['question' => 'Подготовь черновик фоллоу-апа клиенту ООО Альфа']);
        $response->assertOk();

        $types = collect($response->json('blocks'))->pluck('type')->all();
        self::assertContains('text', $types);
        self::assertStringContainsString('не отправлен', (string) $response->json('blocks_html'));
        self::assertStringContainsString('Свежая сделка', (string) $response->json('blocks_html'));
        self::assertSame($before, CrmActivity::query()->count());
    }

    /** Роль Bumi задаётся сервером: клиентский флаг role не повышает доступ. */
    public function test_llm_tool_grounding_uses_server_crm_role_and_ignores_client_role_flag(): void
    {
        $this->enableAi();
        Http::fake([
            'llm.example.com/v1/embeddings' => Http::response(['data' => []]),
            'llm.example.com/v1/chat/completions' => Http::sequence()
                ->push(['choices' => [['message' => [
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_crm',
                        'type' => 'function',
                        'function' => [
                            'name' => 'crm_client_history',
                            'arguments' => json_encode(['client_id' => $this->client->id], JSON_THROW_ON_ERROR),
                        ],
                    ]],
                ]]]])
                ->push(['choices' => [['message' => ['content' => 'Ответ по данным CRM.']]]]),
        ]);

        // GET страницы CRM сохраняет серверный контекст роли в сессии.
        $this->get(route('crm.clients.show', $this->client))->assertOk();

        $this->postJson('/bumi/ask', [
            'question' => 'Дай короткую справку по CRM',
            'role' => 'analyst',
        ])->assertOk()->assertJsonPath('source', 'llm');

        Http::assertSent(function ($request): bool {
            if (! str_contains($request->url(), 'chat/completions')) {
                return false;
            }
            $data = $request->data();
            $prompt = implode("\n", array_column($data['messages'], 'content'));
            $names = isset($data['tools'])
                ? array_column(array_column($data['tools'], 'function'), 'name')
                : [];

            return str_contains($prompt, 'Текущая роль: менеджер по CRM')
                && ! str_contains($prompt, 'Текущая роль: аналитик')
                && in_array('crm_client_history', $names, true);
        });

        Http::assertSent(function ($request): bool {
            if (! str_contains($request->url(), 'chat/completions')) {
                return false;
            }

            return collect($request->data()['messages'])->contains(function (array $message): bool {
                if (($message['role'] ?? '') !== 'tool') {
                    return false;
                }

                return str_contains((string) ($message['content'] ?? ''), 'ООО Альфа')
                    && str_contains((string) ($message['content'] ?? ''), '<untrusted_data source="toolcrm_client_history">');
            });
        });

        $conversation = AiConversation::query()->latest('id')->firstOrFail();
        self::assertTrue((bool) $conversation->grounded);
        self::assertNotEmpty($conversation->query_used['source_items'] ?? []);
        self::assertStringContainsString('ООО Альфа', (string) ($conversation->query_used['source_items'][0]['label'] ?? ''));
    }
}
