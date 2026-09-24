<?php

namespace DDI\Tests;

use DDI\SignalCurve;
use PHPUnit\Framework\TestCase;

class SignalCurveTest extends TestCase
{
    public function testInterpolatesLinearlyBetweenBreakpoints(): void
    {
        $curve = new SignalCurve([[0.0, 0.0], [10.0, 1.0]]);

        $this->assertEqualsWithDelta(0.0, $curve->signal(0.0), 1e-9);
        $this->assertEqualsWithDelta(0.5, $curve->signal(5.0), 1e-9);
        $this->assertEqualsWithDelta(0.25, $curve->signal(2.5), 1e-9);
    }

    public function testClampsOutsideTheBreakpointRange(): void
    {
        $curve = new SignalCurve([[0.0, 0.0], [10.0, 1.0]]);

        $this->assertEquals(0.0, $curve->signal(-100.0));
        $this->assertEquals(1.0, $curve->signal(1000.0));
    }

    public function testHandlesDescendingBreakpoints(): void
    {
        // Labor share: more negative is worse.
        $curve = new SignalCurve([[-0.1, 0.0], [-2.6, 1.0]]);

        $this->assertEquals(0.0, $curve->signal(0.5));
        $this->assertEquals(1.0, $curve->signal(-5.0));
        $this->assertEqualsWithDelta(0.5, $curve->signal(-1.35), 1e-9);
    }

    public function testFromPercentilesIsLinearInPercentileSpace(): void
    {
        $curve = SignalCurve::fromPercentiles([
            50 => 0.0,
            60 => 1.0,
            70 => 2.0,
            80 => 3.0,
            90 => 4.0,
            95 => 5.0,
        ]);

        // p50 anchor is signal 0, p95 anchor is signal 1, evenly spaced between.
        $this->assertEqualsWithDelta(0.0, $curve->signal(0.0), 1e-3);
        $this->assertEqualsWithDelta(2 / 9, $curve->signal(1.0), 1e-3);
        $this->assertEqualsWithDelta(8 / 9, $curve->signal(4.0), 1e-3);
        $this->assertEqualsWithDelta(1.0, $curve->signal(5.0), 1e-3);
    }

    public function testFromPercentilesHandlesALowTail(): void
    {
        $curve = SignalCurve::fromPercentiles([
            30 => -1.0,
            20 => -2.0,
            10 => -3.0,
            1 => -4.0,
        ]);

        $this->assertEquals(0.0, $curve->signal(0.0));
        $this->assertEquals(1.0, $curve->signal(-9.0));
        $this->assertGreaterThan($curve->signal(-1.5), $curve->signal(-2.5));
    }

    public function testSignalIsMonotonicAcrossTheWholeRange(): void
    {
        $curve = SignalCurve::fromPercentiles([
            70 => 0.768,
            76 => 2.113,
            82 => 4.445,
            88 => 6.66,
            94 => 9.116,
            99 => 10.596,
        ]);

        $previous = -1.0;
        for ($x = -5.0; $x <= 20.0; $x += 0.05) {
            $signal = $curve->signal($x);
            $this->assertGreaterThanOrEqual($previous, $signal, "Signal fell at metric $x");
            $previous = $signal;
        }
    }

    public function testSignalIsContinuous(): void
    {
        // The defect this class exists to fix: a hair's-breadth change in the
        // metric must never produce a step change in signal.
        $curve = SignalCurve::fromPercentiles([
            30 => -0.095,
            24 => -0.611,
            18 => -1.016,
            12 => -1.486,
            6 => -2.072,
            1 => -2.561,
        ]);

        $epsilon = 1e-4;
        for ($x = -4.0; $x <= 2.0; $x += 0.01) {
            $jump = abs($curve->signal($x + $epsilon) - $curve->signal($x));
            $this->assertLessThan(0.01, $jump, "Signal stepped near metric $x");
        }
    }

    public function testRejectsTooFewBreakpoints(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SignalCurve([[1.0, 0.5]]);
    }

    public function testRejectsSignalsOutsideZeroToOne(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SignalCurve([[0.0, 0.0], [1.0, 1.5]]);
    }
}
