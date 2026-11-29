<?php

declare(strict_types=1);

namespace Tests\Feature\Purchasing;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\Product;
use App\Models\PurchaseQuote;
use App\Models\PurchaseRequisition;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Shared\Enums\PurchaseQuoteStatus;
use App\Shared\Enums\PurchaseRequisitionStatus;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PROC-02: competitive quotes —validaция tenant-ссылок, сумма в копейках,
 * детерминированный выбор победителя.
 */
class PurchaseQuoteHttpTest extends TestCase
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

        $this->company = Company::create(['name' => 'Quote Co', 'code' => 'quoteco']);
        $this->adminUser = User::factory()->create(['email' => 'quotes-admin@corpms.demo']);
        $this->employee = Employee::create([
            'company_id' => $this->company->id,
            'user_id' => $this->adminUser->id,
            'employee_no' => 'PQ-1',
            'first_name' => 'Админ',
            'last_name' => 'Котировок',
        ]);
        EmployeeRole::create([
            'employee_id' => $this->employee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);

        $this->warehouse = Warehouse::create([
            'company_id' => $this->company->id,
            'code' => 'PQ-MAIN',
            'name' => 'Склад',
            'is_active' => true,
        ]);
        $this->product = Product::create([
            'company_id' => $this->company->id,
            'sku' => 'PQ-SKU',
            'name' => 'Картридж',
            'unit' => 'шт',
            'price' => 100,
            'is_active' => true,
        ]);
        $this->supplierA = Supplier::create([
            'company_id' => $this->company->id,
            'name' => 'Поставщик A',
            'is_active' => true,
        ]);
        $this->supplierB = Supplier::create([
            'company_id' => $this->company->id,
            'name' => 'Поставщик B',
            'is_active' => true,
        ]);

        $this->actingAs($this->adminUser);
    }

    private function createRequisition(string $number, bool $submit = true): PurchaseRequisition
    {
        $this->post('/purchases/requisitions', [
            'number' => $number,
            'title' => 'Закупка картриджей',
            'warehouse_id' => $this->warehouse->id,
            'items' => [[
                'product_id' => $this->product->id,
                'name' => 'Картридж',
                'quantity' => 10,
                'estimated_price' => 100,
            ]],
        ])->assertSessionHasNoErrors();

        $requisition = PurchaseRequisition::query()->where('number', $number)->firstOrFail();
        if ($submit) {
            $this->post('/purchases/requisitions/'.$requisition->id.'/submit')->assertSessionHasNoErrors();
        }

        return $requisition->fresh();
    }

    public function test_quote_total_is_calculated_in_integer_cents(): void
    {
        $requisition = $this->createRequisition('PQ-HTTP-TOTAL');
        $item = $requisition->items()->firstOrFail();

        $this->post('/purchases/requisitions/'.$requisition->id.'/quotes', [
            'supplier_id' => $this->supplierA->id,
            'number' => 'PQ-HTTP-CENTS',
            'items' => [
                [
                    'requisition_item_id' => $item->id,
                    'quantity' => 1.5,
                    'unit_price' => 10.01,
                ],
                [
                    'requisition_item_id' => $item->id,
                    'product_id' => $this->product->id,
                    'name' => 'Доп. позиция',
                    'quantity' => 2,
                    'unit_price' => 3.33,
                ],
            ],
        ])->assertSessionHasNoErrors();

        $quote = PurchaseQuote::query()->where('number', 'PQ-HTTP-CENTS')->firstOrFail();
        $this->assertSame('21.68', (string) $quote->total);
        $this->assertSame('15.02', (string) $quote->items()->orderBy('id')->firstOrFail()->line_total);
        $this->assertSame('6.66', (string) $quote->items()->orderByDesc('id')->firstOrFail()->line_total);
        $this->assertSame(PurchaseQuoteStatus::Draft, $quote->status);
    }

    public function test_foreign_supplier_and_product_are_rejected(): void
    {
        $requisition = $this->createRequisition('PQ-HTTP-TENANT');
        $foreignCompany = Company::create(['name' => 'Foreign', 'code' => 'foreignquote']);
        $foreignSupplier = Supplier::create([
            'company_id' => $foreignCompany->id,
            'name' => 'Чужой поставщик',
            'is_active' => true,
        ]);
        $foreignProduct = Product::create([
            'company_id' => $foreignCompany->id,
            'sku' => 'FOREIGN-SKU',
            'name' => 'Чужой товар',
            'price' => 10,
            'is_active' => true,
        ]);
        $item = $requisition->items()->firstOrFail();

        $this->post('/purchases/requisitions/'.$requisition->id.'/quotes', [
            'supplier_id' => $foreignSupplier->id,
            'number' => 'PQ-HTTP-FOREIGN-SUPPLIER',
            'items' => [[
                'requisition_item_id' => $item->id,
                'quantity' => 1,
                'unit_price' => 1,
            ]],
        ])->assertForbidden();

        $this->post('/purchases/requisitions/'.$requisition->id.'/quotes', [
            'supplier_id' => $this->supplierA->id,
            'number' => 'PQ-HTTP-FOREIGN-PRODUCT',
            'items' => [[
                'product_id' => $foreignProduct->id,
                'name' => 'Чужой товар',
                'quantity' => 1,
                'unit_price' => 1,
            ]],
        ])->assertForbidden();

        $this->assertSame(0, PurchaseQuote::query()->count());

        $foreignRequisition = PurchaseRequisition::query()->create([
            'company_id' => $foreignCompany->id,
            'requester_employee_id' => $this->employee->id,
            'warehouse_id' => $this->warehouse->id,
            'number' => 'PQ-HTTP-FOREIGN-REQ',
            'title' => 'Чужая заявка',
            'status' => PurchaseRequisitionStatus::Draft,
        ]);
        $this->post('/purchases/requisitions/'.$foreignRequisition->id.'/quotes', [
            'supplier_id' => $this->supplierA->id,
            'number' => 'PQ-HTTP-X',
            'items' => [[
                'requisition_item_id' => $item->id,
                'quantity' => 1,
                'unit_price' => 1,
            ]],
        ])->assertForbidden();
    }

    public function test_select_winner_rejects_others(): void
    {
        $requisition = $this->createRequisition('PQ-HTTP-SELECT');
        $item = $requisition->items()->firstOrFail();

        $first = $this->addQuote($requisition, $this->supplierA, 'PQ-HTTP-SEL-1', $item->id);
        $second = $this->addQuote($requisition, $this->supplierB, 'PQ-HTTP-SEL-2', $item->id);

        $this->post('/purchases/quotes/'.$second->id.'/select')->assertSessionHasNoErrors();

        $this->assertSame(PurchaseQuoteStatus::Selected, $second->fresh()->status);
        $this->assertSame(PurchaseQuoteStatus::Rejected, $first->fresh()->status);
        $this->assertNotNull($second->fresh()->selected_at);
        $this->assertSame((int) $this->adminUser->id, (int) $second->fresh()->selected_by_user_id);
    }

    public function test_cannot_select_for_non_submitted_requisition(): void
    {
        $requisition = $this->createRequisition('PQ-HTTP-DRAFT', false);
        $item = $requisition->items()->firstOrFail();
        $quote = $this->addQuote($requisition, $this->supplierA, 'PQ-HTTP-DRAFT-Q', $item->id);

        $this->post('/purchases/quotes/'.$quote->id.'/select')->assertSessionHasErrors('status');
        $this->assertSame(PurchaseQuoteStatus::Submitted, $quote->fresh()->status);
    }

    private function addQuote(PurchaseRequisition $requisition, Supplier $supplier, string $number, int $requisitionItemId): PurchaseQuote
    {
        $this->post('/purchases/requisitions/'.$requisition->id.'/quotes', [
            'supplier_id' => $supplier->id,
            'number' => $number,
            'items' => [[
                'requisition_item_id' => $requisitionItemId,
                'quantity' => 5,
                'unit_price' => 95,
            ]],
        ])->assertSessionHasNoErrors();

        $quote = PurchaseQuote::query()->where('number', $number)->firstOrFail();
        $this->post('/purchases/quotes/'.$quote->id.'/submit')->assertSessionHasNoErrors();

        return $quote->fresh();
    }
}
