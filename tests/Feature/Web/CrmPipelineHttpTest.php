<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CrmClient;
use App\Models\CrmDeal;
use App\Models\CrmPipelineField;
use App\Models\CrmPipelineRule;
use App\Models\CrmPipelineStage;
use App\Models\CrmPipelineTransition;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\Role;
use App\Models\User;
use App\Shared\Enums\CrmAssignmentStrategy;
use App\Shared\Enums\CrmDealStage;
use App\Support\Sidebar;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Настраиваемая воронка CRM: CRUD, права, изоляция, переходы, скоринг и SLA. */
final class CrmPipelineHttpTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Company $foreign;

    private User $adminUser;

    private Employee $adminEmployee;

    private CrmClient $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);

        $this->company = Company::create(['name' => 'Pipeline Co', 'code' => 'pipelineco']);
        $this->foreign = Company::create(['name' => 'Pipeline Foreign', 'code' => 'pipeforeign']);

        $this->adminUser = User::factory()->create(['email' => 'pipeline-admin@corpms.demo']);
        $this->adminEmployee = $this->employee($this->company, 'P-1', 'Админ', 'Воронки', $this->adminUser, 'super_admin');

        $this->client = CrmClient::create([
            'company_id' => $this->company->id,
            'name' => 'ООО Клиент воронки',
            'kind' => 'company',
            'status' => 'active',
        ]);

        $this->actingAs($this->adminUser);
    }

    private function employee(Company $company, string $number, string $first, string $last, ?User $user = null, ?string $role = null): Employee
    {
        $employee = Employee::create([
            'company_id' => $company->id,
            'user_id' => ($user ?? User::factory()->create())->id,
            'employee_no' => $number,
            'first_name' => $first,
            'last_name' => $last,
            'hired_at' => '2025-01-01',
            'status' => 'active',
        ]);

        if ($role !== null) {
            EmployeeRole::create([
                'employee_id' => $employee->id,
                'role_id' => Role::query()->where('slug', $role)->value('id'),
            ]);
        }

        return $employee;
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
            'is_closed' => 0,
            'is_won' => 0,
            'is_active' => 1,
            ...$overrides,
        ];
    }

    /** @param array<string, mixed> $overrides */
    private function rulesPayload(array $overrides = []): array
    {
        return [
            'assignment_strategy' => CrmAssignmentStrategy::Manual->value,
            'default_owner_id' => '',
            'duplicate_window_days' => 30,
            'match_title' => 1,
            'match_amount' => 1,
            'score_stage_weight' => 1,
            ...$overrides,
        ];
    }

    public function test_pipeline_settings_crud_is_audited_and_tenant_isolated(): void
    {
        $this->get('/crm/pipeline')
            ->assertOk()
            ->assertSee('Настройка воронки')
            ->assertSee('Квалификация');

        $this->post('/crm/pipeline/stages', $this->stagePayload())->assertSessionHasNoErrors();
        $stage = CrmPipelineStage::query()
            ->where('company_id', $this->company->id)
            ->where('code', 'discovery')
            ->firstOrFail();
        $this->assertSame(40, $stage->probability);
        $this->assertSame(12, $stage->sla_hours);

        $this->patch('/crm/pipeline/stages/'.$stage->id, $this->stagePayload([
            'name' => 'Первичный контакт',
            'probability' => 45,
        ]))->assertSessionHasNoErrors();
        $this->assertSame('Первичный контакт', $stage->fresh()->name);
        $this->assertSame(45, $stage->fresh()->probability);

        $this->post('/crm/pipeline/fields', [
            'code' => 'budget',
            'label' => 'Бюджет подтверждён',
            'type' => 'boolean',
            'options' => '',
            'score_weight' => 15,
            'sort_order' => 1,
            'is_required' => 0,
            'is_active' => 1,
        ])->assertSessionHasNoErrors();
        $field = CrmPipelineField::query()
            ->where('company_id', $this->company->id)
            ->where('code', 'budget')
            ->firstOrFail();
        $this->assertSame('boolean', $field->type->value);

        $this->patch('/crm/pipeline/fields/'.$field->id, [
            'code' => 'budget',
            'label' => 'Бюджет одобрен',
            'type' => 'boolean',
            'options' => '',
            'score_weight' => 20,
            'sort_order' => 1,
            'is_required' => 1,
            'is_active' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertSame('Бюджет одобрен', $field->fresh()->label);

        $this->put('/crm/pipeline/rules', $this->rulesPayload([
            'assignment_strategy' => CrmAssignmentStrategy::Owner->value,
            'default_owner_id' => $this->adminEmployee->id,
            'duplicate_window_days' => 14,
        ]))->assertSessionHasNoErrors();

        $rules = CrmPipelineRule::query()->where('company_id', $this->company->id)->firstOrFail();
        $this->assertSame(CrmAssignmentStrategy::Owner, $rules->assignment_strategy);
        $this->assertSame($this->adminEmployee->id, (int) $rules->default_owner_id);
        $this->assertSame(14, $rules->duplicate_window_days);

        $this->put('/crm/pipeline/transitions', [
            'transitions_text' => "new:discovery\ndiscovery:won",
        ])->assertSessionHasNoErrors();
        $this->assertSame(2, CrmPipelineTransition::query()->where('company_id', $this->company->id)->count());

        foreach (['crm.pipeline_stage_saved', 'crm.pipeline_field_saved', 'crm.pipeline_rules_saved', 'crm.pipeline_transitions_synced'] as $action) {
            $this->assertTrue(
                AuditLog::query()->where('company_id', $this->company->id)->where('action', $action)->exists(),
                'Нет аудита для '.$action,
            );
        }

        $foreignStage = CrmPipelineStage::query()->create($this->stagePayload([
            'company_id' => $this->foreign->id,
            'code' => 'foreign_stage',
        ]));
        $this->patch('/crm/pipeline/stages/'.$foreignStage->id, $this->stagePayload([
            'code' => 'foreign_stage',
            'name' => 'Чужая стадия',
        ]))->assertForbidden();

        $foreignField = CrmPipelineField::query()->create([
            'company_id' => $this->foreign->id,
            'code' => 'foreign_field',
            'label' => 'Чужое поле',
            'type' => 'text',
        ]);
        $this->post('/crm/pipeline/fields/'.$foreignField->id.'/toggle')->assertForbidden();
    }

    public function test_custom_stage_controls_probability_sla_transitions_and_score(): void
    {
        $this->post('/crm/pipeline/stages', $this->stagePayload())->assertSessionHasNoErrors();
        $this->post('/crm/pipeline/fields', [
            'code' => 'budget',
            'label' => 'Бюджет',
            'type' => 'boolean',
            'options' => '',
            'score_weight' => 15,
            'sort_order' => 1,
            'is_required' => 0,
            'is_active' => 1,
        ])->assertSessionHasNoErrors();
        $this->put('/crm/pipeline/rules', $this->rulesPayload(['score_stage_weight' => 1.5]))->assertSessionHasNoErrors();
        $this->put('/crm/pipeline/transitions', [
            'transitions_text' => "new:discovery\ndiscovery:won",
        ])->assertSessionHasNoErrors();

        $this->post('/crm/deals', [
            'title' => 'Сделка с воронкой',
            'client_id' => $this->client->id,
            'amount' => 100000,
            'stage' => 'discovery',
            'owner_id' => $this->adminEmployee->id,
            'fields' => ['budget' => 1],
        ])->assertSessionHasNoErrors();

        $deal = CrmDeal::query()->where('title', 'Сделка с воронкой')->firstOrFail();
        $this->assertSame('discovery', $deal->pipelineStage?->code);
        $this->assertSame(CrmDealStage::New, $deal->stage);
        $this->assertSame(40, $deal->probability);
        $this->assertSame(75, $deal->score);
        $this->assertNotNull($deal->sla_due_at);
        $this->assertTrue((bool) ($deal->metadata['budget'] ?? false));

        $this->post('/crm/deals/'.$deal->id.'/move', ['stage' => 'qualification'])
            ->assertSessionHasErrors('stage');
        $this->assertSame('discovery', $deal->fresh()->pipelineStage?->code);

        $this->post('/crm/deals/'.$deal->id.'/move', ['stage' => 'won'])->assertSessionHasNoErrors();
        $deal->refresh();
        $this->assertSame(CrmDealStage::Won, $deal->stage);
        $this->assertNotNull($deal->closed_at);
        $this->assertSame(100, $deal->probability);
        $this->assertSame(100, $deal->score);
        $this->assertNull($deal->sla_due_at);

        $this->assertTrue(
            AppNotification::query()
                ->where('recipient_id', $this->adminEmployee->id)
                ->where('type', 'crm.deal_won')
                ->exists(),
        );
    }

    public function test_assignment_and_duplicate_detection_follow_pipeline_rules(): void
    {
        $this->put('/crm/pipeline/rules', $this->rulesPayload([
            'assignment_strategy' => CrmAssignmentStrategy::Owner->value,
            'default_owner_id' => $this->adminEmployee->id,
        ]))->assertSessionHasNoErrors();

        $payload = [
            'title' => 'Поставка серверов',
            'client_id' => $this->client->id,
            'amount' => 123000,
        ];
        $this->post('/crm/deals', $payload)->assertSessionHasNoErrors();
        $first = CrmDeal::query()->where('title', $payload['title'])->firstOrFail();
        $this->assertSame($this->adminEmployee->id, (int) $first->owner_id);

        $this->post('/crm/deals', $payload)->assertSessionHasNoErrors();
        $second = CrmDeal::query()->where('title', $payload['title'])->whereKeyNot($first->id)->firstOrFail();

        $this->assertTrue(
            AuditLog::query()
                ->where('company_id', $this->company->id)
                ->where('action', 'crm.deal_duplicate_detected')
                ->where('object_type', 'crm_deal')
                ->where('object_id', $second->id)
                ->exists(),
        );
        $this->assertTrue(
            AppNotification::query()
                ->where('recipient_id', $this->adminEmployee->id)
                ->where('type', 'crm.deal_duplicate_detected')
                ->exists(),
        );
    }

    public function test_pipeline_settings_require_manage_permission(): void
    {
        $worker = $this->employee($this->company, 'P-2', 'Работник', 'Обычный', null, 'employee');
        $workerUser = User::findOrFail($worker->user_id);

        $this->actingAs($workerUser)->get('/crm/pipeline')->assertForbidden();
        $this->actingAs($workerUser)
            ->post('/crm/pipeline/stages', $this->stagePayload())
            ->assertForbidden();

        $this->actingAs($this->adminUser)->get('/crm/pipeline')->assertOk();

        $this->assertContains('crm.pipeline.index', Sidebar::routes($this->adminUser));
        $this->assertNotContains('crm.pipeline.index', Sidebar::routes($workerUser));
    }
}
