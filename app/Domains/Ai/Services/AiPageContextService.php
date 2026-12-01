<?php

declare(strict_types=1);

namespace App\Domains\Ai\Services;

use App\Domains\Ai\DTO\AiExecutionContext;
use App\Models\Employee;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

/**
 * Issues short-lived, encrypted page-context tickets for the Bumi panel.
 *
 * The browser may return a ticket but cannot select or alter its object: the
 * ticket is created from the already-authorized GET route and is bound to one
 * employee, company and object.
 */
final class AiPageContextService
{
    private const TTL_SECONDS = 900;

    /** @var array<string, array{parameter: string, page: string, object_type: string}> */
    private const ROUTES = [
        'employees.show' => ['parameter' => 'employee', 'page' => 'employees.show', 'object_type' => 'employee'],
        'tasks.show' => ['parameter' => 'task', 'page' => 'tasks.show', 'object_type' => 'task'],
        'documents.show' => ['parameter' => 'document', 'page' => 'documents.show', 'object_type' => 'document'],
    ];

    public function __construct(private readonly AiContextBuilder $contexts) {}

    /** Issue a ticket only for a known, tenant-owned object on the current route. */
    public function issueForRequest(Request $request, Employee $actor): ?string
    {
        $route = $request->route();
        $definition = is_object($route) ? (self::ROUTES[$route->getName()] ?? null) : null;
        if ($definition === null) {
            return null;
        }

        $object = $route->parameter($definition['parameter']);
        if (! $object instanceof Model || (int) $object->getAttribute('company_id') !== (int) $actor->company_id) {
            return null;
        }

        return $this->issue(
            $actor,
            $definition['page'],
            $definition['object_type'],
            (int) $object->getKey(),
        );
    }

    /** Server-side API for adapters that have already checked tenant access. */
    public function issue(Employee $actor, string $page, string $objectType, int $objectId): string
    {
        $issuedAt = now()->getTimestamp();

        return Crypt::encryptString((string) json_encode([
            'version' => 1,
            'user_id' => (int) $actor->user_id,
            'employee_id' => (int) $actor->id,
            'company_id' => (int) $actor->company_id,
            'page' => $page,
            'object_type' => $objectType,
            'object_id' => $objectId,
            'issued_at' => $issuedAt,
            'expires_at' => $issuedAt + self::TTL_SECONDS,
        ], JSON_THROW_ON_ERROR));
    }

    /** A malformed, expired or foreign ticket simply has no page scope. */
    public function resolve(?string $ticket, Employee $actor): ?AiExecutionContext
    {
        if (! is_string($ticket) || $ticket === '' || strlen($ticket) > 2048) {
            return null;
        }

        try {
            $payload = json_decode(Crypt::decryptString($ticket), true, 16, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return null;
        }

        if (! is_array($payload)
            || ($payload['version'] ?? null) !== 1
            || ! is_int($payload['expires_at'] ?? null)
            || $payload['expires_at'] < now()->getTimestamp()
            || (int) ($payload['user_id'] ?? 0) !== (int) $actor->user_id
            || (int) ($payload['employee_id'] ?? 0) !== (int) $actor->id
            || (int) ($payload['company_id'] ?? 0) !== (int) $actor->company_id
            || ! is_string($payload['page'] ?? null)
            || ! is_string($payload['object_type'] ?? null)
            || ! is_int($payload['object_id'] ?? null)) {
            return null;
        }

        try {
            return $this->contexts->build(
                $actor,
                $payload['page'],
                $payload['object_type'],
                $payload['object_id'],
            );
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
