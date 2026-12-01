<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Models\Company;
use App\Models\Document;
use App\Models\DocumentCategory;
use App\Models\DocumentFolder;
use App\Models\DocumentTag;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DocumentOrganizationHttpTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Company $otherCompany;

    protected User $adminUser;

    protected Employee $adminEmployee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);

        $this->company = Company::create(['name' => 'Test Co', 'code' => 'testco']);
        $this->otherCompany = Company::create(['name' => 'Other Co', 'code' => 'otherco']);

        $this->adminUser = User::factory()->create();
        $this->adminEmployee = $this->employee('A-1', 'Админ', 'Админов', $this->adminUser->id, $this->company);
        EmployeeRole::create([
            'employee_id' => $this->adminEmployee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);
        $this->actingAs($this->adminUser);
    }

    protected function employee(string $no, string $first, string $last, ?int $userId = null, ?Company $company = null): Employee
    {
        return Employee::create([
            'company_id' => ($company ?? $this->company)->id,
            'user_id' => $userId ?? User::factory()->create()->id,
            'employee_no' => $no,
            'first_name' => $first,
            'last_name' => $last,
            'status' => 'active',
        ]);
    }

    public function test_folder_and_tag_crud(): void
    {
        $this->post('/documents/folders', ['name' => 'Архив', 'color' => '#206bc4'])
            ->assertRedirect()->assertSessionHas('status');
        $folder = DocumentFolder::query()->where('name', 'Архив')->sole();
        $this->assertSame($this->company->id, $folder->company_id);

        $this->patch('/documents/folders/'.$folder->id, ['name' => 'Архив 2', 'color' => null])
            ->assertRedirect()->assertSessionHas('status');
        $this->assertSame('Архив 2', $folder->fresh()->name);

        $this->post('/documents/tags', ['name' => 'Срочно', 'color' => '#f00'])
            ->assertRedirect()->assertSessionHas('status');
        $tag = DocumentTag::query()->where('name', 'Срочно')->sole();
        $this->assertSame($this->company->id, $tag->company_id);

        $this->delete('/documents/tags/'.$tag->id)->assertRedirect()->assertSessionHas('status');
        $this->assertDatabaseMissing('document_tags', ['id' => $tag->id]);
    }

    public function test_duplicate_folder_name_rejected(): void
    {
        DocumentFolder::create(['company_id' => $this->company->id, 'name' => 'X']);
        $this->from('/documents/templates')
            ->post('/documents/folders', ['name' => 'X'])
            ->assertRedirect('/documents/templates')
            ->assertSessionHasErrors('folder');
    }

    public function test_tenant_isolation_for_folders(): void
    {
        $otherFolder = DocumentFolder::create(['company_id' => $this->otherCompany->id, 'name' => 'Other']);

        // удаление чужой папки — 404/redirect с ошибкой, не удалено
        $response = $this->delete('/documents/folders/'.$otherFolder->id);
        $this->assertNotEquals(200, $response->getStatusCode());
        $this->assertDatabaseHas('document_folders', ['id' => $otherFolder->id]);
    }

    public function test_organize_document_links(): void
    {
        $category = DocumentCategory::create(['code' => 'ORG', 'name' => 'Орг']);
        $document = Document::create([
            'company_id' => $this->company->id,
            'author_id' => $this->adminEmployee->id,
            'category_id' => $category->id,
            'title' => 'Док с организацией',
            'document_number' => 'Д-2026-777777',
            'status' => 'draft',
            'confidentiality' => 'internal',
        ]);

        $folder = DocumentFolder::create(['company_id' => $this->company->id, 'name' => 'F1']);
        $tag = DocumentTag::create(['company_id' => $this->company->id, 'name' => 'T1']);
        $project = Project::create([
            'company_id' => $this->company->id,
            'code' => 'P1',
            'name' => 'Проект 1',
        ]);

        $this->post('/documents/'.$document->id.'/organize', [
            'folder_id' => $folder->id,
            'tag_ids' => [$tag->id],
            'project_id' => $project->id,
        ])->assertRedirect()->assertSessionHas('status');

        $document->refresh();
        $this->assertSame($folder->id, (int) $document->folder_id);
        $this->assertSame($project->id, (int) $document->project_id);
        $this->assertTrue($document->tags->contains('id', $tag->id));
    }

    public function test_organize_rejects_cross_tenant_reference(): void
    {
        $category = DocumentCategory::create(['code' => 'ORG2', 'name' => 'Орг2']);
        $document = Document::create([
            'company_id' => $this->company->id,
            'author_id' => $this->adminEmployee->id,
            'category_id' => $category->id,
            'title' => 'Док',
            'document_number' => 'Д-2026-777778',
            'status' => 'draft',
            'confidentiality' => 'internal',
        ]);

        $otherFolder = DocumentFolder::create(['company_id' => $this->otherCompany->id, 'name' => 'OF']);

        $this->from('/documents/'.$document->id)
            ->post('/documents/'.$document->id.'/organize', [
                'folder_id' => $otherFolder->id,
            ])
            ->assertRedirect('/documents/'.$document->id)
            ->assertSessionHasErrors('organization');

        $this->assertNull($document->fresh()->folder_id);
    }

    public function test_list_filter_by_folder_and_tag(): void
    {
        $category = DocumentCategory::create(['code' => 'LST', 'name' => 'Список']);
        $folder = DocumentFolder::create(['company_id' => $this->company->id, 'name' => 'F']);
        $tag = DocumentTag::create(['company_id' => $this->company->id, 'name' => 'T']);

        $docWith = Document::create([
            'company_id' => $this->company->id,
            'author_id' => $this->adminEmployee->id,
            'category_id' => $category->id,
            'title' => 'С папкой',
            'document_number' => 'Д-2026-888001',
            'status' => 'draft',
            'confidentiality' => 'internal',
            'folder_id' => $folder->id,
        ]);
        $docWith->tags()->attach($tag->id);

        Document::create([
            'company_id' => $this->company->id,
            'author_id' => $this->adminEmployee->id,
            'category_id' => $category->id,
            'title' => 'Без папки',
            'document_number' => 'Д-2026-888002',
            'status' => 'draft',
            'confidentiality' => 'internal',
        ]);

        $this->get('/documents?folder='.$folder->id)
            ->assertOk()
            ->assertSee('С папкой')
            ->assertDontSee('Без папки');

        $this->get('/documents?tag='.$tag->id)
            ->assertOk()
            ->assertSee('С папкой')
            ->assertDontSee('Без папки');
    }
}
