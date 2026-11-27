<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domains\Integrations\Services\ApiTokenService;
use App\Domains\Integrations\Services\IdempotencyService;
use App\Domains\Integrations\Services\PayrollExportService;
use App\Models\PayrollPeriod;
use App\Support\TenantGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** P2-2: read-only зарплатные ведомости и экспорт в формате 1C. */
final class PayrollController extends ApiController
{
    public function __construct(
        protected ApiTokenService $tokens,
        IdempotencyService $idempotency,
        protected PayrollExportService $export,
    ) {
        parent::__construct($tokens, $idempotency);
    }

    public function index(Request $request): JsonResponse
    {
        $token = $this->token($request);
        $periods = PayrollPeriod::query()
            ->where('company_id', $token->company_id)
            ->orderByDesc('period_start')
            ->paginate(30)
            ->withQueryString();

        $data = $periods->map(fn (PayrollPeriod $period): array => [
            'id' => $period->id,
            'period_start' => $period->period_start->toDateString(),
            'period_end' => $period->period_end->toDateString(),
            'status' => $period->status->value,
            // Итоги считаются только по строкам, видимым этому токену.
            'totals' => $this->export->json(
                $period,
                $this->actor($request),
                $this->me($request),
                $this->tokens->scope($token, 'payroll.view'),
            )['totals'],
        ])->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $periods->currentPage(),
                'per_page' => $periods->perPage(),
                'total' => $periods->total(),
            ],
        ]);
    }

    public function show(Request $request, string $period): JsonResponse
    {
        $model = $this->period($request, $period);

        return response()->json(['data' => $this->export->json(
            $model,
            $this->actor($request),
            $this->me($request),
            $this->tokens->scope($this->token($request), 'payroll.view'),
        )]);
    }

    public function export(Request $request, string $period): JsonResponse
    {
        $model = $this->period($request, $period);

        return response()->json($this->export->json(
            $model,
            $this->actor($request),
            $this->me($request),
            $this->tokens->scope($this->token($request), 'payroll.view'),
        ));
    }

    private function period(Request $request, string $id): PayrollPeriod
    {
        $token = $this->token($request);
        /** @var PayrollPeriod $period */
        $period = PayrollPeriod::query()
            ->whereKey((int) $id)
            ->where('company_id', $token->company_id)
            ->firstOrFail();

        TenantGuard::ensure($period, $this->me($request));

        return $period;
    }
}
