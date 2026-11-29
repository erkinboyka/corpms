<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Support\Services\AutomationRuleService;
use App\Http\Controllers\Controller;
use App\Models\AutomationRule;
use App\Models\CrmClient;
use App\Models\Employee;
use App\Models\User;
use App\Shared\Enums\AutomationAction;
use App\Shared\Enums\AutomationTrigger;
use App\Shared\Enums\SupportTicketChannel;
use App\Shared\Enums\SupportTicketPriority;
use App\Shared\Enums\SupportTicketStatus;
use App\Shared\Enums\TaskPriority;
use App\Support\PermissionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

/** Настройка автоматизаций по тикетам: HTTP-оболочка над AutomationRuleService. */
final class AutomationRuleController extends Controller
{
    public function __construct(
        protected AutomationRuleService $rules,
        protected PermissionService $permissions,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        \assert($user instanceof User);
        $employee = $user->employee;
        \assert($employee instanceof Employee && $employee->company_id !== null);

        $companyId = (int) $employee->company_id;

        return view('support.automation.index', [
            'report' => $this->rules->presentRules($companyId, $request->only(['trigger', 'per_page'])),
            'triggers' => AutomationTrigger::cases(),
            'actions' => AutomationAction::cases(),
            'statuses' => SupportTicketStatus::cases(),
            'priorities' => SupportTicketPriority::cases(),
            'channels' => SupportTicketChannel::cases(),
            'taskPriorities' => TaskPriority::cases(),
            'clients' => CrmClient::query()->where('company_id', $companyId)->orderBy('name')->limit(200)->get(),
            'employees' => Employee::query()->where('company_id', $companyId)->where('status', 'active')->orderBy('last_name')->get(),
            'canManage' => $this->permissions->check($user, 'automation.manage'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $companyId = $this->companyId($request);
        $this->rules->saveRule($companyId, $this->me($request), $request->user(), $this->input($request));

        return back()->with('status', __('Правило автоматизации создано'));
    }

    public function update(Request $request, AutomationRule $rule): RedirectResponse
    {
        $companyId = $this->companyId($request);
        $this->rules->saveRule($companyId, $this->me($request), $request->user(), $this->input($request), $rule);

        return back()->with('status', __('Правило автоматизации обновлено'));
    }

    public function toggle(Request $request, AutomationRule $rule): RedirectResponse
    {
        $companyId = $this->companyId($request);
        $this->rules->toggleRule($companyId, $this->me($request), $request->user(), $rule);

        return back()->with('status', __('Правило автоматизации переключено'));
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        $input = $request->only(['name', 'trigger', 'sort_order']);
        $input['conditions'] = $this->decode($request->input('conditions'));
        $input['actions'] = $this->decode($request->input('actions'));
        $input['is_active'] = $request->has('is_active') ? $request->boolean('is_active') : null;

        return $input;
    }

    /** @return array<mixed> */
    private function decode(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string) $value, true);
        if (! is_array($decoded)) {
            throw new InvalidArgumentException('Invalid automation rule JSON');
        }

        return $decoded;
    }

    private function me(Request $request): Employee
    {
        $user = $request->user();
        \assert($user instanceof User);
        $employee = $user->employee;
        \assert($employee instanceof Employee && $employee->company_id !== null);

        return $employee;
    }

    private function companyId(Request $request): int
    {
        return (int) $this->me($request)->company_id;
    }
}
