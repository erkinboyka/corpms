<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Models\Company;
use App\Models\CrmClient;
use App\Models\CrmDeal;
use App\Models\Employee;
use App\Models\EmployeePermissionOverride;
use App\Models\EmployeeRole;
use App\Models\FinAccount;
use App\Models\FinInvoice;
use App\Models\FinPayment;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\SalesQuote;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Shared\Enums\CrmDealStage;
use App\Shared\Enums\FinPaymentMethod;
use App\Shared\Enums\PermissionScope;
use App\Shared\Enums\ProductKind;
use App\Shared\Enums\SalesOrderStatus;
use App\Shared\Enums\SalesQuoteStatus;
use App\Shared\Enums\StockMovementType;
use App\Support\Sidebar;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Sales dashboard: scope, конверсия, forecast, stale deals, сверка и tenant-isolation. */
final class SalesDashboardHttpTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Company $foreign;

    private User $admin;

    private Employee $adminEmployee;

    private User $worker;

    private Employee $workerEmployee;

    private CrmClient $client;

    private Warehouse $warehouse;

    private Product $product;

    private FinAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);

        $this->company = Company::create(['name' => 'Sales Dashboard Co', 'code' => 'salesdashco']);
        $this->foreign = Company::create(['name' => 'Sales Dashboard Foreign', 'code' => 'salesdashforeign']);

        $this->admin = User::factory()->create(['email' => 'sales-dash-admin@corpms.demo']);
        $this->adminEmployee = $this->employee($this->company, 'SD-1', 'Админ', 'Продаж', $this->admin, 'super_admin');
        $this->worker = User::factory()->create(['email' => 'sales-dash-worker@corpms.demo']);
        $this->workerEmployee = $this->employee($this->company, 'SD-2', 'Иван', 'Менеджер', $this->worker, 'employee');
        $this->override($this->workerEmployee, 'sales.view', PermissionScope::Company);
        $this->override($this->workerEmployee, 'crm.view', PermissionScope::Company);

        $this->client = CrmClient::create([
            'company_id' => $this->company->id,
            'name' => 'Клиент дашборда',
            'kind' => 'company',
            'status' => 'active',
        ]);
        $this->warehouse = Warehouse::create([
            'company_id' => $this->company->id,
            'code' => 'SD-MAIN',
            'name' => 'Основной склад',
            'is_active' => true,
        ]);
        $this->product = Product::create([
            'company_id' => $this->company->id,
            'sku' => 'SD-GOODS',
            'name' => 'Товар дашборда',
            'unit' => 'шт',
            'kind' => ProductKind::Goods,
            'price' => 100,
            'is_active' => true,
        ]);
        $this->account = FinAccount::create([
            'company_id' => $this->company->id,
            'name' => 'Касса TJS',
            'kind' => 'cash',
            'currency' => 'TJS',
            'opening_balance' => 1000,
            'is_active' => true,
        ]);

        $this->seedDashboardData();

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

    private function seedDashboardData(): void
    {
        $old = now()->subDays(40);

        CrmDeal::create([
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'title' => 'Сделка админа',
            'amount' => 1000,
            'stage' => CrmDealStage::New,
            'probability' => 40,
            'owner_id' => $this->adminEmployee->id,
            'created_by' => $this->admin->id,
            'created_at' => $old,
            'updated_at' => $old,
            'sla_breached_at' => $old,
        ]);
        CrmDeal::create([
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'title' => 'Сделка работника',
            'amount' => 500,
            'stage' => CrmDealStage::Proposal,
            'probability' => 60,
            'owner_id' => $this->workerEmployee->id,
            'created_by' => $this->worker->id,
            'created_at' => $old,
            'updated_at' => $old,
        ]);
        CrmDeal::create([
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'title' => 'Выигранная сделка',
            'amount' => 700,
            'stage' => CrmDealStage::Won,
            'probability' => 100,
            'closed_at' => now()->toDateString(),
            'owner_id' => $this->adminEmployee->id,
            'created_by' => $this->admin->id,
        ]);

        SalesQuote::create([
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'number' => 'SQ-DASH-1',
            'status' => SalesQuoteStatus::Converted,
            'issue_date' => now()->toDateString(),
            'total' => 100,
            'created_by' => $this->admin->id,
        ]);
        SalesQuote::create([
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'number' => 'SQ-DASH-2',
            'status' => SalesQuoteStatus::Draft,
            'issue_date' => now()->toDateString(),
            'total' => 50,
            'created_by' => $this->worker->id,
        ]);

        $invoiceOrder = SalesOrder::create([
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'warehouse_id' => $this->warehouse->id,
            'number' => 'SO-DASH-1',
            'status' => SalesOrderStatus::Shipped,
            'order_date' => now()->toDateString(),
            'shipped_at' => now(),
            'total' => 100,
            'created_by' => $this->admin->id,
        ]);
        $invoiceItem = SalesOrderItem::create([
            'order_id' => $invoiceOrder->id,
            'product_id' => $this->product->id,
            'name' => $this->product->name,
            'quantity' => 1,
            'unit_price' => 100,
            'line_total' => 100,
            'shipped_quantity' => 1,
        ]);
        $invoice = FinInvoice::create([
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'number' => 'INV-DASH-1',
            'status' => 'paid',
            'issue_date' => now()->toDateString(),
            'amount' => 100,
            'sales_order_id' => $invoiceOrder->id,
            'created_by' => $this->admin->id,
        ]);
        FinPayment::create([
            'company_id' => $this->company->id,
            'invoice_id' => $invoice->id,
            'account_id' => $this->account->id,
            'amount' => 100,
            'paid_at' => now()->toDateString(),
            'method' => FinPaymentMethod::Cash,
            'reference' => 'PAY-DASH-1',
            'business_key' => 'pay-dash-1',
            'created_by' => $this->admin->id,
        ]);
        StockMovement::create([
            'company_id' => $this->company->id,
            'warehouse_id' => $this->warehouse->id,
            'product_id' => $this->product->id,
            'type' => StockMovementType::Out,
            'quantity' => 1,
            'unit_price' => 100,
            'reference' => $invoiceOrder->number,
            'source_type' => 'sales_order',
            'source_id' => $invoiceOrder->id,
            'business_key' => 'sale_ship:'.$invoiceOrder->id.':'.$invoiceItem->id,
            'created_by' => $this->admin->id,
            'moved_at' => now(),
        ]);

        $workerOrder = SalesOrder::create([
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'warehouse_id' => $this->warehouse->id,
            'number' => 'SO-DASH-2',
            'status' => SalesOrderStatus::Shipped,
            'order_date' => now()->toDateString(),
            'shipped_at' => now(),
            'total' => 50,
            'created_by' => $this->worker->id,
        ]);
        SalesOrderItem::create([
            'order_id' => $workerOrder->id,
            'product_id' => $this->product->id,
            'name' => $this->product->name,
            'quantity' => 1,
            'unit_price' => 50,
            'line_total' => 50,
            'shipped_quantity' => 1,
        ]);

        $foreignClient = CrmClient::create([
            'company_id' => $this->foreign->id,
            'name' => 'Чужой клиент дашборда',
            'kind' => 'company',
            'status' => 'active',
        ]);
        CrmDeal::create([
            'company_id' => $this->foreign->id,
            'client_id' => $foreignClient->id,
            'title' => 'Чужая сделка дашборда',
            'amount' => 999999,
            'stage' => CrmDealStage::New,
            'owner_id' => $this->adminEmployee->id,
        ]);
        SalesOrder::create([
            'company_id' => $this->foreign->id,
            'client_id' => $foreignClient->id,
            'number' => 'SO-FOREIGN-DASH',
            'status' => SalesOrderStatus::Draft,
            'order_date' => now()->toDateString(),
            'total' => 999999,
            'created_by' => $this->admin->id,
        ]);
    }

    public function test_admin_sees_scoped_kpis_conversion_forecast_stale_and_reconciliation(): void
    {
        $response = $this->get('/sales/dashboard')
            ->assertOk()
            ->assertSee('Дашборд продаж')
            ->assertSee('Вся компания')
            ->assertSee('Открытые сделки')
            ->assertSee('Оплачено по заказам')
            ->assertSee('Предложение → заказ')
            ->assertSee('Взвешенный прогноз')
            ->assertSee('Сделка админа')
            ->assertSee('Застарелые сделки')
            ->assertSee('Сверка цепочки продаж')
            ->assertSee('Заказы без счёта')
            ->assertSee('Отгрузка без движения склада')
            ->assertDontSee('Чужая сделка дашборда')
            ->assertDontSee('SO-FOREIGN-DASH');

        $response->assertViewHas('report', static function (array $report): bool {
            return $report['scope']['value'] === 'company'
                && $report['kpis']['paid_amount']['value'] === 100.0
                && $report['conversion']['quote_to_order']['percent'] === 50.0
                && $report['conversion']['order_to_invoice']['percent'] === 50.0
                && $report['conversion']['invoice_to_paid']['percent'] === 100.0
                && $report['forecast']['available'] === true
                && $report['forecast']['weighted_total'] > 0
                && $report['reconciliation']['orders_without_invoice']['count'] === 1
                && $report['reconciliation']['shipped_without_stock']['count'] === 1;
        });
    }

    public function test_company_scope_user_sees_company_data_but_not_foreign_tenant(): void
    {
        $this->actingAs($this->worker)
            ->get('/sales/dashboard')
            ->assertOk()
            ->assertSee('Вся компания')
            ->assertSee('Сделка работника')
            ->assertSee('Сделка админа')
            ->assertDontSee('Чужая сделка дашборда')
            ->assertDontSee('SO-FOREIGN-DASH');
    }

    public function test_dashboard_requires_sales_view_and_is_in_sidebar_for_allowed_user(): void
    {
        $outsider = User::factory()->create(['email' => 'sales-dash-outsider@corpms.demo']);
        $this->employee($this->company, 'SD-3', 'Без', 'Прав', $outsider, 'employee');

        $this->actingAs($outsider)->get('/sales/dashboard')->assertForbidden();

        $this->assertContains('sales.dashboard.index', Sidebar::routes($this->admin));
        $this->assertNotContains('sales.dashboard.index', Sidebar::routes($outsider));
    }
}
