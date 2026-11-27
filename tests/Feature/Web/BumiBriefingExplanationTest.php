<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Models\AttendanceRecord;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Shared\Enums\AttendanceStatus;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * P1-2: брифинг объясняет «что изменилось и почему», не мутирует данные сам
 * и ведёт в существующий approval-контур только по правам пользователя.
 */
final class BumiBriefingExplanationTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected User $adminUser;

    protected Employee $adminEmployee;

    protected User $workerUser;

    protected Employee $worker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);

        $this->company = Company::create(['name' => 'Brief Co', 'code' => 'briefco']);
        $this->adminUser = User::factory()->create(['name' => 'Лидер Команды']);
        $this->adminEmployee = $this->employee('B-1', 'Админ', 'Брифингов', $this->adminUser->id);
        EmployeeRole::create([
            'employee_id' => $this->adminEmployee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);

        $this->workerUser = User::factory()->create(['name' => 'Иван Рабочий']);
        $this->worker = $this->employee('B-2', 'Иван', 'Рабочий', $this->workerUser->id);
        EmployeeRole::create([
            'employee_id' => $this->worker->id,
            'role_id' => Role::query()->where('slug', 'employee')->value('id'),
        ]);

        $this->actingAs($this->adminUser);
    }

    public function test_briefing_explains_delta_shows_top_contributor_and_approval_deep_link(): void
    {
        Task::create([
            'company_id' => $this->company->id,
            'title' => 'Просроченная задача брифинга',
            'number' => 'T-BRIEF-2',
            'author_id' => $this->adminEmployee->id,
            'status' => 'in_progress',
            'deadline' => now()->subDay(),
        ])->assignments()->create([
            'assignee_type' => 'employee',
            'employee_id' => $this->adminEmployee->id,
            'assignment_status' => 'accepted',
        ]);

        // 6 прошлых дней по одной отметке, сегодня — две: должен появиться delta.
        for ($i = 6; $i >= 1; $i--) {
            AttendanceRecord::create([
                'employee_id' => $this->worker->id,
                'date' => today()->subDays($i)->toDateString(),
                'clock_in_at' => now()->subDays($i)->setTime(9, 0),
                'late_minutes' => 0,
                'status' => AttendanceStatus::OnTime,
            ]);
        }
        AttendanceRecord::create([
            'employee_id' => $this->worker->id,
            'date' => today()->toDateString(),
            'clock_in_at' => now()->setTime(9, 0),
            'late_minutes' => 0,
            'status' => AttendanceStatus::OnTime,
        ]);
        AttendanceRecord::create([
            'employee_id' => $this->adminEmployee->id,
            'date' => today()->toDateString(),
            'clock_in_at' => now()->setTime(9, 5),
            'late_minutes' => 5,
            'status' => AttendanceStatus::Late,
        ]);

        DB::table('audit_logs')->insert([
            'user_id' => $this->adminUser->id,
            'company_id' => $this->company->id,
            'action' => 'task.created',
            'created_at' => now(),
        ]);

        $response = $this->get('/dashboard')->assertOk();
        $html = (string) $response->getContent();

        $response
            ->assertSee('Bumi · брифинг')
            ->assertSee('Закрыто 0 из 1')
            ->assertSee('Опоздание сегодня')
            ->assertSee('на 1,0 больше среднего за 6 дн.', false)
            ->assertSee('Самый активный:')
            ->assertSee('Лидер Команды')
            ->assertSee('Уверенность:')
            ->assertSee('Bumi не изменяет данные', false)
            ->assertSee('href="/tasks/mine"', false)
            ->assertSee('Разобрать');

        // Bumi не выполняет мутацию: в брифинге нет форм, только deep-link.
        self::assertSame(0, preg_match('/<form\b/i', $this->briefingHtml($html)));
    }

    public function test_briefing_does_not_offer_approval_actions_without_permission(): void
    {
        $this->actingAs($this->workerUser);

        $response = $this->get('/dashboard')->assertOk();
        $html = $this->briefingHtml((string) $response->getContent());

        self::assertStringNotContainsString('Согласовать', $html);
        self::assertStringNotContainsString('Решить заявку', $html);
        self::assertStringNotContainsString('Самый активный', $html);
    }

    public function test_briefing_does_not_leak_other_tenant_activity(): void
    {
        $otherCompany = Company::create(['name' => 'Other Co', 'code' => 'otherco']);
        $foreignUser = User::factory()->create(['name' => 'Чужой Тенант']);
        $foreignEmployee = $this->employee('B-3', 'Чужой', 'Сотрудник', $foreignUser->id, $otherCompany);
        DB::table('audit_logs')->insert([
            'user_id' => $foreignUser->id,
            'company_id' => $otherCompany->id,
            'action' => 'task.created',
            'created_at' => now(),
        ]);
        self::assertNotNull($foreignEmployee);

        $this->get('/dashboard')
            ->assertOk()
            ->assertDontSee('Чужой Тенант');
    }

    protected function employee(
        string $no,
        string $first,
        string $last,
        ?int $userId = null,
        ?Company $company = null,
    ): Employee {
        return Employee::create([
            'company_id' => ($company ?? $this->company)->id,
            'user_id' => $userId ?? User::factory()->create()->id,
            'employee_no' => $no,
            'first_name' => $first,
            'last_name' => $last,
            'status' => 'active',
        ]);
    }

    private function briefingHtml(string $html): string
    {
        $start = mb_strpos($html, '<section class="bm-home__panel bm-briefing');
        if ($start === false) {
            return '';
        }

        $end = mb_strpos($html, '</section>', $start);

        return mb_substr($html, $start, $end === false ? 12000 : $end - $start + mb_strlen('</section>'));
    }
}
