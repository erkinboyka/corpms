<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Sales\Services\SalesService;
use App\Http\Controllers\Controller;
use App\Models\CrmClient;
use App\Models\Employee;
use App\Models\FinAccount;
use App\Models\FinCategory;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesQuote;
use App\Models\SalesReturn;
use App\Models\Warehouse;
use App\Shared\Enums\FinDirection;
use App\Shared\Enums\FinPaymentMethod;
use App\Shared\Enums\SalesOrderStatus;
use App\Shared\Enums\SalesQuoteStatus;
use App\Shared\Enums\SalesReturnStatus;
use App\Support\PermissionService;
use App\Support\TenantGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Sales loop: права и HTTP-оболочка; правила Clean HTTP/tenant живут в SalesService. */
final class SalesController extends Controller
{
    public function __construct(
        protected SalesService $sales,
        protected PermissionService $permissions,
    ) {}

    public function quotesIndex(Request $request): View
    {
        $companyId = $this->companyId($request);

        return view('sales.quotes.index', [
            'quotes' => $this->sales->quotes($companyId, $request->only(['status', 'q', 'page', 'per_page'])),
            'clients' => CrmClient::query()->where('company_id', $companyId)->active()->orderBy('name')->get(),
            'products' => Product::query()->where('company_id', $companyId)->where('is_active', true)->orderBy('name')->get(),
            'warehouses' => Warehouse::query()->where('company_id', $companyId)->where('is_active', true)->orderBy('name')->get(),
            'status' => (string) $request->query('status', 'open'),
            'search' => (string) $request->query('q', ''),
            'statuses' => SalesQuoteStatus::cases(),
            'canManage' => $this->permissions->check($request->user(), 'sales.manage'),
        ]);
    }

    public function storeQuote(Request $request): RedirectResponse
    {
        $me = $this->me($request);
        $validated = $this->sales->validateQuote($request->all());
        $quote = $this->sales->createQuote($me, $request->user(), $validated);

        return redirect()->route('sales.quotes.index')->with('status', __('Предложение :number создано', ['number' => $quote->number]));
    }

    public function sendQuote(Request $request, SalesQuote $quote): RedirectResponse
    {
        $this->sales->changeQuoteStatus($this->me($request), $request->user(), $quote, SalesQuoteStatus::Sent);

        return back()->with('status', __('Предложение отправлено'));
    }

    public function acceptQuote(Request $request, SalesQuote $quote): RedirectResponse
    {
        $this->sales->changeQuoteStatus($this->me($request), $request->user(), $quote, SalesQuoteStatus::Accepted);

        return back()->with('status', __('Предложение принято'));
    }

    public function rejectQuote(Request $request, SalesQuote $quote): RedirectResponse
    {
        $this->sales->changeQuoteStatus($this->me($request), $request->user(), $quote, SalesQuoteStatus::Rejected);

        return back()->with('status', __('Предложение отклонено'));
    }

    public function convertQuote(Request $request, SalesQuote $quote): RedirectResponse
    {
        $validated = $this->sales->validateConvert($request->all());
        $order = $this->sales->convertQuote($this->me($request), $request->user(), $quote, $validated);

        return redirect()->route('sales.orders.show', $order)
            ->with('status', __('Заказ :number создан из предложения', ['number' => $order->number]));
    }

    public function ordersIndex(Request $request): View
    {
        $companyId = $this->companyId($request);

        return view('sales.orders.index', [
            'orders' => $this->sales->orders($companyId, $request->only(['status', 'q', 'page', 'per_page'])),
            'clients' => CrmClient::query()->where('company_id', $companyId)->active()->orderBy('name')->get(),
            'warehouses' => Warehouse::query()->where('company_id', $companyId)->where('is_active', true)->orderBy('name')->get(),
            'products' => Product::query()->where('company_id', $companyId)->where('is_active', true)->orderBy('name')->get(),
            'status' => (string) $request->query('status', 'open'),
            'search' => (string) $request->query('q', ''),
            'statuses' => SalesOrderStatus::cases(),
            'canManage' => $this->permissions->check($request->user(), 'sales.manage'),
        ]);
    }

