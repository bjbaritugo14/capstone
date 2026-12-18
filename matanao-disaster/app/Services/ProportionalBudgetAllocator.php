<?php

namespace App\Services;

use Brick\Math\BigInteger;

class ProportionalBudgetAllocator
{
    /**
     * @param  array<int, array{score: int, outstanding: int}>  $events
     * @return array<int, int> Allocations keyed by report ID, in centavos.
     */
    public function allocate(int $available, array $events): array
    {
        $allocations = array_fill_keys(array_keys($events), 0);
        $remaining = array_filter($events, fn (array $event): bool => $event['score'] > 0 && $event['outstanding'] > 0);

        while ($available > 0 && $remaining !== []) {
            $totalScore = array_sum(array_column($remaining, 'score'));
            $floors = [];
            $remainders = [];
            $capped = [];

            foreach ($remaining as $id => $event) {
                [$whole, $fraction] = BigInteger::of($available)
                    ->multipliedBy($event['score'])
                    ->quotientAndRemainder($totalScore);
                $floors[$id] = $whole->toInt();
                $remainders[$id] = $fraction->toInt();

                if ($floors[$id] >= $event['outstanding']) {
                    $capped[$id] = $event['outstanding'];
                }
            }

            // Fix capped shares first so all other quotas use the same redistributed pool.
            if ($capped !== []) {
                $available -= array_sum($capped);
                $allocations = array_replace($allocations, $capped);
                $remaining = array_diff_key($remaining, $capped);

                continue;
            }

            $leftover = $available - array_sum($floors);
            $order = array_keys($remainders);
            usort($order, fn (int $a, int $b): int => ($remainders[$b] <=> $remainders[$a]) ?: ($a <=> $b));

            foreach (array_slice($order, 0, $leftover) as $id) {
                $floors[$id]++;
            }

            return array_replace($allocations, $floors);
        }

        return $allocations;
    }
}
