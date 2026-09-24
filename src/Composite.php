<?php

namespace DDI;

class Composite
{
    /**
     * An indicator counts as fully "active" at this signal, and not at all
     * below the floor. Partial credit in between keeps a single indicator
     * drifting across 0.3 from switching the whole multiplier on at once.
     */
    private const ACTIVE_FLOOR = 0.2;
    private const ACTIVE_CEILING = 0.4;

    /** Breadth beyond this many active indicators starts earning the bonus. */
    private const CONVERGENCE_THRESHOLD = 3.0;
    private const BONUS_PER_INDICATOR = 0.05;
    private const MAX_MULTIPLIER = 1.15;

    /**
     * @param array<array{name: string, weight: float, result: IndicatorResult}> $indicators
     * @return array{score: float, interpretation: string, activeCount: int, breadth: float, convergenceMultiplier: float}
     */
    public function compute(array $indicators): array
    {
        $score = 0;
        $totalWeight = 0;
        $activeCount = 0;
        $breadth = 0.0;

        foreach ($indicators as $ind) {
            $signal = $ind['result']->signal;
            $score += $signal * $ind['weight'];
            $totalWeight += $ind['weight'];

            if ($signal >= 0.3) $activeCount++;
            $breadth += $this->activation($signal);
        }

        $ddi = ($totalWeight > 0) ? ($score / $totalWeight) * 100 : 0;

        $convergenceMultiplier = min(
            self::MAX_MULTIPLIER,
            1.0 + (self::BONUS_PER_INDICATOR * max(0.0, $breadth - self::CONVERGENCE_THRESHOLD))
        );
        $ddi = min(100, $ddi * $convergenceMultiplier);

        $interpretation = match (true) {
            $ddi < 20 => 'No signal — thesis not supported by current data',
            $ddi < 40 => 'Noise range — some movement but within historical norms',
            $ddi < 60 => 'Emerging signal — multiple indicators crossing thresholds',
            $ddi < 80 => 'Strong signal — pattern consistent with paper\'s predictions',
            default   => 'Crisis-level — displacement spiral appears to be activating',
        };

        return [
            'score' => $ddi,
            'interpretation' => $interpretation,
            'activeCount' => $activeCount,
            'breadth' => $breadth,
            'convergenceMultiplier' => $convergenceMultiplier,
        ];
    }

    /**
     * How much an indicator counts toward convergence breadth, 0–1.
     */
    private function activation(float $signal): float
    {
        if ($signal <= self::ACTIVE_FLOOR) return 0.0;
        if ($signal >= self::ACTIVE_CEILING) return 1.0;

        return ($signal - self::ACTIVE_FLOOR) / (self::ACTIVE_CEILING - self::ACTIVE_FLOOR);
    }
}
