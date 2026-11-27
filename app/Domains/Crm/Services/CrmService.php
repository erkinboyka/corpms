<?php

declare(strict_types=1);

namespace App\Domains\Crm\Services;

use App\Models\CrmActivity;
use App\Models\CrmClient;
use App\Models\CrmDeal;
use App\Models\CrmLead;
use App\Models\CrmPipelineStage;
use App\Models\Employee;
use App\Shared\Enums\CrmClientKind;
use App\Shared\Enums\CrmClientStatus;
use App\Shared\Enums\CrmDealStage;
use App\Shared\Enums\CrmLeadStatus;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * CRM-движок (Этап E2): воронка сделок, конверсия лидов, активности.
 *
 * Правила:
 *   - стадии воронки закрывают сделку (won/lost) и проставляют closed_at;
 *   - конверсия лида атомарна: клиент (при необходимости) + сделка + статус лида;
 *   - все запросы ограничены компанией; вызывающий код проверяет права.
 */
class CrmService
{
    public function __construct(protected CrmPipelineService $pipeline) {}

    /**
     * Сделки компании, сгруппированные по стадиям воронки.
     *
     * @return array<string, Collection<int, CrmDeal>>
     */
    public function board(int $companyId, ?int $ownerId = null, ?string $search = null): array
    {
        $deals = CrmDeal::query()
            ->where('company_id', $companyId)
            ->with(['client', 'owner', 'pipelineStage'])
            ->when($ownerId !== null, static fn ($query) => $query->where('owner_id', $ownerId))
            ->when($search !== null && $search !== '', static function ($query) use ($search): void {
                $query->where(static function ($sub) use ($search): void {
                    $sub->where('title', 'like', '%'.$search.'%')
                        ->orWhereHas('client', static fn ($client) => $client->where('name', 'like', '%'.$search.'%'));
                });
            })
            ->orderByDesc('amount')
            ->orderByDesc('id')
            ->limit(500)
            ->get();

        $board = [];

        foreach ($this->pipeline->stages($companyId) as $stage) {
            $board[$stage->code] = $deals
                ->filter(static function (CrmDeal $deal) use ($stage): bool {
                    if ($deal->pipeline_stage_id !== null) {
                        return (int) $deal->pipeline_stage_id === (int) $stage->id;
                    }

                    // Сделки до миграции не имеют pipeline_stage_id: показываем их
                    // только в одноимённой legacy-колонке, без дублирования.
                    return $stage->code === $stage->legacy_stage->value
                        && $deal->stage === $stage->legacy_stage;
                })
                ->values();
        }

        return $board;
    }

    /**
     * Метрики CRM для шапки страниц.
     *
     * @return array<string, int|float>
     */
    public function metrics(int $companyId): array
    {
        $openDeals = CrmDeal::query()->where('company_id', $companyId)->open();
        $wonThisMonth = CrmDeal::query()
            ->where('company_id', $companyId)
            ->where('stage', CrmDealStage::Won->value)
            ->whereBetween('closed_at', [now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString()]);

        return [
            'clients' => CrmClient::query()->where('company_id', $companyId)->count(),
            'clients_active' => CrmClient::query()->where('company_id', $companyId)->active()->count(),
            'leads_open' => CrmLead::query()->where('company_id', $companyId)->open()->count(),
            'deals_open' => (clone $openDeals)->count(),
            'deals_amount' => (float) (clone $openDeals)->sum('amount'),
            'won_month' => (float) (clone $wonThisMonth)->sum('amount'),
            'activities_pending' => CrmActivity::query()->where('company_id', $companyId)->pending()->count(),
            'activities_overdue' => CrmActivity::query()
                ->where('company_id', $companyId)
                ->pending()
                ->whereNotNull('due_at')
                ->where('due_at', '<', now())
                ->count(),
            'sla_breached' => CrmDeal::query()
                ->where('company_id', $companyId)
                ->whereNotNull('sla_breached_at')
                ->open()
                ->count(),
        ];
    }

