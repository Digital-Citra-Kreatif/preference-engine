# taste-lab/preference-engine

Framework-free PHP 8.4 library for online Bayesian preference learning, active-learning item selection, convergence assessment, and taste profile export.

Items, features, and groups are completely domain-agnostic — the library has no dependency on Laravel, databases, HTTP, or any Taste Lab application concepts.

---

## How the maths works (in plain words)

1. **Feature space (`FeatureSpace` / `FeatureVector`)**
   Each item is converted into a numeric feature vector:
   - **Choice** attributes (e.g. 1-of-k categories with soft probabilities) expand into $k$ features in $[0, 1]$.
   - **Score** attributes (e.g. 1–5 scales) normalize to $[-1, 1]$.
   - **Tag** attributes (probabilities $P(\text{yes})$) center to $[-0.5, 0.5]$.
   - **Measured** attributes are z-scored, clipped to $[-3, 3]$, and scaled ($\times 0.25$ by default so dense measured columns do not dominate sparse core preferences).
   - A constant **bias** feature ($1.0$) captures overall like-rate baseline.

2. **Preference model (`PreferenceModel` / `Posterior`)**
   The model tracks a **diagonal Gaussian belief** over user feature weights: every feature has a mean $\mu_i$ (how strongly the user likes/dislikes it) and a variance $\sigma_i^2$ (how uncertain the model still is). Core features start with prior variance `1.5` and non-core features with `0.15` (`nonCorePriorVariance`).
   - **Prediction**: Given item vector $x$, the linear score $z = w^\top x$ is Gaussian with mean $m = \mu^\top x$ and variance $v = \sum_i \sigma_i^2 x_i^2$. Using 25-point Gauss-Hermite quadrature, `predict()` integrates $\sigma(z)$ over $\mathcal{N}(m, v)$ to return both the expected like probability $\mathbb{E}[\sigma(z)]$ and predictive variance $\operatorname{Var}(\sigma(z))$.
   - **Per-swipe online update (ADF)**: When the user gives a verdict (`like`, `super_like` with double weight, `dislike`, or `skip` with no update), the model computes the 1D posterior mean and variance of $z$ under the weighted logistic likelihood $\sigma(s z)^\alpha$ via Gauss-Hermite quadrature, then projects that moment change back onto every active feature's $(\mu_i, \sigma_i^2)$. Because logistic likelihoods are log-concave, variances stay strictly positive.
   - **Per-round & conclusion batch refit (`refit()`)**: Online ADF is fast per swipe (`O(D)`), but single-pass updates can underfit correlated attributes. At the end of each round and on session conclusion, `PreferenceModel::refit($prior, $observations, $initialGuess)` maximizes the exact strictly concave log-posterior over all stored session swipes (`SwipeObservation[]`) via damped Cholesky-Newton MAP, then sets diagonal Laplace variances $1 / H_{jj}$ at the optimum $w^*$. This is order-invariant and takes ~2–4 ms for $\le 80$ swipes.
   - **Focused updates**: Reason chips or parsed comment signals mask out all features except the target attribute/group (`updateFocused`), updating only those weights.
   - **Undo & replay**: `Posterior` is immutable and JSON-serializable with a `feature_space_hash`. Storing `posterior_before` gives exact single-step undo; `Posterior::alignTo()` carries an older session's belief across schema updates.

3. **Cold start & active selection (`ColdStart`, `Selector`)**
   - **Cold start (Round 0)**: Picks `coldStartSize` (default `12`) items ensuring `coldStartMinPerOption` (`1`) per option of the stratification choice attribute (preferring the top 30% by quality score when supplied), fills remaining slots via **k-center greedy** on embeddings, and shuffles deterministically with a seeded `Random\Randomizer`.
   - **Later rounds**: Subsamples large pools (`400` highest-scoring + `400` random), then fills a round of `10` with `60%` **learn** (`CoreInformationGainAcquisition` by default, prioritizing unclear core attributes and leading contenders), `25%` **confirm** (highest predicted like probability), and `15%` **explore** (least-seen clusters from spherical k-means++ with $k = 24$). Diversity rejects any item with embedding cosine $\ge 0.90$ against already-picked cards in the round, and `confirm` cards are spaced at least every `4` positions.
   - **Targeted rounds**: Passing `focus` groups in `SelectionPolicy` restricts the `learn` acquisition variance to those features.

4. **Convergence (`Convergence`)**
   - For scalar features (`score`/`tag`/`measured`), confidence is $\Phi(|\mu|/\sigma)$.
   - For `choice` groups sorted descending ($\mu_{(1)} \ge \mu_{(2)} \ge \dots \ge \mu_{(K)}$), confidence is $P(\text{top} > \text{second}) = \Phi\left(\frac{\mu_{(1)} - \mu_{(2)}}{\sqrt{\sigma_{(1)}^2 + \sigma_{(2)}^2}}\right) \ge 0.85$ (`choiceSettledConfidenceThreshold`). Disliked options $(3)\dots(K)$ do not need ordering among themselves.
   - An attribute is **resolved** when settled by confidence, confidently **neutral** ($|\mu| \le 0.45$ and $\sigma \le 0.68$), or — for a `choice` group — marked **indifferent** (`indifferent = true`) after sufficient exposures across all options (`var / priorVar <= 0.38`, group mean `var / priorVar <= 0.30`, and `>= 5` exposures per option when `SwipeRecord::$features` is provided) without top-vs-runner-up separation.
   - **Predictive accuracy**: `rollingAccuracy` over the last `15` non-skip swipes evaluates **confirm** and **explore** cards (excluding `learn` boundary cards near `p = 0.5`, with fallback to non-learn cards if no confirm/explore cards exist yet).
   - **Converged** when `nonSkipSwipes >= 30`, $\ge 80\%$ of core attributes are resolved, and `rollingAccuracy >= 0.75`. Caps at `80` total swipes and flags `mixed_taste` if accuracy stays $< 0.60$ after `50` swipes.

