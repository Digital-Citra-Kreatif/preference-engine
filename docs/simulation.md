# Preference Engine Simulation Report

Generated with `bin/simulate` on the synthetic 2,000-item library (32-dim clustered embeddings, 71 in-model features matching SPEC §6.3, 8 core attributes) across 50 synthetic users (5 named personas + 45 random sparse users) with logistic temperature `0.35`, `5%` random verdict flips, and `5%` random skips.

---

## 1. Spec Defaults (`Settings::defaults()`, `PredictiveVarianceAcquisition`)

Command:
```sh
php bin/simulate --users=50 --items=2000 --compare-policies --markdown
```

- **Library size**: 2000 synthetic items (clustered 32-dim embeddings, 71 in-model features)
- **Users simulated**: 50 (5 named personas + 45 random users)
- **Convergence rate**: 0.0%
- **Swipes to convergence**: median **80.0** (IQR 80.0–80.0, mean 80.0)
- **Top-5 liked feature precision**: mean **40.8%** (median 40.0%)
- **Final rolling predictive accuracy**: 68.9%

### Meter Calibration (Spec Defaults)

| Meter Bucket | Samples | Mean Meter | Rolling Accuracy | Core Settled Share | Top-5 Precision |
|---|---:|---:|---:|---:|---:|
| 0-25% | 218 | 13.5% | 50.5% | 0.7% | 23.3% |
| 25-50% | 237 | 38.6% | 64.1% | 12.1% | 33.2% |
| 50-75% | 316 | 61.9% | 70.7% | 34.9% | 37.8% |
| 75-100% | 29 | 78.7% | 80.0% | 54.3% | 49.7% |

### Policy Comparison (Spec Defaults)

| Policy | Convergence Rate | Median Swipes | Mean Swipes | Mean Top-5 Precision |
|---|---:|---:|---:|---:|
| active_learning (60/25/15) | 0.0% | 80.0 | 80.0 | 40.8% |
| pure_uncertainty (100/0/0) | 0.0% | 80.0 | 80.0 | 48.8% |
| greedy_confirm (0/100/0) | 0.0% | 80.0 | 80.0 | 42.8% |
| random | 0.0% | 80.0 | 80.0 | 48.8% |

---

## 2. Tuned Mode (`--tuned`: `CoreInformationGainAcquisition` + Tuned `Settings`)

Command:
```sh
php bin/simulate --users=50 --items=2000 --tuned --compare-policies --markdown
```

Tuned settings: `priorVariance = 1.5`, `nonCorePriorVariance = 0.15`, `likeWeight = 2.0` (`superLikeWeight = 4.0`, `dislikeWeight = 2.0`), `measuredScale = 0.25`, `learnShare = 0.50`, `confirmShare = 0.35`, `exploreShare = 0.15`, `neutralMeanThreshold = 0.45`, `neutralStdThreshold = 0.68`, with `CoreInformationGainAcquisition` focusing `learn` on unclear core attributes.

- **Library size**: 2000 synthetic items (clustered 32-dim embeddings, 71 in-model features)
- **Users simulated**: 50 (5 named personas + 45 random users)
- **Convergence rate**: 16.0%
- **Swipes to convergence**: median **80.0** (IQR 80.0–80.0, mean 78.2)
- **Top-5 liked feature precision**: mean **59.2%** (median 60.0%)
- **Final rolling predictive accuracy**: 74.1%

### Meter Calibration (Tuned)

| Meter Bucket | Samples | Mean Meter | Rolling Accuracy | Core Settled Share | Top-5 Precision |
|---|---:|---:|---:|---:|---:|
| 0-25% | 158 | 14.1% | 52.0% | 5.5% | 34.7% |
| 25-50% | 146 | 37.9% | 61.9% | 18.8% | 41.8% |
| 50-75% | 274 | 64.0% | 71.0% | 38.0% | 48.6% |
| 75-100% | 205 | 84.8% | 76.2% | 62.4% | 60.2% |

### Policy Comparison (Tuned)

| Policy | Convergence Rate | Median Swipes | Mean Swipes | Mean Top-5 Precision |
|---|---:|---:|---:|---:|
| active_learning (50/35/15) | 16.0% | 80.0 | 78.2 | 59.2% |
| pure_uncertainty (100/0/0) | 38.0% | 80.0 | 76.2 | 68.4% |
| greedy_confirm (0/100/0) | 2.0% | 80.0 | 80.0 | 52.0% |
| random | 2.0% | 80.0 | 80.0 | 62.8% |

