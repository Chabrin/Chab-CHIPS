<?php

namespace App\Services\Performance;

/**
 * Shares a total (100%) out among criteria in proportion to the weights they already have, so HR can add or switch on a
 * criterion without working out the others by hand. Done in hundredths of a percent with the largest-remainder method, so
 * the results always add up to the total exactly (never 99.99 or 100.01), and no criterion is shrunk to nothing.
 */
class PerformanceWeights
{
    private const SMALLEST = 0.01;

    /**
     * @param  array<int|string, float|int|string>  $weights  current weights by criterion id
     * @return array<int|string, float>  new weights by criterion id, adding up to $total
     */
    public static function share(array $weights, float $total = 100.0): array
    {
        $weights = array_map(fn ($weight) => max(0.0, (float) $weight), $weights);
        if ($weights === []) {
            return [];
        }

        $cents = (int) round($total * 100);
        $floorEach = (int) round(self::SMALLEST * 100);
        if ($cents < $floorEach * count($weights)) {
            // Too little to give every criterion even the smallest weight: share it equally as far as it goes
            $cents = $floorEach * count($weights);
        }

        $sum = array_sum($weights);
        $exact = [];
        foreach ($weights as $id => $weight) {
            $exact[$id] = $sum > 0 ? $weight / $sum * $cents : $cents / count($weights);
        }

        // Whole hundredths first, then the leftover ones go to the largest fractions; nobody drops below the smallest weight
        $given = array_map(fn ($value) => max($floorEach, (int) floor($value)), $exact);
        $left = $cents - array_sum($given);
        $order = array_keys($exact);
        usort($order, fn ($a, $b) => ($exact[$b] - floor($exact[$b])) <=> ($exact[$a] - floor($exact[$a])));

        for ($i = 0; $left > 0; $i++) {
            $given[$order[$i % count($order)]]++;
            $left--;
        }
        // Rounding up the small ones can overshoot: take the excess from the largest, never below the smallest weight
        while ($left < 0) {
            $largest = array_keys($given, max($given), true)[0];
            if ($given[$largest] <= $floorEach) {
                break;
            }
            $given[$largest]--;
            $left++;
        }

        return array_map(fn ($value) => (float) ($value / 100), $given);
    }
}