    public function storeOrder(Request $request): RedirectResponse
    {
        $me = $this->me($request);
        $validated = $this->sales->validateOrder($request->all());
        $order = $this->sales->createOrder($me, $request->user(), $validated);

        return redirect()->route('sales.orders.show', $order)
            ->with('status', __('Заказ :number создан', ['number' => $order->number]));
    }

    public function returnsIndex(Request $request): View
    {
        return view('sales.returns.index', [
            'returns' => $this->sales->returns($this->companyId($request), $request->only(['status', 'q', 'page', 'per_page'])),
            'status' => (string) $request->query('status', ''),
            'search' => (string) $request->query('q', ''),
            'statuses' => SalesReturnStatus::cases(),
            'canManage' => $this->permissions->check($request->user(), 'sales.manage'),
        ]);
    }

    public function showOrder(Request $request, SalesOrder $order): View
    {
        $me = $this->me($request);
        TenantGuard::ensure($order, $me);
        $companyId = (int) $me->company_id;

        $order->load(['client', 'warehouse', 'deal', 'quote', 'creator', 'items.product', 'invoice.payments', 'returns.items']);

        return view('sales.orders.show', [
            'order' => $order,
            'accounts' => FinAccount::query()->where('company_id', $companyId)->active()->orderBy('name')->get(),
            'incomeCategories' => FinCategory::query()->where('company_id', $companyId)
                ->where('direction', FinDirection::Income)->active()->orderBy('name')->get(),
            'expenseCategories' => FinCategory::query()->where('company_id', $companyId)
                ->where('direction', FinDirection::Expense)->active()->orderBy('name')->get(),
            'methods' => FinPaymentMethod::cases(),
            'canManage' => $this->permissions->check($request->user(), 'sales.manage'),
        ]);
    }

    public function confirmOrder(Request $request, SalesOrder $order): RedirectResponse
    {
        $this->sales->confirmOrder($this->me($request), $request->user(), $order);

        return back()->with('status', __('Заказ подтверждён'));
    }

    public function invoiceOrder(Request $request, SalesOrder $order): RedirectResponse
    {
        $invoice = $this->sales->invoiceOrder($this->me($request), $request->user(), $order);

        return back()->with('status', __('Счёт :number выставлен', ['number' => $invoice->number]));
    }

    public function shipOrder(Request $request, SalesOrder $order): RedirectResponse
    {
        $this->sales->shipOrder($this->me($request), $request->user(), $order);

        return back()->with('status', __('Отгрузка по заказу проведена'));
    }

    public function storePayment(Request $request, SalesOrder $order): RedirectResponse
    {
        $validated = $this->sales->validatePayment($request->all());
        $payment = $this->sales->payOrder($this->me($request), $request->user(), $order, $validated);

        return back()->with('status', __('Платёж :reference принят', ['reference' => $payment->reference]));
    }

    public function storeReturn(Request $request, SalesOrder $order): RedirectResponse
    {
        $validated = $this->sales->validateReturn($request->all());
        $return = $this->sales->createReturn($this->me($request), $request->user(), $order, $validated);

        return redirect()->route('sales.orders.show', $order)
            ->with('status', __('Возврат :number создан', ['number' => $return->number]));
    }

    public function confirmReturn(Request $request, SalesReturn $return): RedirectResponse
    {
        $validated = $this->sales->validateRefund($request->all());
        $document = $this->sales->confirmReturn($this->me($request), $request->user(), $return, $validated);

        return redirect()->route('sales.orders.show', $document->order_id)
            ->with('status', __('Возврат :number проведён', ['number' => $document->number]));
    }

    public function cancelReturn(Request $request, SalesReturn $return): RedirectResponse
    {
        $this->sales->cancelReturn($this->me($request), $request->user(), $return);

        return back()->with('status', __('Возврат отменён'));
    }

    private function me(Request $request): Employee
    {
        $employee = $request->user()?->employee;
        \assert($employee instanceof Employee && $employee->company_id !== null);

        return $employee;
    }

    private function companyId(Request $request): int
    {
        return (int) $this->me($request)->company_id;
    }
}
