<?php

namespace DDI\Tests\Indicators;

use DDI\Indicators\JobOpenings;
use DDI\TimeSeries;
use DDI\Tests\Support\Series;
use PHPUnit\Framework\TestCase;

class JobOpeningsTest extends TestCase
{
    private JobOpenings $indicator;

    protected function setUp(): void
    {
        $this->indicator = new JobOpenings;
    }

    private function compute(float $controlGrowth, float $exposedGrowth): float
    {
        return $this->indicator->compute(
            Series::growing(1000.0, $controlGrowth, 30, 'monthly'),
            [Series::growing(500.0, $exposedGrowth, 30, 'monthly')],
        )->signal;
    }

    public function testNoSignalWhenExposedOutpacesControl(): void
    {
        $this->assertEquals(0.0, $this->compute(2.0, 5.0));
    }

    public function testNoSignalWhenBothFallTogether(): void
    {
        // A broad slowdown is not a displacement signal.
        $this->assertEquals(0.0, $this->compute(-4.0, -4.0));
    }

    public function testPartialSignalWhenExposedSectorsLag(): void
    {
        $signal = $this->compute(2.0, -3.0);
        $this->assertGreaterThan(0.0, $signal);
        $this->assertLessThan(1.0, $signal);
    }

    public function testSaturatesWhenTheGapIsExtreme(): void
    {
        $this->assertEquals(1.0, $this->compute(5.0, -20.0));
    }

    public function testSumsSeveralExposedSectorsBeforeComparing(): void
    {
        $control = Series::growing(1000.0, 2.0, 30, 'monthly');
        $combined = $this->indicator->compute($control, [
            Series::growing(300.0, -5.0, 30, 'monthly'),
            Series::growing(200.0, -5.0, 30, 'monthly'),
        ])->signal;
        $single = $this->indicator->compute($control, [
            Series::growing(500.0, -5.0, 30, 'monthly'),
        ])->signal;

        $this->assertEqualsWithDelta($single, $combined, 1e-6);
    }

    public function testComparesAgainstAYearAgoNotTheQuarterBefore(): void
    {
        // Three-month smoothing must still be a year-over-year comparison, so
        // steady growth reports its annual rate rather than a quarterly one.
        $result = $this->indicator->compute(
            Series::growing(1000.0, 6.0, 30, 'monthly'),
            [Series::growing(500.0, 6.0, 30, 'monthly')],
        );

        $this->assertStringContainsString('Control: +6.00%', $result->detail);
    }

    public function testReturnsNAWithInsufficientData(): void
    {
        $short = new TimeSeries(['2024-07-01' => 1000.0]);
        $result = $this->indicator->compute($short, [$short]);

        $this->assertEquals(0.0, $result->signal);
        $this->assertEquals('N/A', $result->detail);
    }
}
