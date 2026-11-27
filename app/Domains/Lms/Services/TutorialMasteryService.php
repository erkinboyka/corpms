<?php

declare(strict_types=1);

namespace App\Domains\Lms\Services;

use App\Domains\Audit\Services\AuditService;
use App\Models\BumiTutorMessage;
use App\Models\Employee;
use App\Models\LmsActivity;
use App\Models\LmsCourse;
use App\Models\LmsLessonProgress;
use App\Models\User;
use App\Shared\Enums\LmsProgressStatus;
use App\Support\PermissionService;
use Illuminate\Support\Facades\DB;

/**
 * Tutorial mastery is deliberately conservative: it never invents completion.
 * Base score is the share of required lessons actually completed; each Bumi
 * hint costs 10 points (max 40), so unassisted work scores highest.
 */
class TutorialMasteryService
{
    public function __construct(
        private readonly LmsService $lms,
        private readonly AuditService $audit,
        private readonly PermissionService $permissions,
    ) {}

    /** Read-only summary used by the lesson partial and the JSON endpoint. */
    public function summary(LmsCourse $course, Employee $me, ?User $user = null): array
    {
        $this->assertViewer($me, $user, (int) $course->company_id);

        $enrollment = $this->lms->enrollmentFor($course, $me);
        if ($enrollment === null) {
            return [
                'has_enrollment' => false,
                'score' => null,
                'passed' => false,
                'threshold' => $this->threshold(),
                'hints' => 0,
                'completed' => 0,
                'required' => 0,
            ];
        }

        return array_merge(['has_enrollment' => true], $this->calculate($course, $me, (int) $enrollment->id));
    }

    /**
     * @return array{score:int,passed:bool,threshold:int,hints:int,completed:int,required:int,enrollment_id:int}
     */
    public function recalculate(LmsCourse $course, Employee $me, ?User $user): array
    {
        $this->assertViewer($me, $user, (int) $course->company_id);

        $enrollment = $this->lms->enrollmentFor($course, $me);
        abort_unless($enrollment !== null, 422, __('Нужна запись на курс'));

        $result = $this->calculate($course, $me, (int) $enrollment->id);

        DB::transaction(function () use ($course, $me, $enrollment, $result, $user): void {
            $lessonIds = $this->requiredLessonIds($course);
            $progress = LmsLessonProgress::query()
                ->where('enrollment_id', $enrollment->id)
                ->when($lessonIds !== [], fn ($query) => $query->whereIn('lesson_id', $lessonIds))
                ->get();

            foreach ($progress as $row) {
                $row->forceFill([
                    'company_id' => $me->company_id,
                    'mastery_score' => $result['score'],
                    'mastery_passed' => $result['passed'],
                ])->save();
            }

            LmsActivity::create([
                'company_id' => $me->company_id,
                'course_id' => $course->id,
                'employee_id' => $me->id,
                'type' => 'mastery',
                'label' => __('Bumi оценил освоение: :score (:status)', [
                    'score' => $result['score'],
                    'status' => $result['passed'] ? __('зачтено') : __('не зачтено'),
                ]),
                'meta' => [
                    'course_id' => (int) $course->id,
                    'score' => $result['score'],
                    'threshold' => $result['threshold'],
                    'hints' => $result['hints'],
                    'passed' => $result['passed'],
                ],
                'created_at' => now(),
            ]);

            $this->audit->log($user, 'lms.mastery.recalculated', 'LmsCourse', (int) $course->id,
                null, [
                    'score' => $result['score'],
                    'threshold' => $result['threshold'],
                    'hints' => $result['hints'],
                    'passed' => $result['passed'],
                ], null, (int) $me->company_id);
        });

        return $result;
    }

    /** @return array{score:int,passed:bool,threshold:int,hints:int,completed:int,required:int,enrollment_id:int} */
    private function calculate(LmsCourse $course, Employee $me, int $enrollmentId): array
    {
        $lessonIds = $this->requiredLessonIds($course);
        $required = $lessonIds->count();

        $completed = $required === 0 ? 0 : LmsLessonProgress::query()
            ->where('enrollment_id', $enrollmentId)
            ->whereIn('lesson_id', $lessonIds)
            ->where('status', LmsProgressStatus::Completed->value)
            ->count();

        $hints = $required === 0 ? 0 : BumiTutorMessage::query()
            ->where('company_id', $me->company_id)
            ->where('employee_id', $me->id)
            ->whereIn('lesson_id', $lessonIds)
            ->where('role', 'bumi')
            ->where('mode', 'hint')
            ->count();

        $base = $required === 0 ? 0 : (int) round($completed * 100 / $required);
        $penalty = min(40, $hints * 10);
        $score = max(0, $base - $penalty);
        $threshold = $this->threshold();

        return [
            'score' => $score,
            'passed' => $score >= $threshold,
            'threshold' => $threshold,
            'hints' => (int) $hints,
            'completed' => (int) $completed,
            'required' => $required,
            'enrollment_id' => $enrollmentId,
        ];
    }

    /** @return \Illuminate\Support\Collection<int,int> */
    private function requiredLessonIds(LmsCourse $course): \Illuminate\Support\Collection
    {
        $required = $course->lessons()->where('is_required', true)->pluck('id');

        return $required->isNotEmpty() ? $required : $course->lessons()->pluck('id');
    }

    private function threshold(): int
    {
        return max(1, min(100, (int) config('lms.mastery.pass_score', 80)));
    }

    private function assertViewer(Employee $me, ?User $user, int $companyId): void
    {
        abort_unless($user !== null && $this->permissions->check($user, 'lms.join'), 403);
        $this->lms->assertTenant($me, $companyId);
    }
}