    /**
     * Конверсия лида: клиент (если ещё нет) + сделка + статус «converted».
     *
     * @throws LogicException если лид уже закрыт
     */
    public function convertLead(CrmLead $lead, int $actorEmployeeId): CrmDeal
    {
        return DB::transaction(function () use ($lead, $actorEmployeeId): CrmDeal {
            $lead = CrmLead::query()->whereKey($lead->id)->lockForUpdate()->firstOrFail();
            if ($lead->status->isOpen() === false) {
                throw new LogicException(__('Лид уже закрыт: конверсия невозможна'));
            }

            $client = $lead->client;

            if ($client === null) {
                $client = CrmClient::query()->create([
                    'company_id' => $lead->company_id,
                    'name' => $lead->title,
                    'kind' => CrmClientKind::Company,
                    'phone' => $lead->phone,
                    'email' => $lead->email,
                    'status' => CrmClientStatus::Active,
                    'owner_id' => $lead->owner_id,
                    'notes' => $lead->notes,
                    'created_by' => $lead->created_by,
                ]);
            }

            $me = Employee::query()
                ->where('company_id', $lead->company_id)
                ->whereKey($actorEmployeeId)
                ->firstOrFail();

            $attributes = $this->pipeline->prepareCreate((int) $lead->company_id, $me, [
                'client_id' => $client->id,
                'title' => $lead->title,
                'amount' => $lead->estimated_amount,
                'owner_id' => $lead->owner_id ?? $actorEmployeeId,
                'expected_close_date' => now()->addMonth()->toDateString(),
                'created_by' => $lead->created_by,
            ]);
            $deal = CrmDeal::query()->create([
                ...$attributes,
                'lead_id' => $lead->id,
            ]);
            $this->pipeline->reportDuplicates($deal, $this->pipeline->duplicates($deal), null);

            $lead->status = CrmLeadStatus::Converted;
            $lead->client_id = $client->id;
            $lead->save();

            return $deal->setRelation('client', $client);
        });
    }

    /**
     * Системное перемещение по legacy-стадии (например, автоматический win
     * после оплаты). Ограничения переходов настраивает только пользовательский
     * вызов moveDealToStage().
     */
    public function moveDeal(CrmDeal $deal, CrmDealStage $stage): CrmDeal
    {
        $pipelineStage = $this->pipeline->stageForCode((int) $deal->company_id, $stage->value);
        if ($pipelineStage !== null) {
            if ($deal->pipeline_stage_id !== null && (int) $deal->pipeline_stage_id === (int) $pipelineStage->id) {
                return $deal;
            }

            $this->pipeline->applyToDeal($deal, $pipelineStage);
            $deal->save();
            $deal->unsetRelation('pipelineStage');

            return $deal;
        }

        if ($deal->stage === $stage) {
            return $deal;
        }

        $deal->stage = $stage;
        $deal->closed_at = $stage->isClosed() ? now()->toDateString() : null;

        if ($stage->isClosed() || $deal->probability === 0 || $deal->probability === 100) {
            $deal->probability = $stage->defaultProbability();
        }

        $deal->save();

        return $deal;
    }

    /** Пользовательское перемещение: проверяет настроенные переходы. */
    public function moveDealToStage(CrmDeal $deal, CrmPipelineStage $stage): CrmDeal
    {
        if ($deal->pipeline_stage_id !== null && (int) $deal->pipeline_stage_id === (int) $stage->id) {
            return $deal;
        }

        $this->pipeline->assertTransition($deal, $stage);
        $this->pipeline->applyToDeal($deal, $stage);
        $deal->save();
        $deal->unsetRelation('pipelineStage');
        $this->pipeline->notifyStageChange($deal, $stage);

        return $deal;
    }

    public function completeActivity(CrmActivity $activity): CrmActivity
    {
        if ($activity->completed_at === null) {
            $activity->completed_at = now();
            $activity->save();
        }

        return $activity;
    }

    public function reopenActivity(CrmActivity $activity): CrmActivity
    {
        if ($activity->completed_at !== null) {
            $activity->completed_at = null;
            $activity->save();
        }

        return $activity;
    }

    /**
     * Показатели клиента для карточки.
     *
     * @return array<string, int|float>
     */
    public function clientMetrics(CrmClient $client): array
    {
        return [
            'deals_open' => $client->deals()->open()->count(),
            'amount_open' => (float) $client->deals()->open()->sum('amount'),
            'amount_won' => (float) $client->deals()->where('stage', CrmDealStage::Won->value)->sum('amount'),
            'activities_pending' => $client->activities()->pending()->count(),
        ];
    }
}
