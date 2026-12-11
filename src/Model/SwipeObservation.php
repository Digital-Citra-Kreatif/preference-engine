<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Model;

use TasteLab\PreferenceEngine\Feature\FeatureVector;

/**
 * One stored swipe observation used for batch MAP + diagonal Laplace refitting.
 */
final readonly class SwipeObservation
{
    public function __construct(
        public FeatureVector $features,
        public Verdict $verdict,
        public ?float $weight = null,
    ) {}
}
