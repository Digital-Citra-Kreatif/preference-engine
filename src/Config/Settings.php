<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Config;

use InvalidArgumentException;

/**
 * All tunable parameters for the preference engine with spec defaults.
 */
final readonly class Settings
{
    public function __construct(
        // Model priors and updates (SPEC 8.3 + §8.9 Round 2 tuned defaults)
        public float $priorVariance = 1.5,
        public ?float $nonCorePriorVariance = 0.15,
        public float $biasPriorVariance = 1.0,
        public float $inheritVarianceFloor = 0.5,
        public float $likeWeight = 1.5,
        public float $superLikeWeight = 3.0,
        public float $dislikeWeight = 1.5,
        public float $chipWeight = 0.5,
        public float $commentSignalWeight = 0.5,
        public float $commentSignalThreshold = 0.7,
        public float $minVariance = 1e-4,

        // Feature encoding (SPEC 8.2)
        public float $measuredClip = 3.0,
        public float $measuredScale = 0.25,

        // Cold start (SPEC 8.5.1 + Round 2 tuned default: 12 = 1 per option)
        public int $coldStartSize = 12,
        public int $coldStartMinPerOption = 1,
        public float $coldStartQualityPercentile = 0.30,
        public ?string $coldStartStratifyAttribute = null,

        // Selection (SPEC 8.5.2)
        public int $roundSize = 10,
        public float $learnShare = 0.60,
        public float $confirmShare = 0.25,
        public float $exploreShare = 0.15,
        public int $candidatePoolNearest = 400,
        public int $candidatePoolRandom = 400,
        public float $diversityCosineMax = 0.90,
        public int $confirmMaxGap = 4,
        public int $exploreClusterCount = 24,
        public int $exploreClusterMaxIterations = 20,

        // Convergence (SPEC 8.7)
        public int $minSwipes = 30,
        public int $maxSwipes = 80,
        public float $settledConfidenceThreshold = 0.85,
        public float $coreSettledShareThreshold = 0.80,
        public int $rollingAccuracyWindow = 15,
        public float $rollingAccuracyThreshold = 0.75,
        public float $neutralMeanThreshold = 0.45,
        public float $neutralStdThreshold = 0.68,
        public int $mixedTasteMinSwipes = 50,
        public float $mixedTasteMaxAccuracy = 0.60,
        public float $meterSettledWeight = 0.65,
        public float $meterAccuracyWeight = 0.35,
        public float $meterMaxDrop = 0.02,
        public int $skipClusterPenaltyThreshold = 3,
        public float $skipRoundMeterPenalty = 0.05,

        // Overrides and profile export (SPEC 8.1, 9.4)
        public float $overrideDefaultStrength = 1.0,
        public float $overrideVariance = 0.05,
        public float $exportNeutralMeanThreshold = 0.15,
        public float $exportConfidenceThreshold = 0.85,
        public float $strengthSaturation = 2.0,

        // Choice settlement & indifference detection (Round 3)
        public float $choiceSettledConfidenceThreshold = 0.85,
        public int $indifferentMinExposures = 5,
        public float $indifferentMaxVarianceRatio = 0.38,
        public float $indifferentMeanVarianceRatio = 0.30,
        public float $choiceExposureFeatureThreshold = 0.40,
    ) {
        if ($this->priorVariance <= 0.0 || $this->biasPriorVariance <= 0.0) {
            throw new InvalidArgumentException('Prior variances must be positive.');
        }

        if ($this->minSwipes < 1 || $this->maxSwipes < $this->minSwipes) {
            throw new InvalidArgumentException('maxSwipes must be >= minSwipes >= 1.');
        }

        if ($this->roundSize < 1 || $this->coldStartSize < 1) {
            throw new InvalidArgumentException('Round sizes must be >= 1.');
        }

        if ($this->diversityCosineMax <= 0.0 || $this->diversityCosineMax > 1.0) {
            throw new InvalidArgumentException('diversityCosineMax must be in (0, 1].');
        }
    }

    public static function defaults(): self
    {
        return new self;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function fromArray(array $values): self
    {
        return new self(
            priorVariance: self::floatVal($values, 'priorVariance', 1.5),
            nonCorePriorVariance: array_key_exists('nonCorePriorVariance', $values)
                ? (is_int($values['nonCorePriorVariance']) || is_float($values['nonCorePriorVariance'])
                    ? (float) $values['nonCorePriorVariance']
                    : null)
                : 0.15,
            biasPriorVariance: self::floatVal($values, 'biasPriorVariance', 1.0),
            inheritVarianceFloor: self::floatVal($values, 'inheritVarianceFloor', 0.5),
            likeWeight: self::floatVal($values, 'likeWeight', 1.5),
            superLikeWeight: self::floatVal($values, 'superLikeWeight', 3.0),
            dislikeWeight: self::floatVal($values, 'dislikeWeight', 1.5),
            chipWeight: self::floatVal($values, 'chipWeight', 0.5),
            commentSignalWeight: self::floatVal($values, 'commentSignalWeight', 0.5),
            commentSignalThreshold: self::floatVal($values, 'commentSignalThreshold', 0.7),
            minVariance: self::floatVal($values, 'minVariance', 1e-4),
            measuredClip: self::floatVal($values, 'measuredClip', 3.0),
            measuredScale: self::floatVal($values, 'measuredScale', 0.25),
            coldStartSize: self::intVal($values, 'coldStartSize', 12),
            coldStartMinPerOption: self::intVal($values, 'coldStartMinPerOption', 1),
            coldStartQualityPercentile: self::floatVal($values, 'coldStartQualityPercentile', 0.30),
            coldStartStratifyAttribute: isset($values['coldStartStratifyAttribute']) && is_string($values['coldStartStratifyAttribute'])
                ? $values['coldStartStratifyAttribute']
                : null,
            roundSize: self::intVal($values, 'roundSize', 10),
            learnShare: self::floatVal($values, 'learnShare', 0.60),
            confirmShare: self::floatVal($values, 'confirmShare', 0.25),
            exploreShare: self::floatVal($values, 'exploreShare', 0.15),
            candidatePoolNearest: self::intVal($values, 'candidatePoolNearest', 400),
            candidatePoolRandom: self::intVal($values, 'candidatePoolRandom', 400),
            diversityCosineMax: self::floatVal($values, 'diversityCosineMax', 0.90),
            confirmMaxGap: self::intVal($values, 'confirmMaxGap', 4),
            exploreClusterCount: self::intVal($values, 'exploreClusterCount', 24),
            exploreClusterMaxIterations: self::intVal($values, 'exploreClusterMaxIterations', 20),
            minSwipes: self::intVal($values, 'minSwipes', 30),
            maxSwipes: self::intVal($values, 'maxSwipes', 80),
            settledConfidenceThreshold: self::floatVal($values, 'settledConfidenceThreshold', 0.85),
            coreSettledShareThreshold: self::floatVal($values, 'coreSettledShareThreshold', 0.80),
            rollingAccuracyWindow: self::intVal($values, 'rollingAccuracyWindow', 15),
            rollingAccuracyThreshold: self::floatVal($values, 'rollingAccuracyThreshold', 0.75),
            neutralMeanThreshold: self::floatVal($values, 'neutralMeanThreshold', 0.45),
            neutralStdThreshold: self::floatVal($values, 'neutralStdThreshold', 0.68),
            mixedTasteMinSwipes: self::intVal($values, 'mixedTasteMinSwipes', 50),
            mixedTasteMaxAccuracy: self::floatVal($values, 'mixedTasteMaxAccuracy', 0.60),
            meterSettledWeight: self::floatVal($values, 'meterSettledWeight', 0.65),
            meterAccuracyWeight: self::floatVal($values, 'meterAccuracyWeight', 0.35),
            meterMaxDrop: self::floatVal($values, 'meterMaxDrop', 0.02),
            skipClusterPenaltyThreshold: self::intVal($values, 'skipClusterPenaltyThreshold', 3),
            skipRoundMeterPenalty: self::floatVal($values, 'skipRoundMeterPenalty', 0.05),
            overrideDefaultStrength: self::floatVal($values, 'overrideDefaultStrength', 1.0),
            overrideVariance: self::floatVal($values, 'overrideVariance', 0.05),
            exportNeutralMeanThreshold: self::floatVal($values, 'exportNeutralMeanThreshold', 0.15),
            exportConfidenceThreshold: self::floatVal($values, 'exportConfidenceThreshold', 0.85),
            strengthSaturation: self::floatVal($values, 'strengthSaturation', 2.0),
            choiceSettledConfidenceThreshold: self::floatVal($values, 'choiceSettledConfidenceThreshold', 0.85),
            indifferentMinExposures: self::intVal($values, 'indifferentMinExposures', 5),
            indifferentMaxVarianceRatio: self::floatVal($values, 'indifferentMaxVarianceRatio', 0.38),
            indifferentMeanVarianceRatio: self::floatVal($values, 'indifferentMeanVarianceRatio', 0.30),
            choiceExposureFeatureThreshold: self::floatVal($values, 'choiceExposureFeatureThreshold', 0.40),
        );
    }

    /**
     * @return array<string, float|int|string|null>
     */
    public function toArray(): array
    {
        return [
            'priorVariance' => $this->priorVariance,
            'nonCorePriorVariance' => $this->nonCorePriorVariance,
            'biasPriorVariance' => $this->biasPriorVariance,
            'inheritVarianceFloor' => $this->inheritVarianceFloor,
            'likeWeight' => $this->likeWeight,
            'superLikeWeight' => $this->superLikeWeight,
            'dislikeWeight' => $this->dislikeWeight,
            'chipWeight' => $this->chipWeight,
            'commentSignalWeight' => $this->commentSignalWeight,
            'commentSignalThreshold' => $this->commentSignalThreshold,
            'minVariance' => $this->minVariance,
            'measuredClip' => $this->measuredClip,
            'measuredScale' => $this->measuredScale,
            'coldStartSize' => $this->coldStartSize,
            'coldStartMinPerOption' => $this->coldStartMinPerOption,
            'coldStartQualityPercentile' => $this->coldStartQualityPercentile,
            'coldStartStratifyAttribute' => $this->coldStartStratifyAttribute,
            'roundSize' => $this->roundSize,
            'learnShare' => $this->learnShare,
            'confirmShare' => $this->confirmShare,
            'exploreShare' => $this->exploreShare,
            'candidatePoolNearest' => $this->candidatePoolNearest,
            'candidatePoolRandom' => $this->candidatePoolRandom,
            'diversityCosineMax' => $this->diversityCosineMax,
            'confirmMaxGap' => $this->confirmMaxGap,
            'exploreClusterCount' => $this->exploreClusterCount,
            'exploreClusterMaxIterations' => $this->exploreClusterMaxIterations,
            'minSwipes' => $this->minSwipes,
            'maxSwipes' => $this->maxSwipes,
            'settledConfidenceThreshold' => $this->settledConfidenceThreshold,
            'coreSettledShareThreshold' => $this->coreSettledShareThreshold,
            'rollingAccuracyWindow' => $this->rollingAccuracyWindow,
            'rollingAccuracyThreshold' => $this->rollingAccuracyThreshold,
            'neutralMeanThreshold' => $this->neutralMeanThreshold,
            'neutralStdThreshold' => $this->neutralStdThreshold,
            'mixedTasteMinSwipes' => $this->mixedTasteMinSwipes,
            'mixedTasteMaxAccuracy' => $this->mixedTasteMaxAccuracy,
            'meterSettledWeight' => $this->meterSettledWeight,
            'meterAccuracyWeight' => $this->meterAccuracyWeight,
            'meterMaxDrop' => $this->meterMaxDrop,
            'skipClusterPenaltyThreshold' => $this->skipClusterPenaltyThreshold,
            'skipRoundMeterPenalty' => $this->skipRoundMeterPenalty,
            'overrideDefaultStrength' => $this->overrideDefaultStrength,
            'overrideVariance' => $this->overrideVariance,
            'exportNeutralMeanThreshold' => $this->exportNeutralMeanThreshold,
            'exportConfidenceThreshold' => $this->exportConfidenceThreshold,
            'strengthSaturation' => $this->strengthSaturation,
            'choiceSettledConfidenceThreshold' => $this->choiceSettledConfidenceThreshold,
            'indifferentMinExposures' => $this->indifferentMinExposures,
            'indifferentMaxVarianceRatio' => $this->indifferentMaxVarianceRatio,
            'indifferentMeanVarianceRatio' => $this->indifferentMeanVarianceRatio,
            'choiceExposureFeatureThreshold' => $this->choiceExposureFeatureThreshold,
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private static function floatVal(array $values, string $key, float $default): float
    {
        if (! array_key_exists($key, $values)) {
            return $default;
        }

        $value = $values[$key];

        if (! is_int($value) && ! is_float($value)) {
            throw new InvalidArgumentException("Setting '{$key}' must be numeric.");
        }

        return (float) $value;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private static function intVal(array $values, string $key, int $default): int
    {
        if (! array_key_exists($key, $values)) {
            return $default;
        }

        $value = $values[$key];

        if (! is_int($value)) {
            throw new InvalidArgumentException("Setting '{$key}' must be an integer.");
        }

        return $value;
    }
}
