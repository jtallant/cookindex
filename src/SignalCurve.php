<?php

namespace DDI;

/**
 * Maps a raw indicator metric to a 0–1 signal by piecewise-linear
 * interpolation between calibrated breakpoints.
 *
 * Replaces the step-function buckets that let a hair's-breadth change in an
 * input move the composite by several points. See docs/signal-calibration.md.
 *
 * Breakpoints are [metric, signal] pairs. They may run in either direction —
 * ascending metric for "higher is worse" indicators (a widening gap), descending
 * for "lower is worse" ones (labor share falling). Outside the outermost
 * breakpoints the signal clamps to the nearest end value.
 */
class SignalCurve
{
    /** @var list<array{float, float}> */
    private array $points;

    /**
     * @param list<array{float, float}> $points [metric, signal] pairs
     */
    public function __construct(array $points)
    {
        if (count($points) < 2) {
            throw new \InvalidArgumentException('A curve needs at least 2 breakpoints.');
        }

        // Normalize to ascending metric order so interpolation is direction-agnostic.
        usort($points, fn(array $a, array $b) => $a[0] <=> $b[0]);

        foreach ($points as $p) {
            if ($p[1] < 0.0 || $p[1] > 1.0) {
                throw new \InvalidArgumentException('Signal values must be within 0–1.');
            }
        }

        $this->points = $points;
    }

    public function signal(float $metric): float
    {
        $first = $this->points[0];
        if ($metric <= $first[0]) {
            return $first[1];
        }

        $last = $this->points[count($this->points) - 1];
        if ($metric >= $last[0]) {
            return $last[1];
        }

        for ($i = 1; $i < count($this->points); $i++) {
            [$x1, $y1] = $this->points[$i - 1];
            [$x2, $y2] = $this->points[$i];

            if ($metric > $x2) continue;

            // Guard against duplicate metric values producing a divide by zero.
            if ($x2 == $x1) return max($y1, $y2);

            $t = ($metric - $x1) / ($x2 - $x1);
            return $y1 + $t * ($y2 - $y1);
        }

        return $last[1];
    }

    /**
     * Build a curve from percentile-calibrated metric values.
     *
     * Keys are percentile ranks of the metric's own history, values are the
     * metric at that rank. The resulting signal is linear in percentile space:
     * 0.0 at the anchor percentile nearest the median, 1.0 at the tail anchor.
     * So "signal 0.8" means "worse than all but 14% of readings on record"
     * rather than a number somebody picked.
     *
     * @param array<int|string, float> $byPercentile percentile => metric value
     */
    public static function fromPercentiles(array $byPercentile): self
    {
        $ranks = array_map('floatval', array_keys($byPercentile));
        $head = $ranks[0];
        $tail = $ranks[count($ranks) - 1];

        if ($head == $tail) {
            throw new \InvalidArgumentException('Percentile anchors must span a range.');
        }

        $points = [];
        foreach ($byPercentile as $rank => $metric) {
            $signal = ((float) $rank - $head) / ($tail - $head);
            $points[] = [$metric, round($signal, 4)];
        }

        return new self($points);
    }
}
