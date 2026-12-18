<?php

namespace App\Services;

use App\Models\AffectedFamily;
use App\Models\DamageReport;
use App\Models\ReliefFundingAllocation;
use App\Models\ReliefFundingBudget;
use App\Models\ReliefFundingReview;
use App\Models\ResourceRecommendation;
use App\Support\FundingMoney;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ReliefFundingAssessments
{
    public function __construct(private DecisionTreeRecommendationService $decisionTree) {}

    public function eligibleReports(ReliefFundingBudget $budget, bool $lock = false): Collection
    {
        return $this->reportsForPeriod($budget)->orderBy('report_id')
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->get();
    }

    public function reportForReview(ReliefFundingBudget $budget, int $reportId): DamageReport
    {
        return $this->reportsForPeriod($budget)->lockForUpdate()->findOrFail($reportId);
    }

    private function reportsForPeriod(ReliefFundingBudget $budget): Builder
    {
        return DamageReport::query()
            ->where('status', 'validated')
            ->whereNull('archived_at')
            ->where('incident_datetime', '<', $budget->ends_on->addDay()->toDateString())
            ->where(function (Builder $query) use ($budget): void {
                $query->where('incident_datetime', '>=', $budget->starts_on->toDateString())
                    ->orWhereIn('report_id', ReliefFundingReview::query()->select('report_id')->whereRaw(
                        'verified_cost_centavos > COALESCE(prior_assistance_centavos, 0) + COALESCE((
                            SELECT SUM(amount_centavos) FROM relief_funding_allocations
                            WHERE relief_funding_allocations.report_id = relief_funding_reviews.report_id
                            AND status IN (?, ?)
                        ), 0)', ['approved', 'released']
                    ))
                    ->orWhereIn('report_id', $budget->allocations()->select('report_id')->whereIn('status', ['approved', 'released']));
            });
    }

    public function rows(ReliefFundingBudget $budget, Collection $reports, bool $lock = false): array
    {
        $reportIds = $reports->modelKeys();
        $lockRelation = fn ($query) => $query->when($lock, fn ($query) => $query->lockForUpdate());
        $reports->load([
            'location.barangay',
            'validations' => $lockRelation,
            'affectedFamilyRecords' => fn ($query) => $lockRelation($query->orderBy('family_id')),
            'recommendation' => fn ($query) => $lockRelation($query->orderByDesc('generated_at')->orderByDesc('recommendation_id')),
        ]);

        $reviews = ReliefFundingReview::query()->whereIn('report_id', $reportIds)->get()->keyBy('report_id');
        $familyGroups = $reports->mapWithKeys(fn (DamageReport $report): array => [
            $report->report_id => $report->affectedFamilyRecords->unique(fn ($family): string => $this->familyIdentity($family) ?? 'record:'.$family->family_id),
        ]);
        $possibleDuplicates = $this->possibleDuplicates($reports, $familyGroups, $reviews);
        $history = ReliefFundingAllocation::query()->whereIn('report_id', $reportIds)
            ->where(function (Builder $query) use ($budget): void {
                $query->whereIn('status', ['approved', 'released'])->orWhere('budget_id', $budget->id);
            })->orderByDesc('id')->get()->groupBy('report_id');
        $legacyReportIds = DB::table('relief_distributions')
            ->join('recommendations', 'recommendations.recommendation_id', '=', 'relief_distributions.recommendation_id')
            ->whereIn('recommendations.report_id', $reportIds)
            ->distinct()->pluck('recommendations.report_id')->flip();

        return $reports->mapWithKeys(function (DamageReport $report) use ($budget, $reviews, $history, $legacyReportIds, $familyGroups, $possibleDuplicates): array {
            $id = $report->report_id;
            $review = $reviews->get($id);
            $records = $history->get($id, collect());
            $allocations = $records->whereIn('status', ['approved', 'released']);
            $current = $allocations->firstWhere('budget_id', $budget->id);
            $recommendation = $report->recommendation->first();
            $original = $this->original($report, $recommendation);
            $severity = $review?->severity ?? $original['severity'];
            $priority = $review?->priority ?? $original['priority'];
            $familyRecords = $familyGroups[$id];
            $families = $familyRecords->count() ?: max(0, (int) $report->affected_families);
            $verified = $review?->verified_cost_centavos;
            $covered = ($review?->prior_assistance_centavos ?? 0) + $allocations->sum('amount_centavos');
            $outstanding = $verified === null ? null : max(0, $verified - $covered);
            $validation = $report->validations->first();
            $weight = $budget->weights[$priority];
            $legacy = $legacyReportIds->has($id);
            $deferredReason = $review?->deferred_budgets[$budget->id] ?? null;
            $warnings = [];
            $disposition = null;

            if ($review?->duplicate_of_report_id) {
                $disposition = 'Duplicate of report '.$review->duplicate_of_report_id.'.';
            } elseif ($deferredReason !== null) {
                $disposition = 'Deferred for this funding period.';
            } elseif ($current) {
                $disposition = 'An allocation has already been authorized for this period.';
            }

            if ($validation?->validation_status !== 'validated' || ! $validation->validated_at) {
                $warnings[] = 'A completed validation record is required.';
            }
            if (! $recommendation) {
                $warnings[] = 'Generate a relief recommendation in MDRRMO Decision Support.';
            }
            if ($families === 0) {
                $warnings[] = 'Confirm the affected family count in the source report.';
            }
            if ($verified === null) {
                $warnings[] = 'Verify the estimated assistance cost.';
            }
            if ($legacy && $review?->prior_assistance_centavos === null) {
                $warnings[] = 'Reconcile the legacy relief distribution before this case can receive funds.';
            }
            if (isset($possibleDuplicates[$id])) {
                $warnings[] = 'Possible duplicate assistance with report '.implode(', ', $possibleDuplicates[$id]).'. Link the duplicate or verify that the assistance needs are distinct.';
            }

            $eligible = $disposition === null && $warnings === [] && $outstanding > 0;
            if ($disposition === null && $warnings === [] && $outstanding === 0) {
                $disposition = 'Verified need is covered.';
            }

            return [$id => [
                'report_id' => $id,
                'recommendation_id' => $recommendation?->recommendation_id,
                'barangay' => $report->location?->barangay?->barangay_name ?? 'Unassigned',
                'disaster_type' => $report->disaster_type,
                'incident_at' => $report->incident_datetime?->toDateTimeString(),
                'validated_at' => $validation?->validated_at ? Carbon::parse($validation->validated_at)->toDateTimeString() : null,
                'families' => $families,
                'household_members' => (int) $familyRecords->sum('household_members'),
                'affected_structures' => (int) $report->affected_structures,
                'evacuation' => $familyRecords->countBy(fn ($family) => $family->evacuation_status ?: 'Unspecified')->sortKeys()->all(),
                'severity' => $severity,
                'priority' => $priority,
                'weight' => $weight,
                'score' => $eligible ? $weight * $families : 0,
                'recommended_cash' => $original['recommended_cash'],
                'verified_cost' => $verified,
                'outstanding' => $outstanding,
                'prior_assistance' => $review?->prior_assistance_centavos,
                'cost_basis' => $review?->cost_basis,
                'legacy' => $legacy,
                'original' => $original,
                'original_reviewed' => $review?->original_recommendation,
                'override_reason' => $review?->override_reason,
                'disposition_reason' => $deferredReason ?? $review?->disposition_reason,
                'duplicate_of' => $review?->duplicate_of_report_id,
                'possible_duplicate_ids' => $possibleDuplicates[$id] ?? [],
                'deferred' => $deferredReason !== null,
                'disposition' => $disposition,
                'warnings' => $warnings,
                'eligible' => $eligible,
                'approved' => $current?->amount_centavos ?? 0,
                'allocation_id' => $current?->id,
                'status' => $current?->status ?? $records->firstWhere('budget_id', $budget->id)?->status ?? 'pending_review',
            ]];
        })->all();
    }

    private function possibleDuplicates(Collection $reports, Collection $families, Collection $reviews): array
    {
        $groups = [];
        foreach ($reports as $report) {
            $id = $report->report_id;
            if ($reviews->get($id)?->duplicate_of_report_id) {
                continue;
            }
            $identities = $families[$id]->map(fn ($family) => $this->familyIdentity($family));
            if ($identities->isEmpty() || $identities->containsStrict(null)) {
                continue;
            }

            $key = hash('sha256', json_encode([
                $report->location?->barangay_id,
                mb_strtolower(trim($report->disaster_type)),
                $report->incident_datetime->toDateString(),
                $identities->sort()->values()->all(),
            ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
            $groups[$key][] = $id;
        }

        $matches = [];
        foreach ($groups as $ids) {
            foreach ($ids as $id) {
                $confirmed = $reviews->get($id)?->confirmed_distinct_from ?? [];
                $unresolved = array_filter($ids, fn (int $other): bool => $other !== $id
                    && ! in_array($other, $confirmed, true)
                    && ! in_array($id, $reviews->get($other)?->confirmed_distinct_from ?? [], true));
                if ($unresolved !== []) {
                    $matches[$id] = array_values($unresolved);
                }
            }
        }

        return $matches;
    }

    private function familyIdentity(AffectedFamily $family): ?string
    {
        $name = preg_replace('/\s+/u', ' ', mb_strtolower(trim((string) $family->family_head_name)));
        $phone = preg_replace('/\D/', '', (string) $family->contact_number);
        if (strlen($phone) < 10 || blank($name)) {
            return null;
        }

        return hash('sha256', $name.'|'.substr($phone, -10));
    }

    public function original(DamageReport $report, ?ResourceRecommendation $recommendation): array
    {
        $inputs = $recommendation?->input_snapshot ?? [];
        $priority = $inputs['priority'] ?? null;
        $severity = $inputs['damage_severity'] ?? null;
        $basis = $recommendation?->basis;

        if (! in_array($priority, ['high', 'medium', 'low'], true)
            || ! in_array($severity, ['severe', 'moderate', 'minor'], true) || blank($basis)) {
            $fallback = $this->decisionTree->generate($report);
            $priority = in_array($priority, ['high', 'medium', 'low'], true) ? $priority : $fallback['inputs']['priority'];
            $severity = in_array($severity, ['severe', 'moderate', 'minor'], true) ? $severity : $fallback['inputs']['damage_severity'];
            $basis = $basis ?: $fallback['basis'];
        }

        return [
            'recommendation_id' => $recommendation?->recommendation_id,
            'generated_at' => $recommendation?->generated_at?->toDateTimeString(),
            'priority' => $priority,
            'severity' => $severity,
            'source' => $recommendation?->source === 'ollama' && filled($recommendation->basis)
                ? 'Decision Tree with Ollama refinement'
                : 'Decision Tree',
            'basis' => $basis,
            'refinement' => $inputs['ai_refinement']['message'] ?? null,
            'recommended_cash' => $recommendation
                ? FundingMoney::centavos((string) $recommendation->getRawOriginal('cash_assistance'))
                : null,
        ];
    }
}
