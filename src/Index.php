<?php

namespace DDI;

use DDI\Indicators\ConsumerSpending;
use DDI\Indicators\FinancialContagion;
use DDI\Indicators\GhostGdp;
use DDI\Indicators\JobOpenings;
use DDI\Indicators\LaborShare;
use DDI\Indicators\M2Velocity;
use DDI\Indicators\MedianWageLag;
use DDI\Indicators\SectorEmployment;

/**
 * Wires the source series to the eight indicators and the composite.
 *
 * Both the live run and the backtest go through here, so a reading can never
 * depend on which script asked for it.
 */
class Index
{
    /** Weights encode the thesis — see docs/index-methodology.md. */
    private const WEIGHTS = [
        'Labor Share' => 0.30,
        'Job Openings Divergence' => 0.15,
        'Financial Contagion' => 0.15,
        'Sector Employment Divergence' => 0.10,
        'M2 Velocity' => 0.10,
        'Ghost GDP (Income Wedge)' => 0.10,
        'Consumer Spending Divergence' => 0.05,
        'Median Wage Lag' => 0.05,
    ];

    /**
     * One quarterly reading is a point estimate on data that revises. The
     * headline averages the current reading with the previous quarter's so a
     * single volatile observation can't swing the published score. See
     * docs/signal-calibration.md.
     */
    public const SMOOTHING_QUARTERS = 2;

    /**
     * @param array<string, TimeSeries> $series keyed by FRED/BLS series id
     * @return array{score: float, interpretation: string, activeCount: int, breadth: float, convergenceMultiplier: float, indicators: array<array{name: string, weight: float, result: IndicatorResult}>}
     */
    public function compute(array $series, ?string $asOf = null): array
    {
        $at = function (string $id) use ($series, $asOf): TimeSeries {
            $s = $series[$id] ?? new TimeSeries([]);
            return $asOf === null ? $s : $s->upTo($asOf);
        };

        $results = [
            'Labor Share' => (new LaborShare)->compute($at('PRS85006173')),

            'Job Openings Divergence' => (new JobOpenings)->compute(
                $at('JTS000000000000000JOL'),
                [
                    $at('JTS540099000000000JOL'),
                    $at('JTS510099000000000JOL'),
                    $at('JTS520000000000000JOL'),
                ]
            ),

            'Financial Contagion' => (new FinancialContagion)->compute(
                $at('DRSFRMACBS'),
                $at('DRCCLACBS'),
                $at('TDSP'),
                $at('W270RE1A156NBEA'),
                $at('UNRATE')
            ),

            'Sector Employment Divergence' => (new SectorEmployment)->compute(
                $at('CES0000000001'),
                [
                    $at('CES5000000001'),
                    $at('CES5500000001'),
                    $at('CES6000000001'),
                ]
            ),

            'M2 Velocity' => (new M2Velocity)->compute($at('M2V')),

            'Ghost GDP (Income Wedge)' => (new GhostGdp)->compute(
                $at('GDPC1'),
                $at('W875RX1')
            ),

            'Consumer Spending Divergence' => (new ConsumerSpending)->compute(
                $at('GDPC1'),
                $at('DSPIC96'),
                $at('PSAVERT'),
                $at('UMCSENT'),
                $at('UNRATE')
            ),

            'Median Wage Lag' => (new MedianWageLag)->compute(
                $at('LES1252882800'),
                $at('W875RX1')
            ),
        ];

        $indicators = [];
        foreach ($results as $name => $result) {
            $indicators[] = [
                'name' => $name,
                'weight' => self::WEIGHTS[$name],
                'result' => $result,
            ];
        }

        return (new Composite)->compute($indicators) + ['indicators' => $indicators];
    }

    /**
     * The headline reading: this quarter's composite averaged with the
     * previous quarters', alongside the raw quarterly readings it came from.
     *
     * @param array<string, TimeSeries> $series
     * @return array{score: float, interpretation: string, raw: list<array{asOf: string, score: float}>, current: array<string, mixed>}
     */
    public function smoothed(array $series, ?string $asOf = null): array
    {
        $anchor = $asOf ?? date('Y-m-d');
        $anchorTime = strtotime($anchor);

        if ($anchorTime === false) {
            throw new \InvalidArgumentException("Unparseable as-of date: $anchor");
        }

        $current = $this->compute($series, $anchor);
        $raw = [['asOf' => $anchor, 'score' => $current['score']]];

        for ($q = 1; $q < self::SMOOTHING_QUARTERS; $q++) {
            $cutoff = date('Y-m-d', strtotime('-' . ($q * 3) . ' months', $anchorTime));
            $raw[] = ['asOf' => $cutoff, 'score' => $this->compute($series, $cutoff)['score']];
        }

        $score = array_sum(array_column($raw, 'score')) / count($raw);

        return [
            'score' => $score,
            'interpretation' => $this->interpret($score),
            'raw' => $raw,
            'current' => $current,
        ];
    }

    private function interpret(float $score): string
    {
        return match (true) {
            $score < 20 => 'No signal — thesis not supported by current data',
            $score < 40 => 'Noise range — some movement but within historical norms',
            $score < 60 => 'Emerging signal — multiple indicators crossing thresholds',
            $score < 80 => 'Strong signal — pattern consistent with paper\'s predictions',
            default     => 'Crisis-level — displacement spiral appears to be activating',
        };
    }
}
