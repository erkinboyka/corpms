<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Purchasing\Services\SupplierDebtService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * PROC-02: отчёт по задолженности перед поставщиками (только чтение).
 * Право purchases.view проверяется маршрутом; мутаций здесь нет.
 */
class SupplierDebtController extends Controller
{
    public function __construct(protected SupplierDebtService $debts) {}

    public function index(Request $request): View
    {
        $me = $request->user()->employee;
        \assert($me !== null);

        return view('purchases.debts.index', [
            'invoices' => $this->debts->summary((int) $me->company_id),
        ]);
    }
}
