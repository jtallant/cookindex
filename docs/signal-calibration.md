# Signal calibration — continuous curves anchored to history

Implemented 2026-09-22, bundled with the Q3 2026 publish. Supersedes the proposal in `docs/signal-calibration-plan.md`. Follows `docs/yoy-smoothing.md`, which fixed the same class of problem one layer down.

> **Updated 2026-12-24.** The method described here stands. The Q3 2026 numbers it was first judged on do not: the source data was revised after publication and the 45.2 reading turned out to be mostly an artifact of first-release figures. See [What revision did to Q3](#what-revision-did-to-q3-added-2026-12-24). Statements below that depended on those figures are marked.

## What was wrong

The Q3 2026 data pull moved the composite from 30.4 to 56.6 under the old method. Decomposed:

| Source | Points | Cause |
|---|---|---|
| Labor Share 0.7 → 1.0 | +9.0 | Crossed one bucket edge |
| Job Openings 0.0 → 0.7 | +10.5 | One noisy JOLTS month |
| Ghost GDP + Consumer Spending | +4.0 | Real movement |
| Convergence multiplier switching on | +2.7 | Fourth indicator hit exactly 0.3 |

Three defects behind that:

1. **Step-function buckets.** Every indicator mapped its metric to a discrete signal. At 30% weight one Labor Share step was ~9 composite points, and the convergence gate (`activeCount >= 4`) was another cliff worth ~5.
2. **Uncalibrated thresholds.** The site already conceded these were estimates. The Labor Share saturation point fired in 82 of 311 quarters since 1948 — 26% of history scoring "crisis-level."
3. **Unsmoothed monthly series.** `yoy-smoothing.md` switched the quarterly indicators to trailing windows but left JOLTS and CES on single-point YoY. JOLTS sector divergence moves ~8pp month to month — the size of the entire Q2→Q3 swing.

## What changed

### 1. Continuous curves

`src/SignalCurve.php` interpolates piecewise-linearly between calibrated breakpoints. Outside the outermost breakpoints the signal clamps. Every indicator now runs its metric through one.

The convergence gate is a ramp too: each indicator contributes fractional "breadth" between signal 0.2 and 0.4 rather than flipping at 0.3, and the multiplier is `1 + 0.05 × max(0, breadth − 3)`, capped at 1.15.

`CompositeTest` asserts that no indicator can move the score by more than `weight × 100 × Δsignal`.

### 2. Anchored to history

`bin/calibrate.php` replays every indicator over its full available history, collects the raw metric at each point, and reads off percentiles. Signal is **linear in percentile space**, so 0.8 means "worse than all but a few percent of readings on record" rather than a number somebody picked.

Anchors: signal **0.0 at p70** (or p30 for metrics whose bad tail is the low end) and **1.0 at p99** (or p01), with four evenly spaced anchors between.

**Why p70 and not the median.** The first attempt anchored 0.0 at the median and 1.0 at p05. Backtesting showed that produced a composite with a median of 31.6 and p75 of 48.9 over 2001–2026 — meaning a quarter of all history would read "emerging signal" or worse, contradicting the tier labels the site publishes. Moving the zero point out to p70 makes the index quiet in ordinary conditions and reserves the upper range for genuine outliers:

| | Signal 0 at median | Signal 0 at p70 |
|---|---|---|
| Composite median | 31.6 | 16.0 |
| p75 | 48.9 | 27.6 |
| p90 | 56.8 | 41.9 |

The second column matches "0–20 no signal, 20–40 noise range, 40–60 emerging." That is the calibration rule: **anchor so the index's own historical distribution matches the tier language it publishes.**

Breakpoints are hardcoded in each indicator with their generation date so a run costs no API calls. Regenerate annually, or when a source series is re-benchmarked:

```
php bin/calibrate.php            # print the tables, change nothing
php bin/calibrate.php --write    # rewrite the CALIBRATION consts
```

### 3. JOLTS and CES smoothed

Both now compare a 3-month trailing average against the same three months a year earlier. `TimeSeries::smoothedYoyPercentAligned()` anchors the prior window a year back, unlike `smoothedYoyPercent()`, which compares a window to the one immediately before it — only a true year-over-year comparison when the window happens to be exactly a year long.

12-month smoothing was rejected: it would put the earliest-warning indicator half a year behind.

### 4. Soft amplifiers

The Consumer Spending precautionary drag was a three-way boolean gate (saving rate > 8 **and** sentiment < 70 **and** unemployment < 5) switching on a 1.2× multiplier all at once. Each leg is now a ramp reaching full strength at the old threshold. Financial Contagion's unemployment multiplier, credit-card lead boost, and debt/compensation mismatch boost got the same treatment, with anchors matching the old step values.

## Effect

Live reading fell from **56.6 to 45.2**. Indicator by indicator:

| Indicator | Old | New | Why |
|---|---|---|---|
| Labor Share | 1.0 | 0.66 | −2.044 is p10.6, not the deep tail |
| Job Openings | 0.7 | 0.41 | 3-month smoothing: gap +7.16 not +8.50 |
| Financial Contagion | 0.3 | 0.00 | Delinquency and debt service both below their p70 |
| Sector Employment | 0.1 | 0.37 | Exposed sectors historically *outgrow* the control, so a positive gap is unusual |
| Ghost GDP | 0.7 | 0.85 | +2.11pp is near the top of its range |
| Consumer Spending | 0.3 | 0.65 | — |
| M2 Velocity, Median Wage Lag | 0.0 | 0.00 | — |

## What it did not fix

**The Q2→Q3 jump is still large, and is larger under the new method, not smaller.** Restating each published reading with current-vintage data:

| Reading | Published (old method) | Restated (new method) |
|---|---|---|
| Q1 2026 | 29.9 | 14.1 |
| Q2 2026 | 30.4 | 15.2 |
| Q3 2026 | 56.6 | 45.2 |

Old method Q2→Q3: +26.2. New method: +30.0.

The reason is that the fix did what it should. The new scale is quiet in normal conditions, so Q1 and Q2 — genuinely ordinary quarters — dropped to the mid-teens. The current reading is genuinely in the top decile of the index's own history (p92) *[true of the September 2026 vintage only — see below]*. The distance between "ordinary" and "top decile" is large by construction, and no curve reshaping removes it.

The jump is driven by one observation: Labor Share's 4-quarter average YoY went from −1.195 (data through Q1 2026) to −2.044 (through Q2 2026), moving it from roughly p24 to p10.6 of everything since 1948. At 30% weight that is most of the move, and it is a real feature of the data *[as first released. On the December 2026 vintage the same window reads −1.301, about p25, not −2.044]*.

**Revisions hide part of it.** *(This turned out to be the main story, not a footnote.)* The Q2 2026 publish reported its Labor Share window as `97.017 → 96.184`. That same window on current data reads `97.017 → 95.823` — Q1 2026 was revised down by 0.36 index points after publication. Anyone comparing the two published numbers is comparing different vintages of the same quarter.

## Composite smoothing (available, not the headline)

`Index::smoothed()` averages the current reading with the previous quarter's. Across 2001–2026 this cuts volatility without shifting the level:

| | Raw | 2-quarter average |
|---|---|---|
| Median composite | 16.0 | 15.6 |
| Median quarterly move | 4.6 | 3.4 |
| p90 quarterly move | 14.5 | 11.7 |
| Largest quarterly move | 34.4 | 21.1 |

It is computed and shown in the CLI beside the raw score, but the published headline remains the raw quarterly reading. It does not help the Q2→Q3 transition specifically — publications are six months apart, so both readings in the window already contain the new data — and it costs roughly a quarter of warning time on an index whose purpose is early warning. Promote it to the headline only if the raw score keeps whipsawing on data that later proves noise.

*2026-12-24:* that is what happened to Q3, but smoothing would not have caught it. The smoothed Q3 reading on the September vintage was 41.1 against a raw 45.2, because both quarters in the window were computed from the same unrevised figures. Averaging across quarters protects against a noisy observation, not against a whole vintage being off. The headline stays raw.

## What revision did to Q3 (added 2026-12-24)

Between the Q3 publish (2026-09-24) and the Q4 publish (2026-12-24) the source series were revised:

| Series | Revision |
|---|---|
| `W875RX1` real personal income ex-transfers | 2026 months up about 2.4% |
| `DSPIC96` real disposable income | 2026 months up about 1.5% |
| `PSAVERT` saving rate | 2026 months up about 1.5 points (July 3.0 → 4.5) |
| `PRS85006173` labor share | Q1 2026 94.843 → 95.518, Q2 2026 93.446 → 94.126; Q1 2025 97.871 → 96.861, Q2 2025 96.723 → 96.113 |
| `GDPC1` real GDP | Level up about 0.3–0.6% across 2025–2026 |
| JOLTS Professional Services, July 2026 | 1,138K → 1,305K |

Scoring exactly the data coverage Q3 had (each series cut at the last observation available in September) on the December vintage:

| Indicator | Published | Same coverage, revised | Metric |
|---|---|---|---|
| Labor Share | 0.66 | 0.18 | 4Q-avg YoY −2.044 → −1.301 |
| Job Openings | 0.41 | 0.00 | Gap +7.16 pp → +4.40 pp |
| Financial Contagion | 0.00 | 0.00 | — |
| Sector Employment | 0.37 | 0.38 | Gap +0.54 pp → +0.55 pp |
| M2 Velocity | 0.00 | 0.00 | — |
| Ghost GDP | 0.85 | 0.45 | Gap +2.11 pp → +1.25 pp |
| Consumer Spending | 0.65 | 0.31 | Gap +1.52 pp → +0.97 pp |
| Median Wage Lag | 0.00 | 0.00 | — |
| **Composite** | **45.2** | **15.1** | Multiplier 1.09× → none |

Thirty points of the published reading were vintage. Q4 2026 reads 21.2, so like-for-like the index rose about 6 points rather than falling 24.

What this does and does not say about the method:

- **The curves behaved as designed.** No cliff was involved. Four indicators each moved by an amount proportional to how far their inputs were revised, and the inputs were revised a lot. Labor Share's revision was unusually damaging because it raised the recent window and lowered the year-ago window at once, shrinking the YoY from both ends.
- **The published restatement table above mixes vintages.** Q1 at 14.1 and Q2 at 15.2 are September-vintage restatements. On the December vintage, `Index::compute()` at 2026-06-24 gives 14.9. Those rows on the site are left as shown, with a note.
- **The breakpoints did not need regenerating.** A dry run of `bin/calibrate.php --refresh` on the revised history moved them only slightly (Labor Share p30 −1.016 → −1.005, Ghost GDP p82 1.198 → 1.164, Job Openings p82 7.174 → 6.946), worth roughly half a point on the current reading. The consts are unchanged and still dated 2026-09-22. Decades of history dilute a two-year revision.
- **The backtest distribution barely moved.** Raw composite 2001–2026 on the December vintage: median 14.7, p75 26.5, p90 41.5. Today's 21.2 is about p66.
- **What is not fixed:** nothing in the index knows that the most recent quarters are first-release estimates. The backtest is run on fully revised history, so it understates how noisy a live reading is. A reading is provisional until the next one or two confirm it, and the site now says so. Options if this recurs: score real-time vintages from ALFRED to measure the revision error directly, or down-weight the newest quarter in the Labor Share and income windows.

To reproduce the comparison, the September vintage is whatever `.calibration-cache.json` held before a `--refresh`; FRED's ALFRED archive has the same vintages by date.

## A validity problem the backtest exposed

Backtesting the new method over 2001–2026 puts the index at 37–47 through 2021–2023. That period had a genuinely falling labor share and a wide GDP-to-income wedge — but from post-COVID inflation, not AI displacement. **The index cannot distinguish an AI-driven wedge from an inflation-driven one.** Every indicator it reads would look similar under either cause.

This is not a calibration bug and is not fixed here. It is a limit on what the index can claim, and the backtest is the first time it has been visible. Worth addressing before the score is read as evidence of AI displacement specifically — perhaps a real-wage or inflation control indicator, or an explicit caveat on the site.

## Files

- `src/SignalCurve.php` — the interpolation, and `fromPercentiles()`
- `src/Index.php` — wires series to indicators; shared by the live run and the backtest so they cannot drift apart
- `bin/calibrate.php` — regenerates the breakpoints; caches history in `.calibration-cache.json` (gitignored) because BLS enforces a daily quota
- `bin/backtest.php` — replays the composite through history; `--asof=YYYY-MM-DD` reproduces a given publication day
- `src/Composite.php` — fractional breadth and the ramped multiplier
- `src/TimeSeries.php` — `smoothedYoyPercentAligned()`, `sum()`, `upTo()`

## Related

- `docs/signal-calibration-plan.md` — the proposal this implements, including the evidence that prompted it
- `docs/yoy-smoothing.md` — the previous fix, same failure pattern
- `docs/index-methodology.md` — weights and tier definitions
