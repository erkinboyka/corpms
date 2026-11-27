<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ApiToken;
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
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Публичный sales dashboard: abilities токена, scope, tenant-isolation и структура ответа. */
final class SalesDashboardApiTest extends TestCase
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

    private string $fullToken;

    private string $salesOnlyToken;

    private string $workerToken;

    private string $noSalesToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);

        $this->company = Company::create(['name' => 'Sales Dashboard API Co', 'code' => 'salesdashapico']);
        $this->foreign = Company::create(['name' => 'Sales Dashboard API Foreign', 'code' => 'salesdashapiforeign']);

        $this->admin = User::factory()->create(['email' => 'sales-dash-api-admin@corpms.demo']);
        $this->adminEmployee = $this->employee($this->company, 'SDA-1', 'Админ', 'API', $this->admin, 'super_admin');
        $this->worker = User::factory()->create(['email' => 'sales-dash-api-worker@corpms.demo']);
        $this->workerEmployee = $this->employee($this->company, 'SDA-2', 'Иван', 'Менеджер', $this->worker, 'employee');
        $this->override($this->workerEmployee, 'sales.view', PermissionScope::Own);
        $this->override($this->workerEmployee, 'crm.view', PermissionScope::Own);

        $this->client = CrmClient::create([
            'company_id' => $this->company->id,
            'name' => 'Клиент API дашборда',
            'kind' => 'company',
            'status' => 'active',
        ]);
        $this->warehouse = Warehouse::create([
            'company_id' => $this->company->id,
            'code' => 'SDA-MAIN',
            'name' => 'Основной склад API',
            'is_active' => true,
        ]);
        $this->product = Product::create([
            'company_id' => $this->company->id,
            'sku' => 'SDA-GOODS',
            'name' => 'Товар API дашборда',
            'unit' => 'шт',
            'kind' => ProductKind::Goods,
            'price' => 100,
            'is_active' => true,
        ]);
        $this->account = FinAccount::create([
            'company_id' => $this->company->id,
            'name' => 'Касса API TJS',
            'kind' => 'cash',
            'currency' => 'TJS',
            'opening_balance' => 1000,
            'is_active' => true,
        ]);

        $this->seedDashboardData();

        $this->actingAs($this->admin);
        $this->fullToken = $this->issueToken($this->admin, ['sales.view', 'crm.view']);
        $this->salesOnlyToken = $this->issueToken($this->admin, ['sales.view']);
        $this->noSalesToken = $this->issueToken($this->admin, ['crm.view']);
        $this->workerToken = $this->issueScopedToken();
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

    /** @param list<string> $abilities */
    private function issueToken(User $user, array $abilities): string
    {
        $this->actingAs($user);

        return (string) $this->postJson('/api/v1/tokens', [
            'name' => 'sales dashboard api',
            'abilities' => $abilities,
        ], ['Idempotency-Key' => 'sales-dash-token-'.Str::random(12)])
            ->assertCreated()
            ->json('token');
    }

    /**
     * Токен с узким scope: выдача через API невозможна, потому что sales.view
     * требует company, но сам dashboard обязан корректно обрабатывать такой токен.
     */
    private function issueScopedToken(): string
    {
        $plain = 'api_'.bin2hex(random_bytes(24));
        ApiToken::query()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->worker->id,
            'employee_id' => $this->workerEmployee->id,
            'name' => 'sales dashboard scoped api',
            'token_prefix' => mb_substr($plain, 0, 15),
            'token_hash' => ApiToken::hash($plain),
            'abilities' => ['sales.view' => 'own', 'crm.view' => 'own'],
            'expires_at' => now()->addDays(30),
        ]);

        return $plain;
    }

    private function seedDashboardData(): void
    {
        $old = now()->subDays(40);

        CrmDeal::create([
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'title' => 'Сделка админа API',
            'amount' => 1000,
            'stage' => CrmDealStage::New,
            'probability' => 40,
            'owner_id' => $this->adminEmployee->id,
            'created_by' => $this->admin->id,
        ]);
        CrmDeal::create([
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'title' => 'Сделка работника API',
            'amount' => 500,
            'stage' => CrmDealStage::Proposal,
            'probability' => 60,
            'owner_id' => $this->workerEmployee->id,
            'created_by' => $this->worker->id,
            'created_at' => $old,
            'updated_at' => $old,
        ]);

        SalesQuote::create([
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'number' => 'SDA-Q-1',
            'status' => SalesQuoteStatus::Converted,
            'issue_date' => now()->toDateString(),
            'total' => 100,
            'created_by' => $this->admin->id,
        ]);
        SalesQuote::create([
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'number' => 'SDA-Q-2',
            'status' => SalesQuoteStatus::Draft,
            'issue_date' => now()->toDateString(),
            'total' => 50,
            'created_by' => $this->worker->id,
        ]);

        $order = SalesOrder::create([
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'warehouse_id' => $this->warehouse->id,
            'number' => 'SDA-O-1',
            'status' => SalesOrderStatus::Shipped,
            'order_date' => now()->toDateString(),
            'shipped_at' => now(),
            'total' => 100,
            'created_by' => $this->admin->id,
        ]);
        $item = SalesOrderItem::create([
            'order_id' => $order->id,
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
            'number' => 'SDA-INV-1',
            'status' => 'paid',
            'issue_date' => now()->toDateString(),
            'amount' => 100,
            'sales_order_id' => $order->id,
            'created_by' => $this->admin->id,
        ]);
        FinPayment::create([
            'company_id' => $this->company->id,
            'invoice_id' => $invoice->id,
            'account_id' => $this->account->id,
            'amount' => 100,
            'paid_at' => now()->toDateString(),
            'method' => FinPaymentMethod::Cash,
            'reference' => 'SDA-PAY-1',
            'business_key' => 'sda-pay-1',
            'created_by' => $this->admin->id,
        ]);
        StockMovement::create([
            'company_id' => $this->company->id,
            'warehouse_id' => $this->warehouse->id,
            'product_id' => $this->product->id,
            'type' => StockMovementType::Out,
            'quantity' => 1,
            'unit_price' => 100,
            'reference' => $order->number,
            'source_type' => 'sales_order',
            'source_id' => $order->id,
            'business_key' => 'sale_ship:'.$order->id.':'.$item->id,
            'created_by' => $this->admin->id,
            'moved_at' => now(),
        ]);

        SalesOrder::create([
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'warehouse_id' => $this->warehouse->id,
            'number' => 'SDA-O-2',
            'status' => SalesOrderStatus::Draft,
            'order_date' => now()->toDateString(),
            'total' => 50,
            'created_by' => $this->worker->id,
        ]);

        $foreignClient = CrmClient::create([
            'company_id' => $this->foreign->id,
            'name' => 'Чужой клиент API дашборда',
            'kind' => 'company',
            'status' => 'active',
        ]);
        CrmDeal::create([
            'company_id' => $this->foreign->id,
            'client_id' => $foreignClient->id,
            'title' => 'Чужая сделка API дашборда',
            'amount' => 999999,
            'stage' => CrmDealStage::New,
        ]);
        SalesOrder::create([
            'company_id' => $this->foreign->id,
            'client_id' => $foreignClient->id,
            'number' => 'SDA-FOREIGN',
            'status' => SalesOrderStatus::Draft,
            'order_date' => now()->toDateString(),
            'total' => 999999,
            'created_by' => $this->admin->id,
        ]);
    }

    public function test_dashboard_returns_company_scope_with_crm_data(): void
    {
        $response = $this->getJson('/api/v1/sales/dashboard?period_days=30', [
            'Authorization' => 'Bearer '.$this->fullToken,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.scope.value', 'company')
            ->assertJsonPath('data.kpis.open_deals.value', 2)
            ->assertJsonPath('data.kpis.open_deals_amount.value', 1500)
            ->assertJsonPath('data.kpis.paid_amount.value', 100)
            ->assertJsonPath('data.conversion.quote_to_order.percent', 50)
            ->assertJsonPath('data.conversion.invoice_to_paid.percent', 100)
            ->assertJsonPath('data.forecast.available', true)
            ->assertJsonPath('data.forecast.weighted_total', 350)
            ->assertJsonPath('data.reconciliation.orders_without_invoice.count', 1)
            ->assertJsonPath('data.period_days', 30)
            ->assertJsonMissing(['title' => 'Чужая сделка API дашборда'])
            ->assertJsonMissing(['number' => 'SDA-FOREIGN']);
    }

    public function test_dashboard_without_crm_ability_hides_deal_sections(): void
    {
        $this->getJson('/api/v1/sales/dashboard', [
            'Authorization' => 'Bearer '.$this->salesOnlyToken,
        ])
            ->assertOk()
            ->assertJsonPath('data.can_view_crm', false)
            ->assertJsonPath('data.kpis.open_deals.value', null)
            ->assertJsonPath('data.forecast.available', false)
            ->assertJsonCount(0, 'data.stale_deals');
    }

    public function test_dashboard_respects_token_scope(): void
    {
        $this->getJson('/api/v1/sales/dashboard', [
            'Authorization' => 'Bearer '.$this->workerToken,
        ])
            ->assertOk()
            ->assertJsonPath('data.scope.value', 'own')
            ->assertJsonPath('data.kpis.open_deals.value', 1)
            ->assertJsonPath('data.kpis.open_deals_amount.value', 500)
            ->assertJsonPath('data.stale_deals.0.title', 'Сделка работника API')
            ->assertJsonMissing(['title' => 'Сделка админа API'])
            ->assertJsonMissing(['number' => 'SDA-O-1']);
    }

    public function test_dashboard_requires_sales_view_ability(): void
    {
        $this->getJson('/api/v1/sales/dashboard', [
            'Authorization' => 'Bearer '.$this->noSalesToken,
        ])->assertForbidden();
    }
}
