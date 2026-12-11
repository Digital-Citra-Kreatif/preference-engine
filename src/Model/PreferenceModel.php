<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Model;

use InvalidArgumentException;
use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Feature\FeatureVector;
use TasteLab\PreferenceEngine\Support\Math;

/**
 * Online Bayesian logistic regression via diagonal Gaussian Assumed Density Filtering (ADF).
 */
final readonly class PreferenceModel
{
    public Settings $settings;

    public function __construct(?Settings $settings = null)
    {
        $this->settings = $settings ?? Settings::defaults();
    }

    public function update(
        Posterior $posterior,
        FeatureVector $features,
        Verdict $verdict,
        ?float $weight = null,
    ): Posterior {
        $this->assertCompatible($posterior, $features);

        if ($verdict === Verdict::Skip) {
            return $posterior;
        }

        $effectiveWeight = $weight ?? match ($verdict) {
            Verdict::Like => $this->settings->likeWeight,
            Verdict::SuperLike => $this->settings->superLikeWeight,
            Verdict::Dislike => $this->settings->dislikeWeight,
        };

        if ($effectiveWeight <= 0.0) {
            return $posterior;
        }

        $sign = $verdict->isPositive() ? 1.0 : -1.0;

        return $this->adfStep($posterior, $features->values(), $sign, $effectiveWeight);
    }

    /**
     * Apply a focused update restricted to the specified attributes/groups/features (other features masked out).
     *
     * @param  list<string>  $focusTargets
     */
    public function updateFocused(
        Posterior $posterior,
        FeatureVector $features,
        FeatureSpace $space,
        Verdict $verdict,
        array $focusTargets,
        ?float $weight = null,
    ): Posterior {
        $indices = $space->focusMask($focusTargets);

        if ($indices === []) {
            return $posterior;
        }

        $masked = $features->masked($indices);

        return $this->update(
            $posterior,
            $masked,
            $verdict,
            $weight ?? $this->settings->chipWeight,
        );
    }

    public function predict(Posterior $posterior, FeatureVector $features): Prediction
    {
        $this->assertCompatible($posterior, $features);

        $x = $features->values();
        $means = $posterior->means;
        $variances = $posterior->variances;

        $logitMean = 0.0;
        $logitVariance = 0.0;

        foreach ($x as $i => $xi) {
            if ($xi === 0.0) {
                continue;
            }
            $logitMean += $means[$i] * $xi;
            $logitVariance += $variances[$i] * $xi * $xi;
        }

        $moments = Math::logisticNormalMoments($logitMean, $logitVariance);

        return new Prediction(
            probability: $moments['probability'],
            variance: $moments['variance'],
            logitMean: $logitMean,
            logitVariance: $logitVariance,
        );
    }

    /**
     * Apply manual user overrides to produce an effective posterior (SPEC 9.4).
     *
     * @param  list<FeatureOverride>  $overrides
     */
    public function applyOverrides(Posterior $posterior, array $overrides): Posterior
    {
        if ($overrides === []) {
            return $posterior;
        }

        $means = $posterior->means;
        $variances = $posterior->variances;

        foreach ($overrides as $override) {
            $idx = $posterior->indexOf($override->feature);

            if ($idx === null) {
                throw new InvalidArgumentException("Override references unknown feature '{$override->feature}'.");
            }

            $means[$idx] = match ($override->direction) {
                OverrideDirection::Like => abs($override->strength),
                OverrideDirection::Dislike => -abs($override->strength),
                OverrideDirection::Neutral => 0.0,
            };

            $variances[$idx] = $this->settings->overrideVariance;
        }

        return new Posterior(
            array_values($means),
            array_values($variances),
            $posterior->featureNames,
            $posterior->featureSpaceHash,
        );
    }

    /**
     * @param  list<float>  $x
     */
    private function adfStep(Posterior $posterior, array $x, float $sign, float $weight): Posterior
    {
        $means = $posterior->means;
        $variances = $posterior->variances;

        $m = 0.0;
        $v = 0.0;

        foreach ($x as $i => $xi) {
            if ($xi === 0.0) {
                continue;
            }
            $m += $means[$i] * $xi;
            $v += $variances[$i] * $xi * $xi;
        }

        if ($v <= 1e-12) {
            return $posterior;
        }

        $post = Math::logisticAdpMoments($m, $v, $sign, $weight);
        $g = ($post['mean'] - $m) / $v;
        $beta = max(0.0, ($v - $post['variance']) / ($v * $v));

        $newMeans = $means;
        $newVariances = $variances;
        $minVar = $this->settings->minVariance;

        foreach ($x as $i => $xi) {
            if ($xi === 0.0) {
                continue;
            }
            $var = $variances[$i];
            $newMeans[$i] = $means[$i] + $var * $xi * $g;
            $updatedVar = $var * (1.0 - $var * $xi * $xi * $beta);
            $newVariances[$i] = max($minVar, $updatedVar);
        }

        return new Posterior(
            array_values($newMeans),
            array_values($newVariances),
            $posterior->featureNames,
            $posterior->featureSpaceHash,
        );
    }

    private function assertCompatible(Posterior $posterior, FeatureVector $features): void
    {
        if ($posterior->featureSpaceHash !== $features->featureSpaceHash) {
            throw new InvalidArgumentException('Posterior and FeatureVector featureSpaceHash mismatch.');
        }

        if ($posterior->dimension() !== $features->dimension()) {
            throw new InvalidArgumentException('Posterior and FeatureVector dimension mismatch.');
        }
    }
}
