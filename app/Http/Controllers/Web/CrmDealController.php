<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Audit\Services\AuditService;
use App\Domains\Crm\Services\CrmPipelineService;
use App\Domains\Crm\Services\CrmService;
use App\Http\Controllers\Controller;
use App\Models\CrmClient;
use App\Models\CrmDeal;
use App\Models\Employee;
use App\Support\PermissionService;
use App\Support\TenantGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Воронка сделок CRM: канбан по настраиваемым стадиям и метрики.
 *
 * Перемещение карточки — отдельный POST со стадией; настраиваемая стадия
 * синхронизирует legacy-стадию, вероятность, closed_at, SLA и скоринг.
 */
class CrmDealController extends Controller
{
    public function __construct(
        protected CrmService $crm,
        protected CrmPipelineService $pipeline,
        protected PermissionService $permissions,
        protected AuditService $audit,
    ) {}

    /** Канбан воронки: сделки по стадиям + метрики. */
    public function index(Request $request): View
    {
        $me = $request->user()->employee;
        \assert($me !== null);

        $companyId = (int) $me->company_id;
        $search = trim((string) $request->query('q'));
        $ownerId = $request->query('owner');

        $board = $this->crm->board(
            $companyId,
            is_numeric($ownerId) ? (int) $ownerId : null,
            $search !== '' ? $search : null,
        );

        return view('crm.deals.index', [
            'board' => $board,
            'stages' => $this->pipeline->stages($companyId),
            'fields' => $this->pipeline->fields($companyId),
            'search' => $search,
            'ownerFilter' => $ownerId,
            'metrics' => $this->crm->metrics($companyId),
            'clients' => $this->clients($companyId),
            'employees' => $this->employees($companyId),
            'canManage' => $this->permissions->check($request->user(), 'crm.deals.manage'),
        ]);
    }

    /** Создание сделки. */
    public function store(Request $request): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);

        if ($me->company_id === null) {
            return back()->withErrors(['title' => __('У сотрудника не указана компания')])->withInput();
        }

        $validated = $this->validateDeal($request);
        TenantGuard::ensureReference('crm_clients', (int) $validated['client_id'], $me);
        $this->guardOwner($validated['owner_id'] ?? null, $me);

        $deal = CrmDeal::query()->create(
            $this->pipeline->prepareCreate((int) $me->company_id, $me, $validated),
        );
        $this->pipeline->reportDuplicates($deal, $this->pipeline->duplicates($deal), $request->user());

        $this->audit->log($request->user(), 'crm.deal_created', 'crm_deal', $deal->id, null, [
            'title' => $deal->title,
            'amount' => (string) $deal->amount,
            'stage' => $deal->pipelineStage?->code ?? $deal->stage->value,
        ]);

        return redirect()->route('crm.deals.index')->with('status', __('Сделка «').$deal->title.__('» создана'));
    }

    /** Изменение условий сделки (сумма, срок, ответственный, свои поля). */
    public function update(Request $request, CrmDeal $deal): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensure($deal, $me);

        $validated = $this->validateDeal($request);
        TenantGuard::ensureReference('crm_clients', (int) $validated['client_id'], $me);
        $this->guardOwner($validated['owner_id'] ?? null, $me);

        $before = $this->snapshot($deal);

        $attributes = [
            'client_id' => (int) $validated['client_id'],
            'title' => $validated['title'],
            'amount' => $validated['amount'] ?? 0,
            'probability' => $validated['probability'] ?? $deal->probability,
            'expected_close_date' => $validated['expected_close_date'] ?? null,
            'owner_id' => $validated['owner_id'] ?? null,
            'notes' => $validated['notes'] ?? null,
        ];
        if (array_key_exists('fields', $validated)) {
            $metadata = is_array($deal->metadata) ? $deal->metadata : [];
            $incoming = is_array($validated['fields']) ? $validated['fields'] : [];
            $attributes['metadata'] = $this->pipeline->validateFields((int) $me->company_id, [...$metadata, ...$incoming]);
        }

        $deal->fill($attributes)->save();
        $this->pipeline->recalculateScore($deal);
        $deal->save();

        $this->audit->log($request->user(), 'crm.deal_updated', 'crm_deal', $deal->id, $before, $this->snapshot($deal));

        return back()->with('status', __('Сделка «').$deal->title.__('» обновлена'));
    }

    /** Перемещение по воронке: настраиваемые стадии управляют закрытием и SLA. */
    public function move(Request $request, CrmDeal $deal): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensure($deal, $me);

        $validated = $request->validate([
            'stage' => ['required', 'string', 'max:64'],
            'stage_code' => ['sometimes', 'string', 'max:64'],
        ], [], ['stage' => __('стадия')]);

        $code = (string) ($validated['stage_code'] ?? $validated['stage']);
        $stage = $this->pipeline->stageForCode((int) $me->company_id, $code);
        if ($stage === null || ! $stage->is_active) {
            return back()->withErrors(['stage' => __('Неизвестная или неактивная стадия воронки')]);
        }

        $from = $deal->pipelineStage?->code ?? $deal->stage->value;
        $this->crm->moveDealToStage($deal, $stage);

        $this->audit->log($request->user(), 'crm.deal_moved', 'crm_deal', $deal->id, [
            'stage' => $from,
        ], [
            'stage' => $stage->code,
            'legacy_stage' => $deal->stage->value,
            'amount' => (string) $deal->amount,
        ]);

        return back()->with('status', __('Сделка «').$deal->title.__('»: стадия «').$stage->name.'»');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateDeal(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'client_id' => ['required', 'integer'],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'stage' => ['sometimes', 'nullable', 'string', 'max:64'],
            'stage_code' => ['sometimes', 'nullable', 'string', 'max:64'],
            'fields' => ['sometimes', 'array', 'max:100'],
            'fields.*' => ['nullable'],
            'probability' => ['nullable', 'integer', 'min:0', 'max:100'],
            'expected_close_date' => ['nullable', 'date'],
            'owner_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], [], ['title' => __('название'), 'client_id' => __('клиент'), 'amount' => __('сумма')]);
    }

    /** @return array<string, mixed> */
    private function snapshot(CrmDeal $deal): array
    {
        return [
            'title' => $deal->title,
            'amount' => (string) $deal->amount,
            'stage' => $deal->pipelineStage?->code ?? $deal->stage->value,
            'owner_id' => $deal->owner_id,
            'metadata' => is_array($deal->metadata) ? $deal->metadata : [],
        ];
    }

    private function guardOwner(mixed $ownerId, Employee $me): void
    {
        if ($ownerId !== null && $ownerId !== '') {
            TenantGuard::ensureReference('employees', (int) $ownerId, $me);
        }
    }

    /** @return Collection<int, CrmClient> */
    private function clients(int $companyId): Collection
    {
        return CrmClient::query()
            ->where('company_id', $companyId)
            ->active()
            ->orderBy('name')
            ->limit(300)
            ->get();
    }

    /** @return Collection<int, Employee> */
    private function employees(int $companyId): Collection
    {
        return Employee::query()
            ->where('company_id', $companyId)
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get(['id', 'first_name', 'last_name', 'middle_name']);
    }
}
