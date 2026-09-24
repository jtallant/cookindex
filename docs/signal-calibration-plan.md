# Signal calibration — plan to fix step-function jumps

Status: **proposed, not implemented.** Written 2026-09-19 after the Q3 2026 data pull.

## The trigger

The composite went from **30.4 (Q2 2026) to 56.6 (Q3 2026)** on the same methodology. A 26-point quarter-over-quarter move on an index that describes itself as "directional, not precise" needs explaining. This is the second time a large jump has forced a methodology review — see `docs/yoy-smoothing.md` for the first. That memo explicitly deferred the fix proposed here:

> Not changing this yet, but flagging: a continuous interpolation between thresholds (or a smoother piecewise-linear curve) would prevent step-function score jumps. Worth revisiting if the index ever shows another sharp move that's hard to defend.

## Where the 26 points came from

| Source | Points | Input change |
|---|---|---|
| Labor Share signal 0.7 → 1.0 | +9.0 | 4Q-avg YoY delta −0.834 → −2.044; crossed the `> 1.0 beyond baseline` bucket edge |
| Job Openings signal 0.0 → 0.7 | +10.5 | Single-month divergence −0.30 → +8.50 pp |
| Ghost GDP 0.4 → 0.7, Consumer Spending 0.1 → 0.3 | +4.0 | Real personal income ex-transfers growth stalled to +0.16% |
| Convergence multiplier 1.00 → 1.05 | +2.7 | Fourth indicator reached exactly 0.3 |

## What the inputs look like against their own history

### Labor Share (`PRS85006173`, 4Q-avg YoY delta, 311 quarters since 1948-Q4)

| Percentile | Delta |
|---|---|
| p01 | −3.30 |
| p05 | −2.57 |
| p10 | −2.07 |
| p25 | −1.30 |
| p50 | −0.10 |
| p75 | +0.73 |
| p90 | +1.60 |

- Current reading −2.044 sits at the **10.6th percentile** — worse than 89% of all quarters on record. It is a genuinely bad reading.
- The current signal-1.0 threshold (delta < −1.2, i.e. acceleration < −1.0 beyond the −0.2 baseline) has fired in **82 of 311 quarters (26%)**. Episodes include 1962, 1976, 1984, 1990, 2003, 2010, 2023. A "crisis-level" signal that fires one year in four is not calibrated to mean crisis-level.
- The historical baseline of −0.2/yr in `LaborShare.php` is close to the empirical median (−0.10). Fine as-is.
- Last 8 quarters of the metric: −0.01, +0.34, +0.50, +0.56, +0.29, −0.19, −1.20, **−2.04**. The turn is real and steep.
- Side note: the Q1 2025 spike (97.871) that `yoy-smoothing.md` identified as an outlier is now in the *prior* window, inflating the base. Median-of-4 instead of mean-of-4 gives −1.55 instead of −2.04.

### Job Openings divergence (control YoY − exposed YoY, pp; positive = AI-exposed sectors lagging; 221 months since 2008)

| | Single-month (current code) | 3-month average |
|---|---|---|
| p50 | +0.82 | +1.19 |
| p75 | +6.83 | +5.99 |
| p90 | +12.86 | +9.13 |
| p95 | +15.59 | +11.15 |
| p99 | +18.24 | +13.48 |
| **Mean abs month-to-month change** | **8.40 pp** | **3.42 pp** |

- The single-month metric's typical monthly move (8.4 pp) is the same size as the whole Q2→Q3 swing. Over the last 18 months it ranged from −9.8 to +11.5.
- Q2 landed on March 2026 (−4.06 → signal 0). Q3 landed on July 2026 (+8.50 → signal 0.7). Had Q2 been pulled one month later (April: −0.83) or Q3 one month earlier (June: +3.78 → 0.5), the story changes.
- 3M-averaged July reads +7.16 — roughly the 80th percentile. Elevated and real, but not zero-to-strong.
- The latest JOLTS month is always preliminary and gets revised the following month. Single-point scoring means every reading is scored on preliminary data.

Recent months, both methods:

| Month | Single | 3M-avg |
|---|---|---|
| 2026-02 | −9.40 | +1.96 |
| 2026-03 | −4.06 | −3.12 |
| 2026-04 | −0.83 | −4.84 |
| 2026-05 | +9.13 | +1.56 |
| 2026-06 | +3.78 | +4.02 |
| 2026-07 | +8.50 | +7.16 |

## Diagnosis

Three defects, in order of impact:

1. **Step-function signal buckets.** Every indicator maps a continuous input to a discrete signal (0 / 0.1 / 0.3 / 0.5 / 0.7 / 0.9 / 1.0 or similar). At 30% weight, one Labor Share bucket step is ~9 composite points. The convergence gate (`activeCount >= 4`) is another cliff worth up to ~5 points.
2. **Thresholds are guesses, not calibrated.** The site already admits this ("calibration estimates … not derived from the paper"). The labor share saturation point fires in 26% of history. The tier language (80–100 = "crisis-level") implies rarity the thresholds don't deliver.
3. **JOLTS and CES were never smoothed.** `yoy-smoothing.md` switched Labor Share, Ghost GDP, and Consumer Spending to trailing-window averages but left the two monthly BLS series on single-point YoY. JOLTS is the noisiest series in the index.

