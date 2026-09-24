<?php

namespace DDI\Tests\Indicators;

use DDI\Indicators\LaborShare;
use DDI\TimeSeries;
use DDI\Tests\Support\Series;
use PHPUnit\Framework\TestCase;

class LaborShareTest extends TestCase
{
    private LaborShare $indicator;

    protected function setUp(): void
    {
        $this->indicator = new LaborShare;
    }

    /**
     * The indicator compares a trailing 4-quarter average against the prior
     * four, so a per-quarter drift of d produces a reported change of 4d.
     */
    private function withYoyChange(float $yoyChange): TimeSeries
    {
        return Series::drifting(97.0, $yoyChange / 4, 12);
    }

    public function testNoSignalWhenRising(): void
    {
        $result = $this->indicator->compute($this->withYoyChange(0.5));
        $this->assertEquals(0.0, $result->signal);
    }

    public function testNoSignalWhenDecliningAtTheHistoricalNorm(): void
    {
        // The median quarter on record declines about 0.1 index points a year.
        $result = $this->indicator->compute($this->withYoyChange(-0.095));
        $this->assertEqualsWithDelta(0.0, $result->signal, 0.05);
    }

    public function testPartialSignalWhenDecliningFasterThanNormal(): void
    {
        // Steeper than 80% of quarters on record, but short of the deep tail.
        $result = $this->indicator->compute($this->withYoyChange(-1.6));
        $this->assertGreaterThan(0.2, $result->signal);
        $this->assertLessThan(0.8, $result->signal);
    }

    public function testSaturatesOnlyInTheDeepTail(): void
    {
        // Worse than 99% of quarters since 1948.
        $result = $this->indicator->compute($this->withYoyChange(-4.0));
        $this->assertEquals(1.0, $result->signal);
    }

    public function testSignalRisesMonotonicallyAsDeclineSteepens(): void
    {
        $previous = -1.0;
        for ($change = 1.0; $change >= -4.0; $change -= 0.05) {
            $signal = $this->indicator->compute($this->withYoyChange($change))->signal;
            $this->assertGreaterThanOrEqual($previous, $signal, "Signal fell at YoY change $change");
            $previous = $signal;
        }
    }

    public function testSignalMovesSmoothlyWithTheInput(): void
    {
        for ($change = 0.5; $change >= -3.5; $change -= 0.05) {
            $a = $this->indicator->compute($this->withYoyChange($change))->signal;
            $b = $this->indicator->compute($this->withYoyChange($change - 0.01))->signal;
            $this->assertLessThan(0.05, abs($b - $a), "Signal stepped near YoY change $change");
        }
    }

    public function testReportsTheWindowAveragesInTheDetail(): void
    {
        $result = $this->indicator->compute($this->withYoyChange(-1.0));
        $this->assertStringContainsString('4Q-avg YoY: -1.000', $result->detail);
    }

    public function testReturnsNAWithInsufficientData(): void
    {
        $result = $this->indicator->compute(new TimeSeries(['2024-07-01' => 97.0]));
        $this->assertEquals(0.0, $result->signal);
        $this->assertEquals('N/A', $result->detail);
    }
}
