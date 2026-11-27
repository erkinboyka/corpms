<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Domains\Ai\Services\AiAssistantService;
use App\Models\AiConversation;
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
 * P0-1: история AI хранит tenant-ключ и не читается за пределами компании.
 */
class AiConversationTenantTest extends TestCase
{
    use RefreshDatabase;

    protected Company $companyA;

    protected Company $companyB;

    protected User $userA;

    protected User $userB;

    protected Employee $employeeA;

    protected Employee $employeeB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);

        $this->companyA = Company::create(['name' => 'Tenant A', 'code' => 'tenant-a']);
        $this->companyB = Company::create(['name' => 'Tenant B', 'code' => 'tenant-b']);

        $this->userA = User::factory()->create();
        $this->userB = User::factory()->create();
        $this->employeeA = $this->employee($this->companyA, $this->userA, 'A-1');
        $this->employeeB = $this->employee($this->companyB, $this->userB, 'B-1');

        foreach ([$this->employeeA, $this->employeeB] as $employee) {
            EmployeeRole::create([
                'employee_id' => $employee->id,
                'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
            ]);
        }

        $this->actingAs($this->userA);
    }

    protected function employee(Company $company, User $user, string $no): Employee
    {
        return Employee::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'employee_no' => $no,
            'first_name' => 'Тест',
            'last_name' => $no,
            'status' => 'active',
        ]);
    }

    public function test_ask_stores_company_id(): void
    {
        app(AiAssistantService::class)->ask($this->employeeA, 'Сколько сотрудников?');

        self::assertSame(
            $this->companyA->id,
            (int) AiConversation::query()->where('employee_id', $this->employeeA->id)->value('company_id'),
        );
    }

    public function test_history_never_crosses_tenant_boundary(): void
    {
        $service = app(AiAssistantService::class);
        $service->ask($this->employeeA, 'Вопрос tenant A');

        $foreign = AiConversation::create([
            'employee_id' => $this->employeeB->id,
            'company_id' => $this->companyB->id,
            'question' => 'Вопрос tenant B',
            'answer' => 'Ответ tenant B',
            'query_used' => [],
            'grounded' => false,
        ]);

        $historyA = $service->historyFor($this->employeeA);
        self::assertCount(1, $historyA);
        self::assertSame('Вопрос tenant A', $historyA->first()->question);

        $historyB = $service->historyFor($this->employeeB);
        self::assertCount(1, $historyB);
        self::assertSame($foreign->id, $historyB->first()->id);
        self::assertFalse($historyB->contains(fn (AiConversation $item): bool => $item->question === 'Вопрос tenant A'));
    }

    public function test_company_id_is_derived_from_employee_when_caller_omits_it(): void
    {
        // старый путь создания без явного tenant-ключа не должен терять строку
        $conversation = AiConversation::create([
            'employee_id' => $this->employeeA->id,
            'question' => 'Локальный вопрос',
            'answer' => 'Ответ',
            'query_used' => [],
            'grounded' => false,
        ]);

        self::assertSame($this->companyA->id, (int) $conversation->company_id);
        self::assertTrue(app(AiAssistantService::class)->historyFor($this->employeeA)->contains($conversation));
    }

    public function test_retry_rejects_conversation_with_foreign_company_id(): void
    {
        Http::fake();

        $conversation = AiConversation::create([
            'employee_id' => $this->employeeA->id,
            'company_id' => $this->companyB->id,
            'question' => 'Подмена tenant',
            'answer' => 'Локальный ответ',
            'query_used' => [],
            'grounded' => false,
        ]);

        self::assertFalse(app(AiAssistantService::class)->retryLlm($conversation));
        Http::assertNothingSent();
    }
}
