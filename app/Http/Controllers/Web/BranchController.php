<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class BranchController extends Controller
{
    public function index(Request $request): View
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        $branches = Branch::query()->where('company_id', $me->company_id)->orderBy('name')->get();

        return view('branches.index', compact('branches', 'me'));
    }

    public function store(Request $request): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string'],
        ]);
        Branch::create([
            'company_id' => $me->company_id,
            'code' => $validated['code'],
            'name' => $validated['name'],
            'address' => $validated['address'] ?? null,
            'created_by' => $request->user()->id,
        ]);

        return back()->with('status', __('Филиал добавлен'));
    }
}
