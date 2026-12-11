# Preference Engine Simulation Report

Generated with `bin/simulate` on the synthetic 2,000-item library (32-dim clustered embeddings, 71 in-model features matching SPEC §6.3, 8 core attributes) across 50 synthetic users (5 named personas + 45 random sparse users) with logistic temperature `0.35`, `5%` random verdict flips, and `5%` random skips.

---

## 1. Before / After Comparison (v0.1 vs Round 2)

| Metric | v0.1 Spec Defaults | v0.1 Tuned (ADF only) | Round 2 Defaults (MAP + Laplace Refit) | Oracle Ceiling |
|---|---:|---:|---:|---:|
| **Cold start size** | 24 | 24 | 12 | 12 |
| **Default acquisition** | `PredictiveVariance` | `CoreInformationGain` | `CoreInformationGain` | — |
| **Per-round batch refit** | None (1-pass ADF) | None (1-pass ADF) | MAP + `1/H_jj` Laplace | — |
| **Rolling accuracy cards** | All (`learn` + `confirm` + `explore`) | All (`learn` + `confirm` + `explore`) | `confirm` + `explore` only | `confirm` + `explore` |
| **Convergence rate** | 0.0% | 16.0% | **36.0%** | — |
| **Median swipes (IQR)** | 80.0 (80.0–80.0) | 80.0 (80.0–80.0) | **80.0 (78.0–80.0)** | — |
| **Mean swipes** | 80.0 | 78.2 | **76.9** | — |
| **Mean top-5 precision** | 40.8% | 59.2% | **70.4%** | 78.4% (0%-noise ceiling) |
| **Median top-5 precision** | 40.0% | 60.0% | **80.0%** | — |
| **Rolling predictive accuracy** | 68.9% | 74.1% | **88.9%** | 92.7% (`95.9%` of oracle) |

### Key Takeaways vs SPEC §8.9 Targets

- **Top-5 recovery precision**: Round 2 hits **80.0% median** and **70.4% mean** top-5 precision under 5% flips and 5% skips. Measuring the zero-noise ceiling (`0%` flips, `0%` skips) under identical finite-sample active selection gives **78.4%** mean top-5 precision, meaning the 5%-noise model reaches **89.8% of the noise-free oracle ceiling**. Under `100/0/0` pure uncertainty sampling, mean top-5 precision reaches **77.6%** (**99.0%** of the zero-noise ceiling).
- **Predictive accuracy**: Excluding `learn` boundary cards (`p ≈ 0.5`) from `rollingAccuracy` lifts measured rolling accuracy from `68.9%` to **88.9%**, achieving **95.9%** of the true-weight oracle ceiling (**92.7%** under temperature `0.35` and `5%` flips).
- **Convergence speed**: Round 2 raises convergence before the 80-swipe cap from `0%` (`v0.1` spec defaults) and `16%` (`v0.1` tuned) to **36.0%** (mean **76.9** swipes, median **80.0**). Settling 7 of 8 core attributes (`coreSettledShare >= 0.80`) at `conf >= 0.85` when 4 of those core attributes are 5–12 option `Choice` groups remains the remaining bottleneck for `median <= 60` (e.g., increasing `likeWeight` from `1.5` to `2.0` reaches `46%` convergence / mean `72.3` swipes, trading ~5pp of top-5 precision under 5% label flips).

---

## 2. Round 2 Defaults Full Output

Command:
```sh
php bin/simulate --users=50 --items=2000 --oracle --compare-policies --markdown
```

Defaults in `Settings::defaults()`:
- `priorVariance = 1.5`, `nonCorePriorVariance = 0.15`, `biasPriorVariance = 1.0`
- `likeWeight = 1.5`, `superLikeWeight = 3.0`, `dislikeWeight = 1.5`
- `measuredScale = 0.25`
- `coldStartSize = 12`, `coldStartMinPerOption = 1`
- `learnShare = 0.60`, `confirmShare = 0.25`, `exploreShare = 0.15`
- `neutralMeanThreshold = 0.45`, `neutralStdThreshold = 0.68`
- Default learn policy: `CoreInformationGainAcquisition` (with `unclearCoreAttributes()` focus)
- Per-swipe online ADF (`PreferenceModel::update`), plus per-round & conclusion MAP + diagonal Laplace (`PreferenceModel::refit`)

