<?php

namespace DDI\Tests\Indicators;

use DDI\Indicators\GhostGdp;
use DDI\TimeSeries;
use DDI\Tests\Support\Series;
use PHPUnit\Framework\TestCase;

class GhostGdpTest extends TestCase
{
    private GhostGdp $indicator;

    protected function setUp(): void
    {
        $this->indicator = new GhostGdp;
    }

    private function compute(float $gdpGrowth, float $incomeGrowth): float
    {
        return $this->indicator->compute(
            Series::growing(20000.0, $gdpGrowth, 12),
            Series::growing(15000.0, $incomeGrowth, 36, 'monthly'),
        )->signal;
    }

    public function testNoSignalWhenIncomeKeepsPaceWithGdp(): void
    {
        $this->assertEquals(0.0, $this->compute(2.0, 2.0));
    }

    public function testNoSignalWhenIncomeOutpacesGdp(): void
    {
        $this->assertEquals(0.0, $this->compute(2.0, 3.5));
    }

    public function testPartialSignalWhenGdpPullsAhead(): void
    {
        $signal = $this->compute(3.0, 1.5);
        $this->assertGreaterThan(0.0, $signal);
        $this->assertLessThan(1.0, $signal);
    }

    public function testSaturatesWhenTheWedgeIsExtreme(): void
    {
        $this->assertEquals(1.0, $this->compute(6.0, -2.0));
    }

    public function testSignalRisesMonotonicallyWithTheGap(): void
    {
        $previous = -1.0;
        for ($income = 4.0; $income >= -3.0; $income -= 0.1) {
            $signal = $this->compute(2.5, $income);
            $this->assertGreaterThanOrEqual($previous, $signal, "Signal fell at income growth $income");
            $previous = $signal;
        }
    }

    public function testReturnsNAWithInsufficientData(): void
    {
        $result = $this->indicator->compute(
            new TimeSeries(['2024-07-01' => 20000.0]),
            new TimeSeries(['2024-07-01' => 15000.0]),
        );
        $this->assertEquals(0.0, $result->signal);
        $this->assertEquals('N/A', $result->detail);
    }
}
