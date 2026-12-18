@extends('layouts.app', ['title' => 'Funding Case'])

@section('head')
    <link rel="stylesheet" href="{{ asset('css/relief-funding.css') }}">
@endsection

@section('content')
@php
    $statuses = \App\Services\ReliefFundingService::STATUSES;
    $pesos = fn (?int $amount) => \App\Support\FundingMoney::pesos($amount);
    $decimal = fn (?int $amount) => $amount === null ? '' : \App\Support\FundingMoney::decimal($amount);
@endphp
<div class="page-header">
    <div>
        <h1>Funding case #{{ $row['report_id'] }}</h1>
        <p class="muted">{{ $row['barangay'] }} · {{ $row['disaster_type'] }} · {{ $budget->name }}</p>
    </div>
    <a class="btn" href="{{ route('dswd.budget-allocation.index', ['budget' => $budget->id]) }}">Back to Budget Allocation</a>
</div>

@include('dswd.relief-funding.errors')

<section class="card funding-section">
    <div class="section-heading"><h2>Assessment and funding status</h2></div>
    <dl class="funding-summary">
        @foreach([
            'Recommendation ID' => $row['recommendation_id'] ?? '—',
            'Validated at' => $row['validated_at'] ?? '—',
            'Reviewed severity' => ucfirst($row['severity']),
            'Reviewed priority' => ucfirst($row['priority']),
            'Affected families' => number_format($row['families']),
            'Household members on record' => number_format($row['household_members']),
            'Affected structures' => number_format($row['affected_structures']),
            'Recommended cash assistance' => $pesos($row['recommended_cash']),
            'Verified estimated cost' => $pesos($row['verified_cost']),
            'Other assistance already committed or released' => $pesos($row['prior_assistance']),
            'Outstanding verified need' => $pesos($row['outstanding']),
            'Funding status' => $statuses[$row['status']],
        ] as $label => $value)
            <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
        @endforeach
    </dl>
    @if(!$canReview)<p class="item-note">Assessment shown as recorded at approval. View the funding history below for subsequent actions.</p>@endif
    @if($row['evacuation'])
        <p class="item-note">Evacuation counts · {{ collect($row['evacuation'])->map(fn ($count, $condition) => $condition.' '.$count)->implode(' · ') }}</p>
    @endif
    @if($row['cost_basis'])<p>Assessment reference · {{ $row['cost_basis'] }}</p>@endif
    @if($row['disposition'] || $row['disposition_reason'])<p>{{ $row['disposition'] }} {{ $row['disposition_reason'] }}</p>@endif
    @foreach($row['warnings'] as $warning)<p class="item-note">{{ $warning }}</p>@endforeach
    <h3>{{ $row['original']['source'] }}</h3>
    <p>Advisory severity {{ ucfirst($row['original']['severity']) }} · Advisory priority {{ ucfirst($row['original']['priority']) }}</p>
    <p>{{ $row['original']['basis'] }}</p>
    @if($row['original']['refinement'])<p class="item-note">{{ $row['original']['refinement'] }}</p>@endif
    @if($row['override_reason'])
        <p>Officer justification · {{ $row['override_reason'] }}</p>
        @if($row['original_reviewed'])
            <details>
                <summary>Advisory assessment recorded at review</summary>
                <p>{{ $row['original_reviewed']['basis'] }}</p>
            </details>
        @endif
    @endif
</section>

