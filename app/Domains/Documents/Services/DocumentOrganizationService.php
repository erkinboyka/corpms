<?php

declare(strict_types=1);

namespace App\Domains\Documents\Services;

use App\Domains\Audit\Services\AuditService;
use App\Models\CrmClient;
use App\Models\CrmDeal;
use App\Models\Document;
use App\Models\DocumentFolder;
use App\Models\DocumentTag;
use App\Models\Employee;
use App\Models\Project;
use App\Support\PermissionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * DOC-02: папки, теги и связи документа с CRM/проектом.
 *
 * Все операции tenant-scoped по company_id сотрудника. Управление
 * справочниками требует documents.categories.manage, привязка документа —
 * documents.edit с учётом own/department scope. Мутации пишут аудит.
 */
class DocumentOrganizationService
{
    public function __construct(
        protected AuditService $audit,
        protected PermissionService $permissions,
    ) {}

    /** @return Collection<int, DocumentFolder> */
    public function folders(int $companyId): Collection
    {
        return DocumentFolder::query()
            ->where('company_id', $companyId)
            ->withCount('documents')
            ->orderBy('name')
            ->get();
    }

    /** @return Collection<int, DocumentTag> */
    public function tags(int $companyId): Collection
    {
        return DocumentTag::query()
            ->where('company_id', $companyId)
            ->withCount('documents')
            ->orderBy('name')
            ->get();
    }

    public function createFolder(Employee $actor, array $data): DocumentFolder
    {
        $this->ensureCanManage($actor);

        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw new LogicException(__('Укажите название папки'));
        }

        $exists = DocumentFolder::query()
            ->where('company_id', $actor->company_id)
            ->where('name', $name)
            ->exists();
        if ($exists) {
            throw new LogicException(__('Папка с таким названием уже существует'));
        }

        try {
            $folder = DocumentFolder::query()->create([
                'company_id' => $actor->company_id,
                'name' => $name,
                'color' => $this->normalizeColor($data['color'] ?? null),
                'created_by' => $actor->user?->id,
            ]);
        } catch (QueryException) {
            throw new LogicException(__('Папка с таким названием уже существует'));
        }

        $this->audit->log($actor->user, 'document_folder.created', 'document_folder', $folder->id, null, [
            'name' => $folder->name,
        ]);

