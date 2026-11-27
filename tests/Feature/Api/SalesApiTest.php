<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Domains\Inventory\Services\InventoryService;
use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CrmClient;
use App\Models\CrmDeal;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\FinAccount;
use App\Models\FinCategory;
use App\Models\FinInvoice;
use App\Models\FinPayment;
use App\Models\FinTransaction;
use App\Models\Product;
use App\Models\Role;
use App\Models\SalesOrder;
use App\Models\SalesQuote;
use App\Models\SalesReturn;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Shared\Enums\CrmDealStage;
use App\Shared\Enums\FinTransactionSource;
use App\Shared\Enums\SalesOrderStatus;
use App\Shared\Enums\SalesQuoteStatus;
use App\Shared\Enums\SalesReturnStatus;
use App\Shared\Enums\StockMovementType;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Sales loop в публичном API: полная цепочка, идемпотентность, изоляция и деньги. */
final class SalesApiTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Company $foreign;

    private User $admin;

    private Employee $me;

    private CrmClient $client;

    private CrmDeal $deal;

    private Warehouse $warehouse;

    private Product $product;

    private FinAccount $account;

    private FinCategory $income;

    private FinCategory $expense;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);

        $this->company = Company::create(['name' => 'Sales API Co', 'code' => 'salesapico']);
        $this->foreign = Company::create(['name' => 'Sales Foreign Co', 'code' => 'salesforeignco']);

        $this->admin = User::factory()->create(['email' => 'sales-api-admin@corpms.demo']);
        $this->me = Employee::create([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'employee_no' => 'S-API-1',
            'first_name' => 'Админ',
            'last_name' => 'Продаж',
            'hired_at' => '2025-01-01',
            'status' => 'active',
        ]);
        EmployeeRole::create([
            'employee_id' => $this->me->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);

        $this->client = CrmClient::create([
            'company_id' => $this->company->id,
            'name' => 'ООО Покупатель',
            'kind' => 'company',
            'status' => 'active',
        ]);
        $this->deal = CrmDeal::create([
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'title' => 'Поставка',
            'amount' => 220,
            'stage' => CrmDealStage::New,
        ]);
        $this->warehouse = Warehouse::create([
            'company_id' => $this->company->id,
            'code' => 'MAIN',
            'name' => 'Основной склад',
            'is_active' => true,
        ]);
        $this->product = Product::create([
            'company_id' => $this->company->id,
            'sku' => 'SALE-API-1',
            'name' => 'Товар для продажи',
            'unit' => 'шт',
            'price' => 100,
            'is_active' => true,
        ]);
        $this->account = FinAccount::create([
            'company_id' => $this->company->id,
            'name' => 'Расчётный счёт TJS',
            'kind' => 'bank',
            'currency' => 'TJS',
            'opening_balance' => 1000,
            'is_active' => true,
        ]);
        $this->income = FinCategory::create([
            'company_id' => $this->company->id,
            'name' => 'Выручка',
            'direction' => 'income',
            'is_active' => true,
        ]);
        $this->expense = FinCategory::create([
            'company_id' => $this->company->id,
            'name' => 'Возвраты',
            'direction' => 'expense',
            'is_active' => true,
        ]);

        $this->actingAs($this->admin);
        $this->token = $this->issueToken(['sales.view', 'sales.manage']);
    }

    /** @param list<string> $abilities */
    private function issueToken(array $abilities): string
    {
        return (string) $this->postJson('/api/v1/tokens', [
            'name' => 'sales api test',
            'abilities' => $abilities,
        ], ['Idempotency-Key' => 'sales-token-'.Str::random(12)])->assertCreated()->json('token');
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

    private function key(string $prefix = 'sales'): string
    {
        return $prefix.'-'.Str::random(14);
    }

    /** @return array<string, mixed> */
    private function quotePayload(): array
    {
        return [
            'client_id' => $this->client->id,
            'deal_id' => $this->deal->id,
            'issue_date' => now()->toDateString(),
            'items' => [[
                'product_id' => $this->product->id,
                'quantity' => 2,
                'unit_price' => 100,
                'tax_rate' => 10,
            ]],
        ];
    }

    public function test_full_chain_quote_order_invoice_ship_payment_and_returns(): void
    {
        $quoteResponse = $this->api('POST', '/api/v1/sales/quotes', $this->quotePayload(), $this->key('quote'))
            ->assertCreated()
            ->assertJsonPath('data.currency', 'TJS')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.subtotal', 200)
            ->assertJsonPath('data.tax_amount', 20)
            ->assertJsonPath('data.total', 220);
        $quoteId = (int) $quoteResponse->json('data.id');
        self::assertSame(SalesQuoteStatus::Draft, SalesQuote::findOrFail($quoteId)->status);

        $this->api('GET', '/api/v1/sales/quotes')->assertOk()
            ->assertJsonPath('data.0.id', $quoteId)
            ->assertJsonPath('meta.total', 1);
        $this->api('GET', '/api/v1/sales/quotes/'.$quoteId)->assertOk()
            ->assertJsonPath('data.items.0.product_id', $this->product->id);

        $this->api('POST', '/api/v1/sales/quotes/'.$quoteId.'/send', [], $this->key('send'))->assertOk()
            ->assertJsonPath('data.status', 'sent');
        $this->api('POST', '/api/v1/sales/quotes/'.$quoteId.'/accept', [], $this->key('accept'))->assertOk()
            ->assertJsonPath('data.status', 'accepted');

        $convertKey = $this->key('convert');
        $orderResponse = $this->api('POST', '/api/v1/sales/quotes/'.$quoteId.'/convert', [
            'warehouse_id' => $this->warehouse->id,
        ], $convertKey)->assertCreated()->assertJsonPath('data.status', 'draft');
        $orderId = (int) $orderResponse->json('data.id');

        // Повтор с тем же Idempotency-Key возвращает тот же заказ.
        $this->api('POST', '/api/v1/sales/quotes/'.$quoteId.'/convert', [
            'warehouse_id' => $this->warehouse->id,
        ], $convertKey)->assertCreated()->assertJsonPath('data.id', $orderId);
        self::assertSame(1, SalesOrder::query()->where('quote_id', $quoteId)->count());
        self::assertSame(SalesQuoteStatus::Converted, SalesQuote::findOrFail($quoteId)->status);

        $this->api('POST', '/api/v1/sales/orders/'.$orderId.'/confirm', [], $this->key('confirm'))->assertOk()
            ->assertJsonPath('data.status', 'confirmed');
        $this->api('POST', '/api/v1/sales/orders/'.$orderId.'/confirm', [], $this->key('confirm-again'))
            ->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');

        $invoiceResponse = $this->api('POST', '/api/v1/sales/orders/'.$orderId.'/invoice', [], $this->key('invoice'))
            ->assertCreated()->assertJsonPath('data.amount', 220)->assertJsonPath('data.tax_amount', 20);
        $invoiceId = (int) $invoiceResponse->json('data.id');
        self::assertSame($invoiceId, (int) FinInvoice::query()->where('sales_order_id', $orderId)->value('id'));

        app(InventoryService::class)->move([
            'type' => StockMovementType::In,
            'company_id' => $this->company->id,
            'warehouse_id' => $this->warehouse->id,
            'product_id' => $this->product->id,
            'quantity' => 2,
            'unit_price' => 100,
            'reference' => 'STOCK-API-1',
            'created_by' => $this->admin->id,
        ]);
        $this->api('POST', '/api/v1/sales/orders/'.$orderId.'/ship', [], $this->key('ship'))->assertOk()
            ->assertJsonPath('data.status', 'shipped')
            ->assertJsonPath('data.items.0.shipped_quantity', 2);
        self::assertSame(0.0, app(InventoryService::class)->stock($this->company->id, $this->warehouse->id, $this->product->id));
        self::assertSame(1, StockMovement::query()->where('business_key', 'sale_ship:'.$orderId.':'.SalesOrder::findOrFail($orderId)->items()->value('id'))->count());

        $shipAudits = AuditLog::query()->where('action', 'sales.order_shipped')->count();
        $shipNotifications = AppNotification::query()->where('type', 'sales.order_shipped')->count();
        $this->api('POST', '/api/v1/sales/orders/'.$orderId.'/ship', [], $this->key('ship-again'))->assertOk();
        self::assertSame($shipAudits, AuditLog::query()->where('action', 'sales.order_shipped')->count());
        self::assertSame($shipNotifications, AppNotification::query()->where('type', 'sales.order_shipped')->count());

        $payment = [
            'account_id' => $this->account->id,
            'category_id' => $this->income->id,
            'amount' => 220,
            'paid_at' => now()->toDateString(),
            'method' => 'bank_transfer',
            'reference' => 'PAY-API-1',
        ];
        $paymentResponse = $this->api('POST', '/api/v1/sales/orders/'.$orderId.'/payments', $payment, $this->key('pay'))
            ->assertCreated()->assertJsonPath('data.amount', 220);
        $paymentId = (int) $paymentResponse->json('data.id');
        $this->api('POST', '/api/v1/sales/orders/'.$orderId.'/payments', $payment, $this->key('pay-again'))
            ->assertCreated()->assertJsonPath('data.id', $paymentId);
        self::assertSame(1, FinPayment::query()->where('invoice_id', $invoiceId)->count());
        self::assertSame(SalesOrderStatus::Paid, SalesOrder::findOrFail($orderId)->status);
        self::assertSame(CrmDealStage::Won, $this->deal->fresh()->stage);

        $orderItemId = (int) SalesOrder::findOrFail($orderId)->items()->value('id');
        $returnPayload = [
            'number' => 'RET-API-1',
            'items' => [['order_item_id' => $orderItemId, 'quantity' => 1]],
        ];
        $returnId = (int) $this->api('POST', '/api/v1/sales/orders/'.$orderId.'/returns', $returnPayload, $this->key('return-1'))
            ->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');
        $this->api('POST', '/api/v1/sales/returns/'.$returnId.'/confirm', [
            'account_id' => $this->account->id,
            'category_id' => $this->expense->id,
        ], $this->key('return-confirm-1'))->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.amount', 100);
        self::assertSame(SalesOrderStatus::Paid, SalesOrder::findOrFail($orderId)->status);
        self::assertSame(1.0, app(InventoryService::class)->stock($this->company->id, $this->warehouse->id, $this->product->id));
        self::assertSame(1, FinTransaction::query()->where('source', FinTransactionSource::SaleRefund->value)->count());

        $returnId2 = (int) $this->api('POST', '/api/v1/sales/orders/'.$orderId.'/returns', [
            'number' => 'RET-API-2',
            'items' => [['order_item_id' => $orderItemId, 'quantity' => 1]],
        ], $this->key('return-2'))->assertCreated()->json('data.id');
        $this->api('POST', '/api/v1/sales/returns/'.$returnId2.'/confirm', [
            'account_id' => $this->account->id,
        ], $this->key('return-confirm-2'))->assertOk()->assertJsonPath('data.status', 'confirmed');
        self::assertSame(SalesReturnStatus::Confirmed, SalesReturn::findOrFail($returnId2)->status);
        self::assertSame(SalesOrderStatus::Returned, SalesOrder::findOrFail($orderId)->status);
        self::assertSame(2.0, app(InventoryService::class)->stock($this->company->id, $this->warehouse->id, $this->product->id));

        $this->api('GET', '/api/v1/sales/returns')->assertOk()->assertJsonPath('meta.total', 2);
        $this->api('GET', '/api/v1/sales/returns/'.$returnId)->assertOk()->assertJsonPath('data.number', 'RET-API-1');

        foreach ([
            'sales.quote_created', 'sales.quote_status_changed', 'sales.quote_converted',
            'sales.order_created', 'sales.order_confirmed', 'sales.order_invoiced',
            'sales.order_shipped', 'sales.payment_received', 'sales.return_created',
            'sales.return_confirmed',
        ] as $action) {
            self::assertTrue(AuditLog::query()->where('company_id', $this->company->id)->where('action', $action)->exists(), 'Нет аудита '.$action);
        }
        foreach (['sales.order_created', 'sales.invoice_created', 'sales.order_shipped', 'sales.payment_received', 'sales.return_confirmed'] as $type) {
            self::assertTrue(AppNotification::query()->where('recipient_id', $this->me->id)->where('type', $type)->exists(), 'Нет уведомления '.$type);
        }
    }

    public function test_negative_stock_currency_mismatch_abilities_and_tenant_scope(): void
    {
        $orderId = (int) $this->api('POST', '/api/v1/sales/orders', [
            'client_id' => $this->client->id,
            'warehouse_id' => $this->warehouse->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 5, 'unit_price' => 100]],
        ], $this->key('order-negative-2'))->assertCreated()->json('data.id');

        $this->api('POST', '/api/v1/sales/orders/'.$orderId.'/confirm', [], $this->key('confirm-negative'))->assertOk();
        $this->api('POST', '/api/v1/sales/orders/'.$orderId.'/invoice', [], $this->key('invoice-negative'))->assertCreated();
        $this->api('POST', '/api/v1/sales/orders/'.$orderId.'/ship', [], $this->key('ship-negative'))
            ->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
        self::assertSame(0, StockMovement::query()->where('source_type', 'sales_order')->count());
        self::assertSame(SalesOrderStatus::Invoiced, SalesOrder::findOrFail($orderId)->status);

        // Не хватает остатка: пополняем склад и повторяем отгрузку.
        app(InventoryService::class)->move([
            'type' => StockMovementType::In,
            'company_id' => $this->company->id,
            'warehouse_id' => $this->warehouse->id,
            'product_id' => $this->product->id,
            'quantity' => 5,
            'unit_price' => 100,
        ]);
        $this->api('POST', '/api/v1/sales/orders/'.$orderId.'/ship', [], $this->key('ship-retry'))->assertOk();

        $rub = FinAccount::create([
            'company_id' => $this->company->id,
            'name' => 'Рублёвый счёт',
            'kind' => 'bank',
            'currency' => 'RUB',
            'opening_balance' => 1000,
            'is_active' => true,
        ]);
        $this->api('POST', '/api/v1/sales/orders/'.$orderId.'/payments', [
            'account_id' => $rub->id,
            'amount' => 500,
            'paid_at' => now()->toDateString(),
            'method' => 'cash',
            'reference' => 'PAY-RUB',
        ], $this->key('pay-rub'))->assertUnprocessable()->assertJsonPath('error.errors.account_id.0', fn (mixed $v): bool => is_string($v));

        $foreignClient = CrmClient::create([
            'company_id' => $this->foreign->id,
            'name' => 'Чужой клиент',
            'kind' => 'company',
            'status' => 'active',
        ]);
        $this->api('POST', '/api/v1/sales/quotes', [
            'client_id' => $foreignClient->id,
            'issue_date' => now()->toDateString(),
            'items' => [['name' => 'Позиция', 'quantity' => 1, 'unit_price' => 10]],
        ], $this->key('foreign-client'))->assertForbidden();

        $foreignOrder = SalesOrder::create([
            'company_id' => $this->foreign->id,
            'client_id' => $foreignClient->id,
            'number' => 'SO-FOREIGN-1',
            'order_date' => now()->toDateString(),
            'total' => 100,
        ]);
        $this->api('GET', '/api/v1/sales/orders/'.$foreignOrder->id)->assertNotFound();
        $this->api('GET', '/api/v1/sales/orders')->assertOk()->assertJsonMissing(['number' => 'SO-FOREIGN-1']);

        $readToken = $this->issueToken(['sales.view']);
        $this->api('GET', '/api/v1/sales/quotes', token: $readToken)->assertOk();
        $this->api('POST', '/api/v1/sales/quotes', $this->quotePayload(), $this->key('read-only'), $readToken)->assertForbidden();
    }

    public function test_openapi_exposes_sales_paths_and_abilities(): void
    {
        $this->getJson('/api/v1/openapi.json')->assertOk()
            ->assertJsonPath('paths./api/v1/sales/quotes.post', fn (mixed $v): bool => is_array($v))
            ->assertJsonPath('paths./api/v1/sales/orders/{order}/payments.post', fn (mixed $v): bool => is_array($v))
            ->assertJsonPath('paths./api/v1/sales/returns/{return}/confirm.post', fn (mixed $v): bool => is_array($v))
            ->assertJsonPath('components.schemas.SalesRefundInput.required.0', 'account_id');

        self::assertContains('sales.view', \App\Domains\Integrations\Services\ApiTokenService::ABILITIES);
        self::assertContains('sales.manage', \App\Domains\Integrations\Services\ApiTokenService::ABILITIES);
    }
}
