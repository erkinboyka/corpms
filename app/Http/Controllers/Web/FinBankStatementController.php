<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Finance\Services\BankReconciliationService;
use App\Domains\Finance\Services\BankStatementImportService;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\FinAccount;
use App\Models\FinBankStatement;
use App\Models\FinBankStatementLine;
use App\Models\User;
use App\Support\PermissionService;
use App\Support\TenantGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * FIN-03: импорт и сверка банковских выписок. Контроллер только проверяет
 * права/тенант и передаёт файл сервису; проводки здесь не создаются.
 */
class FinBankStatementController extends Controller
{
    public function __construct(
        protected BankStatementImportService $imports,
        protected BankReconciliationService $reconciliation,
        protected PermissionService $permissions,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $this->requireView($user);
        $companyId = $this->companyId($request);

        $statements = FinBankStatement::query()
            ->where('company_id', $companyId)
            ->with('account')
            ->orderByDesc('period_end')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        return view('finance.bank-statements.index', [
            'statements' => $statements,
            'accounts' => FinAccount::query()
                ->where('company_id', $companyId)
                ->active()
                ->orderBy('name')
                ->get(),
            'canManage' => $this->permissions->check($user, 'finance.manage'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $this->requireManage($user);
        $me = $this->employee($request);

        try {
            $validated = $request->validate([
                'account_id' => ['required', 'integer'],
                'file' => ['required', 'file'],
            ], [], ['account_id' => __('счёт'), 'file' => __('файл выписки')]);

            TenantGuard::ensureReference('fin_accounts', (int) $validated['account_id'], $me);

            $account = FinAccount::query()
                ->where('company_id', $me->company_id)
                ->findOrFail((int) $validated['account_id']);

            $statement = $this->imports->import(
                (int) $me->company_id,
                $account,
                $validated['file'],
                $user,
            );
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        return redirect()->route('finance.bank-statements.show', $statement)
            ->with('status', __('Выписка загружена: строк :count', ['count' => $statement->row_count]));
    }

    public function show(Request $request, FinBankStatement $statement): View
    {
        $user = $request->user();
        $this->requireView($user);
        $me = $this->employee($request);
        TenantGuard::ensure($statement, $me);

        $statement->load(['account', 'importer']);
        $lines = FinBankStatementLine::query()
            ->where('company_id', (int) $me->company_id)
            ->where('statement_id', $statement->id)
            ->orderBy('row_number')
            ->orderBy('id')
            ->get();

        return view('finance.bank-statements.show', [
            'statement' => $statement,
            'lines' => $lines,
            'canManage' => $this->permissions->check($user, 'finance.manage'),
        ]);
    }

    public function reconcile(Request $request, FinBankStatement $statement): RedirectResponse
    {
        $user = $request->user();
        $this->requireManage($user);
        TenantGuard::ensure($statement, $this->employee($request));

        try {
            $result = $this->reconciliation->reconcile($statement, $user);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        return back()->with('status', __(
            'Сверка завершена: сопоставлено :matched, неоднозначно :ambiguous, без совпадения :unmatched',
            $result,
        ));
    }

    public function unmatch(Request $request, FinBankStatementLine $line): RedirectResponse
    {
        $user = $request->user();
        $this->requireManage($user);
        TenantGuard::ensure($line, $this->employee($request));

        try {
            $this->reconciliation->unmatch($line, $user);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        return back()->with('status', __('Совпадение снято — строка снова не сверена'));
    }

    private function requireView(User $user): void
    {
        if (! $this->permissions->check($user, 'finance.view')) {
            abort(403);
        }
    }

    private function requireManage(User $user): void
    {
        if (! $this->permissions->check($user, 'finance.manage@company')) {
            abort(403);
        }
    }

    private function employee(Request $request): Employee
    {
        $employee = $request->user()->employee;
        \assert($employee !== null);

        return $employee;
    }

    private function companyId(Request $request): int
    {
        $companyId = $this->employee($request)->company_id;
        if ($companyId === null) {
            abort(403, __('У сотрудника не указана компания'));
        }

        return (int) $companyId;
    }
}
