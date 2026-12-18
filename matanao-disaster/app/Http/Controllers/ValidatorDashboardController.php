<?php

namespace App\Http\Controllers;

use App\Models\AccidentImage;
use App\Models\Barangay;
use App\Models\DamageReport;
use App\Models\IncidentLocation;
use App\Models\ReportImage;
use App\Models\VehicularAccident;
use App\Support\EvidenceImage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ValidatorDashboardController extends Controller
{
    // Match the choices in the Expo accident form.
    private const ACCIDENT_OPTIONS = [
        'roadSegment' => ['National Highway', 'Provincial Road', 'Municipal Road', 'Barangay Road', 'Intersection', 'Bridge', 'Other'],
        'accidentType' => ['Collision', 'Hit and Run', 'Self Accident', 'Rollover', 'Vehicle Overturned', 'Pedestrian Hit', 'Vehicle Hit Fixed Object', 'Other'],
        'vehicleType' => ['Motorcycle', 'Tricycle', 'Car', 'SUV', 'Van', 'Pickup Truck', 'Truck', 'Bus', 'Jeepney', 'Bicycle', 'Multicab', 'Other'],
    ];

    public function index(): View
    {
        return $this->dashboard();
    }

    public function editReport(DamageReport $report): View
    {
        $this->authorizeEdit($report);

        return $this->dashboard(editingReport: $report);
    }

    public function editAccident(VehicularAccident $accident): View
    {
        $this->authorizeEdit($accident);

        return $this->dashboard(editingAccident: $accident);
    }

    private function dashboard(?DamageReport $editingReport = null, ?VehicularAccident $editingAccident = null): View
    {
        $userId = Auth::id();
        $editingReport?->load(['location', 'affectedFamilyRecords' => fn ($query) => $query->orderBy('family_id'), 'images', 'validations']);
        $editingAccident?->load(['location', 'involvedPersons' => fn ($query) => $query->orderBy('person_id'), 'images', 'validations']);
        $editingIncident = $editingReport ?? $editingAccident;

        $reports = DamageReport::query()
            ->with(['location.barangay', 'affectedFamilyRecords', 'images'])
            ->where('user_id', $userId)
            ->latest('incident_datetime')
            ->get();

        $accidents = VehicularAccident::query()
            ->with(['location.barangay', 'involvedPersons', 'images'])
            ->where('user_id', $userId)
            ->latest('incident_datetime')
            ->get();

        $stats = [
            'disaster_reports' => $reports->count(),
            'accident_reports' => $accidents->count(),
            'pending_review' => $reports->where('status', 'pending')->count()
                + $accidents->where('status', 'recorded')->count(),
            'family_records' => $reports->sum(fn (DamageReport $report) => $report->affectedFamilyRecords->count() ?: (int) $report->affected_families),
        ];

        $mapCenter = $this->mapCenter();
        $mapPoints = $this->mapPoints($reports, $accidents);
        $barangays = Barangay::query()
            ->where(fn ($query) => $query->active()->when(
                $editingIncident?->location?->barangay_id,
                fn ($query, $id) => $query->orWhere('barangay_id', $id),
            ))
            ->orderBy('barangay_name')->get();

        $accidentOptions = $this->accidentOptions($editingAccident);

        return view('validator.dashboard', compact(
            'stats', 'mapCenter', 'mapPoints', 'barangays', 'accidentOptions',
            'editingReport', 'editingAccident', 'editingIncident',
        ));
    }

    public function storeReport(Request $request): RedirectResponse
    {
        return $this->saveReport($request);
    }

    public function updateReport(Request $request, DamageReport $report): RedirectResponse
    {
        $this->authorizeEdit($report);

        return $this->saveReport($request, $report);
    }

    private function saveReport(Request $request, ?DamageReport $report = null): RedirectResponse
    {
        $validated = $request->validate([
            'barangay_id' => ['required', 'integer', $this->barangayRule($report?->location)],
            'purok' => ['nullable', 'string', 'max:150'],
            'description' => ['nullable', 'string'],
            'disasterType' => ['required', 'string', 'max:100'],
            'severity' => ['required', 'in:minor,moderate,severe'],
            'families' => ['required', 'array', 'min:1'],
            'families.*.familyId' => ['nullable', 'integer', 'distinct',
                $report
                    ? Rule::exists('affected_families', 'family_id')->where('report_id', $report->report_id)
                    : 'prohibited',
            ],
            'families.*.firstName' => ['nullable', 'string', 'max:75'],
            'families.*.lastName' => ['nullable', 'string', 'max:75'],
            'families.*.familyHeadName' => ['nullable', 'string', 'max:150'],
            'families.*.householdMembers' => ['required', 'integer', $report ? 'min:0' : 'min:1'],
            'families.*.contactNumber' => ['nullable', 'string', 'max:30'],
            'families.*.evacuationStatus' => ['nullable', 'string', 'max:50'],
            'families.*.description' => ['nullable', 'string'],
            'families.*.severity' => ['nullable', 'in:minor,moderate,severe'],
            'families.*.latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'families.*.longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'affectedStructures' => ['nullable', 'integer', 'min:0'],
            'photos' => ['nullable', 'array'],
            'photos.*' => ['file', 'image', 'max:10240'],
            ...$this->familyPhotoRules($request),
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'reportDate' => ['required', 'date'],
            'form_context' => ['nullable', 'string'],
        ]);

        $families = $this->normalizedFamilyRows($validated['families'], $report !== null);

        DB::transaction(function () use ($request, $validated, $families, $report): void {
            if ($report) {
                $report = DamageReport::query()->lockForUpdate()->findOrFail($report->report_id);
                $this->authorizeEdit($report);
            }
            $barangay = Barangay::query()->findOrFail($validated['barangay_id']);
            $coordinates = $this->resolvedLocationCoordinates(
                $validated['latitude'] ?? null,
                $validated['longitude'] ?? null,
                $families,
            );

            $location = $report?->location ?? new IncidentLocation;
            $location->fill([
                'barangay_id' => $barangay->barangay_id,
                'latitude' => $coordinates['lat'],
                'longitude' => $coordinates['lng'],
                'sitio_purok' => $validated['purok'] ?? null,
            ])->save();

            $report ??= new DamageReport([
                'user_id' => Auth::id(),
                'created_at' => now(),
            ]);
            $report->fill([
                'location_id' => $location->location_id,
                'disaster_type' => $validated['disasterType'],
                'description' => $validated['description'] ?? '',
                'damage_severity' => $validated['severity'],
                'affected_families' => $families->count(),
                'affected_structures' => (int) ($validated['affectedStructures'] ?? 0),
                'incident_datetime' => $report->incident_datetime?->toDateString() === $validated['reportDate']
                    ? $report->incident_datetime
                    : $validated['reportDate'].' 00:00:00',
                'status' => 'pending',
            ])->save();

            $familyIds = [];
            foreach ($families as $index => $family) {
                $familyRecord = isset($family['familyId'])
                    ? $report->affectedFamilyRecords()->findOrFail($family['familyId'])
                    : $report->affectedFamilyRecords()->make();
                $familyRecord->fill([
                    'family_head_name' => $family['familyHeadName'],
                    'first_name' => $family['firstName'],
                    'last_name' => $family['lastName'],
                    'household_members' => $family['householdMembers'],
                    'contact_number' => $family['contactNumber'] ?? null,
                    'evacuation_status' => $family['evacuationStatus'] ?? null,
                    'description' => $family['description'] ?? null,
                    'damage_severity' => $family['severity'] ?? null,
                    'latitude' => $family['latitude'] ?? null,
                    'longitude' => $family['longitude'] ?? null,
                ])->save();
                $familyIds[] = $familyRecord->family_id;

                $familyPhotosKey = "family_photos_{$index}";
                foreach ($request->file($familyPhotosKey, []) as $photo) {
                    $path = EvidenceImage::store($photo);

                    ReportImage::create([
                        'report_id' => $report->report_id,
                        'family_id' => $familyRecord->family_id,
                        'image_path' => $path,
                    ]);
                }
            }

            $removedFamilies = $report->affectedFamilyRecords()->whereNotIn('family_id', $familyIds);
            $report->images()->whereIn('family_id', (clone $removedFamilies)->select('family_id'))->update(['family_id' => null]);
            $removedFamilies->delete();

            if ($request->hasFile('photos')) {
                foreach ($request->file('photos') as $photo) {
                    $path = EvidenceImage::store($photo);

                    ReportImage::create([
                        'report_id' => $report->report_id,
                        'image_path' => $path,
                    ]);
                }
            }
        });

        return redirect()
            ->route($report ? 'field-officer.submissions.index' : 'field-officer.dashboard')
            ->with('status', $report ? 'Disaster report updated and submitted for validation.' : 'Disaster report submitted from the web reporting dashboard.');
    }

    public function storeAccident(Request $request): RedirectResponse
    {
        return $this->saveAccident($request);
    }

    public function updateAccident(Request $request, VehicularAccident $accident): RedirectResponse
    {
        $this->authorizeEdit($accident);

        return $this->saveAccident($request, $accident);
    }

    private function saveAccident(Request $request, ?VehicularAccident $accident = null): RedirectResponse
    {
        $vehicleType = $request->input('vehicleType');
        if (is_string($vehicleType)) {
            $request->merge(['vehicleType' => array_map('trim', explode(',', $vehicleType))]);
        }

        $options = $this->accidentOptions($accident);
        $validated = $request->validate([
            'barangay_id' => ['required', 'integer', $this->barangayRule($accident?->location)],
            'purok' => ['nullable', 'string', 'max:150'],
            'roadSegment' => ['nullable', 'string', Rule::in($options['roadSegment'])],
            'accidentType' => ['required', 'string', Rule::in($options['accidentType'])],
            'vehicleType' => ['nullable', 'array', 'list'],
            'vehicleType.*' => ['required', 'string', 'distinct:strict', Rule::in($options['vehicleType'])],
            'personFirstName' => ['nullable', 'string', 'max:75'],
            'personLastName' => ['nullable', 'string', 'max:75'],
            'personName' => ['nullable', 'string', 'max:150'],
            'description' => ['required', 'string'],
            'vehiclesInvolved' => ['nullable', 'integer', 'min:1'],
            'injuredCount' => ['nullable', 'integer', 'min:0'],
            'fatalityCount' => ['nullable', 'integer', 'min:0'],
            'involvedPersons' => ['nullable', 'array'],
            'involvedPersons.*.personId' => ['nullable', 'integer', 'distinct',
                $accident
                    ? Rule::exists('accident_involved_persons', 'person_id')->where('accident_id', $accident->accident_id)
                    : 'prohibited',
            ],
            'involvedPersons.*.firstName' => ['nullable', 'string', 'max:75'],
            'involvedPersons.*.lastName' => ['nullable', 'string', 'max:75'],
            'involvedPersons.*.personName' => ['nullable', 'string', 'max:150'],
            'involvedPersons.*.role' => ['nullable', 'string', 'max:50'],
            'involvedPersons.*.contactNumber' => ['nullable', 'string', 'max:30'],
            'photos' => ['nullable', 'array'],
            'photos.*' => ['file', 'image', 'max:10240'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'incidentDate' => ['required', 'date'],
            'form_context' => ['nullable', 'string'],
        ]);

        $vehicleTypes = $validated['vehicleType'] ?? [];
        $savedVehicleTypes = $this->vehicleTypes($accident?->vehicle_type);
        $vehicleType = count($vehicleTypes) === count($savedVehicleTypes) && array_diff($vehicleTypes, $savedVehicleTypes) === []
            ? $accident?->vehicle_type
            : (implode(', ', $vehicleTypes) ?: null);
        if (mb_strlen($vehicleType ?? '') > 100) {
            throw ValidationException::withMessages(['vehicleType' => 'The selected vehicle types exceed the 100-character limit.']);
        }

        $primaryPerson = $this->normalizedPersonName(
            $validated['personFirstName'] ?? null,
            $validated['personLastName'] ?? null,
            $validated['personName'] ?? null,
        );
        $people = $this->normalizedPersonRows($validated['involvedPersons'] ?? [], $accident !== null);
        if ($primaryPerson['personName'] === '' && $people->isNotEmpty()) {
            $primaryPerson = $people->first();
        }

        DB::transaction(function () use ($request, $validated, $primaryPerson, $people, $vehicleType, $accident): void {
            if ($accident) {
                $accident = VehicularAccident::query()->lockForUpdate()->findOrFail($accident->accident_id);
                $this->authorizeEdit($accident);
            }
            $barangay = Barangay::query()->findOrFail($validated['barangay_id']);
            $coordinates = $this->resolvedLocationCoordinates(
                $validated['latitude'] ?? null,
                $validated['longitude'] ?? null,
            );

            $location = $accident?->location ?? new IncidentLocation;
            $location->fill([
                'barangay_id' => $barangay->barangay_id,
                'latitude' => $coordinates['lat'],
                'longitude' => $coordinates['lng'],
                'road_segment' => $validated['roadSegment'] ?? null,
                'sitio_purok' => $validated['purok'] ?? null,
            ])->save();

            $accident ??= new VehicularAccident([
                'user_id' => Auth::id(),
                'created_at' => now(),
            ]);
            $accident->fill([
                'location_id' => $location->location_id,
                'accident_type' => $validated['accidentType'],
                'vehicle_type' => $vehicleType,
                'involved_person_name' => $primaryPerson['personName'] ?: null,
                'involved_person_first_name' => $primaryPerson['firstName'] ?: null,
                'involved_person_last_name' => $primaryPerson['lastName'] ?: null,
                'description' => $validated['description'],
                'vehicles_involved' => $validated['vehiclesInvolved'] ?? 1,
                'injured_count' => $validated['injuredCount'] ?? 0,
                'fatality_count' => $validated['fatalityCount'] ?? 0,
                'incident_datetime' => $accident->incident_datetime?->toDateString() === $validated['incidentDate']
                    ? $accident->incident_datetime
                    : $validated['incidentDate'].' 00:00:00',
                'status' => 'recorded',
            ])->save();

            $personIds = [];
            foreach ($people as $person) {
                $record = isset($person['personId'])
                    ? $accident->involvedPersons()->findOrFail($person['personId'])
                    : $accident->involvedPersons()->make();
                $record->fill([
                    'person_name' => $person['personName'],
                    'first_name' => $person['firstName'],
                    'last_name' => $person['lastName'],
                    'role' => $person['role'] ?? null,
                    'contact_number' => $person['contactNumber'] ?? null,
                ])->save();
                $personIds[] = $record->person_id;
            }
            $accident->involvedPersons()->whereNotIn('person_id', $personIds)->delete();

            if ($request->hasFile('photos')) {
                foreach ($request->file('photos') as $photo) {
                    $path = EvidenceImage::store($photo);

                    AccidentImage::create([
                        'accident_id' => $accident->accident_id,
                        'image_path' => $path,
                    ]);
                }
            }
        });

        return redirect()
            ->route($accident ? 'field-officer.submissions.accidents' : 'field-officer.dashboard')
            ->with('status', $accident ? 'Accident report updated and submitted for validation.' : 'Vehicular accident report submitted from the web reporting dashboard.');
    }

    private function authorizeEdit(DamageReport|VehicularAccident $incident): void
    {
        abort_unless((int) $incident->user_id === (int) Auth::id() && $this->isEditable($incident), 403);
    }

    private function isEditable(DamageReport|VehicularAccident $incident): bool
    {
        $awaitingValidation = $incident instanceof DamageReport ? 'pending' : 'recorded';

        return $incident->archived_at === null && in_array($incident->status, [$awaitingValidation, 'returned'], true);
    }

    private function barangayRule(?IncidentLocation $location): Exists
    {
        return Rule::exists('barangays', 'barangay_id')->where(
            fn ($query) => $query->where('status', 'active')->when(
                $location?->barangay_id,
                fn ($query, $id) => $query->orWhere('barangay_id', $id),
            )
        );
    }

    private function accidentOptions(?VehicularAccident $accident): array
    {
        $options = self::ACCIDENT_OPTIONS;
        if ($accident) {
            foreach (['roadSegment' => $accident->location?->road_segment, 'accidentType' => $accident->accident_type] as $field => $value) {
                if (filled($value) && ! in_array($value, $options[$field], true)) {
                    $options[$field][] = $value;
                }
            }
            $options['vehicleType'] = array_unique([...$options['vehicleType'], ...$this->vehicleTypes($accident->vehicle_type)]);
        }

        return $options;
    }

    private function vehicleTypes(?string $value): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', $value ?? '')))));
    }

    private function familyPhotoRules(Request $request): array
    {
        $rules = [];
        foreach (array_keys($request->allFiles()) as $key) {
            if (preg_match('/^family_photos_\d+$/D', $key)) {
                $rules[$key] = ['array'];
                $rules[$key.'.*'] = ['file', 'image', 'max:10240'];
            }
        }

        return $rules;
    }

    protected function normalizedFamilyRows(array $families, bool $editing): Collection
    {
        $rows = collect($families)
            ->map(function (array $family): array {
                $firstName = trim((string) ($family['firstName'] ?? ''));
                $lastName = trim((string) ($family['lastName'] ?? ''));
                $fallbackName = trim((string) ($family['familyHeadName'] ?? ''));

                if (($firstName === '' || $lastName === '') && $fallbackName !== '') {
                    [$firstName, $lastName] = $this->splitName($fallbackName);
                }

                return [
                    ...$family,
                    'firstName' => $firstName,
                    'lastName' => $lastName,
                    'familyHeadName' => trim($firstName.' '.$lastName),
                ];
            })
            ->filter(fn (array $family): bool => isset($family['familyId']) || $family['familyHeadName'] !== '');

        if ($rows->isEmpty()) {
            throw ValidationException::withMessages([
                'families' => 'Add at least one affected family with first name and last name.',
            ]);
        }

        $invalidIndex = $rows->search(fn (array $family): bool => $family['familyHeadName'] === ''
            || ((! $editing || ! isset($family['familyId'])) && ($family['firstName'] === '' || $family['lastName'] === '')));

        if ($invalidIndex !== false) {
            throw ValidationException::withMessages([
                "families.{$invalidIndex}.firstName" => 'Enter both first name and last name for each affected family.',
            ]);
        }

        return $rows;
    }

    protected function splitName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];

        if (count($parts) <= 1) {
            return [$parts[0] ?? '', ''];
        }

        $lastName = array_pop($parts);

        return [implode(' ', $parts), $lastName];
    }

    protected function normalizedPersonName(mixed $firstName, mixed $lastName, mixed $fallbackName = null): array
    {
        $firstName = trim((string) $firstName);
        $lastName = trim((string) $lastName);
        $fallbackName = trim((string) $fallbackName);

        if (($firstName === '' || $lastName === '') && $fallbackName !== '') {
            [$firstName, $lastName] = $this->splitName($fallbackName);
        }

        return [
            'firstName' => $firstName,
            'lastName' => $lastName,
            'personName' => trim($firstName.' '.$lastName),
        ];
    }

    protected function normalizedPersonRows(array $people, bool $editing): Collection
    {
        $rows = collect($people)
            ->map(function (array $person): array {
                return [
                    ...$person,
                    ...$this->normalizedPersonName(
                        $person['firstName'] ?? null,
                        $person['lastName'] ?? null,
                        $person['personName'] ?? null,
                    ),
                ];
            })
            ->filter(fn (array $person): bool => isset($person['personId']) || $person['personName'] !== '')
            ->values();

        $invalidIndex = $rows->search(fn (array $person): bool => $person['personName'] === ''
            || (! $editing && ($person['firstName'] === '' || $person['lastName'] === '')));

        if ($invalidIndex !== false) {
            throw ValidationException::withMessages([
                "involvedPersons.{$invalidIndex}.firstName" => 'Enter both first name and last name for each involved person.',
            ]);
        }

        return $rows;
    }

    public function disasterSubmissions(): View
    {
        $submissions = DamageReport::query()
            ->where('user_id', Auth::id())
            ->with('location.barangay')
            ->withCount('affectedFamilyRecords as recorded_families')
            ->withSum('affectedFamilyRecords as household_members', 'household_members')
            ->latest('incident_datetime')->orderByDesc('report_id')
            ->paginate(10)
            ->through(function (DamageReport $report): array {
                $families = (int) ($report->recorded_families ?: $report->affected_families);
                $members = (int) $report->household_members;

                return [
                    'code' => 'REP-'.str_pad((string) $report->report_id, 4, '0', STR_PAD_LEFT),
                    'type' => $report->disaster_type,
                    'barangay' => $report->location?->barangay?->barangay_name ?? 'Unassigned',
                    'status' => ucfirst($report->status),
                    'severity' => $this->reportSeverity($report->damage_severity),
                    'details' => "$families families | $members household members",
                    'coordinates' => $this->coordinateLabel($report->location?->latitude, $report->location?->longitude),
                    'incident_date' => $report->incident_datetime?->format('M d, Y') ?? 'No date',
                    'edit_url' => $this->isEditable($report) ? route('field-officer.reports.edit', $report) : null,
                ];
            });

        return view('validator.submissions', ['submissions' => $submissions, 'showAccidents' => false]);
    }

    public function accidentSubmissions(): View
    {
        $submissions = VehicularAccident::query()
            ->where('user_id', Auth::id())
            ->with('location.barangay')
            ->latest('incident_datetime')->orderByDesc('accident_id')
            ->paginate(10)
            ->through(fn (VehicularAccident $accident): array => [
                'code' => 'ACC-'.str_pad((string) $accident->accident_id, 4, '0', STR_PAD_LEFT),
                'type' => $accident->accident_type,
                'barangay' => $accident->location?->barangay?->barangay_name ?? 'Unassigned',
                'status' => ucfirst($accident->status),
                'severity' => $this->accidentSeverity($accident),
                'details' => ($accident->vehicles_involved ?? 1).' vehicles | '.($accident->injured_count ?? 0).' injured | '.($accident->fatality_count ?? 0).' fatalities',
                'coordinates' => $this->coordinateLabel($accident->location?->latitude, $accident->location?->longitude),
                'incident_date' => $accident->incident_datetime?->format('M d, Y') ?? 'No date',
                'edit_url' => $this->isEditable($accident) ? route('field-officer.accidents.edit', $accident) : null,
            ]);

        return view('validator.submissions', ['submissions' => $submissions, 'showAccidents' => true]);
    }

    protected function mapPoints(Collection $reports, Collection $accidents): array
    {
        $reportPoints = $reports
            ->filter(fn (DamageReport $report) => $this->hasCoordinates($report->location?->latitude, $report->location?->longitude))
            ->map(function (DamageReport $report): array {
                return [
                    'kind' => 'report',
                    'title' => 'REP-'.str_pad((string) $report->report_id, 4, '0', STR_PAD_LEFT),
                    'subtitle' => $report->disaster_type.' | '.($report->location?->barangay?->barangay_name ?? 'Unassigned'),
                    'status' => ucfirst($report->status),
                    'severity' => $this->reportSeverity($report->damage_severity),
                    'lat' => (float) $report->location->latitude,
                    'lng' => (float) $report->location->longitude,
                ];
            });

        $accidentPoints = $accidents
            ->filter(fn (VehicularAccident $accident) => $this->hasCoordinates($accident->location?->latitude, $accident->location?->longitude))
            ->map(function (VehicularAccident $accident): array {
                return [
                    'kind' => 'accident',
                    'title' => 'ACC-'.str_pad((string) $accident->accident_id, 4, '0', STR_PAD_LEFT),
                    'subtitle' => $accident->accident_type.' | '.($accident->location?->barangay?->barangay_name ?? 'Unassigned'),
                    'status' => ucfirst($accident->status),
                    'severity' => $this->accidentSeverity($accident),
                    'lat' => (float) $accident->location->latitude,
                    'lng' => (float) $accident->location->longitude,
                ];
            });

        return $reportPoints
            ->concat($accidentPoints)
            ->sortByDesc(fn (array $point) => $point['kind'] === 'report' ? 1 : 0)
            ->values()
            ->all();
    }

    protected function resolvedLocationCoordinates(mixed $latitude, mixed $longitude, ?Collection $familyRows = null): array
    {
        if ($this->hasCoordinates($latitude, $longitude)) {
            return [
                'lat' => (float) $latitude,
                'lng' => (float) $longitude,
            ];
        }

        foreach ($familyRows ?? collect() as $family) {
            if ($this->hasCoordinates($family['latitude'] ?? null, $family['longitude'] ?? null)) {
                return [
                    'lat' => (float) $family['latitude'],
                    'lng' => (float) $family['longitude'],
                ];
            }
        }

        return ['lat' => 0.0, 'lng' => 0.0];
    }

    protected function hasCoordinates(mixed $latitude, mixed $longitude): bool
    {
        if (! is_numeric($latitude) || ! is_numeric($longitude)) {
            return false;
        }

        return ! ((float) $latitude === 0.0 && (float) $longitude === 0.0);
    }

    protected function coordinateLabel(mixed $latitude, mixed $longitude): string
    {
        if (! $this->hasCoordinates($latitude, $longitude)) {
            return 'No GPS coordinates';
        }

        return $latitude.', '.$longitude;
    }

    protected function reportSeverity(?string $severity): string
    {
        return match ($severity) {
            'severe' => 'High',
            'moderate' => 'Medium',
            default => 'Low',
        };
    }

    protected function accidentSeverity(VehicularAccident $accident): string
    {
        if ($accident->fatality_count > 0 || $accident->injured_count >= 3) {
            return 'High';
        }

        if ($accident->injured_count > 0 || $accident->vehicles_involved > 1) {
            return 'Medium';
        }

        return 'Low';
    }

    protected function mapCenter(): array
    {
        return ['lat' => 6.688099, 'lng' => 125.166607];
    }
}
