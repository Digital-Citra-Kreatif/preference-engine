# Preference Engine Simulation Report

Generated with `bin/simulate` on the synthetic 2,000-item library (32-dim clustered embeddings, 71 in-model features matching SPEC §6.3, 8 core attributes) across 50 synthetic users (5 named personas + 45 random sparse users) with logistic temperature `0.35`, `5%` random verdict flips, and `5%` random skips.

---

## 1. Before / After Comparison (v0.1 → Round 2 → Round 3)

| Metric | v0.1 Spec Defaults | Round 2 (MAP + Laplace) | Round 3 (Choice Settlement + Indifference) | Oracle Ceiling |
|---|---:|---:|---:|---:|
| **Cold start size** | 24 | 12 | **12** | 12 |
| **Default acquisition** | `PredictiveVariance` | `CoreInformationGain` | **`CoreInformationGain`** | — |
| **Per-round batch refit** | None (1-pass ADF) | MAP + `1/H_jj` Laplace | **MAP + `1/H_jj` Laplace** | — |
| **Rolling accuracy cards** | All (`learn` + `confirm` + `explore`) | `confirm` + `explore` | **`confirm` + `explore`** | `confirm` + `explore` |
| **Choice settlement rule** | `P(top > 2nd) >= 0.85` or zero-mean | `P(top > 2nd) >= 0.85` or zero-mean | **`P(top > 2nd) >= 0.85`, zero-mean, or indifferent** | — |
| **Convergence rate** | 0.0% | 36.0% | **44.0%** | — |
| **Median swipes (IQR)** | 80.0 (80.0–80.0) | 80.0 (78.0–80.0) | **80.0 (77.0–80.0)** | — |
| **Mean swipes** | 80.0 | 76.9 | **76.8** | — |
| **Mean top-5 precision** | 40.8% | 70.4% | **70.8%** | 77.2% (0%-noise ceiling) |
| **Median top-5 precision** | 40.0% | 80.0% | **80.0%** | — |
| **Rolling predictive accuracy** | 68.9% | 88.9% | **88.2%** | 92.6% (`95.3%` of oracle) |

---

## 2. Choice Settlement & Indifference Maths (Round 3)

### 2.1 Settling without ranking disliked options

For a `Choice` attribute $G$ with $K$ options sorted by posterior mean $\mu_{(1)} \ge \mu_{(2)} \ge \dots \ge \mu_{(K)}$ and diagonal Laplace variances $\sigma_{(1)}^2, \dots, \sigma_{(K)}^2$:

$$P(w_{(1)} > w_{(2)}) = \Phi\!\left(\frac{\mu_{(1)} - \mu_{(2)}}{\sqrt{\sigma_{(1)}^2 + \sigma_{(2)}^2}}\right)$$

The group settles (`AttributeStatus::Settled`) when $P(w_{(1)} > w_{(2)}) \ge \theta_{\text{choice}}$ (`choiceSettledConfidenceThreshold = 0.85`, equivalent to a margin $\ge 1.036\sigma$). Options $(3) \dots (K)$ that the user dislikes do not need ordering among themselves and never block convergence.

### 2.2 Neutral vs exposure-based indifference

A `Choice` attribute resolves as `AttributeStatus::Neutral` in two principled ways:
1. **Zero-mean neutral (`indifferent = false`)**: $\max_k |\mu_k| \le 0.45$ and $\frac{1}{K}\sum_k \sigma_k \le 0.68$.
2. **Exposure-based indifference (`indifferent = true`)**: If the top option still does not separate from the runner-up after every option has had sufficient exposure — specifically, each option's variance shrinkage ratio $r_k = \sigma_k^2 / \sigma_{0,k}^2 \le 0.38$, the group mean shrinkage $\bar{r} \le 0.30$, and (when `SwipeRecord::$features` is supplied) every option has at least `indifferentMinExposures = 5` non-skip exposures with feature value $\ge 0.40$ — the group is marked `AttributeStatus::Neutral` with `indifferent = true` so it stops blocking convergence. Both `AttributeAssessment::$indifferent` and exported `NeutralAttribute::$indifferent` expose this flag.

---

## 3. Round 3 Full Output & False-Convergence Check

Command:
```sh
php bin/simulate --users=50 --items=2000 --oracle --compare-policies --markdown
```

- **Library size**: 2000 synthetic items (clustered 32-dim embeddings, 71 in-model features)
- **Users simulated**: 50 (5 named personas + 45 random users)
- **Convergence rate**: **44.0%** (`33` core choice attributes resolved via indifference across sessions)
- **Swipes to convergence**: median **80.0** (IQR 77.0–80.0, mean 76.8)
- **Top-5 liked feature precision**: mean **70.8%** (median **80.0%**)
- **Early vs late precision**: `<= 60` swipes (`n=1`) = **80.0%** | `> 60` swipes (`n=49`) = **70.6%**
- **Converged vs capped precision**: converged (`n=22`) = **75.5%** | capped (`n=28`) = **67.1%** (no false convergence: converged users are +8.4pp more accurate than capped users)
- **Final rolling predictive accuracy (confirm + explore)**: **88.2%**
- **Oracle predictive accuracy ceiling (confirm + explore)**: **92.6%** (model achieves **95.3%** of oracle)
- **Oracle zero-noise top-5 precision ceiling (0% flips/skips)**: **77.2%** (5%-noise model achieves **91.7%** of noise-free ceiling)

### Meter Calibration (Round 3)

| Meter Bucket | Samples | Mean Meter | Rolling Accuracy | Core Settled Share | Top-5 Precision |
|---|---:|---:|---:|---:|---:|
| 0-25% | 137 | 12.3% | 52.7% | 2.9% | 33.7% |
| 25-50% | 90 | 36.0% | 87.0% | 19.4% | 43.1% |
| 50-75% | 123 | 64.1% | 82.3% | 39.5% | 48.5% |
| 75-100% | 429 | 87.4% | 86.9% | 64.2% | 61.6% |