@if($canFund && $canReview)
    <section class="card funding-section">
        <div class="section-heading"><h2>Verify cost and review priority</h2></div>
        <form method="POST" action="{{ route('dswd.budget-allocation.review', [$budget, $row['report_id']]) }}">
            @csrf
            @method('PUT')
            <div class="form-grid">
                <label class="field"><span>Verified estimated cost (PHP)</span>
                    <input type="number" min="0" step="0.01" name="verified_cost" value="{{ old('verified_cost', $decimal($row['verified_cost'])) }}">
                </label>
                <label class="field"><span>Prior assistance outside this ledger (PHP)</span>
                    <input type="number" min="0" step="0.01" name="prior_assistance" value="{{ old('prior_assistance', $decimal($row['prior_assistance'])) }}">
                    <small>Enter a reconciled amount, including zero if applicable, for legacy distributions.</small>
                </label>
                <label class="field"><span>Reviewed severity</span><select name="severity">
                    <option value="">Use advisory severity</option>
                    @foreach(['minor', 'moderate', 'severe'] as $severity)
                        <option value="{{ $severity }}" @selected(old('severity', $row['severity'] === $row['original']['severity'] ? null : $row['severity']) === $severity)>{{ ucfirst($severity) }}</option>
                    @endforeach
                </select></label>
                <label class="field"><span>Reviewed priority</span><select name="priority">
                    <option value="">Use advisory priority</option>
                    @foreach(['low', 'medium', 'high'] as $priority)
                        <option value="{{ $priority }}" @selected(old('priority', $row['priority'] === $row['original']['priority'] ? null : $row['priority']) === $priority)>{{ ucfirst($priority) }}</option>
                    @endforeach
                </select></label>
                <label class="field"><span>Assessment or reconciliation reference</span><textarea name="cost_basis" maxlength="2000" rows="2">{{ old('cost_basis', $row['cost_basis']) }}</textarea></label>
                <label class="field"><span>Severity or priority override justification</span><textarea name="override_reason" maxlength="2000" rows="2">{{ old('override_reason', $row['override_reason']) }}</textarea></label>
            </div>
            <button type="submit" class="btn btn-primary">Save funding review</button>
        </form>
    </section>
    <section class="card funding-section">
        <div class="section-heading"><h2>Funding eligibility</h2></div>
        <form method="POST" action="{{ route('dswd.budget-allocation.disposition', [$budget, $row['report_id']]) }}">
            @csrf
            <div class="form-grid">
                <label class="field"><span>Action</span><select name="disposition" required>
                    <option value="">Select an action</option>
                    <option value="defer" @selected(old('disposition') === 'defer')>Defer funding for this period</option>
                    <option value="duplicate" @selected(old('disposition') === 'duplicate')>Link duplicate to a primary report</option>
                    <option value="distinct" @selected(old('disposition') === 'distinct')>Confirm a distinct assistance need</option>
                    <option value="restore" @selected(old('disposition') === 'restore')>Restore to funding review</option>
                </select></label>
                <label class="field"><span>Primary report ID for a duplicate</span>
                    <input type="number" min="1" name="canonical_report_id" value="{{ old('canonical_report_id', $row['duplicate_of']) }}">
                </label>
                <label class="field"><span>Justification</span><textarea name="disposition_reason" required maxlength="2000" rows="2">{{ old('disposition_reason') }}</textarea></label>
            </div>
            <button type="submit" class="btn">Update eligibility</button>
        </form>
    </section>
@endif

<section class="card funding-section">
    <div class="section-heading"><h2>Transaction history</h2></div>
    <div class="table-wrap" tabindex="0" aria-label="Funding transaction history">
        <table>
            <thead><tr><th scope="col">Allocation</th><th scope="col">Status recorded</th><th scope="col">Amount</th>
                <th scope="col">Officer</th><th scope="col">Recorded at</th><th scope="col">Reference</th></tr></thead>
            <tbody>
                @forelse($history as $entry)
                    <tr>
                        <td>#{{ $entry->allocation_id }}</td><td>{{ $statuses[$entry->action] }}</td><td>{{ $pesos((int) $entry->amount_centavos) }}</td>
                        <td>{{ $entry->full_name ?? 'User '.$entry->actor_id }}</td>
                        <td>{{ \Carbon\Carbon::parse($entry->recorded_at)->setTimezone('Asia/Manila')->format('M j, Y g:i A') }}</td><td>{{ $entry->reference ?? '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6">There are no financial transactions for this case in the selected period.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
@endsection
