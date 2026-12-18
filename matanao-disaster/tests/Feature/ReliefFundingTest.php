<?php

namespace Tests\Feature;

use App\Models\AffectedFamily;
use App\Models\ReliefFundingAllocation;
use App\Models\ReliefFundingBatch;
use App\Models\ReliefFundingBudget;
use App\Services\AuditTrailService;
use App\Services\ReliefFundingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\RefreshDatabase;
use Tests\ReliefFundingFixtures;
use Tests\TestCase;

class ReliefFundingTest extends TestCase
{
    use RefreshDatabase, ReliefFundingFixtures;

    public function test_dswd_budget_validation_and_separately_audited_reserve_adjustment(): void
    {
        $dswd = $this->officer('dswd');
        $input = [
            'name' => 'Funding 1',
            'funding_period' => 'Current period',
            'funding_source' => 'Relief fund',
            'starts_on' => today('Asia/Manila')->toDateString(),
            'ends_on' => today('Asia/Manila')->addDays(3)->toDateString(),
            'status' => 'active',
            'total' => '10000.05',
            'reserve_type' => 'percent',
            'reserve_value' => '10',
            'prior_committed' => '500',
            'prior_released' => '250',
            'weights' => ['high' => 3, 'medium' => 2, 'low' => 1],
        ];
        $this->actingAs($dswd)->get(route('dswd.budget-allocation.index'))->assertOk()->assertSee('Manage budgets');
        $this->get(route('dswd.budget-allocation.budgets.index'))->assertOk()->assertSee('Create funding budget');
        $this->post(route('dswd.budget-allocation.budgets.store'), array_replace($input, ['total' => '-10', 'ends_on' => '2020-01-01']))
            ->assertSessionHasErrors(['total', 'ends_on']);
        $this->post(route('dswd.budget-allocation.budgets.store'), array_replace($input, ['reserve_value' => '100.01']))
            ->assertSessionHasErrors('reserve_value');
        $this->post(route('dswd.budget-allocation.budgets.store'), array_replace($input, ['reserve_type' => 'fixed', 'reserve_value' => '10001']))
            ->assertSessionHasErrors('reserve_value');
        $created = $this->post(route('dswd.budget-allocation.budgets.store'), $input)->assertSessionHasNoErrors();
        $budget = ReliefFundingBudget::sole();
        $created->assertRedirect(route('dswd.budget-allocation.budgets.index', ['budget' => $budget->id]));
        $this->get(route('dswd.budget-allocation.budgets.index', ['budget' => $budget->id]))->assertOk()->assertSee('Adjust protected reserve');
        $this->assertSame(100001, $budget->reserve_centavos);
        $this->assertSame(825004, app(ReliefFundingService::class)->balance($budget)['available']);
        $this->put(route('dswd.budget-allocation.budgets.update', $budget), array_replace($input, ['reserve_value' => '5']))
            ->assertSessionHasErrors('reserve_value');
        $this->put(route('dswd.budget-allocation.budgets.update', $budget), array_replace($input, ['total' => '700', 'reserve_type' => 'fixed', 'reserve_value' => '0', 'change_reason' => 'Verified balances']))
            ->assertSessionHasErrors('reserve_value');
        $this->post(route('dswd.budget-allocation.budgets.reserve', $budget), ['reserve_type' => 'fixed', 'reserve_value' => '500'])
            ->assertSessionHasErrors('change_reason');
        $this->post(route('dswd.budget-allocation.budgets.reserve', $budget), ['reserve_type' => 'fixed', 'reserve_value' => '500', 'change_reason' => 'Adjustment resolution 27'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('audit_logs', ['action' => 'reserve_adjusted', 'target_id' => $budget->id, 'actor_id' => $dswd->user_id]);
        $this->assertSame(50000, $budget->fresh()->reserve_centavos);
        $this->put(route('dswd.budget-allocation.budgets.update', $budget), array_replace($input, ['total' => '700', 'reserve_type' => 'fixed', 'reserve_value' => '500']))
            ->assertSessionHasErrors('total');
    }

    public function test_distribution_includes_all_eligible_priorities_and_preserves_original_need(): void
    {
        Http::fake();
        $dswd = $this->officer('dswd');
        $budget = $this->budget(['weights' => ['high' => 4, 'medium' => 2, 'low' => 1]]);
        $low = $this->assessedReport($dswd, 'low', 10, 400000);
        $high = $this->assessedReport($dswd, 'high', 10, 600000);
        $medium = $this->assessedReport($dswd, 'medium', 10, 300000);
        $missing = $this->assessedReport($dswd, 'high', 100, null);
        $pending = $this->assessedReport($dswd, status: 'pending');
        $duplicate = $this->assessedReport($dswd, 'high', 100);
        $copy = $high->recommendation()->first()->replicate();
        $copy->save();
        $this->actingAs($dswd)->post(route('dswd.budget-allocation.disposition', [$budget, $duplicate->report_id]), [
            'disposition' => 'duplicate', 'canonical_report_id' => $high->report_id, 'disposition_reason' => 'Same assessed households and damage report.',
        ])->assertSessionHasNoErrors();

        $batch = $this->generate($budget);
        $rows = $batch->snapshot['events'];
        $this->assertSame(4, $batch->snapshot['total_events']);
        $this->assertSame(3, $batch->snapshot['eligible_events']);
        $this->assertSame(130, $batch->snapshot['total_families']);
        $this->assertSame(900000, $batch->snapshot['total_proposed']);
        $this->assertSame(400000, $batch->snapshot['shortage']);
        $this->assertSame(514286, $rows[$high->report_id]['proposed']);
        $this->assertSame(257143, $rows[$medium->report_id]['proposed']);
        $this->assertSame(128571, $rows[$low->report_id]['proposed']);
        $this->assertSame(40, $rows[$high->report_id]['score']);
        $this->assertSame($copy->recommendation_id, $rows[$high->report_id]['recommendation_id']);
        $this->assertSame(0, $rows[$duplicate->report_id]['proposed']);
        $this->assertArrayNotHasKey($pending->report_id, $rows);
        $this->assertContains('Verify the estimated assistance cost.', $rows[$missing->report_id]['warnings']);
        $this->assertDatabaseCount('relief_funding_allocations', 0);

        $this->get(route('dswd.budget-allocation.index', ['budget' => $budget->id, 'preview' => $batch->id]))
            ->assertOk()->assertSee('Approve Budget Distribution')->assertSee('Proposed allocation by barangay')
            ->assertSee('The original decision-tree recommendation was used')->assertSee('₱9,000.00')->assertSee('57.14%');
        $this->get(route('dswd.budget-allocation.show', [$budget, $high->report_id]))
            ->assertOk()->assertSee('Review')->assertSee('Decision Tree recommendation.');
        Http::assertNothingSent();

        $this->post(route('dswd.budget-allocation.approve', $batch))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('relief_funding_allocations', 3);
        $this->assertDatabaseCount('relief_funding_transactions', 3);
        $this->assertDatabaseHas('relief_funding_allocations', [
            'report_id' => $high->report_id, 'verified_cost_centavos' => 600000, 'unmet_need_centavos' => 85714, 'status' => 'approved',
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'distribution_approved', 'target_id' => $batch->id]);
        $this->post(route('dswd.budget-allocation.approve', $batch))->assertSessionHasErrors('distribution');

        $new = $this->assessedReport($dswd, 'high', verified: 100000);
        $empty = $this->generate($budget);
        $this->assertSame(0, $empty->snapshot['total_proposed']);
        $this->assertContains('Available funding leaves outstanding verified need.', $empty->snapshot['events'][$new->report_id]['warnings']);
        $this->post(route('dswd.budget-allocation.approve', $empty))->assertSessionHasErrors('distribution');
        $this->assertDatabaseCount('relief_funding_allocations', 3);
        $this->get(route('dswd.budget-allocation.export', $budget))->assertOk()->assertDownload('relief-funding-'.$budget->id.'.csv');
    }

    public function test_review_adjustment_and_deferral_require_reason_and_approval_revalidates(): void
    {
        $dswd = $this->officer('dswd');
        $budget = $this->budget();
        $one = $this->assessedReport($dswd, 'low', verified: 200000);
        $two = $this->assessedReport($dswd, 'low');
        $other = $this->assessedReport($dswd, 'low');
        $this->actingAs($dswd);
        $review = route('dswd.budget-allocation.review', [$budget, $one->report_id]);
        $this->put($review, ['verified_cost' => '-1', 'priority' => 'high'])->assertSessionHasErrors('verified_cost');
        $this->put($review, ['verified_cost' => '2000', 'cost_basis' => 'Signed assessment', 'priority' => 'high'])->assertSessionHasErrors('override_reason');
        $this->put($review, ['verified_cost' => '2000', 'cost_basis' => 'Signed assessment', 'priority' => 'high', 'override_reason' => 'Site reassessment'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('relief_funding_reviews', ['report_id' => $one->report_id, 'priority' => 'high', 'override_reason' => 'Site reassessment']);
        $this->post(route('dswd.budget-allocation.disposition', [$budget, $other->report_id]), [
            'disposition' => 'defer', 'disposition_reason' => 'Needs a second assessment',
        ])->assertSessionHasNoErrors();

        $batch = $this->generate($budget);
        $this->assertSame(200000, $batch->snapshot['events'][$one->report_id]['proposed']);
        $this->assertSame(700000, $batch->snapshot['events'][$two->report_id]['proposed']);
        $this->assertSame(0, $batch->snapshot['events'][$other->report_id]['proposed']);
        $generate = route('dswd.budget-allocation.generate', $budget);
        $adjustment = ['previous' => $batch->id, 'report_id' => $one->report_id, 'adjustment' => 'set'];
        $this->post($generate, $adjustment + ['amount' => '1000'])->assertSessionHasErrors('reason');
        $this->post($generate, $adjustment + ['amount' => '2000.01', 'reason' => 'Override'])->assertSessionHasErrors('allocation');
        $this->post($generate, $adjustment + ['amount' => '1000', 'reason' => 'Other goods approved separately'])->assertSessionHasNoErrors();
        $adjusted = ReliefFundingBatch::latest('id')->firstOrFail();
        $this->assertSame('cancelled', $batch->fresh()->status);
        $this->assertSame(100000, $adjusted->snapshot['events'][$one->report_id]['proposed']);
        $this->assertSame(800000, $adjusted->snapshot['events'][$two->report_id]['proposed']);
        $this->assertSame('low', $adjusted->snapshot['events'][$one->report_id]['original_reviewed']['priority']);

        $two->update(['status' => 'returned']);
        $this->post(route('dswd.budget-allocation.approve', $adjusted))->assertSessionHasErrors('distribution');
        $this->assertDatabaseCount('relief_funding_allocations', 0);
    }

    public function test_release_moves_committed_funds_and_cancellation_restores_balance(): void
    {
        $officer = $this->officer('dswd');
        $this->actingAs($officer);
        $budget = $this->budget(['prior_committed_centavos' => 10000, 'prior_released_centavos' => 5000]);
        $this->assessedReport($officer, verified: 200000);
        $this->assessedReport($officer, verified: 300000);
        $batch = $this->generate($budget);
        $this->assertSame(385000, $batch->snapshot['remaining']);
        $this->post(route('dswd.budget-allocation.approve', $batch))->assertSessionHasNoErrors();
        [$first, $second] = ReliefFundingAllocation::orderBy('id')->get()->all();
        $funding = app(ReliefFundingService::class);
        $this->assertSame(385000, $funding->balance($budget)['available']);
        $this->post(route('dswd.budget-allocation.release', $first), ['reference' => 'Voucher 23'])->assertSessionHasNoErrors();
        $this->assertSame(385000, $funding->balance($budget)['available']);
        $this->assertSame(205000, $funding->balance($budget)['released']);
        $this->assertSame(310000, $funding->balance($budget)['committed']);
        $this->post(route('dswd.budget-allocation.release', $first), ['reference' => 'Repeat'])->assertSessionHasErrors('allocation');
        $this->post(route('dswd.budget-allocation.cancel', $first), ['reference' => 'Too late'])->assertSessionHasErrors('allocation');
        $this->post(route('dswd.budget-allocation.cancel', $second), ['reference' => 'Request withdrawn'])->assertSessionHasNoErrors();
        $this->assertSame(685000, $funding->balance($budget)['available']);
        $this->assertNull($second->fresh()->active_report_id);
        $this->assertSame(4, DB::table('relief_funding_transactions')->count());
    }

    public function test_duplicate_households_are_counted_once_and_matching_reports_are_flagged_for_review(): void
    {
        $officer = $this->officer('dswd');
        $this->actingAs($officer);
        $budget = $this->budget();
        $one = $this->assessedReport($officer);
        $two = $this->assessedReport($officer);
        foreach ([$one, $one, $two] as $report) {
            AffectedFamily::create([
                'report_id' => $report->report_id,
                'family_head_name' => 'Test Household',
                'contact_number' => '09990000001',
                'household_members' => 4,
                'created_at' => now(),
            ]);
        }

        $preview = $this->generate($budget);
        $this->assertSame(0, $preview->snapshot['total_proposed']);
        $this->assertStringContainsString('Possible duplicate assistance', implode(' ', $preview->snapshot['events'][$one->report_id]['warnings']));
        $this->assertSame(1, $preview->snapshot['events'][$one->report_id]['families']);
        $this->post(route('dswd.budget-allocation.disposition', [$budget, $two->report_id]), [
            'disposition' => 'duplicate', 'canonical_report_id' => $one->report_id, 'disposition_reason' => 'Duplicate submission confirmed.',
        ])->assertSessionHasNoErrors();
        $resolved = $this->generate($budget);
        $this->assertSame(1, $resolved->snapshot['total_events']);
        $this->assertSame(1, $resolved->snapshot['total_families']);
        $this->assertSame(900000, $resolved->snapshot['events'][$one->report_id]['proposed']);
        $this->assertSame(0, $resolved->snapshot['events'][$two->report_id]['proposed']);
        $this->assertDatabaseCount('affected_families', 3);
    }

    public function test_role_permissions_and_inactive_period_are_enforced(): void
    {
        $budget = $this->budget();
        $dswd = $this->officer('dswd');
        $report = $this->assessedReport($dswd);
        $dashboard = route('dswd.budget-allocation.index');
        $generate = route('dswd.budget-allocation.generate', $budget);
        $this->get($dashboard)->assertRedirect(route('login'));
        $this->actingAs($this->officer('field_officer'))->get($dashboard)->assertForbidden();
        $this->post($generate)->assertForbidden();
        $this->actingAs($this->officer('mdrrmo'))->get($dashboard)->assertOk()->assertSee('Funding Status')->assertDontSee('Available balance');
        $this->get(route('dswd.budget-allocation.show', [$budget, $report->report_id]))->assertForbidden();
        $this->post($generate)->assertForbidden();
        $this->actingAs($this->officer('admin'))->get($dashboard)->assertOk()->assertSee('Available balance')
            ->assertDontSee('Generate Budget Distribution')->assertDontSee('Manage budgets');
        $this->post($generate)->assertForbidden();
        foreach (['admin', 'super_admin', 'mdrrmo', 'field_officer', 'validator'] as $role) {
            $this->actingAs($this->officer($role))->get(route('dswd.budget-allocation.budgets.index'))->assertForbidden();
            $this->post(route('dswd.budget-allocation.budgets.store'))->assertForbidden();
            $this->put(route('dswd.budget-allocation.budgets.update', $budget))->assertForbidden();
            $this->post(route('dswd.budget-allocation.budgets.reserve', $budget))->assertForbidden();
        }
        $this->actingAs($dswd)->get($dashboard)->assertOk()->assertSee('Manage budgets');
        $batch = $this->generate($budget);
        $budget->update(['status' => 'closed']);
        $this->post($generate)->assertSessionHasErrors('distribution');
        $this->post(route('dswd.budget-allocation.approve', $batch))->assertSessionHasErrors('distribution');
    }

    public function test_approval_rolls_back_allocations_and_transactions_if_auditing_fails(): void
    {
        $officer = $this->officer('dswd');
        $this->actingAs($officer);
        $budget = $this->budget();
        $this->assessedReport($officer);
        $batch = $this->generate($budget);
        $this->mock(AuditTrailService::class)->shouldReceive('log')->once()->andThrow(new RuntimeException('Test audit failure'));
        $this->withoutExceptionHandling();

        try {
            $this->post(route('dswd.budget-allocation.approve', $batch));
            $this->fail('Approval should fail when its audit record cannot be written.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Test audit failure', $exception->getMessage());
        }
        $this->assertDatabaseCount('relief_funding_allocations', 0);
        $this->assertDatabaseCount('relief_funding_transactions', 0);
        $this->assertSame('recommended', $batch->fresh()->status);
        $this->assertSame(900000, app(ReliefFundingService::class)->balance($budget)['available']);
    }

    private function generate(ReliefFundingBudget $budget): ReliefFundingBatch
    {
        $this->post(route('dswd.budget-allocation.generate', $budget))->assertSessionHasNoErrors();

        return ReliefFundingBatch::latest('id')->firstOrFail();
    }
}
