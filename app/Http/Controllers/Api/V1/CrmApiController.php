<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domains\Crm\Services\CrmApiService;
use App\Domains\Integrations\Services\ApiTokenService;
use App\Domains\Integrations\Services\IdempotencyService;
use App\Models\Employee;
use Illuminate\Http\Request;

/** Общая оболочка CRM API: компания и участник берутся из bearer-токена. */
abstract class CrmApiController extends ApiController
{
    public function __construct(
        ApiTokenService $tokens,
        IdempotencyService $idempotency,
        protected CrmApiService $crm,
    ) {
        parent::__construct($tokens, $idempotency);
    }

    protected function companyId(Request $request): int
    {
        return (int) $this->token($request)->company_id;
    }

    protected function employee(Request $request): Employee
    {
        return $this->me($request);
    }

    /** @param array<int, string> $keys */
    protected function filters(Request $request, array $keys): array
    {
        return $request->only($keys);
    }
}
