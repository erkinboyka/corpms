<?php

declare(strict_types=1);

namespace App\Domains\Lms\Services;

use App\Domains\Audit\Services\AuditService;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LmsAssignment;
use App\Models\LmsActivity;
use App\Models\LmsCourse;
use App\Models\LmsLesson;
use App\Models\LmsLessonProgress;
use App\Models\LmsSubmission;
use App\Models\LmsXapiStatement;
use App\Models\User;
use App\Support\PermissionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * xAPI journal: outbound statements are deterministic per business event, so a
 * retry can reuse the row and never emits a second statement. Inbound
 * statements are bound to a tenant by a signed bearer guard plus actor check.
 */
class XapiService
{
    public function __construct(
        private readonly LmsService $lms,
        private readonly LrsClient $lrs,
        private readonly AuditService $audit,
        private readonly PermissionService $permissions,
    ) {}

    public function emitLessonProgress(LmsLessonProgress $progress, Employee $me, ?User $user): LmsXapiStatement
    {
        $lesson = $progress->lesson;
        abort_unless($lesson instanceof LmsLesson, 404);
        $course = $lesson->course;
        abort_unless($course instanceof LmsCourse, 404);
        $employee = $progress->enrollment?->employee;
        abort_unless($employee instanceof Employee, 404);

        $this->assertSender($me, $user, $employee, (int) $progress->company_id);

        $statement = [
            'id' => $this->deterministicUuid('lesson-progress', (int) $progress->id),
            'actor' => LrsClient::actor($employee),
            'verb' => [
                'id' => 'http://adlnet.gov/expapi/verbs/completed',
                'display' => ['en-US' => 'completed'],
            ],
            'object' => [
                'id' => url('/lms/lessons/'.$lesson->id),
                'definition' => ['name' => ['en-US' => $lesson->title]],
            ],
            'result' => [
                'completion' => true,
                'score' => ['raw' => 100],
            ],
            'context' => LrsClient::context((int) $progress->company_id, (int) $course->id, (int) $lesson->id),
            'timestamp' => now()->toIso8601String(),
        ];

        return $this->emit($statement, (int) $progress->company_id, (int) $employee->id,
            (int) $course->id, (int) $lesson->id, $user);
    }

    public function emitSubmission(LmsSubmission $submission, Employee $me, ?User $user): LmsXapiStatement
    {
        $employee = $submission->employee;
        $assignment = $submission->assignment;
        abort_unless($employee instanceof Employee && $assignment instanceof LmsAssignment, 404);

        $this->assertSender($me, $user, $employee, (int) $submission->company_id);

        $statement = [
            'id' => $this->deterministicUuid('submission', (int) $submission->id),
            'actor' => LrsClient::actor($employee),
            'verb' => [
                'id' => 'http://adlnet.gov/expapi/verbs/answered',
                'display' => ['en-US' => 'answered'],
            ],
            'object' => [
                'id' => url('/lms/assignments/'.$assignment->id),
                'definition' => ['name' => ['en-US' => $assignment->title]],
            ],
            'result' => [
                'completion' => $submission->status?->value === 'reviewed',
                'score' => $submission->score === null ? null : ['raw' => (int) $submission->score],
            ],
            'context' => LrsClient::context((int) $submission->company_id, (int) $assignment->course_id,
                $assignment->lesson_id === null ? null : (int) $assignment->lesson_id),
            'timestamp' => now()->toIso8601String(),
        ];

        return $this->emit($statement, (int) $submission->company_id, (int) $employee->id,
            (int) $assignment->course_id, $assignment->lesson_id === null ? null : (int) $assignment->lesson_id, $user);
    }

    /**
     * @param  array<string,mixed>  $statement
     */
    private function emit(
        array $statement,
        int $companyId,
        int $employeeId,
        int $courseId,
        ?int $lessonId,
        ?User $user,
    ): LmsXapiStatement {
        $uuid = (string) $statement['id'];

        $row = LmsXapiStatement::query()->where('statement_uuid', $uuid)->first();
        if ($row !== null && $row->sent_at !== null) {
            return $row; // Already delivered: a retry must not send again.
        }

        DB::transaction(function () use (&$row, $statement, $companyId, $employeeId, $courseId, $lessonId, $uuid): void {
            $row ??= LmsXapiStatement::create([
                'company_id' => $companyId,
                'employee_id' => $employeeId,
                'course_id' => $courseId,
                'lesson_id' => $lessonId,
                'statement_uuid' => $uuid,
                'verb' => (string) ($statement['verb']['id'] ?? 'unknown'),
                'object_id' => (string) ($statement['object']['id'] ?? ''),
                'result' => $statement['result'] ?? null,
                'context' => $statement['context'] ?? null,
                'sent_at' => null,
            ]);
        });

        $response = $this->lrs->send($statement);
        if (! $response['ok']) {
            Log::warning('xAPI delivery failed', [
                'statement_uuid' => $uuid,
                'company_id' => $companyId,
                'status' => $response['status'],
                'error' => $response['error'],
            ]);
            $this->audit->log($user, 'lms.xapi.failed', 'LmsXapiStatement', (int) $row->id,
                null, ['statement_uuid' => $uuid, 'error' => $response['error']], null, $companyId);

            return $row;
        }

        DB::transaction(function () use ($row, $companyId, $courseId, $employeeId, $uuid, $statement): void {
            $row->forceFill(['sent_at' => now()])->save();
            LmsActivity::create([
                'company_id' => $companyId,
                'course_id' => $courseId,
                'employee_id' => $employeeId,
                'type' => 'xapi_sent',
                'label' => __('xAPI: отправлено событие').' '.(string) ($statement['verb']['display']['en-US'] ?? 'statement'),
                'meta' => ['statement_uuid' => $uuid, 'lesson_id' => $row->lesson_id],
                'created_at' => now(),
            ]);
        });

        return $row;
    }

