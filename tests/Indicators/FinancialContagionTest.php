<?php

namespace DDI\Tests\Indicators;

use DDI\Indicators\FinancialContagion;
use DDI\TimeSeries;
use PHPUnit\Framework\TestCase;

class FinancialContagionTest extends TestCase
{
    private FinancialContagion $indicator;

    protected function setUp(): void
    {
        $this->indicator = new FinancialContagion;
    }

    private function makeSeries(float $from, float $to): TimeSeries
    {
        return new TimeSeries([
            '2023-07-01' => $from,
            '2024-07-01' => $to,
        ]);
    }

    /**
     * @param array{mortgage?: array{float, float}, cc?: array{float, float}, debt?: array{float, float}, comp?: array{float, float}, unemployment?: float} $over
     */
    private function compute(array $over = []): float
    {
        $mortgage = $over['mortgage'] ?? [1.5, 1.5];
        $cc = $over['cc'] ?? [2.0, 2.0];
        $debt = $over['debt'] ?? [9.0, 9.0];
        $comp = $over['comp'] ?? [60.0, 60.0];
        $unemployment = $over['unemployment'] ?? 6.0;

        return $this->indicator->compute(
            $this->makeSeries(...$mortgage),
            $this->makeSeries(...$cc),
            $this->makeSeries(...$debt),
            $this->makeSeries(...$comp),
            $this->makeSeries($unemployment, $unemployment),
        )->signal;
    }

    public function testNoSignalWhenDelinquencyAndDebtServiceAreBelowHistoricalNorms(): void
    {
        $this->assertEquals(0.0, $this->compute());
    }

    public function testMortgageDelinquencyDrivesSignal(): void
    {
        // Above the p70 level of everything since 1991.
        $this->assertGreaterThan(0.0, $this->compute(['mortgage' => [3.0, 4.0]]));
    }

    public function testDebtServiceDrivesSignal(): void
    {
        $this->assertGreaterThan(0.0, $this->compute(['debt' => [13.0, 14.0]]));
    }

    public function testLowUnemploymentAmplifies(): void
    {
        $atFullEmployment = $this->compute(['mortgage' => [3.0, 4.0], 'unemployment' => 3.8]);
        $atNormal = $this->compute(['mortgage' => [3.0, 4.0], 'unemployment' => 6.0]);

        $this->assertGreaterThan($atNormal, $atFullEmployment);
    }

    public function testHighUnemploymentDampens(): void
    {
        $inRecession = $this->compute(['mortgage' => [3.0, 4.0], 'unemployment' => 8.5]);
        $atNormal = $this->compute(['mortgage' => [3.0, 4.0], 'unemployment' => 6.0]);

        $this->assertLessThan($atNormal, $inRecession);
    }

    public function testUnemploymentMultiplierRampsRatherThanStepping(): void
    {
        // Crossing the old 5.0 / 6.0 step boundaries must not jump the signal.
        foreach ([5.0, 6.0] as $boundary) {
            $below = $this->compute(['mortgage' => [3.0, 4.0], 'unemployment' => $boundary - 0.01]);
            $above = $this->compute(['mortgage' => [3.0, 4.0], 'unemployment' => $boundary + 0.01]);

            $this->assertLessThan(0.01, abs($above - $below), "Stepped at unemployment $boundary");
        }
    }

    public function testCreditCardsLeadingMortgagesAmplifies(): void
    {
        $leading = $this->compute(['mortgage' => [3.0, 4.0], 'cc' => [2.0, 4.0]]);
        $flat = $this->compute(['mortgage' => [3.0, 4.0], 'cc' => [2.0, 2.0]]);

        $this->assertGreaterThan($flat, $leading);
    }

    public function testDebtRisingWhileCompensationFallsAmplifies(): void
    {
        $mismatch = $this->compute(['debt' => [13.0, 14.0], 'comp' => [60.0, 59.0]]);
        $steady = $this->compute(['debt' => [13.0, 14.0], 'comp' => [60.0, 60.0]]);

        $this->assertGreaterThan($steady, $mismatch);
    }

    public function testSignalNeverExceedsOne(): void
    {
        $extreme = $this->compute([
            'mortgage' => [9.0, 12.0],
            'cc' => [2.0, 6.0],
            'debt' => [15.0, 16.0],
            'comp' => [60.0, 55.0],
            'unemployment' => 3.5,
        ]);

        $this->assertLessThanOrEqual(1.0, $extreme);
    }
}
