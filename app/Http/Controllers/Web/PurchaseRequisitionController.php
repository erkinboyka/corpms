<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Inventory\Services\InventoryService;
use App\Domains\Purchasing\Services\PurchaseRequisitionService;
use App\Http\Controllers\Controller;
use App\Models\PurchaseRequisition;
use App\Models\Supplier;
use App\Shared\Enums\PurchaseRequisitionStatus;
use App\Support\PermissionService;
use App\Support\TenantGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use LogicException;

/**
 * PROC-02: тонкий HTTP-слой над PurchaseRequisitionService.
 * Права проверяются и middleware маршрута, и здесь (оборона в глубину).
 */
class PurchaseRequisitionController extends Controller
{
    public function __construct(
        protected PurchaseRequisitionService $requisitions,
        protected InventoryService $inventory,
        protected PermissionService $permissions,
    ) {}

    public function index(Request $request): View
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        $companyId = (int) $me->company_id;

        $status = (string) $request->query('status');
        $search = trim((string) $request->query('q'));

        $query = PurchaseRequisition::query()
            ->where('company_id', $companyId)
            ->with(['requester', 'warehouse', 'department', 'items']);

        if ($status !== '') {
            $query->where('status', $status);
        }
        if ($search !== '') {
            $query->where(static function ($q) use ($search): void {
                $q->where('number', 'like', '%'.$search.'%')
                    ->orWhere('title', 'like', '%'.$search.'%');
            });
        }

        $requisitions = $query->orderByDesc('id')->paginate(30)->withQueryString();

        return view('purchases.requisitions.index', [
            'requisitions' => $requisitions,
            'statuses' => PurchaseRequisitionStatus::cases(),
            'statusFilter' => $status,
            'search' => $search,
            'warehouses' => $this->inventory->warehouses($companyId),
            'products' => $this->inventory->productsWithStock($companyId),
            'canManage' => $this->permissions->check($request->user(), 'purchases.manage'),
            'canApprove' => $this->permissions->check($request->user(), 'purchases.approve'),
        ]);
    }

    public function show(Request $request, PurchaseRequisition $requisition): View
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensure($requisition, $me);

        $requisition->load([
            'requester', 'department', 'warehouse', 'approver',
            'items.product', 'quotes.supplier', 'quotes.items', 'selectedQuote', 'convertedOrder',
        ]);

        return view('purchases.requisitions.show', [
            'requisition' => $requisition,
            'quotes' => $requisition->quotes,
            'suppliers' => Supplier::query()
                ->where('company_id', $me->company_id)
                ->where('is_active', true)
                ->orderBy('name')
                ->get(),
            'canManage' => $this->permissions->check($request->user(), 'purchases.manage'),
            'canApprove' => $this->permissions->check($request->user(), 'purchases.approve'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);

        if ($denied = $this->deny($request, 'purchases.manage')) {
            return $denied;
        }

        try {
            $data = $request->validate([
                'number' => ['sometimes', 'nullable', 'string', 'max:32'],
                'title' => ['required', 'string', 'max:150'],
                'warehouse_id' => ['required', 'integer'],
                'department_id' => ['sometimes', 'nullable', 'integer'],
                'requester_employee_id' => ['sometimes', 'nullable', 'integer'],
                'needed_by_date' => ['sometimes', 'nullable', 'date'],
                'currency' => ['sometimes', 'nullable', 'string', 'size:3'],
                'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
                'single_source_reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
                'items' => ['required', 'array', 'min:1'],
                'items.*.product_id' => ['sometimes', 'nullable', 'integer'],
                'items.*.name' => ['sometimes', 'nullable', 'string', 'max:150'],
                'items.*.specification' => ['sometimes', 'nullable', 'string', 'max:2000'],
                'items.*.quantity' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
                'items.*.unit' => ['sometimes', 'nullable', 'string', 'max:32'],
                'items.*.estimated_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
                'items.*.notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            ]);

            $requisition = $this->requisitions->create($me, $data);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        } catch (LogicException $exception) {
            return back()->withErrors(['status' => $exception->getMessage()])->withInput();
        }

        return redirect()->route('purchases.requisitions.show', $requisition)
            ->with('status', __('Заявка ').$requisition->number.__(' создана'));
    }

    public function submit(Request $request, PurchaseRequisition $requisition): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensure($requisition, $me);

        if ($denied = $this->deny($request, 'purchases.manage')) {
            return $denied;
        }

        try {
            $this->requisitions->submit($requisition, $request->user());
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        } catch (LogicException $exception) {
            return back()->withErrors(['status' => $exception->getMessage()]);
        }

        return back()->with('status', __('Заявка ').$requisition->number.__(' отправлена на согласование'));
    }

    public function approve(Request $request, PurchaseRequisition $requisition): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensure($requisition, $me);

        if ($denied = $this->deny($request, 'purchases.approve')) {
            return $denied;
        }

        try {
            $this->requisitions->approve($requisition, $request->user());
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        } catch (LogicException $exception) {
            return back()->withErrors(['status' => $exception->getMessage()]);
        }

        return back()->with('status', __('Заявка ').$requisition->number.__(' согласована'));
    }

    public function reject(Request $request, PurchaseRequisition $requisition): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensure($requisition, $me);

        if ($denied = $this->deny($request, 'purchases.manage')) {
            return $denied;
        }

        try {
            $this->requisitions->reject(
                $requisition,
                $request->user(),
                $request->input('rejected_reason'),
            );
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        } catch (LogicException $exception) {
            return back()->withErrors(['status' => $exception->getMessage()]);
        }

        return back()->with('status', __('Заявка ').$requisition->number.__(' отклонена'));
    }

    public function cancel(Request $request, PurchaseRequisition $requisition): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensure($requisition, $me);

        if ($denied = $this->deny($request, 'purchases.manage')) {
            return $denied;
        }

        try {
            $this->requisitions->cancel($requisition, $request->user());
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        } catch (LogicException $exception) {
            return back()->withErrors(['status' => $exception->getMessage()]);
        }

        return back()->with('status', __('Заявка ').$requisition->number.__(' отменена'));
    }

    public function convert(Request $request, PurchaseRequisition $requisition): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensure($requisition, $me);

        if ($denied = $this->deny($request, 'purchases.manage')) {
            return $denied;
        }

        try {
            $order = $this->requisitions->convertToPurchaseOrder($requisition, $request->user());
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        } catch (LogicException $exception) {
            return back()->withErrors(['status' => $exception->getMessage()]);
        }

        return redirect()->route('purchases.show', $order)
            ->with('status', __('Создан черновик заказа ').$order->number);
    }

    private function deny(Request $request, string $permission): ?RedirectResponse
    {
        if ($this->permissions->check($request->user(), $permission)) {
            return null;
        }

        return back()->withErrors(['permission' => __('Недостаточно прав для действия')]);
    }
}