        return $folder;
    }

    public function updateFolder(Employee $actor, DocumentFolder $folder, array $data): DocumentFolder
    {
        $this->ensureCanManage($actor);
        $this->ensureFolder($actor, $folder);

        $name = trim((string) ($data['name'] ?? $folder->name));
        if ($name === '') {
            throw new LogicException(__('Укажите название папки'));
        }

        $duplicate = DocumentFolder::query()
            ->where('company_id', $actor->company_id)
            ->where('name', $name)
            ->whereKeyNot($folder->id)
            ->exists();
        if ($duplicate) {
            throw new LogicException(__('Папка с таким названием уже существует'));
        }

        $old = ['name' => $folder->name, 'color' => $folder->color];
        $folder->update([
            'name' => $name,
            'color' => $this->normalizeColor($data['color'] ?? $folder->color),
        ]);

        $this->audit->log($actor->user, 'document_folder.updated', 'document_folder', $folder->id, $old, [
            'name' => $folder->name,
            'color' => $folder->color,
        ]);

        return $folder;
    }

    public function deleteFolder(Employee $actor, DocumentFolder $folder): void
    {
        $this->ensureCanManage($actor);
        $this->ensureFolder($actor, $folder);

        DB::transaction(function () use ($actor, $folder): void {
            Document::query()
                ->where('company_id', $actor->company_id)
                ->where('folder_id', $folder->id)
                ->update(['folder_id' => null]);

            $this->audit->log($actor->user, 'document_folder.deleted', 'document_folder', $folder->id, [
                'name' => $folder->name,
            ], null);

            $folder->delete();
        });
    }

    public function createTag(Employee $actor, array $data): DocumentTag
    {
        $this->ensureCanManage($actor);

        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw new LogicException(__('Укажите название тега'));
        }

        $exists = DocumentTag::query()
            ->where('company_id', $actor->company_id)
            ->where('name', $name)
            ->exists();
        if ($exists) {
            throw new LogicException(__('Тег с таким названием уже существует'));
        }

        try {
            $tag = DocumentTag::query()->create([
                'company_id' => $actor->company_id,
                'name' => $name,
                'color' => $this->normalizeColor($data['color'] ?? null),
                'created_by' => $actor->user?->id,
            ]);
        } catch (QueryException) {
            throw new LogicException(__('Тег с таким названием уже существует'));
        }

        $this->audit->log($actor->user, 'document_tag.created', 'document_tag', $tag->id, null, [
            'name' => $tag->name,
        ]);

        return $tag;
    }

    public function updateTag(Employee $actor, DocumentTag $tag, array $data): DocumentTag
    {
        $this->ensureCanManage($actor);
        $this->ensureTag($actor, $tag);

        $name = trim((string) ($data['name'] ?? $tag->name));
        if ($name === '') {
            throw new LogicException(__('Укажите название тега'));
        }

        $duplicate = DocumentTag::query()
            ->where('company_id', $actor->company_id)
            ->where('name', $name)
            ->whereKeyNot($tag->id)
            ->exists();
        if ($duplicate) {
            throw new LogicException(__('Тег с таким названием уже существует'));
        }

        $old = ['name' => $tag->name, 'color' => $tag->color];
        $tag->update([
            'name' => $name,
            'color' => $this->normalizeColor($data['color'] ?? $tag->color),
        ]);

        $this->audit->log($actor->user, 'document_tag.updated', 'document_tag', $tag->id, $old, [
            'name' => $tag->name,
            'color' => $tag->color,
        ]);

        return $tag;
    }

    public function deleteTag(Employee $actor, DocumentTag $tag): void
    {
        $this->ensureCanManage($actor);
        $this->ensureTag($actor, $tag);

        DB::transaction(function () use ($actor, $tag): void {
            $tag->documents()->detach();

            $this->audit->log($actor->user, 'document_tag.deleted', 'document_tag', $tag->id, [
                'name' => $tag->name,
            ], null);

            $tag->delete();
        });
    }

    /**
     * Привязка документа к папке, тегам, клиенту/сделке CRM и проекту.
     * Отсутствующий ключ означает «не менять»; null очищает значение.
     */
    public function organize(Employee $actor, Document $document, array $data): Document
    {
        $this->ensureCanEdit($actor, $document);

        return DB::transaction(function () use ($actor, $document, $data): Document {
            $locked = Document::query()->lockForUpdate()->findOrFail($document->id);

            $folderId = array_key_exists('folder_id', $data) ? $this->resolveFolderId($actor, $data['folder_id']) : $locked->folder_id;
            $clientId = array_key_exists('crm_client_id', $data) ? $this->resolveClientId($actor, $data['crm_client_id']) : $locked->crm_client_id;
            $dealId = array_key_exists('crm_deal_id', $data) ? $this->resolveDealId($actor, $data['crm_deal_id']) : $locked->crm_deal_id;
            $projectId = array_key_exists('project_id', $data) ? $this->resolveProjectId($actor, $data['project_id']) : $locked->project_id;

            if ($clientId !== null && $dealId !== null) {
                $deal = CrmDeal::query()->find($dealId);
                if ($deal !== null && (int) $deal->client_id !== (int) $clientId) {
                    throw new LogicException(__('Выбранная сделка относится к другому клиенту'));
                }
            }

            $tags = null;
            if (array_key_exists('tag_ids', $data)) {
                $tags = $this->resolveTagIds($actor, $data['tag_ids']);
            }

            $old = [
                'folder_id' => $locked->folder_id,
                'crm_client_id' => $locked->crm_client_id,
                'crm_deal_id' => $locked->crm_deal_id,
                'project_id' => $locked->project_id,
                'tag_ids' => $locked->tags()->pluck('document_tags.id')->all(),
            ];

            $locked->update([
                'folder_id' => $folderId,
                'crm_client_id' => $clientId,
                'crm_deal_id' => $dealId,
                'project_id' => $projectId,
            ]);

            if ($tags !== null) {
                $locked->tags()->sync($tags);
            }

            $document->forceFill($locked->only(['folder_id', 'crm_client_id', 'crm_deal_id', 'project_id']));

            $this->audit->log($actor->user, 'document.organized', 'document', $locked->id, $old, [
                'folder_id' => $folderId,
                'crm_client_id' => $clientId,
                'crm_deal_id' => $dealId,
                'project_id' => $projectId,
                'tag_ids' => $tags ?? $old['tag_ids'],
            ]);

            return $locked;
        });
    }

    /** @return array<int, int> */
    protected function resolveTagIds(Employee $actor, mixed $value): array
    {
        $ids = collect(is_array($value) ? $value : [])
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $found = DocumentTag::query()
            ->where('company_id', $actor->company_id)
            ->whereIn('id', $ids->all())
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        if (count($found) !== $ids->count()) {
            throw new LogicException(__('Некоторые теги не найдены в вашей компании'));
        }

        return $found;
    }

    protected function resolveFolderId(Employee $actor, mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $folder = DocumentFolder::query()
            ->where('company_id', $actor->company_id)
            ->whereKey((int) $value)
            ->first();

        if ($folder === null) {
            throw new LogicException(__('Папка не найдена'));
        }

        return (int) $folder->id;
    }

    protected function resolveClientId(Employee $actor, mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $client = CrmClient::query()
            ->where('company_id', $actor->company_id)
            ->whereKey((int) $value)
            ->first();

        if ($client === null) {
            throw new LogicException(__('Клиент CRM не найден'));
        }

        return (int) $client->id;
    }

    protected function resolveDealId(Employee $actor, mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $deal = CrmDeal::query()
            ->where('company_id', $actor->company_id)
            ->whereKey((int) $value)
            ->first();

        if ($deal === null) {
            throw new LogicException(__('Сделка CRM не найдена'));
        }

        return (int) $deal->id;
    }

    protected function resolveProjectId(Employee $actor, mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $project = Project::query()
            ->where('company_id', $actor->company_id)
            ->whereKey((int) $value)
            ->first();

        if ($project === null) {
            throw new LogicException(__('Проект не найден'));
        }

        return (int) $project->id;
    }

    protected function ensureCanManage(Employee $actor): void
    {
        if ($actor->user === null || $this->permissions->check($actor->user, 'documents.categories.manage') === false) {
            throw new AuthorizationException(__('Нет права управлять папками и тегами'));
        }
    }

    protected function ensureCanEdit(Employee $actor, Document $document): void
    {
        if ((int) $document->company_id !== (int) $actor->company_id) {
            throw new AuthorizationException(__('Документ другой компании'));
        }

        $user = $actor->user;
        if ($user === null) {
            throw new AuthorizationException(__('Нет учётной записи'));
        }

        $scope = $this->permissions->can($user, 'documents.edit');
        if ($scope === false) {
            throw new AuthorizationException(__('Нет права редактировать документ'));
        }

        if ($scope->value === 'own' && (int) $document->author_id !== (int) $actor->id) {
            throw new AuthorizationException(__('Можно изменять только свои документы'));
        }

        if ($scope->value === 'department'
            && (int) $document->author_id !== (int) $actor->id
            && (int) $document->department_id !== (int) $actor->department_id) {
            throw new AuthorizationException(__('Документ другого отдела'));
        }
    }

    protected function ensureFolder(Employee $actor, DocumentFolder $folder): void
    {
        if ((int) $folder->company_id !== (int) $actor->company_id) {
            throw new AuthorizationException(__('Папка другой компании'));
        }
    }

    protected function ensureTag(Employee $actor, DocumentTag $tag): void
    {
        if ((int) $tag->company_id !== (int) $actor->company_id) {
            throw new AuthorizationException(__('Тег другой компании'));
        }
    }

    protected function normalizeColor(mixed $value): ?string
    {
        $color = trim((string) ($value ?? ''));

        return preg_match('/^#[0-9a-fA-F]{6}$/', $color) === 1 ? strtolower($color) : null;
    }
}
