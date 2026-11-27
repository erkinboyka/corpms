<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Sales\Services\SalesDashboardService;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Sales dashboard: HTTP-оболочка; все выборки и права — в SalesDashboardService. */
final class SalesDashboardController extends Controller
{
    public function __construct(protected SalesDashboardService $dashboard) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        \assert($user instanceof User);
        $employee = $user->employee;
        \assert($employee instanceof Employee && $employee->company_id !== null);

        return view('sales.dashboard.index', [
            'report' => $this->dashboard->forUser(
                $user,
                (int) $employee->company_id,
                $request->only(['period_days', 'stale_days', 'limit']),
            ),
        ]);
    }
}
