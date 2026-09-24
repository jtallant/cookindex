<?php

namespace DDI\Tests\Indicators;

use DDI\Indicators\SectorEmployment;
use DDI\TimeSeries;
use DDI\Tests\Support\Series;
use PHPUnit\Framework\TestCase;

class SectorEmploymentTest extends TestCase
{
    private SectorEmployment $indicator;

    protected function setUp(): void
    {
        $this->indicator = new SectorEmployment;
    }

    private function compute(float $controlGrowth, float $exposedGrowth): float
    {
        return $this->indicator->compute(
            Series::growing(150000.0, $controlGrowth, 30, 'monthly'),
            [Series::growing(30000.0, $exposedGrowth, 30, 'monthly')],
        )->signal;
    }

    /**
     * AI-exposed sectors have historically grown faster than the economy as a
     * whole, so the median gap is negative. Merely matching the control is
     * already unusual.
     */
    public function testNoSignalWhenExposedSectorsOutgrowTheEconomyAsUsual(): void
    {
        $this->assertEquals(0.0, $this->compute(1.0, 2.0));
    }

    public function testPartialSignalWhenExposedSectorsFallBehind(): void
    {
        $signal = $this->compute(0.5, 0.0);
        $this->assertGreaterThan(0.0, $signal);
        $this->assertLessThan(1.0, $signal);
    }

    public function testSaturatesWhenExposedSectorsShrinkSharply(): void
    {
        $this->assertEquals(1.0, $this->compute(1.0, -3.0));
    }

    public function testSignalRisesMonotonicallyAsExposedSectorsWeaken(): void
    {
        $previous = -1.0;
        for ($exposed = 3.0; $exposed >= -4.0; $exposed -= 0.1) {
            $signal = $this->compute(1.0, $exposed);
            $this->assertGreaterThanOrEqual($previous, $signal, "Signal fell at exposed growth $exposed");
            $previous = $signal;
        }
    }

    public function testReturnsNAWithInsufficientData(): void
    {
        $short = new TimeSeries(['2024-07-01' => 150000.0]);
        $result = $this->indicator->compute($short, [$short]);

        $this->assertEquals(0.0, $result->signal);
        $this->assertEquals('N/A', $result->detail);
    }
}
