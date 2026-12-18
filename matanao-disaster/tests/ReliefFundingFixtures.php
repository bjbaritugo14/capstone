<?php

namespace Tests;

use App\Models\Barangay;
use App\Models\DamageReport;
use App\Models\IncidentLocation;
use App\Models\ReliefFundingBudget;
use App\Models\ReliefFundingReview;
use App\Models\ReportValidation;
use App\Models\ResourceRecommendation;
use App\Models\Role;
use App\Models\User;
use App\Services\ReliefFundingService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

trait ReliefFundingFixtures
{
    private function officer(string $role): User
    {
        return User::create([
            'role_id' => Role::firstOrCreate(['role_name' => $role])->role_id,
            'full_name' => ucfirst($role).' Officer',
            'email' => Str::uuid().'@example.test',
            'password' => Hash::make('test-password'),
            'status' => 'active',
        ]);
    }

    private function budget(array $attributes = []): ReliefFundingBudget
    {
        return ReliefFundingBudget::create($attributes + [
            'name' => 'Local disaster response',
            'funding_period' => 'Current funding cycle',
            'funding_source' => 'Municipal fund',
            'starts_on' => today('Asia/Manila')->subDays(4)->toDateString(),
            'ends_on' => today('Asia/Manila')->addDays(4)->toDateString(),
            'total_centavos' => 1_000_000,
            'reserve_type' => 'fixed',
            'reserve_value' => 100_000,
            'reserve_centavos' => 100_000,
            'prior_committed_centavos' => 0,
            'prior_released_centavos' => 0,
            'weights' => ReliefFundingService::DEFAULT_WEIGHTS,
            'status' => 'active',
        ]);
    }

    private function assessedReport(User $officer, string $priority = 'high', int $families = 10, ?int $verified = 1_300_000, string $status = 'validated'): DamageReport
    {
        $barangay = Barangay::firstOrCreate(['barangay_name' => 'Asbang'], ['municipality' => 'Matanao', 'province' => 'Davao del Sur']);
        $location = IncidentLocation::create(['barangay_id' => $barangay->barangay_id, 'latitude' => 6.7, 'longitude' => 125.2]);
        $report = DamageReport::create([
            'user_id' => $officer->user_id,
            'location_id' => $location->location_id,
            'disaster_type' => 'Flood',
            'damage_severity' => 'moderate',
            'affected_structures' => 2,
            'affected_families' => $families,
            'incident_datetime' => now(),
            'status' => $status,
        ]);
        if ($status === 'validated') {
            ReportValidation::create([
                'report_id' => $report->report_id,
                'validated_by' => $officer->user_id,
                'validation_status' => 'validated',
                'validated_at' => now(),
            ]);
        }
        ResourceRecommendation::create([
            'report_id' => $report->report_id,
            'barangay_id' => $barangay->barangay_id,
            'generated_by' => $officer->user_id,
            'cash_assistance' => '13000.00',
            'food_packs' => 10,
            'medicine_kits' => 2,
            'source' => 'decision_tree',
            'basis' => 'Decision Tree recommendation.',
            'input_snapshot' => ['priority' => $priority, 'damage_severity' => 'moderate', 'ai_refinement' => ['message' => 'AI unavailable. The original decision-tree recommendation was used.']],
            'generated_at' => now(),
        ]);
        if ($verified !== null) {
            ReliefFundingReview::create([
                'report_id' => $report->report_id,
                'verified_cost_centavos' => $verified,
                'cost_basis' => 'Signed cost assessment',
                'reviewed_by' => $officer->user_id,
            ]);
        }

        return $report;
    }
}
