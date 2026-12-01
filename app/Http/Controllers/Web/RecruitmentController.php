<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Recruitment\Services\RecruitmentService;
use App\Http\Controllers\Controller;
use App\Models\RecruitmentCandidate;
use App\Models\RecruitmentVacancy;
use App\Support\TenantGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use LogicException;

class RecruitmentController extends Controller
{
    public function __construct(protected RecruitmentService $service) {}

    public function index(Request $request): View
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        $vacancies = RecruitmentVacancy::query()->where('company_id', $me->company_id)->withCount('candidates')->orderByDesc('id')->get();
        $candidates = RecruitmentCandidate::query()->where('company_id', $me->company_id)->with(['vacancy', 'employee'])->orderByDesc('id')->get();

        return view('recruitment.index', compact('vacancies', 'candidates', 'me'));
    }

    public function storeVacancy(Request $request): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'department_id' => ['nullable', 'integer'],
            'description' => ['nullable', 'string'],
            'status' => ['nullable', 'in:draft,open,closed'],
        ]);
        $vacancy = $this->service->createVacancy($request->user(), $validated);

        return back()->with('status', __('Вакансия «').$vacancy->title.__('» создана'));
    }

    public function storeCandidate(Request $request): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        $validated = $request->validate([
            'vacancy_id' => ['nullable', 'integer'],
            'first_name' => ['required', 'string', 'max:120'],
            'last_name' => ['required', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'status' => ['nullable', 'in:new,screening,interview,offer,hired,rejected'],
        ]);
        $candidate = $this->service->createCandidate($request->user(), $validated);

        return back()->with('status', __('Кандидат добавлен'));
    }

    public function scheduleInterview(Request $request, RecruitmentCandidate $candidate): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensureReference('recruitment_candidates', (int) $candidate->id, $me);
        $validated = $request->validate([
            'scheduled_at' => ['nullable', 'date'],
            'interviewer_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string'],
            'result' => ['nullable', 'in:pending,passed,failed'],
        ]);
        $this->service->scheduleInterview($request->user(), $candidate, $validated);

        return back()->with('status', __('Интервью запланировано'));
    }

    public function hire(Request $request, RecruitmentCandidate $candidate): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensureReference('recruitment_candidates', (int) $candidate->id, $me);
        try {
            $employee = $this->service->hire($request->user(), $candidate);
        } catch (LogicException $e) {
            return back()->withErrors(['hire' => $e->getMessage()]);
        }

        return back()->with('status', __('Кандидат принят на работу (сотрудник #').$employee->id.__(')'));
    }
}
