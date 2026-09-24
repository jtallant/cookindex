<?php

namespace DDI\Tests\Indicators;

use DDI\Indicators\ConsumerSpending;
use DDI\TimeSeries;
use DDI\Tests\Support\Series;
use PHPUnit\Framework\TestCase;

class ConsumerSpendingTest extends TestCase
{
    private ConsumerSpending $indicator;

    protected function setUp(): void
    {
        $this->indicator = new ConsumerSpending;
    }

    private function compute(
        float $gdpGrowth,
        float $incomeGrowth,
        float $savingRate = 5.0,
        float $sentiment = 85.0,
        float $unemployment = 4.0,
    ): float {
        return $this->indicator->compute(
            Series::growing(20000.0, $gdpGrowth, 12),
            Series::growing(15000.0, $incomeGrowth, 36, 'monthly'),
            Series::flat($savingRate, 12),
            Series::flat($sentiment, 12),
            Series::flat($unemployment, 12),
        )->signal;
    }

    public function testNoSignalWhenIncomeKeepsPace(): void
    {
        $this->assertEquals(0.0, $this->compute(2.0, 2.0));
    }

    public function testPartialSignalWhenTakeHomePayFallsBehind(): void
    {
        $signal = $this->compute(3.0, 1.0);
        $this->assertGreaterThan(0.0, $signal);
        $this->assertLessThan(1.0, $signal);
    }

    public function testPrecautionarySavingsAmplifiesWhenPeopleAreEmployedButScared(): void
    {
        $base = $this->compute(3.0, 1.0, savingRate: 5.0, sentiment: 85.0, unemployment: 4.0);
        $scared = $this->compute(3.0, 1.0, savingRate: 9.0, sentiment: 65.0, unemployment: 4.0);

        $this->assertGreaterThan($base, $scared);
    }

    public function testPrecautionarySavingsDoesNotApplyWhenUnemploymentIsHigh(): void
    {
        // High unemployment means an ordinary downturn, not structural fear.
        $base = $this->compute(3.0, 1.0, savingRate: 5.0, sentiment: 85.0, unemployment: 7.0);
        $scared = $this->compute(3.0, 1.0, savingRate: 9.0, sentiment: 65.0, unemployment: 7.0);

        $this->assertEquals($base, $scared);
    }

    public function testPrecautionaryDragRampsRatherThanSwitchingOn(): void
    {
        // Saving rate crossing its old 8.0 gate must not produce a step.
        $below = $this->compute(3.0, 1.0, savingRate: 7.99, sentiment: 65.0);
        $above = $this->compute(3.0, 1.0, savingRate: 8.01, sentiment: 65.0);

        $this->assertLessThan(0.01, abs($above - $below));
    }

    public function testReturnsNAWithInsufficientData(): void
    {
        $short = new TimeSeries(['2024-07-01' => 1.0]);
        $result = $this->indicator->compute($short, $short, $short, $short, $short);

        $this->assertEquals(0.0, $result->signal);
        $this->assertEquals('N/A', $result->detail);
    }
}
