<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Domains\Ai\DTO\AiExecutionContext;
use App\Domains\Ai\Services\AiContextBuilder;
use App\Domains\Ai\Services\AiPageContextService;
use App\Domains\Ai\Services\AiPolicyEngine;
use App\Domains\Ai\Services\AiToolRegistry;
use App\Domains\Ai\Services\FormSchemaRegistry;
use App\Models\AiConversation;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Document;
use App\Models\DocumentCategory;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * D5 (tool calling): белый список backend-инструментов для LLM.
 *
 * Проверяем: фильтрацию инструментов по правам, валидацию аргументов,
 * аудит вызовов/отказов, отсутствие записи в БД при критических операциях
 * (deep-link подтверждения) и один раунд tool calling в /ai.
 */
class AiToolCallingTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected User $adminUser;

    protected Employee $adminEmployee;

    protected User $workerUser;

    protected Employee $worker;

    protected DocumentCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);

        $this->company = Company::create(['name' => 'Tools Co', 'code' => 'toolsco']);
        $this->category = DocumentCategory::create(['code' => 'TLC', 'name' => 'Tool-документы']);

        $this->adminUser = User::factory()->create();
        $this->adminEmployee = $this->employee('A-1', 'Админ', 'Инструментов', $this->adminUser->id);
        EmployeeRole::create([
            'employee_id' => $this->adminEmployee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);

        $this->workerUser = User::factory()->create();
        $this->worker = $this->employee('W-1', 'Ольга', 'Рядовая', $this->workerUser->id);
        EmployeeRole::create([
            'employee_id' => $this->worker->id,
            'role_id' => Role::query()->where('slug', 'employee')->value('id'),
        ]);

        $this->actingAs($this->adminUser);
    }

    protected function employee(string $no, string $first, string $last, ?int $userId = null): Employee
    {
        return Employee::create([
            'company_id' => $this->company->id,
            'user_id' => $userId ?? User::factory()->create()->id,
            'employee_no' => $no,
            'first_name' => $first,
            'last_name' => $last,
            'status' => 'active',
        ]);
    }

    public function test_tool_properties_are_json_objects_even_when_empty(): void
    {
        $tools = json_decode(json_encode(app(AiToolRegistry::class)->toolsFor($this->adminEmployee)), false);
        $this->assertNotEmpty($tools);
        foreach ($tools as $tool) {
            $this->assertIsObject($tool->function->parameters->properties, $tool->function->name);
        }
    }

    protected function document(string $title, string $body, string $number, ?Employee $author = null): Document
    {
        return Document::create([
            'company_id' => $this->company->id,
            'author_id' => ($author ?? $this->adminEmployee)->id,
            'category_id' => $this->category->id,
            'title' => $title,
            'document_number' => $number,
            'body' => $body,
            'status' => 'draft',
            'confidentiality' => 'internal',
        ]);
    }

    /** Включить LLM (в phpunit.xml она выключена). */
    protected function enableAi(): void
    {
        config([
            'corpms.ai.base_url' => 'https://llm.example.com/v1',
            'corpms.ai.api_key' => 'secret-key',
        ]);
    }

    /** Имена инструментов в формате OpenAI tools. */
    protected function toolNames(array $tools): array
    {
        return array_map(static fn (array $tool): string => $tool['function']['name'], $tools);
    }

    /* -------------------- белый список и права -------------------- */

    public function test_tools_are_filtered_by_permission(): void
    {
        $registry = app(AiToolRegistry::class);

        $adminNames = $this->toolNames($registry->toolsFor($this->adminEmployee));
        self::assertContains('create_task', $adminNames, 'super_admin видит все инструменты');
        self::assertContains('task_stats', $adminNames);
        self::assertContains('search_documents', $adminNames);

        // employee: documents/tasks/attendance.view = own, нет tasks.create и analytics.view
        $workerNames = $this->toolNames($registry->toolsFor($this->worker));
        self::assertContains('search_documents', $workerNames);
        self::assertContains('search_tasks', $workerNames);
        self::assertContains('attendance_summary', $workerNames);
        self::assertNotContains('create_task', $workerNames, 'без tasks.create инструмент не предлагается');
        self::assertNotContains('task_stats', $workerNames, 'без analytics.view инструмент не предлагается');
    }

    public function test_server_execution_context_cannot_be_reused_for_another_employee(): void
    {
        $registry = app(AiToolRegistry::class);
        $foreignContext = AiExecutionContext::forEmployee($this->worker, 'employees.show');

        self::assertNotContains(
            'create_task',
            $this->toolNames($registry->toolsFor($this->adminEmployee, null, $foreignContext)),
        );

        $result = $registry->execute(
            $this->adminEmployee,
            'create_task',
            ['title' => 'Не выполнить'],
            executionContext: $foreignContext,
        );

        self::assertFalse($result['ok']);
        self::assertSame('invalid_context', $result['error']);
        self::assertSame(0, Task::query()->count());
    }

    public function test_context_builder_uses_server_identity_permissions_and_data_ceiling(): void
    {
        $context = app(AiContextBuilder::class)->build(
            $this->adminEmployee,
            'employees.show',
            'employee',
            $this->adminEmployee->id,
        );

        self::assertTrue($context->matches($this->adminEmployee));
        self::assertSame('employees.show', $context->page);
        self::assertSame('employee', $context->objectType);
        self::assertSame($this->adminEmployee->id, $context->objectId);
        self::assertSame('internal', $context->dataClassificationCeiling);
        self::assertSame('company', $context->permissionSnapshot['tasks.create']);

        $decision = app(AiPolicyEngine::class)->decide($context, $this->adminEmployee, [
            'permission' => 'tasks.create',
            'scope' => 'tenant',
            'risk' => 'low',
            'data_classes' => ['confidential'],
            'confirmation' => 'none',
            'idempotency' => 'none',
            'version' => 1,
            'audit_event' => 'ai.tool.called',
        ]);

        self::assertFalse($decision->allowed);
        self::assertSame('data_classification_denied', $decision->reason);
    }

    public function test_page_context_ticket_is_bound_to_actor_object_and_expiry(): void
    {
        $contexts = app(AiPageContextService::class);
        $ticket = $contexts->issue($this->adminEmployee, 'employees.show', 'employee', $this->worker->id);

        $context = $contexts->resolve($ticket, $this->adminEmployee);
        self::assertNotNull($context);
        self::assertSame('employees.show', $context->page);
        self::assertSame('employee', $context->objectType);
        self::assertSame($this->worker->id, $context->objectId);
        self::assertNull($contexts->resolve($ticket, $this->worker));

        $this->travel(16)->minutes();
        self::assertNull($contexts->resolve($ticket, $this->adminEmployee));
    }

    public function test_create_task_exposes_complete_action_plan_contract(): void
    {
        $contract = app(AiToolRegistry::class)->contract('create_task');

        self::assertNotNull($contract);
        self::assertSame(1, $contract['version']);
        self::assertSame('tasks.create', $contract['permission']);
        self::assertSame('tenant', $contract['scope']);
        self::assertSame('medium', $contract['risk']);
        self::assertSame(['internal'], $contract['data_classes']);
        self::assertSame('action_plan', $contract['confirmation']);
        self::assertSame('required', $contract['idempotency']);
    }

    public function test_every_registered_tool_has_a_complete_server_contract(): void
    {
        $contracts = app(AiToolRegistry::class)->contracts();
        self::assertNotEmpty($contracts);

        foreach ($contracts as $name => $contract) {
            self::assertSame($name, $contract['name']);
            self::assertGreaterThanOrEqual(1, $contract['version']);
            self::assertNotSame('', $contract['permission']);
            self::assertContains($contract['scope'], ['tenant', 'page_object']);
            self::assertContains($contract['risk'], ['low', 'medium', 'high', 'critical']);
            self::assertNotEmpty($contract['data_classes']);
            self::assertContains($contract['confirmation'], ['none', 'inline', 'action_plan', 'protected_workflow']);
            self::assertContains($contract['idempotency'], ['none', 'required', 'context_bound']);
            self::assertNotSame('', $contract['audit_event']);
        }
    }

    public function test_disabled_config_hides_and_blocks_tools(): void
    {
        config(['corpms.ai.tools' => false]);

        $registry = app(AiToolRegistry::class);
        self::assertSame([], $registry->toolsFor($this->adminEmployee));

        $result = $registry->execute($this->adminEmployee, 'search_documents', ['query' => 'бюджет']);
        self::assertFalse($result['ok']);
        self::assertSame('disabled', $result['error']);
    }

    public function test_search_documents_returns_deep_links_and_is_audited(): void
    {
        $document = $this->document('Приказ о бюджете', 'Бюджет утверждён.', 'Д-TLC-1');

        $result = app(AiToolRegistry::class)->execute($this->adminEmployee, 'search_documents', ['query' => 'бюджет']);

        self::assertTrue($result['ok']);
        self::assertSame(1, $result['result']['count']);
        self::assertSame('Приказ о бюджете', $result['result']['items'][0]['title']);
        self::assertStringContainsString('/documents/'.$document->id, $result['result']['items'][0]['url']);

        self::assertDatabaseHas('audit_logs', [
            'action' => 'ai.tool.called',
            'object_type' => 'ai_tool',
        ]);
    }

    public function test_search_documents_respects_scope_of_caller(): void
    {
        // документ написан админом, у worker documents.view = own → чужой не виден
        $this->document('Приказ о бюджете', 'Бюджет утверждён.', 'Д-TLC-1');

        $result = app(AiToolRegistry::class)->execute($this->worker, 'search_documents', ['query' => 'бюджет']);

        self::assertTrue($result['ok'], 'инструмент доступен, но scope применяется');
        self::assertSame(0, $result['result']['count'], 'чужой документ вне own-scope не возвращается');
    }

    /* -------------------- валидация аргументов -------------------- */

    public function test_invalid_arguments_are_rejected_and_audited(): void
    {
        $registry = app(AiToolRegistry::class);

        $missing = $registry->execute($this->adminEmployee, 'search_documents', []);
        self::assertFalse($missing['ok']);
        self::assertSame('missing:query', $missing['error']);

        $unexpected = $registry->execute($this->adminEmployee, 'search_documents', ['query' => 'x', 'evil' => 'y']);
        self::assertSame('unexpected:evil', $unexpected['error']);

        $wrongType = $registry->execute($this->adminEmployee, 'search_documents', ['query' => 42]);
        self::assertSame('type:query', $wrongType['error']);

        $unknown = $registry->execute($this->adminEmployee, 'drop_database', []);
        self::assertFalse($unknown['ok']);
        self::assertSame('unknown_tool', $unknown['error']);

        self::assertSame(4, AuditLog::query()->where('action', 'ai.tool.invalid')->count());
    }

    public function test_denied_tool_writes_audit_and_creates_nothing(): void
    {
        // у employee нет tasks.create → прямой вызов инструмента запрещён
        $result = app(AiToolRegistry::class)->execute($this->worker, 'create_task', ['title' => 'Взлом']);

        self::assertFalse($result['ok']);
        self::assertSame('forbidden', $result['error']);
        self::assertSame(0, Task::query()->count());
        self::assertDatabaseHas('audit_logs', ['action' => 'ai.tool.denied']);
    }

    /* -------------------- критические операции -------------------- */

    public function test_critical_tool_requires_confirmation_and_does_not_write(): void
    {
        $result = app(AiToolRegistry::class)->execute($this->adminEmployee, 'create_task', [
            'title' => 'Отчёт за ноябрь',
            'description' => 'Собрать данные',
        ]);

        self::assertTrue($result['ok'], 'операция корректна, но требует подтверждения');
        self::assertTrue($result['result']['needs_confirmation']);
        self::assertSame('Отчёт за ноябрь', $result['result']['draft']['title']);
        self::assertStringContainsString('/tasks', $result['result']['confirm_url']);
        self::assertStringContainsString('#new-task', $result['result']['confirm_url']);
        self::assertSame(0, Task::query()->count(), 'ИИ не пишет в БД — только deep-link подтверждения');
    }

    public function test_document_draft_requires_protected_workflow_and_creates_nothing(): void
    {
        $result = app(AiToolRegistry::class)->execute($this->adminEmployee, 'create_document_draft', [
            'title' => 'Черновик приказа',
            'body' => 'Текст документа',
            'category_id' => $this->category->id,
            'confidentiality' => 'secret',
        ]);

        self::assertTrue($result['ok']);
        self::assertTrue($result['result']['needs_confirmation']);
        self::assertSame('secret', $result['result']['draft']['confidentiality']);
        self::assertSame($this->category->id, $result['result']['draft']['category_id']);
        self::assertStringContainsString('/documents', $result['result']['confirm_url']);
        self::assertSame(0, Document::query()->count());
        self::assertSame('protected_workflow', app(AiToolRegistry::class)->contract('create_document_draft')['confirmation']);
        self::assertSame('internal', app(FormSchemaRegistry::class)->documentDraft($this->adminEmployee, ['title' => 'x', 'confidentiality' => 'unknown'])['confidentiality']);
    }

    /* -------------------- интеграция с LLM (/ai) -------------------- */

    public function test_assistant_executes_tool_call_roundtrip(): void
    {
        $this->enableAi();
        $this->document('Приказ о бюджете', 'Бюджет утверждён.', 'Д-TLC-1');

        Http::fake([
            'llm.example.com/v1/embeddings' => Http::response(['data' => []]),
            'llm.example.com/v1/chat/completions' => Http::sequence()
                ->push(['choices' => [['message' => [
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_1',
                        'type' => 'function',
                        'function' => ['name' => 'search_documents', 'arguments' => '{"query":"бюджет"}'],
                    ]],
                ]]]])
                ->push(['choices' => [['message' => ['content' => 'Нашёл приказ о бюджете — откройте по ссылке.']]]]),
        ]);

        $this->post('/ai', ['question' => 'Найди документ по бюджету'])->assertRedirect();

        $conversation = AiConversation::query()->sole();
        self::assertTrue((bool) $conversation->grounded, 'финальный ответ после tool round подтверждён источниками');
        self::assertSame('Нашёл приказ о бюджете — откройте по ссылке.', (string) $conversation->answer);
        self::assertNotEmpty($conversation->query_used['source_items'] ?? [], 'AI-02: источники инструмента сохраняются');
        self::assertStringContainsString('Приказ о бюджете', (string) ($conversation->query_used['source_items'][0]['label'] ?? ''));

        // первый запрос — с tools; второй — с результатом инструмента в role=tool
        Http::assertSent(function ($request): bool {
            if (! str_contains($request->url(), 'chat/completions')) {
                return false;
            }
            $data = $request->data();
            if (! isset($data['tools'])) {
                return false;
            }
            $names = array_map(static fn (array $tool): string => $tool['function']['name'], $data['tools']);

            return in_array('search_documents', $names, true);
        });

        Http::assertSent(function ($request): bool {
            if (! str_contains($request->url(), 'chat/completions')) {
                return false;
            }
            $tools = collect($request->data()['messages'])->where('role', 'tool');

            return $tools->contains(function (array $message): bool {
                // OWASP LLM01: результат инструмента приходит в LLM как недоверенный блок
                $content = (string) $message['content'];
                self::assertStringStartsWith('<untrusted_data source="toolsearch_documents">', $content);
                $json = trim((string) preg_replace('/^<untrusted_data[^>]*>|<\/untrusted_data>$/', '', $content));
                $decoded = json_decode($json, true);

                return is_array($decoded)
                    && ($decoded['ok'] ?? false) === true
                    && str_contains((string) ($decoded['result']['items'][0]['title'] ?? ''), 'Приказ о бюджете');
            });
        });

        // журнал действий инструмента
        self::assertDatabaseHas('audit_logs', ['action' => 'ai.tool.called']);
    }

    public function test_local_fallback_when_tool_round_fails(): void
    {
        $this->enableAi();
        Queue::fake();
        Http::fake([
            'llm.example.com/v1/embeddings' => Http::response(['data' => []]),
            'llm.example.com/v1/chat/completions' => Http::response(['error' => 'boom'], 500),
        ]);

        $this->post('/ai', ['question' => 'Сколько людей в компании?'])->assertRedirect();

        $conversation = AiConversation::query()->sole();
        self::assertFalse((bool) $conversation->grounded, 'сбой LLM → локальный фолбэк');
        self::assertNotEmpty((string) $conversation->answer);
    }
}
