<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Export;

use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Convergence\ConvergenceReport;
use TasteLab\PreferenceEngine\Feature\AttributeDefinition;
use TasteLab\PreferenceEngine\Feature\FeatureKind;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Model\FeatureOverride;
use TasteLab\PreferenceEngine\Model\OverrideDirection;
use TasteLab\PreferenceEngine\Model\Posterior;
use TasteLab\PreferenceEngine\Model\PreferenceModel;
use TasteLab\PreferenceEngine\Support\Math;

/**
 * Exports a posterior + overrides into human-readable likes, dislikes, neutral, and unclear traits (SPEC 8.1, 9.1, 9.4).
 */
final readonly class ProfileExporter
{
    public Settings $settings;

    private PreferenceModel $model;

    public function __construct(?Settings $settings = null)
    {
        $this->settings = $settings ?? Settings::defaults();
        $this->model = new PreferenceModel($this->settings);
    }

    /**
     * @param  list<FeatureOverride>  $overrides
     */
    public function export(
        Posterior $posterior,
        FeatureSpace $space,
        array $overrides = [],
        ?ConvergenceReport $convergence = null,
    ): ProfileData {
        $effective = $this->model->applyOverrides($posterior, $overrides);

        $overrideByFeature = [];
        foreach ($overrides as $override) {
            $overrideByFeature[$override->feature] = $override;
        }

        $indifferentFromReport = [];
        if ($convergence !== null) {
            foreach ($convergence->attributes as $assessment) {
                $indifferentFromReport[$assessment->attributeKey] = $assessment->indifferent;
            }
        }

        $likes = [];
        $dislikes = [];
        $neutral = [];
        $unclear = [];

        foreach ($space->modelAttributes() as $attr) {
            if ($attr->kind === FeatureKind::Choice) {
                $this->exportChoiceAttribute(
                    $effective,
                    $attr,
                    $overrideByFeature,
                    $indifferentFromReport[$attr->key] ?? null,
                    $likes,
                    $dislikes,
                    $neutral,
                    $unclear,
                );
            } else {
                $this->exportScalarAttribute(
                    $effective,
                    $attr,
                    $overrideByFeature,
                    $likes,
                    $dislikes,
                    $neutral,
                    $unclear,
                );
            }
        }

        $sorter = static function (ProfileTrait $a, ProfileTrait $b): int {
            $scoreA = $a->strength * $a->confidence;
            $scoreB = $b->strength * $b->confidence;
            $cmp = $scoreB <=> $scoreA;

            return $cmp !== 0 ? $cmp : ($a->attribute <=> $b->attribute);
        };

        usort($likes, $sorter);
        usort($dislikes, $sorter);

        return new ProfileData(
            likes: $likes,
            dislikes: $dislikes,
            neutral: $neutral,
            unclear: $unclear,
            effectivePosterior: $effective,
        );
    }

    /**
     * @param  array<string, FeatureOverride>  $overrideByFeature
     * @param  list<ProfileTrait>  $likes
     * @param  list<ProfileTrait>  $dislikes
     * @param  list<NeutralAttribute>  $neutral
     * @param  list<UnclearAttribute>  $unclear
     */
    private function exportChoiceAttribute(
        Posterior $effective,
        AttributeDefinition $attr,
        array $overrideByFeature,
        ?bool $reportIndifferent,
        array &$likes,
        array &$dislikes,
        array &$neutral,
        array &$unclear,
    ): void {
        $options = [];
        $maxAbsMean = 0.0;
        $stdSum = 0.0;
        $maxVarRatio = 0.0;
        $sumVarRatio = 0.0;
        $hasPositiveLike = false;
        $allNeutralOverrides = true;

        $priorVar = $attr->core
            ? $this->settings->priorVariance
            : ($this->settings->nonCorePriorVariance ?? $this->settings->priorVariance);

        foreach ($attr->options as $option) {
            $featureName = FeatureSpace::choiceFeatureName($attr->key, $option);
            $idx = $effective->indexOf($featureName);
            $mean = $idx !== null ? $effective->means[$idx] : 0.0;
            $var = $idx !== null ? $effective->variances[$idx] : $priorVar;
            $std = sqrt($var);
            $varRatio = $var / max(1e-12, $priorVar);
            $confidence = Math::normalCdf(abs($mean) / max(1e-6, $std));
            $override = $overrideByFeature[$featureName] ?? null;

            if ($override === null || $override->direction !== OverrideDirection::Neutral) {
                $allNeutralOverrides = false;
            }

            $options[] = [
                'option' => $option,
                'mean' => $mean,
                'var' => $var,
                'std' => $std,
                'confidence' => $confidence,
                'override' => $override,
            ];

            $maxAbsMean = max($maxAbsMean, abs($mean));
            $stdSum += $std;
            $maxVarRatio = max($maxVarRatio, $varRatio);
            $sumVarRatio += $varRatio;

            $isOverriddenPolar = $override !== null && $override->direction !== OverrideDirection::Neutral;
            $isConfidentPolar = $confidence >= $this->settings->exportConfidenceThreshold
                && abs($mean) > $this->settings->exportNeutralMeanThreshold;

            if ($isOverriddenPolar || $isConfidentPolar) {
                $trait = new ProfileTrait(
                    attribute: $attr->key,
                    value: $option,
                    strength: $this->scaleStrength($mean),
                    confidence: $confidence,
                    mean: $mean,
                    variance: $var,
                    settled: true,
                );

                if ($mean > 0.0 || ($override !== null && $override->direction === OverrideDirection::Like)) {
                    $likes[] = $trait;
                    $hasPositiveLike = true;
                } elseif ($mean < 0.0 || ($override !== null && $override->direction === OverrideDirection::Dislike)) {
                    $dislikes[] = $trait;
                }
            }
        }

        usort($options, static fn (array $a, array $b): int => $b['mean'] <=> $a['mean']);

        $best = $options[0];
        $groupConfidence = count($options) === 1
            ? $best['confidence']
            : Math::normalCdf(($best['mean'] - $options[1]['mean']) / max(1e-6, sqrt($best['var'] + $options[1]['var'])));

        $optCount = count($options);
        $avgStd = $optCount > 0 ? $stdSum / $optCount : sqrt($priorVar);
        $meanVarRatio = $optCount > 0 ? $sumVarRatio / $optCount : 1.0;

        $isNeutral = $allNeutralOverrides || (
            $maxAbsMean <= $this->settings->exportNeutralMeanThreshold
            && $avgStd <= $this->settings->neutralStdThreshold
        );

        $isIndifferent = $reportIndifferent ?? (
            ! $isNeutral
            && $maxVarRatio <= $this->settings->indifferentMaxVarianceRatio
            && $meanVarRatio <= $this->settings->indifferentMeanVarianceRatio
        );

        if (! $hasPositiveLike && $groupConfidence < $this->settings->choiceSettledConfidenceThreshold) {
            if ($isNeutral) {
                $neutral[] = new NeutralAttribute($attr->key, 1.0 - $maxAbsMean, indifferent: false);
            } elseif ($isIndifferent) {
                $neutral[] = new NeutralAttribute(
                    $attr->key,
                    $groupConfidence,
                    'No clear winner after sufficient exposures (indifferent).',
                    indifferent: true,
                );
            } else {
                $unclear[] = new UnclearAttribute($attr->key, $groupConfidence);
            }
        }
    }

    /**
     * @param  array<string, FeatureOverride>  $overrideByFeature
     * @param  list<ProfileTrait>  $likes
     * @param  list<ProfileTrait>  $dislikes
     * @param  list<NeutralAttribute>  $neutral
     * @param  list<UnclearAttribute>  $unclear
     */
    private function exportScalarAttribute(
        Posterior $effective,
        AttributeDefinition $attr,
        array $overrideByFeature,
        array &$likes,
        array &$dislikes,
        array &$neutral,
        array &$unclear,
    ): void {
        $idx = $effective->indexOf($attr->key);
        $mean = $idx !== null ? $effective->means[$idx] : 0.0;
        $var = $idx !== null ? $effective->variances[$idx] : $this->settings->priorVariance;
        $std = sqrt($var);
        $confidence = Math::normalCdf(abs($mean) / max(1e-6, $std));
        $override = $overrideByFeature[$attr->key] ?? null;

        if ($override !== null) {
            if ($override->direction === OverrideDirection::Neutral) {
                $neutral[] = new NeutralAttribute($attr->key, 1.0, 'Manually set to neutral.');

                return;
            }

            $value = $this->scalarLabel($attr->kind, $override->direction === OverrideDirection::Like);
            $trait = new ProfileTrait(
                attribute: $attr->key,
                value: $value,
                strength: $this->scaleStrength($mean),
                confidence: $confidence,
                mean: $mean,
                variance: $var,
                settled: true,
            );

            if ($override->direction === OverrideDirection::Like) {
                $likes[] = $trait;
            } else {
                $dislikes[] = $trait;
            }

            return;
        }

        if ($confidence >= $this->settings->exportConfidenceThreshold && abs($mean) > $this->settings->exportNeutralMeanThreshold) {
            $positive = $mean > 0.0;
            $trait = new ProfileTrait(
                attribute: $attr->key,
                value: $this->scalarLabel($attr->kind, $positive),
                strength: $this->scaleStrength($mean),
                confidence: $confidence,
                mean: $mean,
                variance: $var,
                settled: true,
            );

            if ($positive) {
                $likes[] = $trait;
            } else {
                $dislikes[] = $trait;
            }

            return;
        }

        if (abs($mean) <= $this->settings->exportNeutralMeanThreshold && $std <= $this->settings->neutralStdThreshold) {
            $neutral[] = new NeutralAttribute($attr->key, 1.0 - abs($mean));

            return;
        }

        $unclear[] = new UnclearAttribute($attr->key, $confidence);
    }

    private function scaleStrength(float $mean): float
    {
        return Math::clamp(abs($mean) / max(1e-6, $this->settings->strengthSaturation), 0.0, 1.0);
    }

    private function scalarLabel(FeatureKind $kind, bool $positive): string
    {
        return match ($kind) {
            FeatureKind::Tag => $positive ? 'yes' : 'no',
            FeatureKind::Score, FeatureKind::Measured => $positive ? 'high' : 'low',
            FeatureKind::Choice => $positive ? 'preferred' : 'avoided',
        };
    }
}
