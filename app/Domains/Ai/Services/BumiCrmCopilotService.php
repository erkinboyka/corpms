<?php

declare(strict_types=1);

namespace App\Domains\Ai\Services;

use App\Domains\Crm\Services\CrmPipelineService;
use App\Domains\Crm\Services\CrmService;
use App\Models\CrmActivity;
use App\Models\CrmClient;
use App\Models\CrmDeal;
use App\Models\CrmPipelineStage;
use App\Models\Employee;
use App\Support\PermissionService;
use App\Support\TenantGuard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Bumi CRM copilot: только чтение компании вызывающего и текстовые черновики.
 *
 * Никаких мутаций CRM, отправки писем/сообщений, конверсии лидов и создания
 * активностей. Все ID клиентов проходят TenantGuard, все выборки начинаются
 * с company_id сотрудника. Права проверяются и здесь, и в AiToolRegistry.
 */
final class BumiCrmCopilotService
{
    private const DEFAULT_STALE_DAYS = 14;

    private const DEFAULT_LIMIT = 5;

    private const MAX_LIMIT = 10;

    public function __construct(
        protected PermissionService $permissions,
        protected CrmPipelineService $pipeline,
        protected CrmService $crm,
    ) {}

    /** @return array<string, mixed> */
    public function pipelineInsights(Employee $asker): array
    {
        $this->assertPermission($asker, 'crm.view');
        $companyId = $this->companyId($asker);

        $stages = $this->pipeline->stages($companyId);
        $deals = CrmDeal::query()
            ->where('company_id', $companyId)
            ->with('pipelineStage')
            ->get();

        $byStage = [];
        foreach ($stages as $stage) {
            $byStage[$stage->code] = [
                'code' => (string) $stage->code,
                'name' => (string) $stage->name,
                'count' => 0,
                'amount' => 0.0,
                'weighted' => 0.0,
                'probability' => (int) $stage->probability,
                'sla_hours' => (int) $stage->sla_hours,
            ];
        }

        $openDeals = 0;
        $openAmount = 0.0;
        $weightedForecast = 0.0;
        $staleDeals = 0;
        $cutoff = CarbonImmutable::now()->subDays(self::DEFAULT_STALE_DAYS)->getTimestamp();

        foreach ($deals as $deal) {
            if ($deal->stage->isClosed()) {
                continue;
            }

            $openDeals++;
            $amount = round((float) $deal->amount, 2);
            $code = $deal->pipelineStage?->code ?? $deal->stage->value;
            /** @var CrmPipelineStage|null $stage */
            $stage = $stages->firstWhere('code', $code);
            $probability = (int) ($stage?->probability ?? $deal->probability ?? 0);
            $weighted = round($amount * $probability / 100, 2);

            $openAmount += $amount;
            $weightedForecast += $weighted;

            if (! isset($byStage[$code])) {
                $byStage[$code] = [
                    'code' => (string) $code,
                    'name' => (string) $code,
                    'count' => 0,
                    'amount' => 0.0,
                    'weighted' => 0.0,
                    'probability' => $probability,
                    'sla_hours' => 0,
                ];
            }
            $byStage[$code]['count']++;
            $byStage[$code]['amount'] = round($byStage[$code]['amount'] + $amount, 2);
            $byStage[$code]['weighted'] = round($byStage[$code]['weighted'] + $weighted, 2);

            if ($deal->updated_at !== null && $deal->updated_at->getTimestamp() < $cutoff) {
                $staleDeals++;
            }
        }

        return [
            'open_deals' => $openDeals,
            'open_amount' => round($openAmount, 2),
            'weighted_forecast' => round($weightedForecast, 2),
            'stale_deals' => $staleDeals,
            'stale_days' => self::DEFAULT_STALE_DAYS,
            'stages' => array_values($byStage),
            'url' => route('crm.deals.index'),
            'sources' => [
                ['label' => __('Воронка CRM'), 'url' => route('crm.pipeline.index')],
                ['label' => __('Сделки CRM'), 'url' => route('crm.deals.index')],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function staleDeals(Employee $asker, int $limit = self::DEFAULT_LIMIT): array
    {
        $this->assertPermission($asker, 'crm.view');
        $companyId = $this->companyId($asker);
        $limit = min(max($limit, 1), self::MAX_LIMIT);
        $now = CarbonImmutable::now();

        /** @var Collection<int, CrmDeal> $deals */
        $deals = CrmDeal::query()
            ->where('company_id', $companyId)
            ->open()
            ->with(['client', 'pipelineStage'])
            ->where('updated_at', '<', $now->subDays(self::DEFAULT_STALE_DAYS)->toDateTimeString())
            ->orderBy('updated_at')
            ->limit($limit)
            ->get();

        $items = $deals->map(static function (CrmDeal $deal) use ($now): array {
            $updated = $deal->updated_at;

            return [
                'id' => (int) $deal->id,
                'title' => (string) $deal->title,
                'client' => $deal->client?->name,
                'stage' => $deal->pipelineStage?->name ?? $deal->stage->value,
                'amount' => round((float) $deal->amount, 2),
                'days_stale' => $updated === null ? null : (int) $updated->diffInDays($now),
                'sla_breached' => $deal->sla_breached_at !== null,
                'url' => route('crm.deals.index', ['q' => $deal->title]),
            ];
        })->all();

        return [
            'stale_days' => self::DEFAULT_STALE_DAYS,
            'count' => count($items),
            'items' => $items,
            'url' => route('crm.deals.index'),
            'sources' => [
                ['label' => __('Сделки CRM без движения'), 'url' => route('crm.deals.index')],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function clientHistory(Employee $asker, int $clientId): array
    {
        $this->assertPermission($asker, 'crm.view');
        $companyId = $this->companyId($asker);
        TenantGuard::ensureReference('crm_clients', $clientId, $asker);

        /** @var CrmClient $client */
        $client = CrmClient::query()
            ->where('company_id', $companyId)
            ->findOrFail($clientId);

        $deals = CrmDeal::query()
            ->where('company_id', $companyId)
            ->where('client_id', $clientId)
            ->with('pipelineStage')
            ->orderByDesc('id')
            ->limit(self::DEFAULT_LIMIT)
            ->get()
            ->map(static function (CrmDeal $deal): array {
                return [
                    'id' => (int) $deal->id,
                    'title' => (string) $deal->title,
                    'stage' => $deal->pipelineStage?->name ?? $deal->stage->value,
                    'amount' => round((float) $deal->amount, 2),
                    'url' => route('crm.deals.index', ['q' => $deal->title]),
                ];
            })
            ->all();

        $activities = CrmActivity::query()
            ->where('company_id', $companyId)
            ->where('client_id', $clientId)
            ->orderByDesc('id')
            ->limit(self::DEFAULT_LIMIT)
            ->get()
            ->map(static function (CrmActivity $activity) use ($clientId): array {
                return [
                    'id' => (int) $activity->id,
                    'subject' => (string) $activity->subject,
                    'kind' => $activity->kind->value,
                    'due_at' => $activity->due_at?->format('d.m.Y H:i'),
                    'completed' => $activity->completed_at !== null,
                    'url' => route('crm.activities.index', ['client_id' => $clientId]),
                ];
            })
            ->all();

        $items = [
            ['name' => (string) $client->name, 'url' => route('crm.clients.show', $client)],
        ];
        foreach ($deals as $deal) {
            $items[] = ['title' => $deal['title'], 'url' => $deal['url']];
        }
        foreach ($activities as $activity) {
            $items[] = ['title' => __('Событие: :subject', ['subject' => $activity['subject']]), 'url' => $activity['url']];
        }

        return [
            'client' => [
                'id' => (int) $client->id,
                'name' => (string) $client->name,
                'status' => $client->status->value,
                'url' => route('crm.clients.show', $client),
            ],
            'metrics' => $this->crm->clientMetrics($client),
            'deals' => $deals,
            'activities' => $activities,
            'items' => $items,
            'url' => route('crm.clients.show', $client),
            'sources' => [
                ['label' => __('Клиент CRM: :name', ['name' => $client->name]), 'url' => route('crm.clients.show', $client)],
                ['label' => __('Сделки CRM'), 'url' => route('crm.deals.index', ['q' => $client->name])],
            ],
        ];
    }

    /**
     * Готовит только текст: ни одной записи в CRM, уведомления и отправки.
     *
     * @return array<string, mixed>
     */
    public function followUpDraft(Employee $asker, int $clientId): array
    {
        $this->assertPermission($asker, 'crm.manage');
        $companyId = $this->companyId($asker);
        TenantGuard::ensureReference('crm_clients', $clientId, $asker);

        /** @var CrmClient $client */
        $client = CrmClient::query()
            ->where('company_id', $companyId)
            ->findOrFail($clientId);

        /** @var CrmDeal|null $deal */
        $deal = CrmDeal::query()
            ->where('company_id', $companyId)
            ->where('client_id', $clientId)
            ->open()
            ->orderByDesc('id')
            ->first();

        /** @var CrmActivity|null $activity */
        $activity = CrmActivity::query()
            ->where('company_id', $companyId)
            ->where('client_id', $clientId)
            ->orderByDesc('id')
            ->first();

        $lines = [__('Здравствуйте, :name!', ['name' => $client->name])];
        if ($deal !== null) {
            $lines[] = __('Хотел уточнить статус сделки «:title» и согласовать следующий шаг.', ['title' => $deal->title]);
        }
        if ($activity !== null) {
            $lines[] = __('Последнее событие: :subject.', ['subject' => $activity->subject]);
        }
        $lines[] = __('Если удобно, предлагаю короткий звонок на этой неделе.');

        return [
            'client' => [
                'id' => (int) $client->id,
                'name' => (string) $client->name,
                'url' => route('crm.clients.show', $client),
            ],
            'deal' => $deal === null ? null : [
                'id' => (int) $deal->id,
                'title' => (string) $deal->title,
                'url' => route('crm.deals.index', ['q' => $deal->title]),
            ],
            'draft' => implode(' ', $lines),
            'sent' => false,
            'message' => __('Черновик подготовлен: письмо или сообщение не отправлено.'),
            'confirm_url' => route('crm.clients.show', $client),
            'items' => [
                ['title' => __('Клиент CRM: :name', ['name' => $client->name]), 'url' => route('crm.clients.show', $client)],
            ],
            'sources' => [
                ['label' => __('Клиент CRM: :name', ['name' => $client->name]), 'url' => route('crm.clients.show', $client)],
            ],
        ];
    }

    private function assertPermission(Employee $asker, string $permission): void
    {
        if ($asker->user === null || $asker->company_id === null
            || $this->permissions->check($asker->user, $permission) === false) {
            abort(403, __('Недостаточно прав для данных CRM'));
        }
    }

    private function companyId(Employee $asker): int
    {
        return (int) $asker->company_id;
    }
}
