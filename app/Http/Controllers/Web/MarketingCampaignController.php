<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Support\Services\MarketingCampaignService;
use App\Http\Controllers\Controller;
use App\Models\CrmClient;
use App\Models\Employee;
use App\Models\MarketingCampaign;
use App\Models\User;
use App\Shared\Enums\MarketingCampaignStatus;
use App\Support\PermissionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Планирование кампаний без реальной отправки email. */
final class MarketingCampaignController extends Controller
{
    public function __construct(
        protected MarketingCampaignService $campaigns,
        protected PermissionService $permissions,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        \assert($user instanceof User);
        $employee = $user->employee;
        \assert($employee instanceof Employee && $employee->company_id !== null);

        return view('marketing.campaigns.index', [
            'report' => $this->campaigns->presentCampaigns((int) $employee->company_id, $request->only(['status', 'q', 'per_page'])),
            'statuses' => MarketingCampaignStatus::cases(),
            'clients' => CrmClient::query()->where('company_id', $employee->company_id)->orderBy('name')->limit(200)->get(),
            'canManage' => $this->permissions->check($user, 'marketing.manage'),
        ]);
    }

    public function show(Request $request, MarketingCampaign $campaign): View
    {
        $companyId = $this->companyId($request);

        return view('marketing.campaigns.show', [
            'campaign' => $this->campaigns->find($companyId, (int) $campaign->id, $this->me($request)),
            'recipients' => $this->campaigns->recipients($campaign),
            'canManage' => $this->permissions->check($request->user(), 'marketing.manage'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $companyId = $this->companyId($request);
        $this->campaigns->create($companyId, $this->me($request), $request->user(), $this->input($request));

        return back()->with('status', __('Кампания создана; письма не отправлялись'));
    }

    public function update(Request $request, MarketingCampaign $campaign): RedirectResponse
    {
        $companyId = $this->companyId($request);
        $this->campaigns->update($companyId, $this->me($request), $request->user(), $campaign, $this->input($request));

        return back()->with('status', __('Кампания обновлена'));
    }

    public function prepare(Request $request, MarketingCampaign $campaign): RedirectResponse
    {
        $companyId = $this->companyId($request);
        $this->campaigns->prepare($companyId, $this->me($request), $request->user(), $campaign);

        return back()->with('status', __('Кампания подготовлена; отправка не выполнялась'));
    }

    public function cancel(Request $request, MarketingCampaign $campaign): RedirectResponse
    {
        $companyId = $this->companyId($request);
        $this->campaigns->cancel($companyId, $this->me($request), $request->user(), $campaign);

        return back()->with('status', __('Кампания отменена'));
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        $input = $request->only(['name', 'subject', 'body', 'scheduled_at']);
        $audience = $request->input('audience', []);
        $input['audience'] = is_array($audience) ? $audience : [];

        return $input;
    }

    private function me(Request $request): Employee
    {
        $user = $request->user();
        \assert($user instanceof User);
        $employee = $user->employee;
        \assert($employee instanceof Employee && $employee->company_id !== null);

        return $employee;
    }

    private function companyId(Request $request): int
    {
        return (int) $this->me($request)->company_id;
    }
}
