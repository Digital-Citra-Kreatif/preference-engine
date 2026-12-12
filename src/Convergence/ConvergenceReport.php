<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Convergence;

final readonly class ConvergenceReport
{
    /**
     * @param  list<AttributeAssessment>  $attributes
     */
    public function __construct(
        public bool $converged,
        public bool $capped,
        public bool $mixedTaste,
        public float $meter,
        public float $rawMeter,
        public int $estimatedRemainingSwipes,
        public int $totalSwipes,
        public int $nonSkipSwipes,
        public int $coreSettledCount,
        public int $coreTotalCount,
        public float $coreSettledShare,
        public float $rollingAccuracy,
        public int $lowInformativenessRounds,
        public array $attributes,
        public ?StopReason $stopReason = null,
    ) {}

    public function shouldConclude(): bool
    {
        return $this->converged || $this->capped;
    }

    /**
     * @return list<string>
     */
    public function unclearCoreAttributes(): array
    {
        $unclear = [];
        foreach ($this->attributes as $attr) {
            if ($attr->core && $attr->status === AttributeStatus::Unclear) {
                $unclear[] = $attr->attributeKey;
            }
        }

        return $unclear;
    }
}
