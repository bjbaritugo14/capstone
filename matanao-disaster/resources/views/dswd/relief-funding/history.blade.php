<section class="card funding-section">
    <div class="section-heading"><h2>Authorized allocation breakdown</h2></div>
    <div class="funding-breakdowns">
        @foreach($breakdowns as $dimension => $groups)
            <div>
                <h3>{{ str($dimension)->headline() }}</h3>
                <div class="table-wrap" tabindex="0" aria-label="Authorized allocations by {{ str_replace('_', ' ', $dimension) }}">
                    <table>
                        <thead><tr><th scope="col">Group</th><th scope="col">Authorized</th><th scope="col">Released</th></tr></thead>
                        <tbody>
                            @forelse($groups as $name => $group)
                                <tr><td>{{ $dimension === 'priority' ? ucfirst($name) : $name }}</td><td>{{ $pesos($group['total']) }}</td><td>{{ $pesos($group['released']) }}</td></tr>
                            @empty
                                <tr><td colspan="3">No authorized allocations.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        @endforeach
    </div>
</section>

<section class="card funding-section">
    <div class="section-heading"><h2>Allocation ledger</h2></div>
    <div class="table-wrap" tabindex="0" aria-label="Allocation ledger">
        <table>
            <thead><tr><th scope="col">Allocation</th><th scope="col">Report</th><th scope="col">Authorized amount</th>
                <th scope="col">Verified cost at approval</th><th scope="col">Unmet need at approval</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead>
            <tbody>
                @forelse($ledger as $allocation)
                    <tr>
                        <td>#{{ $allocation->id }}</td><td>#{{ $allocation->report_id }}</td>
                        <td>{{ $pesos($allocation->amount_centavos) }}</td><td>{{ $pesos($allocation->verified_cost_centavos) }}</td>
                        <td>{{ $pesos($allocation->unmet_need_centavos) }}</td><td>{{ $statuses[$allocation->status] }}</td>
                        <td>
                            <a href="{{ route('dswd.budget-allocation.show', [$budget, $allocation->report_id]) }}">Transaction history</a>
                            @if($canFund && $allocation->status === 'approved')
                                <details>
                                    <summary>Release or cancel allocation</summary>
                                    <form class="funding-adjustment" method="POST" action="{{ route('dswd.budget-allocation.release', $allocation) }}">
                                        @csrf
                                        <label class="field"><span>Release reference</span><input name="reference" required maxlength="2000"></label>
                                        <button type="submit" class="btn">Record fund release</button>
                                    </form>
                                    <form class="funding-adjustment" method="POST" action="{{ route('dswd.budget-allocation.cancel', $allocation) }}">
                                        @csrf
                                        <label class="field"><span>Cancellation reason</span><input name="reference" required maxlength="2000"></label>
                                        <button type="submit" class="btn">Cancel allocation</button>
                                    </form>
                                </details>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7">No allocations have been approved.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @include('dswd.relief-funding.pagination', ['paginator' => $ledger])
</section>

<section class="card funding-section">
    <div class="section-heading"><h2>Distribution history</h2></div>
    <div class="table-wrap" tabindex="0" aria-label="Distribution history">
        <table>
            <thead><tr><th scope="col">Distribution</th><th scope="col">Status</th><th scope="col">Proposed total</th><th scope="col">Generated</th></tr></thead>
            <tbody>
                @forelse($batches as $entry)
                    <tr>
                        <td><a href="{{ route('dswd.budget-allocation.index', ['budget' => $budget->id, 'preview' => $entry->id]) }}#distribution-preview">#{{ $entry->id }}</a></td>
                        <td>{{ $statuses[$entry->status] }}</td><td>{{ $pesos($entry->snapshot['total_proposed']) }}</td>
                        <td>{{ $entry->created_at->setTimezone('Asia/Manila')->format('M j, Y g:i A') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4">No distributions have been generated.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @include('dswd.relief-funding.pagination', ['paginator' => $batches])
</section>
