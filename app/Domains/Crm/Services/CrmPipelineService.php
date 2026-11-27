<?php

declare(strict_types=1);

namespace App\Domains\Crm\Services;

use App\Domains\Audit\Services\AuditService;
use App\Domains\Notifications\Services\NotificationService;
use App\Models\CrmDeal;
use App\Models\CrmPipelineField;
use App\Models\CrmPipelineRule;
use App\Models\CrmPipelineStage;
use App\Models\CrmPipelineTransition;
use App\Models\Employee;
use App\Models\User;
use App\Shared\Enums\CrmAssignmentStrategy;
use App\Shared\Enums\CrmDealStage;
use App\Shared\Enums\CrmPipelineFieldType;
use App\Shared\Enums\EmployeeStatus;
use App\Support\TenantGuard;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Единый источник правд для настраиваемой воронки CRM.
 *
 * Настраиваемые стадии хранятся рядом с legacy `crm_deals.stage`: последний
 * остаётся группирующей стадией для BI/AI/Sales, а канбан, переходы, поля,
 * скоринг, SLA и назначение работают через конфигурацию компании.
 */
final class CrmPipelineService
{
    public function __construct(
        protected AuditService $audit,
        protected NotificationService $notifications,
    ) {}

    /** @return array<string, array{code: string, name: string, probability: int, closed: bool, won: bool, sla_hours: int}> */
    private const DEFAULTS = [
        'new' => ['code' => 'new', 'name' => 'Новая', 'probability' => 10, 'closed' => false, 'won' => false, 'sla_hours' => 24],
        'qualification' => ['code' => 'qualification', 'name' => 'Квалификация', 'probability' => 25, 'closed' => false, 'won' => false, 'sla_hours' => 48],
        'proposal' => ['code' => 'proposal', 'name' => 'Предложение', 'probability' => 50, 'closed' => false, 'won' => false, 'sla_hours' => 72],
        'negotiation' => ['code' => 'negotiation', 'name' => 'Переговоры', 'probability' => 75, 'closed' => false, 'won' => false, 'sla_hours' => 72],
        'won' => ['code' => 'won', 'name' => 'Выиграна', 'probability' => 100, 'closed' => true, 'won' => true, 'sla_hours' => 0],
        'lost' => ['code' => 'lost', 'name' => 'Проиграна', 'probability' => 0, 'closed' => true, 'won' => false, 'sla_hours' => 0],
    ];

    public function ensureDefaults(int $companyId): CrmPipelineRule
    {
        return DB::transaction(function () use ($companyId): CrmPipelineRule {
            $rule = CrmPipelineRule::query()->firstOrCreate(
                ['company_id' => $companyId],
                [
                    'assignment_strategy' => CrmAssignmentStrategy::Manual,
                    'duplicate_window_days' => 30,
                    'match_title' => true,
                    'match_amount' => true,
                    'score_stage_weight' => 1,
                ],
            );

            foreach (array_values(self::DEFAULTS) as $position => $defaults) {
                CrmPipelineStage::query()->firstOrCreate(
                    ['company_id' => $companyId, 'code' => $defaults['code']],
                    [
                        'name' => $defaults['name'],
                        'sort_order' => $position,
                        'probability' => $defaults['probability'],
                        'legacy_stage' => CrmDealStage::from($defaults['code']),
                        'is_closed' => $defaults['closed'],
                        'is_won' => $defaults['won'],
                        'sla_hours' => $defaults['sla_hours'],
                        'is_active' => true,
                    ],
                );
            }

            return $rule;
        });
    }

    public function rules(int $companyId): CrmPipelineRule
    {
        return $this->ensureDefaults($companyId);
    }

