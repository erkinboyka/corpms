<?php

declare(strict_types=1);

namespace App\Domains\Crm\Services;

use App\Domains\Audit\Services\AuditService;
use App\Domains\Notifications\Services\NotificationService;
use App\Models\CrmActivity;
use App\Models\CrmClient;
use App\Models\CrmContact;
use App\Models\CrmDeal;
use App\Models\CrmLead;
use App\Models\CrmPipelineStage;
use App\Models\Employee;
use App\Models\User;
use App\Shared\Enums\CrmActivityKind;
use App\Shared\Enums\CrmClientKind;
use App\Shared\Enums\CrmClientStatus;
use App\Shared\Enums\CrmDealStage;
use App\Shared\Enums\CrmLeadSource;
use App\Shared\Enums\CrmLeadStatus;
use App\Support\TenantGuard;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * CRM business API: общие операции над клиентами, контактами, лидами,
 * сделками и активностями для публичного /api/v1.
 *
 * Вся проверка tenant-связей, аудит и уведомления живут здесь; контроллеры
 * отвечают только за HTTP-оболочку и идемпотентность.
 */
final class CrmApiService
{
    public function __construct(
        protected CrmService $crm,
        protected CrmPipelineService $pipeline,
        protected AuditService $audit,
        protected NotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validateClient(array $input, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return Validator::make($input, [
            'name' => [$required, 'string', 'max:255'],
            'kind' => [$required, Rule::enum(CrmClientKind::class)],
            'inn' => ['sometimes', 'nullable', 'string', 'max:32'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'website' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'status' => ['sometimes', Rule::enum(CrmClientStatus::class)],
            'owner_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ])->validate();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validateContact(array $input, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return Validator::make($input, [
            'first_name' => [$required, 'string', 'max:120'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'position' => ['sometimes', 'nullable', 'string', 'max:120'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'is_primary' => ['sometimes', 'boolean'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ])->validate();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validateLead(array $input, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return Validator::make($input, [
            'title' => [$required, 'string', 'max:255'],
            'source' => [$required, Rule::enum(CrmLeadSource::class)],
            'contact_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'status' => ['sometimes', Rule::in(['new', 'qualified', 'lost'])],
            'estimated_amount' => ['sometimes', 'numeric', 'min:0', 'max:999999999999'],
            'owner_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'client_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ])->validate();
    }

    /** @param array<string, mixed> $input */
    public function validateStage(array $input, int $companyId): CrmPipelineStage
    {
        $validated = Validator::make($input, [
            'stage' => ['sometimes', 'string', 'max:64'],
            'stage_code' => ['sometimes', 'string', 'max:64'],
        ])->validate();

        $code = (string) ($validated['stage_code'] ?? $validated['stage'] ?? '');
        if ($code === '') {
            throw ValidationException::withMessages(['stage' => __('Укажите стадию')]);
        }

        $stage = $this->pipeline->stageForCode($companyId, $code);
        if ($stage === null || ! $stage->is_active) {
            throw ValidationException::withMessages(['stage' => __('Неизвестная или неактивная стадия воронки')]);
        }

        return $stage;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validateDeal(array $input, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return Validator::make($input, [
            'title' => [$required, 'string', 'max:255'],
            'client_id' => [$required, 'integer', 'min:1'],
            'amount' => ['sometimes', 'numeric', 'min:0', 'max:999999999999'],
            'stage' => ['sometimes', 'string', 'max:64'],
            'stage_code' => ['sometimes', 'string', 'max:64'],
            'fields' => ['sometimes', 'array', 'max:100'],
            'fields.*' => ['nullable', static function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_scalar($value)) {
                    $fail(__('Значение поля воронки должно быть скалярным'));

                    return;
                }
                if (mb_strlen((string) $value) > 500) {
                    $fail(__('Значение поля воронки не может быть длиннее 500 символов'));
                }
            }],
            'probability' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'expected_close_date' => ['sometimes', 'nullable', 'date'],
            'owner_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ])->validate();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validateActivity(array $input, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return Validator::make($input, [
            'kind' => [$required, Rule::enum(CrmActivityKind::class)],
            'subject' => [$required, 'string', 'max:255'],
            'due_at' => ['sometimes', 'nullable', 'date'],
            'deal_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'lead_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'client_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'owner_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ])->validate();
    }

    /** @param array<string, mixed> $filters */
    public function clients(int $companyId, array $filters = []): LengthAwarePaginator
    {
        $search = trim((string) ($filters['q'] ?? ''));
        $status = (string) ($filters['status'] ?? 'active');

        if (! in_array($status, ['active', 'archived', 'all'], true)) {
            $status = 'active';
        }

        return CrmClient::query()
            ->where('company_id', $companyId)
            ->with('owner')
            ->withCount(['contacts', 'deals'])
            ->when($search !== '', static function ($query) use ($search): void {
                $query->where(static function ($sub) use ($search): void {
                    $sub->where('name', 'like', '%'.$search.'%')
                        ->orWhere('inn', 'like', '%'.$search.'%')
                        ->orWhere('phone', 'like', '%'.$search.'%')
                        ->orWhere('email', 'like', '%'.$search.'%');
                });
            })
            ->when($status !== 'all', static fn ($query) => $query->where('status', $status))
            ->orderBy('name')
            ->paginate($this->perPage($filters))
            ->withQueryString();
    }

    public function client(int $companyId, int $id): CrmClient
    {
        /** @var CrmClient $client */
        $client = CrmClient::query()
            ->where('company_id', $companyId)
            ->whereKey($id)
            ->firstOrFail();

        return $client;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function createClient(Employee $me, User $actor, array $validated): CrmClient
    {
        $companyId = (int) $me->company_id;
        $client = CrmClient::query()->create([
            'company_id' => $companyId,
            'name' => $validated['name'],
            'kind' => CrmClientKind::from((string) $validated['kind']),
            'inn' => $validated['inn'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'email' => $validated['email'] ?? null,
            'website' => $validated['website'] ?? null,
            'address' => $validated['address'] ?? null,
            'status' => isset($validated['status'])
                ? CrmClientStatus::from((string) $validated['status'])
                : CrmClientStatus::Active,
            'owner_id' => $this->reference($validated['owner_id'] ?? null, 'employees', $me),
            'notes' => $validated['notes'] ?? null,
            'created_by' => $actor->id,
        ]);

        $this->audit->log($actor, 'crm.client_created', 'crm_client', $client->id, null, [
            'name' => $client->name,
            'kind' => $client->kind->value,
            'status' => $client->status->value,
        ], null, $companyId);

        return $client;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function updateClient(Employee $me, User $actor, CrmClient $client, array $validated): CrmClient
    {
        TenantGuard::ensure($client, $me);
        $before = $this->clientSnapshot($client);

        $attributes = [];
        foreach (['name', 'inn', 'phone', 'email', 'website', 'address', 'notes'] as $field) {
            if (array_key_exists($field, $validated)) {
                $attributes[$field] = $validated[$field];
            }
        }
        if (array_key_exists('kind', $validated)) {
            $attributes['kind'] = CrmClientKind::from((string) $validated['kind']);
        }
        if (array_key_exists('status', $validated)) {
            $attributes['status'] = CrmClientStatus::from((string) $validated['status']);
        }
        if (array_key_exists('owner_id', $validated)) {
            $attributes['owner_id'] = $this->reference($validated['owner_id'], 'employees', $me);
        }

        $client->fill($attributes)->save();

        $this->audit->log($actor, 'crm.client_updated', 'crm_client', $client->id, $before, $this->clientSnapshot($client), null, (int) $client->company_id);

        return $client;
    }

    /** @param array<string, mixed> $filters */
    public function contacts(int $companyId, array $filters = []): LengthAwarePaginator
    {
        $search = trim((string) ($filters['q'] ?? ''));
        $clientId = isset($filters['client_id']) && is_numeric($filters['client_id']) ? (int) $filters['client_id'] : null;

        return CrmContact::query()
            ->where('company_id', $companyId)
            ->when($clientId !== null, static fn ($query) => $query->where('client_id', $clientId))
            ->when($search !== '', static function ($query) use ($search): void {
                $query->where(static function ($sub) use ($search): void {
                    $sub->where('first_name', 'like', '%'.$search.'%')
                        ->orWhere('last_name', 'like', '%'.$search.'%')
                        ->orWhere('phone', 'like', '%'.$search.'%')
                        ->orWhere('email', 'like', '%'.$search.'%');
                });
            })
            ->with('client')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate($this->perPage($filters))
            ->withQueryString();
    }

    public function contact(int $companyId, int $id): CrmContact
    {
        /** @var CrmContact $contact */
        $contact = CrmContact::query()
            ->where('company_id', $companyId)
            ->whereKey($id)
            ->firstOrFail();

        return $contact;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function createContact(Employee $me, User $actor, CrmClient $client, array $validated): CrmContact
    {
        TenantGuard::ensure($client, $me);

        if (($validated['is_primary'] ?? false) === true) {
            $client->contacts()->update(['is_primary' => false]);
        }

        $contact = $client->contacts()->create([
            'company_id' => (int) $client->company_id,
            'first_name' => $validated['first_name'],
            'last_name' => $validated['last_name'] ?? null,
            'position' => $validated['position'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'email' => $validated['email'] ?? null,
            'is_primary' => (bool) ($validated['is_primary'] ?? false),
            'notes' => $validated['notes'] ?? null,
        ]);

        $this->audit->log($actor, 'crm.contact_created', 'crm_contact', $contact->id, null, [
            'client_id' => $client->id,
            'name' => $contact->fullName(),
            'is_primary' => $contact->is_primary,
        ], null, (int) $client->company_id);

        return $contact;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function updateContact(Employee $me, User $actor, CrmContact $contact, array $validated): CrmContact
    {
        TenantGuard::ensure($contact, $me);
        $before = $this->contactSnapshot($contact);

        if (($validated['is_primary'] ?? false) === true) {
            CrmContact::query()
                ->where('company_id', $contact->company_id)
                ->where('client_id', $contact->client_id)
                ->whereKeyNot($contact->id)
                ->update(['is_primary' => false]);
        }

        $attributes = [];
        foreach (['first_name', 'last_name', 'position', 'phone', 'email', 'notes'] as $field) {
            if (array_key_exists($field, $validated)) {
                $attributes[$field] = $validated[$field];
            }
        }
        if (array_key_exists('is_primary', $validated)) {
            $attributes['is_primary'] = (bool) $validated['is_primary'];
        }

        $contact->fill($attributes)->save();

        $this->audit->log($actor, 'crm.contact_updated', 'crm_contact', $contact->id, $before, $this->contactSnapshot($contact), null, (int) $contact->company_id);

        return $contact;
    }

    public function deleteContact(Employee $me, User $actor, CrmContact $contact): void
    {
        TenantGuard::ensure($contact, $me);
        $before = $this->contactSnapshot($contact);
        $companyId = (int) $contact->company_id;
        $id = (int) $contact->id;

        $contact->delete();

        $this->audit->log($actor, 'crm.contact_deleted', 'crm_contact', $id, $before, null, null, $companyId);
    }

    /** @param array<string, mixed> $filters */
    public function leads(int $companyId, array $filters = []): LengthAwarePaginator
    {
        $search = trim((string) ($filters['q'] ?? ''));
        $status = (string) ($filters['status'] ?? 'open');
        $source = (string) ($filters['source'] ?? '');

        if (! in_array($status, ['open', 'new', 'qualified', 'converted', 'lost', 'all'], true)) {
            $status = 'open';
        }

        return CrmLead::query()
            ->where('company_id', $companyId)
            ->with(['client', 'owner'])
            ->when($status === 'open', static fn ($query) => $query->open())
            ->when($status !== 'open' && $status !== 'all', static fn ($query) => $query->where('status', $status))
            ->when($source !== '' && in_array($source, array_column(CrmLeadSource::cases(), 'value'), true), static fn ($query) => $query->where('source', $source))
            ->when($search !== '', static function ($query) use ($search): void {
                $query->where(static function ($sub) use ($search): void {
                    $sub->where('title', 'like', '%'.$search.'%')
                        ->orWhere('contact_name', 'like', '%'.$search.'%')
                        ->orWhere('phone', 'like', '%'.$search.'%')
                        ->orWhere('email', 'like', '%'.$search.'%');
                });
            })
            ->orderByDesc('id')
            ->paginate($this->perPage($filters))
            ->withQueryString();
    }

    public function lead(int $companyId, int $id): CrmLead
    {
        /** @var CrmLead $lead */
        $lead = CrmLead::query()
            ->where('company_id', $companyId)
            ->whereKey($id)
            ->firstOrFail();

        return $lead;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function createLead(Employee $me, User $actor, array $validated): CrmLead
    {
        $companyId = (int) $me->company_id;
        $lead = CrmLead::query()->create([
            'company_id' => $companyId,
            'title' => $validated['title'],
            'source' => CrmLeadSource::from((string) $validated['source']),
            'contact_name' => $validated['contact_name'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'email' => $validated['email'] ?? null,
            'status' => CrmLeadStatus::New,
            'estimated_amount' => $validated['estimated_amount'] ?? 0,
            'owner_id' => $this->reference($validated['owner_id'] ?? null, 'employees', $me),
            'client_id' => $this->reference($validated['client_id'] ?? null, 'crm_clients', $me),
            'notes' => $validated['notes'] ?? null,
            'created_by' => $actor->id,
        ]);

        $this->audit->log($actor, 'crm.lead_created', 'crm_lead', $lead->id, null, [
            'title' => $lead->title,
            'source' => $lead->source->value,
        ], null, $companyId);

        return $lead;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function updateLead(Employee $me, User $actor, CrmLead $lead, array $validated): CrmLead
    {
        TenantGuard::ensure($lead, $me);
        $before = $this->leadSnapshot($lead);

        $attributes = [];
        foreach (['title', 'contact_name', 'phone', 'email', 'estimated_amount', 'notes'] as $field) {
            if (array_key_exists($field, $validated)) {
                $attributes[$field] = $validated[$field];
            }
        }
        if (array_key_exists('source', $validated)) {
            $attributes['source'] = CrmLeadSource::from((string) $validated['source']);
        }
        if (array_key_exists('status', $validated)) {
            $attributes['status'] = CrmLeadStatus::from((string) $validated['status']);
        }
        if (array_key_exists('owner_id', $validated)) {
            $attributes['owner_id'] = $this->reference($validated['owner_id'], 'employees', $me);
        }
        if (array_key_exists('client_id', $validated)) {
            $attributes['client_id'] = $this->reference($validated['client_id'], 'crm_clients', $me);
        }

        $lead->fill($attributes)->save();

        $this->audit->log($actor, 'crm.lead_updated', 'crm_lead', $lead->id, $before, $this->leadSnapshot($lead), null, (int) $lead->company_id);

        return $lead;
    }

    public function qualifyLead(Employee $me, User $actor, CrmLead $lead): CrmLead
    {
        TenantGuard::ensure($lead, $me);

        if ($lead->status !== CrmLeadStatus::New) {
            throw ValidationException::withMessages(['status' => __('Квалифицировать можно только новый лид')]);
        }

        $lead->status = CrmLeadStatus::Qualified;
        $lead->save();

        $this->audit->log($actor, 'crm.lead_qualified', 'crm_lead', $lead->id, [
            'status' => CrmLeadStatus::New->value,
        ], [
            'status' => $lead->status->value,
        ], null, (int) $lead->company_id);

        return $lead;
    }

    public function loseLead(Employee $me, User $actor, CrmLead $lead): CrmLead
    {
        TenantGuard::ensure($lead, $me);

        if ($lead->status->isOpen() === false) {
            throw ValidationException::withMessages(['status' => __('Лид уже закрыт')]);
        }

        $from = $lead->status;
        $lead->status = CrmLeadStatus::Lost;
        $lead->save();

        $this->audit->log($actor, 'crm.lead_lost', 'crm_lead', $lead->id, [
            'status' => $from->value,
        ], [
            'status' => $lead->status->value,
        ], null, (int) $lead->company_id);

        return $lead;
    }

    public function convertLead(Employee $me, User $actor, CrmLead $lead): CrmDeal
    {
        TenantGuard::ensure($lead, $me);

        try {
            $deal = $this->crm->convertLead($lead, $me->id);
        } catch (LogicException $exception) {
            throw ValidationException::withMessages(['status' => $exception->getMessage()]);
        }

        $this->audit->log($actor, 'crm.lead_converted', 'crm_lead', $lead->id, [
            'status' => CrmLeadStatus::Converted->value,
        ], [
            'deal_id' => $deal->id,
            'client_id' => $deal->client_id,
        ], null, (int) $lead->company_id);

        $this->notifyOwner($me, $actor, $deal->owner, 'crm.lead_converted', __('Лид сконвертирован в сделку'), $deal->title, $deal);

        return $deal;
    }

    /** @param array<string, mixed> $filters */
    public function deals(int $companyId, array $filters = []): LengthAwarePaginator
    {
        $search = trim((string) ($filters['q'] ?? ''));
        $stageCode = (string) ($filters['stage_code'] ?? $filters['stage'] ?? '');
        $stage = $stageCode !== '' ? $this->pipeline->stageForCode($companyId, $stageCode) : null;
        $ownerId = isset($filters['owner_id']) && is_numeric($filters['owner_id']) ? (int) $filters['owner_id'] : null;

        return CrmDeal::query()
            ->where('company_id', $companyId)
            ->with(['client', 'owner', 'pipelineStage'])
            ->when($stage !== null, static function ($query) use ($stage): void {
                $query->where(static function ($sub) use ($stage): void {
                    $sub->where('pipeline_stage_id', $stage->id);
                    if ($stage->code === $stage->legacy_stage->value) {
                        $sub->orWhere(static function ($legacy) use ($stage): void {
                            $legacy->whereNull('pipeline_stage_id')->where('stage', $stage->legacy_stage->value);
                        });
                    }
                });
            })
            ->when($ownerId !== null, static fn ($query) => $query->where('owner_id', $ownerId))
            ->when($search !== '', static function ($query) use ($search): void {
                $query->where(static function ($sub) use ($search): void {
                    $sub->where('title', 'like', '%'.$search.'%')
                        ->orWhereHas('client', static fn ($client) => $client->where('name', 'like', '%'.$search.'%'));
                });
            })
            ->orderByDesc('amount')
            ->orderByDesc('id')
            ->paginate($this->perPage($filters))
            ->withQueryString();
    }

    public function deal(int $companyId, int $id): CrmDeal
    {
        /** @var CrmDeal $deal */
        $deal = CrmDeal::query()
            ->where('company_id', $companyId)
            ->whereKey($id)
            ->firstOrFail();

        return $deal;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function createDeal(Employee $me, User $actor, array $validated): CrmDeal
    {
        $companyId = (int) $me->company_id;
        $validated['client_id'] = $this->reference($validated['client_id'], 'crm_clients', $me);
        $validated['created_by'] = $actor->id;

        $deal = CrmDeal::query()->create($this->pipeline->prepareCreate($companyId, $me, $validated));
        $this->pipeline->reportDuplicates($deal, $this->pipeline->duplicates($deal), $actor);

        $this->audit->log($actor, 'crm.deal_created', 'crm_deal', $deal->id, null, [
            'title' => $deal->title,
            'amount' => (string) $deal->amount,
            'stage' => $deal->pipelineStage?->code ?? $deal->stage->value,
        ], null, $companyId);

        return $deal;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function updateDeal(Employee $me, User $actor, CrmDeal $deal, array $validated): CrmDeal
    {
        TenantGuard::ensure($deal, $me);
        $before = $this->dealSnapshot($deal);

        $attributes = [];
        foreach (['title', 'amount', 'probability', 'expected_close_date', 'notes'] as $field) {
            if (array_key_exists($field, $validated)) {
                $attributes[$field] = $validated[$field];
            }
        }
        if (array_key_exists('client_id', $validated)) {
            $attributes['client_id'] = $this->reference($validated['client_id'], 'crm_clients', $me);
        }
        if (array_key_exists('owner_id', $validated)) {
            $attributes['owner_id'] = $this->reference($validated['owner_id'], 'employees', $me);
        }
        if (array_key_exists('fields', $validated)) {
            $metadata = is_array($deal->metadata) ? $deal->metadata : [];
            $incoming = is_array($validated['fields']) ? $validated['fields'] : [];
            $attributes['metadata'] = $this->pipeline->validateFields((int) $me->company_id, [...$metadata, ...$incoming]);
        }

        $deal->fill($attributes)->save();
        $this->pipeline->recalculateScore($deal);
        $deal->save();

        $this->audit->log($actor, 'crm.deal_updated', 'crm_deal', $deal->id, $before, $this->dealSnapshot($deal), null, (int) $deal->company_id);

        return $deal;
    }

    public function moveDeal(Employee $me, User $actor, CrmDeal $deal, CrmPipelineStage $stage): CrmDeal
    {
        TenantGuard::ensure($deal, $me);
        $before = $deal->pipelineStage?->code ?? $deal->stage->value;

        $deal = $this->crm->moveDealToStage($deal, $stage);

        $this->audit->log($actor, 'crm.deal_moved', 'crm_deal', $deal->id, [
            'stage' => $before,
        ], [
            'stage' => $stage->code,
            'legacy_stage' => $deal->stage->value,
            'amount' => (string) $deal->amount,
        ], null, (int) $deal->company_id);

        return $deal;
    }

    /** @param array<string, mixed> $filters */
    public function activities(int $companyId, array $filters = []): LengthAwarePaginator
    {
        $tab = (string) ($filters['tab'] ?? 'all');
        $kind = (string) ($filters['kind'] ?? '');
        $ownerId = isset($filters['owner_id']) && is_numeric($filters['owner_id']) ? (int) $filters['owner_id'] : null;

        if (! in_array($tab, ['today', 'upcoming', 'overdue', 'done', 'all'], true)) {
            $tab = 'all';
        }

        $query = CrmActivity::query()
            ->where('company_id', $companyId)
            ->with(['deal.client', 'client', 'lead', 'owner'])
            ->when($kind !== '' && in_array($kind, array_column(CrmActivityKind::cases(), 'value'), true), static fn ($q) => $q->where('kind', $kind))
            ->when($ownerId !== null, static fn ($q) => $q->where('owner_id', $ownerId));

        match ($tab) {
            'today' => $query->pending()->whereDate('due_at', now()->toDateString())->orderBy('due_at'),
            'upcoming' => $query->pending()->where('due_at', '>', now()->endOfDay())->orderBy('due_at'),
            'overdue' => $query->pending()->whereNotNull('due_at')->where('due_at', '<', now())->orderBy('due_at'),
            'done' => $query->whereNotNull('completed_at')->orderByDesc('completed_at'),
            default => $query->orderByDesc('id'),
        };

        return $query->paginate($this->perPage($filters))->withQueryString();
    }

    public function activity(int $companyId, int $id): CrmActivity
    {
        /** @var CrmActivity $activity */
        $activity = CrmActivity::query()
            ->where('company_id', $companyId)
            ->whereKey($id)
            ->firstOrFail();

        return $activity;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function createActivity(Employee $me, User $actor, array $validated): CrmActivity
    {
        $dealId = $this->reference($validated['deal_id'] ?? null, 'crm_deals', $me);
        $leadId = $this->reference($validated['lead_id'] ?? null, 'crm_leads', $me);
        $clientId = $this->reference($validated['client_id'] ?? null, 'crm_clients', $me);

        if ($dealId === null && $leadId === null && $clientId === null) {
            throw ValidationException::withMessages([
                'deal_id' => __('Активность должна быть привязана к сделке, лиду или клиенту'),
            ]);
        }

        $companyId = (int) $me->company_id;
        $activity = CrmActivity::query()->create([
            'company_id' => $companyId,
            'kind' => CrmActivityKind::from((string) $validated['kind']),
            'subject' => $validated['subject'],
            'due_at' => $validated['due_at'] ?? null,
            'deal_id' => $dealId,
            'lead_id' => $leadId,
            'client_id' => $clientId,
            'owner_id' => $this->reference($validated['owner_id'] ?? null, 'employees', $me),
            'notes' => $validated['notes'] ?? null,
            'created_by' => $actor->id,
        ]);

        $this->audit->log($actor, 'crm.activity_created', 'crm_activity', $activity->id, null, [
            'subject' => $activity->subject,
            'kind' => $activity->kind->value,
        ], null, $companyId);

        $this->notifyOwner($me, $actor, $activity->owner, 'crm.activity_assigned', __('Новая активность CRM'), $activity->subject, $activity);

        return $activity;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function updateActivity(Employee $me, User $actor, CrmActivity $activity, array $validated): CrmActivity
    {
        TenantGuard::ensure($activity, $me);
        $before = $this->activitySnapshot($activity);

        $attributes = [];
        foreach (['subject', 'due_at', 'notes'] as $field) {
            if (array_key_exists($field, $validated)) {
                $attributes[$field] = $validated[$field];
            }
        }
        if (array_key_exists('kind', $validated)) {
            $attributes['kind'] = CrmActivityKind::from((string) $validated['kind']);
        }
        if (array_key_exists('owner_id', $validated)) {
            $attributes['owner_id'] = $this->reference($validated['owner_id'], 'employees', $me);
        }
        if (array_key_exists('deal_id', $validated)) {
            $attributes['deal_id'] = $this->reference($validated['deal_id'], 'crm_deals', $me);
        }
        if (array_key_exists('lead_id', $validated)) {
            $attributes['lead_id'] = $this->reference($validated['lead_id'], 'crm_leads', $me);
        }
        if (array_key_exists('client_id', $validated)) {
            $attributes['client_id'] = $this->reference($validated['client_id'], 'crm_clients', $me);
        }

        $activity->fill($attributes)->save();

        $this->audit->log($actor, 'crm.activity_updated', 'crm_activity', $activity->id, $before, $this->activitySnapshot($activity), null, (int) $activity->company_id);

        return $activity;
    }

    public function completeActivity(Employee $me, User $actor, CrmActivity $activity): CrmActivity
    {
        TenantGuard::ensure($activity, $me);
        $this->crm->completeActivity($activity);

        $this->audit->log($actor, 'crm.activity_completed', 'crm_activity', $activity->id, null, [
            'subject' => $activity->subject,
            'completed_at' => $activity->completed_at?->toIso8601String(),
        ], null, (int) $activity->company_id);

        return $activity;
    }

    public function reopenActivity(Employee $me, User $actor, CrmActivity $activity): CrmActivity
    {
        TenantGuard::ensure($activity, $me);
        $this->crm->reopenActivity($activity);

        $this->audit->log($actor, 'crm.activity_reopened', 'crm_activity', $activity->id, null, [
            'subject' => $activity->subject,
        ], null, (int) $activity->company_id);

        return $activity;
    }

    /** @return array<string, mixed> */
    public function presentClient(CrmClient $client): array
    {
        return [
            'id' => $client->id,
            'company_id' => $client->company_id,
            'name' => $client->name,
            'kind' => $client->kind->value,
            'inn' => $client->inn,
            'phone' => $client->phone,
            'email' => $client->email,
            'website' => $client->website,
            'address' => $client->address,
            'status' => $client->status->value,
            'owner_id' => $client->owner_id,
            'notes' => $client->notes,
            'created_at' => $client->created_at?->toIso8601String(),
            'updated_at' => $client->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function presentContact(CrmContact $contact): array
    {
        return [
            'id' => $contact->id,
            'company_id' => $contact->company_id,
            'client_id' => $contact->client_id,
            'first_name' => $contact->first_name,
            'last_name' => $contact->last_name,
            'position' => $contact->position,
            'phone' => $contact->phone,
            'email' => $contact->email,
            'is_primary' => $contact->is_primary,
            'notes' => $contact->notes,
            'created_at' => $contact->created_at?->toIso8601String(),
            'updated_at' => $contact->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function presentLead(CrmLead $lead): array
    {
        return [
            'id' => $lead->id,
            'company_id' => $lead->company_id,
            'title' => $lead->title,
            'source' => $lead->source->value,
            'contact_name' => $lead->contact_name,
            'phone' => $lead->phone,
            'email' => $lead->email,
            'status' => $lead->status->value,
            'estimated_amount' => (string) $lead->estimated_amount,
            'owner_id' => $lead->owner_id,
            'client_id' => $lead->client_id,
            'notes' => $lead->notes,
            'created_at' => $lead->created_at?->toIso8601String(),
            'updated_at' => $lead->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function presentDeal(CrmDeal $deal): array
    {
        return [
            'id' => $deal->id,
            'company_id' => $deal->company_id,
            'client_id' => $deal->client_id,
            'lead_id' => $deal->lead_id,
            'title' => $deal->title,
            'amount' => (string) $deal->amount,
            'stage' => $deal->stage->value,
            'stage_code' => $deal->pipelineStage?->code ?? $deal->stage->value,
            'pipeline_stage_id' => $deal->pipeline_stage_id === null ? null : (int) $deal->pipeline_stage_id,
            'probability' => $deal->probability,
            'score' => (int) $deal->score,
            'metadata' => is_array($deal->metadata) ? $deal->metadata : [],
            'sla_due_at' => $deal->sla_due_at?->toIso8601String(),
            'sla_breached_at' => $deal->sla_breached_at?->toIso8601String(),
            'expected_close_date' => $deal->expected_close_date?->toDateString(),
            'closed_at' => $deal->closed_at?->toDateString(),
            'owner_id' => $deal->owner_id,
            'notes' => $deal->notes,
            'created_at' => $deal->created_at?->toIso8601String(),
            'updated_at' => $deal->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function presentActivity(CrmActivity $activity): array
    {
        return [
            'id' => $activity->id,
            'company_id' => $activity->company_id,
            'deal_id' => $activity->deal_id,
            'lead_id' => $activity->lead_id,
            'client_id' => $activity->client_id,
            'kind' => $activity->kind->value,
            'subject' => $activity->subject,
            'due_at' => $activity->due_at?->toIso8601String(),
            'completed_at' => $activity->completed_at?->toIso8601String(),
            'owner_id' => $activity->owner_id,
            'notes' => $activity->notes,
            'created_at' => $activity->created_at?->toIso8601String(),
            'updated_at' => $activity->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function meta(LengthAwarePaginator $paginator, array $filters = []): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'filters' => array_intersect_key($filters, array_flip(['q', 'status', 'source', 'stage', 'stage_code', 'owner_id', 'client_id', 'kind', 'tab'])),
        ];
    }

    /** @return array<string, mixed> */
    private function clientSnapshot(CrmClient $client): array
    {
        return [
            'name' => $client->name,
            'kind' => $client->kind->value,
            'status' => $client->status->value,
            'owner_id' => $client->owner_id,
        ];
    }

    /** @return array<string, mixed> */
    private function contactSnapshot(CrmContact $contact): array
    {
        return [
            'client_id' => $contact->client_id,
            'name' => $contact->fullName(),
            'is_primary' => $contact->is_primary,
        ];
    }

    /** @return array<string, mixed> */
    private function leadSnapshot(CrmLead $lead): array
    {
        return [
            'title' => $lead->title,
            'status' => $lead->status->value,
            'owner_id' => $lead->owner_id,
        ];
    }

    /** @return array<string, mixed> */
    private function dealSnapshot(CrmDeal $deal): array
    {
        return [
            'title' => $deal->title,
            'amount' => (string) $deal->amount,
            'stage' => $deal->stage->value,
            'owner_id' => $deal->owner_id,
        ];
    }

    /** @return array<string, mixed> */
    private function activitySnapshot(CrmActivity $activity): array
    {
        return [
            'subject' => $activity->subject,
            'kind' => $activity->kind->value,
            'owner_id' => $activity->owner_id,
            'due_at' => $activity->due_at?->toIso8601String(),
        ];
    }

    /** Проверка FK из тела запроса: только records той же компании. */
    private function reference(mixed $id, string $table, Employee $me): ?int
    {
        if ($id === null || $id === '') {
            return null;
        }

        TenantGuard::ensureReference($table, (int) $id, $me);

        return (int) $id;
    }

    /** @param array<string, mixed> $filters */
    private function perPage(array $filters): int
    {
        $value = $filters['per_page'] ?? 25;

        return min(max(is_numeric($value) ? (int) $value : 25, 1), 100);
    }

    private function notifyOwner(
        Employee $me,
        User $actor,
        ?Employee $owner,
        string $type,
        string $title,
        ?string $body,
        object $subject,
    ): void {
        if ($owner === null || (int) $owner->id === (int) $me->id || (int) $owner->id === (int) $actor->id) {
            return;
        }

        $this->notifications->notify($owner, $type, $title, $body, $subject);
    }
}
