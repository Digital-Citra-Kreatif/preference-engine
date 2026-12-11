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
     * Refit a posterior from a prior and all stored session observations using
     * damped Newton-Raphson MAP + diagonal Laplace variance (1 / H_jj).
     *
     * @param  list<SwipeObservation>  $observations
     */
    public function refit(Posterior $prior, array $observations, ?Posterior $initialGuess = null): Posterior
    {
        $active = [];

        foreach ($observations as $obs) {
            $this->assertCompatible($prior, $obs->features);

            if ($obs->verdict === Verdict::Skip) {
                continue;
            }

            $weight = $obs->weight ?? match ($obs->verdict) {
                Verdict::Like => $this->settings->likeWeight,
                Verdict::SuperLike => $this->settings->superLikeWeight,
                Verdict::Dislike => $this->settings->dislikeWeight,
            };

            if ($weight <= 0.0) {
                continue;
            }

            $x = $obs->features->values();
            $nz = [];
            foreach ($x as $idx => $val) {
                if ($val !== 0.0) {
                    $nz[] = [$idx, $val];
                }
            }

            if ($nz === []) {
                continue;
            }

            $active[] = [
                'x' => $x,
                'nz' => $nz,
                'y' => $obs->verdict->isPositive() ? 1.0 : 0.0,
                's' => $obs->verdict->isPositive() ? 1.0 : -1.0,
                'w' => $weight,
            ];
        }

        if ($active === []) {
            return $prior;
        }

        $dim = $prior->dimension();
        $mu0 = $prior->means;
        $invVar0 = array_map(static fn (float $v): float => 1.0 / $v, $prior->variances);

        $w = $mu0;
        if ($initialGuess !== null && $initialGuess->featureSpaceHash === $prior->featureSpaceHash) {
            $w = $initialGuess->means;
        }

        $currentObj = $this->logPosterior($w, $mu0, $invVar0, $active);

        for ($iter = 0; $iter < 12; $iter++) {
            [$grad, $hessian] = $this->gradAndHessian($w, $mu0, $invVar0, $active, $dim);

            $maxGrad = 0.0;
            foreach ($grad as $gj) {
                $absG = abs($gj);
                if ($absG > $maxGrad) {
                    $maxGrad = $absG;
                }
            }

            if ($maxGrad < 1e-4) {
                break;
            }

            $lower = $this->cholesky($hessian, $dim);
            if ($lower === null) {
                break;
            }

            $step = $this->solveCholesky($lower, $grad, $dim);

            $slope = 0.0;
            for ($j = 0; $j < $dim; $j++) {
                $slope += $grad[$j] * $step[$j];
            }

            if ($slope <= 0.0) {
                break;
            }

            $alpha = 1.0;
            $accepted = false;
            $candidate = [];
            for ($ls = 0; $ls < 10; $ls++) {
                $candidate = [];
                for ($j = 0; $j < $dim; $j++) {
                    $candidate[] = $w[$j] + $alpha * $step[$j];
                }

                $candObj = $this->logPosterior($candidate, $mu0, $invVar0, $active);
                if ($candObj >= $currentObj + 1e-4 * $alpha * $slope) {
                    $w = $candidate;
                    $currentObj = $candObj;
                    $accepted = true;

                    break;
                }

                $alpha *= 0.5;
            }

            if (! $accepted) {
                break;
            }
        }

        // Diagonal Laplace variance: 1 / H_jj at the MAP solution w*
        $diagH = $invVar0;
        foreach ($active as $obs) {
            $dot = 0.0;
            foreach ($obs['nz'] as [$idx, $val]) {
                $dot += $w[$idx] * $val;
            }
            $p = Math::sigmoid($dot);
            $c = $obs['w'] * $p * (1.0 - $p);
            if ($c <= 0.0) {
                continue;
            }
            foreach ($obs['nz'] as [$idx, $val]) {
                $diagH[$idx] += $c * $val * $val;
            }
        }

        $variances = [];
        $minVar = $this->settings->minVariance;
        for ($j = 0; $j < $dim; $j++) {
            $variances[] = max($minVar, 1.0 / max(1e-12, $diagH[$j]));
        }

        return new Posterior(
            $w,
            $variances,
            $prior->featureNames,
            $prior->featureSpaceHash,
        );
    }

    /**
     * @param  list<float>  $w
     * @param  list<float>  $mu0
     * @param  list<float>  $invVar0
     * @param  list<array{x: list<float>, nz: list<array{0: int, 1: float}>, y: float, s: float, w: float}>  $active
     */
    private function logPosterior(array $w, array $mu0, array $invVar0, array $active): float
    {
        $obj = 0.0;
        $dim = count($w);

        for ($j = 0; $j < $dim; $j++) {
            $diff = $w[$j] - $mu0[$j];
            $obj -= 0.5 * $diff * $diff * $invVar0[$j];
        }

        foreach ($active as $obs) {
            $dot = 0.0;
            foreach ($obs['nz'] as [$idx, $val]) {
                $dot += $w[$idx] * $val;
            }
            $obj -= $obs['w'] * Math::softplus(-$obs['s'] * $dot);
        }

        return $obj;
    }

    /**
     * @param  list<float>  $w
     * @param  list<float>  $mu0
     * @param  list<float>  $invVar0
     * @param  list<array{x: list<float>, nz: list<array{0: int, 1: float}>, y: float, s: float, w: float}>  $active
     * @return array{0: list<float>, 1: list<list<float>>}
     */
    private function gradAndHessian(array $w, array $mu0, array $invVar0, array $active, int $dim): array
    {
        $grad = array_fill(0, $dim, 0.0);
        $hessian = [];

        for ($j = 0; $j < $dim; $j++) {
            $grad[$j] = -($w[$j] - $mu0[$j]) * $invVar0[$j];
            $row = array_fill(0, $dim, 0.0);
            $row[$j] = $invVar0[$j];
            $hessian[] = $row;
        }

        foreach ($active as $obs) {
            $dot = 0.0;
            foreach ($obs['nz'] as [$idx, $val]) {
                $dot += $w[$idx] * $val;
            }

            $p = Math::sigmoid($dot);
            $r = $obs['w'] * ($obs['y'] - $p);
            $c = $obs['w'] * $p * (1.0 - $p);
            $nz = $obs['nz'];
            $nzCount = count($nz);

            for ($a = 0; $a < $nzCount; $a++) {
                [$ia, $va] = $nz[$a];
                $grad[$ia] += $r * $va;

                if ($c <= 0.0) {
                    continue;
                }

                $cva = $c * $va;
                $hessian[$ia][$ia] += $cva * $va;

                for ($b = $a + 1; $b < $nzCount; $b++) {
                    [$ib, $vb] = $nz[$b];
                    $delta = $cva * $vb;
                    $hessian[$ia][$ib] += $delta;
                    $hessian[$ib][$ia] += $delta;
                }
            }
        }

        return [array_values($grad), array_map('array_values', $hessian)];
    }

    /**
     * @param  list<list<float>>  $matrix
     * @return list<list<float>>|null
     */
    private function cholesky(array $matrix, int $dim): ?array
    {
        $lower = array_fill(0, $dim, array_fill(0, $dim, 0.0));

        for ($i = 0; $i < $dim; $i++) {
            for ($j = 0; $j <= $i; $j++) {
                $sum = $matrix[$i][$j];
                for ($k = 0; $k < $j; $k++) {
                    $sum -= $lower[$i][$k] * $lower[$j][$k];
                }

                if ($i === $j) {
                    if ($sum <= 1e-12) {
                        return null;
                    }
                    $lower[$i][$j] = sqrt($sum);
                } else {
                    $lower[$i][$j] = $sum / $lower[$j][$j];
                }
            }
        }

        return array_map('array_values', $lower);
    }

    /**
     * @param  list<list<float>>  $lower
     * @param  list<float>  $rhs
     * @return list<float>
     */
    private function solveCholesky(array $lower, array $rhs, int $dim): array
    {
        $y = array_fill(0, $dim, 0.0);
        for ($i = 0; $i < $dim; $i++) {
            $sum = $rhs[$i];
            for ($k = 0; $k < $i; $k++) {
                $sum -= $lower[$i][$k] * $y[$k];
            }
            $y[$i] = $sum / $lower[$i][$i];
        }

        $x = array_fill(0, $dim, 0.0);
        for ($i = $dim - 1; $i >= 0; $i--) {
            $sum = $y[$i];
            for ($k = $i + 1; $k < $dim; $k++) {
                $sum -= $lower[$k][$i] * $x[$k];
            }
            $x[$i] = $sum / $lower[$i][$i];
        }

        return array_values($x);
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
