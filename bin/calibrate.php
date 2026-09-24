<?php

/**
 * Regenerates the CALIBRATION breakpoints hardcoded in each indicator.
 *
 * For every indicator it replays the whole available history, collects the raw
 * metric that indicator scores on, and reads off the percentiles used as curve
 * anchors. Signal is then linear in percentile space, so "0.8" means "worse
 * than all but 14% of readings on record" rather than a number somebody picked.
 *
 * Run: php bin/calibrate.php [--write] [--refresh]
 *
 * Without --write it prints the tables and changes nothing. With --write it
 * rewrites the CALIBRATION consts in src/Indicators/*.php in place.
 *
 * Fetched history is cached in .calibration-cache.json because BLS enforces a
 * daily request quota and this pulls decades of it. Pass --refresh to refetch.
 *
 * Refresh annually, or whenever a source series is re-benchmarked.
 */

require __DIR__ . '/../vendor/autoload.php';

use DDI\BlsClient;
use DDI\FredClient;
use DDI\Indicators\ConsumerSpending;
use DDI\Indicators\GhostGdp;
use DDI\Indicators\JobOpenings;
use DDI\Indicators\LaborShare;
use DDI\Indicators\M2Velocity;
use DDI\Indicators\MedianWageLag;
use DDI\Indicators\SectorEmployment;
use DDI\TimeSeries;

$write = in_array('--write', $argv, true);
$refresh = in_array('--refresh', $argv, true);
$cachePath = __DIR__ . '/../.calibration-cache.json';

$envFile = __DIR__ . '/../.env';
if (!file_exists($envFile)) {
    fwrite(STDERR, "Missing .env file. See .env.example\n");
    exit(1);
}

$env = parse_ini_file($envFile);
$fredKey = $env['FRED_API_KEY'] ?? null;
$blsKey = $env['BLS_API_KEY'] ?? null;

if (!$fredKey || !$blsKey) {
    fwrite(STDERR, "FRED_API_KEY and BLS_API_KEY are both required.\n");
    exit(1);
}

/**
 * Anchors for metrics whose bad tail is the low end (a series falling), and
 * for those whose bad tail is the high end (a gap widening).
 */
const LOW_TAIL_ANCHORS = [30, 24, 18, 12, 6, 1];
const HIGH_TAIL_ANCHORS = [70, 76, 82, 88, 94, 99];

/**
 * @param list<float> $values
 */
function percentile(array $values, float $rank): float
{
    sort($values);
    $n = count($values);
    if ($n === 1) return $values[0];

    $pos = ($rank / 100) * ($n - 1);
    $lo = (int) floor($pos);
    $hi = (int) ceil($pos);

    if ($lo === $hi) return $values[$lo];

    return $values[$lo] + ($pos - $lo) * ($values[$hi] - $values[$lo]);
}

/**
 * @param list<float> $values
 * @param list<int> $anchors
 * @return array<int, float>
 */
function anchorsFor(array $values, array $anchors): array
{
    $out = [];
    foreach ($anchors as $rank) {
        $out[$rank] = round(percentile($values, (float) $rank), 3);
    }
    return $out;
}

const FRED_SERIES = [
    'PRS85006173' => 400,
    'M2V' => 400,
    'GDPC1' => 400,
    'W875RX1' => 1000,
    'DSPIC96' => 1000,
    'DRSFRMACBS' => 200,
    'TDSP' => 400,
    // Not calibrated against, but cached so bin/backtest.php can replay the
    // full composite without a second round of API calls.
    'DRCCLACBS' => 200,
    'W270RE1A156NBEA' => 200,
    'UNRATE' => 1000,
    'PSAVERT' => 1000,
    'UMCSENT' => 1000,
];

const BLS_SERIES = [
    'JTS000000000000000JOL',
    'JTS540099000000000JOL',
    'JTS510099000000000JOL',
    'JTS520000000000000JOL',
    'CES0000000001',
    'CES5000000001',
    'CES5500000001',
    'CES6000000001',
    'LES1252882800',
];

/** Minimum observations before a series is considered usable for calibration. */
const MIN_OBSERVATIONS = 40;

/**
 * @return array{fred: array<string, TimeSeries>, bls: array<string, TimeSeries>}
 */
function fetchHistories(string $fredKey, string $blsKey): array
{
    echo "Fetching full histories...\n";

    $fred = new FredClient($fredKey);
    $fredSeries = [];

    foreach (FRED_SERIES as $id => $limit) {
        $series = $fred->fetch($id, $limit);
        if ($series === null || count($series->points()) < MIN_OBSERVATIONS) {
            fwrite(STDERR, "FAILED to fetch enough history for FRED $id — aborting rather than writing bad constants.\n");
            exit(1);
        }
        $fredSeries[$id] = $series;
        printf("  %-14s %4d observations from %s\n", $id, count($series->points()), array_key_first($series->points()));
    }

    $bls = new BlsClient($blsKey);
    $blsSeries = $bls->fetchRange(BLS_SERIES, 1990, (int) date('Y'));

    foreach (BLS_SERIES as $id) {
        if (!isset($blsSeries[$id]) || count($blsSeries[$id]->points()) < MIN_OBSERVATIONS) {
            fwrite(STDERR, "FAILED to fetch enough history for BLS $id — aborting rather than writing bad constants.\n");
            fwrite(STDERR, "BLS enforces a daily request quota; if this is a throttle, retry later.\n");
            exit(1);
        }
        printf("  %-24s %4d observations from %s\n", $id, count($blsSeries[$id]->points()), array_key_first($blsSeries[$id]->points()));
    }

    return ['fred' => $fredSeries, 'bls' => $blsSeries];
}

