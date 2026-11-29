<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Domains\Finance\Services\CashFlowForecastService;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\FinAccount;
use App\Models\FinInvoice;
use App\Models\FinPayment;
use App\Models\FinTransaction;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Shared\Enums\FinInvoiceStatus;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * FIN-03: прогноз по месяцам и валютам; legacy-документы остаются без валюты.
 */
class CashFlowForecastTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        config()->set('cache.default', 'array');
        config()->set('fx.enabled', false);
        Http::fake();

        $this->company = Company::create([
            'name' => 'Cash Flow Co', 'code' => 'cashflowco', 'base_currency' => 'TJS',
        ]);
        $this->adminUser = User::factory()->create(['email' => 'cashflow-admin@corpms.demo']);
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'user_id' => $this->adminUser->id,
            'employee_no' => 'C-1',
            'first_name' => 'Админ',
            'last_name' => 'Потоков',
            'hired_at' => '2025-01-01',
            'status' => 'active',
        ]);
        EmployeeRole::create([
            'employee_id' => $employee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);

        $this->actingAs($this->adminUser);
    }

    private function account(string $currency, string $name, string $opening = '0'): FinAccount
    {
        return FinAccount::create([
            'company_id' => $this->company->id,
            'name' => $name,
            'kind' => 'bank',
            'currency' => $currency,
            'opening_balance' => $opening,
        ]);
    }

    private function flow(FinAccount $account, string $direction, string $amount, string $date): FinTransaction
    {
        return FinTransaction::create([
            'company_id' => $this->company->id,
            'account_id' => $account->id,
            'direction' => $direction,
            'amount' => $amount,
            'occurred_at' => $date,
            'source' => 'manual',
        ]);
    }

    private function forecast(?string $from = '2026-11-01', int $months = 2): array
    {
        return app(CashFlowForecastService::class)->forecast((int) $this->company->id, $from, $months);
    }

    public function test_deterministic_month_buckets_and_zero_activity_accounts(): void
    {
        $tjs = $this->account('TJS', 'Сомони', '100.00');
        $this->flow($tjs, 'expense', '20.00', '2026-10-31');
        $this->flow($tjs, 'income', '50.00', '2026-11-05');
        $this->flow($tjs, 'expense', '10.00', '2026-11-20');
        $this->flow($tjs, 'income', '30.00', '2026-12-02');

        $forecast = $this->forecast();

        self::assertSame(['2026-11', '2026-12'], array_keys($forecast['months']));
        self::assertSame([
            'opening' => 80.0, 'income' => 50.0, 'expense' => 10.0, 'net' => 40.0, 'closing' => 120.0,
        ], $forecast['months']['2026-11']['by_currency']['TJS']);
        self::assertSame([
            'opening' => 120.0, 'income' => 30.0, 'expense' => 0.0, 'net' => 30.0, 'closing' => 150.0,
        ], $forecast['months']['2026-12']['by_currency']['TJS']);
        self::assertSame(150.0, $forecast['months']['2026-12']['base_currency_totals']['closing']);
        Http::assertNothingSent();
    }

    public function test_mixed_currencies_are_separate_and_missing_disabled_fx_gives_null_totals(): void
    {
        $tjs = $this->account('TJS', 'Сомони', '100.00');
        $usd = $this->account('USD', 'Доллар', '10.00');
        $this->flow($tjs, 'income', '5.00', '2026-11-03');
        $this->flow($usd, 'income', '5.00', '2026-11-04');

        $forecast = $this->forecast('2026-11', 1);

        self::assertSame(['TJS', 'USD'], $forecast['currencies']);
        self::assertSame(['TJS', 'USD'], array_keys($forecast['months']['2026-11']['by_currency']));
        self::assertSame(15.0, $forecast['months']['2026-11']['by_currency']['USD']['closing']);
        self::assertSame(105.0, $forecast['months']['2026-11']['by_currency']['TJS']['closing']);
        self::assertNull($forecast['months']['2026-11']['base_currency_totals']);
        Http::assertNothingSent();
    }

    public function test_legacy_invoice_totals_have_no_currency_and_are_not_merged(): void
    {
        $tjs = $this->account('TJS', 'Сомони', '0.00');
        $receivable = FinInvoice::create([
            'company_id' => $this->company->id,
            'number' => 'INV-FC-1',
            'kind' => 'invoice',
            'status' => FinInvoiceStatus::Issued->value,
            'issue_date' => '2026-11-01',
            'due_date' => '2026-11-15',
            'amount' => '200.00',
        ]);
        FinPayment::create([
            'company_id' => $this->company->id,
            'invoice_id' => $receivable->id,
            'account_id' => $tjs->id,
            'amount' => '50.00',
            'paid_at' => '2026-11-15',
            'method' => 'bank_transfer',
        ]);

        // Платёж другой компании с ссылкой на наш счёт не должен менять остаток.
        $foreignCompany = Company::create(['name' => 'Foreign Legacy', 'code' => 'foreignlegacy']);
        $foreignAccount = FinAccount::create([
            'company_id' => $foreignCompany->id,
            'name' => 'Чужой счёт',
            'kind' => 'bank',
            'currency' => 'TJS',
            'opening_balance' => '0.00',
        ]);
        FinPayment::create([
            'company_id' => $foreignCompany->id,
            'invoice_id' => $receivable->id,
            'account_id' => $foreignAccount->id,
            'amount' => '1000.00',
            'paid_at' => '2026-11-15',
            'method' => 'bank_transfer',
        ]);

        $supplier = Supplier::create(['company_id' => $this->company->id, 'name' => 'Поставщик']);
        FinInvoice::create([
            'company_id' => $this->company->id,
            'supplier_id' => $supplier->id,
            'number' => 'INV-FC-2',
            'kind' => 'invoice',
            'status' => FinInvoiceStatus::Issued->value,
            'issue_date' => '2026-11-01',
            'due_date' => '2026-11-20',
            'amount' => '90.00',
        ]);

        $forecast = $this->forecast('2026-11-01', 1);
        $legacy = $forecast['legacy_documents']['2026-11'];

        self::assertSame(150.0, $legacy['receipts']);
        self::assertSame(90.0, $legacy['payments']);
        self::assertNull($legacy['currency']);
        self::assertNull($legacy['converted']);
        self::assertSame($legacy, $forecast['months']['2026-11']['legacy_documents']);
        self::assertSame(0.0, $forecast['months']['2026-11']['by_currency']['TJS']['income']);
        self::assertSame(0.0, $forecast['months']['2026-11']['by_currency']['TJS']['expense']);
    }

    public function test_foreign_company_transactions_are_excluded(): void
    {
        $own = $this->account('TJS', 'Сомони', '100.00');
        $this->flow($own, 'income', '10.00', '2026-11-05');

        $other = Company::create(['name' => 'Other Flow', 'code' => 'otherflow', 'base_currency' => 'TJS']);
        $foreignAccount = FinAccount::create([
            'company_id' => $other->id,
            'name' => 'Чужой счёт',
            'kind' => 'bank',
            'currency' => 'TJS',
            'opening_balance' => '1000.00',
        ]);
        FinTransaction::create([
            'company_id' => $other->id,
            'account_id' => $foreignAccount->id,
            'direction' => 'income',
            'amount' => '999.00',
            'occurred_at' => '2026-11-06',
            'source' => 'manual',
        ]);

        $forecast = $this->forecast('2026-11-01', 1);
        $values = $forecast['months']['2026-11']['by_currency']['TJS'];

        self::assertSame(100.0, $values['opening']);
        self::assertSame(10.0, $values['income']);
        self::assertSame(110.0, $values['closing']);
        self::assertSame(110.0, $forecast['months']['2026-11']['base_currency_totals']['closing']);
    }

    public function test_http_page_is_available_to_finance_view_holder(): void
    {
        $this->account('TJS', 'Сомони', '100.00');

        $this->get('/finance/cash-flow?from=2026-11-01&months=2')
            ->assertOk()
            ->assertSee('Прогноз денежного потока')
            ->assertSee('Ограничения');
    }
}
