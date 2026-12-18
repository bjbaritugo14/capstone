<?php

namespace App\Http\Controllers;

use App\Models\ReliefFundingBudget;
use App\Services\ReliefFundingService;
use App\Support\FundingMoney;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ReliefFundingBudgetController extends Controller
{
    public function index(Request $request, ReliefFundingService $funding): View
    {
        $budgets = ReliefFundingBudget::query()->latest('starts_on')->get();
        $budget = $budgets->find($request->integer('budget'));
        $balance = $budget ? $funding->balance($budget) : null;
        $weights = $budget?->weights ?? ReliefFundingService::DEFAULT_WEIGHTS;

        return view('dswd.relief-funding-budgets', compact('budgets', 'budget', 'balance', 'weights'));
    }

    public function store(Request $request, ReliefFundingService $funding): RedirectResponse
    {
        $budget = $funding->saveBudget($request, $this->validateBudget($request));

        return $this->saved($budget);
    }

    public function update(Request $request, ReliefFundingBudget $budget, ReliefFundingService $funding): RedirectResponse
    {
        $funding->saveBudget($request, $this->validateBudget($request), $budget);

        return $this->saved($budget);
    }

    public function reserve(Request $request, ReliefFundingBudget $budget, ReliefFundingService $funding): RedirectResponse
    {
        $data = $request->validate([
            'reserve_type' => ['required', 'in:fixed,percent'],
            'reserve_value' => ['required', 'regex:'.FundingMoney::INPUT_PATTERN],
            'change_reason' => ['required', 'string', 'max:2000'],
        ]);
        $funding->saveBudget($request, $data, $budget, reserveChange: true);

        return $this->saved($budget, 'Protected reserve adjusted and recorded in the audit trail.');
    }

    private function validateBudget(Request $request): array
    {
        $money = 'regex:'.FundingMoney::INPUT_PATTERN;

        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'funding_period' => ['required', 'string', 'max:255'],
            'funding_source' => ['required', 'string', 'max:255'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'status' => ['required', 'in:draft,active,closed'],
            'total' => ['required', $money],
            'reserve_type' => ['required', 'in:fixed,percent'],
            'reserve_value' => ['required', $money],
            'prior_committed' => ['nullable', $money],
            'prior_released' => ['nullable', $money],
            'weights' => ['required', 'array:high,medium,low'],
            'weights.high' => ['required', 'integer', 'max:100', 'gt:weights.medium'],
            'weights.medium' => ['required', 'integer', 'max:100', 'gt:weights.low'],
            'weights.low' => ['required', 'integer', 'between:1,100'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'change_reason' => ['nullable', 'string', 'max:2000'],
        ]);
    }

    private function saved(ReliefFundingBudget $budget, string $message = 'Funding budget saved.'): RedirectResponse
    {
        return redirect()->route('dswd.budget-allocation.budgets.index', ['budget' => $budget->id])->with('status', $message);
    }
}
