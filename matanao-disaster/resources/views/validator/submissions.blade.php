@extends('layouts.app', ['title' => 'My Submissions'])

@section('content')
<div class="page-header">
    <h1>My Submissions</h1>
</div>

<nav class="button-row" aria-label="Submission type">
    <a @class(['btn', 'btn-primary' => !$showAccidents, 'btn-secondary' => $showAccidents])
       href="{{ route('field-officer.submissions.index') }}" @if(!$showAccidents) aria-current="page" @endif>
        <x-icon name="alert-triangle" />
        <span>Disaster Reports</span>
    </a>
    <a @class(['btn', 'btn-primary' => $showAccidents, 'btn-secondary' => !$showAccidents])
       href="{{ route('field-officer.submissions.accidents') }}" @if($showAccidents) aria-current="page" @endif>
        <x-icon name="car" />
        <span>Accident Reports</span>
    </a>
</nav>

<section class="card top-gap" aria-label="{{ $showAccidents ? 'Accident reports' : 'Disaster reports' }}">
    <div class="table-wrap">
        <table id="submissions-table">
            <thead>
                <tr>
                    <th scope="col">Code</th>
                    <th scope="col">{{ $showAccidents ? 'Accident Type' : 'Disaster Type' }}</th>
                    <th scope="col">Barangay</th>
                    <th scope="col">Details</th>
                    <th scope="col">Coordinates</th>
                    <th scope="col">Severity</th>
                    <th scope="col">Status</th>
                    <th scope="col">Incident date</th>
                    <th scope="col">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($submissions as $submission)
                    @php
                        $severityColor = match (strtolower($submission['severity'])) {
                            'high', 'severe', 'fatal' => 'red',
                            'medium', 'moderate', 'injury' => 'amber',
                            default => 'green',
                        };
                        $statusColor = match ($submission['status']) {
                            'Validated' => 'green',
                            'Pending' => 'blue',
                            default => 'amber',
                        };
                    @endphp
                    <tr>
                        <td><strong>{{ $submission['code'] }}</strong></td>
                        <td>{{ $submission['type'] }}</td>
                        <td>{{ $submission['barangay'] }}</td>
                        <td>{{ $submission['details'] }}</td>
                        <td><small class="muted">{{ $submission['coordinates'] }}</small></td>
                        <td><span class="badge badge-{{ $severityColor }}">{{ $submission['severity'] }}</span></td>
                        <td><span class="badge badge-{{ $statusColor }}">{{ $submission['status'] }}</span></td>
                        <td>{{ $submission['incident_date'] }}</td>
                        <td>
                            @if($submission['edit_url'])
                                <a class="btn btn-secondary" href="{{ $submission['edit_url'] }}" aria-label="Edit {{ $submission['code'] }}">Edit</a>
                            @else
                                <span class="muted">—</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="9">{{ $showAccidents ? 'No accident reports submitted.' : 'No disaster reports submitted.' }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($submissions->hasPages())
        <nav class="button-row top-gap" aria-label="Submission pages">
            @if($submissions->previousPageUrl())
                <a class="btn btn-secondary" href="{{ $submissions->previousPageUrl() }}">Previous</a>
            @endif
            @if($submissions->nextPageUrl())
                <a class="btn btn-secondary" href="{{ $submissions->nextPageUrl() }}">Next</a>
            @endif
        </nav>
    @endif
</section>
@endsection
