<?php

namespace App\Services;

use App\Models\DamageReport;
use App\Models\ReliefFundingAllocation;
use App\Models\ReliefFundingBatch;
use App\Models\ReliefFundingBudget;
use App\Models\ReliefFundingReview;
use App\Support\FundingMoney;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReliefFundingService
{
    public const DEFAULT_WEIGHTS = ['high' => 3, 'medium' => 2, 'low' => 1];

    public const STATUSES = [
        'pending_review' => 'Pending Review',
        'recommended' => 'Recommended',
        'approved' => 'Approved',
        'released' => 'Released',
        'cancelled' => 'Cancelled',
    ];

    public function __construct(
        private ReliefFundingAssessments $assessments,
        private ProportionalBudgetAllocator $allocator,
        private AuditTrailService $audit,
    ) {}

    public function saveBudget(Request $request, array $input, ?ReliefFundingBudget $budget = null, bool $reserveChange = false): ReliefFundingBudget
    {
        return $this->write(function () use ($request, $input, $budget, $reserveChange): ReliefFundingBudget {
            $budget = $budget ? ReliefFundingBudget::query()->lockForUpdate()->findOrFail($budget->id) : new ReliefFundingBudget;
            $previous = $budget->exists ? $budget->getAttributes() : [];
            $wasExisting = $budget->exists;

            if ($reserveChange) {
                $budget->fill(['reserve_type' => $input['reserve_type']]);
            } else {
                $budget->fill([
                    'name' => $input['name'],
                    'funding_period' => $input['funding_period'],
                    'funding_source' => $input['funding_source'],
                    'starts_on' => $input['starts_on'],
                    'ends_on' => $input['ends_on'],
                    'status' => $input['status'],
                    'remarks' => $input['remarks'] ?? null,
                    'total_centavos' => FundingMoney::centavos($input['total'], 'total'),
                    'prior_committed_centavos' => FundingMoney::centavos($input['prior_committed'] ?? '0', 'prior_committed'),
                    'prior_released_centavos' => FundingMoney::centavos($input['prior_released'] ?? '0', 'prior_released'),
                    'weights' => array_map('intval', $input['weights']),
                    'reserve_type' => $input['reserve_type'],
                ]);
            }

            $reserveValue = FundingMoney::centavos($input['reserve_value'], 'reserve_value');
            if ($budget->reserve_type === 'percent' && $reserveValue > 10000) {
                $this->invalid('reserve_value', 'The reserve percentage cannot exceed 100%.');
            }
            $budget->reserve_value = $reserveValue;
            // Round percentage reserves up to protect the entire required amount.
            $budget->reserve_centavos = $budget->reserve_type === 'percent'
                ? intdiv($budget->total_centavos * $reserveValue + 9999, 10000)
                : $reserveValue;

            if ($wasExisting && ! $reserveChange && $budget->reserve_centavos < (int) $previous['reserve_centavos']) {
                $this->invalid('reserve_value', 'Use the audited reserve adjustment to reduce the protected reserve.');
            }
            if ($budget->reserve_centavos > $budget->total_centavos) {
                $this->invalid('reserve_value', 'The reserve cannot exceed the total budget.');
            }
            $balance = $this->balance($budget);
            if ($budget->total_centavos < $budget->reserve_centavos + $balance['committed'] + $balance['released']) {
                $this->invalid('total', 'The budget must cover the protected reserve, all commitments and releases.');
            }
            if ($wasExisting && ! $reserveChange) {
                $oldPrior = (int) $previous['prior_committed_centavos'] + (int) $previous['prior_released_centavos'];
                $newPrior = $budget->prior_committed_centavos + $budget->prior_released_centavos;
                if (($oldPrior !== $newPrior || $budget->isDirty('prior_released_centavos')) && blank($input['change_reason'] ?? null)) {
                    $this->invalid('change_reason', 'Explain any change to existing commitments or releases.');
                }
            }
            $budget->save();
            $action = $reserveChange ? 'reserve_adjusted' : ($wasExisting ? 'budget_updated' : 'budget_created');
            $this->audit->log($request, 'Relief Funding', $action, 'Saved funding budget '.$budget->name.'.', $budget, [
                'before' => $previous,
                'after' => $budget->getAttributes(),
                'reason' => $input['change_reason'] ?? null,
            ], $budget->name);

            return $budget;
        });
    }

    public function balance(ReliefFundingBudget $budget): array
    {
        $totals = $budget->exists ? $budget->allocations()->whereIn('status', ['approved', 'released'])
            ->selectRaw('status, SUM(amount_centavos) AS total')->groupBy('status')->pluck('total', 'status') : collect();
        $committed = $budget->prior_committed_centavos + (int) ($totals['approved'] ?? 0);
        $released = $budget->prior_released_centavos + (int) ($totals['released'] ?? 0);
        $available = max(0, $budget->total_centavos - $budget->reserve_centavos - $committed - $released);

        return [
            'total' => $budget->total_centavos,
            'reserve' => $budget->reserve_centavos,
            'committed' => $committed,
            'released' => $released,
            'available' => $available,
        ];
    }

    public function rows(ReliefFundingBudget $budget): array
    {
        return $this->assessments->rows($budget, $this->assessments->eligibleReports($budget));
    }

    public function review(Request $request, ReliefFundingBudget $budget, int $reportId, array $input): void
    {
        $this->write(function () use ($request, $budget, $reportId, $input): void {
            $budget = ReliefFundingBudget::query()->lockForUpdate()->findOrFail($budget->id);
            $report = $this->assessments->reportForReview($budget, $reportId);
            $row = $this->assessments->rows($budget, $report->newCollection([$report]), true)[$reportId];
            $review = ReliefFundingReview::firstOrNew(['report_id' => $reportId]);
            $previous = $review->getAttributes();
            $original = $row['original'];
            $severity = $input['severity'] ?? null;
            $priority = $input['priority'] ?? null;
            $reason = $input['override_reason'] ?? null;
            $cost = isset($input['verified_cost']) ? FundingMoney::centavos($input['verified_cost'], 'verified_cost') : null;
            $prior = isset($input['prior_assistance']) ? FundingMoney::centavos($input['prior_assistance'], 'prior_assistance') : null;

            if (($severity !== null && $severity !== $original['severity'] || $priority !== null && $priority !== $original['priority']) && blank($reason)) {
                $this->invalid('override_reason', 'Explain the change to the advisory severity or priority.');
            }
            if (($cost !== null || $prior !== null) && blank($input['cost_basis'] ?? null)) {
                $this->invalid('cost_basis', 'Enter the assessment or reconciliation reference.');
            }
            $authorized = ReliefFundingAllocation::where('report_id', $reportId)
                ->whereIn('status', ['approved', 'released'])->sum('amount_centavos');
            if ($authorized > 0 && ($cost === null || $cost < $authorized + ($prior ?? 0))) {
                $this->invalid('verified_cost', 'Verified cost must cover existing approvals, releases and recorded prior assistance.');
            }

            $review->fill([
                'verified_cost_centavos' => $cost,
                'prior_assistance_centavos' => $prior,
                'cost_basis' => $input['cost_basis'] ?? null,
                'severity' => $severity === $original['severity'] ? null : $severity,
                'priority' => $priority === $original['priority'] ? null : $priority,
                'override_reason' => $reason,
                'original_recommendation' => $original,
                'reviewed_by' => $request->user()->user_id,
            ])->save();

            $this->audit->log($request, 'Relief Funding', 'assessment_reviewed', 'Reviewed the funding assessment for report '.$reportId.'.', $report, [
                'before' => $previous,
                'after' => $review->getAttributes(),
            ]);
        });
    }

    public function disposition(Request $request, ReliefFundingBudget $budget, int $reportId, array $input): void
    {
        $this->write(function () use ($request, $budget, $reportId, $input): void {
            $budget = ReliefFundingBudget::query()->lockForUpdate()->findOrFail($budget->id);
            $report = $this->assessments->reportForReview($budget, $reportId);
            $review = ReliefFundingReview::firstOrNew(['report_id' => $reportId]);
            $previous = $review->getAttributes();
            $action = $input['disposition'];
            $canonical = $action === 'duplicate' ? (int) ($input['canonical_report_id'] ?? 0) : null;

            if ($action === 'duplicate') {
                $target = DamageReport::query()->where('status', 'validated')->whereNull('archived_at')->find($canonical);
                if ($canonical === $reportId || ! $target
                    || ReliefFundingReview::where('report_id', $canonical)->whereNotNull('duplicate_of_report_id')->exists()
                    || ReliefFundingReview::where('duplicate_of_report_id', $reportId)->exists()) {
                    $this->invalid('canonical_report_id', 'Use a different validated primary report and resolve any existing duplicate links first.');
                }
                $hasLegacyDistribution = DB::table('relief_distributions')
                    ->join('recommendations', 'recommendations.recommendation_id', '=', 'relief_distributions.recommendation_id')
                    ->where('recommendations.report_id', $reportId)->exists();
                if (ReliefFundingAllocation::where('report_id', $reportId)->whereIn('status', ['approved', 'released'])->exists()
                    || ($hasLegacyDistribution && $review->prior_assistance_centavos === null) || $review->prior_assistance_centavos > 0) {
                    $this->invalid('canonical_report_id', 'Reconcile this report’s financial history before marking it duplicate.');
                }
            }
            if ($action === 'defer' && ($review->duplicate_of_report_id
                || $budget->allocations()->where('active_report_id', $reportId)->exists())) {
                $this->invalid('disposition', 'Only an unallocated primary report can be deferred.');
            }

            $distinct = $review->confirmed_distinct_from ?? [];
            $deferred = $review->deferred_budgets ?? [];
            if ($action === 'distinct') {
                $rows = $this->assessments->rows($budget, $this->assessments->eligibleReports($budget, true), true);
                $matches = $rows[$reportId]['possible_duplicate_ids'] ?? [];
                if ($matches === []) {
                    $this->invalid('disposition', 'This report has no unresolved duplicate match in the selected budget.');
                }
                $distinct = array_values(array_unique([...$distinct, ...$matches]));
            } elseif ($action === 'defer') {
                $deferred[$budget->id] = $input['disposition_reason'];
            } elseif ($action === 'restore') {
                $distinct = [];
                unset($deferred[$budget->id]);
            }

            $review->fill([
                'duplicate_of_report_id' => $canonical,
                'confirmed_distinct_from' => $distinct,
                'deferred_budgets' => $deferred,
                'disposition_reason' => $action === 'defer' ? $review->disposition_reason : $input['disposition_reason'],
                'reviewed_by' => $request->user()->user_id,
            ])->save();
            $this->audit->log($request, 'Relief Funding', 'assessment_disposition_changed', 'Updated funding eligibility for report '.$reportId.'.', $report, [
                'before' => $previous,
                'after' => $review->getAttributes(),
            ]);
        });
    }

    public function generate(Request $request, ReliefFundingBudget $budget, ?int $previousId = null, ?array $adjustment = null): ReliefFundingBatch
    {
        return $this->write(function () use ($request, $budget, $previousId, $adjustment): ReliefFundingBatch {
            $budget = ReliefFundingBudget::query()->lockForUpdate()->findOrFail($budget->id);
            $this->requireActive($budget);
            $previous = $previousId ? ReliefFundingBatch::where('budget_id', $budget->id)->findOrFail($previousId) : null;
            if ($previous && $previous->status !== 'recommended') {
                $this->invalid('distribution', 'Only a pending preview can be regenerated.');
            }

            $overrides = $previous?->overrides ?? [];
            if ($adjustment !== null) {
                $reportId = $adjustment['report_id'];
                if ($adjustment['remove']) {
                    unset($overrides[$reportId]);
                } else {
                    $overrides[$reportId] = ['amount' => $adjustment['amount'], 'reason' => $adjustment['reason']];
                }
            }
            ksort($overrides);
            $snapshot = $this->proposal($budget, $overrides);
            ReliefFundingBatch::where('budget_id', $budget->id)->where('status', 'recommended')
                ->where('generated_by', $request->user()->user_id)->update(['status' => 'cancelled']);
            $previous?->update(['status' => 'cancelled']);
            $batch = ReliefFundingBatch::create([
                'budget_id' => $budget->id,
                'status' => 'recommended',
                'generated_by' => $request->user()->user_id,
                'fingerprint' => $this->fingerprint($snapshot),
                'snapshot' => $snapshot,
                'overrides' => $overrides,
            ]);
            $this->audit->log($request, 'Relief Funding', 'distribution_generated', 'Generated a relief funding distribution preview.', $batch, [
                'budget_id' => $budget->id,
                'previous_preview' => $previousId,
                'proposed_centavos' => $snapshot['total_proposed'],
                'overrides' => $overrides,
                'adjustment' => $adjustment,
            ]);

            return $batch;
        });
    }

    public function approve(Request $request, ReliefFundingBatch $preview): void
    {
        $this->write(function () use ($request, $preview): void {
            $batch = ReliefFundingBatch::query()->lockForUpdate()->findOrFail($preview->id);
            if ($batch->status !== 'recommended') {
                $this->invalid('distribution', 'This distribution has already been processed.');
            }
            $budget = ReliefFundingBudget::query()->lockForUpdate()->findOrFail($batch->budget_id);
            $this->requireActive($budget);
            $snapshot = $this->proposal($budget, $batch->overrides);
            if (! hash_equals($batch->fingerprint, $this->fingerprint($snapshot))) {
                $this->invalid('distribution', 'The budget or assessments changed. Generate and review a new distribution.');
            }
            if ($snapshot['total_proposed'] === 0) {
                $this->invalid('distribution', 'The preview has no positive allocations to approve.');
            }

            foreach ($snapshot['events'] as $row) {
                if ($row['proposed'] === 0) {
                    continue;
                }
                $allocation = ReliefFundingAllocation::create([
                    'budget_id' => $budget->id,
                    'batch_id' => $batch->id,
                    'report_id' => $row['report_id'],
                    'active_report_id' => $row['report_id'],
                    'verified_cost_centavos' => $row['verified_cost'],
                    'unmet_need_centavos' => $row['outstanding'] - $row['proposed'],
                    'amount_centavos' => $row['proposed'],
                    'status' => 'approved',
                    'assessment' => $row,
                ]);
                $this->record($request, $allocation, 'approved');
            }

            $batch->update(['status' => 'approved', 'approved_by' => $request->user()->user_id, 'approved_at' => now()]);
            $this->audit->log($request, 'Relief Funding', 'distribution_approved', 'Approved a relief funding distribution.', $batch, [
                'budget_id' => $budget->id,
                'approved_centavos' => $snapshot['total_proposed'],
            ]);
        });
    }

    public function settle(Request $request, ReliefFundingAllocation $record, string $action, string $reference): void
    {
        $this->write(function () use ($request, $record, $action, $reference): void {
            $allocation = ReliefFundingAllocation::query()->lockForUpdate()->findOrFail($record->id);
            if ($allocation->status !== 'approved' || ! in_array($action, ['released', 'cancelled'], true)) {
                $this->invalid('allocation', 'Only an approved, unreleased allocation can be released or cancelled.');
            }
            $allocation->update([
                'status' => $action,
                'active_report_id' => $action === 'cancelled' ? null : $allocation->report_id,
            ]);
            $this->record($request, $allocation, $action, $reference);
            $this->audit->log($request, 'Relief Funding', 'allocation_'.$action, 'Updated a relief funding allocation.', $allocation, [
                'budget_id' => $allocation->budget_id,
                'report_id' => $allocation->report_id,
                'amount_centavos' => $allocation->amount_centavos,
                'reference' => $reference,
            ]);
        });
    }

    private function proposal(ReliefFundingBudget $budget, array $overrides): array
    {
        $balance = $this->balance($budget);
        $rows = $this->assessments->rows($budget, $this->assessments->eligibleReports($budget, true), true);
        $eligible = array_filter($rows, fn (array $row): bool => $row['eligible']);
        $scores = array_sum(array_column($eligible, 'score'));
        $available = $balance['available'];
        $fixed = [];

        foreach ($overrides as $id => $override) {
            if (! isset($eligible[$id]) || $override['amount'] < 0 || $override['amount'] > $eligible[$id]['outstanding']) {
                $this->invalid('allocation', 'An override is no longer eligible or exceeds verified outstanding need. Remove or correct it.');
            }
            $fixed[$id] = $override['amount'];
            $available -= $override['amount'];
        }
        if ($available < 0) {
            $this->invalid('allocation', 'The adjusted allocations exceed the available budget.');
        }

        $amounts = $fixed + $this->allocator->allocate($available, array_diff_key($eligible, $fixed));
        $proposed = array_sum($amounts);
        foreach ($rows as $id => &$row) {
            $row['proposed'] = $amounts[$id] ?? 0;
            $row['score_share'] = $this->share($row['score'], $scores);
            $row['allocation_share'] = $this->share($row['proposed'], $balance['available']);
            $row['amount_override'] = $overrides[$id]['reason'] ?? null;
            if ($row['eligible']) {
                $row['status'] = 'recommended';
                if ($row['proposed'] < $row['outstanding']) {
                    $row['warnings'][] = isset($overrides[$id])
                        ? 'The manual override leaves outstanding verified need.'
                        : 'Available funding leaves outstanding verified need.';
                }
            }
        }
        unset($row);

        $included = array_filter($rows, fn (array $row): bool => $row['duplicate_of'] === null);
        $need = array_sum(array_column($eligible, 'outstanding'));

        return [
            'budget' => $balance,
            'period' => [$budget->starts_on->toDateString(), $budget->ends_on->toDateString()],
            'weights' => $budget->weights,
            'total_events' => count($included),
            'eligible_events' => count($eligible),
            'total_families' => array_sum(array_column($included, 'families')),
            'total_score' => $scores,
            'verified_outstanding' => $need,
            'shortage' => max(0, $need - $balance['available']),
            'total_proposed' => $proposed,
            'remaining' => $balance['available'] - $proposed,
            'events' => $rows,
        ];
    }

    private function share(int $value, int $total): string
    {
        return FundingMoney::decimal($total === 0 ? 0 : intdiv($value * 10000 + intdiv($total, 2), $total)).'%';
    }

    private function requireActive(ReliefFundingBudget $budget): void
    {
        if (! $budget->isActive()) {
            $this->invalid('distribution', 'Select an active budget within its funding dates.');
        }
    }

    private function fingerprint(array $snapshot): string
    {
        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function record(Request $request, ReliefFundingAllocation $allocation, string $action, ?string $reference = null): void
    {
        DB::table('relief_funding_transactions')->insert([
            'allocation_id' => $allocation->id,
            'actor_id' => $request->user()->user_id,
            'action' => $action,
            'amount_centavos' => $allocation->amount_centavos,
            'reference' => $reference,
            'recorded_at' => now(),
        ]);
    }

    private function write(Closure $callback): mixed
    {
        return DB::transaction(function () use ($callback): mixed {
            // Take the write lock before any reads, including on SQLite. One lock also
            // serializes approvals across budgets that cover the same assistance need.
            DB::table('relief_funding_locks')->where('id', 1)->increment('revision');

            return $callback();
        }, 5);
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
