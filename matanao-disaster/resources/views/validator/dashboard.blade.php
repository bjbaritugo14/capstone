@extends('layouts.app')

@section('head')
<link
    rel="stylesheet"
    href="{{ asset('vendor/leaflet/leaflet.css') }}"
    integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY="
    crossorigin=""
>
<style>
    .form-pane {
        transition: opacity 0.2s ease;
    }
    .form-pane.is-hidden {
        display: none !important;
    }
    .forms-single-column {
        grid-template-columns: minmax(0, 1fr) !important;
        max-width: 920px;
        margin-left: auto;
        margin-right: auto;
    }
    .btn-delete svg {
        width: 14px;
        height: 14px;
    }
    .btn-geo svg {
        width: 15px;
        height: 15px;
    }
    .btn-geo.loading {
        opacity: 0.75;
        pointer-events: none;
    }
    .coordinate-actions {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
    }
    .coordinate-dialog {
        position: fixed;
        width: min(680px, calc(100% - 24px));
        max-height: calc(100% - 24px);
        padding: 20px;
    }
    .coordinate-dialog::backdrop {
        background: rgba(15, 23, 42, 0.55);
    }
    .coordinate-map-shell {
        position: relative;
        margin: 12px 0;
    }
    .coordinate-map-shell::after {
        content: '+';
        position: absolute;
        top: 50%;
        left: 50%;
        transform: translate(-50%, -50%);
        z-index: 500;
        color: #1e293b;
        text-shadow: 0 0 3px #fff;
        font: bold 24px/1 sans-serif;
        pointer-events: none;
    }
    #coordinate-picker-map {
        height: min(55dvh, 420px);
        cursor: crosshair;
    }
    .vehicle-type-field {
        min-width: 0;
        margin: 0;
        padding: 0;
        border: 0;
    }
    .vehicle-type-field legend {
        padding: 0;
        font-size: 14px;
        font-weight: 700;
    }
    .vehicle-type-field p {
        margin: 4px 0 8px;
    }
    .vehicle-type-choices {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
    }
    .vehicle-type-choice {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        min-height: 44px;
        margin: 0;
        padding: 8px 12px;
        border: 1px solid var(--border);
        border-radius: var(--radius);
        cursor: pointer;
    }
    .vehicle-type-choice input {
        flex: none;
        width: 18px;
        height: 18px;
        margin: 0;
        accent-color: var(--primary);
    }
    .vehicle-type-choice:has(input:checked) {
        border-color: var(--primary);
        background: #eff6ff;
    }
</style>
@endsection

@section('content')
@php
    $editingMode = $editingAccident ? 'accident' : ($editingReport ? 'disaster' : null);
    $reportLocation = $editingReport?->location;
    $accidentLocation = $editingAccident?->location;
    $defaultFamily = [
        'firstName' => '',
        'lastName' => '',
        'familyHeadName' => '',
        'householdMembers' => '',
        'contactNumber' => '',
        'evacuationStatus' => 'Not Evacuated',
        'description' => '',
        'severity' => 'minor',
        'latitude' => '',
        'longitude' => '',
    ];

    $existingFamilies = $editingReport?->affectedFamilyRecords->map(fn ($family) => [
        'familyId' => $family->family_id,
        'firstName' => $family->first_name,
        'lastName' => $family->last_name,
        'familyHeadName' => $family->family_head_name,
        'householdMembers' => $family->household_members,
        'contactNumber' => $family->contact_number,
        'evacuationStatus' => $family->evacuation_status,
        'description' => $family->description,
        'severity' => $family->damage_severity,
        'latitude' => $family->latitude,
        'longitude' => $family->longitude,
    ])->all();
    $oldFamilies = old('families', $existingFamilies ?? [$defaultFamily]);
    if (! is_array($oldFamilies) || count($oldFamilies) === 0) {
        $oldFamilies = [$defaultFamily];
    }
    $oldFamilies = array_map(function (array $family) use ($defaultFamily): array {
        $family = array_merge($defaultFamily, $family);

        if (blank($family['firstName']) && blank($family['lastName']) && filled($family['familyHeadName'])) {
            $parts = preg_split('/\s+/', trim((string) $family['familyHeadName'])) ?: [];
            $family['lastName'] = count($parts) > 1 ? array_pop($parts) : '';
            $family['firstName'] = implode(' ', $parts);
        }

        return $family;
    }, array_filter($oldFamilies, 'is_array'));

    $existingPeople = $editingAccident?->involvedPersons->map(fn ($person) => [
        'personId' => $person->person_id,
        'firstName' => $person->first_name,
        'lastName' => $person->last_name,
        'personName' => $person->person_name,
        'role' => $person->role,
        'contactNumber' => $person->contact_number,
    ])->all() ?? [];
    $separatePrimaryPerson = $editingAccident && $existingPeople !== []
        && filled($editingAccident->involved_person_name)
        && $editingAccident->involved_person_name !== $existingPeople[0]['personName'];
    if ($editingAccident && $existingPeople === [] && filled($editingAccident->involved_person_name)) {
        $existingPeople[] = [
            'firstName' => $editingAccident->involved_person_first_name,
            'lastName' => $editingAccident->involved_person_last_name,
            'personName' => $editingAccident->involved_person_name,
        ];
    }
    $oldPeople = old('involvedPersons', old('form_context') === 'accident' ? [] : $existingPeople);
    if (! is_array($oldPeople)) {
        $oldPeople = [];
    }
    $oldPeople = array_map(function (array $person): array {
        $person = array_merge([
            'firstName' => '',
            'lastName' => '',
            'personName' => '',
            'role' => '',
            'contactNumber' => '',
        ], $person);

        if (blank($person['firstName']) && blank($person['lastName']) && filled($person['personName'])) {
            $parts = preg_split('/\s+/', trim((string) $person['personName'])) ?: [];
            $person['lastName'] = count($parts) > 1 ? array_pop($parts) : '';
            $person['firstName'] = implode(' ', $parts);
        }

        return $person;
    }, array_filter($oldPeople, 'is_array'));

    $disasterTypes = ['Flood', 'Typhoon', 'Landslide', 'Earthquake', 'Fire', 'Other'];
    if ($editingReport && !in_array($editingReport->disaster_type, $disasterTypes, true)) {
        $disasterTypes[] = $editingReport->disaster_type;
    }
    $severityLevels = ['minor', 'moderate', 'severe'];
    $evacuationStatuses = ['Not Evacuated', 'Evacuated', 'In Evacuation Center', 'Returned Home'];
    if ($editingReport) {
        $evacuationStatuses = array_unique([...$evacuationStatuses, ...$editingReport->affectedFamilyRecords->pluck('evacuation_status')->filter()->all()]);
    }
    $selectedVehicleTypes = (array) old('vehicleType', old('form_context') === 'accident'
        ? []
        : array_map('trim', explode(',', $editingAccident?->vehicle_type ?? '')));
