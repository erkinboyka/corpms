<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Domains\Finance\Services\BankReconciliationService;
use App\Domains\Finance\Services\BankStatementImportService;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\FinAccount;
use App\Models\FinBankStatement;
use App\Models\FinBankStatementLine;
use App\Models\FinInvoice;
use App\Models\FinPayment;
use App\Models\FinTransaction;
use App\Models\Role;
use App\Models\User;
use App\Shared\Enums\FinBankMatchRule;
use App\Shared\Enums\FinBankStatementLineStatus;
use App\Shared\Enums\FinBankStatementStatus;
use App\Shared\Enums\FinInvoiceStatus;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * FIN-03: импорт выписки, детерминированная сверка и межтенантная изоляция.
 */
class BankStatementReconciliationTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected User $adminUser;

    protected Employee $adminEmployee;

    protected FinAccount $account;

    protected int $invoiceNo = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        Storage::fake('local');

        $this->company = Company::create(['name' => 'Bank Co', 'code' => 'bankco']);
        $this->adminUser = User::factory()->create(['email' => 'bank-admin@corpms.demo']);
        $this->adminEmployee = $this->makeEmployee($this->company, 'B-1', 'Админ', 'Банков');
        EmployeeRole::create([
            'employee_id' => $this->adminEmployee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);
        $this->adminEmployee->update(['user_id' => $this->adminUser->id]);
        $this->adminEmployee->refresh();

        $this->account = FinAccount::create([
            'company_id' => $this->company->id,
            'name' => 'Расчётный счёт',
            'kind' => 'bank',
            'currency' => 'RUB',
            'opening_balance' => 1000,
            'is_active' => true,
        ]);

        $this->actingAs($this->adminUser);
    }

    protected function makeEmployee(Company $company, string $no, string $first, string $last): Employee
    {
        return Employee::create([
            'company_id' => $company->id,
            'user_id' => User::factory()->create()->id,
            'employee_no' => $no,
            'first_name' => $first,
            'last_name' => $last,
            'hired_at' => '2025-01-01',
            'status' => 'active',
        ]);
    }

    /** @param list<array<int, string>> $rows */
    private function csv(array $rows): string
    {
        $lines = ['date,amount,description,reference'];
        foreach ($rows as $row) {
            $lines[] = implode(',', array_map(static function (string $value): string {
                return '"'.str_replace('"', '""', $value).'"';
            }, $row));
        }

        return implode("\n", $lines);
    }

    private function file(string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('statement.csv', $content);
    }

    private function import(string $content): FinBankStatement
    {
        return app(BankStatementImportService::class)->import(
            (int) $this->company->id,
            $this->account,
            $this->file($content),
            $this->adminUser,
        );
    }

    private function payment(string $reference, string $amount, string $date, string $description, ?Company $company = null, ?FinAccount $account = null): FinPayment
    {
        $company ??= $this->company;
        $account ??= $this->account;
        $invoice = FinInvoice::create([
            'company_id' => $company->id,
            'number' => 'STMT-'.(++$this->invoiceNo),
            'kind' => 'invoice',
            'status' => FinInvoiceStatus::Issued->value,
            'issue_date' => $date,
            'due_date' => $date,
            'amount' => $amount,
        ]);
        $transaction = FinTransaction::create([
            'company_id' => $company->id,
            'account_id' => $account->id,
            'direction' => 'income',
            'amount' => $amount,
            'occurred_at' => $date,
            'description' => $description,
            'source' => 'manual',
        ]);

        return FinPayment::create([
            'company_id' => $company->id,
            'invoice_id' => $invoice->id,
            'account_id' => $account->id,
            'transaction_id' => $transaction->id,
            'amount' => $amount,
            'paid_at' => $date,
            'method' => 'bank_transfer',
            'reference' => $reference,
        ]);
    }

    public function test_import_and_exact_reference_match_do_not_touch_ledger(): void
    {
        $date = '2026-11-10';
        $payment = $this->payment('PAY-1', '100.00', $date, 'Оплата по счёту STMT-1');
        $ledgerCount = FinTransaction::query()->count();

        $statement = $this->import($this->csv([[$date, '100.00', 'Оплата по счёту', 'PAY-1']]));

        self::assertSame(FinBankStatementStatus::Draft, $statement->status);
        self::assertSame(1, $statement->lines()->count());
        self::assertSame($ledgerCount, FinTransaction::query()->count());
        Storage::disk('local')->assertExists($statement->source_path);

        $result = app(BankReconciliationService::class)->reconcile($statement, $this->adminUser);
        self::assertSame(['matched' => 1, 'ambiguous' => 0, 'unmatched' => 0], $result);

        $line = $statement->lines()->firstOrFail();
        self::assertSame(FinBankStatementLineStatus::Matched, $line->status);
        self::assertSame(FinBankMatchRule::Reference, $line->match_rule);
        self::assertSame(100, (int) $line->match_score);
        self::assertSame((int) $payment->id, (int) $line->matched_payment_id);
        self::assertSame((int) $payment->transaction_id, (int) $line->matched_transaction_id);
        self::assertSame(FinBankStatementStatus::Reconciled, $statement->fresh()->status);
        self::assertSame(1, (int) $statement->fresh()->matched_count);
        self::assertSame($ledgerCount, FinTransaction::query()->count());

        self::assertSame(1, AuditLog::query()->where('action', 'finance.statement_imported')
            ->where('company_id', $this->company->id)->count());
        self::assertSame(1, AuditLog::query()->where('action', 'finance.statement_line_matched')
            ->where('company_id', $this->company->id)->count());
        $importAudit = AuditLog::query()->where('action', 'finance.statement_imported')->firstOrFail();
        self::assertSame(1, $importAudit->new_value['row_count']);
        self::assertSame($statement->fingerprint, $importAudit->new_value['fingerprint']);
    }

    public function test_ambiguous_reference_stays_unmatched(): void
    {
        $date = '2026-11-11';
        $this->payment('AMB', '55.00', $date, 'Оплата аренды');
        $this->payment('AMB', '55.00', $date, 'Оплата аренды');

        $statement = $this->import($this->csv([[$date, '55.00', 'Аренда офиса', 'AMB']]));
        $result = app(BankReconciliationService::class)->reconcile($statement, $this->adminUser);

        self::assertSame(['matched' => 0, 'ambiguous' => 1, 'unmatched' => 0], $result);
        $line = $statement->lines()->firstOrFail();
        self::assertSame(FinBankStatementLineStatus::Unmatched, $line->status);
        self::assertSame('ambiguous', $line->notes);
        self::assertNull($line->match_rule);
        self::assertNull($line->match_score);
        self::assertNull($line->matched_payment_id);
        self::assertSame(FinBankStatementStatus::Draft, $statement->fresh()->status);
    }

    public function test_duplicate_import_is_a_replay_without_new_lines(): void
    {
        $content = $this->csv([['12.11.2026', '1 234,56', 'Поступление', 'DUP-1']]);
        $first = $this->import($content);
        $second = $this->import($content);

        self::assertSame((int) $first->id, (int) $second->id);
        self::assertSame(1, FinBankStatementLine::query()->where('statement_id', $first->id)->count());
        self::assertSame(1, FinBankStatement::query()->count());
        self::assertSame('2026-11-12', $first->period_start);
        self::assertSame('1234.56', (string) $first->lines()->firstOrFail()->amount);
        Storage::disk('local')->assertExists($first->source_path);
        self::assertSame(1, AuditLog::query()->where('action', 'finance.statement_imported')->count());
    }

    public function test_unmatch_clears_the_link_and_audit(): void
    {
        $date = '2026-11-13';
        $this->payment('UNM-1', '70.00', $date, 'Оплата счёта');
        $statement = $this->import($this->csv([[$date, '70.00', 'Оплата счёта', 'UNM-1']]));
        app(BankReconciliationService::class)->reconcile($statement, $this->adminUser);

        $line = $statement->lines()->firstOrFail();
        app(BankReconciliationService::class)->unmatch($line, $this->adminUser);
        $line->refresh();

        self::assertSame(FinBankStatementLineStatus::Unmatched, $line->status);
        self::assertNull($line->matched_payment_id);
        self::assertNull($line->matched_transaction_id);
        self::assertNull($line->match_rule);
        self::assertNull($line->match_score);
        self::assertNull($line->matched_at);
        self::assertSame(FinBankStatementStatus::Draft, $statement->fresh()->status);
        self::assertSame(0, (int) $statement->fresh()->matched_count);
        self::assertSame(1, AuditLog::query()->where('action', 'finance.statement_line_unmatched')
            ->where('company_id', $this->company->id)->count());
    }

    public function test_index_and_show_pages_render(): void
    {
        $statement = $this->import($this->csv([['2026-11-15', '20.00', 'Тестовая строка', 'R-1']]));

        $this->get('/finance/bank-statements')
            ->assertOk()
            ->assertSee('Банковские выписки');
        $this->get('/finance/bank-statements/'.$statement->id)
            ->assertOk()
            ->assertSee('Тестовая строка', false)
            ->assertSee('Сверить');
    }

    public function test_foreign_statement_line_and_account_are_forbidden(): void
    {
        $other = Company::create(['name' => 'Other Bank', 'code' => 'otherbank']);
        $foreignAccount = FinAccount::create([
            'company_id' => $other->id,
            'name' => 'Чужой счёт',
            'kind' => 'bank',
            'currency' => 'RUB',
        ]);
        $foreignStatement = FinBankStatement::create([
            'company_id' => $other->id,
            'fin_account_id' => $foreignAccount->id,
            'currency' => 'RUB',
            'source_path' => 'bank-statements/company'.$other->id.'/foreign.csv',
            'fingerprint' => str_repeat('f', 64),
            'status' => 'draft',
        ]);
        $foreignLine = FinBankStatementLine::create([
            'company_id' => $other->id,
            'statement_id' => $foreignStatement->id,
            'line_hash' => str_repeat('a', 64),
            'row_number' => 1,
            'booked_at' => '2026-11-14',
            'description' => 'Чужая строка',
            'amount' => '10.00',
            'direction' => 'income',
            'status' => 'unmatched',
        ]);

        $this->get('/finance/bank-statements/'.$foreignStatement->id)->assertForbidden();
        $this->post('/finance/bank-statements/'.$foreignStatement->id.'/reconcile')->assertForbidden();
        $this->post('/finance/bank-statement-lines/'.$foreignLine->id.'/unmatch')->assertForbidden();
        $this->post('/finance/bank-statements', [
            'account_id' => $foreignAccount->id,
            'file' => $this->file($this->csv([['2026-11-14', '10.00', 'Чужой файл', 'X']])),
        ])->assertForbidden();

        self::assertSame(0, FinBankStatement::query()->where('company_id', $this->company->id)->count());
    }
}
