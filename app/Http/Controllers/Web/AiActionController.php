<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Ai\Services\AiActionPlanService;
use App\Http\Controllers\Controller;
use App\Models\AiActionPlan;
use App\Models\AiActionStep;
use App\Models\Employee;
use App\Shared\Enums\AiActionPlanStatus;
use App\Shared\Enums\AiActionStepStatus;
use App\Support\PermissionService;
use App\Support\TenantGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * AI-03: согласование переносимых действий Bumi.
 *
 * Контроллер только вызывает сервис и показывает состояние: никаких мутаций
 * бизнес-объектов здесь нет до явного одобрения и повторной проверки прав.
 */
class AiActionController extends Controller
{
    public function __construct(
        protected AiActionPlanService $plans,
        protected PermissionService $permissions,
    ) {}

    public function index(Request $request): View
    {
        $me = $this->actor($request);

        $plans = AiActionPlan::query()
            ->where('company_id', $me->company_id)
            ->with('steps')
            ->latest('id')
            ->paginate(20);

        return view('ai.actions.index', compact('plans'));
    }

    public function show(Request $request, AiActionPlan $plan): View
    {
        $me = $this->actor($request);
        TenantGuard::ensure($plan, $me);

        $plan->load(['steps', 'approvals.decider']);
        $steps = $plan->steps->map(fn (AiActionStep $step): array => [
            'id' => (int) $step->id,
            'tool' => (string) $step->tool,
            'status' => $step->status,
            'status_label' => $step->status->label(),
            'attempts' => (int) $step->attempts,
            'max_attempts' => (int) $step->max_attempts,
            'args' => $this->plans->redactedArgs((string) $step->tool, (array) $step->args),
            'error' => (string) ($step->last_error ?? ''),
            'result' => is_array($step->result) ? $this->plans->redactedArgs((string) $step->tool, $step->result) : [],
        ])->all();

        return view('ai.actions.show', [
            'plan' => $plan,
            'steps' => $steps,
            'isAuthor' => (int) $me->id === (int) $plan->employee_id,
            'canApprove' => $this->canDecide($request, $plan) && (int) $me->id !== (int) $plan->employee_id,
            'planStatus' => $plan->status,
            'draftStatus' => AiActionPlanStatus::Draft,
            'pendingStatus' => AiActionPlanStatus::Pending,
            'failedStatus' => AiActionStepStatus::Failed,
        ]);
    }

    public function submit(Request $request, AiActionPlan $plan): RedirectResponse
    {
        TenantGuard::ensure($plan, $this->actor($request));

        return $this->redirect(
            $this->plans->submit($plan, $request->user()),
            __('План отправлен на согласование'),
        );
    }

    public function approve(Request $request, AiActionPlan $plan): RedirectResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        TenantGuard::ensure($plan, $this->actor($request));

        return $this->redirect(
            $this->plans->approve($plan, $request->user(), $validated['reason'] ?? null),
            __('План согласован, выполняется в фоне'),
        );
    }

    public function reject(Request $request, AiActionPlan $plan): RedirectResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        TenantGuard::ensure($plan, $this->actor($request));

        return $this->redirect(
            $this->plans->reject($plan, $request->user(), $validated['reason'] ?? null),
            __('План отклонён'),
        );
    }

    public function cancel(Request $request, AiActionPlan $plan): RedirectResponse
    {
        TenantGuard::ensure($plan, $this->actor($request));

        return $this->redirect($this->plans->cancel($plan, $request->user()), __('План отменён'));
    }

    public function retry(Request $request, AiActionStep $step): RedirectResponse
    {
        $me = $this->actor($request);
        TenantGuard::ensure($step, $me);
        TenantGuard::ensure($step->plan()->firstOrFail(), $me);

        return $this->redirect($this->plans->retryStep($step, $request->user()), __('Шаг поставлен в очередь'));
    }

    private function actor(Request $request): Employee
    {
        $employee = $request->user()?->employee;
        abort_unless($employee instanceof Employee, 403);

        return $employee;
    }

    private function canDecide(Request $request, AiActionPlan $plan): bool
    {
        $user = $request->user();

        return $user !== null
            && $this->permissions->check($user, 'analytics.ai.use')
            && $this->permissions->check($user, 'tasks.create');
    }

    /** @param array{ok: bool, reason?: string} $result */
    private function redirect(array $result, string $success): RedirectResponse
    {
        if (($result['ok'] ?? false) === true) {
            return back()->with('status', $success);
        }

        return back()->with('error', __('Действие не применено: :reason', [
            'reason' => (string) ($result['reason'] ?? 'denied'),
        ]));
    }
}
