@extends('layouts.app', ['title' => $canViewFinance ? 'Budget Allocation' : 'Funding Status'])

@section('head')
    <link rel="stylesheet" href="{{ asset('css/relief-funding.css') }}">
@endsection

@section('content')
@php
    $statuses = \App\Services\ReliefFundingService::STATUSES;
    $pesos = fn (?int $amount) => \App\Support\FundingMoney::pesos($amount);
@endphp
<div class="page-header">
    <div>
        <h1>{{ $canViewFinance ? 'Budget Allocation' : 'Funding Status' }}</h1>
        @if($budget)
            <p class="muted">{{ $budget->funding_period }} · {{ $budget->starts_on->format('M j, Y') }} to {{ $budget->ends_on->format('M j, Y') }}</p>
        @endif
    </div>
    <div class="funding-actions">
        @if($budget && $canViewFinance)
            <a class="btn" href="{{ route('dswd.budget-allocation.export', $budget) }}">Download funding report (CSV)</a>
        @endif
        @if($canFund)
            <a class="btn" href="{{ route('dswd.budget-allocation.budgets.index', ['budget' => $budget?->id]) }}">Manage budgets</a>
        @endif
    </div>
</div>

@include('dswd.relief-funding.errors')

@if($budgets->isNotEmpty())
    <section class="card funding-section">
        <div class="funding-actions">
            <form class="funding-actions" method="GET" action="{{ route('dswd.budget-allocation.index') }}">
                <label class="field">
                    <span>Funding budget</span>
                    <select name="budget">
                        @foreach($budgets as $option)
                            <option value="{{ $option->id }}" @selected($budget?->id === $option->id)>{{ $option->name }} · {{ $option->funding_period }} · {{ ucfirst($option->status) }}</option>
                        @endforeach
                    </select>
                </label>
                <button type="submit" class="btn">View budget</button>
            </form>
            @if($budget && $canFund && $budget->isActive())
                <form method="POST" action="{{ route('dswd.budget-allocation.generate', $budget) }}">
                    @csrf
                    <button type="submit" class="btn btn-primary">Generate Budget Distribution</button>
                </form>
            @endif
        </div>
        @if($budget && $canFund && !$budget->isActive())
            <p class="item-note">Distribution is available when this budget is active and within its funding dates.</p>
        @endif
    </section>
@endif

@if(!$budget)
    <section class="card">
        @if($budgets->isEmpty() && $canFund)
            <p>No funding budgets have been configured. Create a budget to start reviewing allocations.</p>
        @else
            <p>{{ $budgets->isEmpty() ? 'No funding budgets have been configured.' : 'Select a funding budget to view its records.' }}</p>
        @endif
    </section>