5. **Profile export & overrides (`ProfileExporter`, `FeatureOverride`)**
   Applies manual overrides (`Like`/`Dislike` sets mean to $\pm\text{strength}$ and variance to `0.05`; `Neutral` sets mean `0` and variance `0.05`), then categorizes all model attributes into sorted `likes`, `dislikes`, `neutral` (exposing `NeutralAttribute::$indifferent` for exposure-resolved indifferent choice groups), and `unclear`, returning the `effectivePosterior` for downstream generation or cross-project inheritance (`Posterior::inherit()`).

---

## Quick Usage

```php
use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Convergence\Convergence;
use TasteLab\PreferenceEngine\Convergence\SwipeRecord;
use TasteLab\PreferenceEngine\Export\ProfileExporter;
use TasteLab\PreferenceEngine\Feature\AttributeDefinition;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Model\FeatureOverride;
use TasteLab\PreferenceEngine\Model\Posterior;
use TasteLab\PreferenceEngine\Model\PreferenceModel;
use TasteLab\PreferenceEngine\Model\SwipeObservation;
use TasteLab\PreferenceEngine\Model\Verdict;
use TasteLab\PreferenceEngine\Selection\ColdStart;
use TasteLab\PreferenceEngine\Selection\SelectionPolicy;
use TasteLab\PreferenceEngine\Selection\SelectionRole;
use TasteLab\PreferenceEngine\Selection\Selector;
use TasteLab\PreferenceEngine\Support\Math;

$settings = Settings::defaults();

$space = new FeatureSpace([
    AttributeDefinition::choice('style', 'style', ['minimal', 'editorial', 'brutalist'], core: true),
    AttributeDefinition::score('density', 'layout', core: true),
    AttributeDefinition::tag('ornament_gradients', 'detail'),
]);

$model = new PreferenceModel($settings);
$coldStart = new ColdStart($settings);
$selector = new Selector($settings, space: $space); // defaults to CoreInformationGainAcquisition
$convergence = new Convergence($settings);
$exporter = new ProfileExporter($settings);

$rng = Math::deterministicRandomizer('session-seed-1');
$prior = Posterior::initial($space, $settings);
$posterior = $prior;

// Cold start round (12 items by default)
$round = $coldStart->firstRound($items, $space, rng: $rng);

// Per-swipe ADF update inside a round
$prediction = $model->predict($posterior, $item->features());
$posteriorBefore = $posterior; // save for undo
$posterior = $model->update($posterior, $item->features(), Verdict::Like);
$observations[] = new SwipeObservation($item->features(), Verdict::Like);

// Optional focused chip update
$posterior = $model->updateFocused($posterior, $item->features(), $space, Verdict::Like, ['style']);

// End of round (and on conclusion): batch MAP + diagonal Laplace refit
$posterior = $model->refit($prior, $observations, $posterior);

// Next round with optional focus groups
$nextRound = $selector->nextRoundDetailed(
    $posterior,
    $items,
    $seenItems,
    SelectionPolicy::fromSettings($settings, focus: ['density']),
    $rng,
);

// Assess convergence (pass selection role so learn boundary cards are excluded from rolling accuracy)
$report = $convergence->assess($posterior, $space, [
    new SwipeRecord(Verdict::Like, $prediction->probability, round: 1, role: SelectionRole::Confirm),
]);

// Export with manual overrides
$profile = $exporter->export($posterior, $space, [
    FeatureOverride::dislike('ornament_gradients', strength: 1.0),
]);
```

---

## Development, Testing & Simulation

Requirements: PHP 8.4+, Composer.

```sh
composer install
composer test       # Pest 4 unit + fixed-seed simulation regression suite
composer lint       # Laravel Pint style check
composer analyse    # PHPStan level 8 static analysis
```

### Simulation CLI (`bin/simulate`)

```sh
# Round 3 defaults (50 users, 2,000 items, 5% flips, 5% skips, oracle ceiling & policy comparison)
php bin/simulate --users=50 --items=2000 --oracle --compare-policies

# Legacy v0.1 un-tuned spec defaults for comparison
php bin/simulate --users=50 --items=2000 --spec-v1 --compare-policies
```

See [docs/simulation.md](docs/simulation.md) for the before/after v0.1 → Round 2 → Round 3 benchmark results, choice settlement/indifference maths, oracle ceilings, meter calibration, policy comparison, and the precision-vs-swipes trade-off curve.
