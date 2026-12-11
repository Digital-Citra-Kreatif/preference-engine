<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Simulation;

use TasteLab\PreferenceEngine\Contracts\Item;
use TasteLab\PreferenceEngine\Feature\FeatureVector;

final readonly class SyntheticItem implements Item
{
    /**
     * @param  list<float>  $embedding
     */
    public function __construct(
        private string $id,
        private FeatureVector $features,
        private array $embedding,
        public float $quality = 0.8,
        public int $clusterId = 0,
    ) {}

    public function id(): string
    {
        return $this->id;
    }

    public function features(): FeatureVector
    {
        return $this->features;
    }

    /**
     * @return list<float>
     */
    public function embedding(): array
    {
        return $this->embedding;
    }
}
