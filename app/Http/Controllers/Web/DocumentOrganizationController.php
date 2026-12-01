<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Documents\Services\DocumentOrganizationService;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\DocumentFolder;
use App\Models\DocumentTag;
use App\Support\TenantGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use LogicException;

/**
 * DOC-02: папки, теги и связи документа с CRM/проектом.
 *
 * Маршруты справочников закрыты documents.categories.manage, привязка
 * документа — documents.edit (сервис дополнительно проверяет own/department
 * scope и компанию). Все мутации пишут аудит внутри сервиса.
 */
class DocumentOrganizationController extends Controller
{
    public function __construct(
        protected DocumentOrganizationService $organization,
    ) {}

    public function storeFolder(Request $request): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'color' => ['nullable', 'string', 'max:16'],
        ]);

        try {
            $folder = $this->organization->createFolder($me, $validated);
        } catch (LogicException $exception) {
            return back()->withErrors(['folder' => $exception->getMessage()])->withInput();
        }

        return back()->with('status', __('Папка «').$folder->name.__('» создана'));
    }

    public function updateFolder(Request $request, DocumentFolder $folder): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensureReference('document_folders', (int) $folder->id, $me);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'color' => ['nullable', 'string', 'max:16'],
        ]);

        try {
            $updated = $this->organization->updateFolder($me, $folder, $validated);
        } catch (LogicException $exception) {
            return back()->withErrors(['folder' => $exception->getMessage()])->withInput();
        }

        return back()->with('status', __('Папка «').$updated->name.__('» обновлена'));
    }

    public function destroyFolder(Request $request, DocumentFolder $folder): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensureReference('document_folders', (int) $folder->id, $me);

        $name = $folder->name;
        $this->organization->deleteFolder($me, $folder);

        return back()->with('status', __('Папка «').$name.__('» удалена, документы остались без папки'));
    }

    public function storeTag(Request $request): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'color' => ['nullable', 'string', 'max:16'],
        ]);

        try {
            $tag = $this->organization->createTag($me, $validated);
        } catch (LogicException $exception) {
            return back()->withErrors(['tag' => $exception->getMessage()])->withInput();
        }

        return back()->with('status', __('Тег «').$tag->name.__('» создан'));
    }

    public function updateTag(Request $request, DocumentTag $tag): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensureReference('document_tags', (int) $tag->id, $me);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'color' => ['nullable', 'string', 'max:16'],
        ]);

        try {
            $updated = $this->organization->updateTag($me, $tag, $validated);
        } catch (LogicException $exception) {
            return back()->withErrors(['tag' => $exception->getMessage()])->withInput();
        }

        return back()->with('status', __('Тег «').$updated->name.__('» обновлён'));
    }

    public function destroyTag(Request $request, DocumentTag $tag): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensureReference('document_tags', (int) $tag->id, $me);

        $name = $tag->name;
        $this->organization->deleteTag($me, $tag);

        return back()->with('status', __('Тег «').$name.__('» удалён'));
    }

    public function organize(Request $request, Document $document): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensureDocument($document, $me);

        $validated = $request->validate([
            'folder_id' => ['nullable', 'integer'],
            'crm_client_id' => ['nullable', 'integer'],
            'crm_deal_id' => ['nullable', 'integer'],
            'project_id' => ['nullable', 'integer'],
            'tag_ids' => ['nullable', 'array'],
            'tag_ids.*' => ['integer'],
        ]);

        try {
            $this->organization->organize($me, $document, $validated);
        } catch (LogicException $exception) {
            return back()->withErrors(['organization' => $exception->getMessage()])->withInput();
        }

        return back()->with('status', __('Связи и папка документа обновлены'));
    }
}
