<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CrmClient;
use App\Models\CrmDeal;
use App\Models\CrmPipelineField;
use App\Models\CrmPipelineStage;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\Role;
use App\Models\User;
use App\Shared\Enums\CrmAssignmentStrategy;
use App\Shared\Enums\CrmDealStage;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Публичный API настраиваемой воронки: abilities, изоляция и влияния на сделку. */
final class CrmPipelineApiTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Company $foreign;

    private User $admin;

    private Employee $adminEmployee;

    private Employee $owner;

    private CrmClient $client;

    private string $token;

    private string $readToken;

    private string $pipelineToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);

        $this->company = Company::create(['name' => 'Pipeline API Co', 'code' => 'pipelineapico']);
        $this->foreign = Company::create(['name' => 'Pipeline API Foreign', 'code' => 'pipelineapiforeign']);

        $this->admin = User::factory()->create(['email' => 'pipeline-api-admin@corpms.demo']);
        $this->adminEmployee = $this->employee($this->company, 'PA-1', 'Админ', 'Воронки', $this->admin, 'super_admin');
        $this->owner = $this->employee($this->company, 'PA-2', 'Иван', 'Менеджер', null, 'company_director');

        $this->client = CrmClient::query()->create([
            'company_id' => $this->company->id,
            'name' => 'Клиент API воронки',
            'kind' => 'company',
            'status' => 'active',
        ]);

        $this->actingAs($this->admin);
        $this->token = $this->issueToken(['crm.view', 'crm.manage', 'crm.deals.manage', 'crm.pipeline.manage']);
        $this->readToken = $this->issueToken(['crm.view']);
        $this->pipelineToken = $this->issueToken(['crm.pipeline.manage']);
    }

    private function employee(Company $company, string $number, string $first, string $last, ?User $user = null, ?string $role = null): Employee
    {
        $employee = Employee::query()->create([
            'company_id' => $company->id,
            'user_id' => ($user ?? User::factory()->create())->id,
            'employee_no' => $number,
            'first_name' => $first,
            'last_name' => $last,
            'hired_at' => '2025-01-01',
            'status' => 'active',
        ]);

        if ($role !== null) {
            EmployeeRole::query()->create([
                'employee_id' => $employee->id,
                'role_id' => Role::query()->where('slug', $role)->value('id'),
            ]);
        }

        return $employee;
    }

    /** @param list<string> $abilities */
    private function issueToken(array $abilities): string
    {
        return (string) $this->postJson('/api/v1/tokens', [
            'name' => 'pipeline api test',
            'abilities' => $abilities,
        ], ['Idempotency-Key' => 'pipeline-token-'.Str::random(12)])->assertCreated()->json('token');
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

    private function key(string $prefix = 'pipeline'): string
    {
        return $prefix.'-'.Str::random(14);
    }

    /** @param array<string, mixed> $overrides */
    private function stagePayload(array $overrides = []): array
    {
        return [
            'code' => 'discovery',
            'name' => 'Дискавери',
            'legacy_stage' => CrmDealStage::New->value,
            'probability' => 40,
            'sla_hours' => 12,
            'sort_order' => 10,
            'is_closed' => false,
            'is_won' => false,
            'is_active' => true,
            ...$overrides,
        ];
    }

    /** @return array<string, mixed> */
    private function rulesPayload(array $overrides = []): array
    {
        return [
            'assignment_strategy' => CrmAssignmentStrategy::Manual->value,
            'duplicate_window_days' => 30,
            'match_title' => true,
            'match_amount' => true,
            'score_stage_weight' => 1.5,
            ...$overrides,
        ];
    }

    public function test_pipeline_config_crud_requires_ability_and_is_idempotent(): void
    {
        $this->api('GET', '/api/v1/pipeline')->assertOk()
            ->assertJsonCount(6, 'data.stages')
            ->assertJsonPath('data.stages.0.code', 'new');

        $this->api('GET', '/api/v1/pipeline', token: $this->pipelineToken)->assertForbidden();
        $this->api('POST', '/api/v1/pipeline/stages', $this->stagePayload(), $this->key(), $this->readToken)
            ->assertForbidden();

        $key = $this->key('stage');
        $first = $this->api('POST', '/api/v1/pipeline/stages', $this->stagePayload(), $key, $this->pipelineToken)
            ->assertCreated()
            ->assertJsonPath('data.code', 'discovery');
        $second = $this->api('POST', '/api/v1/pipeline/stages', $this->stagePayload(), $key, $this->pipelineToken)
            ->assertCreated();
        $stageId = (int) $first->json('data.id');
        $this->assertSame($stageId, (int) $second->json('data.id'));

        $this->api('POST', '/api/v1/pipeline/stages', $this->stagePayload([
            'name' => 'Другое тело',
        ]), $key, $this->pipelineToken)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'conflict');

        $this->api('PATCH', '/api/v1/pipeline/stages/'.$stageId, $this->stagePayload([
            'name' => 'Первичный контакт',
            'probability' => 45,
        ]), $this->key(), $this->pipelineToken)
            ->assertOk()
            ->assertJsonPath('data.name', 'Первичный контакт')
            ->assertJsonPath('data.probability', 45);

        $field = $this->api('POST', '/api/v1/pipeline/fields', [
            'code' => 'budget',
            'label' => 'Бюджет',
            'type' => 'boolean',
            'options' => [],
            'score_weight' => 15,
            'sort_order' => 1,
            'is_required' => false,
            'is_active' => true,
        ], $this->key(), $this->pipelineToken)
            ->assertCreated()
            ->assertJsonPath('data.code', 'budget');
        $fieldId = (int) $field->json('data.id');

        $this->api('PATCH', '/api/v1/pipeline/fields/'.$fieldId, [
            'code' => 'budget',
            'label' => 'Бюджет одобрен',
            'type' => 'boolean',
            'options' => [],
            'score_weight' => 20,
            'sort_order' => 1,
            'is_required' => true,
            'is_active' => true,
        ], $this->key(), $this->pipelineToken)
            ->assertOk()
            ->assertJsonPath('data.label', 'Бюджет одобрен');

        $this->api('PUT', '/api/v1/pipeline/rules', $this->rulesPayload([
            'assignment_strategy' => CrmAssignmentStrategy::Owner->value,
            'default_owner_id' => $this->owner->id,
        ]), $this->key(), $this->pipelineToken)
            ->assertOk()
            ->assertJsonPath('data.assignment_strategy', 'owner')
            ->assertJsonPath('data.default_owner_id', $this->owner->id);

        $this->api('PUT', '/api/v1/pipeline/transitions', [
            'transitions' => [
                ['from' => 'new', 'to' => 'discovery'],
                ['from' => 'discovery', 'to' => 'won'],
            ],
        ], $this->key(), $this->pipelineToken)
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->api('POST', '/api/v1/pipeline/stages/'.$stageId.'/toggle', [], $this->key(), $this->pipelineToken)
            ->assertOk()
            ->assertJsonPath('data.is_active', false);
        $this->api('POST', '/api/v1/pipeline/fields/'.$fieldId.'/toggle', [], $this->key(), $this->pipelineToken)
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        foreach (['crm.pipeline_stage_saved', 'crm.pipeline_field_saved', 'crm.pipeline_rules_saved', 'crm.pipeline_transitions_synced'] as $action) {
            $this->assertTrue(
                AuditLog::query()->where('company_id', $this->company->id)->where('action', $action)->exists(),
                'Нет аудита для '.$action,
            );
        }
    }

    public function test_deals_use_configured_stage_fields_score_sla_and_transitions(): void
    {
        $this->api('POST', '/api/v1/pipeline/stages', $this->stagePayload(), $this->key(), $this->pipelineToken)->assertCreated();
        $this->api('POST', '/api/v1/pipeline/fields', [
            'code' => 'budget',
            'label' => 'Бюджет',
            'type' => 'boolean',
            'options' => [],
            'score_weight' => 15,
            'sort_order' => 1,
            'is_required' => false,
            'is_active' => true,
        ], $this->key(), $this->pipelineToken)->assertCreated();
        $this->api('PUT', '/api/v1/pipeline/rules', $this->rulesPayload(), $this->key(), $this->pipelineToken)->assertOk();
        $this->api('PUT', '/api/v1/pipeline/transitions', [
            'transitions' => [
                ['from' => 'new', 'to' => 'discovery'],
                ['from' => 'discovery', 'to' => 'won'],
            ],
        ], $this->key(), $this->pipelineToken)->assertOk();

        $created = $this->api('POST', '/api/v1/deals', [
            'title' => 'API воронка',
            'client_id' => $this->client->id,
            'amount' => 100000,
            'stage_code' => 'discovery',
            'fields' => ['budget' => true],
            'owner_id' => $this->owner->id,
        ], $this->key('deal'))
            ->assertCreated()
            ->assertJsonPath('data.stage_code', 'discovery')
            ->assertJsonPath('data.probability', 40)
            ->assertJsonPath('data.score', 75)
            ->assertJsonPath('data.metadata.budget', true);

        $dealId = (int) $created->json('data.id');
        $this->assertNotNull($created->json('data.sla_due_at'));

        $this->api('GET', '/api/v1/deals?stage_code=discovery')->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $dealId);

        $this->api('POST', '/api/v1/deals/'.$dealId.'/move', [
            'stage' => 'qualification',
        ], $this->key('move-denied'))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed');
        $this->assertSame('discovery', CrmDeal::query()->findOrFail($dealId)->pipelineStage?->code);

        $this->api('POST', '/api/v1/deals/'.$dealId.'/move', [
            'stage' => 'won',
        ], $this->key('move-won'))
            ->assertOk()
            ->assertJsonPath('data.stage_code', 'won')
            ->assertJsonPath('data.probability', 100)
            ->assertJsonPath('data.score', 100);

        $deal = CrmDeal::query()->findOrFail($dealId);
        $this->assertSame(CrmDealStage::Won, $deal->stage);
        $this->assertNotNull($deal->closed_at);
        $this->assertNull($deal->sla_due_at);
        $this->assertTrue(
            AppNotification::query()
                ->where('recipient_id', $this->owner->id)
                ->where('type', 'crm.deal_won')
                ->exists(),
        );
    }

    public function test_pipeline_config_and_deals_are_tenant_isolated(): void
    {
        $foreignClient = CrmClient::query()->create([
            'company_id' => $this->foreign->id,
            'name' => 'Чужой клиент воронки',
            'kind' => 'company',
            'status' => 'active',
        ]);
        $foreignStage = CrmPipelineStage::query()->create([
            'company_id' => $this->foreign->id,
            'code' => 'foreign_stage',
            'name' => 'Чужая стадия',
            'sort_order' => 99,
            'probability' => 10,
            'legacy_stage' => CrmDealStage::New,
            'is_closed' => false,
            'is_won' => false,
            'sla_hours' => 0,
            'is_active' => true,
        ]);
        $foreignField = CrmPipelineField::query()->create([
            'company_id' => $this->foreign->id,
            'code' => 'foreign_field',
            'label' => 'Чужое поле',
            'type' => 'text',
        ]);
        $foreignDeal = CrmDeal::query()->create([
            'company_id' => $this->foreign->id,
            'client_id' => $foreignClient->id,
            'title' => 'Чужая сделка воронки',
            'amount' => 999999,
            'stage' => CrmDealStage::New,
            'pipeline_stage_id' => $foreignStage->id,
        ]);

        $config = $this->api('GET', '/api/v1/pipeline')->assertOk();
        $this->assertNotContains('foreign_stage', array_column($config->json('data.stages'), 'code'));
        $this->assertNotContains('foreign_field', array_column($config->json('data.fields'), 'code'));

        $this->api('PATCH', '/api/v1/pipeline/stages/'.$foreignStage->id, $this->stagePayload([
            'code' => 'foreign_stage',
        ]), $this->key(), $this->pipelineToken)
            ->assertNotFound();
        $this->api('PATCH', '/api/v1/pipeline/fields/'.$foreignField->id, [
            'code' => 'foreign_field',
            'label' => 'Подмена',
            'type' => 'text',
        ], $this->key(), $this->pipelineToken)
            ->assertNotFound();

        $this->api('GET', '/api/v1/deals')->assertOk()
            ->assertJsonMissing(['title' => 'Чужая сделка воронки']);
        $this->assertDatabaseHas('crm_deals', ['id' => $foreignDeal->id, 'company_id' => $this->foreign->id]);
    }
}