if (!$refresh && file_exists($cachePath)) {
    echo "Using cached history from .calibration-cache.json (--refresh to refetch).\n";

    $cached = json_decode(file_get_contents($cachePath), true);
    $histories = [
        'fred' => array_map(fn(array $p) => new TimeSeries($p), $cached['fred']),
        'bls' => array_map(fn(array $p) => new TimeSeries($p), $cached['bls']),
    ];
} else {
    $histories = fetchHistories($fredKey, $blsKey);

    file_put_contents($cachePath, json_encode([
        'fetched' => date('c'),
        'fred' => array_map(fn(TimeSeries $s) => $s->points(), $histories['fred']),
        'bls' => array_map(fn(TimeSeries $s) => $s->points(), $histories['bls']),
    ], JSON_PRETTY_PRINT));
}

$fredSeries = $histories['fred'];
$blsSeries = $histories['bls'];

echo "\nReplaying history...\n";

/** @var array<string, array{class: string, anchors: list<int>, values: list<float>, unit: string}> $results */
$results = [];

// --- Labor Share: quarterly, bad tail low
$laborShare = new LaborShare;
$values = [];
foreach (array_keys($fredSeries['PRS85006173']->points()) as $date) {
    $c = $laborShare->components($fredSeries['PRS85006173']->upTo($date));
    if ($c !== null) $values[] = $c['metric'];
}
$results['LaborShare'] = ['anchors' => LOW_TAIL_ANCHORS, 'values' => $values, 'unit' => 'index points, 4Q-avg YoY'];

// --- M2 Velocity: quarterly, bad tail low
$m2v = new M2Velocity;
$values = [];
foreach (array_keys($fredSeries['M2V']->points()) as $date) {
    $c = $m2v->components($fredSeries['M2V']->upTo($date));
    if ($c !== null) $values[] = $c['metric'];
}
$results['M2Velocity'] = ['anchors' => LOW_TAIL_ANCHORS, 'values' => $values, 'unit' => 'velocity points, YoY'];

// --- Ghost GDP: quarterly driver, bad tail high
$ghost = new GhostGdp;
$values = [];
foreach (array_keys($fredSeries['GDPC1']->points()) as $date) {
    $c = $ghost->components(
        $fredSeries['GDPC1']->upTo($date),
        $fredSeries['W875RX1']->upTo($date)
    );
    if ($c !== null) $values[] = $c['metric'];
}
$results['GhostGdp'] = ['anchors' => HIGH_TAIL_ANCHORS, 'values' => $values, 'unit' => 'percentage points'];

// --- Consumer Spending: quarterly driver, bad tail high
$consumer = new ConsumerSpending;
$values = [];
foreach (array_keys($fredSeries['GDPC1']->points()) as $date) {
    $c = $consumer->components(
        $fredSeries['GDPC1']->upTo($date),
        $fredSeries['DSPIC96']->upTo($date)
    );
    if ($c !== null) $values[] = $c['metric'];
}
$results['ConsumerSpending'] = ['anchors' => HIGH_TAIL_ANCHORS, 'values' => $values, 'unit' => 'percentage points'];

// --- Median Wage Lag: quarterly driver, bad tail high
$medianWage = new MedianWageLag;
$values = [];
foreach (array_keys($blsSeries['LES1252882800']->points()) as $date) {
    $c = $medianWage->components(
        $blsSeries['LES1252882800']->upTo($date),
        $fredSeries['W875RX1']->upTo($date)
    );
    if ($c !== null) $values[] = $c['metric'];
}
$results['MedianWageLag'] = ['anchors' => HIGH_TAIL_ANCHORS, 'values' => $values, 'unit' => 'percentage points'];

// --- Job Openings: monthly, bad tail high
$jobOpenings = new JobOpenings;
$values = [];
foreach (array_keys($blsSeries['JTS000000000000000JOL']->points()) as $date) {
    $c = $jobOpenings->components(
        $blsSeries['JTS000000000000000JOL']->upTo($date),
        [
            $blsSeries['JTS540099000000000JOL']->upTo($date),
            $blsSeries['JTS510099000000000JOL']->upTo($date),
            $blsSeries['JTS520000000000000JOL']->upTo($date),
        ]
    );
    if ($c !== null) $values[] = $c['metric'];
}
$results['JobOpenings'] = ['anchors' => HIGH_TAIL_ANCHORS, 'values' => $values, 'unit' => 'percentage points'];