@endphp

<div class="page-header">
    <div>
        <h1>{{ $editingAccident ? 'Edit Accident Report' : ($editingReport ? 'Edit Disaster Report' : 'Field Officer Browser Reports') }}</h1>
    </div>
    @if($editingIncident)
        <a class="btn btn-secondary" href="{{ route($editingAccident ? 'field-officer.submissions.accidents' : 'field-officer.submissions.index') }}">Cancel edit</a>
    @endif
</div>

@if (session('status'))
    <div class="form-success">{{ session('status') }}</div>
@endif

@if ($errors->any())
    <div class="form-error">
        <strong>Please review the submission form.</strong>
        <ul style="margin: 8px 0 0 18px; padding: 0;">
            @foreach($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif

@if($editingIncident?->status === 'returned')
    <div class="banner">
        {{ $editingIncident->validations->firstWhere('validation_status', 'returned')?->remarks ?: 'This report was returned for revision.' }}
        Saving your changes sends the report back for validation.
    </div>
@endif

@if($editingIncident?->images->isNotEmpty())
    <div class="card top-gap">
        <strong>Existing photos</strong>
        <ul>
            @foreach($editingIncident->images as $image)
                <li><a href="{{ \App\Support\EvidenceImage::url($image->image_path) }}">Photo {{ $loop->iteration }}</a></li>
            @endforeach
        </ul>
    </div>
@endif

@unless($editingIncident)
<div class="stats-grid">
    <div class="stat-card overview-stat">
        <div>
            <span>Disaster Reports</span>
            <strong>{{ $stats['disaster_reports'] }}</strong>
        </div>
        <div class="stat-icon"><x-icon name="alert-triangle" /></div>
    </div>
    <div class="stat-card overview-stat">
        <div>
            <span>Accident Reports</span>
            <strong>{{ $stats['accident_reports'] }}</strong>
        </div>
        <div class="stat-icon amber"><x-icon name="car" /></div>
    </div>
    <div class="stat-card overview-stat">
        <div>
            <span>Pending Review</span>
            <strong>{{ $stats['pending_review'] }}</strong>
        </div>
        <div class="stat-icon purple"><x-icon name="clipboard-check" /></div>
    </div>
    <div class="stat-card overview-stat">
        <div>
            <span>Family Records</span>
            <strong>{{ $stats['family_records'] }}</strong>
        </div>
        <div class="stat-icon green"><x-icon name="users" /></div>
    </div>
</div>

<div class="content-grid">
    <section class="card">
        <div class="section-heading">
            <div>
                <h2>Recent Geotagged Submissions</h2>
            </div>
        </div>

        <div class="map-shell">
            <div id="validator-submission-map" class="map-canvas" aria-label="Field Officer submission map"></div>
        </div>

        <div class="map-severity-legend" aria-label="Severity legend">
            <span><i class="map-severity-dot low"></i><span class="badge badge-green">Low</span></span>
            <span><i class="map-severity-dot medium"></i><span class="badge badge-amber">Medium</span></span>
            <span><i class="map-severity-dot high"></i><span class="badge badge-red">High</span></span>
        </div>
    </section>
</div>

<div class="form-switcher-bar top-gap">
    <div class="segmented-control" role="tablist" aria-label="Select report form">
        <button type="button" class="segment-btn active" data-form="disaster" role="tab" aria-selected="true">
            <x-icon name="alert-triangle" />
            <span>Disaster Damage Report</span>
        </button>
        <button type="button" class="segment-btn" data-form="accident" role="tab" aria-selected="false">
            <x-icon name="car" />
            <span>Vehicular Accident Report</span>
        </button>
        <button type="button" class="segment-btn" data-form="both" role="tab" aria-selected="false">
            <x-icon name="layout-dashboard" />
            <span>Side by Side</span>
        </button>
    </div>
</div>
@endunless

<div @class(['content-grid two-columns top-gap forms-container', 'forms-single-column' => $editingIncident]) id="forms-container">
    <section @class(['card form-pane', 'is-hidden' => $editingAccident]) id="pane-disaster">
        <div class="section-heading">
            <div>
                <h2>{{ $editingReport ? 'Disaster report details' : 'Browser Disaster Damage Report' }}</h2>
            </div>
            <span class="badge badge-green">{{ $editingReport ? ucfirst($editingReport->status) : 'Pending Validation' }}</span>
        </div>

        <form method="POST" action="{{ $editingReport ? route('field-officer.reports.update', $editingReport) : route('field-officer.reports.store') }}" enctype="multipart/form-data" class="validator-form-grid" id="disaster-web-form">
            @csrf
            @if($editingReport) @method('PUT') @endif
            <input type="hidden" name="form_context" value="disaster">

            <div class="validator-subgrid">
                <div>
                    <label>Barangay</label>
                    <select name="barangay_id" required>
                        @foreach($barangays as $barangay)
                            <option value="{{ $barangay->barangay_id }}" @selected((string) old('barangay_id', $reportLocation?->barangay_id ?? $barangays->first()?->barangay_id) === (string) $barangay->barangay_id)>{{ $barangay->barangay_name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label>Report Date</label>
                    <input type="date" name="reportDate" value="{{ old('reportDate', $editingReport?->incident_datetime?->toDateString() ?? now()->toDateString()) }}" required>
                </div>
            </div>

            <div class="validator-subgrid">
                <div>
                    <label>Purok / Sitio</label>
                    <input type="text" name="purok" value="{{ old('purok', $reportLocation?->sitio_purok) }}" placeholder="Ex. Purok 3 or Sitio Riverside">
                </div>
                <div>
                    <label>Disaster Type</label>
                    <select name="disasterType" required>
                        @foreach($disasterTypes as $type)
                            <option value="{{ $type }}" @selected(old('disasterType', $editingReport?->disaster_type ?? 'Flood') === $type)>{{ $type }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="validator-subgrid">
                <div>
                    <label>Overall Severity</label>
                    <select name="severity" required>
                        @foreach($severityLevels as $level)
                            <option value="{{ $level }}" @selected(old('severity', $editingReport?->damage_severity ?? 'minor') === $level)>{{ ucfirst($level) }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label>Affected Structures</label>
                    <input type="number" min="0" name="affectedStructures" value="{{ old('affectedStructures', $editingReport?->affected_structures ?? 0) }}" placeholder="Number of damaged or affected structures">
                </div>
            </div>

            <div>
                <label>Situation Overview</label>
                <textarea name="description" rows="4" placeholder="Short summary of the incident, damage, and needs">{{ old('description', $editingReport?->description) }}</textarea>
            </div>

            <div class="validator-entry js-geo-row">
                <div class="validator-entry-header">
                    <div>
                        <strong>Primary GPS Coordinates</strong>
                        <p class="validator-muted">Leave blank to use the first family GPS point.</p>
                    </div>
                    <div class="coordinate-actions">
                        <button type="button" class="btn btn-secondary btn-geo js-fill-location">
                            <x-icon name="map-pin" />
                            <span>Use My Location</span>
                        </button>
                        <button type="button" class="btn btn-secondary js-pick-location" aria-haspopup="dialog">Choose on Map</button>
                    </div>
                </div>
                <div class="validator-subgrid">
                    <div>
                        <label for="disaster-latitude">Latitude</label>
                        <input type="text" id="disaster-latitude" name="latitude" value="{{ old('latitude', $reportLocation?->latitude) }}" placeholder="6.688099" class="js-lat">
                    </div>
                    <div>
                        <label for="disaster-longitude">Longitude</label>
                        <input type="text" id="disaster-longitude" name="longitude" value="{{ old('longitude', $reportLocation?->longitude) }}" placeholder="125.166607" class="js-lng">
                    </div>
                </div>
            </div>

            <div>
                <div class="section-heading compact-heading">
                    <div>
                        <h2>Affected Family Records</h2>
                    </div>
                </div>

                <div id="family-entry-list" class="validator-entry-list"></div>
                <div class="validator-actions top-gap">
                    <button type="button" class="btn btn-secondary" id="add-family-entry">
                        <x-icon name="plus" />
                        <span>Add Affected Family</span>
                    </button>
                </div>
            </div>

            <div class="validator-actions">
                <button type="submit" class="btn btn-primary">
                    <x-icon name="alert-triangle" />
                    <span>{{ $editingReport ? 'Save changes' : 'Submit Disaster Damage Report' }}</span>
                </button>
            </div>
        </form>
    </section>

    <section @class(['card form-pane', 'is-hidden' => $editingReport]) id="pane-accident">
        <div class="section-heading">
            <div>
                <h2>{{ $editingAccident ? 'Accident report details' : 'Browser Vehicular Accident Report' }}</h2>
            </div>
            <span class="badge badge-amber">{{ $editingAccident ? ucfirst($editingAccident->status) : 'Recorded Status' }}</span>
        </div>

        <form method="POST" action="{{ $editingAccident ? route('field-officer.accidents.update', $editingAccident) : route('field-officer.accidents.store') }}" enctype="multipart/form-data" class="validator-form-grid" id="accident-web-form">
            @csrf
            @if($editingAccident) @method('PUT') @endif
            <input type="hidden" name="form_context" value="accident">

            <div class="validator-subgrid">
                <div>
                    <label>Barangay</label>
                    <select name="barangay_id" required>
                        @foreach($barangays as $barangay)
                            <option value="{{ $barangay->barangay_id }}" @selected((string) old('barangay_id', $accidentLocation?->barangay_id ?? $barangays->first()?->barangay_id) === (string) $barangay->barangay_id)>{{ $barangay->barangay_name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label>Incident Date</label>
                    <input type="date" name="incidentDate" value="{{ old('incidentDate', $editingAccident?->incident_datetime?->toDateString() ?? now()->toDateString()) }}" required>
                </div>
            </div>

            <div class="validator-subgrid">
                <div>
                    <label>Purok / Sitio</label>
                    <input type="text" name="purok" value="{{ old('purok', $accidentLocation?->sitio_purok) }}" placeholder="Ex. Purok 5">
                </div>
                <div>
                    <label for="road-segment">Road Segment</label>
                    <select id="road-segment" name="roadSegment">
                        <option value="">Select a road segment</option>
                        @foreach($accidentOptions['roadSegment'] as $roadSegment)
                            <option value="{{ $roadSegment }}" @selected(old('roadSegment', $accidentLocation?->road_segment) === $roadSegment)>{{ $roadSegment }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div>
                <label for="accident-type">Accident Type</label>
                <select id="accident-type" name="accidentType" required>
                    <option value="">Select an accident type</option>
                    @foreach($accidentOptions['accidentType'] as $accidentType)
                        <option value="{{ $accidentType }}" @selected(old('accidentType', $editingAccident?->accident_type) === $accidentType)>{{ $accidentType }}</option>
                    @endforeach
                </select>
            </div>

            <fieldset class="vehicle-type-field" aria-describedby="vehicle-type-help">
                <legend>Vehicle Types</legend>
                <p id="vehicle-type-help" class="validator-muted">Select all vehicle types involved.</p>
                <div class="vehicle-type-choices">
                    @foreach($accidentOptions['vehicleType'] as $vehicleType)
                        <label class="vehicle-type-choice">
                            <input type="checkbox" name="vehicleType[]" value="{{ $vehicleType }}" @checked(in_array($vehicleType, $selectedVehicleTypes, true))>
                            <span>{{ $vehicleType }}</span>
                        </label>
                    @endforeach
                </div>
            </fieldset>

            <div>
                <label>Description</label>
                <textarea name="description" rows="4" placeholder="Describe what happened, the impact, and the scene details" required>{{ old('description', $editingAccident?->description) }}</textarea>
            </div>

            <div class="validator-subgrid three-up">
                <div>
                    <label>Vehicles Involved</label>
                    <input type="number" min="1" name="vehiclesInvolved" value="{{ old('vehiclesInvolved', $editingAccident?->vehicles_involved ?? 1) }}">
                </div>
                <div>
                    <label>Injured Count</label>
                    <input type="number" min="0" name="injuredCount" value="{{ old('injuredCount', $editingAccident?->injured_count ?? 0) }}">
                </div>
                <div>
                    <label>Fatality Count</label>
                    <input type="number" min="0" name="fatalityCount" value="{{ old('fatalityCount', $editingAccident?->fatality_count ?? 0) }}">
                </div>
            </div>

            <div class="validator-entry js-geo-row">
                <div class="validator-entry-header">
                    <div>
                        <strong>Accident GPS Coordinates</strong>
                        <p class="validator-muted">Choose the accident location or enter coordinates from your field notes.</p>
                    </div>
                    <div class="coordinate-actions">
                        <button type="button" class="btn btn-secondary btn-geo js-fill-location">
                            <x-icon name="map-pin" />
                            <span>Use My Location</span>
                        </button>
                        <button type="button" class="btn btn-secondary js-pick-location" aria-haspopup="dialog">Choose on Map</button>
                    </div>
                </div>
                <div class="validator-subgrid">
                    <div>
                        <label for="accident-latitude">Latitude</label>
                        <input type="text" id="accident-latitude" name="latitude" value="{{ old('latitude', $accidentLocation?->latitude) }}" placeholder="6.688099" class="js-lat">
                    </div>
                    <div>
                        <label for="accident-longitude">Longitude</label>
                        <input type="text" id="accident-longitude" name="longitude" value="{{ old('longitude', $accidentLocation?->longitude) }}" placeholder="125.166607" class="js-lng">
                    </div>
                </div>
            </div>

            <div>
                <div class="section-heading compact-heading">
                    <div>
                        <h2>Involved Person Records</h2>
                    </div>
                </div>

                @if($separatePrimaryPerson)
                    <div class="validator-subgrid">
                        <label>Primary person's first name
                            <input type="text" name="personFirstName" value="{{ old('personFirstName', $editingAccident->involved_person_first_name ?? $editingAccident->involved_person_name) }}">
                        </label>
                        <label>Primary person's last name
                            <input type="text" name="personLastName" value="{{ old('personLastName', $editingAccident->involved_person_last_name) }}">
                        </label>
                    </div>
                @endif

                <div id="person-entry-list" class="validator-entry-list"></div>
                <div class="validator-actions top-gap">
                    <button type="button" class="btn btn-secondary" id="add-person-entry">
                        <x-icon name="plus" />
                        <span>Add Involved Person</span>
                    </button>
                </div>
            </div>

            <div>
                <label>Accident Photos</label>
                <input type="file" name="photos[]" accept="image/*" multiple>
                <p class="validator-photo-note">Upload browser-selected scene photos here before submitting.</p>
            </div>

            <div class="validator-actions">
                <button type="submit" class="btn btn-primary">
                    <x-icon name="car" />
                    <span>{{ $editingAccident ? 'Save changes' : 'Submit Accident Report' }}</span>
                </button>
            </div>
        </form>
    </section>
</div>

<dialog id="coordinate-picker" class="card coordinate-dialog" aria-labelledby="coordinate-picker-title" aria-describedby="coordinate-picker-help">
    <h2 id="coordinate-picker-title">Choose on Map</h2>
    <p id="coordinate-picker-help" class="muted">Click or tap a location, or move the map and use its center.</p>
    <div class="coordinate-map-shell">
        <div id="coordinate-picker-map" aria-label="Location map. Use the arrow keys to move the map."></div>
    </div>
    <form method="dialog" class="coordinate-actions">
        <button type="button" class="btn btn-primary" id="coordinate-picker-use-center">Use Map Center</button>
        <button type="submit" class="btn btn-secondary">Cancel</button>
    </form>
</dialog>

<template id="family-entry-template">
    <div class="validator-entry">
        <input type="hidden" data-name-template="families[__INDEX__][familyId]" data-field="familyId">
        <div class="validator-entry-header">
            <div>
                <strong>Affected Family #<span class="js-entry-number">1</span></strong>
                <p class="validator-muted">Encode the family-level details collected during the assessment.</p>
            </div>
            <button type="button" class="btn btn-delete js-remove-entry">
                <x-icon name="trash" />
                <span>Remove</span>
            </button>
        </div>

        <div class="validator-subgrid">
            <div>
                <label for="family-first-name-__INDEX__">First Name</label>
                <input type="text" id="family-first-name-__INDEX__" data-name-template="families[__INDEX__][firstName]" data-id-template="family-first-name-__INDEX__" data-field="firstName" placeholder="First name" @required(!$editingReport)>
            </div>
            <div>
                <label for="family-last-name-__INDEX__">Last Name</label>
                <input type="text" id="family-last-name-__INDEX__" data-name-template="families[__INDEX__][lastName]" data-id-template="family-last-name-__INDEX__" data-field="lastName" placeholder="Last name" @required(!$editingReport)>
            </div>
        </div>

        <div class="validator-subgrid">
            <div>
                <label for="family-members-__INDEX__">Household Members</label>
                <input type="number" min="{{ $editingReport ? 0 : 1 }}" id="family-members-__INDEX__" data-name-template="families[__INDEX__][householdMembers]" data-id-template="family-members-__INDEX__" data-field="householdMembers" placeholder="Count">
            </div>
            <div>
                <label for="family-evacuation-__INDEX__">Evacuation Status</label>
                <select id="family-evacuation-__INDEX__" data-name-template="families[__INDEX__][evacuationStatus]" data-id-template="family-evacuation-__INDEX__" data-field="evacuationStatus">
                    @foreach($evacuationStatuses as $status)
                        <option value="{{ $status }}">{{ $status }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        <div class="validator-subgrid">
            <div>
                <label for="family-severity-__INDEX__">Family Severity</label>
                <select id="family-severity-__INDEX__" data-name-template="families[__INDEX__][severity]" data-id-template="family-severity-__INDEX__" data-field="severity">
                    @foreach($severityLevels as $level)
                        <option value="{{ $level }}">{{ ucfirst($level) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="family-contact-__INDEX__">Contact Number</label>
                <input type="text" id="family-contact-__INDEX__" data-name-template="families[__INDEX__][contactNumber]" data-id-template="family-contact-__INDEX__" data-field="contactNumber" placeholder="09xxxxxxxxx">
            </div>
        </div>

        <div>
            <label for="family-description-__INDEX__">Family Description</label>
            <textarea id="family-description-__INDEX__" rows="3" data-name-template="families[__INDEX__][description]" data-id-template="family-description-__INDEX__" data-field="description" placeholder="Notes on damages, needs, or status"></textarea>
        </div>

        <div class="validator-entry js-geo-row">
            <div class="validator-entry-header">
                <div>
                    <strong>Family GPS Coordinates</strong>
                    <p class="validator-muted">Optional per-family geotagging for affected-area mapping.</p>
                </div>
                <div class="coordinate-actions">
                    <button type="button" class="btn btn-secondary btn-geo js-fill-location">
                        <x-icon name="map-pin" />
                        <span>Use My Location</span>
                    </button>
                    <button type="button" class="btn btn-secondary js-pick-location" aria-haspopup="dialog">Choose on Map</button>
                </div>
            </div>
            <div class="validator-subgrid">
                <div>
                    <label for="family-latitude-__INDEX__">Latitude</label>
                    <input type="text" id="family-latitude-__INDEX__" class="js-lat" data-name-template="families[__INDEX__][latitude]" data-id-template="family-latitude-__INDEX__" data-field="latitude" placeholder="6.688099">
                </div>
                <div>
                    <label for="family-longitude-__INDEX__">Longitude</label>
                    <input type="text" id="family-longitude-__INDEX__" class="js-lng" data-name-template="families[__INDEX__][longitude]" data-id-template="family-longitude-__INDEX__" data-field="longitude" placeholder="125.166607">
                </div>
            </div>
        </div>

        <div>
            <label for="family-photos-__INDEX__">Family Photos</label>
            <input type="file" id="family-photos-__INDEX__" accept="image/*" multiple data-name-template="family_photos___INDEX__[]" data-id-template="family-photos-__INDEX__">
            <p class="validator-photo-note">Upload specific photos for this family if you have them.</p>
        </div>
    </div>
</template>

<template id="person-entry-template">
    <div class="validator-entry">
        <input type="hidden" data-name-template="involvedPersons[__INDEX__][personId]" data-field="personId">
        <div class="validator-entry-header">
            <div>
                <strong>Involved Person #<span class="js-entry-number">1</span></strong>
                <p class="validator-muted">Optional repeated person entries from the browser dashboard.</p>
            </div>
            <button type="button" class="btn btn-delete js-remove-entry">
                <x-icon name="trash" />
                <span>Remove</span>
            </button>
        </div>

        <div class="validator-subgrid">
            <div>
                <label for="person-first-name-__INDEX__">First Name</label>
                <input type="text" id="person-first-name-__INDEX__" data-name-template="involvedPersons[__INDEX__][firstName]" data-id-template="person-first-name-__INDEX__" data-field="firstName" placeholder="First name">
            </div>
            <div>
                <label for="person-last-name-__INDEX__">Last Name</label>
                <input type="text" id="person-last-name-__INDEX__" data-name-template="involvedPersons[__INDEX__][lastName]" data-id-template="person-last-name-__INDEX__" data-field="lastName" placeholder="Last name">
            </div>
        </div>

        <div class="validator-subgrid">
            <div>
                <label for="person-role-__INDEX__">Role</label>
                <input type="text" id="person-role-__INDEX__" data-name-template="involvedPersons[__INDEX__][role]" data-id-template="person-role-__INDEX__" data-field="role" placeholder="Driver, Passenger, Pedestrian">
            </div>
            <div>
                <label for="person-contact-__INDEX__">Contact Number</label>
                <input type="text" id="person-contact-__INDEX__" data-name-template="involvedPersons[__INDEX__][contactNumber]" data-id-template="person-contact-__INDEX__" data-field="contactNumber" placeholder="09xxxxxxxxx">
            </div>
        </div>
    </div>
</template>
@endsection

@section('scripts')
<script
    src="{{ asset('vendor/leaflet/leaflet.js') }}"
    integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo="
    crossorigin=""
></script>
<script>
    const validatorMapCenter = @json($mapCenter);
    const validatorMapPoints = @json($mapPoints);
    const oldFamilies = @json(array_values($oldFamilies));
    const oldPeople = @json(array_values($oldPeople));
    const osmTiles = 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png';
    const osmTileOptions = {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap contributors',
    };

    @unless($editingIncident)
    const validatorMap = L.map('validator-submission-map', {
        zoomControl: true,
        scrollWheelZoom: true,
    }).setView([validatorMapCenter.lat, validatorMapCenter.lng], 13);

    L.tileLayer(osmTiles, osmTileOptions).addTo(validatorMap);

    const validatorBounds = [];
    const severityStyles = {
        Low: { stroke: '#166534', fill: '#22c55e', badge: 'badge-green' },
        Medium: { stroke: '#b45309', fill: '#f59e0b', badge: 'badge-amber' },
        High: { stroke: '#b91c1c', fill: '#ef4444', badge: 'badge-red' },
    };

    function severityStyle(severity) {
        return severityStyles[severity] || severityStyles.Low;
    }

    validatorMapPoints.forEach((point) => {
        const isAccident = point.kind === 'accident';
        const style = severityStyle(point.severity);
        const marker = L.circleMarker([point.lat, point.lng], {
            radius: point.severity === 'High' ? 10 : 8,
            color: style.stroke,
            fillColor: style.fill,
            fillOpacity: 0.86,
            weight: 2,
        }).addTo(validatorMap);

        marker.bindPopup(
            `<strong class="map-popup-title">${point.title}</strong>
            <div class="map-popup-line">${point.subtitle}</div>
            <div class="map-popup-badges">
                <span class="badge ${style.badge}">${point.severity}</span>
                <span class="badge ${isAccident ? 'badge-amber' : 'badge-blue'}">${isAccident ? 'Accident' : 'Disaster'}</span>
                <span class="badge badge-green">${point.status}</span>
            </div>`
        );

        validatorBounds.push([point.lat, point.lng]);
    });

    if (validatorBounds.length > 0) {
        validatorMap.fitBounds(validatorBounds, { padding: [28, 28] });
    }

    if (typeof ResizeObserver !== 'undefined') {
        new ResizeObserver(() => validatorMap.invalidateSize()).observe(document.getElementById('validator-submission-map'));
    }
    window.addEventListener('resize', () => validatorMap.invalidateSize());
    @endunless

    const coordinateDialog = document.getElementById('coordinate-picker');
    const coordinateMapContainer = document.getElementById('coordinate-picker-map');
    let coordinateMap;
    let coordinateRow;

    function selectCoordinates(point) {
        if (!coordinateDialog.open) {
            return;
        }

        const { lat, lng } = point.wrap();
        coordinateRow.querySelector('.js-lat').value = lat.toFixed(6);
        coordinateRow.querySelector('.js-lng').value = lng.toFixed(6);
        coordinateDialog.close();
    }

    function openCoordinatePicker(row) {
        const latitude = row.querySelector('.js-lat').value.trim();
        const longitude = row.querySelector('.js-lng').value.trim();
        const lat = Number(latitude);
        const lng = Number(longitude);
        const hasCoordinates = latitude !== '' && longitude !== ''
            && Math.abs(lat) <= 90 && Math.abs(lng) <= 180 && (lat !== 0 || lng !== 0);
        coordinateRow = row;
        coordinateDialog.showModal();

        if (!coordinateMap) {
            coordinateMap = L.map(coordinateMapContainer);
            L.tileLayer(osmTiles, osmTileOptions).addTo(coordinateMap);
            coordinateMap.on('click', (event) => selectCoordinates(event.latlng));
        }

        coordinateMap.invalidateSize();
        coordinateMap.setView(
            hasCoordinates ? [lat, lng] : [validatorMapCenter.lat, validatorMapCenter.lng],
            hasCoordinates ? 16 : 13,
            { animate: false },
        );
        coordinateMapContainer.focus();
    }

    coordinateDialog.addEventListener('close', () => {
        if (!coordinateDialog.open) {
            coordinateRow = null;
        }
    });
    document.getElementById('coordinate-picker-use-center').addEventListener('click', () => {
        selectCoordinates(coordinateMap.getCenter());
    });

    function renumberEntries(containerSelector) {
        const container = document.querySelector(containerSelector);

        Array.from(container.children).forEach((entry, index) => {
            const numberLabel = entry.querySelector('.js-entry-number');
            if (numberLabel) {
                numberLabel.textContent = String(index + 1);
            }

            entry.querySelectorAll('[data-name-template]').forEach((field) => {
                field.name = field.dataset.nameTemplate.replaceAll('__INDEX__', index);
            });

            entry.querySelectorAll('[data-id-template]').forEach((field) => {
                const newId = field.dataset.idTemplate.replaceAll('__INDEX__', index);
                field.id = newId;
            });
        });
    }

    function hydrateField(row, fieldName, value) {
        const field = row.querySelector(`[data-field="${fieldName}"]`);
        if (!field) {
            return;
        }

        field.value = value ?? '';
    }

    function addEntry(containerSelector, templateSelector, payload) {
        const container = document.querySelector(containerSelector);
        const template = document.querySelector(templateSelector);
        const nextIndex = container.children.length;
        const html = template.innerHTML.replaceAll('__INDEX__', nextIndex);

        container.insertAdjacentHTML('beforeend', html);
        const row = container.lastElementChild;

        Object.entries(payload).forEach(([field, value]) => hydrateField(row, field, value));

        renumberEntries(containerSelector);
    }

    const familyContainerSelector = '#family-entry-list';
    const personContainerSelector = '#person-entry-list';

    oldFamilies.forEach((family) => addEntry(familyContainerSelector, '#family-entry-template', family));
    if (oldFamilies.length === 0) {
        addEntry(familyContainerSelector, '#family-entry-template', {});
    }

    oldPeople.forEach((person) => addEntry(personContainerSelector, '#person-entry-template', person));

    document.getElementById('add-family-entry').addEventListener('click', () => {
        addEntry(familyContainerSelector, '#family-entry-template', {
            evacuationStatus: 'Not Evacuated',
            severity: 'minor',
        });
    });

    document.getElementById('add-person-entry').addEventListener('click', () => {
        addEntry(personContainerSelector, '#person-entry-template', {});
    });

    document.addEventListener('click', async (event) => {
        const removeButton = event.target.closest('.js-remove-entry');
        if (removeButton) {
            const entry = removeButton.closest('.validator-entry');
            const familyContainer = document.querySelector(familyContainerSelector);
            const isFamilyEntry = familyContainer.contains(entry);

            entry.remove();

            if (isFamilyEntry && familyContainer.children.length === 0) {
                addEntry(familyContainerSelector, '#family-entry-template', {
                    evacuationStatus: 'Not Evacuated',
                    severity: 'minor',
                });
            } else {
                renumberEntries(isFamilyEntry ? familyContainerSelector : personContainerSelector);
            }

            return;
        }

        const mapButton = event.target.closest('.js-pick-location');
        if (mapButton) {
            openCoordinatePicker(mapButton.closest('.js-geo-row'));
            return;
        }

        const locationButton = event.target.closest('.js-fill-location');
        if (!locationButton) {
            return;
        }

        const geoRow = locationButton.closest('.js-geo-row');
        const latInput = geoRow.querySelector('.js-lat');
        const lngInput = geoRow.querySelector('.js-lng');
        const originalLatitude = latInput.value;
        const originalLongitude = lngInput.value;

        if (!navigator.geolocation) {
            window.alert('Browser geolocation is not available on this device.');
            return;
        }

        const originalHtml = locationButton.innerHTML;
        locationButton.classList.add('loading');
        locationButton.disabled = true;
        locationButton.innerHTML = '<span>Acquiring GPS...</span>';

        navigator.geolocation.getCurrentPosition((position) => {
            locationButton.classList.remove('loading');
            if (latInput.value !== originalLatitude || lngInput.value !== originalLongitude) {
                locationButton.disabled = false;
                locationButton.innerHTML = originalHtml;
                return;
            }

            latInput.value = position.coords.latitude.toFixed(6);
            lngInput.value = position.coords.longitude.toFixed(6);
            locationButton.classList.add('success');
            locationButton.innerHTML = '<span>✓ Location Set</span>';
            setTimeout(() => {
                locationButton.classList.remove('success');
                locationButton.disabled = false;
                locationButton.innerHTML = originalHtml;
            }, 2500);
        }, () => {
            locationButton.classList.remove('loading');
            locationButton.disabled = false;
            locationButton.innerHTML = '<span>GPS Unavailable</span>';
            setTimeout(() => {
                locationButton.innerHTML = originalHtml;
            }, 3000);
        }, {
            enableHighAccuracy: true,
            timeout: 10000,
        });
    });

    // Form Switcher Tabs
    const formTabs = document.querySelectorAll('.segmented-control [data-form]');
    const formsContainer = document.getElementById('forms-container');
    const paneDisaster = document.getElementById('pane-disaster');
    const paneAccident = document.getElementById('pane-accident');

    function setFormTab(mode) {
        formTabs.forEach((tab) => {
            const isActive = tab.dataset.form === mode;
            tab.classList.toggle('active', isActive);
            tab.setAttribute('aria-selected', String(isActive));
        });

        if (mode === 'disaster') {
            paneDisaster.classList.remove('is-hidden');
            paneAccident.classList.add('is-hidden');
            formsContainer.classList.add('forms-single-column');
        } else if (mode === 'accident') {
            paneDisaster.classList.add('is-hidden');
            paneAccident.classList.remove('is-hidden');
            formsContainer.classList.add('forms-single-column');
        } else {
            paneDisaster.classList.remove('is-hidden');
            paneAccident.classList.remove('is-hidden');
            formsContainer.classList.remove('forms-single-column');
        }
    }

    formTabs.forEach((tab) => {
        tab.addEventListener('click', () => setFormTab(tab.dataset.form));
    });

    const initialFormContext = @json($editingMode ?? old('form_context', 'disaster'));
    if (initialFormContext === 'accident') {
        setFormTab('accident');
    } else {
        setFormTab('disaster');
    }

    document.getElementById('disaster-web-form').addEventListener('submit', () => {
        renumberEntries(familyContainerSelector);
    });

    document.getElementById('accident-web-form').addEventListener('submit', () => {
        renumberEntries(personContainerSelector);
    });
</script>
@endsection