## The plan

No re-weighting. Weights encode the thesis; changing them to dampen a move is fitting the formula to a desired output.

### 1. Continuous signal curves (all 8 indicators + convergence)

Replace bucket lookups with piecewise-linear interpolation. As a first step, interpolate through the *existing* bucket edges so nothing recalibrates yet — this isolates the "remove cliffs" change from the "recalibrate" change and lets us measure each separately.

For the convergence gate, replace the hard count with a ramp. Suggested: each indicator contributes `clamp((signal − 0.2) / 0.2, 0, 1)` to a fractional "breadth" score; multiplier = `1 + 0.05 × max(0, breadth − 3)`, capped at 1.15. An indicator at 0.3 counts as half-active instead of flipping the multiplier on.

### 2. Calibrate the scale to history

For each indicator's raw metric, compute the empirical distribution over the full available series and define:

- signal **0.0** at the historical **median**
- signal **1.0** at the historical **5th percentile** (or 95th, for metrics where high = bad)
- linear ramp between

This makes the composite tiers literally mean what they say: 80–100 = "worse than ~95% of everything on record." It replaces hand-tuned numbers with an auditable rule.

Implementation notes:

- Precompute breakpoints with a generator script (`bin/calibrate.php` or similar) and **hardcode them** in each indicator class with the generation date. Do not fetch 75 years of data on every run. Refresh annually or when a series is re-benchmarked.
- Publish the percentile tables in `docs/signal-calibration.md` so anyone can check them.
- Series with short history (JOLTS from 2000-12, ECI subsectors) get calibrated on what exists; note it.
- Open question: whether to calibrate Labor Share on the full 1948→ series or post-1980 only. The full series includes the 1950s–70s when labor share was rising; post-1980 is the secular-decline regime the paper is about. Recommend full series for the median (it's close to the −0.2 baseline either way) and check that the p05 doesn't move much between the two.
- Open question: mean-of-4 vs median-of-4 for the smoothed windows. Median is more robust to the single-quarter outliers that motivated smoothing in the first place. Decide after seeing how much it changes historical percentiles.

Rough effect on the two big movers: Labor Share today scores ~0.88 instead of 1.0; Q2 would have scored ~0.4 instead of 0.7. Job Openings on the 3M-avg metric scores ~0.65 instead of 0.7.

### 3. Smooth JOLTS and CES

Use a 3-month trailing average vs. the same 3 months one year earlier for `JobOpenings.php` and `SectorEmployment.php`. This is the monthly analog of the 4Q rule already applied to quarterly series. 12-month smoothing was considered and rejected — it would make the "earliest signal" indicator lag by half a year.

Add `TimeSeries::smoothedYoyPercentAligned(int $n)` or equivalent: average of last `n` observations vs. average of the `n` observations ending 12 months earlier (not the `n` immediately preceding, which is what `smoothedYoyPercent` does — that's a 4Q-vs-prior-4Q construction that only equals YoY when `n` = 4 quarters or 12 months).

### 4. (Optional) Headline a smoothed composite

Publish a 2-quarter average of the composite as the headline, with the raw quarterly reading alongside. **This is the only item that would actually cap quarter-to-quarter moves**, and it does so by delaying, not by being more accurate. Recommend deferring until 1–3 are in and we've seen one more quarter. If the index keeps whipsawing after cliffs and noise are removed, revisit.

## What this will not do

It will not bring Q3 back to the 30s. Rough re-score under items 1–3: **Q3 ≈ low 50s, Q2 ≈ low 20s.** (Estimate — percentiles computed only for Labor Share and Job Openings so far; Ghost GDP, Consumer Spending, Financial Contagion, M2V, Sector Employment, Median Wage Lag still need theirs.)

The data moved. The central variable fell into its worst decile and the smoothed hiring gap reached its top quintile in the same quarter. An index that didn't respond to that would be broken in the other direction. What the fix does: removes cliffs, ties the scale to history instead of guesses, and stops single noisy months from deciding a reading. If Q4 gives the move back, the new curves will give it back smoothly.

## Sequencing

1. Item 1 (continuous curves through existing edges) — small, mechanical, testable. Re-run Q3; record the delta attributable to cliff removal alone.
2. Item 3 (JOLTS/CES smoothing) — small. Re-run; record delta.
3. Item 2 (historical calibration) — the real work. Generator script, percentile tables, hardcoded breakpoints, doc.
4. Back-compute Q2 2026 under the new method (approximate — current data vintage, not the vintage at publish time; note revisions) so the homepage can show an honest Q2→Q3 delta.
5. Bundle with the Q3 publish as a methodology change, the same way Q2 bundled the smoothing change. Update the "How precise is the score?" note and `docs/index-methodology.md`.
6. Tests: each indicator gets a monotonicity test (worse input → signal never decreases) and a continuity test (input ±ε → signal changes by at most ~ε × slope). Composite gets a test that no single indicator can move it more than `weight × 100 × Δsignal`.

## Related

- `docs/yoy-smoothing.md` — first methodology fix, same failure pattern
- `docs/index-methodology.md` — weights and tier definitions
- `docs/history/q2-2026.md`, `docs/history/q1-2026.md` — readings under the old method
