<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Tasks\Services\TaskCategoryService;
use App\Http\Controllers\Controller;
use App\Models\TaskCategory;
use App\Support\PermissionService;
use App\Support\TenantGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Категории задач — тонкий слой над TaskCategoryService.
 */
class TaskCategoryController extends Controller
{
    public function __construct(
        protected TaskCategoryService $categories,
        protected PermissionService $permissions,
    ) {}

    public function index(Request $request): View
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensureCompany((int) $me->company_id, $me);

        $categories = TaskCategory::query()
            ->where('company_id', (int) $me->company_id)
            ->orderBy('name')
            ->get();

        return view('tasks.categories.index', [
            'categories' => $categories,
            'canManage' => $this->permissions->check($request->user(), 'tasks.manage'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);

        if ($denied = $this->deny($request)) {
            return $denied;
        }

        try {
            $this->categories->create($me, $request->only(['name', 'color', 'description']));
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        return back()->with('status', __('Категория создана'));
    }

    public function update(Request $request, TaskCategory $category): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensure($category, $me);

        if ($denied = $this->deny($request)) {
            return $denied;
        }

        try {
            $this->categories->update($category, $me, $request->only(['name', 'color', 'description']));
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        return back()->with('status', __('Категория обновлена'));
    }

    public function destroy(Request $request, TaskCategory $category): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensure($category, $me);

        if ($denied = $this->deny($request)) {
            return $denied;
        }

        $this->categories->delete($category, $me);

        return back()->with('status', __('Категория удалена'));
    }

    private function deny(Request $request): ?RedirectResponse
    {
        if (! $this->permissions->check($request->user(), 'tasks.manage')) {
            return back()->withErrors(['task' => __('Недостаточно прав для управления категориями задач')]);
        }

        return null;
    }
}
