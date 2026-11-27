<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domains\Integrations\Services\ApiTokenService;
use App\Domains\Integrations\Services\IdempotencyService;
use App\Domains\Sales\Services\SalesDashboardService;
use App\Domains\Sales\Services\SalesService;
use App\Models\Employee;
use App\Shared\Enums\SalesQuoteStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Тонкая JSON-оболочка Sales loop: все правила и побочные эффекты — в SalesService. */
final class SalesApiController extends ApiController
{
    public function __construct(
        ApiTokenService $tokens,
        IdempotencyService $idempotency,
        protected SalesService $sales,
        protected SalesDashboardService $dashboard,
    ) {
        parent::__construct($tokens, $idempotency);
    }

    public function dashboard(Request $request): JsonResponse
    {
        $token = $this->token($request);
        $employees = $this->tokens->scopeEmployees($token, 'sales.view', Employee::query())->get();

        return response()->json(['data' => $this->dashboard->forScope(
            (int) $token->company_id,
            $employees,
            (string) $this->tokens->scope($token, 'sales.view')?->value,
            $this->tokens->has($token, 'crm.view'),
            $request->only(['period_days', 'stale_days', 'limit']),
        )]);
    }

    public function quotes(Request $request): JsonResponse
    {
        $paginator = $this->sales->quotes($this->companyId($request), $this->filters($request));

        return response()->json([
            'data' => $paginator->map(fn ($quote): array => $this->sales->presentQuote($quote))->all(),
            'meta' => $this->sales->meta($paginator, $this->filters($request)),
        ]);
    }

    public function quote(Request $request, string $quote): JsonResponse
    {
        $model = $this->sales->quote($this->companyId($request), (int) $quote);
        $model->loadMissing('items.product');

        return response()->json(['data' => $this->sales->presentQuote($model)]);
    }

    public function storeQuote(Request $request): JsonResponse
    {
        $validated = $this->sales->validateQuote($request->all());
        $employee = $this->employee($request);
        $actor = $this->actor($request);

        return $this->mutate($request, function () use ($validated, $employee, $actor): JsonResponse {
            $quote = $this->sales->createQuote($employee, $actor, $validated);
            $quote->loadMissing('items.product');

            return response()->json(['data' => $this->sales->presentQuote($quote)], 201);
        });
    }

    public function sendQuote(Request $request, string $quote): JsonResponse
    {
        return $this->quoteTransition($request, (int) $quote, SalesQuoteStatus::Sent);
    }

    public function acceptQuote(Request $request, string $quote): JsonResponse
    {
        return $this->quoteTransition($request, (int) $quote, SalesQuoteStatus::Accepted);
    }

    public function rejectQuote(Request $request, string $quote): JsonResponse
    {
        return $this->quoteTransition($request, (int) $quote, SalesQuoteStatus::Rejected);
    }

    public function convertQuote(Request $request, string $quote): JsonResponse
    {
        $model = $this->sales->quote($this->companyId($request), (int) $quote);
        $validated = $this->sales->validateConvert($request->all());
        $employee = $this->employee($request);
        $actor = $this->actor($request);

        return $this->mutate($request, function () use ($model, $validated, $employee, $actor): JsonResponse {
            $order = $this->sales->convertQuote($employee, $actor, $model, $validated);
            $order->loadMissing('items.product', 'invoice');

            return response()->json(['data' => $this->sales->presentOrder($order)], 201);
        });
    }

    public function orders(Request $request): JsonResponse
    {
        $paginator = $this->sales->orders($this->companyId($request), $this->filters($request));

        return response()->json([
            'data' => $paginator->map(fn ($order): array => $this->sales->presentOrder($order))->all(),
            'meta' => $this->sales->meta($paginator, $this->filters($request)),
        ]);
    }

    public function order(Request $request, string $order): JsonResponse
    {
        $model = $this->sales->order($this->companyId($request), (int) $order);
        $model->loadMissing('items.product', 'invoice');

        return response()->json(['data' => $this->sales->presentOrder($model)]);
    }

    public function storeOrder(Request $request): JsonResponse
    {
        $validated = $this->sales->validateOrder($request->all());
        $employee = $this->employee($request);
        $actor = $this->actor($request);

        return $this->mutate($request, function () use ($validated, $employee, $actor): JsonResponse {
            $order = $this->sales->createOrder($employee, $actor, $validated);
            $order->loadMissing('items.product', 'invoice');

            return response()->json(['data' => $this->sales->presentOrder($order)], 201);
        });
    }

    public function confirmOrder(Request $request, string $order): JsonResponse
    {
        $model = $this->sales->order($this->companyId($request), (int) $order);
        $employee = $this->employee($request);
        $actor = $this->actor($request);

        return $this->mutate($request, function () use ($model, $employee, $actor): JsonResponse {
            $model = $this->sales->confirmOrder($employee, $actor, $model);
            $model->loadMissing('items.product', 'invoice');

            return response()->json(['data' => $this->sales->presentOrder($model)]);
        });
    }

