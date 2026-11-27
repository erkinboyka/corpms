<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Support\Services\AutomationRuleService;
use App\Domains\Support\Services\SupportTicketService;
use App\Http\Controllers\Controller;
use App\Models\CrmClient;
use App\Models\Employee;
use App\Models\SupportTicket;
use App\Models\User;
use App\Shared\Enums\SupportTicketChannel;
use App\Shared\Enums\SupportTicketPriority;
use App\Shared\Enums\SupportTicketStatus;
use App\Support\PermissionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Helpdesk: тонкая HTTP-оболочка над SupportTicketService. */
final class SupportTicketController extends Controller
{
    public function __construct(
        protected SupportTicketService $tickets,
        protected AutomationRuleService $automation,
        protected PermissionService $permissions,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        \assert($user instanceof User);
        $employee = $this->me($request);

        return view('support.tickets.index', [
            'report' => $this->tickets->forUser($user, (int) $employee->company_id, $request->only(['status', 'priority', 'q', 'per_page'])),
            'statuses' => SupportTicketStatus::cases(),
            'priorities' => SupportTicketPriority::cases(),
            'channels' => SupportTicketChannel::cases(),
            'clients' => CrmClient::query()->where('company_id', $employee->company_id)->orderBy('name')->limit(200)->get(),
            'canManage' => $this->permissions->check($user, 'support.manage'),
        ]);
    }

    public function show(Request $request, SupportTicket $ticket): View
    {
        $employee = $this->me($request);
        $companyId = (int) $employee->company_id;

        return view('support.tickets.show', [
            'ticket' => $this->tickets->find($companyId, (int) $ticket->id, $employee),
            'history' => $this->tickets->history($ticket),
            'runs' => $this->automation->runs($companyId, $ticket),
            'statuses' => SupportTicketStatus::cases(),
            'priorities' => SupportTicketPriority::cases(),
            'employees' => Employee::query()->where('company_id', $companyId)->where('status', 'active')->orderBy('last_name')->get(),
            'canManage' => $this->permissions->check($request->user(), 'support.manage'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $employee = $this->me($request);
        $this->tickets->create(
            (int) $employee->company_id,
            $employee,
            $request->user(),
            $request->only([
                'subject', 'description', 'priority', 'channel', 'client_id', 'deal_id',
                'assignee_id', 'requester_name', 'requester_email', 'requester_phone', 'business_key',
            ]),
        );

        return back()->with('status', __('Тикет создан'));
    }

    public function message(Request $request, SupportTicket $ticket): RedirectResponse
    {
        $employee = $this->me($request);
        $this->tickets->addMessage(
            (int) $employee->company_id,
            $employee,
            $request->user(),
            $ticket,
            $request->only(['body', 'is_internal']),
        );

        return back()->with('status', __('Сообщение добавлено'));
    }

    public function changeStatus(Request $request, SupportTicket $ticket): RedirectResponse
    {
        $employee = $this->me($request);
        $this->tickets->changeStatus(
            (int) $employee->company_id,
            $employee,
            $request->user(),
            $ticket,
            (string) $request->input('status'),
        );

        return back()->with('status', __('Статус тикета обновлён'));
    }

    public function assign(Request $request, SupportTicket $ticket): RedirectResponse
    {
        $employee = $this->me($request);
        $assignee = $request->input('assignee_id');
        $this->tickets->assign(
            (int) $employee->company_id,
            $employee,
            $request->user(),
            $ticket,
            $assignee === null || $assignee === '' ? null : (int) $assignee,
        );

        return back()->with('status', __('Ответственный назначен'));
    }

    public function setPriority(Request $request, SupportTicket $ticket): RedirectResponse
    {
        $employee = $this->me($request);
        $this->tickets->setPriority(
            (int) $employee->company_id,
            $employee,
            $request->user(),
            $ticket,
            (string) $request->input('priority'),
        );

        return back()->with('status', __('Приоритет тикета обновлён'));
    }

    private function me(Request $request): Employee
    {
        $user = $request->user();
        \assert($user instanceof User);
        $employee = $user->employee;
        \assert($employee instanceof Employee && $employee->company_id !== null);

        return $employee;
    }
}
