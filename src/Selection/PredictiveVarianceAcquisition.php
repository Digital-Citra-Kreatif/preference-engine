<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Selection;

use TasteLab\PreferenceEngine\Contracts\Item;
use TasteLab\PreferenceEngine\Model\Posterior;
use TasteLab\PreferenceEngine\Support\Math;

/**
 * Uncertainty sampling via predictive variance Var(sigma(w^T x)) under the posterior (SPEC 8.5.2).
 */
final class PredictiveVarianceAcquisition implements AcquisitionStrategy
{
    public function score(Posterior $posterior, Item $item, ?array $focusMask = null): float
    {
        $x = $item->features()->values();
        $means = $posterior->means;
        $variances = $posterior->variances;

        $logitMean = 0.0;

        foreach ($x as $i => $xi) {
            if ($xi !== 0.0) {
                $logitMean += $means[$i] * $xi;
            }
        }

        $logitVariance = 0.0;

        if ($focusMask !== null && $focusMask !== []) {
            foreach ($focusMask as $idx) {
                $xi = $x[$idx] ?? 0.0;
                if ($xi !== 0.0) {
                    $logitVariance += $variances[$idx] * $xi * $xi;
                }
            }
        } else {
            foreach ($x as $i => $xi) {
                if ($xi !== 0.0) {
                    $logitVariance += $variances[$i] * $xi * $xi;
                }
            }
        }

        if ($logitVariance <= 1e-12) {
            return 0.0;
        }

        return Math::logisticNormalMoments($logitMean, $logitVariance)['variance'];
    }
}
