<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Model;

use TasteLab\PreferenceEngine\Feature\FeatureVector;
use TasteLab\PreferenceEngine\Selection\SelectionRole;

/**
 * One stored swipe observation used for batch MAP + diagonal Laplace refitting.
 *
 * The optional role/round/prediction/sequence fields carry the persisted
 * evidence metadata (selection role, round, pre-verdict prediction and
 * chronological sequence) so live, replay, comment and simulation paths
 * assess convergence from identical records.
 */
final readonly class SwipeObservation
{
    public function __construct(
        public FeatureVector $features,
        public Verdict $verdict,
        public ?float $weight = null,
        public ?SelectionRole $role = null,
        public int $round = 0,
        public ?float $predictedProbability = null,
        public ?int $sequence = null,
    ) {}
}