    /**
     * Inbound LRS statement. The bearer guard authenticates the caller; this
     * method proves that actor, course and lesson all belong to one tenant.
     *
     * @param  array<string,mixed>  $statement
     * @return array{ok:bool,duplicate:bool,statement:LmsXapiStatement}
     */
    public function receive(array $statement): array
    {
        $companyId = $this->extension($statement, LrsClient::EXT_COMPANY);
        abort_unless($companyId !== null && $companyId > 0, 422, __('Не указан tenant xAPI'));
        abort_unless(Company::query()->whereKey($companyId)->exists(), 422, __('Неизвестный tenant xAPI'));

        $employee = $this->resolveActor($statement, $companyId);
        abort_unless($employee !== null, 403, __('Actor не принадлежит tenant'));

        $courseId = $this->extension($statement, LrsClient::EXT_COURSE);
        $lessonId = $this->extension($statement, LrsClient::EXT_LESSON);

        if ($courseId !== null && $courseId > 0) {
            abort_unless(LmsCourse::query()->whereKey($courseId)->where('company_id', $companyId)->exists(), 403);
        }
        if ($lessonId !== null && $lessonId > 0) {
            $lesson = LmsLesson::query()->whereKey($lessonId)->where('company_id', $companyId)->first();
            abort_unless($lesson !== null, 403);
            if ($courseId !== null && $courseId > 0) {
                abort_unless((int) $lesson->course_id === $courseId, 403);
            }
            $courseId ??= (int) $lesson->course_id;
        }

        $uuid = $statement['id'] ?? null;
        abort_unless(is_string($uuid) && preg_match('/^[0-9a-fA-F][0-9a-fA-F-]{35}$/', $uuid) === 1, 422, __('Некорректный id xAPI'));
        $objectId = (string) ($statement['object']['id'] ?? '');
        abort_unless($objectId !== '', 422, __('Не указан object xAPI'));

        $verb = (string) ($statement['verb']['id'] ?? ($statement['verb']['display']['en-US'] ?? 'unknown'));
        $sentAt = isset($statement['timestamp'])
            ? Carbon::parse((string) $statement['timestamp'])
            : now();

        $row = null;
        $created = false;
        DB::transaction(function () use (&$row, &$created, $companyId, $employee, $courseId, $lessonId, $uuid, $verb, $objectId, $statement, $sentAt): void {
            $row = LmsXapiStatement::query()->where('statement_uuid', $uuid)->first();
            if ($row === null) {
                $row = LmsXapiStatement::create([
                    'company_id' => $companyId,
                    'employee_id' => (int) $employee->id,
                    'course_id' => $courseId,
                    'lesson_id' => $lessonId,
                    'statement_uuid' => $uuid,
                    'verb' => $verb,
                    'object_id' => $objectId,
                    'result' => $statement['result'] ?? null,
                    'context' => $statement['context'] ?? null,
                    'sent_at' => $sentAt,
                ]);
                $created = true;

                LmsActivity::create([
                    'company_id' => $companyId,
                    'course_id' => $courseId,
                    'employee_id' => (int) $employee->id,
                    'type' => 'xapi_received',
                    'label' => __('xAPI: получено событие').' '.$verb,
                    'meta' => ['statement_uuid' => $uuid, 'verb' => $verb],
                    'created_at' => now(),
                ]);

                $this->audit->log(null, 'lms.xapi.received', 'LmsXapiStatement', (int) $row->id,
                    null, ['statement_uuid' => $uuid, 'verb' => $verb, 'company_id' => $companyId], null, $companyId);
            }
        });

        return ['ok' => true, 'duplicate' => ! $created, 'statement' => $row];
    }

    private function assertSender(Employee $me, ?User $user, Employee $employee, int $companyId): void
    {
        abort_unless($user !== null && $this->permissions->check($user, 'lms.join'), 403);
        $this->lms->assertTenant($me, $companyId);
        abort_unless((int) $me->id === (int) $employee->id || $this->permissions->check($user, 'lms.teach'), 403);
    }

    /** @param array<string,mixed> $statement */
    private function resolveActor(array $statement, int $companyId): ?Employee
    {
        $account = $statement['actor']['account'] ?? null;
        if (is_array($account)
            && ($account['homePage'] ?? null) === LrsClient::ACTOR_HOME
            && ctype_digit((string) ($account['name'] ?? ''))) {
            return Employee::query()
                ->whereKey((int) $account['name'])
                ->where('company_id', $companyId)
                ->first();
        }

        $mbox = $statement['actor']['mbox'] ?? null;
        if (! is_string($mbox) || $mbox === '') {
            return null;
        }
        $email = str_starts_with($mbox, 'mailto:') ? substr($mbox, 7) : $mbox;

        $employee = Employee::query()
            ->where('company_id', $companyId)
            ->where('email', $email)
            ->first();
        if ($employee !== null) {
            return $employee;
        }

        $user = User::query()->where('email', $email)->first();
        $employee = $user?->employee;

        return $employee !== null && (int) $employee->company_id === $companyId ? $employee : null;
    }

    /** @param array<string,mixed> $statement */
    private function extension(array $statement, string $key): ?int
    {
        $value = $statement['context']['extensions'][$key]
            ?? $statement['context'][$key]
            ?? $statement[$key]
            ?? null;

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    private function deterministicUuid(string $kind, int $id): string
    {
        $hash = sha1('corpms:lms:'.$kind.':'.$id);

        return substr($hash, 0, 8).'-'.substr($hash, 8, 4).'-5'.substr($hash, 13, 3)
            .'-8'.substr($hash, 16, 3).'-'.substr($hash, 19, 12);
    }
}
