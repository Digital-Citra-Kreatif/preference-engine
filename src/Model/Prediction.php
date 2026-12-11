<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Model;

final readonly class Prediction
{
    public function __construct(
        public float $probability,
        public float $variance,
        public float $logitMean,
        public float $logitVariance,
    ) {}
}
