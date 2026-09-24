<?php

namespace DDI\Tests\Support;

use DDI\TimeSeries;

/**
 * Builders for test fixtures long enough to satisfy the trailing-window
 * comparisons the indicators use.
 */
class Series
{
    /**
     * A series growing at a constant annual rate.
     *
     * Because every term scales by the same factor, the ratio of the trailing
     * window's average to the prior window's is exactly 1 + rate — so
     * smoothedYoyPercent() returns $annualPct on the nose.
     */
    public static function growing(
        float $start,
        float $annualPct,
        int $count,
        string $frequency = 'quarterly',
        string $from = '2019-01-01',
    ): TimeSeries {
        $perPeriod = $frequency === 'monthly' ? 1 : 3;
        $steps = $frequency === 'monthly' ? 12 : 4;
        $ratio = ($annualPct / 100 + 1) ** (1 / $steps);

        $points = [];
        for ($i = 0; $i < $count; $i++) {
            $date = date('Y-m-01', strtotime($from . ' +' . ($i * $perPeriod) . ' months'));
            $points[$date] = $start * ($ratio ** $i);
        }

        return new TimeSeries($points);
    }

    /**
     * A series moving by a fixed amount each period.
     *
     * The trailing-window difference is exactly $perPeriod * $window, which is
     * what smoothedYoyDelta() reports.
     */
    public static function drifting(
        float $start,
        float $perPeriod,
        int $count,
        string $frequency = 'quarterly',
        string $from = '2019-01-01',
    ): TimeSeries {
        $monthsPerStep = $frequency === 'monthly' ? 1 : 3;

        $points = [];
        for ($i = 0; $i < $count; $i++) {
            $date = date('Y-m-01', strtotime($from . ' +' . ($i * $monthsPerStep) . ' months'));
            $points[$date] = $start + ($perPeriod * $i);
        }

        return new TimeSeries($points);
    }

    public static function flat(float $value, int $count, string $frequency = 'quarterly', string $from = '2019-01-01'): TimeSeries
    {
        return self::drifting($value, 0.0, $count, $frequency, $from);
    }
}
