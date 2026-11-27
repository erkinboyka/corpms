<?php

declare(strict_types=1);

namespace App\Domains\Support\Services;

use App\Domains\Audit\Services\AuditService;
use App\Domains\Notifications\Services\NotificationService;
use App\Models\CrmClient;
use App\Models\Employee;
use App\Models\MarketingCampaign;
use App\Models\MarketingCampaignRecipient;
use App\Models\User;
use App\Shared\Enums\MarketingCampaignStatus;
use App\Shared\Enums\MarketingRecipientStatus;
use App\Support\NumberGenerator;
use App\Support\TenantGuard;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Планирование email-кампаний без реальной доставки.
 *
 * Сервис хранит аудиторию, текст и состояние подготовки; audit и in-app
 * уведомления показывают результат. Отправка писем, Telegram и transactional
 * outbox сознательно не реализованы.
 */
final class MarketingCampaignService
{
    public function __construct(
        protected AuditService $audit,
        protected NotificationService $notifications,
        protected NumberGenerator $numbers,
    ) {}

    /** @param array<string, mixed> $filters */
    public function campaigns(int $companyId, array $filters = []): LengthAwarePaginator
    {
        return MarketingCampaign::query()
            ->where('company_id', $companyId)
            ->when(isset($filters['status']) && $filters['status'] !== '' && $filters['status'] !== 'all', static fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['q']) && trim((string) $filters['q']) !== '', static fn ($query) => $query->where('name', 'like', '%'.trim((string) $filters['q']).'%'))
            ->orderByDesc('id')
            ->paginate($this->perPage($filters));
    }

    /** @param array<string, mixed> $filters */
    public function presentCampaigns(int $companyId, array $filters = []): array
    {
        $page = $this->campaigns($companyId, $filters);

        return [
            'items' => $page->getCollection()->map(fn (MarketingCampaign $campaign): array => $this->presentCampaign($campaign))->all(),
            'meta' => $this->meta($page),
        ];
    }

    /** @return array<string, mixed> */
    public function presentCampaign(MarketingCampaign $campaign): array
    {
        return [
            'id' => (int) $campaign->id,
            'number' => $campaign->number,
            'name' => $campaign->name,
            'status' => $campaign->status->value,
            'subject' => $campaign->subject,
            'body' => $campaign->body,
            'audience' => $campaign->audience ?? [],
            'scheduled_at' => $campaign->scheduled_at?->toIso8601String(),
            'recipients' => [
                'planned' => (int) $campaign->recipients()->where('status', MarketingRecipientStatus::Planned->value)->count(),
                'invalid' => (int) $campaign->recipients()->where('status', MarketingRecipientStatus::Invalid->value)->count(),
            ],
        ];
    }

    public function find(int $companyId, int $campaignId, ?Employee $me = null): MarketingCampaign
    {
        $campaign = MarketingCampaign::query()->where('company_id', $companyId)->findOrFail($campaignId);
        if ($me !== null) {
            TenantGuard::ensure($campaign, $me);
        }

        return $campaign->load('creator');
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(int $companyId, ?Employee $me, ?User $actor, array $input): MarketingCampaign
    {
        TenantGuard::ensureCompany($companyId, $me);
        $validated = $this->validate($input, true);
        $clients = $this->clients($companyId, $validated['audience']);

        $campaign = DB::transaction(function () use ($companyId, $actor, $validated, $clients): MarketingCampaign {
            $campaign = MarketingCampaign::query()->create([
                'company_id' => $companyId,
                'number' => $this->nextNumber($companyId),
                'name' => $validated['name'],
                'status' => MarketingCampaignStatus::Draft->value,
                'subject' => $validated['subject'] ?? null,
                'body' => $validated['body'] ?? null,
                'audience' => $clients->pluck('id')->map(static fn ($id): int => (int) $id)->all(),
                'scheduled_at' => $validated['scheduled_at'] ?? null,
                'created_by' => $actor?->id,
            ]);
            $this->syncRecipients($campaign, $clients);
            $this->audit->log(
                $actor,
                'marketing.campaign_created',
                'marketing_campaign',
                (int) $campaign->id,
                null,
                ['number' => $campaign->number, 'name' => $campaign->name],
                companyId: $companyId,
            );

            return $campaign;
        });

        return $campaign->load(['creator', 'recipients']);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(int $companyId, ?Employee $me, ?User $actor, MarketingCampaign $campaign, array $input): MarketingCampaign
    {
        TenantGuard::ensure($campaign, $me);
        if (! $campaign->status->isEditable()) {
            throw ValidationException::withMessages(['status' => __('Кампанию нельзя изменить после подготовки')]);
        }

        $validated = $this->validate($input, false);
        $clients = isset($validated['audience']) ? $this->clients($companyId, $validated['audience']) : null;
        $old = $this->presentCampaign($campaign);

        DB::transaction(function () use ($campaign, $validated, $clients): void {
            $attributes = array_intersect_key($validated, array_flip(['name', 'subject', 'body', 'scheduled_at']));
            if ($clients !== null) {
                $attributes['audience'] = $clients->pluck('id')->map(static fn ($id): int => (int) $id)->all();
            }
            if ($attributes !== []) {
                $campaign->update($attributes);
            }
            if ($clients !== null) {
                $this->syncRecipients($campaign, $clients);
            }
        });

        $this->audit->log(
            $actor,
            'marketing.campaign_updated',
            'marketing_campaign',
            (int) $campaign->id,
            $old,
            $this->presentCampaign($campaign->refresh()),
            companyId: $companyId,
        );

        return $campaign->load(['creator', 'recipients']);
    }

    public function prepare(int $companyId, ?Employee $me, ?User $actor, MarketingCampaign $campaign): MarketingCampaign
    {
        TenantGuard::ensure($campaign, $me);
        if (! $campaign->status->isEditable()) {
            throw ValidationException::withMessages(['status' => __('Кампания уже подготовлена или отменена')]);
        }
        if (trim((string) $campaign->subject) === '' || trim((string) $campaign->body) === '') {
            throw ValidationException::withMessages(['subject' => __('Укажите тему и текст кампании')]);
        }
        if ((int) $campaign->recipients()->where('status', MarketingRecipientStatus::Planned->value)->count() === 0) {
            throw ValidationException::withMessages(['audience' => __('Нет получателей с корректным email')]);
        }

        $old = $campaign->status->value;
        DB::transaction(static function () use ($campaign): void {
            $campaign->update(['status' => MarketingCampaignStatus::Prepared->value]);
        });

        $this->audit->log(
            $actor,
            'marketing.campaign_prepared',
            'marketing_campaign',
            (int) $campaign->id,
            ['status' => $old],
            ['status' => MarketingCampaignStatus::Prepared->value],
            companyId: $companyId,
        );

        $employee = $campaign->created_by === null
            ? null
            : Employee::query()->where('company_id', $companyId)->where('user_id', $campaign->created_by)->first();
        if ($employee !== null) {
            $this->notifications->notify(
                $employee,
                'marketing.prepared',
                __('Кампания подготовлена: :name', ['name' => $campaign->name]),
                __('Письма не отправлялись; требуется внешняя доставка.'),
                $campaign,
            );
        }

        return $campaign->load(['creator', 'recipients']);
    }

    public function cancel(int $companyId, ?Employee $me, ?User $actor, MarketingCampaign $campaign): MarketingCampaign
    {
        TenantGuard::ensure($campaign, $me);
        $old = $campaign->status->value;
        DB::transaction(static function () use ($campaign): void {
            $campaign->update(['status' => MarketingCampaignStatus::Cancelled->value]);
        });
        $this->audit->log(
            $actor,
            'marketing.campaign_cancelled',
            'marketing_campaign',
            (int) $campaign->id,
            ['status' => $old],
            ['status' => MarketingCampaignStatus::Cancelled->value],
            companyId: $companyId,
        );

        return $campaign->load(['creator', 'recipients']);
    }

    /** @return array<int, array<string, mixed>> */
    public function recipients(MarketingCampaign $campaign): array
    {
        return $campaign->recipients()->with('client')->orderBy('id')->get()->map(static fn (MarketingCampaignRecipient $recipient): array => [
            'id' => (int) $recipient->id,
            'client' => $recipient->client?->name,
            'email' => $recipient->email,
            'status' => $recipient->status->value,
        ])->all();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validate(array $input, bool $required): array
    {
        $name = $required ? 'required' : 'sometimes';

        return Validator::make($input, [
            'name' => [$name, 'string', 'max:120'],
            'subject' => ['sometimes', 'nullable', 'string', 'max:255'],
            'body' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'audience' => ['sometimes', 'array'],
            'audience.*' => ['integer', 'min:1'],
            'scheduled_at' => ['sometimes', 'nullable', 'date'],
        ])->validate();
    }

    /**
     * @param  array<mixed>  $ids
     * @return \Illuminate\Database\Eloquent\Collection<int, CrmClient>
     */
    private function clients(int $companyId, array $ids): \Illuminate\Database\Eloquent\Collection
    {
        $ids = array_values(array_unique(array_map(static fn ($id): int => (int) $id, $ids)));
        if ($ids === []) {
            return new \Illuminate\Database\Eloquent\Collection();
        }

        $clients = CrmClient::query()->where('company_id', $companyId)->whereIn('id', $ids)->get();
        if ($clients->count() !== count($ids)) {
            throw ValidationException::withMessages(['audience' => __('Клиент не найден в вашей компании')]);
        }

        return $clients;
    }

    /** @param \Illuminate\Database\Eloquent\Collection<int, CrmClient> $clients */
    private function syncRecipients(MarketingCampaign $campaign, \Illuminate\Database\Eloquent\Collection $clients): void
    {
        $campaign->recipients()->delete();
        foreach ($clients as $client) {
            $email = trim((string) ($client->email ?? ''));
            MarketingCampaignRecipient::query()->create([
                'company_id' => $campaign->company_id,
                'campaign_id' => $campaign->id,
                'client_id' => $client->id,
                'email' => $email,
                'status' => filter_var($email, FILTER_VALIDATE_EMAIL) === false
                    ? MarketingRecipientStatus::Invalid->value
                    : MarketingRecipientStatus::Planned->value,
            ]);
        }
    }

    private function nextNumber(int $companyId): string
    {
        $year = (int) now()->format('Y');
        $prefix = 'MC-'.$year.'-';
        $used = MarketingCampaign::query()
            ->where('company_id', $companyId)
            ->where('number', 'like', $prefix.'%')
            ->pluck('number');
        $next = $this->numbers->next('marketing_campaign:'.$companyId, $year, fn (): int => $this->numbers->maxSuffix($prefix, $used));

        return $prefix.str_pad((string) $next, 5, '0', STR_PAD_LEFT);
    }

    /** @param array<string, mixed> $filters */
    private function perPage(array $filters): int
    {
        return max(1, min(100, isset($filters['per_page']) ? (int) $filters['per_page'] : 25));
    }

    /** @param LengthAwarePaginator<MarketingCampaign> $page */
    private function meta(LengthAwarePaginator $page): array
    {
        return [
            'current_page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'last_page' => $page->lastPage(),
        ];
    }
}
