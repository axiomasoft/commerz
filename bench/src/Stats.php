<?php

declare(strict_types=1);

namespace Commerz\Bench;

/**
 * Nearest-rank percentiles, median, coefficient of variation, and stability evaluation.
 */
final class Stats
{
    /**
     * @param  list<float>  $samplesMs
     */
    public static function percentile(array $samplesMs, float $p): float
    {
        if ($samplesMs === []) {
            return 0.0;
        }

        $sorted = $samplesMs;
        sort($sorted, SORT_NUMERIC);
        $index = (int) ceil(($p / 100.0) * count($sorted)) - 1;
        $index = max(0, min(count($sorted) - 1, $index));

        return round($sorted[$index], 3);
    }

    /**
     * @param  list<float>  $samplesMs
     */
    public static function mean(array $samplesMs): float
    {
        if ($samplesMs === []) {
            return 0.0;
        }

        return round(array_sum($samplesMs) / count($samplesMs), 3);
    }

    /**
     * @param  list<float>  $values
     */
    public static function median(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }

        $sorted = $values;
        sort($sorted, SORT_NUMERIC);
        $count = count($sorted);
        $mid = intdiv($count, 2);

        if ($count % 2 === 1) {
            return round($sorted[$mid], 3);
        }

        return round(($sorted[$mid - 1] + $sorted[$mid]) / 2.0, 3);
    }

    /**
     * Coefficient of variation as a percentage (0–100+).
     *
     * @param  list<float>  $values
     */
    public static function cvPercent(array $values): float
    {
        if (count($values) < 2) {
            return 0.0;
        }

        $mean = array_sum($values) / count($values);

        if ($mean <= 0.0) {
            return 0.0;
        }

        $variance = 0.0;

        foreach ($values as $value) {
            $variance += ($value - $mean) ** 2;
        }

        $stddev = sqrt($variance / (count($values) - 1));

        return round(($stddev / $mean) * 100.0, 2);
    }
}