    public function invoiceOrder(Request $request, string $order): JsonResponse
    {
        $model = $this->sales->order($this->companyId($request), (int) $order);
        $employee = $this->employee($request);
        $actor = $this->actor($request);

        return $this->mutate($request, function () use ($model, $employee, $actor): JsonResponse {
            $invoice = $this->sales->invoiceOrder($employee, $actor, $model);

            return response()->json(['data' => [
                'id' => (int) $invoice->id,
                'number' => $invoice->number,
                'status' => $invoice->status->value,
                'amount' => (float) $invoice->amount,
                'tax_amount' => (float) $invoice->tax_amount,
            ]], 201);
        });
    }

    public function shipOrder(Request $request, string $order): JsonResponse
    {
        $model = $this->sales->order($this->companyId($request), (int) $order);
        $employee = $this->employee($request);
        $actor = $this->actor($request);

        return $this->mutate($request, function () use ($model, $employee, $actor): JsonResponse {
            $model = $this->sales->shipOrder($employee, $actor, $model);
            $model->loadMissing('items.product', 'invoice');

            return response()->json(['data' => $this->sales->presentOrder($model)]);
        });
    }

    public function storePayment(Request $request, string $order): JsonResponse
    {
        $model = $this->sales->order($this->companyId($request), (int) $order);
        $validated = $this->sales->validatePayment($request->all());
        $employee = $this->employee($request);
        $actor = $this->actor($request);

        return $this->mutate($request, function () use ($model, $validated, $employee, $actor): JsonResponse {
            $payment = $this->sales->payOrder($employee, $actor, $model, $validated);

            return response()->json(['data' => [
                'id' => (int) $payment->id,
                'invoice_id' => (int) $payment->invoice_id,
                'amount' => (float) $payment->amount,
                'reference' => $payment->reference,
                'paid_at' => $payment->paid_at?->toDateString(),
            ]], 201);
        });
    }

    public function returns(Request $request): JsonResponse
    {
        $paginator = $this->sales->returns($this->companyId($request), $this->filters($request));

        return response()->json([
            'data' => $paginator->map(fn ($return): array => $this->sales->presentReturn($return))->all(),
            'meta' => $this->sales->meta($paginator, $this->filters($request)),
        ]);
    }

    public function returnDocument(Request $request, string $return): JsonResponse
    {
        $model = $this->sales->returnDocument($this->companyId($request), (int) $return);
        $model->loadMissing('items');

        return response()->json(['data' => $this->sales->presentReturn($model)]);
    }

    public function storeReturn(Request $request, string $order): JsonResponse
    {
        $model = $this->sales->order($this->companyId($request), (int) $order);
        $validated = $this->sales->validateReturn($request->all());
        $employee = $this->employee($request);
        $actor = $this->actor($request);

        return $this->mutate($request, function () use ($model, $validated, $employee, $actor): JsonResponse {
            $return = $this->sales->createReturn($employee, $actor, $model, $validated);
            $return->loadMissing('items');

            return response()->json(['data' => $this->sales->presentReturn($return)], 201);
        });
    }

    public function confirmReturn(Request $request, string $return): JsonResponse
    {
        $model = $this->sales->returnDocument($this->companyId($request), (int) $return);
        $validated = $this->sales->validateRefund($request->all());
        $employee = $this->employee($request);
        $actor = $this->actor($request);

        return $this->mutate($request, function () use ($model, $validated, $employee, $actor): JsonResponse {
            $model = $this->sales->confirmReturn($employee, $actor, $model, $validated);
            $model->loadMissing('items');

            return response()->json(['data' => $this->sales->presentReturn($model)]);
        });
    }

    public function cancelReturn(Request $request, string $return): JsonResponse
    {
        $model = $this->sales->returnDocument($this->companyId($request), (int) $return);
        $employee = $this->employee($request);
        $actor = $this->actor($request);

        return $this->mutate($request, function () use ($model, $employee, $actor): JsonResponse {
            $model = $this->sales->cancelReturn($employee, $actor, $model);
            $model->loadMissing('items');

            return response()->json(['data' => $this->sales->presentReturn($model)]);
        });
    }

    private function quoteTransition(Request $request, int $id, SalesQuoteStatus $status): JsonResponse
    {
        $model = $this->sales->quote($this->companyId($request), $id);
        $employee = $this->employee($request);
        $actor = $this->actor($request);

        return $this->mutate($request, function () use ($model, $status, $employee, $actor): JsonResponse {
            $model = $this->sales->changeQuoteStatus($employee, $actor, $model, $status);
            $model->loadMissing('items.product');

            return response()->json(['data' => $this->sales->presentQuote($model)]);
        });
    }

    /** @return array<int, string> */
    private function filters(Request $request): array
    {
        return $request->only(['q', 'status', 'page', 'per_page']);
    }

    private function companyId(Request $request): int
    {
        return (int) $this->token($request)->company_id;
    }

    private function employee(Request $request): Employee
    {
        return $this->me($request);
    }
}
