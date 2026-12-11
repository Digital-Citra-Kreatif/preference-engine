<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Convergence;

use TasteLab\PreferenceEngine\Feature\FeatureVector;
use TasteLab\PreferenceEngine\Model\Verdict;
use TasteLab\PreferenceEngine\Selection\SelectionRole;

final readonly class SwipeRecord
{
    public function __construct(
        public Verdict $verdict,
        public float $predictedProbability,
        public int $round = 0,
        public ?SelectionRole $role = null,
        public ?FeatureVector $features = null,
    ) {}
}