### Policy Comparison (Round 3)

| Policy | Convergence Rate | Median Swipes | Mean Swipes | Mean Top-5 Precision |
|---|---:|---:|---:|---:|
| active_learning (60/25/15) | 44.0% | 80.0 | 76.8 | 70.8% |
| pure_uncertainty (100/0/0) | 4.0% | 80.0 | 79.2 | 78.8% |
| greedy_confirm (0/100/0) | 2.0% | 80.0 | 80.0 | 50.0% |
| random | 38.0% | 80.0 | 76.8 | 72.0% |

### Named Persona Sample (Round 3)

| User | Converged | Swipes | Top-5 Precision | Rolling Accuracy | Core Settled |
|---|---|---:|---:|---:|---:|
| editorial_serif_lover | no (capped) | 80 | 80.0% | 93.3% | 75.0% |
| dark_techno | yes | 78 | 80.0% | 80.0% | 87.5% |
| warm_minimal | no (capped) | 80 | 80.0% | 93.3% | 75.0% |
| swiss_brutalist | no (capped) | 80 | 60.0% | 86.7% | 62.5% |
| playful_illustrative | yes | 77 | 60.0% | 86.7% | 100.0% |
| random_user_06 | yes | 78 | 80.0% | 80.0% | 87.5% |
| random_user_07 | no (capped) | 80 | 80.0% | 93.3% | 75.0% |
| random_user_08 | no (capped) | 80 | 60.0% | 86.7% | 75.0% |
| random_user_09 | yes | 78 | 40.0% | 86.7% | 87.5% |
| random_user_10 | yes | 66 | 80.0% | 100.0% | 87.5% |

---

## 4. Precision vs Swipes Trade-off Curve (50 Users, 5% Flips, 5% Skips)

Each row is a full independent re-simulation (50 users, 2,000 items, 5% flips, 5% skips, seed `sim-v1`) with only the listed convergence thresholds changed, to find the Pareto frontier between convergence speed and top-5 recovery precision (preferring precision `median top-5 >= 80%` with no false convergence, i.e. converged users at least as accurate as capped users and early stoppers at least as accurate as late ones):

| Threshold Configuration | Converged | Median Swipes | Mean Swipes | Median Top-5 | Mean Top-5 | Early (`<=60`) Top-5 | Late (`>60`) Top-5 | Converged vs Capped Top-5 |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| **`th=0.85`, `exp>=5, maxR<=0.38, meanR<=0.30` (chosen)** | **44%** | **80** | **76.8** | **80%** | **70.8%** | **80.0% (`n=1`)** | **70.6% (`n=49`)** | **75.5% vs 67.1%** |
| `th=0.82`, `exp>=5, maxR<=0.38, meanR<=0.30` | 52% | 75 | 71.2 | **80%** | 69.2% | 77.1% (`n=7`) | 67.9% (`n=43`) | 73.1% vs 65.0% |
| `th=0.83`, `exp>=4, maxR<=0.42, meanR<=0.32` | 62% | 72 | 70.7 | **80%** | 67.6% | 80.0% (`n=4`) | 66.5% (`n=46`) | 69.0% vs 65.3% |
| `th=0.82`, `exp>=4, maxR<=0.42, meanR<=0.32` | 66% | 72 | 69.6 | **80%** | 67.6% | 66.7% (`n=9`) | 67.8% (`n=41`) | 70.9% vs 61.2% |
| `th=0.80`, `exp>=5, maxR<=0.38, meanR<=0.30` | 58% | 74 | 70.3 | 60% | 66.4% | 75.6% (`n=9`) | 64.4% (`n=41`) | 70.3% vs 61.0% |
| `th=0.85`, `exp>=3, maxR<=0.50, meanR<=0.36` | 78% | 66 | 66.1 | 60% | 65.2% | 62.9% (`n=14`) | 66.1% (`n=36`) | 64.6% vs 67.3% (false convergence) |
| `th=0.85`, `exp>=5`, `coreSettledShare=0.75` | 76% | 60 | 60.0 | 60% | 62.0% | 62.2% (`n=27`) | 61.7% (`n=23`) | 62.1% vs 61.7% |
| `th=0.80`, `exp>=3, maxR<=0.55, meanR<=0.40` | 82% | 57 | 56.7 | 60% | 59.6% | 63.8% (`n=32`) | 52.2% (`n=18`) | 60.5% vs 55.6% |

No configuration meets both SPEC §8.9 targets (`median swipes <= 60` and `median top-5 >= 80%`) with no false convergence: every `median <= 60` row drops median top-5 precision from **80% to 60%** and mean precision by 5–11pp, and loosening indifference alone (`exp>=3` at `th=0.85`) converges users who are *less* accurate than capped users (`64.6% vs 67.3%`). The nearest precision-preserving knees (`th=0.82` alone; `th=0.83` with `exp>=4, maxR<=0.42, meanR<=0.32`) keep median precision at **80%** with no false convergence but still sit at median **72–75** swipes for a 1.6–3.2pp mean-precision cost and a deviation from the SPEC §8.7 `0.85` settled-confidence default. Following the precision-first rule, we lock the defaults at `choiceSettledConfidenceThreshold = 0.85`, `indifferentMinExposures = 5`, `indifferentMaxVarianceRatio = 0.38`, `indifferentMeanVarianceRatio = 0.30`: median top-5 precision stays at **80%**, converged users are **+8.4pp** more accurate than capped users, and the single early (`<=60`) converger is at **80.0%** — no false convergence.
