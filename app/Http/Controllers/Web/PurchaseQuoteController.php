<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Purchasing\Services\PurchaseQuoteService;
use App\Http\Controllers\Controller;
use App\Models\PurchaseQuote;
use App\Models\PurchaseRequisition;
use App\Support\PermissionService;
use App\Support\TenantGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * PROC-02: предложения поставщиков по заявке на закупку.
 */
class PurchaseQuoteController extends Controller
{
    public function __construct(
        protected PurchaseQuoteService $quotes,
        protected PermissionService $permissions,
    ) {}

    public function store(Request $request, PurchaseRequisition $requisition): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensure($requisition, $me);

        if ($denied = $this->deny($request)) {
            return $denied;
        }

        try {
            $data = $request->validate([
                'supplier_id' => ['required', 'integer'],
                'number' => ['sometimes', 'nullable', 'string', 'max:32'],
                'quoted_at' => ['sometimes', 'nullable', 'date'],
                'valid_until' => ['sometimes', 'nullable', 'date'],
                'currency' => ['sometimes', 'nullable', 'string', 'size:3'],
                'lead_time_days' => ['sometimes', 'nullable', 'integer', 'min:0'],
                'payment_terms' => ['sometimes', 'nullable', 'string', 'max:255'],
                'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
                'items' => ['required', 'array', 'min:1'],
                'items.*.requisition_item_id' => ['sometimes', 'nullable', 'integer'],
                'items.*.product_id' => ['sometimes', 'nullable', 'integer'],
                'items.*.name' => ['sometimes', 'nullable', 'string', 'max:150'],
                'items.*.quantity' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
                'items.*.unit_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            ]);

            $quote = $this->quotes->create($me, $requisition, $data);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        } catch (LogicException $exception) {
            return back()->withErrors(['status' => $exception->getMessage()])->withInput();
        }

        return back()->with('status', __('Предложение ').$quote->number.__(' добавлено'));
    }

    public function submit(Request $request, PurchaseQuote $quote): RedirectResponse
    {
        if ($denied = $this->prepare($request, $quote)) {
            return $denied;
        }

        try {
            $this->quotes->submit($quote, $request->user());
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        } catch (LogicException $exception) {
            return back()->withErrors(['status' => $exception->getMessage()]);
        }

        return back()->with('status', __('Предложение ').$quote->number.__(' подано'));
    }

    public function select(Request $request, PurchaseQuote $quote): RedirectResponse
    {
        if ($denied = $this->prepare($request, $quote)) {
            return $denied;
        }

        try {
            $this->quotes->selectWinner($quote, $request->user());
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        } catch (LogicException $exception) {
            return back()->withErrors(['status' => $exception->getMessage()]);
        }

        return back()->with('status', __('Выбран поставщик по предложению ').$quote->number);
    }

    public function reject(Request $request, PurchaseQuote $quote): RedirectResponse
    {
        if ($denied = $this->prepare($request, $quote)) {
            return $denied;
        }

        try {
            $this->quotes->reject($quote, $request->user());
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        } catch (LogicException $exception) {
            return back()->withErrors(['status' => $exception->getMessage()]);
        }

        return back()->with('status', __('Предложение ').$quote->number.__(' отклонено'));
    }

    /**
     * Проверяем и котировку, и родительскую заявку: дочерняя таблица не имеет
     * company_id, поэтому одного TenantGuard на quote недостаточно.
     */
    private function prepare(Request $request, PurchaseQuote $quote): ?RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);

        TenantGuard::ensure($quote, $me);
        $requisition = $quote->requisition;
        if ($requisition === null) {
            return back()->withErrors(['status' => __('Заявка предложения не найдена')]);
        }
        TenantGuard::ensure($requisition, $me);

        return $this->deny($request);
    }

    private function deny(Request $request): ?RedirectResponse
    {
        if ($this->permissions->check($request->user(), 'purchases.manage')) {
            return null;
        }

        return back()->withErrors(['permission' => __('Недостаточно прав для действия')]);
    }
}
