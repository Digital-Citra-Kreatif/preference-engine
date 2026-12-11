<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Model;

use InvalidArgumentException;

final readonly class FeatureOverride
{
    public function __construct(
        public string $feature,
        public OverrideDirection $direction,
        public float $strength = 1.0,
    ) {
        if ($this->feature === '') {
            throw new InvalidArgumentException('Override feature name cannot be empty.');
        }

        if ($this->strength < 0.0) {
            throw new InvalidArgumentException('Override strength must be non-negative.');
        }
    }

    public static function like(string $feature, float $strength = 1.0): self
    {
        return new self($feature, OverrideDirection::Like, $strength);
    }

    public static function dislike(string $feature, float $strength = 1.0): self
    {
        return new self($feature, OverrideDirection::Dislike, $strength);
    }

    public static function neutral(string $feature): self
    {
        return new self($feature, OverrideDirection::Neutral, 0.0);
    }
}
