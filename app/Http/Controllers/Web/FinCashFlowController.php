<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Finance\Services\CashFlowForecastService;
use App\Http\Controllers\Controller;
use App\Support\PermissionService;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * FIN-03: прогноз денежного потока по месяцам. Не делает сетевых запросов,
 * когда курсы выключены, и не показывает legacy-документы как проводки.
 */
class FinCashFlowController extends Controller
{
    public function __construct(
        protected CashFlowForecastService $forecast,
        protected PermissionService $permissions,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        if (! $this->permissions->check($user, 'finance.view')) {
            abort(403);
        }

        $employee = $user->employee;
        \assert($employee !== null);
        if ($employee->company_id === null) {
            abort(403, __('У сотрудника не указана компания'));
        }

        $rawFrom = $request->query('from');
        $from = is_string($rawFrom) && trim($rawFrom) !== '' ? trim($rawFrom) : null;
        $months = (int) $request->query('months', 6);

        return view('finance.cash-flow.index', [
            'forecast' => $this->forecast->forecast((int) $employee->company_id, $from, $months),
            'from' => $from,
            'months' => $months,
        ]);
    }
}