    /** @return Collection<int, CrmPipelineStage> */
    public function stages(int $companyId): Collection
    {
        $this->ensureDefaults($companyId);

        return CrmPipelineStage::query()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /** @return Collection<int, CrmPipelineStage> */
    public function allStages(int $companyId): Collection
    {
        $this->ensureDefaults($companyId);

        return CrmPipelineStage::query()
            ->where('company_id', $companyId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    public function initialStage(int $companyId): CrmPipelineStage
    {
        $stage = $this->stages($companyId)->first();
        if ($stage === null) {
            throw new \LogicException(__('В воронке нет активных стадий'));
        }

        return $stage;
    }

    public function stageForCode(int $companyId, string $code): ?CrmPipelineStage
    {
        $this->ensureDefaults($companyId);

        return CrmPipelineStage::query()
            ->where('company_id', $companyId)
            ->where('code', $code)
            ->first();
    }

    public function stage(int $companyId, int $id): CrmPipelineStage
    {
        $this->ensureDefaults($companyId);

        /** @var CrmPipelineStage $stage */
        $stage = CrmPipelineStage::query()
            ->where('company_id', $companyId)
            ->whereKey($id)
            ->firstOrFail();

        return $stage;
    }

    /** @return Collection<int, CrmPipelineField> */
    public function fields(int $companyId): Collection
    {
        $this->ensureDefaults($companyId);

        return CrmPipelineField::query()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /** @return Collection<int, CrmPipelineField> */
    public function allFields(int $companyId): Collection
    {
        $this->ensureDefaults($companyId);

        return CrmPipelineField::query()
            ->where('company_id', $companyId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /**
     * Переход разрешён, если для текущей стадии не настроено ни одного
     * ограничения (обратная совместимость) или пара явно разрешена.
     */
    public function assertTransition(CrmDeal $deal, CrmPipelineStage $target): void
    {
        $companyId = (int) $deal->company_id;
        if ((int) $target->company_id !== $companyId) {
            throw ValidationException::withMessages(['stage' => __('Стадия принадлежит другой компании')]);
        }

        $current = $deal->pipelineStage;
        if ($current === null && $deal->stage !== null) {
            $current = $this->stageForCode($companyId, $deal->stage->value);
        }
        if ($current === null || (int) $current->id === (int) $target->id) {
            return;
        }

        $configured = CrmPipelineTransition::query()
            ->where('company_id', $companyId)
            ->where('from_stage_id', $current->id)
            ->exists();
        if (! $configured) {
            return;
        }

        $allowed = CrmPipelineTransition::query()
            ->where('company_id', $companyId)
            ->where('from_stage_id', $current->id)
            ->where('to_stage_id', $target->id)
            ->exists();
        if (! $allowed) {
            throw ValidationException::withMessages(['stage' => __('Переход в эту стадию запрещён настройками воронки')]);
        }
    }

    /**
     * Синхронизация настраиваемой и legacy-стадии, скоринга и SLA.
     * Вызывается только внутри транзакции вызывающего сервиса.
     */
    public function applyToDeal(CrmDeal $deal, CrmPipelineStage $stage, bool $resetProbability = false): void
    {
        if ((int) $stage->company_id !== (int) $deal->company_id) {
            throw ValidationException::withMessages(['stage' => __('Стадия принадлежит другой компании')]);
        }

        $deal->pipeline_stage_id = (int) $stage->id;
        $deal->stage = $stage->legacy_stage;

        if ($stage->is_closed) {
            $deal->closed_at = now()->toDateString();
        } elseif ($deal->closed_at !== null) {
            $deal->closed_at = null;
        }

        if ($resetProbability || $stage->is_closed || (int) $deal->probability === 0 || (int) $deal->probability === 100) {
            $deal->probability = (int) $stage->probability;
        }

        if ($stage->sla_hours > 0 && ! $stage->is_closed) {
            $deal->sla_due_at = now()->addHours((int) $stage->sla_hours);
            $deal->sla_breached_at = null;
        } else {
            $deal->sla_due_at = null;
            $deal->sla_breached_at = null;
        }

        $this->recalculateScore($deal, $stage);
    }

    public function recalculateScore(CrmDeal $deal, ?CrmPipelineStage $stage = null): int
    {
        $companyId = (int) $deal->company_id;
        $rules = $this->rules($companyId);
        $stage ??= $deal->pipelineStage ?? $this->stageForCode($companyId, $deal->stage?->value ?? '');

        $score = $stage === null ? 0 : (float) $stage->probability * (float) $rules->score_stage_weight;
        $metadata = is_array($deal->metadata) ? $deal->metadata : [];

        foreach ($this->fields($companyId) as $field) {
            $weight = (float) $field->score_weight;
            if ($weight <= 0 || ! array_key_exists($field->code, $metadata)) {
                continue;
            }

            $value = $metadata[$field->code];
            $filled = match ($field->type) {
                CrmPipelineFieldType::Boolean => filter_var($value, FILTER_VALIDATE_BOOL),
                CrmPipelineFieldType::Number => is_numeric($value) && (float) $value != 0.0,
                default => is_string($value) && trim($value) !== '',
            };

            if ($filled) {
                $score += $weight;
            }
        }

        $deal->score = (int) round(min(100, max(0, $score)));

        return $deal->score;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>  attest values for crm_deals.metadata
     */
    public function validateFields(int $companyId, array $input): array
    {
        $this->ensureDefaults($companyId);
        $active = $this->fields($companyId);

        $rules = [];
        foreach ($active as $field) {
            $fieldRules = $field->is_required ? ['required'] : ['sometimes', 'nullable'];
            $fieldRules[] = match ($field->type) {
                CrmPipelineFieldType::Number => 'numeric',
                CrmPipelineFieldType::Date => 'date',
                CrmPipelineFieldType::Boolean => 'boolean',
                CrmPipelineFieldType::Select => Rule::in(is_array($field->options) ? $field->options : []),
                CrmPipelineFieldType::Text => 'string|max:500',
            };
            $rules[$field->code] = $fieldRules;
        }

        $validated = Validator::make($input, $rules, [], [])->validate();
        $normalized = [];

        foreach ($active as $field) {
            if (! array_key_exists($field->code, $validated) || $validated[$field->code] === null || $validated[$field->code] === '') {
                continue;
            }

            $value = $validated[$field->code];
            $normalized[$field->code] = $field->type === CrmPipelineFieldType::Boolean
                ? filter_var($value, FILTER_VALIDATE_BOOL)
                : $value;
        }

        return $normalized;
    }

    /**
     * Атрибуты новой сделки: стадия, назначение, метаданные, скоринг и SLA.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public function prepareCreate(int $companyId, Employee $me, array $validated): array
    {
        $rules = $this->rules($companyId);
        $stageCode = (string) ($validated['stage_code'] ?? $validated['stage'] ?? '');
        $stage = $stageCode !== '' ? $this->stageForCode($companyId, $stageCode) : null;
        if ($stageCode !== '' && $stage === null) {
            throw ValidationException::withMessages(['stage' => __('Неизвестная стадия воронки')]);
        }
        $stage ??= $this->initialStage($companyId);

        $metadata = $this->validateFields($companyId, is_array($validated['fields'] ?? null) ? $validated['fields'] : []);
        $ownerId = $validated['owner_id'] ?? null;
        if ($ownerId === null || $ownerId === '') {
            $ownerId = $this->assignOwner($me, $rules);
        } else {
            TenantGuard::ensureReference('employees', (int) $ownerId, $me);
            $ownerId = (int) $ownerId;
        }

        $deal = new CrmDeal([
            'company_id' => $companyId,
            'client_id' => (int) $validated['client_id'],
            'title' => (string) $validated['title'],
            'amount' => $validated['amount'] ?? 0,
            'probability' => (int) $stage->probability,
            'owner_id' => $ownerId,
            'expected_close_date' => $validated['expected_close_date'] ?? null,
            'notes' => $validated['notes'] ?? null,
            'metadata' => $metadata,
            'created_by' => $validated['created_by'] ?? null,
        ]);
        $this->applyToDeal($deal, $stage, true);

        if (array_key_exists('probability', $validated) && $validated['probability'] !== null) {
            $deal->probability = (int) $validated['probability'];
            $this->recalculateScore($deal, $stage);
        }

        return $deal->attributesToArray();
    }

    private function assignOwner(Employee $me, CrmPipelineRule $rules): ?int
    {
        if (! in_array($rules->assignment_strategy, [CrmAssignmentStrategy::Owner, CrmAssignmentStrategy::RoundRobin], true)) {
            return null;
        }

        $companyId = (int) $me->company_id;

        if ($rules->assignment_strategy === CrmAssignmentStrategy::Owner) {
            $ownerId = $rules->default_owner_id === null ? null : (int) $rules->default_owner_id;
            if ($ownerId !== null && ! Employee::query()->where('company_id', $companyId)->whereKey($ownerId)->exists()) {
                return null;
            }

            return $ownerId;
        }

        $candidates = Employee::query()
            ->where('company_id', $companyId)
            ->where('status', EmployeeStatus::Active)
            ->whereHas('roles.permissions', static function ($query): void {
                $query->whereIn('permissions.slug', ['crm.deals.manage', 'crm.manage']);
            })
            ->orderBy('id')
            ->get();

        if ($candidates->isEmpty()) {
            return null;
        }

        $loads = CrmDeal::query()
            ->where('company_id', $companyId)
            ->whereNotIn('stage', [CrmDealStage::Won->value, CrmDealStage::Lost->value])
            ->selectRaw('owner_id, COUNT(*) as deals_count')
            ->groupBy('owner_id')
            ->pluck('deals_count', 'owner_id');

        return (int) $candidates
            ->sort(static function (Employee $left, Employee $right) use ($loads): int {
                $byLoad = (int) ($loads[(int) $left->id] ?? 0) <=> (int) ($loads[(int) $right->id] ?? 0);

                return $byLoad !== 0 ? $byLoad : (int) $left->id <=> (int) $right->id;
            })
            ->first()
            ->id;
    }

    /** @return Collection<int, CrmDeal> */
    public function duplicates(CrmDeal $deal): Collection
    {
        $rules = $this->rules((int) $deal->company_id);
        if (! $rules->match_title && ! $rules->match_amount) {
            return collect();
        }

        $candidates = CrmDeal::query()
            ->where('company_id', $deal->company_id)
            ->whereKeyNot($deal->id)
            ->where('client_id', $deal->client_id)
            ->whereNotIn('stage', [CrmDealStage::Won->value, CrmDealStage::Lost->value])
            ->where('created_at', '>=', now()->subDays((int) $rules->duplicate_window_days))
            ->with('client')
            ->limit(200)
            ->get();

        $title = Str::squish(Str::lower((string) $deal->title));
        $amount = (float) $deal->amount;

        return $candidates->filter(static function (CrmDeal $candidate) use ($rules, $title, $amount): bool {
            if ($rules->match_title && Str::squish(Str::lower((string) $candidate->title)) !== $title) {
                return false;
            }
            if ($rules->match_amount && abs((float) $candidate->amount - $amount) > max(1.0, $amount * 0.01)) {
                return false;
            }

            return true;
        })->values();
    }

    /** @param Collection<int, CrmDeal> $duplicates */
    public function reportDuplicates(CrmDeal $deal, Collection $duplicates, ?User $actor): void
    {
        if ($duplicates->isEmpty()) {
            return;
        }

        $companyId = (int) $deal->company_id;
        $this->audit->log($actor, 'crm.deal_duplicate_detected', 'crm_deal', $deal->id, null, [
            'duplicates' => $duplicates->pluck('id')->all(),
            'title' => $deal->title,
        ], null, $companyId);

        if ($deal->owner !== null) {
            $this->notifications->notify(
                $deal->owner,
                'crm.deal_duplicate_detected',
                __('Возможный дубль сделки'),
                $deal->title,
                $deal,
            );
        }
    }

    /** Уведомление о закрытии сделки в настраиваемой стадии. */
    public function notifyStageChange(CrmDeal $deal, CrmPipelineStage $stage): void
    {
        if (! $stage->is_closed || $deal->owner === null) {
            return;
        }

        $won = $stage->is_won || $stage->legacy_stage === CrmDealStage::Won;

        $this->notifications->notify(
            $deal->owner,
            $won ? 'crm.deal_won' : 'crm.deal_lost',
            $won ? __('Сделка выиграна') : __('Сделка проиграна'),
            $deal->title,
            $deal,
        );
    }

    public function markBreached(int $companyId): int
    {
        $this->ensureDefaults($companyId);

        return CrmDeal::query()
            ->where('company_id', $companyId)
            ->whereNotNull('sla_due_at')
            ->whereNull('sla_breached_at')
            ->whereNotIn('stage', [CrmDealStage::Won->value, CrmDealStage::Lost->value])
            ->where('sla_due_at', '<', now())
            ->update(['sla_breached_at' => now()]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function validateStageInput(int $companyId, array $input, ?int $ignoreId = null): array
    {
        return Validator::make($input, [
            'code' => [
                'required', 'string', 'max:64', 'regex:/^[a-z0-9_:-]+$/',
                Rule::unique('crm_pipeline_stages', 'code')->where(static fn ($query) => $query->where('company_id', $companyId))->ignore($ignoreId),
            ],
            'name' => ['required', 'string', 'max:120'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
            'probability' => ['required', 'integer', 'min:0', 'max:100'],
            'legacy_stage' => ['required', Rule::enum(CrmDealStage::class)],
            'is_closed' => ['sometimes', 'boolean'],
            'is_won' => ['sometimes', 'boolean'],
            'sla_hours' => ['sometimes', 'integer', 'min:0', 'max:8760'],
            'is_active' => ['sometimes', 'boolean'],
        ])->validate();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function saveStage(int $companyId, Employee $me, User $actor, ?int $id, array $input): CrmPipelineStage
    {
        $this->ensureDefaults($companyId);
        $stage = $id === null ? new CrmPipelineStage(['company_id' => $companyId]) : $this->stage($companyId, $id);
        if ($id !== null) {
            TenantGuard::ensure($stage, $me);
        }

        $validated = $this->validateStageInput($companyId, $input, $id);
        $before = $stage->exists ? [
            'code' => $stage->code,
            'name' => $stage->name,
            'probability' => $stage->probability,
            'is_closed' => $stage->is_closed,
        ] : null;

        $stage->fill([
            'company_id' => $companyId,
            'code' => $validated['code'],
            'name' => $validated['name'],
            'sort_order' => $validated['sort_order'] ?? ($stage->sort_order ?? 0),
            'probability' => (int) $validated['probability'],
            'legacy_stage' => CrmDealStage::from((string) $validated['legacy_stage']),
            'is_closed' => (bool) ($validated['is_closed'] ?? false),
            'is_won' => (bool) ($validated['is_won'] ?? false),
            'sla_hours' => (int) ($validated['sla_hours'] ?? 0),
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ])->save();

        $this->audit->log($actor, 'crm.pipeline_stage_saved', 'crm_pipeline_stage', $stage->id, $before, [
            'code' => $stage->code,
            'name' => $stage->name,
            'probability' => $stage->probability,
            'is_closed' => $stage->is_closed,
        ], null, $companyId);

        return $stage;
    }

    public function toggleStage(int $companyId, Employee $me, User $actor, int $id): CrmPipelineStage
    {
        $stage = $this->stage($companyId, $id);
        TenantGuard::ensure($stage, $me);

        if ($stage->is_active && CrmPipelineStage::query()->where('company_id', $companyId)->where('is_active', true)->count() <= 1) {
            throw ValidationException::withMessages(['is_active' => __('В воронке должна остаться хотя бы одна активная стадия')]);
        }

        $before = $stage->is_active;
        $stage->is_active = ! $before;
        $stage->save();

        $this->audit->log($actor, 'crm.pipeline_stage_toggled', 'crm_pipeline_stage', $stage->id, [
            'is_active' => $before,
        ], [
            'is_active' => $stage->is_active,
        ], null, $companyId);

        return $stage;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function saveField(int $companyId, Employee $me, User $actor, ?int $id, array $input): CrmPipelineField
    {
        $this->ensureDefaults($companyId);
        $field = $id === null ? new CrmPipelineField(['company_id' => $companyId]) : $this->field($companyId, $id);
        if ($id !== null) {
            TenantGuard::ensure($field, $me);
        }

        $validated = Validator::make($input, [
            'code' => [
                'required', 'string', 'max:64', 'regex:/^[a-z0-9_:-]+$/',
                Rule::unique('crm_pipeline_fields', 'code')->where(static fn ($query) => $query->where('company_id', $companyId))->ignore($id),
            ],
            'label' => ['required', 'string', 'max:120'],
            'type' => ['required', Rule::enum(CrmPipelineFieldType::class)],
            'options' => ['sometimes', 'nullable', 'array', 'max:50'],
            'options.*' => ['string', 'max:120'],
            'is_required' => ['sometimes', 'boolean'],
            'score_weight' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['sometimes', 'boolean'],
        ])->validate();

        $type = CrmPipelineFieldType::from((string) $validated['type']);
        $options = is_array($validated['options'] ?? null) ? array_values($validated['options']) : [];
        if ($type === CrmPipelineFieldType::Select && $options === []) {
            throw ValidationException::withMessages(['options' => __('Для списка нужны варианты')]);
        }

        $field->fill([
            'company_id' => $companyId,
            'code' => $validated['code'],
            'label' => $validated['label'],
            'type' => $type,
            'options' => $options,
            'is_required' => (bool) ($validated['is_required'] ?? false),
            'score_weight' => $validated['score_weight'] ?? 0,
            'sort_order' => $validated['sort_order'] ?? ($field->sort_order ?? 0),
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ])->save();

        $this->recalculateAllScores($companyId);
        $this->audit->log($actor, 'crm.pipeline_field_saved', 'crm_pipeline_field', $field->id, null, [
            'code' => $field->code,
            'type' => $field->type->value,
            'score_weight' => (string) $field->score_weight,
        ], null, $companyId);

        return $field;
    }

    public function field(int $companyId, int $id): CrmPipelineField
    {
        /** @var CrmPipelineField $field */
        $field = CrmPipelineField::query()
            ->where('company_id', $companyId)
            ->whereKey($id)
            ->firstOrFail();

        return $field;
    }

    public function toggleField(int $companyId, Employee $me, User $actor, int $id): CrmPipelineField
    {
        $field = $this->field($companyId, $id);
        TenantGuard::ensure($field, $me);

        $before = $field->is_active;
        $field->is_active = ! $before;
        $field->save();

        $this->recalculateAllScores($companyId);
        $this->audit->log($actor, 'crm.pipeline_field_toggled', 'crm_pipeline_field', $field->id, [
            'is_active' => $before,
        ], [
            'is_active' => $field->is_active,
        ], null, $companyId);

        return $field;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function saveRules(int $companyId, Employee $me, User $actor, array $input): CrmPipelineRule
    {
        $rules = $this->rules($companyId);
        $ownerId = null;
        if (! empty($input['default_owner_id'])) {
            TenantGuard::ensureReference('employees', (int) $input['default_owner_id'], $me);
            $ownerId = (int) $input['default_owner_id'];
        }

        $validated = Validator::make($input, [
            'assignment_strategy' => ['required', Rule::enum(CrmAssignmentStrategy::class)],
            'duplicate_window_days' => ['required', 'integer', 'min:1', 'max:365'],
            'match_title' => ['required', 'boolean'],
            'match_amount' => ['required', 'boolean'],
            'score_stage_weight' => ['required', 'numeric', 'min:0', 'max:2'],
        ])->validate();

        $before = [
            'assignment_strategy' => $rules->assignment_strategy->value,
            'duplicate_window_days' => $rules->duplicate_window_days,
        ];
        $rules->fill([
            'assignment_strategy' => CrmAssignmentStrategy::from((string) $validated['assignment_strategy']),
            'default_owner_id' => $ownerId,
            'duplicate_window_days' => (int) $validated['duplicate_window_days'],
            'match_title' => (bool) $validated['match_title'],
            'match_amount' => (bool) $validated['match_amount'],
            'score_stage_weight' => $validated['score_stage_weight'],
        ])->save();

        $this->recalculateAllScores($companyId);
        $this->audit->log($actor, 'crm.pipeline_rules_saved', 'crm_pipeline_rule', $rules->id, $before, [
            'assignment_strategy' => $rules->assignment_strategy->value,
            'duplicate_window_days' => $rules->duplicate_window_days,
        ], null, $companyId);

        return $rules;
    }

    /**
     * Полная замена разрешённых переходов. Пустой список = переходы не ограничены.
     *
     * @param  list<array{from: string, to: string}>  $pairs
     */
    public function syncTransitions(int $companyId, Employee $me, User $actor, array $pairs): void
    {
        $this->ensureDefaults($companyId);
        $validated = Validator::make(['transitions' => $pairs], [
            'transitions' => ['sometimes', 'array', 'max:200'],
            'transitions.*.from' => ['required', 'string', 'max:64'],
            'transitions.*.to' => ['required', 'string', 'max:64'],
        ])->validate();
        $pairs = $validated['transitions'] ?? [];

        $stages = $this->allStages($companyId)->keyBy('code');
        $resolved = [];

        foreach ($pairs as $pair) {
            $from = (string) ($pair['from'] ?? '');
            $to = (string) ($pair['to'] ?? '');
            if (! $stages->has($from) || ! $stages->has($to)) {
                throw ValidationException::withMessages(['transitions' => __('Неизвестная стадия в правиле перехода')]);
            }
            $resolved[] = [
                'company_id' => $companyId,
                'from_stage_id' => (int) $stages->get($from)->id,
                'to_stage_id' => (int) $stages->get($to)->id,
            ];
        }

        DB::transaction(function () use ($companyId, $resolved, $actor): void {
            CrmPipelineTransition::query()->where('company_id', $companyId)->delete();
            foreach ($resolved as $row) {
                CrmPipelineTransition::query()->create($row);
            }

            $this->audit->log($actor, 'crm.pipeline_transitions_synced', 'crm_pipeline_transition', null, null, [
                'count' => count($resolved),
            ], null, $companyId);
        });
    }

    /** @return Collection<int, CrmPipelineTransition> */
    public function transitions(int $companyId): Collection
    {
        $this->ensureDefaults($companyId);

        return CrmPipelineTransition::query()
            ->where('company_id', $companyId)
            ->with(['fromStage', 'toStage'])
            ->orderBy('id')
            ->get();
    }

    private function recalculateAllScores(int $companyId): void
    {
        CrmDeal::query()
            ->where('company_id', $companyId)
            ->with('pipelineStage')
            ->chunkById(200, function (Collection $deals): void {
                foreach ($deals as $deal) {
                    $this->recalculateScore($deal);
                    $deal->save();
                }
            });
    }

    /** @return array<string, mixed> */
    public function presentStage(CrmPipelineStage $stage): array
    {
        return [
            'id' => (int) $stage->id,
            'code' => $stage->code,
            'name' => $stage->name,
            'sort_order' => (int) $stage->sort_order,
            'probability' => (int) $stage->probability,
            'legacy_stage' => $stage->legacy_stage->value,
            'is_closed' => $stage->is_closed,
            'is_won' => $stage->is_won,
            'sla_hours' => (int) $stage->sla_hours,
            'is_active' => $stage->is_active,
        ];
    }

    /** @return array<string, mixed> */
    public function presentField(CrmPipelineField $field): array
    {
        return [
            'id' => (int) $field->id,
            'code' => $field->code,
            'label' => $field->label,
            'type' => $field->type->value,
            'options' => is_array($field->options) ? array_values($field->options) : [],
            'is_required' => $field->is_required,
            'score_weight' => (string) $field->score_weight,
            'sort_order' => (int) $field->sort_order,
            'is_active' => $field->is_active,
        ];
    }

    /** @return array<string, mixed> */
    public function presentRules(CrmPipelineRule $rules): array
    {
        return [
            'assignment_strategy' => $rules->assignment_strategy->value,
            'default_owner_id' => $rules->default_owner_id === null ? null : (int) $rules->default_owner_id,
            'duplicate_window_days' => (int) $rules->duplicate_window_days,
            'match_title' => $rules->match_title,
            'match_amount' => $rules->match_amount,
            'score_stage_weight' => (string) $rules->score_stage_weight,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function presentTransitions(int $companyId): array
    {
        return $this->transitions($companyId)
            ->map(static fn (CrmPipelineTransition $transition): array => [
                'id' => (int) $transition->id,
                'from' => $transition->fromStage?->code,
                'to' => $transition->toStage?->code,
            ])
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    public function presentConfig(int $companyId): array
    {
        return [
            'stages' => $this->allStages($companyId)->map(fn (CrmPipelineStage $stage): array => $this->presentStage($stage))->values()->all(),
            'fields' => $this->allFields($companyId)->map(fn (CrmPipelineField $field): array => $this->presentField($field))->values()->all(),
            'rules' => $this->presentRules($this->rules($companyId)),
            'transitions' => $this->presentTransitions($companyId),
        ];
    }
}
