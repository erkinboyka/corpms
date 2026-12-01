<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Ai\DTO\AiExecutionContext;
use App\Domains\Ai\Services\AiToolRegistry;
use App\Domains\DashboardGen\Services\BiAnalystChat;
use App\Domains\DashboardGen\Services\BiToolContext;
use App\Models\BiChatMessage;
use App\Models\BiDashboard;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Bumi /bi: инструментальные вызовы на текущем дашборде, откат и обратная связь.
 */
class BiChatToolsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private Employee $employee;

    private BiDashboard $dashboard;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);

        $this->company = Company::create(['name' => 'Chat Co', 'code' => 'chatco']);
        $this->user = User::factory()->create(['email' => 'bi-chat@corpms.demo']);
        $this->employee = Employee::create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'employee_no' => 'C-1',
            'first_name' => 'Bumi',
            'last_name' => 'Аналитик',
            'hired_at' => '2025-01-01',
            'status' => 'active',
        ]);
        EmployeeRole::create([
            'employee_id' => $this->employee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);

        $this->actingAs($this->user);

        config()->set('corpms.ai.base_url', 'https://api.openai.test/v1');
        config()->set('corpms.ai.api_key', 'test-key');
        config()->set('corpms.ai.model', 'test-model');

        $this->dashboard = BiDashboard::query()->create([
            'company_id' => $this->company->id,
            'name' => 'Тестовый дашборд',
            'created_by' => $this->user->id,
        ]);
    }

    /** @return array<string, mixed> */
    private function structuredSpec(): array
    {
        return [
            'queries' => [
                'main' => [
                    'from' => 'crm_clients',
                    'alias' => 'c',
                    'select' => [
                        ['expr' => 'literal', 'value' => 'Клиенты', 'as' => 'name'],
                        ['expr' => 'count', 'as' => 'value'],
                    ],
                ],
            ],
            'shape' => 'counters',
            'presentation' => [],
        ];
    }

    /** @param list<array<string, mixed>> $calls */
    private function fakeAi(array $calls): void
    {
        $first = ['choices' => [['message' => [
            'role' => 'assistant',
            'content' => '',
            'tool_calls' => $calls,
        ]]]];
        $second = ['choices' => [['message' => [
            'role' => 'assistant',
            'content' => 'Готово: дашборд обновлён.',
        ]]]];

        Http::fake([
            '*' => Http::sequence()->push($first)->push($second),
        ]);
    }

    /** @return array<string, mixed> */
    private function addWidgetCall(string $title = 'Клиенты'): array
    {
        return [
            'id' => 'call_1',
            'type' => 'function',
            'function' => [
                'name' => 'add_widget',
                'arguments' => json_encode([
                    'title' => $title,
                    'family' => 'mini-counters',
                    'type' => 'cards',
                    'spec' => $this->structuredSpec(),
                ], JSON_UNESCAPED_UNICODE),
            ],
        ];
    }

    private function dashboardExecutionContext(?BiDashboard $dashboard = null): AiExecutionContext
    {
        $dashboard ??= $this->dashboard;

        return AiExecutionContext::forEmployee($this->employee, 'bi.dashboard')
            ->forObject('bi.dashboard', 'bi_dashboard', (int) $dashboard->id);
    }

    public function test_bi_tools_are_hidden_from_the_general_ai_panel(): void
    {
        $registry = app(AiToolRegistry::class);

        $general = array_column(array_column($registry->toolsFor($this->employee), 'function'), 'name');
        $bi = array_column(array_column($registry->toolsFor($this->employee, 'bi', $this->dashboardExecutionContext()), 'function'), 'name');

        $this->assertNotContains('add_widget', $general);
        $this->assertNotContains('set_filter', $general);
        $this->assertContains('add_widget', $bi);
        $this->assertContains('update_widget', $bi);
        $this->assertContains('set_filter', $bi);
    }

    public function test_bi_tools_require_context_of_the_open_dashboard(): void
    {
        $registry = app(AiToolRegistry::class);
        self::assertSame([], $registry->toolsFor($this->employee, 'bi'));

        $result = $registry->execute($this->employee, 'add_widget', [
            'title' => 'Клиенты',
            'family' => 'mini-counters',
            'spec' => $this->structuredSpec(),
        ], new BiToolContext($this->dashboard, ['*']));

        self::assertFalse($result['ok']);
        self::assertSame('missing_page_context', $result['error']);
        self::assertSame(0, $this->dashboard->widgets()->count());
    }

    public function test_add_widget_tool_compiles_spec_and_records_undo(): void
    {
        $context = new BiToolContext($this->dashboard, ['*']);

        $result = app(AiToolRegistry::class)->execute($this->employee, 'add_widget', [
            'title' => 'Клиенты',
            'family' => 'mini-counters',
            'type' => 'cards',
            'spec' => $this->structuredSpec(),
        ], $context, $this->dashboardExecutionContext());

        $this->assertTrue($result['ok'], (string) ($result['error'] ?? ''));
        $widget = $this->dashboard->widgets()->firstOrFail();
        $this->assertSame('sql', $widget->content_mode);
        $this->assertSame('mini-counters', $widget->widget_family);
        $this->assertSame('bi_query_spec_v1', $widget->query_spec['compiler']);
        $this->assertArrayHasKey('source', $widget->query_spec);
        $this->assertSame([['kind' => 'delete_widget', 'widget_id' => $widget->id]], $context->undo);
    }

    public function test_undo_restores_filters_titles_and_removes_created_widget(): void
    {
        $context = new BiToolContext($this->dashboard, ['*']);
        $registry = app(AiToolRegistry::class);

        $registry->execute($this->employee, 'add_widget', [
            'title' => 'Клиенты',
            'family' => 'mini-counters',
            'spec' => $this->structuredSpec(),
        ], $context, $this->dashboardExecutionContext());

        $widget = $this->dashboard->widgets()->firstOrFail();

        $registry->execute($this->employee, 'update_widget', [
            'widget_id' => $widget->id,
            'title' => 'Переименованный',
        ], $context, $this->dashboardExecutionContext());

        $filters = [['column' => 'c.name', 'op' => 'like', 'value' => '%ООО%']];
        $registry->execute($this->employee, 'set_filter', ['filters' => $filters], $context, $this->dashboardExecutionContext());

        $this->dashboard->refresh();
        $this->assertSame($filters, $this->dashboard->filters);
        $this->assertSame('Переименованный', $widget->fresh()->title);

        $message = BiChatMessage::query()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'dashboard_id' => $this->dashboard->id,
            'role' => 'assistant',
            'content' => 'Изменения внесены',
            'payload' => ['effects' => [], 'undo' => $context->undo],
        ]);

        app(BiAnalystChat::class)->undo($this->user, $this->dashboard, $message);

        $this->assertSame(0, $this->dashboard->widgets()->count());
        $this->assertSame([], $this->dashboard->fresh()->filters);
        $this->assertNotNull($message->fresh()->undone_at);
    }

    public function test_invalid_filter_is_reported_without_changing_the_dashboard(): void
    {
        $result = app(AiToolRegistry::class)->execute($this->employee, 'set_filter', [
            'filters' => [['column' => 'c.name; DROP TABLE crm_clients', 'op' => '=']],
        ], new BiToolContext($this->dashboard, ['*']), $this->dashboardExecutionContext());

        $this->assertFalse($result['ok']);
        $this->assertSame('invalid_filter_column', $result['error']);
        $this->assertEmpty($this->dashboard->fresh()->filters);
    }

    public function test_chat_rejects_non_bi_request_before_calling_the_model(): void
    {
        Http::fake();

        $this->postJson(route('bi.dashboards.chat', $this->dashboard), [
            'message' => 'Какая погода в Худжанде завтра?',
        ])->assertStatus(422)->assertJsonPath('ok', false);

        Http::assertNothingSent();
        $this->assertSame(0, BiChatMessage::query()->count());
    }

    public function test_chat_proposes_tool_calls_then_applies_them_after_confirmation_and_supports_undo(): void
    {
        $this->fakeAi([$this->addWidgetCall()]);

        $response = $this->postJson(route('bi.dashboards.chat', $this->dashboard), [
            'message' => 'Покажи метрику числа клиентов на дашборде',
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('needs_confirmation', true)
            ->assertJsonPath('undoable', false);

        // До подтверждения база не меняется.
        $this->assertSame(0, $this->dashboard->widgets()->count());

        $messageId = (int) $response->json('id');
        $message = BiChatMessage::query()->findOrFail($messageId);
        $this->assertSame('add_widget', $message->payload['effects'][0]['tool']);
        $this->assertTrue($message->payload['needs_confirmation']);
        $this->assertNotEmpty($message->payload['proposals'][0]['fingerprint']);
        $this->assertNotEmpty($response->json('confirm_url'));

        $this->postJson(route('bi.chat.approve', ['dashboard' => $this->dashboard, 'message' => $message]))
            ->assertOk()->assertJsonPath('ok', true)->assertJsonPath('undoable', true);

        $this->assertSame(1, $this->dashboard->widgets()->count());
        $this->assertNotEmpty($message->fresh()->payload['undo']);
        $this->assertNull($message->fresh()->payload['needs_confirmation'] ?? null);

        $this->postJson(route('bi.chat.rating', ['message' => $message]), ['rating' => 5])
            ->assertOk()->assertJsonPath('rating', 5);
        $this->assertSame(5, $message->fresh()->rating);

        $this->postJson(route('bi.chat.undo', ['dashboard' => $this->dashboard, 'message' => $message]))
            ->assertOk()->assertJsonPath('refresh', true);

        $this->assertSame(0, $this->dashboard->widgets()->count());
        $this->assertNotNull($message->fresh()->undone_at);
    }

    public function test_mutating_tool_requires_fingerprint_of_exact_arguments_and_dashboard(): void
    {
        $registry = app(AiToolRegistry::class);
        $args = [
            'title' => 'Клиенты',
            'family' => 'mini-counters',
            'type' => 'cards',
            'spec' => $this->structuredSpec(),
        ];

        $pending = $registry->execute($this->employee, 'add_widget', $args, new BiToolContext($this->dashboard), $this->dashboardExecutionContext());
        $this->assertFalse($pending['ok']);
        $this->assertSame('confirmation_required', $pending['error']);
        $this->assertTrue($pending['result']['needs_confirmation']);
        $this->assertNotEmpty($pending['result']['fingerprint']);
        $this->assertSame(0, $this->dashboard->widgets()->count());

        // Отпечаток привязан к аргументам: изменённый title не проходит.
        $changed = $args;
        $changed['title'] = 'Другие клиенты';
        $otherContext = new BiToolContext($this->dashboard, [$pending['result']['fingerprint']]);
        $this->assertFalse($registry->execute($this->employee, 'add_widget', $changed, $otherContext, $this->dashboardExecutionContext())['ok']);
        $this->assertSame(0, $this->dashboard->widgets()->count());

        // И к дашборду: чужой дашборд с тем же отпечатком не проходит.
        $foreignDashboard = BiDashboard::query()->create([
            'company_id' => $this->company->id,
            'name' => 'Другой дашборд',
        ]);
        $foreignContext = new BiToolContext($foreignDashboard, [$pending['result']['fingerprint']]);
        $this->assertFalse($registry->execute($this->employee, 'add_widget', $args, $foreignContext, $this->dashboardExecutionContext($foreignDashboard))['ok']);
        $this->assertSame(0, $foreignDashboard->widgets()->count());

        $this->assertTrue($registry->execute($this->employee, 'add_widget', $args, $otherContext, $this->dashboardExecutionContext())['ok']);
        $this->assertSame(1, $this->dashboard->widgets()->count());
    }

    public function test_confirmation_is_idempotent_and_rejects_foreign_requests(): void
    {
        $this->fakeAi([$this->addWidgetCall()]);
        $response = $this->postJson(route('bi.dashboards.chat', $this->dashboard), [
            'message' => 'Покажи метрику числа клиентов на дашборде',
        ])->assertOk();
        $message = BiChatMessage::query()->findOrFail((int) $response->json('id'));
        $approveUrl = route('bi.chat.approve', ['dashboard' => $this->dashboard, 'message' => $message]);

        $this->postJson($approveUrl)->assertOk()->assertJsonPath('already_confirmed', false);
        $this->postJson($approveUrl)->assertOk()->assertJsonPath('already_confirmed', true);
        $this->assertSame(1, $this->dashboard->widgets()->count(), 'повторное подтверждение не дублирует виджет');

        $otherCompany = Company::create(['name' => 'Hitl Other', 'code' => 'hitlother']);
        $foreign = BiDashboard::query()->create([
            'company_id' => $otherCompany->id,
            'name' => 'Чужой дашборд',
        ]);
        // EnsureTenantIsolation не даёт подменить вложенный message из другого дашборда.
        $this->postJson(route('bi.chat.approve', ['dashboard' => $foreign, 'message' => $message]))
            ->assertNotFound();

        $otherUser = User::factory()->create(['email' => 'bi-chat-other@corpms.demo']);
        Employee::create([
            'company_id' => $this->company->id,
            'user_id' => $otherUser->id,
            'employee_no' => 'C-2',
            'first_name' => 'Другой',
            'last_name' => 'Сотрудник',
            'hired_at' => '2025-01-01',
            'status' => 'active',
        ]);
        EmployeeRole::create([
            'employee_id' => Employee::query()->where('user_id', $otherUser->id)->value('id'),
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);

        $this->actingAs($otherUser)->postJson($approveUrl)->assertForbidden();
    }

    public function test_pending_tool_arguments_are_not_sent_back_to_the_model(): void
    {
        $this->fakeAi([$this->addWidgetCall('Секретный виджет')]);

        $this->postJson(route('bi.dashboards.chat', $this->dashboard), [
            'message' => 'Покажи метрику числа клиентов на дашборде',
        ])->assertOk()->assertJsonPath('needs_confirmation', true);

        // При ожидании подтверждения второй запрос к LLM не делается, а
        // аргументы инструмента остаются только в серверном payload.
        Http::assertSentCount(1);
        Http::assertSent(function ($request): bool {
            return ! str_contains((string) $request->body(), 'Секретный виджет');
        });
    }

    public function test_chat_is_scoped_to_the_tenant(): void
    {
        $otherCompany = Company::create(['name' => 'Other Co', 'code' => 'otherco']);
        $foreign = BiDashboard::query()->create([
            'company_id' => $otherCompany->id,
            'name' => 'Чужой дашборд',
        ]);

        Http::fake();

        $this->postJson(route('bi.dashboards.chat', $foreign), [
            'message' => 'Покажи метрику клиентов на дашборде',
        ])->assertForbidden();

        Http::assertNothingSent();
    }
}
