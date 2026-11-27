<?php

declare(strict_types=1);

namespace Tests\Feature\Lms;

use App\Domains\Lms\Services\LrsClient;
use App\Models\BumiTutorMessage;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\LmsActivity;
use App\Models\LmsAssignment;
use App\Models\LmsCourse;
use App\Models\LmsEnrollment;
use App\Models\LmsLesson;
use App\Models\LmsLessonProgress;
use App\Models\LmsScormPackage;
use App\Models\LmsSubmission;
use App\Models\LmsXapiStatement;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** P2-3: SCORM/CAPTIVATE импорт, xAPI/LRS и оценка освоения Bumi. */
class LmsInteropTest extends TestCase
{
    use RefreshDatabase;

    protected Company $companyA;

    protected Company $companyB;

    protected User $manager;

    protected Employee $managerEmployee;

    protected User $learner;

    protected Employee $learnerEmployee;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        config([
            'lms.lrs.endpoint' => 'https://lrs.test',
            'lms.lrs.key' => 'lrs-key',
            'lms.lrs.secret' => 'lrs-secret',
            'lms.scorm.upload_path' => 'lms/scorm-test',
            'lms.scorm.max_mb' => 25,
            'lms.captivate.max_mb' => 50,
            'lms.mastery.pass_score' => 80,
        ]);

        $this->seed(RbacSeeder::class);
        $this->companyA = Company::create(['name' => 'Interop A', 'code' => 'interop-a']);
        $this->companyB = Company::create(['name' => 'Interop B', 'code' => 'interop-b']);

