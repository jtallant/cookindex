<?php

namespace DDI\Tests\Indicators;

use DDI\Indicators\M2Velocity;
use DDI\TimeSeries;
use DDI\Tests\Support\Series;
use PHPUnit\Framework\TestCase;

class M2VelocityTest extends TestCase
{
    private M2Velocity $indicator;

    protected function setUp(): void
    {
        $this->indicator = new M2Velocity;
    }

    private function withYoyChange(float $change): TimeSeries
    {
        // Single-point YoY on quarterly data: four steps to a year.
        return Series::drifting(1.45, $change / 4, 12);
    }

    public function testNoSignalWhenVelocityRises(): void
    {
        $this->assertEquals(0.0, $this->indicator->compute($this->withYoyChange(0.05))->signal);
    }

    public function testNoSignalWhenDriftingAtTheHistoricalNorm(): void
    {
        $this->assertEqualsWithDelta(0.0, $this->indicator->compute($this->withYoyChange(-0.02))->signal, 0.05);
    }

    public function testPartialSignalWhenCirculationSlowsFasterThanNormal(): void
    {
        $signal = $this->indicator->compute($this->withYoyChange(-0.06))->signal;
        $this->assertGreaterThan(0.1, $signal);
        $this->assertLessThan(0.9, $signal);
    }

    public function testSaturatesOnlyOnACollapse(): void
    {
        // Worse than 99% of quarters since 1959 — the 2020 shock territory.
        $this->assertEquals(1.0, $this->indicator->compute($this->withYoyChange(-0.30))->signal);
    }

    public function testSignalRisesMonotonicallyAsVelocityFalls(): void
    {
        $previous = -1.0;
        for ($change = 0.1; $change >= -0.35; $change -= 0.005) {
            $signal = $this->indicator->compute($this->withYoyChange($change))->signal;
            $this->assertGreaterThanOrEqual($previous, $signal, "Signal fell at YoY change $change");
            $previous = $signal;
        }
    }

    public function testReturnsNAWithInsufficientData(): void
    {
        $result = $this->indicator->compute(new TimeSeries(['2024-07-01' => 1.4]));
        $this->assertEquals(0.0, $result->signal);
        $this->assertEquals('N/A', $result->detail);
    }
}
