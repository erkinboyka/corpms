<?php

declare(strict_types=1);

namespace Tests\Feature\Purchasing;

use App\Domains\Purchasing\Services\SupplierDebtService;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\FinAccount;
use App\Models\FinInvoice;
use App\Models\FinPayment;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Shared\Enums\FinInvoiceStatus;
use App\Shared\Enums\PurchaseOrderStatus;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PROC-02: отчёт по долгам поставщикам читает только открытые счета
 * текущей компании из fin_invoices (PROC-01).
 */
class SupplierDebtHttpTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected User $adminUser;

    protected Supplier $supplier;

    protected FinAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);

        $this->company = Company::create(['name' => 'Debt Co', 'code' => 'debtco']);
        $this->adminUser = User::factory()->create(['email' => 'debts-admin@corpms.demo']);
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'user_id' => $this->adminUser->id,
            'employee_no' => 'DBT-1',
            'first_name' => 'Админ',
            'last_name' => 'Долгов',
        ]);
        EmployeeRole::create([
            'employee_id' => $employee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);

        $this->supplier = Supplier::create([
            'company_id' => $this->company->id,
            'name' => 'ООО Должник',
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

        $this->actingAs($this->adminUser);
    }

    private function invoice(string $number, FinInvoiceStatus $status, string $amount, ?string $dueDate = null): FinInvoice
    {
        return FinInvoice::query()->create([
            'company_id' => $this->company->id,
            'supplier_id' => $this->supplier->id,
            'number' => $number,
            'kind' => 'invoice',
            'status' => $status,
            'issue_date' => now()->subDays(20)->toDateString(),
            'due_date' => $dueDate,
            'amount' => $amount,
            'counterparty_name' => $this->supplier->name,
        ]);
    }

    public function test_open_supplier_invoice_appears_with_remaining_and_overdue(): void
    {
        $warehouse = Warehouse::create([
            'company_id' => $this->company->id,
            'code' => 'DBT-MAIN',
            'name' => 'Склад',
            'is_active' => true,
        ]);
        $order = PurchaseOrder::query()->create([
            'company_id' => $this->company->id,
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $warehouse->id,
            'number' => 'PO-DBT-1',
            'status' => PurchaseOrderStatus::Draft,
            'total' => 500,
        ]);

        $invoice = $this->invoice('INV-DBT-1', FinInvoiceStatus::Issued, '500.00', now()->subDay()->toDateString());
        $invoice->purchase_order_id = $order->id;
        $invoice->save();

        FinPayment::query()->create([
            'company_id' => $this->company->id,
            'invoice_id' => $invoice->id,
            'account_id' => $this->account->id,
            'amount' => '125.50',
            'paid_at' => now()->toDateString(),
            'method' => 'bank_transfer',
            'reference' => 'PAY-DBT-1',
        ]);

        // Поддельная ссылка из чужой компании не должна уменьшать наш остаток.
        $foreignCompany = Company::create(['name' => 'Foreign Payment', 'code' => 'foreignpay']);
        $foreignAccount = FinAccount::query()->create([
            'company_id' => $foreignCompany->id,
            'name' => 'Чужой счёт',
            'kind' => 'bank',
            'currency' => 'TJS',
            'opening_balance' => 0,
            'is_active' => true,
        ]);
        FinPayment::query()->create([
            'company_id' => $foreignCompany->id,
            'invoice_id' => $invoice->id,
            'account_id' => $foreignAccount->id,
            'amount' => '1000.00',
            'paid_at' => now()->toDateString(),
            'method' => 'bank_transfer',
            'reference' => 'PAY-FOREIGN',
        ]);

        $summary = app(SupplierDebtService::class)->summary((int) $this->company->id);
        $this->assertCount(1, $summary);
        $row = $summary->first();
        $this->assertSame('374.50', $row->remaining);
        $this->assertTrue($row->overdue);
        $this->assertSame($this->supplier->name, $row->supplier_name);

        $this->get('/purchases/debts')
            ->assertOk()
            ->assertSee('INV-DBT-1')
            ->assertSee('ООО Должник')
            ->assertSee('PO-DBT-1')
            ->assertSee('374,50');
    }

    public function test_foreign_paid_and_cancelled_invoices_are_excluded(): void
    {
        $this->invoice('INV-DBT-OPEN', FinInvoiceStatus::Issued, '100.00');
        $this->invoice('INV-DBT-PAID', FinInvoiceStatus::Paid, '200.00');
        $this->invoice('INV-DBT-CANCELLED', FinInvoiceStatus::Cancelled, '300.00');
        $this->invoice('INV-DBT-DRAFT', FinInvoiceStatus::Draft, '400.00');

        $foreignCompany = Company::create(['name' => 'Foreign Debt', 'code' => 'foreigndebt']);
        $foreignSupplier = Supplier::create([
            'company_id' => $foreignCompany->id,
            'name' => 'Чужой поставщик',
            'is_active' => true,
        ]);
        FinInvoice::query()->create([
            'company_id' => $foreignCompany->id,
            'supplier_id' => $foreignSupplier->id,
            'number' => 'INV-DBT-FOREIGN',
            'kind' => 'invoice',
            'status' => FinInvoiceStatus::Issued,
            'issue_date' => now()->toDateString(),
            'amount' => '999.00',
        ]);

        $summary = app(SupplierDebtService::class)->summary((int) $this->company->id);
        $this->assertCount(1, $summary);
        $this->assertSame('INV-DBT-OPEN', $summary->first()->number);

        $this->get('/purchases/debts')
            ->assertOk()
            ->assertSee('INV-DBT-OPEN')
            ->assertDontSee('INV-DBT-FOREIGN')
            ->assertDontSee('INV-DBT-PAID')
            ->assertDontSee('INV-DBT-CANCELLED');
    }
}
