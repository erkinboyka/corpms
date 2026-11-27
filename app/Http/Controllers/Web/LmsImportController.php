<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Lms\Services\CaptivateImportService;
use App\Domains\Lms\Services\LmsService;
use App\Domains\Lms\Services\ScormImportService;
use App\Domains\Lms\Services\TutorialMasteryService;
use App\Domains\Lms\Services\XapiService;
use App\Models\Employee;
use App\Models\LmsCourse;
use App\Models\LmsLesson;
use App\Models\LmsLessonProgress;
use App\Models\LmsScormPackage;
use App\Models\LmsSubmission;
use App\Models\LmsXapiStatement;
use App\Support\PermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LmsImportController
{
    public function __construct(
        private readonly LmsService $lms,
        private readonly ScormImportService $scorm,
        private readonly CaptivateImportService $captivate,
        private readonly TutorialMasteryService $mastery,
        private readonly XapiService $xapi,
    ) {}

    private function me(Request $request): Employee
    {
        $employee = app(PermissionService::class)->employee($request->user());
        abort_if($employee === null, 403);

        return $employee;
    }

    public function index(Request $request): View
    {
        $me = $this->me($request);
        $packages = LmsScormPackage::query()
            ->where('company_id', $me->company_id)
            ->with('course')
            ->latest()
            ->limit(50)
            ->get();
        $courses = LmsCourse::query()
            ->where('company_id', $me->company_id)
            ->orderBy('title')
            ->get(['id', 'title']);
        $maxMb = max(
            (int) config('lms.scorm.max_mb', 25),
            (int) config('lms.captivate.max_mb', 50),
        );

        return view('lms.imports.index', [
            'packages' => $packages,
            'courses' => $courses,
            'scormMaxMb' => (int) config('lms.scorm.max_mb', 25),
            'captivateMaxMb' => (int) config('lms.captivate.max_mb', 50),
            'maxMb' => $maxMb,
        ]);
    }

    public function show(Request $request, LmsScormPackage $package): View
    {
        $this->lms->assertTenant($this->me($request), $package->company_id);

        return view('lms.imports.show', [
            'package' => $package->load('course'),
            'lessons' => $package->course?->lessons()->orderBy('sort_order')->get() ?? collect(),
            'statements' => LmsXapiStatement::query()
                ->where('company_id', $package->company_id)
                ->where('course_id', $package->course_id)
                ->latest()
                ->limit(20)
                ->get(),
        ]);
    }

    public function run(Request $request): RedirectResponse
    {
        $me = $this->me($request);
        $maxMb = max(
            (int) config('lms.scorm.max_mb', 25),
            (int) config('lms.captivate.max_mb', 50),
        );
        $data = $request->validate([
            'type' => ['required', 'in:scorm,captivate'],
            'file' => ['required', 'file', 'mimes:xml,zip,txt', 'max:'.($maxMb * 1024)],
            'course_id' => ['nullable', 'integer'],
        ]);

        $courseId = empty($data['course_id']) ? null : (int) $data['course_id'];
        $package = $data['type'] === 'captivate'
            ? $this->captivate->import($request->file('file'), $courseId, $request->user(), $me)
            : $this->scorm->import($request->file('file'), $courseId, $request->user(), $me);

        return redirect()->route('lms.interop.imports.show', $package)
            ->with('status', __('Пакет импортирован'));
    }

    public function masterySummary(Request $request, LmsCourse $course): JsonResponse
    {
        return response()->json(array_merge(['ok' => true], $this->mastery->summary(
            $course,
            $this->me($request),
            $request->user(),
        )));
    }

    public function recalculateMastery(Request $request, LmsCourse $course): JsonResponse|RedirectResponse
    {
        $result = $this->mastery->recalculate($course, $this->me($request), $request->user());

        if ($request->expectsJson()) {
            return response()->json(array_merge(['ok' => true], $result));
        }

        return back()->with('status', __('Оценка освоения обновлена'));
    }

    public function emitSubmissionXapi(Request $request, LmsSubmission $submission): JsonResponse
    {
        $me = $this->me($request);
        $this->lms->assertTenant($me, $submission->company_id);

        $row = $this->xapi->emitSubmission($submission, $me, $request->user());

        return response()->json([
            'ok' => true,
            'statement_uuid' => $row->statement_uuid,
            'sent' => $row->sent_at !== null,
        ]);
    }

    public function emitLessonXapi(Request $request, LmsLesson $lesson): JsonResponse
    {
        $me = $this->me($request);
        $this->lms->assertTenant($me, $lesson->company_id);
        $course = $lesson->course;
        abort_unless($course !== null, 404);

        $enrollment = $this->lms->enrollmentFor($course, $me);
        $progress = $enrollment === null ? null : LmsLessonProgress::query()
            ->where('enrollment_id', $enrollment->id)
            ->where('lesson_id', $lesson->id)
            ->first();
        abort_if($progress === null, 422, __('Нет прогресса по уроку'));

        $row = $this->xapi->emitLessonProgress($progress, $me, $request->user());

        return response()->json([
            'ok' => true,
            'statement_uuid' => $row->statement_uuid,
            'sent' => $row->sent_at !== null,
        ]);
    }
}
