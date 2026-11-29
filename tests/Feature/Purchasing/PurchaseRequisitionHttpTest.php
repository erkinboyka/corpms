<?php

declare(strict_types=1);

namespace Tests\Feature\Purchasing;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\FinInvoice;
use App\Models\FinPayment;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseQuote;
use App\Models\PurchaseRequisition;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Shared\Enums\PurchaseOrderStatus;
use App\Shared\Enums\PurchaseQuoteStatus;
use App\Shared\Enums\PurchaseRequisitionStatus;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PROC-02: заявка → competitive quotes → выбор → согласование → заказ.
 * Все проверки идут через HTTP-контракт (роуты добавляются интегратором).
 */
class PurchaseRequisitionHttpTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected User $adminUser;

    protected Employee $employee;

    protected Warehouse $warehouse;

    protected Product $product;

    protected Supplier $supplierA;

    protected Supplier $supplierB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);

        $this->company = Company::create(['name' => 'Procurement Co', 'code' => 'procurement']);
        $this->adminUser = User::factory()->create(['email' => 'procurement-admin@corpms.demo']);
        $this->employee = Employee::create([
            'company_id' => $this->company->id,
            'user_id' => $this->adminUser->id,
            'employee_no' => 'PR-1',
            'first_name' => 'Админ',
            'last_name' => 'Закупок',
        ]);
        EmployeeRole::create([
            'employee_id' => $this->employee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);

        $this->warehouse = Warehouse::create([
            'company_id' => $this->company->id,
            'code' => 'PR-MAIN',
            'name' => 'Основной склад',
            'is_active' => true,
        ]);
        $this->product = Product::create([
            'company_id' => $this->company->id,
            'sku' => 'PR-SKU-1',
            'name' => 'Бумага А4',
            'unit' => 'шт',
            'price' => 100,
            'is_active' => true,
        ]);
        $this->supplierA = Supplier::create([
            'company_id' => $this->company->id,
            'name' => 'ООО Первый',
            'is_active' => true,
        ]);
        $this->supplierB = Supplier::create([
            'company_id' => $this->company->id,
            'name' => 'ООО Второй',
            'is_active' => true,
        ]);

        $this->actingAs($this->adminUser);
    }

    /** @return array<string, mixed> */
    private function requisitionData(string $number, int $items = 2): array
    {
        $rows = [];
        for ($i = 0; $i < $items; $i++) {
            $rows[] = [
                'product_id' => $this->product->id,
                'name' => 'Позиция '.($i + 1),
                'quantity' => 10 + $i,
                'estimated_price' => 100,
            ];
        }

        return [
            'number' => $number,
            'title' => 'Закупка бумаги',
            'warehouse_id' => $this->warehouse->id,
            'needed_by_date' => now()->addDays(7)->toDateString(),
            'items' => $rows,
        ];
    }

    private function createRequisition(string $number): PurchaseRequisition
    {
        $this->post('/purchases/requisitions', $this->requisitionData($number))
            ->assertSessionHasNoErrors();

        return PurchaseRequisition::query()->where('number', $number)->firstOrFail();
    }

    private function addSubmittedQuote(PurchaseRequisition $requisition, Supplier $supplier, string $number): PurchaseQuote
    {
        $item = $requisition->items()->orderBy('id')->firstOrFail();

        $this->post('/purchases/requisitions/'.$requisition->id.'/quotes', [
            'supplier_id' => $supplier->id,
            'number' => $number,
            'lead_time_days' => 3,
            'payment_terms' => 'предоплата',
            'items' => [[
                'requisition_item_id' => $item->id,
                'quantity' => $item->quantity,
                'unit_price' => 90,
            ]],
        ])->assertSessionHasNoErrors();

        $quote = PurchaseQuote::query()->where('number', $number)->firstOrFail();
        $this->post('/purchases/quotes/'.$quote->id.'/submit')->assertSessionHasNoErrors();

        return $quote->fresh();
    }

    public function test_create_with_two_items_and_lifecycle(): void
    {
        $requisition = $this->createRequisition('PR-HTTP-1');

        $this->assertSame(2, $requisition->items()->count());
        $this->assertSame(PurchaseRequisitionStatus::Draft, $requisition->status);
        $this->assertSame(1, AuditLog::query()->where('action', 'purchase_requisition.created')->count());

        $this->post('/purchases/requisitions/'.$requisition->id.'/submit')->assertSessionHasNoErrors();
        $this->assertSame(PurchaseRequisitionStatus::Submitted, $requisition->fresh()->status);

        $first = $this->addSubmittedQuote($requisition, $this->supplierA, 'PQ-HTTP-1');
        $second = $this->addSubmittedQuote($requisition, $this->supplierB, 'PQ-HTTP-2');

        $this->assertSame(PurchaseQuoteStatus::Submitted, $first->status);
        $this->assertSame(PurchaseQuoteStatus::Submitted, $second->status);

        $this->post('/purchases/quotes/'.$first->id.'/select')->assertSessionHasNoErrors();
        $this->assertSame(PurchaseQuoteStatus::Selected, $first->fresh()->status);
        $this->assertSame(PurchaseQuoteStatus::Rejected, $second->fresh()->status);

        $this->post('/purchases/requisitions/'.$requisition->id.'/approve')->assertSessionHasNoErrors();
        $this->assertSame(PurchaseRequisitionStatus::Approved, $requisition->fresh()->status);

        // Повторное согласование идемпотентно: второго аудита нет.
        $this->post('/purchases/requisitions/'.$requisition->id.'/approve')->assertSessionHasNoErrors();
        $this->assertSame(1, AuditLog::query()->where('action', 'purchase_requisition.approved')->count());

        $this->get('/purchases/requisitions/'.$requisition->id)
            ->assertOk()
            ->assertSee('PR-HTTP-1')
            ->assertSee('ООО Первый');
    }

    public function test_reject_and_cancel(): void
    {
        $rejectable = $this->createRequisition('PR-HTTP-2');
        $this->post('/purchases/requisitions/'.$rejectable->id.'/submit')->assertSessionHasNoErrors();
        $this->post('/purchases/requisitions/'.$rejectable->id.'/reject', [
            'rejected_reason' => 'Бюджет не утверждён',
        ])->assertSessionHasNoErrors();

        $this->assertSame(PurchaseRequisitionStatus::Rejected, $rejectable->fresh()->status);
        $this->assertSame('Бюджет не утверждён', $rejectable->fresh()->rejected_reason);
        $this->assertSame(1, AuditLog::query()->where('action', 'purchase_requisition.rejected')->count());

        $cancellable = $this->createRequisition('PR-HTTP-3');
        $this->post('/purchases/requisitions/'.$cancellable->id.'/cancel')->assertSessionHasNoErrors();
        $this->assertSame(PurchaseRequisitionStatus::Cancelled, $cancellable->fresh()->status);
        $this->assertSame(1, AuditLog::query()->where('action', 'purchase_requisition.cancelled')->count());
    }

    public function test_foreign_tenant_requisition_is_forbidden(): void
    {
        $foreignCompany = Company::create(['name' => 'Foreign Co', 'code' => 'foreignproc']);

        $foreign = PurchaseRequisition::query()->create([
            'company_id' => $foreignCompany->id,
            'requester_employee_id' => $this->employee->id,
            'warehouse_id' => $this->warehouse->id,
            'number' => 'PR-FOREIGN',
            'title' => 'Чужая заявка',
            'status' => PurchaseRequisitionStatus::Draft,
        ]);

        $this->get('/purchases/requisitions/'.$foreign->id)->assertForbidden();
        $this->post('/purchases/requisitions/'.$foreign->id.'/submit')->assertForbidden();
    }

    public function test_convert_creates_single_draft_order_without_invoice_or_payment(): void
    {
        $requisition = $this->createRequisition('PR-HTTP-4');
        $this->post('/purchases/requisitions/'.$requisition->id.'/submit')->assertSessionHasNoErrors();

        $first = $this->addSubmittedQuote($requisition, $this->supplierA, 'PQ-HTTP-4A');
        $this->addSubmittedQuote($requisition, $this->supplierB, 'PQ-HTTP-4B');
        $this->post('/purchases/quotes/'.$first->id.'/select')->assertSessionHasNoErrors();
        $this->post('/purchases/requisitions/'.$requisition->id.'/approve')->assertSessionHasNoErrors();

        $this->post('/purchases/requisitions/'.$requisition->id.'/convert')->assertSessionHasNoErrors();

        $requisition->refresh();
        $this->assertSame(PurchaseRequisitionStatus::Converted, $requisition->status);
        $this->assertNotNull($requisition->converted_purchase_order_id);
        $this->assertSame(1, PurchaseOrder::query()->count());

        $order = PurchaseOrder::query()->firstOrFail();
        $this->assertSame(PurchaseOrderStatus::Draft, $order->status);
        $this->assertSame((int) $this->supplierA->id, (int) $order->supplier_id);
        $this->assertSame((int) $this->warehouse->id, (int) $order->warehouse_id);
        $this->assertSame(1, $order->items()->count());
        $this->assertSame((int) $this->product->id, (int) $order->items()->firstOrFail()->product_id);
        $this->assertSame(1, AuditLog::query()->where('action', 'purchase_requisition.converted')->count());
        $this->assertSame(0, FinInvoice::query()->count());
        $this->assertSame(0, FinPayment::query()->count());

        // Повторная конвертация возвращает тот же заказ и не создаёт новый.
        $this->post('/purchases/requisitions/'.$requisition->id.'/convert')->assertSessionHasNoErrors();
        $this->assertSame(1, PurchaseOrder::query()->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'purchase_requisition.converted')->count());
    }
}
