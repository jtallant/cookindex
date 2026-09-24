<?php

namespace DDI\Tests;

use DDI\Composite;
use DDI\IndicatorResult;
use PHPUnit\Framework\TestCase;

class CompositeTest extends TestCase
{
    private Composite $composite;

    protected function setUp(): void
    {
        $this->composite = new Composite;
    }

    public function testZeroScoreWhenAllIndicatorsZero(): void
    {
        $indicators = [
            ['name' => 'A', 'weight' => 0.50, 'result' => new IndicatorResult(0.0, '')],
            ['name' => 'B', 'weight' => 0.50, 'result' => new IndicatorResult(0.0, '')],
        ];

        $result = $this->composite->compute($indicators);
        $this->assertEquals(0.0, $result['score']);
        $this->assertEquals(0, $result['activeCount']);
    }

    public function testWeightedScoreCalculation(): void
    {
        $indicators = [
            ['name' => 'A', 'weight' => 0.60, 'result' => new IndicatorResult(1.0, '')],
            ['name' => 'B', 'weight' => 0.40, 'result' => new IndicatorResult(0.5, '')],
        ];

        $result = $this->composite->compute($indicators);
        // (1.0 * 0.60 + 0.5 * 0.40) / 1.0 * 100 = 80.0
        $this->assertEqualsWithDelta(80.0, $result['score'], 0.01);
    }

    public function testConvergenceBonusAppliesAtFourActive(): void
    {
        $indicators = [
            ['name' => 'A', 'weight' => 0.25, 'result' => new IndicatorResult(0.5, '')],
            ['name' => 'B', 'weight' => 0.25, 'result' => new IndicatorResult(0.5, '')],
            ['name' => 'C', 'weight' => 0.25, 'result' => new IndicatorResult(0.5, '')],
            ['name' => 'D', 'weight' => 0.25, 'result' => new IndicatorResult(0.5, '')],
        ];

        $result = $this->composite->compute($indicators);
        $this->assertGreaterThan(1.0, $result['convergenceMultiplier']);
        $this->assertEquals(4, $result['activeCount']);
    }

    public function testNoConvergenceBonusBelowFour(): void
    {
        $indicators = [
            ['name' => 'A', 'weight' => 0.50, 'result' => new IndicatorResult(0.5, '')],
            ['name' => 'B', 'weight' => 0.50, 'result' => new IndicatorResult(0.1, '')],
        ];

        $result = $this->composite->compute($indicators);
        $this->assertEquals(1.0, $result['convergenceMultiplier']);
    }

    public function testScoreCapsAt100(): void
    {
        $indicators = [];
        for ($i = 0; $i < 7; $i++) {
            $indicators[] = ['name' => "I{$i}", 'weight' => 1/7, 'result' => new IndicatorResult(1.0, '')];
        }

        $result = $this->composite->compute($indicators);
        $this->assertLessThanOrEqual(100.0, $result['score']);
    }

    public function testConvergenceRampsRatherThanSwitchingOnAtACount(): void
    {
        // Four indicators sitting just under the old 0.3 gate, then just over.
        $below = $this->composite->compute($this->four(0.29));
        $above = $this->composite->compute($this->four(0.31));

        $this->assertLessThan(
            0.01,
            abs($above['convergenceMultiplier'] - $below['convergenceMultiplier']),
            'Convergence multiplier stepped across the old activation gate'
        );
    }

    public function testConvergenceMultiplierIsCapped(): void
    {
        $indicators = [];
        for ($i = 0; $i < 12; $i++) {
            $indicators[] = ['name' => "I{$i}", 'weight' => 1 / 12, 'result' => new IndicatorResult(1.0, '')];
        }

        $result = $this->composite->compute($indicators);
        $this->assertLessThanOrEqual(1.15, $result['convergenceMultiplier']);
    }

    public function testNoSingleIndicatorCanMoveTheScoreMoreThanItsWeightAllows(): void
    {
        // The defect that made Labor Share worth 9 points on one bucket step:
        // a change of d in one signal must move the score by at most
        // weight * 100 * d, before the convergence multiplier.
        $weights = [0.30, 0.15, 0.15, 0.10, 0.10, 0.10, 0.05, 0.05];

        foreach ($weights as $index => $weight) {
            $build = function (float $signal) use ($weights, $index): array {
                $out = [];
                foreach ($weights as $i => $w) {
                    $out[] = [
                        'name' => "I{$i}",
                        'weight' => $w,
                        'result' => new IndicatorResult($i === $index ? $signal : 0.0, ''),
                    ];
                }
                return $out;
            };

            $delta = 0.05;
            $low = $this->composite->compute($build(0.10));
            $high = $this->composite->compute($build(0.10 + $delta));

            $this->assertLessThanOrEqual(
                $weight * 100 * $delta + 1e-9,
                $high['score'] - $low['score'],
                "Indicator $index moved the score more than its weight allows"
            );
        }
    }

    /**
     * @return array<array{name: string, weight: float, result: IndicatorResult}>
     */
    private function four(float $signal): array
    {
        $indicators = [];
        for ($i = 0; $i < 4; $i++) {
            $indicators[] = ['name' => "I{$i}", 'weight' => 0.25, 'result' => new IndicatorResult($signal, '')];
        }
        return $indicators;
    }

    public function testInterpretationRanges(): void
    {
        $low = $this->composite->compute([
            ['name' => 'A', 'weight' => 1.0, 'result' => new IndicatorResult(0.1, '')],
        ]);
        $this->assertStringContainsString('No signal', $low['interpretation']);

        $mid = $this->composite->compute([
            ['name' => 'A', 'weight' => 1.0, 'result' => new IndicatorResult(0.3, '')],
        ]);
        $this->assertStringContainsString('Noise range', $mid['interpretation']);
    }
}
