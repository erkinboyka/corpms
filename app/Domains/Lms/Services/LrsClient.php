<?php

declare(strict_types=1);

namespace App\Domains\Lms\Services;

use App\Models\Employee;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Thin HTTP adapter for an xAPI Learning Record Store.
 *
 * The client writes nothing itself: idempotency and journaling belong to
 * XapiService. No request is made when the endpoint/key is not configured.
 */
class LrsClient
{
    public const EXT_COMPANY = 'https://corpms.local/xapi/extensions/company-id';

    public const EXT_COURSE = 'https://corpms.local/xapi/extensions/course-id';

    public const EXT_LESSON = 'https://corpms.local/xapi/extensions/lesson-id';

    public const ACTOR_HOME = 'https://corpms.local/xapi/actors/employee';

    /** @return array<string,mixed> */
    public static function actor(Employee $employee): array
    {
        $name = trim($employee->last_name.' '.$employee->first_name) ?: $employee->employee_no;
        $actor = [
            'name' => $name,
            'account' => [
                'homePage' => self::ACTOR_HOME,
                'name' => (string) $employee->id,
            ],
        ];

        $email = $employee->email ?: $employee->user?->email;
        if (is_string($email) && $email !== '') {
            $actor['mbox'] = 'mailto:'.$email;
        }

        return $actor;
    }

    /**
     * Tenant and LMS identifiers travel as xAPI context extensions so an
     * inbound statement can be bound to one company without trusting a bare id.
     *
     * @return array<string,mixed>
     */
    public static function context(int $companyId, ?int $courseId = null, ?int $lessonId = null): array
    {
        $extensions = [self::EXT_COMPANY => $companyId];
        if ($courseId !== null && $courseId > 0) {
            $extensions[self::EXT_COURSE] = $courseId;
        }
        if ($lessonId !== null && $lessonId > 0) {
            $extensions[self::EXT_LESSON] = $lessonId;
        }

        return ['extensions' => $extensions];
    }

    /**
     * @param  array<string,mixed>  $statement
     * @return array{ok:bool,status:int,error:?string}
     */
    public function send(array $statement): array
    {
        $endpoint = (string) config('lms.lrs.endpoint', '');
        $key = (string) config('lms.lrs.key', '');

        if ($endpoint === '' || $key === '') {
            return ['ok' => false, 'status' => 0, 'error' => 'LRS endpoint/key is not configured'];
        }

        try {
            $response = Http::withBasicAuth($key, (string) config('lms.lrs.secret', ''))
                ->withHeaders([
                    'X-Experience-API-Version' => '1.0.3',
                    'Content-Type' => 'application/json',
                ])
                ->timeout(10)
                ->post($endpoint.'/statements', $statement);
        } catch (Throwable $e) {
            report($e);

            return ['ok' => false, 'status' => 0, 'error' => $e->getMessage()];
        }

        return [
            'ok' => $response->successful(),
            'status' => $response->status(),
            'error' => $response->successful() ? null : $this->errorMessage($response),
        ];
    }

    private function errorMessage(Response $response): string
    {
        $body = trim($response->body());

        return 'LRS responded '.$response->status().($body === '' ? '' : ': '.mb_substr($body, 0, 240));
    }
}
