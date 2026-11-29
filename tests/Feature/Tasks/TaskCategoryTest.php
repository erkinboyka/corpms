<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Domains\Audit\Services\AuditService;
use App\Domains\Tasks\Services\TaskCategoryService;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class TaskCategoryTest extends TestCase
{
    use RefreshDatabase;

    protected TaskCategoryService $service;

    protected Company $company;

    protected Employee $me;

    protected Company $foreignCompany;

    protected Employee $foreignEmployee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        $this->company = Company::create(['name' => 'Task Co', 'code' => 'taskco']);
        $this->me = $this->makeEmployee($this->company, 'CAT-1', 'Админ', 'Категорий');
        $this->attachRole($this->me, 'super_admin');

        $this->foreignCompany = Company::create(['name' => 'Other Co', 'code' => 'otherco']);
        $this->foreignEmployee = $this->makeEmployee($this->foreignCompany, 'CAT-X', 'Чужой', 'Сотрудник');

        Carbon::setTestNow(Carbon::parse('2026-11-30 09:00:00'));
        $this->service = new TaskCategoryService(app(AuditService::class));
    }

    public function test_create_update_delete_and_audit(): void
    {
        $category = $this->service->create($this->me, [
            'name' => 'Баги',
            'color' => '#ff0000',
            'description' => 'Дефекты и ошибки',
        ]);

        $this->assertSame($this->company->id, $category->company_id);
        $this->assertSame('#ff0000', $category->color);
        $this->assertSame((int) $this->me->user_id, (int) $category->created_by);
        $this->assertDatabaseHas('task_categories', [
            'id' => $category->id,
            'company_id' => $this->company->id,
            'name' => 'Баги',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'task_category.created',
            'object_type' => 'task_category',
            'object_id' => $category->id,
            'company_id' => $this->company->id,
        ]);

        $updated = $this->service->update($category, $this->me, [
            'name' => 'Дефекты',
            'color' => null,
            'description' => null,
        ]);

        $this->assertSame('Дефекты', $updated->name);
        $this->assertNull($updated->color);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'task_category.updated',
            'object_id' => $category->id,
            'company_id' => $this->company->id,
        ]);

        $task = Task::create([
            'company_id' => $this->company->id,
            'title' => 'Задача в категории',
            'number' => 'TSK-2026-000001',
            'author_id' => $this->me->id,
            'category_id' => $category->id,
            'status' => 'new',
        ]);

        $this->service->delete($updated, $this->me);

        $this->assertDatabaseMissing('task_categories', ['id' => $category->id]);
        $this->assertNull($task->fresh()->category_id);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'task_category.deleted',
            'object_id' => $category->id,
            'company_id' => $this->company->id,
        ]);
    }

    public function test_duplicate_name_in_company_is_rejected(): void
    {
        $this->service->create($this->me, ['name' => 'Отчёты']);

        $this->expectException(ValidationException::class);
        $this->service->create($this->me, ['name' => 'Отчёты']);
    }

    public function test_same_name_in_another_company_is_allowed(): void
    {
        $this->service->create($this->me, ['name' => 'Отчёты']);
        $foreign = $this->service->create($this->foreignEmployee, ['name' => 'Отчёты']);

        $this->assertSame($this->foreignCompany->id, $foreign->company_id);
    }

    public function test_foreign_company_category_is_denied(): void
    {
        $foreign = $this->service->create($this->foreignEmployee, ['name' => 'Чужая категория']);

        try {
            $this->service->update($foreign, $this->me, ['name' => 'Подмена']);
            $this->fail('Категория другой компании обязана быть недоступна');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        try {
            $this->service->delete($foreign, $this->me);
            $this->fail('Удаление чужой категории обязано быть запрещено');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertDatabaseHas('task_categories', ['id' => $foreign->id, 'name' => 'Чужая категория']);
    }

    public function test_invalid_color_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->service->create($this->me, ['name' => 'Без цвета', 'color' => 'red']);
    }

    protected function makeEmployee(Company $company, string $no, string $first, string $last): Employee
    {
        return Employee::create([
            'company_id' => $company->id,
            'user_id' => User::factory()->create()->id,
            'employee_no' => $no,
            'first_name' => $first,
            'last_name' => $last,
            'status' => 'active',
        ]);
    }

    protected function attachRole(Employee $employee, string $slug): void
    {
        EmployeeRole::create([
            'employee_id' => $employee->id,
            'role_id' => Role::query()->where('slug', $slug)->value('id'),
        ]);
    }
}
