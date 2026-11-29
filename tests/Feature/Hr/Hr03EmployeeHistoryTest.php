<?php

declare(strict_types=1);

namespace Tests\Feature\Hr;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeHistory;
use App\Models\EmployeeRole;
use App\Models\Position;
use App\Models\Role;
use App\Models\User;
use App\Shared\Enums\EmployeeHistoryEvent;
use App\Shared\Enums\EmploymentType;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class Hr03EmployeeHistoryTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private Employee $adminEmployee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);

        $this->company = Company::create(['name' => 'HR Co', 'code' => 'hrco']);
        $this->admin = User::factory()->create();
        $this->adminEmployee = $this->makeEmployee('HR-1', 'Админ', 'Кадры', $this->admin->id);
        EmployeeRole::create([
            'employee_id' => $this->adminEmployee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);
        $this->actingAs($this->admin);
    }

    public function test_hire_writes_history_with_employment_type_and_audit(): void
    {
        $response = $this->post('/employees', [
            'employee_no' => 'HR-2',
            'last_name' => 'Иванова',
            'first_name' => 'Мария',
            'status' => 'active',
            'employment_type' => EmploymentType::Contract->value,
            'event_id' => 'hire-1',
        ]);

        $response->assertRedirect();
        $employee = Employee::query()->where('employee_no', 'HR-2')->firstOrFail();
        $history = EmployeeHistory::query()->where('employee_id', $employee->id)->firstOrFail();

        self::assertSame(EmployeeHistoryEvent::Hired, $history->event_type);
        self::assertSame(EmploymentType::Contract->value, $history->to_state['employment_type']);
        self::assertSame('hire-1', $history->event_id);
        self::assertTrue(AuditLog::query()->where('action', 'employee.hired')->where('object_id', $history->id)->exists());
    }

    public function test_transfer_is_recorded_with_order_and_replay_does_not_change_employee(): void
    {
        $employee = $this->makeEmployee('HR-3', 'Пётр', 'Сидоров');
        $from = Department::create(['company_id' => $this->company->id, 'code' => 'acc', 'name' => 'Бухгалтерия']);
        $to = Department::create(['company_id' => $this->company->id, 'code' => 'sales', 'name' => 'Продажи']);
        $position = Position::create(['company_id' => $this->company->id, 'code' => 'manager', 'name' => 'Менеджер']);
        $employee->update(['department_id' => $from->id]);

        $payload = [
            'last_name' => $employee->last_name,
            'first_name' => $employee->first_name,
            'employee_no' => $employee->employee_no,
            'status' => 'active',
            'department_id' => $to->id,
            'position_id' => $position->id,
            'employment_type' => EmploymentType::PartTime->value,
            'order_no' => 'ПР-42',
            'reason' => 'Перевод по заявлению',
            'effective_from' => '2026-12-01',
            'event_id' => 'transfer-42',
        ];

        $this->patch('/employees/'.$employee->id, $payload)->assertRedirect();

        $employee->refresh();
        self::assertSame($to->id, $employee->department_id);
        self::assertSame($position->id, $employee->position_id);
        self::assertSame(EmploymentType::PartTime, $employee->employment_type);

        $history = EmployeeHistory::query()->where('employee_id', $employee->id)->firstOrFail();
        self::assertSame(EmployeeHistoryEvent::Transfer, $history->event_type);
        self::assertSame($from->id, $history->from_state['department_id']);
        self::assertSame($position->id, $history->to_state['position_id']);
        self::assertSame('ПР-42', $history->order_no);
        self::assertSame('2026-12-01', $history->effective_from->toDateString());

        // Повтор того же события другой целевой отдел не применяет.
        $this->patch('/employees/'.$employee->id, [...$payload, 'department_id' => $from->id])->assertRedirect();
        self::assertSame($to->id, $employee->refresh()->department_id);
        self::assertSame(1, EmployeeHistory::query()->where('employee_id', $employee->id)->where('event_type', EmployeeHistoryEvent::Transfer)->count());
    }

    public function test_employment_type_only_change_uses_its_own_event_type(): void
    {
        $employee = $this->makeEmployee('HR-4', 'Ольга', 'Петрова');

        $this->patch('/employees/'.$employee->id, [
            'last_name' => $employee->last_name,
            'first_name' => $employee->first_name,
            'employee_no' => $employee->employee_no,
            'status' => 'active',
            'employment_type' => EmploymentType::Intern->value,
            'reason' => 'Стажировка',
        ])->assertRedirect();

        $history = EmployeeHistory::query()->where('employee_id', $employee->id)->firstOrFail();
        self::assertSame(EmployeeHistoryEvent::EmploymentTypeChanged, $history->event_type);
        self::assertSame(EmploymentType::FullTime->value, $history->from_state['employment_type']);
        self::assertSame(EmploymentType::Intern->value, $history->to_state['employment_type']);
    }

    public function test_foreign_employee_cannot_be_transferred(): void
    {
        $otherCompany = Company::create(['name' => 'Other', 'code' => 'other']);
        $foreign = Employee::create([
            'company_id' => $otherCompany->id,
            'employee_no' => 'F-1',
            'first_name' => 'Чужой',
            'last_name' => 'Сотрудник',
            'status' => 'active',
        ]);
        $department = Department::create(['company_id' => $otherCompany->id, 'code' => 'foreign', 'name' => 'Чужой отдел']);

        $this->patch('/employees/'.$foreign->id, [
            'last_name' => $foreign->last_name,
            'first_name' => $foreign->first_name,
            'employee_no' => $foreign->employee_no,
            'status' => 'active',
            'department_id' => $department->id,
        ])->assertForbidden();

        self::assertSame(0, EmployeeHistory::query()->where('employee_id', $foreign->id)->count());
    }

    public function test_profile_shows_history_tab(): void
    {
        $employee = $this->makeEmployee('HR-5', 'Илья', 'Смирнов');
        $this->post('/employees', [
            'employee_no' => 'HR-6',
            'last_name' => 'Новая',
            'first_name' => 'Сотрудница',
            'status' => 'active',
        ]);

        $this->get('/employees/'.$employee->id)
            ->assertOk()
            ->assertSee('Кадровая история')
            ->assertSee('Тип занятости');
    }

    private function makeEmployee(string $no, string $first, string $last, ?int $userId = null): Employee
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
}
