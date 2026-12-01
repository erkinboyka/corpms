<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Performance\Services\PerformanceService;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\PerformanceGoal;
use App\Models\PerformanceReview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PerformanceController extends Controller
{
    public function __construct(protected PerformanceService $service) {}

    public function index(Request $request): View
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        $goals = PerformanceGoal::query()->where('company_id', $me->company_id)->with(['employee'])->orderByDesc('id')->get();
        $reviews = PerformanceReview::query()->where('company_id', $me->company_id)->with(['employee', 'reviewer'])->orderByDesc('id')->get();
        $employees = Employee::query()->where('company_id', $me->company_id)->where('status', 'active')->orderBy('last_name')->get();

        return view('performance.index', compact('goals', 'reviews', 'employees', 'me'));
    }

    public function storeGoal(Request $request): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        $validated = $request->validate([
            'employee_id' => ['required', 'integer'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'target' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'in:draft,active,achieved,missed,cancelled'],
            'due_date' => ['nullable', 'date'],
        ]);
        $this->service->createGoal($request->user(), $validated);

        return back()->with('status', __('Цель добавлена'));
    }

    public function storeReview(Request $request): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        $validated = $request->validate([
            'employee_id' => ['required', 'integer'],
            'period' => ['required', 'string', 'max:32'],
            'rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'comments' => ['nullable', 'string'],
            'status' => ['nullable', 'in:draft,submitted,acknowledged'],
        ]);
        $this->service->createReview($request->user(), $validated);

        return back()->with('status', __('Review добавлен'));
    }
}
