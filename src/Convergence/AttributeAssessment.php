<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Convergence;

use TasteLab\PreferenceEngine\Feature\FeatureKind;

final readonly class AttributeAssessment
{
    public function __construct(
        public string $attributeKey,
        public FeatureKind $kind,
        public bool $core,
        public float $confidence,
        public AttributeStatus $status,
        public ?string $topOption,
        public float $mean,
        public float $std,
        public bool $indifferent = false,
    ) {}
}
