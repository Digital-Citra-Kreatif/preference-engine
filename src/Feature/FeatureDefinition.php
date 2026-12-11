<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Feature;

/**
 * One expanded scalar feature in the model vector.
 */
final readonly class FeatureDefinition
{
    public function __construct(
        public int $index,
        public string $name,
        public string $attributeKey,
        public string $group,
        public ?FeatureKind $kind,
        public ?string $option = null,
        public bool $core = false,
        public bool $isBias = false,
    ) {}
}
