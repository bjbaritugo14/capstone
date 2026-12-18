<?php

namespace Tests\Unit;

use App\Services\ProportionalBudgetAllocator;
use PHPUnit\Framework\TestCase;

class ProportionalBudgetAllocatorTest extends TestCase
{
    public function test_every_positive_priority_is_weighted_by_affected_families(): void
    {
        $events = [
            12 => ['score' => 3 * 100, 'outstanding' => 90000],
            6 => ['score' => 2 * 50, 'outstanding' => 90000],
            1 => ['score' => 1 * 100, 'outstanding' => 90000],
        ];

        $this->assertSame([12 => 54000, 6 => 18000, 1 => 18000], (new ProportionalBudgetAllocator)->allocate(90000, $events));
    }

    public function test_excess_is_redistributed_across_multiple_cost_cap_rounds(): void
    {
        $events = [
            1 => ['score' => 6, 'outstanding' => 100],
            2 => ['score' => 4, 'outstanding' => 500],
            3 => ['score' => 2, 'outstanding' => 2000],
        ];

        $allocator = new ProportionalBudgetAllocator;
        $this->assertSame([1 => 100, 2 => 500, 3 => 400], $allocator->allocate(1000, $events));
        $this->assertSame([1 => 100, 2 => 500, 3 => 2000], $allocator->allocate(3000, $events));
        $this->assertSame([1 => 0, 2 => 0, 3 => 0], $allocator->allocate(0, $events));
    }

    public function test_rounding_uses_largest_remainders_with_stable_id_as_a_tie_breaker(): void
    {
        $events = [
            30 => ['score' => 1, 'outstanding' => 10],
            20 => ['score' => 1, 'outstanding' => 10],
            10 => ['score' => 2, 'outstanding' => 10],
        ];

        $allocator = new ProportionalBudgetAllocator;
        $this->assertSame([30 => 1, 20 => 1, 10 => 1], $allocator->allocate(3, $events));
        $this->assertSame([30 => 0, 20 => 1, 10 => 1], $allocator->allocate(2, $events));
        $this->assertSame([30 => 0, 20 => 0, 10 => 1], $allocator->allocate(1, $events));
    }

    public function test_large_quota_products_stay_exact_and_ineligible_cases_receive_nothing(): void
    {
        $events = [
            7 => ['score' => 4_000_000_000, 'outstanding' => 99_999_999_999_999],
            2 => ['score' => 4_000_000_000, 'outstanding' => 99_999_999_999_999],
            5 => ['score' => 0, 'outstanding' => 100],
            8 => ['score' => 10, 'outstanding' => 0],
        ];

        $this->assertSame(
            [7 => 49_999_999_999_999, 2 => 50_000_000_000_000, 5 => 0, 8 => 0],
            (new ProportionalBudgetAllocator)->allocate(99_999_999_999_999, $events),
        );
    }
}