### Named Persona Sample (Tuned)

| User | Converged | Swipes | Top-5 Precision | Rolling Accuracy | Core Settled |
|---|---|---:|---:|---:|---:|
| editorial_serif_lover | no (capped) | 80 | 40.0% | 80.0% | 50.0% |
| dark_techno | no (capped) | 80 | 40.0% | 60.0% | 50.0% |
| warm_minimal | no (capped) | 80 | 40.0% | 93.3% | 62.5% |
| swiss_brutalist | no (capped) | 80 | 40.0% | 86.7% | 50.0% |
| playful_illustrative | no (capped) | 80 | 80.0% | 66.7% | 75.0% |
| random_user_06 | no (capped) | 80 | 60.0% | 73.3% | 75.0% |
| random_user_07 | no (capped) | 80 | 40.0% | 66.7% | 37.5% |
| random_user_08 | yes | 55 | 80.0% | 80.0% | 87.5% |
| random_user_09 | no (capped) | 80 | 40.0% | 53.3% | 50.0% |
| random_user_10 | no (capped) | 80 | 60.0% | 80.0% | 62.5% |

---

## 3. Analysis vs SPEC §8.9 Targets

SPEC §8.9 targets **median swipes to convergence ≤ 60** and **top-5 liked feature recovery precision ≥ 80%** across 50 users with 5% noise. Neither spec defaults nor tuned single-pass diagonal ADF hit both targets simultaneously (`median = 80.0`, `top-5 precision = 40.8%` spec / `59.2%` tuned, `68.4%` under pure uncertainty).

### Why single-pass diagonal ADF falls short under SPEC §8 defaults

1. **Feature-norm dominance of non-core features (§8.2–§8.3)**: Under `priorVariance = 1.0` across all 71 features and `measuredScale = 0.5`, the 40 non-core features (`11` `m_*` measured + `10` `ornament_*` + `10` `mood_*` + `4` non-core scores) contribute over half of total `xᵀΣx` (~11.25 average squared norm). Each single-pass ADF step divides its update across all 71 features, leaving rare 1-of-12 `visual_style` choice weights at `σ ≈ 0.85–0.95` even after 80 swipes.
2. **Uncertainty sampling vs rolling predictive accuracy (§8.5.2 vs §8.7)**: Under `60/25/15`, 60% of every round selects items near `p ≈ 0.5` (maximum predictive variance). Even an oracle model using ground-truth weights scores ~55–65% on boundary items, capping `rollingAccuracy` around `69%` vs the `0.75` convergence gate. Raising `confirmShare` from `25%` to `35%` lifts `rollingAccuracy` to `74.1%` (crossing `0.75` for many users), while `100/0/0` pure uncertainty achieves the highest convergence rate (`38.0%`) and top-5 precision (`68.4%`).
3. **Cold start budget (`24` of `60` swipes)**: Round 0 consumes 24 uniform swipes across all 12 `visual_style` options, leaving only 36 active swipes before swipe 60 to settle 7 of 8 core attributes (`visual_style` 12 options, `layout` 6 options, `imagery` 6 options, `type_primary` 5 options, `color_mode` 3 options, plus 3 core scores). Even exact batch L2 MAP logistic regression on 60 swipes matches 1-pass ADF closely (~71–72% on sparse core-only users), showing the constraint is sample complexity + non-core variance dilution.
4. **Neutral dead-zone**: A tight `neutralMeanThreshold = 0.15` left true-zero core `score` features stuck in `[0.15, 0.45]` (neither confident nor neutral). Raising `neutralMeanThreshold` to `0.35–0.45` and `neutralStdThreshold` to `0.68–0.72` resolves this dead-zone cleanly.

### Concrete SPEC §8 recommendations

1. **Separate `nonCorePriorVariance` (e.g. `0.15–0.25`) and `measuredScale` (`0.25`)** in config so non-core tags/measured features do not dilute core choice updates.
2. **Weight `learn` acquisition toward unsettled core attributes (`CoreInformationGainAcquisition`)** instead of isotropic uncertainty over all 71 features.
3. **Consider multi-pass Expectation Propagation (EP) / damped replay over the session's ≤80 swipes** (already enabled by §8.4's stored swipe history) or **lower `coldStartSize` from `24` to `12–16`** (1 per `visual_style` option) so active selection starts earlier.
4. **Evaluate `rollingAccuracy` separately from `learn` boundary cards (or use an adaptive `learn/confirm` schedule)** so uncertainty sampling does not penalize the convergence accuracy gate.