        $this->managerEmployee = $this->employee($this->companyA, 'IP-1', 'Наставник', 'Интероп', 'manager@example.test', 'super_admin');
        $this->manager = $this->managerEmployee->user;
        $this->learnerEmployee = $this->employee($this->companyA, 'IP-2', 'Ученик', 'Интероп', 'learner@example.test', 'employee');
        $this->learner = $this->learnerEmployee->user;
    }

    protected function employee(
        Company $company,
        string $no,
        string $first,
        string $last,
        string $email,
        ?string $roleSlug = 'employee',
    ): Employee {
        $user = User::factory()->create(['email' => $email]);
        $employee = Employee::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'employee_no' => $no,
            'first_name' => $first,
            'last_name' => $last,
            'email' => $email,
            'status' => 'active',
        ]);

        if ($roleSlug !== null) {
            EmployeeRole::create([
                'employee_id' => $employee->id,
                'role_id' => Role::query()->where('slug', $roleSlug)->value('id'),
            ]);
        }

        return $employee;
    }

    protected function scormXml(string $title = 'Курс SCORM'): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<manifest identifier="pkg1" version="1.3" xmlns="http://www.imsproject.org/xsd/imscp_rootv1p1p2">'
            .'<organizations><organization identifier="org1"><title>'.htmlspecialchars($title, ENT_XML1).'</title>'
            .'<item identifier="i1" identifierref="r1"><title>Урок один</title></item>'
            .'<item identifier="i2" identifierref="r2"><title>Урок два</title></item>'
            .'</organization></organizations>'
            .'<resources>'
            .'<resource identifier="r1" adlcp:scormtype="sco" xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_rootv1p2" href="one/index.html"><file href="one/index.html"/></resource>'
            .'<resource identifier="r2" href="two/index.html"><file href="two/index.html"/></resource>'
            .'</resources></manifest>';
    }

    protected function captivateXml(string $title = 'Курс CAPTIVATE'): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<project title="'.htmlspecialchars($title, ENT_XML1).'" version="12" launch="index.html">'
            .'<item title="Введение" href="slide1.html"/>'
            .'<item title="Практика" href="slide2.html"/>'
            .'</project>';
    }

    protected function course(Company $company, string $title = 'Учебный курс'): LmsCourse
    {
        return LmsCourse::create([
            'company_id' => $company->id,
            'title' => $title,
            'status' => 'draft',
            'created_by' => $this->managerEmployee->id,
        ]);
    }

    public function test_scorm_import_creates_course_lessons_metadata_and_audit(): void
    {
        $this->actingAs($this->manager)
            ->post('/lms/interop/imports/run', [
                'type' => 'scorm',
                'file' => UploadedFile::fake()->createWithContent('imsmanifest.xml', $this->scormXml()),
            ])
            ->assertRedirect();

        $package = LmsScormPackage::query()->firstOrFail();
        $this->assertSame($this->companyA->id, (int) $package->company_id);
        $this->assertSame('one/index.html', $package->entry_url);
        $this->assertSame('1.3', $package->version);
        $this->assertSame('Курс SCORM', $package->course->title);
        $this->assertSame(2, $package->course->lessons()->count());
        $this->assertDatabaseHas('lms_activities', [
            'company_id' => $this->companyA->id,
            'type' => 'scorm_import',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'company_id' => $this->companyA->id,
            'action' => 'lms.scorm.imported',
        ]);
        Storage::disk('local')->assertExists($package->manifest_path);

        $this->get('/lms/interop/imports')->assertOk()->assertSee('Курс SCORM');
        $this->get('/lms/interop/imports/'.$package->id)->assertOk()->assertSee('one/index.html');
    }

    public function test_captivate_import_updates_existing_course_and_audits(): void
    {
        $course = $this->course($this->companyA, 'Старое название');

        $this->actingAs($this->manager)
            ->post('/lms/interop/imports/run', [
                'type' => 'captivate',
                'course_id' => $course->id,
                'file' => UploadedFile::fake()->createWithContent('project.xml', $this->captivateXml()),
            ])
            ->assertRedirect();

        $package = LmsScormPackage::query()->firstOrFail();
        $this->assertSame($course->id, (int) $package->course_id);
        $this->assertStringContainsString('captivate-', $package->manifest_path);
        $this->assertSame('Курс CAPTIVATE', $course->fresh()->title);
        $this->assertSame(['Введение', 'Практика'], $course->lessons()->orderBy('sort_order')->pluck('title')->all());
        $this->assertDatabaseHas('audit_logs', [
            'company_id' => $this->companyA->id,
            'action' => 'lms.captivate.imported',
        ]);
        $this->assertDatabaseHas('lms_activities', [
            'company_id' => $this->companyA->id,
            'type' => 'captivate_import',
        ]);
    }

    public function test_invalid_and_oversized_manifests_are_rejected(): void
    {
        $this->actingAs($this->manager)
            ->post('/lms/interop/imports/run', [
                'type' => 'scorm',
                'file' => UploadedFile::fake()->createWithContent('imsmanifest.xml', 'это не xml'),
            ])
            ->assertSessionHasErrors('file');

        config(['lms.scorm.max_mb' => 1]);
        $this->post('/lms/interop/imports/run', [
            'type' => 'scorm',
            'file' => UploadedFile::fake()->createWithContent('imsmanifest.xml', str_repeat('x', 2 * 1024 * 1024)),
        ])->assertStatus(422);

        $this->assertSame(0, LmsScormPackage::query()->count());
        $this->assertSame(0, LmsCourse::query()->count());
    }

    public function test_xapi_emission_is_idempotent_and_uses_basic_auth(): void
    {
        $course = $this->course($this->companyA, 'xAPI курс');
        $lesson = LmsLesson::create([
            'company_id' => $this->companyA->id,
            'course_id' => $course->id,
            'title' => 'Урок xAPI',
            'is_required' => true,
            'sort_order' => 1,
        ]);

        $this->actingAs($this->learner)->post('/lms/courses/'.$course->id.'/enroll')->assertRedirect();
        $this->post('/lms/lessons/'.$lesson->id.'/progress')->assertRedirect();

        Http::fake(['https://lrs.test/*' => Http::response([], 200)]);
        $this->postJson('/lms/interop/lessons/'.$lesson->id.'/xapi')
            ->assertOk()->assertJsonPath('sent', true);
        $this->postJson('/lms/interop/lessons/'.$lesson->id.'/xapi')
            ->assertOk()->assertJsonPath('sent', true);

        $this->assertSame(1, LmsXapiStatement::query()->count());
        $this->assertNotNull(LmsXapiStatement::query()->firstOrFail()->sent_at);
        $this->assertSame(1, LmsActivity::query()->where('type', 'xapi_sent')->count());
        Http::assertSentCount(1);
        Http::assertSent(static function (ClientRequest $request): bool {
            return str_contains($request->url(), '/statements')
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('lrs-key:lrs-secret'))
                && $request->hasHeader('X-Experience-API-Version', '1.0.3');
        });
    }

    public function test_failed_xapi_delivery_is_logged_and_retried_without_duplicate(): void
    {
        $course = $this->course($this->companyA, 'xAPI retry');
        $lesson = LmsLesson::create([
            'company_id' => $this->companyA->id,
            'course_id' => $course->id,
            'title' => 'Урок retry',
            'is_required' => true,
            'sort_order' => 1,
        ]);

        $this->actingAs($this->learner)->post('/lms/courses/'.$course->id.'/enroll')->assertRedirect();
        $this->post('/lms/lessons/'.$lesson->id.'/progress')->assertRedirect();

        Http::fake(['https://lrs.test/*' => Http::sequence()->push('ошибка LRS', 500)->push([], 204)]);

        $this->postJson('/lms/interop/lessons/'.$lesson->id.'/xapi')
            ->assertOk()->assertJsonPath('sent', false);
        $this->assertNull(LmsXapiStatement::query()->firstOrFail()->sent_at);
        $this->assertDatabaseHas('audit_logs', [
            'company_id' => $this->companyA->id,
            'action' => 'lms.xapi.failed',
        ]);

        $this->postJson('/lms/interop/lessons/'.$lesson->id.'/xapi')
            ->assertOk()->assertJsonPath('sent', true);
        $this->assertSame(1, LmsXapiStatement::query()->count());
        Http::assertSentCount(2);
    }

    public function test_submission_xapi_statement_uses_answered_verb_and_score(): void
    {
        $course = $this->course($this->companyA, 'xAPI задание');
        $assignment = LmsAssignment::create([
            'company_id' => $this->companyA->id,
            'course_id' => $course->id,
            'title' => 'Практическое задание',
            'status' => 'open',
            'max_score' => 100,
            'created_by' => $this->managerEmployee->id,
        ]);
        $submission = LmsSubmission::create([
            'company_id' => $this->companyA->id,
            'assignment_id' => $assignment->id,
            'employee_id' => $this->learnerEmployee->id,
            'body' => 'Ответ Bumi',
            'status' => 'reviewed',
            'score' => 92,
        ]);

        Http::fake(['https://lrs.test/*' => Http::response([], 200)]);
        $this->actingAs($this->learner)
            ->postJson('/lms/interop/submissions/'.$submission->id.'/xapi')
            ->assertOk()->assertJsonPath('sent', true);
        $this->postJson('/lms/interop/submissions/'.$submission->id.'/xapi')
            ->assertOk()->assertJsonPath('sent', true);

        $statement = LmsXapiStatement::query()->firstOrFail();
        $this->assertSame('http://adlnet.gov/expapi/verbs/answered', $statement->verb);
        $this->assertSame(1, LmsXapiStatement::query()->count());
        Http::assertSentCount(1);
        Http::assertSent(static function (ClientRequest $request): bool {
            $body = json_decode($request->body(), true);

            return is_array($body)
                && ($body['result']['score']['raw'] ?? null) === 92
                && ($body['result']['completion'] ?? false) === true;
        });
    }

    public function test_inbound_lrs_statement_is_idempotent_and_tenant_bound(): void
    {
        $course = $this->course($this->companyA, 'Входящий xAPI');
        $uuid = 'c0ffee00-1111-4111-8111-111111111111';

        $this->withHeader('Authorization', 'Bearer lrs-secret')
            ->postJson('/lms/interop/lrs/statements', $this->statement($uuid, $this->companyA->id, $this->learnerEmployee->id, $course->id))
            ->assertCreated()->assertJsonPath('created', 1);

        $this->assertDatabaseHas('lms_xapi_statements', [
            'company_id' => $this->companyA->id,
            'employee_id' => $this->learnerEmployee->id,
            'course_id' => $course->id,
            'statement_uuid' => $uuid,
        ]);
        $this->assertDatabaseHas('lms_activities', [
            'company_id' => $this->companyA->id,
            'type' => 'xapi_received',
        ]);

        $this->postJson('/lms/interop/lrs/statements', $this->statement($uuid, $this->companyA->id, $this->learnerEmployee->id, $course->id))
            ->assertOk()->assertJsonPath('created', 0)->assertJsonPath('results.0.duplicate', true);
        $this->assertSame(1, LmsXapiStatement::query()->count());
        $this->assertSame(1, LmsActivity::query()->where('type', 'xapi_received')->count());

        $foreignActor = $this->employee($this->companyB, 'IP-B1', 'Чужой', 'Ученик', 'foreign@example.test');
        $this->postJson('/lms/interop/lrs/statements', $this->statement('c0ffee00-2222-4222-8222-222222222222', $this->companyA->id, $foreignActor->id, $course->id))
            ->assertForbidden();
        $this->postJson('/lms/interop/lrs/statements', $this->statement('c0ffee00-3333-4333-8333-333333333333', null, $this->learnerEmployee->id, $course->id))
            ->assertStatus(422);

        $this->flushHeaders()->postJson('/lms/interop/lrs/statements', $this->statement('c0ffee00-4444-4444-8444-444444444444', $this->companyA->id, $this->learnerEmployee->id, $course->id))
            ->assertUnauthorized();
    }

    /** @param array<string,mixed> $statement */
    protected function statement(string $uuid, ?int $companyId, int $employeeId, ?int $courseId = null): array
    {
        $extensions = [];
        if ($companyId !== null) {
            $extensions[LrsClient::EXT_COMPANY] = $companyId;
        }
        if ($courseId !== null) {
            $extensions[LrsClient::EXT_COURSE] = $courseId;
        }

        return [
            'id' => $uuid,
            'actor' => [
                'name' => 'Ученик',
                'account' => ['homePage' => LrsClient::ACTOR_HOME, 'name' => (string) $employeeId],
                'mbox' => 'mailto:learner@example.test',
            ],
            'verb' => [
                'id' => 'http://adlnet.gov/expapi/verbs/completed',
                'display' => ['en-US' => 'completed'],
            ],
            'object' => ['id' => 'https://example.test/lms/lesson/1'],
            'result' => ['completion' => true, 'score' => ['raw' => 100]],
            'context' => ['extensions' => $extensions],
            'timestamp' => now()->toIso8601String(),
        ];
    }

    public function test_mastery_threshold_and_bumi_hint_penalty(): void
    {
        $course = $this->course($this->companyA, 'Мастерство');
        $first = LmsLesson::create([
            'company_id' => $this->companyA->id, 'course_id' => $course->id,
            'title' => 'Обязательный 1', 'sort_order' => 1, 'is_required' => true,
        ]);
        $second = LmsLesson::create([
            'company_id' => $this->companyA->id, 'course_id' => $course->id,
            'title' => 'Обязательный 2', 'sort_order' => 2, 'is_required' => true,
        ]);
        $enrollment = LmsEnrollment::create([
            'company_id' => $this->companyA->id,
            'course_id' => $course->id,
            'employee_id' => $this->learnerEmployee->id,
            'status' => 'enrolled',
        ]);
        foreach ([$first, $second] as $lesson) {
            LmsLessonProgress::create([
                'company_id' => $this->companyA->id,
                'enrollment_id' => $enrollment->id,
                'lesson_id' => $lesson->id,
                'status' => 'completed',
            ]);
        }

        $this->actingAs($this->learner)
            ->postJson('/lms/interop/courses/'.$course->id.'/mastery')
            ->assertOk()->assertJsonPath('score', 100)->assertJsonPath('passed', true)->assertJsonPath('hints', 0);
        $this->assertDatabaseHas('lms_lesson_progress', [
            'enrollment_id' => $enrollment->id,
            'lesson_id' => $first->id,
            'mastery_score' => 100,
            'mastery_passed' => 1,
        ]);
        $this->assertDatabaseHas('lms_activities', [
            'company_id' => $this->companyA->id,
            'type' => 'mastery',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'company_id' => $this->companyA->id,
            'action' => 'lms.mastery.recalculated',
        ]);

        $this->hint($first, 2);
        $this->postJson('/lms/interop/courses/'.$course->id.'/mastery')
            ->assertOk()->assertJsonPath('score', 80)->assertJsonPath('passed', true);
        $this->hint($second, 1);
        $this->postJson('/lms/interop/courses/'.$course->id.'/mastery')
            ->assertOk()->assertJsonPath('score', 70)->assertJsonPath('passed', false);

        $this->getJson('/lms/interop/courses/'.$course->id.'/mastery')
            ->assertOk()->assertJsonPath('score', 70)->assertJsonPath('threshold', 80);
    }

    protected function hint(LmsLesson $lesson, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            BumiTutorMessage::create([
                'company_id' => $this->companyA->id,
                'lesson_id' => $lesson->id,
                'employee_id' => $this->learnerEmployee->id,
                'role' => 'bumi',
                'mode' => 'hint',
                'content' => 'Подсказка Bumi',
            ]);
        }
    }

    public function test_two_tenant_negative_cases_are_forbidden(): void
    {
        $foreignCourse = $this->course($this->companyB, 'Чужой курс');
        $foreignPackage = LmsScormPackage::create([
            'company_id' => $this->companyB->id,
            'course_id' => $foreignCourse->id,
            'entry_url' => 'index.html',
            'version' => '1.2',
            'manifest_path' => 'lms/scorm/foreign.xml',
        ]);

        $this->actingAs($this->manager)
            ->post('/lms/interop/imports/run', [
                'type' => 'scorm',
                'course_id' => $foreignCourse->id,
                'file' => UploadedFile::fake()->createWithContent('imsmanifest.xml', $this->scormXml()),
            ])
            ->assertForbidden();
        $this->get('/lms/interop/imports/'.$foreignPackage->id)->assertForbidden();

        $this->actingAs($this->learner)->get('/lms/interop/imports')->assertForbidden();
        $this->postJson('/lms/interop/courses/'.$foreignCourse->id.'/mastery')->assertForbidden();

        $this->assertSame(0, LmsScormPackage::query()->where('company_id', $this->companyA->id)->count());
        $this->assertSame(1, LmsScormPackage::query()->where('company_id', $this->companyB->id)->count());
    }
}
