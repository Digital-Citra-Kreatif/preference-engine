<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Selection;

use TasteLab\PreferenceEngine\Contracts\Item;
use TasteLab\PreferenceEngine\Feature\FeatureDefinition;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Model\Posterior;
use TasteLab\PreferenceEngine\Support\Math;

/**
 * Core-focused uncertainty sampling that prioritizes unsettled core features and leading contenders.
 */
final class CoreInformationGainAcquisition implements AcquisitionStrategy
{
    /** @var list<int>|null */
    private ?array $coreIndices;

    public function __construct(?FeatureSpace $space = null)
    {
        if ($space === null) {
            $this->coreIndices = null;

            return;
        }

        $indices = array_values(array_map(
            static fn (FeatureDefinition $f): int => $f->index,
            array_filter($space->features(), static fn (FeatureDefinition $f): bool => $f->core),
        ));

        $this->coreIndices = $indices !== [] ? $indices : null;
    }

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

        if ($focusMask !== null && $focusMask !== []) {
            $indices = $focusMask;
        } elseif ($this->coreIndices !== null) {
            $indices = $this->coreIndices;
        } else {
            $indices = [];
            foreach ($posterior->featureNames as $idx => $name) {
                if ($name !== FeatureSpace::BIAS_FEATURE) {
                    $indices[] = $idx;
                }
            }
        }

        $focusedVariance = 0.0;

        foreach ($indices as $idx) {
            $xi = $x[$idx] ?? 0.0;
            if ($xi !== 0.0) {
                $boost = 1.0 + 2.0 * max(0.0, $means[$idx]);
                $focusedVariance += $variances[$idx] * $xi * $xi * $boost;
            }
        }

        if ($focusedVariance <= 1e-12) {
            return 0.0;
        }

        return Math::logisticNormalMoments($logitMean, $focusedVariance)['variance'];
    }
}
