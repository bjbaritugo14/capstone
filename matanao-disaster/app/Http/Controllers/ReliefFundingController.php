<?php

namespace App\Http\Controllers;

use App\Models\ReliefFundingAllocation;
use App\Models\ReliefFundingBatch;
use App\Models\ReliefFundingBudget;
use App\Services\ReliefFundingService;
use App\Support\FundingMoney;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReliefFundingController extends Controller
{
    public function __construct(private ReliefFundingService $funding) {}

    public function index(Request $request): View
    {
        $role = $request->user()->role?->role_name;
        $canFund = $role === 'dswd';
        $canViewFinance = $role !== 'mdrrmo';
        $budgets = ReliefFundingBudget::query()->latest('starts_on')->latest('id')->get();
        $budget = $request->filled('budget')
            ? $budgets->find($request->integer('budget'))
            : ($budgets->first(fn (ReliefFundingBudget $period): bool => $period->isActive()) ?? $budgets->first());

        if (! $budget) {
            return view('dswd.budget-allocation', compact('budgets', 'budget', 'canFund', 'canViewFinance'));
        }

        $balance = $this->funding->balance($budget);
        $rows = collect($this->funding->rows($budget));
        $canonical = $rows->whereNull('duplicate_of');
        $allocations = $budget->allocations()->latest('id')->get();
        $active = $allocations->whereIn('status', ['approved', 'released']);
        $batch = $canViewFinance && $request->filled('preview')
            ? ReliefFundingBatch::where('budget_id', $budget->id)->findOrFail($request->integer('preview'))
            : null;
        $preview = $batch?->snapshot;
        $totals = [
            'recommended' => $canonical->sum('recommended_cash'),
            'shortage' => max(0, $canonical->sum('outstanding') - $balance['available']),
            'pending' => $canonical->where('status', 'pending_review')->filter(fn ($row) => $row['outstanding'] !== 0)->count(),
            'utilization' => $this->utilization($balance),
        ];
        $breakdowns = $this->breakdowns($active);
        $previewBarangays = collect($preview['events'] ?? [])->whereNull('duplicate_of')->groupBy('barangay')
            ->map(fn (Collection $events): array => ['events' => $events->count(), 'families' => $events->sum('families'), 'total' => $events->sum('proposed')])
            ->sortKeys();

        $cases = $this->cases($request, $rows, $batch, $canViewFinance);
        $batches = $canViewFinance ? ReliefFundingBatch::where('budget_id', $budget->id)->latest('id')->paginate(10, ['*'], 'batch_page')->withQueryString() : null;
        $ledger = $canViewFinance ? $budget->allocations()->latest('id')->paginate(10, ['*'], 'ledger_page')->withQueryString() : null;

        return view('dswd.budget-allocation', compact(
            'budgets', 'budget', 'balance', 'totals', 'breakdowns', 'batch', 'preview', 'previewBarangays',
            'cases', 'batches', 'ledger', 'canFund', 'canViewFinance',
        ));
    }

    public function show(ReliefFundingBudget $budget, int $report): View
    {
        $row = $this->funding->rows($budget)[$report] ?? null;
        $canReview = $row !== null;
        $history = $this->history($budget, $report);
        abort_unless($row || $history->isNotEmpty(), 404);
        if (! $row) {
            $allocation = $budget->allocations()->where('report_id', $report)->latest('id')->firstOrFail();
            $row = $allocation->assessment;
            $row['status'] = $allocation->status;
        }

        return view('dswd.budget-allocation-case', [
            'budget' => $budget,
            'row' => $row,
            'history' => $history,
            'canFund' => request()->user()->role?->role_name === 'dswd',
            'canReview' => $canReview,
        ]);
    }

    public function review(Request $request, ReliefFundingBudget $budget, int $report): RedirectResponse
    {
        $money = 'regex:'.FundingMoney::INPUT_PATTERN;
        $data = $request->validate([
            'verified_cost' => ['nullable', $money],
            'prior_assistance' => ['nullable', $money],
            'cost_basis' => ['nullable', 'string', 'max:2000'],
            'severity' => ['nullable', 'in:minor,moderate,severe'],
            'priority' => ['nullable', 'in:low,medium,high'],
            'override_reason' => ['nullable', 'string', 'max:2000'],
        ]);
        $this->funding->review($request, $budget, $report, $data);

        return back()->with('status', 'Funding assessment saved.');
    }

    public function disposition(Request $request, ReliefFundingBudget $budget, int $report): RedirectResponse
    {
        $data = $request->validate([
            'disposition' => ['required', 'in:duplicate,distinct,defer,restore'],
            'canonical_report_id' => ['required_if:disposition,duplicate', 'nullable', 'integer', 'min:1'],
            'disposition_reason' => ['required', 'string', 'max:2000'],
        ]);
        $this->funding->disposition($request, $budget, $report, $data);

        return back()->with('status', 'Funding eligibility updated.');
    }

    public function generate(Request $request, ReliefFundingBudget $budget): RedirectResponse
    {
        $data = $request->validate([
            'previous' => ['nullable', 'integer', 'min:1'],
            'report_id' => ['required_with:adjustment', 'nullable', 'integer', 'min:1'],
            'adjustment' => ['nullable', 'in:set,remove'],
            'amount' => ['required_if:adjustment,set', 'nullable', 'regex:'.FundingMoney::INPUT_PATTERN],
            'reason' => ['required_with:adjustment', 'nullable', 'string', 'max:2000'],
        ]);
        $adjustment = isset($data['adjustment']) ? [
            'report_id' => (int) $data['report_id'],
            'amount' => isset($data['amount']) ? FundingMoney::centavos($data['amount']) : null,
            'reason' => $data['reason'],
            'remove' => $data['adjustment'] === 'remove',
        ] : null;
        $batch = $this->funding->generate($request, $budget, isset($data['previous']) ? (int) $data['previous'] : null, $adjustment);

        return $this->dashboard($budget->id, $batch->id)->with('status', 'Distribution generated. Review the full preview before approval.');
    }

    public function approve(Request $request, ReliefFundingBatch $batch): RedirectResponse
    {
        $this->funding->approve($request, $batch);

        return $this->dashboard($batch->budget_id, $batch->id)->with('status', 'Distribution approved and funds committed.');
    }

    public function release(Request $request, ReliefFundingAllocation $allocation): RedirectResponse
    {
        return $this->settle($request, $allocation, 'released', 'Release reference');
    }

    public function cancel(Request $request, ReliefFundingAllocation $allocation): RedirectResponse
    {
        return $this->settle($request, $allocation, 'cancelled', 'Cancellation reason');
    }

    public function export(ReliefFundingBudget $budget): StreamedResponse
    {
        $balance = $this->funding->balance($budget);
        $rows = $this->funding->rows($budget);
        $breakdowns = $this->breakdowns($budget->allocations()->whereIn('status', ['approved', 'released'])->get());
        $history = $this->history($budget);
        $utilization = $this->utilization($balance);

        return response()->streamDownload(function () use ($budget, $balance, $rows, $breakdowns, $history, $utilization): void {
            $file = fopen('php://output', 'w');
            $line = function (array $fields) use ($file): void {
                $fields = array_map(fn ($field) => is_string($field) && preg_match('/^[\s]*[=+@-]|^[\r\n\t]/u', $field) ? "'".$field : $field, $fields);
                fputcsv($file, $fields, escape: '');
            };

            $line(['Funding budget', $budget->name, $budget->funding_period, $budget->funding_source]);
            $line(['Total (PHP)', 'Reserve (PHP)', 'Committed (PHP)', 'Released (PHP)', 'Available (PHP)', 'Utilization']);
            $line([...array_values(array_map(fn (int $amount): string => FundingMoney::decimal($amount), $balance)), $utilization.'%']);
            foreach ($breakdowns as $dimension => $groups) {
                $line([]);
                $line([str($dimension)->headline()->toString(), 'Authorized (PHP)', 'Released (PHP)']);
                foreach ($groups as $name => $group) {
                    $line([$name, FundingMoney::decimal($group['total']), FundingMoney::decimal($group['released'])]);
                }
            }
            $line([]);
            $line(['Report', 'Recommendation', 'Barangay', 'Disaster type', 'Priority', 'Funding status', 'Verified cost (PHP)', 'Unmet need (PHP)', 'Review notes']);
            foreach ($rows as $row) {
                $line([
                    $row['report_id'], $row['recommendation_id'], $row['barangay'], $row['disaster_type'], $row['priority'],
                    ReliefFundingService::STATUSES[$row['status']],
                    $row['verified_cost'] === null ? null : FundingMoney::decimal($row['verified_cost']),
                    $row['outstanding'] === null ? null : FundingMoney::decimal($row['outstanding']),
                    implode(' ', [...$row['warnings'], $row['disposition']]),
                ]);
            }
            $line([]);
            $line(['Allocation', 'Report', 'Transaction', 'Amount (PHP)', 'Officer ID', 'Recorded at', 'Reference']);
            foreach ($history as $entry) {
                $line([$entry->allocation_id, $entry->report_id, $entry->action, FundingMoney::decimal((int) $entry->amount_centavos), $entry->actor_id, $entry->recorded_at, $entry->reference]);
            }
            fclose($file);
        }, 'relief-funding-'.$budget->id.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function history(ReliefFundingBudget $budget, ?int $report = null): Collection
    {
        return DB::table('relief_funding_transactions as transactions')
            ->join('relief_funding_allocations as allocations', 'allocations.id', '=', 'transactions.allocation_id')
            ->leftJoin('users', 'users.user_id', '=', 'transactions.actor_id')
            ->where('allocations.budget_id', $budget->id)
            ->when($report !== null, fn ($query) => $query->where('allocations.report_id', $report))
            ->orderByDesc('transactions.id')
            ->get(['transactions.*', 'allocations.report_id', 'users.full_name']);
    }

    private function breakdowns(Collection $allocations): array
    {
        $breakdowns = [];
        foreach (['barangay', 'priority', 'disaster_type'] as $dimension) {
            $breakdowns[$dimension] = $allocations->groupBy('assessment.'.$dimension)
                ->map(fn (Collection $group): array => [
                    'total' => $group->sum('amount_centavos'),
                    'released' => $group->where('status', 'released')->sum('amount_centavos'),
                ])->sortKeys();
        }

        return $breakdowns;
    }

    private function cases(Request $request, Collection $rows, ?ReliefFundingBatch $batch, bool $canViewFinance): LengthAwarePaginator
    {
        $search = strtolower(trim($request->string('q')->limit(120)->toString()));
        $priority = $request->string('priority')->toString();
        $status = $request->string('status')->toString();
        $cases = $rows->map(function (array $row) use ($batch): array {
            $snapshot = $batch?->status === 'recommended' ? ($batch->snapshot['events'][$row['report_id']] ?? null) : null;
            $row['proposed'] = $snapshot['proposed'] ?? null;
            if ($snapshot && in_array($row['status'], ['pending_review', 'cancelled'], true)) {
                $row['status'] = $snapshot['status'];
            }

            return $row;
        })->filter(fn (array $row): bool => ($search === '' || str_contains(strtolower(implode(' ', [
            $row['report_id'], $row['recommendation_id'], $row['barangay'], $row['disaster_type'],
        ])), $search)) && ($priority === '' || $row['priority'] === $priority) && ($status === '' || $row['status'] === $status));
        $sortBy = $request->string('sort')->toString();
        $sort = match ($sortBy === 'need' && ! $canViewFinance ? '' : $sortBy) {
            'barangay' => ['barangay', 'asc'],
            'priority' => ['weight', 'desc'],
            'need' => ['outstanding', 'desc'],
            'families' => ['families', 'desc'],
            default => ['report_id', 'desc'],
        };
        $cases = $cases->sortBy([$sort, ['report_id', 'asc']])->values();
        $page = LengthAwarePaginator::resolveCurrentPage();

        return (new LengthAwarePaginator($cases->forPage($page, 15), $cases->count(), 15, $page, ['path' => $request->url()]))->withQueryString();
    }

    private function utilization(array $balance): int
    {
        return $balance['total'] === 0 ? 0 : intdiv(($balance['committed'] + $balance['released']) * 100, $balance['total']);
    }

    private function settle(Request $request, ReliefFundingAllocation $allocation, string $action, string $label): RedirectResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:2000']], [], ['reference' => $label]);
        $this->funding->settle($request, $allocation, $action, $data['reference']);

        return back()->with('status', $action === 'released' ? 'Fund release recorded.' : 'Allocation cancelled and balance restored.');
    }

    private function dashboard(int $budget, int $preview): RedirectResponse
    {
        return redirect()->route('dswd.budget-allocation.index', compact('budget', 'preview'));
    }
}
