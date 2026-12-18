<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\DamageReport;
use App\Models\IncidentLocation;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicularAccident;
use Tests\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class FieldOfficerDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_field_officer_is_redirected_to_the_reporting_dashboard_after_login(): void
    {
        $fieldOfficer = $this->createUserForRole('field_officer', 'field@example.com', 'Field Officer');

        $response = $this->post(route('login.store'), [
            'email' => $fieldOfficer->email,
            'password' => 'password',
        ]);

        $response->assertRedirect(route('field-officer.dashboard'));
    }

    public function test_validator_is_redirected_to_the_validation_queue_after_login(): void
    {
        $validator = $this->createUserForRole('validator', 'validator@example.com', 'Validation Officer');

        $response = $this->post(route('login.store'), [
            'email' => $validator->email,
            'password' => 'password',
        ]);

        $response->assertRedirect(route('validation.index'));
    }

    public function test_field_officer_can_submit_a_disaster_report_from_the_web_dashboard(): void
    {
        $barangay = Barangay::create([
            'barangay_name' => 'Asbang',
            'municipality' => 'Matanao',
            'province' => 'Davao del Sur',
            'status' => 'active',
        ]);
        $fieldOfficer = $this->createUserForRole('field_officer', 'field@example.com', 'Field Officer');

        $response = $this
            ->actingAs($fieldOfficer)
            ->withSession(['role' => 'field_officer'])
            ->post(route('field-officer.reports.store'), [
                'barangay_id' => $barangay->barangay_id,
                'purok' => 'Purok 1',
                'description' => 'Floodwater entered several homes.',
                'disasterType' => 'Flood',
                'severity' => 'moderate',
                'affectedStructures' => 5,
                'reportDate' => '2026-07-08',
                'latitude' => '6.688099',
                'longitude' => '125.166607',
                'families' => [
                    [
                        'firstName' => 'Juan',
                        'lastName' => 'Dela Cruz',
                        'householdMembers' => 4,
                        'contactNumber' => '09123456789',
                        'evacuationStatus' => 'Evacuated',
                        'description' => 'Roof damage and standing water.',
                        'severity' => 'moderate',
                        'latitude' => '6.688199',
                        'longitude' => '125.166707',
                    ],
                ],
            ]);

        $response
            ->assertRedirect(route('field-officer.dashboard'))
            ->assertSessionHas('status');

        $this->assertDatabaseHas('disaster_reports', [
            'user_id' => $fieldOfficer->user_id,
            'disaster_type' => 'Flood',
            'damage_severity' => 'moderate',
            'affected_families' => 1,
            'affected_structures' => 5,
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('affected_families', [
            'family_head_name' => 'Juan Dela Cruz',
            'household_members' => 4,
        ]);
    }

    public function test_validator_cannot_submit_through_the_field_officer_route(): void
    {
        $validator = $this->createUserForRole('validator', 'validator@example.com', 'Validation Officer');

        $this
            ->actingAs($validator)
            ->withSession(['role' => 'validator'])
            ->post(route('field-officer.reports.store'))
            ->assertForbidden();
    }

    public function test_field_officer_can_submit_an_accident_report_with_split_names(): void
    {
        $barangay = Barangay::create([
            'barangay_name' => 'Asbang',
            'municipality' => 'Matanao',
            'province' => 'Davao del Sur',
            'status' => 'active',
        ]);
        $fieldOfficer = $this->createUserForRole('field_officer', 'field-accident@example.com', 'Field Officer');

        $response = $this
            ->actingAs($fieldOfficer)
            ->withSession(['role' => 'field_officer'])
            ->post(route('field-officer.accidents.store'), [
                'barangay_id' => $barangay->barangay_id,
                'purok' => 'Purok 1',
                'roadSegment' => 'National Highway',
                'accidentType' => 'Collision',
                'vehicleType' => ['Motorcycle', 'Truck'],
                'description' => 'A motorcycle and a truck collided.',
                'vehiclesInvolved' => 2,
                'injuredCount' => 1,
                'fatalityCount' => 0,
                'incidentDate' => '2026-07-08',
                'latitude' => '6.688099',
                'longitude' => '125.166607',
                'involvedPersons' => [
                    [
                        'firstName' => 'Juan',
                        'lastName' => 'Dela Cruz',
                        'role' => 'Driver',
                        'contactNumber' => '09123456789',
                    ],
                ],
            ]);

        $response
            ->assertRedirect(route('field-officer.dashboard'))
            ->assertSessionHas('status');

        $this->assertDatabaseHas('vehicular_accidents', [
            'user_id' => $fieldOfficer->user_id,
            'accident_type' => 'Collision',
            'vehicle_type' => 'Motorcycle, Truck',
            'involved_person_name' => 'Juan Dela Cruz',
            'involved_person_first_name' => 'Juan',
            'involved_person_last_name' => 'Dela Cruz',
            'status' => 'recorded',
        ]);
        $this->assertDatabaseHas('incident_locations', ['road_segment' => 'National Highway']);
        $this->assertDatabaseHas('accident_involved_persons', [
            'person_name' => 'Juan Dela Cruz',
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
        ]);
    }

    public function test_accident_choices_are_validated_and_kept_after_submission_errors(): void
    {
        $barangay = Barangay::create([
            'barangay_name' => 'Asbang',
            'municipality' => 'Matanao',
            'province' => 'Davao del Sur',
            'status' => 'active',
        ]);
        $this->actingAs($this->createUserForRole('field_officer', 'field-choices@example.com', 'Field Officer'));
        $dashboard = route('field-officer.dashboard');
        $store = route('field-officer.accidents.store');
        $details = ['barangay_id' => $barangay->barangay_id, 'incidentDate' => '2026-07-08', 'form_context' => 'accident'];

        $this->from($dashboard)->post($store, $details + [
            'roadSegment' => 'Bridge',
            'accidentType' => 'Hit and Run',
            'vehicleType' => ['Motorcycle', 'Pickup Truck'],
        ])->assertRedirect($dashboard)->assertSessionHasErrors('description');

        $this->get($dashboard)->assertOk()
            ->assertSee('<select id="road-segment" name="roadSegment">', false)
            ->assertSee('value="Bridge" selected', false)
            ->assertSee('<select id="accident-type" name="accidentType" required>', false)
            ->assertSee('value="Hit and Run" selected', false)
            ->assertSee('type="checkbox" name="vehicleType[]" value="Motorcycle" checked', false)
            ->assertSee('type="checkbox" name="vehicleType[]" value="Pickup Truck" checked', false);

        $this->from($dashboard)->post($store, $details + [
            'roadSegment' => 'Unknown road',
            'accidentType' => 'Unknown accident type',
            'vehicleType' => ['Unknown vehicle type'],
            'description' => 'Field notes for the accident.',
        ])->assertSessionHasErrors(['roadSegment', 'accidentType', 'vehicleType.0']);
        $this->assertDatabaseCount('vehicular_accidents', 0);
    }

    public function test_my_submissions_lists_only_the_field_officers_records_by_report_type(): void
    {
        $officer = $this->createUserForRole('field_officer', 'submissions@example.com', 'Field Officer');
        $other = $this->createUserForRole('field_officer', 'other-submissions@example.com', 'Other Field Officer');
        $location = $this->createIncidentLocation();
        $report = DamageReport::create([
            'user_id' => $officer->user_id,
            'location_id' => $location->location_id,
            'disaster_type' => 'Flood submission',
            'damage_severity' => 'moderate',
            'incident_datetime' => now(),
            'status' => 'pending',
        ]);
        $accident = VehicularAccident::create([
            'user_id' => $officer->user_id,
            'location_id' => $location->location_id,
            'accident_type' => 'Collision submission',
            'incident_datetime' => now(),
            'status' => 'recorded',
        ]);
        $report->replicate()->fill(['user_id' => $other->user_id, 'disaster_type' => 'Other officer disaster'])->save();
        $accident->replicate()->fill(['user_id' => $other->user_id, 'accident_type' => 'Other officer accident'])->save();

        $disasters = route('field-officer.submissions.index');
        $accidents = route('field-officer.submissions.accidents');
        $this->actingAs($officer)->get(route('field-officer.dashboard'))->assertOk()
            ->assertSee($disasters)->assertDontSee('id="submissions"', false)->assertDontSee('id="submissions-table"', false);
        $this->get($disasters)->assertOk()
            ->assertSee('Flood submission')->assertSee(route('field-officer.reports.edit', $report))
            ->assertDontSee('Collision submission')->assertDontSee('Other officer disaster');
        $this->get($accidents)->assertOk()
            ->assertSee('Collision submission')->assertSee(route('field-officer.accidents.edit', $accident))
            ->assertDontSee('Flood submission')->assertDontSee('Other officer accident');

        $validator = $this->createUserForRole('validator', 'validator-submissions@example.com', 'Validator');
        $this->actingAs($validator)->get($disasters)->assertForbidden();
        $this->get($accidents)->assertForbidden();
    }

    public function test_field_officer_can_edit_a_returned_disaster_report_and_keep_its_evidence(): void
    {
        $officer = $this->createUserForRole('field_officer', 'field-edit-report@example.com', 'Field Officer');
        $location = $this->createIncidentLocation();
        $report = DamageReport::create([
            'user_id' => $officer->user_id,
            'location_id' => $location->location_id,
            'disaster_type' => 'Flood',
            'damage_severity' => 'moderate',
            'description' => 'Original situation report.',
            'affected_families' => 2,
            'incident_datetime' => '2026-07-08 14:30:00',
            'status' => 'returned',
        ]);
        $family = $report->affectedFamilyRecords()->create(['family_head_name' => 'Ana Cruz', 'household_members' => 3]);
        $removed = $report->affectedFamilyRecords()->create(['family_head_name' => 'Ben Santos', 'household_members' => 2]);
        $photo = $report->images()->create(['family_id' => $family->family_id, 'image_path' => 'evidence/photoA.jpg']);
        $removedFamilyPhoto = $report->images()->create(['family_id' => $removed->family_id, 'image_path' => 'evidence/photoB.jpg']);
        $validator = $this->createUserForRole('validator', 'validator-edit@example.com', 'Validator');
        $report->validations()->create([
            'validated_by' => $validator->user_id,
            'validation_status' => 'returned',
            'remarks' => 'Confirm the household count.',
            'validated_at' => now(),
        ]);

        $edit = route('field-officer.reports.edit', $report);
        $this->actingAs($officer)->get(route('field-officer.submissions.index'))->assertOk()->assertSee($edit);
        $this->get($edit)->assertOk()->assertSee('Edit Disaster Report')
            ->assertSee('Original situation report.')->assertSee('Ana Cruz')
            ->assertSee('Confirm the household count.')->assertSee('Existing photos');

        $this->from($edit)->put(route('field-officer.reports.update', $report), [
            'barangay_id' => $location->barangay_id,
            'purok' => 'Purok 3',
            'disasterType' => 'Flood',
            'description' => 'Household count corrected.',
            'severity' => 'moderate',
            'reportDate' => '2026-07-08',
            'families' => [
                ['familyId' => $family->family_id, 'firstName' => 'Ana', 'lastName' => 'Cruz', 'householdMembers' => 4],
            ],
        ])->assertRedirect(route('field-officer.submissions.index'))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('disaster_reports', 1);
        $this->assertDatabaseCount('incident_locations', 1);
        $this->assertSame('pending', $report->fresh()->status);
        $this->assertSame(1, (int) $report->fresh()->affected_families);
        $this->assertSame('2026-07-08 14:30:00', $report->fresh()->incident_datetime->toDateTimeString());
        $this->assertSame(4, (int) $family->fresh()->household_members);
        $this->assertNull($removed->fresh());
        $this->assertSame($family->family_id, $photo->fresh()->family_id);
        $this->assertNull($removedFamilyPhoto->fresh()->family_id);
        $this->assertDatabaseCount('report_images', 2);
    }

    public function test_field_officer_can_revise_accident_choices_and_involved_people(): void
    {
        $officer = $this->createUserForRole('field_officer', 'field-edit-accident@example.com', 'Field Officer');
        $location = $this->createIncidentLocation('Farm-to-Market Road');
        $accident = VehicularAccident::create([
            'user_id' => $officer->user_id,
            'location_id' => $location->location_id,
            'accident_type' => 'Collision',
            'vehicle_type' => 'Motorcycle, Truck',
            'description' => 'Original accident report.',
            'incident_datetime' => '2026-07-08 00:00:00',
            'status' => 'returned',
        ]);
        $person = $accident->involvedPersons()->create(['person_name' => 'Juan Cruz', 'first_name' => 'Juan', 'last_name' => 'Cruz', 'role' => 'Driver']);
        $accident->images()->create(['image_path' => 'evidence/scene.jpg']);
        $edit = route('field-officer.accidents.edit', $accident);
        $update = route('field-officer.accidents.update', $accident);

        $this->actingAs($officer)->get(route('field-officer.submissions.accidents'))->assertOk()->assertSee($edit);
        $this->get($edit)->assertOk()->assertSee('Edit Accident Report')
            ->assertSee('value="Farm-to-Market Road" selected', false)
            ->assertSee('value="Collision" selected', false)
            ->assertSee('value="Motorcycle" checked', false)->assertSee('value="Truck" checked', false);

        $this->from($edit)->put($update, [
            'barangay_id' => $location->barangay_id,
            'incidentDate' => '2026-07-08',
            'roadSegment' => 'Farm-to-Market Road',
            'accidentType' => 'Hit and Run',
            'vehicleType' => ['Pickup Truck', 'Jeepney'],
            'vehiclesInvolved' => 2,
            'description' => 'Accident details corrected.',
            'involvedPersons' => [
                ['personId' => $person->person_id, 'firstName' => 'Juan', 'lastName' => 'Cruz', 'role' => 'Passenger'],
            ],
        ])->assertRedirect(route('field-officer.submissions.accidents'))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('vehicular_accidents', 1);
        $this->assertDatabaseCount('accident_images', 1);
        $this->assertSame('recorded', $accident->fresh()->status);
        $this->assertSame('Pickup Truck, Jeepney', $accident->fresh()->vehicle_type);
        $this->assertSame('Passenger', $person->fresh()->role);
    }

    public function test_edit_access_requires_ownership_and_an_unvalidated_active_report(): void
    {
        $officer = $this->createUserForRole('field_officer', 'field-owner@example.com', 'Field Officer');
        $other = $this->createUserForRole('field_officer', 'field-other@example.com', 'Other Officer');
        $accident = VehicularAccident::create([
            'user_id' => $officer->user_id,
            'location_id' => $this->createIncidentLocation()->location_id,
            'accident_type' => 'Collision',
            'incident_datetime' => now(),
            'status' => 'recorded',
        ]);
        $edit = route('field-officer.accidents.edit', $accident);
        $update = route('field-officer.accidents.update', $accident);
        $this->actingAs($other)->get($edit)->assertForbidden();
        $this->put($update)->assertForbidden();

        $this->actingAs($officer)->get($edit)->assertOk();
        $accident->update(['status' => 'validated']);
        $this->get(route('field-officer.submissions.accidents'))->assertOk()->assertDontSee($edit);
        $this->get($edit)->assertForbidden();
        $this->put($update)->assertForbidden();

        $accident->forceFill(['status' => 'returned', 'archived_at' => now()])->save();
        $this->get($edit)->assertForbidden();
        $this->put($update)->assertForbidden();
    }

    private function createIncidentLocation(string $roadSegment = 'National Highway'): IncidentLocation
    {
        $barangay = Barangay::create([
            'barangay_name' => 'Asbang',
            'municipality' => 'Matanao',
            'province' => 'Davao del Sur',
            'status' => 'active',
        ]);

        return IncidentLocation::create([
            'barangay_id' => $barangay->barangay_id,
            'latitude' => 6.688099,
            'longitude' => 125.166607,
            'road_segment' => $roadSegment,
        ]);
    }

    private function createUserForRole(string $roleName, string $email, string $fullName): User
    {
        $role = Role::firstOrCreate(['role_name' => $roleName]);

        return User::create([
            'role_id' => $role->role_id,
            'full_name' => $fullName,
            'email' => $email,
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
    }
}
