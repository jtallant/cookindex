<?php

/**
 * Replays the composite through history so a reading can be judged against the
 * index's own record rather than against the handful of quarters we happen to
 * have published.
 *
 * Run: php bin/backtest.php [--from=YYYY] [--asof=YYYY-MM-DD]
 *
 * Reads the history cached by bin/calibrate.php, so run that first.
 *
 * Caveat: this uses today's data vintage. FRED and BLS revise, sometimes
 * substantially — the Q1 2026 labor share reading moved 0.36 index points
 * after it was first published. A historical row is therefore "what the index
 * says about that date using data as it stands now", not what it printed then.
 */

require __DIR__ . '/../vendor/autoload.php';

use DDI\Index;
use DDI\TimeSeries;

$cachePath = __DIR__ . '/../.calibration-cache.json';
if (!file_exists($cachePath)) {
    fwrite(STDERR, "No .calibration-cache.json — run bin/calibrate.php first.\n");
    exit(1);
}

$from = 1990;
$asOf = null;
foreach ($argv as $arg) {
    if (preg_match('/^--from=(\d{4})$/', $arg, $m)) $from = (int) $m[1];
    // --asof reproduces what the index would say on a given publication day,
    // cutting every series where it stood then rather than at quarter end.
    if (preg_match('/^--asof=(\d{4}-\d{2}-\d{2})$/', $arg, $m)) $asOf = $m[1];
}

$cached = json_decode(file_get_contents($cachePath), true);
$series = [];
foreach (['fred', 'bls'] as $source) {
    foreach ($cached[$source] as $id => $points) {
        $series[$id] = new TimeSeries($points);
    }
}

$index = new Index;

$dates = [];
if ($asOf !== null) {
    $dates[] = $asOf;
} else {
    foreach (array_keys($series['GDPC1']->points()) as $date) {
        if ((int) substr($date, 0, 4) >= $from) $dates[] = $date;
    }
}

printf("%-12s %7s %7s  %5s %5s %5s %5s %5s %5s %5s %5s  %6s\n",
    'Quarter', 'Raw', 'Smooth', 'Labor', 'Jobs', 'Debt', 'Empl', 'M2V', 'Ghost', 'Cons', 'Wage', 'Mult');
echo str_repeat('─', 96) . "\n";

$rawScores = [];
$smoothScores = [];

foreach ($dates as $date) {
    $smoothed = $index->smoothed($series, $date);
    $c = $smoothed['current'];

    $signals = array_map(fn(array $i) => $i['result']->signal, $c['indicators']);

    printf("%-12s %7.1f %7.1f  %5.2f %5.2f %5.2f %5.2f %5.2f %5.2f %5.2f %5.2f  %6.3f\n",
        $date, $c['score'], $smoothed['score'], ...array_merge($signals, [$c['convergenceMultiplier']]));

    $rawScores[$date] = $c['score'];
    $smoothScores[$date] = $smoothed['score'];
}

if ($asOf !== null) exit(0);

/**
 * @param array<string, float> $scores
 */
function report(string $label, array $scores): void
{
    $sorted = array_values($scores);
    sort($sorted);
    $n = count($sorted);

    echo "\n$label (n=$n)\n";
    foreach ([5, 25, 50, 75, 90, 95] as $p) {
        printf("  p%-3d %6.1f\n", $p, $sorted[(int) round($p / 100 * ($n - 1))]);
    }

    $latest = end($scores);
    $rank = count(array_filter($sorted, fn($x) => $x <= $latest)) / $n * 100;
    printf("  latest %.1f → percentile %.1f\n", $latest, $rank);

    $jumps = [];
    $prev = null;
    foreach ($scores as $score) {
        if ($prev !== null) $jumps[] = abs($score - $prev);
        $prev = $score;
    }
    sort($jumps);
    printf("  quarter-over-quarter move: median %.1f   p90 %.1f   max %.1f\n",
        $jumps[(int) (0.50 * (count($jumps) - 1))],
        $jumps[(int) (0.90 * (count($jumps) - 1))],
        end($jumps)
    );
}

report('RAW COMPOSITE', $rawScores);
report('SMOOTHED COMPOSITE (headline)', $smoothScores);