@else
    @if($canViewFinance)
        <div class="stats-grid funding-stats">
            @foreach([
                'Total budget' => $pesos($balance['total']),
                'Emergency reserve' => $pesos($balance['reserve']),
                'Available balance' => $pesos($balance['available']),
                'Approved but unreleased' => $pesos($balance['committed']),
                'Released funds' => $pesos($balance['released']),
                'Total recommended assistance' => $pesos($totals['recommended']),
                'Funding shortage' => $pesos($totals['shortage']),
                'Pending funding requests' => number_format($totals['pending']),
            ] as $label => $value)
                <div class="stat-card"><span>{{ $label }}</span><strong>{{ $value }}</strong></div>
            @endforeach
        </div>
        <section class="card funding-section">
            <div class="section-heading">
                <h2>Budget utilization</h2>
                <strong>{{ $totals['utilization'] }}%</strong>
            </div>
            <meter class="funding-meter" min="0" max="100" value="{{ $totals['utilization'] }}" aria-label="Share of total budget committed or released">{{ $totals['utilization'] }}%</meter>
            <p class="item-note">Approved commitments and releases as a share of the total budget.</p>
            @if($balance['available'] === 0)
                <p class="badge badge-red" role="status">Available budget exhausted</p>
            @elseif($balance['available'] * 10 <= $balance['total'] - $balance['reserve'])
                <p class="badge badge-amber" role="status">Low budget · 10% or less of non-reserve funds available</p>
            @endif
            @if($totals['shortage'] > 0)
                <p class="item-note" role="status">Verified outstanding need exceeds the available balance by {{ $pesos($totals['shortage']) }}.</p>
            @endif
        </section>
    @endif

    @if($preview)
        @include('dswd.relief-funding.preview')
    @endif

    <section class="card funding-section">
        <div class="section-heading"><h2>Funding requests</h2></div>
        <form class="funding-actions funding-filters" method="GET" action="{{ route('dswd.budget-allocation.index') }}">
            <input type="hidden" name="budget" value="{{ $budget->id }}">
            @if($batch)
                <input type="hidden" name="preview" value="{{ $batch->id }}">
            @endif
            <label class="field"><span>Search</span><input type="search" name="q" placeholder="Report ID, barangay, or disaster type" value="{{ request()->string('q') }}"></label>
            <label class="field"><span>Priority</span><select name="priority">
                <option value="">All priorities</option>
                @foreach(['high', 'medium', 'low'] as $priority)
                    <option value="{{ $priority }}" @selected(request('priority') === $priority)>{{ ucfirst($priority) }}</option>
                @endforeach
            </select></label>
            <label class="field"><span>Status</span><select name="status">
                <option value="">All statuses</option>
                @foreach($statuses as $key => $label)
                    <option value="{{ $key }}" @selected(request('status') === $key)>{{ $label }}</option>
                @endforeach
            </select></label>
            <label class="field"><span>Sort by</span><select name="sort">
                @foreach(['' => 'Report ID', 'barangay' => 'Barangay', 'priority' => 'Priority', 'need' => 'Remaining need', 'families' => 'Affected families'] as $key => $label)
                    @continue($key === 'need' && !$canViewFinance)
                    <option value="{{ $key }}" @selected(request('sort', '') === $key)>{{ $label }}</option>
                @endforeach
            </select></label>
            <button class="btn" type="submit">Apply filters</button>
        </form>
        <div class="table-wrap" tabindex="0" aria-label="Funding requests table">
            <table>
                <thead><tr>
                    <th scope="col">Report / Rec.</th><th scope="col">Barangay</th><th scope="col">Disaster type</th><th scope="col">Severity</th>
                    <th scope="col">Priority</th><th scope="col">Families</th>
                    @if($canViewFinance)
                        <th scope="col">Recommended cash</th><th scope="col">Verified cost</th><th scope="col">Proposed</th>
                        <th scope="col">Approved</th><th scope="col">Remaining need</th>
                    @endif
                    <th scope="col">Funding status</th>
                    @if($canViewFinance)<th scope="col">Actions</th>@endif
                </tr></thead>
                <tbody>
                @forelse($cases as $row)
                    <tr>
                        <td class="funding-nowrap">#{{ $row['report_id'] }}<br><small>{{ $row['recommendation_id'] ? 'REC-'.$row['recommendation_id'] : '—' }}</small></td>
                        <td>{{ $row['barangay'] }}</td><td>{{ $row['disaster_type'] }}</td><td>{{ ucfirst($row['severity']) }}</td>
                        <td>{{ ucfirst($row['priority']) }}</td><td>{{ $row['families'] }}</td>
                        @if($canViewFinance)
                            <td>{{ $pesos($row['recommended_cash']) }}</td><td>{{ $pesos($row['verified_cost']) }}</td>
                            <td>{{ $pesos($row['proposed']) }}</td><td>{{ $pesos($row['approved']) }}</td><td>{{ $pesos($row['outstanding']) }}</td>
                        @endif
                        <td>
                            <span class="badge badge-blue">{{ $statuses[$row['status']] }}</span>
                            @if($canViewFinance)
                                @if($row['disposition'])<p class="item-note">{{ $row['disposition'] }}</p>@endif
                                @foreach($row['warnings'] as $warning)<p class="item-note">{{ $warning }}</p>@endforeach
                            @endif
                        </td>
                        @if($canViewFinance)
                            <td><a href="{{ route('dswd.budget-allocation.show', [$budget, $row['report_id']]) }}">{{ $canFund ? 'Review case' : 'View case' }}</a></td>
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="{{ $canViewFinance ? 13 : 7 }}">No validated reports match these filters.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @include('dswd.relief-funding.pagination', ['paginator' => $cases])
    </section>

    @if($canViewFinance)
        @include('dswd.relief-funding.history')
    @endif
@endif
@endsection