// --- Sector Employment: monthly, bad tail high
$sectorEmployment = new SectorEmployment;
$values = [];
foreach (array_keys($blsSeries['CES0000000001']->points()) as $date) {
    $c = $sectorEmployment->components(
        $blsSeries['CES0000000001']->upTo($date),
        [
            $blsSeries['CES5000000001']->upTo($date),
            $blsSeries['CES5500000001']->upTo($date),
            $blsSeries['CES6000000001']->upTo($date),
        ]
    );
    if ($c !== null) $values[] = $c['metric'];
}
$results['SectorEmployment'] = ['anchors' => HIGH_TAIL_ANCHORS, 'values' => $values, 'unit' => 'percentage points'];

// --- Financial Contagion sub-curves: raw levels, bad tail high
$results['FinancialContagion::DELINQUENCY'] = [
    'anchors' => HIGH_TAIL_ANCHORS,
    'values' => array_values($fredSeries['DRSFRMACBS']->points()),
    'unit' => 'percent of balances (DRSFRMACBS)',
];
$results['FinancialContagion::DEBT_SERVICE'] = [
    'anchors' => HIGH_TAIL_ANCHORS,
    'values' => array_values($fredSeries['TDSP']->points()),
    'unit' => 'percent of disposable income (TDSP)',
];

echo "\n";

$tables = [];
foreach ($results as $name => $spec) {
    if (count($spec['values']) < 20) {
        fwrite(STDERR, "$name produced only " . count($spec['values']) . " readings — aborting.\n");
        exit(1);
    }

    $anchors = anchorsFor($spec['values'], $spec['anchors']);
    $tables[$name] = $anchors;

    printf("%s  (n=%d, %s)\n", $name, count($spec['values']), $spec['unit']);
    foreach ($anchors as $rank => $value) {
        $signal = abs($rank - $spec['anchors'][0]) / abs($spec['anchors'][count($spec['anchors']) - 1] - $spec['anchors'][0]);
        printf("  p%-3d  %+9.3f   → signal %.3f\n", $rank, $value, $signal);
    }
    echo "\n";
}

if (!$write) {
    echo "Dry run. Pass --write to update src/Indicators/*.php.\n";
    exit(0);
}

$today = date('Y-m-d');

$targets = [
    'LaborShare' => ['file' => 'LaborShare.php', 'const' => 'CALIBRATION'],
    'M2Velocity' => ['file' => 'M2Velocity.php', 'const' => 'CALIBRATION'],
    'GhostGdp' => ['file' => 'GhostGdp.php', 'const' => 'CALIBRATION'],
    'ConsumerSpending' => ['file' => 'ConsumerSpending.php', 'const' => 'CALIBRATION'],
    'MedianWageLag' => ['file' => 'MedianWageLag.php', 'const' => 'CALIBRATION'],
    'JobOpenings' => ['file' => 'JobOpenings.php', 'const' => 'CALIBRATION'],
    'SectorEmployment' => ['file' => 'SectorEmployment.php', 'const' => 'CALIBRATION'],
    'FinancialContagion::DELINQUENCY' => ['file' => 'FinancialContagion.php', 'const' => 'DELINQUENCY_CALIBRATION'],
    'FinancialContagion::DEBT_SERVICE' => ['file' => 'FinancialContagion.php', 'const' => 'DEBT_SERVICE_CALIBRATION'],
];

foreach ($targets as $name => $target) {
    $path = __DIR__ . '/../src/Indicators/' . $target['file'];
    $source = file_get_contents($path);
    $anchors = $tables[$name];
    $spec = $results[$name];

    $first = array_key_first($anchors);
    $lines = [];
    foreach ($anchors as $rank => $value) {
        $lines[] = sprintf('        %-3d=> %s,', $rank, rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.') ?: '0');
    }

    $n = count($spec['values']);
    $doc = sprintf(
        "    /**\n"
        . "     * Calibrated on %d historical readings (%s).\n"
        . "     * Generated by bin/calibrate.php on %s. Signal is linear in\n"
        . "     * percentile space: 0.0 at the p%d reading, 1.0 at the p%d reading.\n"
        . "     */",
        $n,
        $spec['unit'],
        $today,
        $first,
        array_key_last($anchors)
    );

    $replacement = $doc . "\n    private const " . $target['const'] . " = [\n" . implode("\n", $lines) . "\n    ];";

    $pattern = '/    \/\*\*(?:(?!\*\/).)*?\*\/\s*\n    private const ' . preg_quote($target['const'], '/') . ' = \[[^\]]*\];/s';

    $updated = preg_replace($pattern, $replacement, $source, 1, $count);

    if ($count !== 1) {
        fwrite(STDERR, "Could not locate {$target['const']} in {$target['file']} (matched $count times).\n");
        exit(1);
    }

    file_put_contents($path, $updated);
    echo "Updated {$target['file']}::{$target['const']}\n";
}

echo "\nDone. Re-run tests, then refresh docs/signal-calibration.md.\n";
