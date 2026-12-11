<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Selection;

use TasteLab\PreferenceEngine\Contracts\Item;
use TasteLab\PreferenceEngine\Model\Posterior;
use TasteLab\PreferenceEngine\Support\Math;

/**
 * Margin-based uncertainty sampling: combines small |p - 0.5| with large x^T Sigma x.
 */
final class MarginUncertaintyAcquisition implements AcquisitionStrategy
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

        $p = Math::sigmoid($logitMean);
        $closenessToHalf = max(0.05, 1.0 - 2.0 * abs($p - 0.5));

        return $logitVariance * $closenessToHalf;
    }
}
