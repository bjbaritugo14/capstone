@extends('layouts.app', ['title' => 'Relief Funding Budgets'])

@section('head')
    <link rel="stylesheet" href="{{ asset('css/relief-funding.css') }}">
@endsection

@section('content')
@php
    $decimal = fn (?int $amount) => $amount === null ? '' : \App\Support\FundingMoney::decimal($amount);
@endphp
<div class="page-header">
    <div><h1>Relief Funding Budgets</h1></div>
    <a class="btn" href="{{ route('dswd.budget-allocation.index', ['budget' => $budget?->id]) }}">Back to Budget Allocation</a>
</div>

@include('dswd.relief-funding.errors')

<section class="card funding-section">
    <div class="section-heading">
        <h2>Funding periods</h2>
        @if($budget)<a class="btn" href="{{ route('dswd.budget-allocation.budgets.index') }}">New budget</a>@endif
    </div>
    <div class="table-wrap" tabindex="0" aria-label="Existing funding budgets">
        <table>
            <thead><tr><th scope="col">Budget</th><th scope="col">Funding period</th><th scope="col">Dates</th><th scope="col">Total</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead>
            <tbody>
                @forelse($budgets as $item)
                    <tr>
                        <td>{{ $item->name }}</td><td>{{ $item->funding_period }}</td><td>{{ $item->starts_on->toDateString() }} to {{ $item->ends_on->toDateString() }}</td>
                        <td>{{ \App\Support\FundingMoney::pesos($item->total_centavos) }}</td><td>{{ ucfirst($item->status) }}</td>
                        <td><a href="{{ route('dswd.budget-allocation.budgets.index', ['budget' => $item->id]) }}">Configure</a></td>
                    </tr>
                @empty
                    <tr><td colspan="6">No funding budgets have been configured.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>

<section class="card funding-section">
    <div class="section-heading"><h2>{{ $budget ? 'Configure '.$budget->name : 'Create funding budget' }}</h2></div>
    <form method="POST" action="{{ $budget ? route('dswd.budget-allocation.budgets.update', $budget) : route('dswd.budget-allocation.budgets.store') }}">
        @csrf
        @if($budget)@method('PUT')@endif
        <div class="form-grid">
            <label class="field"><span>Budget name</span><input name="name" maxlength="255" required value="{{ old('name', $budget?->name) }}"></label>
            <label class="field"><span>Funding period</span><input name="funding_period" maxlength="255" required value="{{ old('funding_period', $budget?->funding_period) }}"></label>
            <label class="field"><span>Funding source</span><input name="funding_source" maxlength="255" required value="{{ old('funding_source', $budget?->funding_source) }}"></label>
            <label class="field"><span>Total budget (PHP)</span><input name="total" type="number" min="0" step="0.01" required value="{{ old('total', $decimal($budget?->total_centavos)) }}"></label>
            <label class="field"><span>Start date</span><input name="starts_on" type="date" required value="{{ old('starts_on', $budget?->starts_on?->toDateString()) }}"></label>
            <label class="field"><span>End date</span><input name="ends_on" type="date" required value="{{ old('ends_on', $budget?->ends_on?->toDateString()) }}"></label>
            <label class="field"><span>Reserve type</span><select name="reserve_type">
                <option value="fixed" @selected(old('reserve_type', $budget?->reserve_type) === 'fixed')>Fixed amount (PHP)</option>
                <option value="percent" @selected(old('reserve_type', $budget?->reserve_type) === 'percent')>Percentage of total</option>
            </select></label>
            <label class="field"><span>Reserve amount or percentage</span><input name="reserve_value" type="number" min="0" step="0.01" required value="{{ old('reserve_value', $decimal($budget?->reserve_value) ?: '0') }}"></label>
            <label class="field"><span>Existing commitments outside this ledger (PHP)</span><input name="prior_committed" type="number" min="0" step="0.01" value="{{ old('prior_committed', $decimal($budget?->prior_committed_centavos) ?: '0') }}"></label>
            <label class="field"><span>Existing releases outside this ledger (PHP)</span><input name="prior_released" type="number" min="0" step="0.01" value="{{ old('prior_released', $decimal($budget?->prior_released_centavos) ?: '0') }}"></label>
            @foreach($weights as $priority => $weight)
                <label class="field"><span>{{ ucfirst($priority) }} priority weight</span><input name="weights[{{ $priority }}]" type="number" min="1" max="100" step="1" required value="{{ old('weights.'.$priority, $weight) }}"></label>
            @endforeach
            <label class="field"><span>Budget status</span><select name="status">
                @foreach(['draft', 'active', 'closed'] as $status)
                    <option value="{{ $status }}" @selected(old('status', $budget?->status ?? 'draft') === $status)>{{ ucfirst($status) }}</option>
                @endforeach
            </select></label>
            <label class="field"><span>Remarks</span><textarea name="remarks" rows="2" maxlength="2000">{{ old('remarks', $budget?->remarks) }}</textarea></label>
            @if($budget)
                <label class="field"><span>Reason for changes to existing commitments or releases</span><textarea name="change_reason" rows="2" maxlength="2000">{{ old('change_reason') }}</textarea></label>
            @endif
        </div>
        <button class="btn btn-primary" type="submit">{{ $budget ? 'Save budget' : 'Create budget' }}</button>
    </form>
</section>

@if($budget)
    <section class="card funding-section">
        <div class="section-heading"><h2>Adjust protected reserve</h2></div>
        <p class="item-note">Current protected reserve {{ \App\Support\FundingMoney::pesos($balance['reserve']) }}. Reserve reductions require this audited action.</p>
        <form method="POST" action="{{ route('dswd.budget-allocation.budgets.reserve', $budget) }}">
            @csrf
            <div class="form-grid">
                <label class="field"><span>Reserve type</span><select name="reserve_type">
                    <option value="fixed" @selected($budget->reserve_type === 'fixed')>Fixed amount (PHP)</option>
                    <option value="percent" @selected($budget->reserve_type === 'percent')>Percentage of total</option>
                </select></label>
                <label class="field"><span>New reserve amount or percentage</span><input type="number" name="reserve_value" min="0" step="0.01" required value="{{ $decimal($budget->reserve_value) }}"></label>
                <label class="field"><span>Authorization reference and justification</span><textarea name="change_reason" rows="2" maxlength="2000" required></textarea></label>
            </div>
            <button class="btn" type="submit">Record reserve adjustment</button>
        </form>
    </section>
@endif
@endsection
