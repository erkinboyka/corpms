<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Crm\Services\CrmPipelineService;
use App\Http\Controllers\Controller;
use App\Models\CrmPipelineField;
use App\Models\CrmPipelineStage;
use App\Models\Employee;
use App\Shared\Enums\CrmAssignmentStrategy;
use App\Shared\Enums\CrmDealStage;
use App\Shared\Enums\CrmPipelineFieldType;
use App\Support\PermissionService;
use App\Support\TenantGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Настройки воронки CRM: стадии, переходы, поля, назначение, дубли и SLA. */
final class CrmPipelineController extends Controller
{
    public function __construct(
        protected CrmPipelineService $pipeline,
        protected PermissionService $permissions,
    ) {}

    public function index(Request $request): View
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        $companyId = (int) $me->company_id;

        return view('crm.pipeline.index', [
            'stages' => $this->pipeline->allStages($companyId),
            'fields' => $this->pipeline->allFields($companyId),
            'rules' => $this->pipeline->rules($companyId),
            'transitions' => $this->pipeline->presentTransitions($companyId),
            'employees' => Employee::query()
                ->where('company_id', $companyId)
                ->orderBy('last_name')
                ->orderBy('first_name')
                ->get(['id', 'first_name', 'last_name']),
            'legacyStages' => CrmDealStage::cases(),
            'fieldTypes' => CrmPipelineFieldType::cases(),
            'assignmentStrategies' => CrmAssignmentStrategy::cases(),
            'canManage' => $this->permissions->check($request->user(), 'crm.pipeline.manage'),
        ]);
    }

    public function storeStage(Request $request): RedirectResponse
    {
        $me = $this->employee($request);
        $this->pipeline->saveStage((int) $me->company_id, $me, $request->user(), null, $request->all());

        return back()->with('status', __('Стадия воронки добавлена'));
    }

    public function updateStage(Request $request, CrmPipelineStage $stage): RedirectResponse
    {
        $me = $this->employee($request);
        $this->pipeline->saveStage((int) $me->company_id, $me, $request->user(), (int) $stage->id, $request->all());

        return back()->with('status', __('Стадия воронки обновлена'));
    }

    public function toggleStage(Request $request, CrmPipelineStage $stage): RedirectResponse
    {
        $me = $this->employee($request);
        $this->pipeline->toggleStage((int) $me->company_id, $me, $request->user(), (int) $stage->id);

        return back()->with('status', __('Стадия воронки переключена'));
    }

    public function storeField(Request $request): RedirectResponse
    {
        $me = $this->employee($request);
        $this->pipeline->saveField((int) $me->company_id, $me, $request->user(), null, $this->fieldInput($request));

        return back()->with('status', __('Поле воронки добавлено'));
    }

    public function updateField(Request $request, CrmPipelineField $field): RedirectResponse
    {
        $me = $this->employee($request);
        $this->pipeline->saveField((int) $me->company_id, $me, $request->user(), (int) $field->id, $this->fieldInput($request));

        return back()->with('status', __('Поле воронки обновлено'));
    }

    public function toggleField(Request $request, CrmPipelineField $field): RedirectResponse
    {
        $me = $this->employee($request);
        $this->pipeline->toggleField((int) $me->company_id, $me, $request->user(), (int) $field->id);

        return back()->with('status', __('Поле воронки переключено'));
    }

    public function saveRules(Request $request): RedirectResponse
    {
        $me = $this->employee($request);
        $this->pipeline->saveRules((int) $me->company_id, $me, $request->user(), $request->all());

        return back()->with('status', __('Правила воронки сохранены'));
    }

    public function syncTransitions(Request $request): RedirectResponse
    {
        $me = $this->employee($request);
        $pairs = [];

        foreach (preg_split('/\R/u', trim((string) $request->input('transitions_text', ''))) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            [$from, $to] = array_pad(explode(':', $line, 2), 2, '');
            $pairs[] = ['from' => trim($from), 'to' => trim($to)];
        }

        $this->pipeline->syncTransitions((int) $me->company_id, $me, $request->user(), $pairs);

        return back()->with('status', __('Переходы воронки сохранены'));
    }

    /** @return array<string, mixed> */
    private function fieldInput(Request $request): array
    {
        $input = $request->all();
        $options = $input['options'] ?? '';
        $input['options'] = is_array($options)
            ? array_values($options)
            : array_values(array_filter(array_map('trim', explode(',', (string) $options)), static fn (string $value): bool => $value !== ''));

        return $input;
    }

    private function employee(Request $request): Employee
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensureCompany($me->company_id === null ? null : (int) $me->company_id, $me);

        return $me;
    }
}
