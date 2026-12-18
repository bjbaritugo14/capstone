<section class="card funding-section" id="distribution-preview">
    <div class="section-heading">
        <h2>Distribution preview #{{ $batch->id }}</h2>
        <span class="badge badge-blue">{{ $statuses[$batch->status] }}</span>
    </div>
    <dl class="funding-summary">
        @foreach([
            'Total budget' => $pesos($preview['budget']['total']),
            'Protected reserve' => $pesos($preview['budget']['reserve']),
            'Available budget at generation' => $pesos($preview['budget']['available']),
            'Total validated disaster events' => number_format($preview['total_events']),
            'Eligible events' => number_format($preview['eligible_events']),
            'Total affected families' => number_format($preview['total_families']),
            'Total proposed distribution' => $pesos($preview['total_proposed']),
            'Remaining balance after distribution' => $pesos($preview['remaining']),
        ] as $label => $value)
            <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
        @endforeach
    </dl>
    @if($preview['shortage'] > 0)
        <p class="badge badge-amber" role="status">Insufficient funds for all eligible verified needs · {{ $pesos($preview['shortage']) }} short</p>
    @endif
    <p class="item-note">Score share uses priority weight × affected families. Budget share uses the final allocation after cost caps, redistribution and any officer overrides.</p>
    <p class="item-note">Confirmed duplicate reports are excluded from the totals. Potential duplicates stay out of the distribution until an officer reviews them.</p>
    <div class="table-wrap" tabindex="0" aria-label="Complete distribution preview">
        <table>
            <thead><tr>
                <th scope="col">Report</th><th scope="col">Barangay / disaster type</th><th scope="col">Reviewed severity / priority</th>
                <th scope="col">Families</th><th scope="col">Weight</th><th scope="col">Score</th><th scope="col">Score share</th>
                <th scope="col">Verified cost</th><th scope="col">Outstanding before allocation</th>
                <th scope="col">Recommended allocation</th><th scope="col">Budget share</th><th scope="col">Explanation</th>
            </tr></thead>
            <tbody>
            @forelse($preview['events'] as $event)
                <tr>
                    <td><a href="{{ route('dswd.budget-allocation.show', [$budget, $event['report_id']]) }}">#{{ $event['report_id'] }}</a></td>
                    <td>{{ $event['barangay'] }}<br>{{ $event['disaster_type'] }}</td>
                    <td>{{ ucfirst($event['severity']) }} / {{ ucfirst($event['priority']) }}</td>
                    <td>{{ $event['families'] }}</td><td>{{ $event['weight'] }}</td><td>{{ $event['score'] }}</td><td>{{ $event['score_share'] }}</td>
                    <td>{{ $pesos($event['verified_cost']) }}</td><td>{{ $pesos($event['outstanding']) }}</td>
                    <td>{{ $pesos($event['proposed']) }}</td><td>{{ $event['allocation_share'] }}</td>
                    <td class="funding-explanation">
                        <details>
                            <summary>{{ $event['original']['source'] }}</summary>
                            <p>{{ $event['original']['basis'] }}</p>
                            @if($event['original']['refinement'])<p class="item-note">{{ $event['original']['refinement'] }}</p>@endif
                            @if($event['override_reason'])<p>Assessment override · {{ $event['override_reason'] }}</p>@endif
                            @if($event['eligible'] && !$event['amount_override'])
                                <p>{{ $event['weight'] }} × {{ $event['families'] }} families gives a score of {{ $event['score'] }}. The final allocation is capped at {{ $pesos($event['outstanding']) }} in outstanding verified need.</p>
                            @endif
                        </details>
                        @if($event['disposition'])<p class="item-note">{{ $event['disposition'] }}</p>@endif
                        @foreach($event['warnings'] as $warning)<p class="item-note">{{ $warning }}</p>@endforeach
                        @if($event['amount_override'])<p>Amount override · {{ $event['amount_override'] }}</p>@endif
                        @if($canFund && $budget->isActive() && $batch->status === 'recommended' && $event['eligible'])
                            <details>
                                <summary>Adjust proposed amount</summary>
                                <form class="funding-adjustment" method="POST" action="{{ route('dswd.budget-allocation.generate', $budget) }}">
                                    @csrf
                                    <input type="hidden" name="previous" value="{{ $batch->id }}">
                                    <input type="hidden" name="report_id" value="{{ $event['report_id'] }}">
                                    <label class="field"><span>Amount in PHP</span><input name="amount" type="number" min="0" step="0.01" value="{{ \App\Support\FundingMoney::decimal($event['proposed']) }}"></label>
                                    <label class="field"><span>Justification</span><textarea name="reason" required maxlength="2000" rows="2"></textarea></label>
                                    <button type="submit" name="adjustment" value="set" class="btn">Save and regenerate</button>
                                    @if($event['amount_override'])
                                        <button type="submit" name="adjustment" value="remove" class="btn">Remove override and regenerate</button>
                                    @endif
                                </form>
                            </details>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="12">No validated disaster events are available for this funding period.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <h3>Proposed allocation by barangay</h3>
    <div class="table-wrap" tabindex="0" aria-label="Proposed allocation by barangay">
        <table>
            <thead><tr><th scope="col">Barangay</th><th scope="col">Events</th><th scope="col">Families</th><th scope="col">Proposed amount</th></tr></thead>
            <tbody>
                @forelse($previewBarangays as $barangay => $group)
                    <tr><td>{{ $barangay }}</td><td>{{ $group['events'] }}</td><td>{{ $group['families'] }}</td><td>{{ $pesos($group['total']) }}</td></tr>
                @empty
                    <tr><td colspan="4">No proposed allocations.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($canFund && $budget->isActive() && $batch->status === 'recommended')
        <div class="funding-actions funding-pagination">
            <form method="POST" action="{{ route('dswd.budget-allocation.generate', $budget) }}">
                @csrf
                <input type="hidden" name="previous" value="{{ $batch->id }}">
                <button type="submit" class="btn">Regenerate with saved overrides</button>
            </form>
            <form method="POST" action="{{ route('dswd.budget-allocation.approve', $batch) }}">
                @csrf
                <button type="submit" class="btn btn-primary" @disabled($preview['total_proposed'] === 0)>Approve Budget Distribution</button>
            </form>
        </div>
    @endif
</section>