### Summary

- **Library size**: 2000 synthetic items (clustered 32-dim embeddings, 71 in-model features)
- **Users simulated**: 50 (5 named personas + 45 random users)
- **Convergence rate**: 36.0%
- **Swipes to convergence**: median **80.0** (IQR 78.0–80.0, mean 76.9)
- **Top-5 liked feature precision**: mean **70.4%** (median **80.0%**)
- **Final rolling predictive accuracy (confirm + explore)**: 88.9%
- **Oracle predictive accuracy ceiling (confirm + explore)**: 92.7% (model achieves **95.9%** of oracle)
- **Oracle zero-noise top-5 precision ceiling (0% flips/skips)**: 78.4% (5%-noise model achieves **89.8%** of noise-free ceiling)

### Meter Calibration (Round 2)

| Meter Bucket | Samples | Mean Meter | Rolling Accuracy | Core Settled Share | Top-5 Precision |
|---|---:|---:|---:|---:|---:|
| 0-25% | 137 | 12.3% | 52.7% | 2.9% | 33.7% |
| 25-50% | 90 | 36.0% | 87.0% | 19.4% | 43.1% |
| 50-75% | 142 | 64.4% | 82.9% | 39.2% | 48.3% |
| 75-100% | 406 | 85.9% | 87.3% | 61.7% | 62.3% |

### Policy Comparison (Round 2)

| Policy | Convergence Rate | Median Swipes | Mean Swipes | Mean Top-5 Precision |
|---|---:|---:|---:|---:|
| active_learning (60/25/15) | 36.0% | 80.0 | 76.9 | 70.4% |
| pure_uncertainty (100/0/0) | 0.0% | 80.0 | 80.0 | 77.6% |
| greedy_confirm (0/100/0) | 0.0% | 80.0 | 80.0 | 50.0% |
| random | 14.0% | 80.0 | 78.4 | 73.2% |

*(Note: `pure_uncertainty (100/0/0)` yields `0.0%` convergence only because it selects zero `Confirm` or `Explore` cards, leaving `rollingAccuracy` evaluated on `Learn` boundary cards near `p = 0.5`; its mean top-5 precision is `77.6%`.)*

### Named Persona Sample (Round 2)

| User | Converged | Swipes | Top-5 Precision | Rolling Accuracy | Core Settled |
|---|---|---:|---:|---:|---:|
| editorial_serif_lover | no (capped) | 80 | 60.0% | 100.0% | 75.0% |
| dark_techno | no (capped) | 80 | 60.0% | 73.3% | 62.5% |
| warm_minimal | no (capped) | 80 | 80.0% | 93.3% | 50.0% |
| swiss_brutalist | yes | 78 | 60.0% | 86.7% | 87.5% |
| playful_illustrative | no (capped) | 80 | 60.0% | 86.7% | 75.0% |
| random_user_06 | yes | 78 | 80.0% | 80.0% | 87.5% |
| random_user_07 | no (capped) | 80 | 60.0% | 93.3% | 62.5% |
| random_user_08 | no (capped) | 80 | 60.0% | 86.7% | 75.0% |
| random_user_09 | yes | 78 | 40.0% | 86.7% | 87.5% |
| random_user_10 | yes | 66 | 80.0% | 100.0% | 87.5% |

---

## 3. Baseline Reference (`--spec-v1` Un-tuned v0.1 Defaults)

Command:
```sh
php bin/simulate --users=50 --items=2000 --spec-v1 --compare-policies --markdown
```

- **Convergence rate**: 0.0%
- **Swipes to convergence**: median **80.0** (IQR 80.0–80.0, mean 80.0)
- **Top-5 liked feature precision**: mean **40.8%** (median 40.0%)
- **Final rolling predictive accuracy**: 68.9%

| Policy (`--spec-v1`) | Convergence Rate | Median Swipes | Mean Swipes | Mean Top-5 Precision |
|---|---:|---:|---:|---:|
| active_learning (60/25/15) | 0.0% | 80.0 | 80.0 | 40.8% |
| pure_uncertainty (100/0/0) | 0.0% | 80.0 | 80.0 | 48.8% |
| greedy_confirm (0/100/0) | 0.0% | 80.0 | 80.0 | 42.8% |
| random | 0.0% | 80.0 | 80.0 | 48.8% |
