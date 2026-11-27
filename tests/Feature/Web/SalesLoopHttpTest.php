<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Models\Company;
use App\Models\CrmClient;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\FinAccount;
use App\Models\Product;
use App\Models\Role;
use App\Models\SalesOrder;
use App\Models\SalesQuote;
use App\Models\SalesReturn;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Shared\Enums\SalesOrderStatus;
use App\Shared\Enums\SalesQuoteStatus;
use App\Shared\Enums\SalesReturnStatus;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Sales loop в веб-интерфейсе: формы, статусы, возвраты, дашборд и права. */
final class SalesLoopHttpTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private Employee $employee;

    private CrmClient $client;

    private Warehouse $warehouse;

    private Product $product;

    private FinAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);

        $this->company = Company::create(['name' => 'Sales Web Co', 'code' => 'saleswebco']);
        $this->admin = User::factory()->create(['email' => 'sales-web-admin@corpms.demo']);
        $this->employee = Employee::create([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'employee_no' => 'S-WEB-1',
            'first_name' => 'Админ',
            'last_name' => 'Продаж',
            'hired_at' => '2025-01-01',
            'status' => 'active',
        ]);
        EmployeeRole::create([
            'employee_id' => $this->employee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);

        $this->client = CrmClient::create([
            'company_id' => $this->company->id,
            'name' => 'Клиент веб-продаж',
            'kind' => 'company',
            'status' => 'active',
        ]);
        $this->warehouse = Warehouse::create([
            'company_id' => $this->company->id,
            'code' => 'WEB-MAIN',
            'name' => 'Склад веб-продаж',
            'is_active' => true,
        ]);
        $this->product = Product::create([
            'company_id' => $this->company->id,
            'sku' => 'SALE-WEB-1',
            'name' => 'Товар веб-продаж',
            'unit' => 'шт',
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

        $this->actingAs($this->admin);
    }

    public function test_quote_to_order_to_return_through_web_forms(): void
    {
        $this->get('/sales/quotes')->assertOk()->assertSee('Коммерческие предложения')->assertSee('Продажи');
        $this->get('/sales/orders')->assertOk()->assertSee('Заказы покупателей');
        $this->get('/sales/returns')->assertOk()->assertSee('Реестр возвратов');

        $this->post('/sales/quotes', [
            'client_id' => $this->client->id,
            'issue_date' => now()->toDateString(),
            'notes' => 'Тестовое предложение',
            'items' => [[
                'product_id' => '',
                'name' => 'Консультация',
                'quantity' => 1,
                'unit_price' => 100,
                'tax_rate' => 0,
            ]],
        ])->assertSessionHasNoErrors()->assertRedirect(route('sales.quotes.index'));

        $quote = SalesQuote::query()->where('company_id', $this->company->id)->firstOrFail();
        self::assertSame(SalesQuoteStatus::Draft, $quote->status);
        self::assertSame(100.0, (float) $quote->total);

        $this->post('/sales/quotes/'.$quote->id.'/send')->assertSessionHasNoErrors();
        self::assertSame(SalesQuoteStatus::Sent, $quote->fresh()->status);
        $this->post('/sales/quotes/'.$quote->id.'/accept')->assertSessionHasNoErrors();
        $this->post('/sales/quotes/'.$quote->id.'/convert', ['warehouse_id' => $this->warehouse->id])
            ->assertSessionHasNoErrors();

        $order = SalesOrder::query()->where('quote_id', $quote->id)->firstOrFail();
        self::assertSame(SalesOrderStatus::Draft, $order->status);
        $this->post('/sales/orders/'.$order->id.'/confirm')->assertSessionHasNoErrors();
        $this->post('/sales/orders/'.$order->id.'/invoice')->assertSessionHasNoErrors();
        $this->post('/sales/orders/'.$order->id.'/ship')->assertSessionHasNoErrors();

        self::assertSame(SalesOrderStatus::Shipped, $order->fresh()->status);
        self::assertSame(1.0, (float) $order->items()->firstOrFail()->shipped_quantity);
        self::assertSame(0, StockMovement::query()->count(), 'произвольная позиция не меняет остатки');

        $this->get('/sales/orders/'.$order->id)->assertOk()->assertSee($order->number)->assertSee('Возвраты');
        $this->get('/dashboard')->assertOk()->assertSee('Продажи');

        $itemId = (int) $order->items()->value('id');
        $this->post('/sales/orders/'.$order->id.'/returns', [
            'number' => 'RET-WEB-1',
            'items' => [['order_item_id' => $itemId, 'quantity' => 1]],
        ])->assertSessionHasNoErrors();

        $return = SalesReturn::query()->where('number', 'RET-WEB-1')->firstOrFail();
        self::assertSame(SalesReturnStatus::Draft, $return->status);
        $this->post('/sales/returns/'.$return->id.'/cancel')->assertSessionHasNoErrors();
        self::assertSame(SalesReturnStatus::Cancelled, $return->fresh()->status);
        self::assertSame(100.0, (float) $return->fresh()->amount);

        $this->post('/sales/returns/'.$return->id.'/confirm', ['account_id' => $this->account->id])
            ->assertSessionHasErrors('status');
    }

    public function test_sales_pages_require_permissions(): void
    {
        $user = User::factory()->create(['email' => 'sales-web-worker@corpms.demo']);
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'user_id' => $user->id,
            'employee_no' => 'S-WEB-2',
            'first_name' => 'Сотрудник',
            'last_name' => 'Без прав',
            'hired_at' => '2025-01-01',
            'status' => 'active',
        ]);
        EmployeeRole::create([
            'employee_id' => $employee->id,
            'role_id' => Role::query()->where('slug', 'employee')->value('id'),
        ]);

        $this->actingAs($user);
        $this->get('/sales/quotes')->assertForbidden();
        $this->get('/sales/orders')->assertForbidden();
        $this->post('/sales/orders', [
            'client_id' => $this->client->id,
            'warehouse_id' => $this->warehouse->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 100]],
        ])->assertForbidden();
    }
}
