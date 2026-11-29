<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Domains\Finance\Services\FinanceService;
use App\Domains\Inventory\Services\InventoryService;
use App\Domains\Purchasing\Services\PurchaseInvoiceService;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\FinAccount;
use App\Models\FinCategory;
use App\Models\FinInvoice;
use App\Models\FinPayment;
use App\Models\FinTransaction;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Shared\Enums\FinInvoiceKind;
use App\Shared\Enums\FinInvoiceStatus;
use App\Shared\Enums\FinTransactionSource;
use App\Shared\Enums\PurchaseOrderStatus;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * PROC-01: заказ → счёт поставщика (fin_invoices) → оплата (fin_payments +
 * расход fin_transactions) → приём на склад. Легаси-таблицы обязательств в
 * активной цепочке не участвуют.
 */
class PurchaseObligationHttpTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected User $adminUser;

    protected Warehouse $warehouse;

    protected Product $product;

    protected Supplier $supplier;

    protected FinAccount $account;

    protected FinCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);

        $this->company = Company::create(['name' => 'Invoice Co', 'code' => 'invoiceco']);
        $this->adminUser = User::factory()->create(['email' => 'purch-inv-admin@corpms.demo']);
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'user_id' => $this->adminUser->id,
            'employee_no' => 'P-1',
            'first_name' => 'Админ',
            'last_name' => 'Закупок',
        ]);
        EmployeeRole::create([
            'employee_id' => $employee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);

        $this->warehouse = Warehouse::create([
            'company_id' => $this->company->id,
            'code' => 'MAIN',
            'name' => 'Основной склад',
            'is_active' => true,
        ]);
        $this->product = Product::create([
            'company_id' => $this->company->id,
            'sku' => 'SKU-PI',
            'name' => 'Бумага А4',
            'unit' => 'шт',
            'price' => 100,
            'is_active' => true,
        ]);
        $this->supplier = Supplier::create([
            'company_id' => $this->company->id,
            'name' => 'ООО Поставка',
            'is_active' => true,
        ]);
        $this->account = FinAccount::create([
            'company_id' => $this->company->id,
            'name' => 'Счёт TJS',
            'kind' => 'bank',
            'currency' => 'TJS',
            'opening_balance' => 10000,
            'is_active' => true,
        ]);
        $this->category = FinCategory::create([
            'company_id' => $this->company->id,
            'name' => 'Закупки',
            'direction' => 'expense',
            'is_active' => true,
        ]);

        $this->actingAs($this->adminUser);
    }

    /** @return array<string, mixed> */
    private function paymentData(string $reference, float $amount = 1500): array
    {
        return [
            'account_id' => $this->account->id,
            'category_id' => $this->category->id,
            'amount' => $amount,
            'paid_at' => now()->toDateString(),
            'method' => 'bank_transfer',
            'reference' => $reference,
        ];
    }

    private function createOrder(string $number): PurchaseOrder
    {
        $this->post('/purchases', [
            'number' => $number,
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 50, 'unit_price' => 90]],
        ])->assertSessionHasNoErrors();

        return PurchaseOrder::query()->where('number', $number)->firstOrFail();
    }

    /** Черновик не порождает счёт; размещение создаёт ровно один счёт поставщика. */
    public function test_order_creates_exactly_one_supplier_invoice(): void
    {
        $order = $this->createOrder('PO-INV-1');
        $this->assertSame(0, FinInvoice::query()->where('purchase_order_id', $order->id)->count());
        $this->assertNull($order->invoice);

        $this->post('/purchases/'.$order->id.'/order')->assertSessionHasNoErrors();

        $invoice = FinInvoice::query()->where('purchase_order_id', $order->id)->firstOrFail();
        $this->assertSame(4500.0, (float) $invoice->amount);
        $this->assertSame((int) $this->supplier->id, (int) $invoice->supplier_id);
        $this->assertSame(FinInvoiceKind::Invoice, $invoice->kind);
        $this->assertSame(FinInvoiceStatus::Issued, $invoice->status);
        $this->assertSame('purchase_invoice:'.$order->id, $invoice->business_key);
        $this->assertSame(1, FinInvoice::query()->where('purchase_order_id', $order->id)->count());
        $this->assertSame(0, FinInvoice::query()->where('sales_order_id', $order->id)->count());
        $this->assertSame(0, DB::table('purchase_obligations')->count());
        $this->assertSame(0, DB::table('purchase_obligation_payments')->count());

        $this->post('/purchases/'.$order->id.'/order')->assertSessionHasErrors('status');
        $this->assertSame(1, FinInvoice::query()->where('purchase_order_id', $order->id)->count());
    }

    /** Повторный ensureForOrder идемпотентен и не пишет второй аудит. */
    public function test_duplicate_ensure_is_idempotent(): void
    {
        $order = $this->createOrder('PO-INV-2');
        $this->post('/purchases/'.$order->id.'/order')->assertSessionHasNoErrors();

        $invoice = FinInvoice::query()->where('purchase_order_id', $order->id)->firstOrFail();
        $again = app(PurchaseInvoiceService::class)->ensureForOrder($order->fresh(), $this->adminUser);

        $this->assertSame($invoice->id, $again->id);
        $this->assertSame(1, FinInvoice::query()->where('purchase_order_id', $order->id)->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'purchase.invoice_created')->count());
    }

    /** Частичная/полная оплата: расход в журнале, статус счёта, защита от переплаты. */
    public function test_partial_and_full_payment_is_idempotent(): void
    {
        $order = $this->createOrder('PO-INV-3');
        $this->post('/purchases/'.$order->id.'/order')->assertSessionHasNoErrors();
        $invoice = FinInvoice::query()->where('purchase_order_id', $order->id)->firstOrFail();

        $this->post('/purchases/'.$order->id.'/obligation/payments', $this->paymentData('PAY-1'))
            ->assertSessionHasNoErrors();
        $this->assertSame(1500.0, (float) $invoice->fresh()->paidAmount());
        $this->assertSame(3000.0, $invoice->fresh()->remainingAmount());
        $this->assertSame(FinInvoiceStatus::Issued, $invoice->fresh()->status);
        $this->assertSame(1, FinPayment::query()->where('invoice_id', $invoice->id)->count());
        $this->assertSame(1, FinTransaction::query()
            ->where('source', FinTransactionSource::SupplierInvoicePayment->value)
            ->where('direction', 'expense')->count());
        $this->assertSame(8500.0, app(FinanceService::class)->balance($this->account->fresh()));
        $this->assertSame('purchase_invoice_payment:'.$invoice->id.':PAY-1',
            FinPayment::query()->firstOrFail()->business_key);

        // Тот же reference не создаёт платёж, транзакцию и аудит повторно.
        $this->post('/purchases/'.$order->id.'/obligation/payments', $this->paymentData('PAY-1'))
            ->assertSessionHasNoErrors();
        $this->assertSame(1, FinPayment::query()->where('invoice_id', $invoice->id)->count());
        $this->assertSame(1, FinTransaction::query()
            ->where('source', FinTransactionSource::SupplierInvoicePayment->value)->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'purchase.invoice_paid')->count());

        $this->post('/purchases/'.$order->id.'/obligation/payments', $this->paymentData('PAY-2', 9000))
            ->assertSessionHasErrors('amount');
        $this->assertSame(8500.0, app(FinanceService::class)->balance($this->account->fresh()));

        $this->post('/purchases/'.$order->id.'/obligation/payments', $this->paymentData('PAY-3', 3000))
            ->assertSessionHasNoErrors();
        $this->assertSame(FinInvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame(0.0, $invoice->fresh()->remainingAmount());
        $this->assertSame(2, FinPayment::query()->where('invoice_id', $invoice->id)->count());
        $this->assertSame(5500.0, app(FinanceService::class)->balance($this->account->fresh()));
    }

    /** Валюты, чужие счета/категории и отмена с оплатой не портят цепочку. */
    public function test_validation_and_tenant_isolation(): void
    {
        $order = $this->createOrder('PO-INV-4');
        $this->post('/purchases/'.$order->id.'/order')->assertSessionHasNoErrors();
        $invoice = FinInvoice::query()->where('purchase_order_id', $order->id)->firstOrFail();

        $rub = FinAccount::create([
            'company_id' => $this->company->id,
            'name' => 'Рублёвый счёт',
            'kind' => 'bank',
            'currency' => 'RUB',
            'opening_balance' => 1000,
            'is_active' => true,
        ]);
        $this->post('/purchases/'.$order->id.'/obligation/payments', [
            ...$this->paymentData('PAY-RUB'),
            'account_id' => $rub->id,
        ])->assertSessionHasErrors('account_id');

        $otherCompany = Company::create(['name' => 'Other', 'code' => 'otherinv']);
        $foreignAccount = FinAccount::create([
            'company_id' => $otherCompany->id,
            'name' => 'Чужой счёт',
            'kind' => 'bank',
            'currency' => 'TJS',
            'opening_balance' => 1000,
            'is_active' => true,
        ]);
        $this->post('/purchases/'.$order->id.'/obligation/payments', [
            ...$this->paymentData('PAY-FOREIGN'),
            'account_id' => $foreignAccount->id,
        ])->assertForbidden();

        $foreignCategory = FinCategory::create([
            'company_id' => $otherCompany->id,
            'name' => 'Чужая статья',
            'direction' => 'expense',
            'is_active' => true,
        ]);
        $this->post('/purchases/'.$order->id.'/obligation/payments', [
            ...$this->paymentData('PAY-FOREIGN-CAT'),
            'category_id' => $foreignCategory->id,
        ])->assertForbidden();

        $this->post('/purchases/'.$order->id.'/obligation/payments', $this->paymentData('PAY-OK', 1000))
            ->assertSessionHasNoErrors();
        $this->post('/purchases/'.$order->id.'/cancel')->assertSessionHasErrors('status');
        $this->assertSame(FinInvoiceStatus::Issued, $invoice->fresh()->status);
        $this->assertSame(PurchaseOrderStatus::Ordered, $order->fresh()->status);

        $foreignOrder = PurchaseOrder::query()->create([
            'company_id' => $otherCompany->id,
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'number' => 'PO-FOREIGN',
            'status' => PurchaseOrderStatus::Ordered,
            'total' => 100,
        ]);
        $this->post('/purchases/'.$foreignOrder->id.'/obligation/payments', $this->paymentData('PAY-X'))
            ->assertForbidden();
        $this->assertSame(0, FinInvoice::query()->where('purchase_order_id', $foreignOrder->id)->count());
    }

    /** Счёт без оплат отменяется вместе с заказом. */
    public function test_cancel_without_payments(): void
    {
        $order = $this->createOrder('PO-INV-5');
        $this->post('/purchases/'.$order->id.'/order')->assertSessionHasNoErrors();
        $invoice = FinInvoice::query()->where('purchase_order_id', $order->id)->firstOrFail();

        $this->post('/purchases/'.$order->id.'/cancel')->assertSessionHasNoErrors();
        $this->assertSame(FinInvoiceStatus::Cancelled, $invoice->fresh()->status);
        $this->assertSame(PurchaseOrderStatus::Cancelled, $order->fresh()->status);
        $this->assertSame(0, FinTransaction::query()->count());
    }

    /** Приём создаёт движения с бизнес-ключами; повторный приём безопасен. */
    public function test_receipt_has_business_keys_and_is_idempotent(): void
    {
        $second = Product::create([
            'company_id' => $this->company->id,
            'sku' => 'SKU-PI-2',
            'name' => 'Папка',
            'unit' => 'шт',
            'price' => 20,
            'is_active' => true,
        ]);
        $order = $this->createOrder('PO-INV-6');
        $order->items()->create(['product_id' => $second->id, 'quantity' => 10, 'unit_price' => 20]);
        app(InventoryService::class)->recalcTotal($order);
        $this->post('/purchases/'.$order->id.'/order')->assertSessionHasNoErrors();

        $this->post('/purchases/'.$order->id.'/receive')->assertSessionHasNoErrors();
        $this->assertSame(PurchaseOrderStatus::Received, $order->fresh()->status);
        $this->assertSame(50.0, app(InventoryService::class)->stock(
            $this->company->id,
            $this->warehouse->id,
            $this->product->id,
        ));
        $this->assertSame(10.0, app(InventoryService::class)->stock(
            $this->company->id,
            $this->warehouse->id,
            $second->id,
        ));

        $items = $order->items()->orderBy('id')->get();
        $this->assertSame(2, StockMovement::query()->where('company_id', $this->company->id)->count());
        foreach ($items as $item) {
            $movement = StockMovement::query()
                ->where('business_key', 'purchase_receive:'.$order->id.':'.$item->id)->firstOrFail();
            $this->assertSame('purchase_order', $movement->source_type);
            $this->assertSame((int) $order->id, (int) $movement->source_id);
            $this->assertSame('in', $movement->type->value);
        }

        $this->post('/purchases/'.$order->id.'/receive')->assertSessionHasErrors('status');
        $this->assertSame(2, StockMovement::query()->where('company_id', $this->company->id)->count());
        $this->assertSame(50.0, app(InventoryService::class)->stock(
            $this->company->id,
            $this->warehouse->id,
            $this->product->id,
        ));
        $this->assertSame(10.0, app(InventoryService::class)->stock(
            $this->company->id,
            $this->warehouse->id,
            $second->id,
        ));
    }

    /** Карточка заказа показывает связанный счёт и платежи. */
    public function test_show_displays_linked_invoice_and_payments(): void
    {
        $order = $this->createOrder('PO-INV-7');
        $this->post('/purchases/'.$order->id.'/order')->assertSessionHasNoErrors();
        $invoice = FinInvoice::query()->where('purchase_order_id', $order->id)->firstOrFail();

        $this->post('/purchases/'.$order->id.'/obligation/payments', $this->paymentData('PAY-SHOW', 1000))
            ->assertSessionHasNoErrors();

        $this->get('/purchases/'.$order->id)
            ->assertOk()
            ->assertSee($invoice->number)
            ->assertSee('PAY-SHOW')
            ->assertSee('Счёт поставщика');
    }
}
