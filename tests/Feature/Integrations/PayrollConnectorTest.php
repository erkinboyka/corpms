<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Domains\Integrations\Services\PayrollExportService;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\PayrollLine;
use App\Models\PayrollPeriod;
use App\Models\Role;
use App\Models\SalaryComponent;
use App\Models\User;
use App\Shared\Enums\PayrollPeriodStatus;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** P2-2a: общий коннектор 1C — детерминированный JSON и legacy CSV. */
final class PayrollConnectorTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private Employee $employee;

    private PayrollPeriod $period;

    private SalaryComponent $earning;

    private SalaryComponent $deduction;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        $this->company = Company::create(['name' => '1C Co', 'code' => 'oneco']);
        $this->user = User::factory()->create(['email' => '1c-admin@corpms.demo']);
        $this->employee = Employee::create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'employee_no' => '1C-1',
            'first_name' => 'Иван',
            'last_name' => 'Сидоров',
            'status' => 'active',
        ]);
        EmployeeRole::create([
            'employee_id' => $this->employee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);

        $this->earning = SalaryComponent::create([
            'company_id' => $this->company->id,
            'code' => 'SALARY',
            'name' => 'Оклад',
            'kind' => 'earning',
            'calculation' => 'fixed',
            'rate' => 0,
        ]);
        $this->deduction = SalaryComponent::create([
            'company_id' => $this->company->id,
            'code' => 'TAX',
            'name' => 'Налог',
            'kind' => 'deduction',
            'calculation' => 'percent',
            'rate' => 10,
        ]);

        $this->period = PayrollPeriod::query()->create([
            'company_id' => $this->company->id,
            'period_start' => '2026-10-01',
            'period_end' => '2026-10-31',
            'status' => PayrollPeriodStatus::Calculated,
            'gross_amount' => 5120,
            'deduction_amount' => 500,
            'net_amount' => 4620,
        ]);

        PayrollLine::query()->create([
            'period_id' => $this->period->id,
            'employee_id' => $this->employee->id,
            'component_id' => $this->earning->id,
            'quantity' => 1,
            'rate' => 5120,
            'amount' => 5120,
            'source' => 'auto',
        ]);
        PayrollLine::query()->create([
            'period_id' => $this->period->id,
            'employee_id' => $this->employee->id,
            'component_id' => $this->deduction->id,
            'quantity' => 1,
            'rate' => 10,
            'amount' => 500,
            'source' => 'auto',
        ]);

        $this->actingAs($this->user);
    }

    public function test_json_export_is_deterministic_and_scoped(): void
    {
        /** @var PayrollExportService $service */
        $service = app(PayrollExportService::class);
        $first = $service->json($this->period, $this->user, $this->employee);
        $second = $service->json($this->period, $this->user, $this->employee);

        self::assertSame($first, $second);
        self::assertSame('1.1', $first['schema_version']);
        self::assertSame('TJ', $first['jurisdiction']);
        self::assertSame('TJS', $first['currency']);
        self::assertSame([], $first['tax_data']);
        self::assertSame('5120.00', $first['totals']['gross']);
        self::assertSame('500.00', $first['totals']['deductions']);
        self::assertSame('4620.00', $first['totals']['net']);
        self::assertCount(2, $first['lines']);
        self::assertSame('SALARY', $first['lines'][0]['component_code']);
        self::assertSame('earning', $first['lines'][0]['kind']);
    }

    public function test_csv_export_keeps_bom_headers_and_totals(): void
    {
        /** @var PayrollExportService $service */
        $service = app(PayrollExportService::class);
        $csv = $service->csv($this->period, $this->user, $this->employee);

        self::assertStringStartsWith("\xEF\xBB\xBF", $csv);
        self::assertStringContainsString('Таб.№;Сотрудник;Компонент', $csv);
        self::assertStringContainsString('Сидоров Иван', $csv);
        self::assertStringContainsString('ИТОГО начислено', $csv);
        self::assertStringContainsString('5120.00', $csv);
        self::assertStringContainsString('4620.00', $csv);
    }

    public function test_web_export_route_still_streams_legacy_csv(): void
    {
        $content = $this->get('/payroll/periods/'.$this->period->id.'/export')
            ->assertOk()
            ->streamedContent();

        self::assertStringContainsString('Таб.№;Сотрудник;Компонент', $content);
        self::assertStringContainsString('Сидоров Иван', $content);
        self::assertStringContainsString('ИТОГО начислено', $content);
    }

    public function test_api_export_returns_same_json_shape(): void
    {
        $token = (string) $this->postJson('/api/v1/tokens', [
            'name' => '1c api',
            'abilities' => ['payroll.view'],
        ], ['Idempotency-Key' => '1c-token-'.Str::random(12)])->assertCreated()->json('token');

        $this->getJson('/api/v1/payroll/periods/'.$this->period->id.'/export', [
            'Authorization' => 'Bearer '.$token,
        ])->assertOk()
            ->assertJsonPath('schema_version', '1.1')
            ->assertJsonPath('totals.gross', '5120.00')
            ->assertJsonPath('totals.net', '4620.00');
    }
}
