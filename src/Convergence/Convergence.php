<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Convergence;

use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Feature\AttributeDefinition;
use TasteLab\PreferenceEngine\Feature\FeatureKind;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Model\Posterior;
use TasteLab\PreferenceEngine\Model\Verdict;
use TasteLab\PreferenceEngine\Selection\SelectionRole;
use TasteLab\PreferenceEngine\Support\Math;

/**
 * Assesses convergence, confidence meter, mixed taste, and remaining swipes (SPEC 8.7).
 */
final readonly class Convergence
{
    public Settings $settings;

    public function __construct(?Settings $settings = null)
    {
        $this->settings = $settings ?? Settings::defaults();
    }

    /**
     * @param  list<SwipeRecord>  $history
     */
    public function assess(
        Posterior $posterior,
        FeatureSpace $space,
        array $history,
        ?float $previousMeter = null,
    ): ConvergenceReport {
        $assessments = [];
        $coreTotal = 0;
        $coreSettled = 0;
        $exposureCounts = $this->computeExposureCounts($space, $history);

        foreach ($space->modelAttributes() as $attr) {
            $assessment = $this->assessAttribute($posterior, $space, $attr, $exposureCounts);
            $assessments[] = $assessment;

            if ($attr->core) {
                $coreTotal++;
                if ($assessment->status->isResolved()) {
                    $coreSettled++;
                }
            }
        }

        $coreSettledShare = $coreTotal > 0 ? $coreSettled / $coreTotal : 1.0;

        $totalSwipes = count($history);
        $nonSkips = [];
        $skipsByRound = [];

        foreach ($history as $record) {
            if ($record->verdict === Verdict::Skip) {
                $skipsByRound[$record->round] = ($skipsByRound[$record->round] ?? 0) + 1;
            } else {
                $nonSkips[] = $record;
            }
        }

        $nonSkipSwipes = count($nonSkips);
        $lowInfoRounds = 0;
        foreach ($skipsByRound as $skipCount) {
            if ($skipCount >= $this->settings->skipClusterPenaltyThreshold) {
                $lowInfoRounds++;
            }
        }

        $rollingAccuracy = $this->computeRollingAccuracy($nonSkips);

        $converged = $nonSkipSwipes >= $this->settings->minSwipes
            && $coreSettledShare >= $this->settings->coreSettledShareThreshold
            && $rollingAccuracy >= $this->settings->rollingAccuracyThreshold;

        $capped = $totalSwipes >= $this->settings->maxSwipes;

        $mixedTaste = $nonSkipSwipes >= $this->settings->mixedTasteMinSwipes
            && $rollingAccuracy < $this->settings->mixedTasteMaxAccuracy;

        $rawMeter = $this->computeRawMeter(
            $converged,
            $nonSkipSwipes,
            $coreSettledShare,
            $rollingAccuracy,
            $lowInfoRounds,
        );

        $meter = $previousMeter !== null
            ? Math::clamp(max($rawMeter, $previousMeter - $this->settings->meterMaxDrop), 0.0, 1.0)
            : $rawMeter;

        $estimatedRemaining = $this->estimateRemaining($converged, $capped, $totalSwipes, $nonSkipSwipes, $meter);

        return new ConvergenceReport(
            converged: $converged,
            capped: $capped,
            mixedTaste: $mixedTaste,
            meter: $meter,
            rawMeter: $rawMeter,
            estimatedRemainingSwipes: $estimatedRemaining,
            totalSwipes: $totalSwipes,
            nonSkipSwipes: $nonSkipSwipes,
            coreSettledCount: $coreSettled,
            coreTotalCount: $coreTotal,
            coreSettledShare: $coreSettledShare,
            rollingAccuracy: $rollingAccuracy,
            lowInformativenessRounds: $lowInfoRounds,
            attributes: $assessments,
            stopReason: $converged ? StopReason::Converged : ($capped ? StopReason::Cap : null),
        );
    }

    /**
     * @param  array<int, int>|null  $exposureCounts
     */
    private function assessAttribute(Posterior $posterior, FeatureSpace $space, AttributeDefinition $attr, ?array $exposureCounts): AttributeAssessment
    {
        if ($attr->kind === FeatureKind::Choice) {
            return $this->assessChoiceAttribute($posterior, $attr, $exposureCounts);
        }

        $idx = $posterior->indexOf($attr->key);
        if ($idx === null) {
            return new AttributeAssessment(
                attributeKey: $attr->key,
                kind: $attr->kind,
                core: $attr->core,
                confidence: 0.5,
                status: AttributeStatus::Unclear,
                topOption: null,
                mean: 0.0,
                std: sqrt($this->settings->priorVariance),
            );
        }

        $mean = $posterior->means[$idx];
        $std = sqrt($posterior->variances[$idx]);
        $confidence = Math::normalCdf(abs($mean) / max(1e-6, $std));

        $isNeutral = abs($mean) <= $this->settings->neutralMeanThreshold
            && $std <= $this->settings->neutralStdThreshold;

        $status = match (true) {
            $confidence >= $this->settings->settledConfidenceThreshold => AttributeStatus::Settled,
            $isNeutral => AttributeStatus::Neutral,
            default => AttributeStatus::Unclear,
        };

        return new AttributeAssessment(
            attributeKey: $attr->key,
            kind: $attr->kind,
            core: $attr->core,
            confidence: $confidence,
            status: $status,
            topOption: null,
            mean: $mean,
            std: $std,
        );
    }

    /**
     * @param  array<int, int>|null  $exposureCounts
     */
    private function assessChoiceAttribute(Posterior $posterior, AttributeDefinition $attr, ?array $exposureCounts): AttributeAssessment
    {
        $options = [];
        $maxAbsMean = 0.0;
        $stdSum = 0.0;
        $maxVarRatio = 0.0;
        $sumVarRatio = 0.0;
        $minExposures = PHP_INT_MAX;

        $priorVar = $attr->core
            ? $this->settings->priorVariance
            : ($this->settings->nonCorePriorVariance ?? $this->settings->priorVariance);

        foreach ($attr->options as $option) {
            $featureName = FeatureSpace::choiceFeatureName($attr->key, $option);
            $idx = $posterior->indexOf($featureName);

            $mean = $idx !== null ? $posterior->means[$idx] : 0.0;
            $var = $idx !== null ? $posterior->variances[$idx] : $priorVar;
            $std = sqrt($var);
            $varRatio = $var / max(1e-12, $priorVar);

            $options[] = [
                'option' => $option,
                'mean' => $mean,
                'var' => $var,
                'std' => $std,
            ];

            $maxAbsMean = max($maxAbsMean, abs($mean));
            $stdSum += $std;
            $maxVarRatio = max($maxVarRatio, $varRatio);
            $sumVarRatio += $varRatio;

            if ($exposureCounts !== null) {
                $exp = $idx !== null ? ($exposureCounts[$idx] ?? 0) : 0;
                $minExposures = min($minExposures, $exp);
            }
        }

        usort($options, static fn (array $a, array $b): int => $b['mean'] <=> $a['mean']);

        $optCount = count($options);
        $best = $options[0];
        $avgStd = $optCount > 0 ? $stdSum / $optCount : sqrt($priorVar);
        $meanVarRatio = $optCount > 0 ? $sumVarRatio / $optCount : 1.0;

        if ($optCount === 1) {
            $confidence = Math::normalCdf(abs($best['mean']) / max(1e-6, $best['std']));
        } else {
            $runnerUp = $options[1];
            $diffMean = $best['mean'] - $runnerUp['mean'];
            $diffStd = sqrt($best['var'] + $runnerUp['var']);
            $confidence = Math::normalCdf($diffMean / max(1e-6, $diffStd));
        }

        $isSettled = $confidence >= $this->settings->choiceSettledConfidenceThreshold;
        $isZeroMeanNeutral = $maxAbsMean <= $this->settings->neutralMeanThreshold
            && $avgStd <= $this->settings->neutralStdThreshold;

        // Minimum-exposure rule is never bypassed: a missing/empty exposure
        // history (e.g. legacy records without feature vectors) means zero
        // exposures, so an option can never look resolved by indifference
        // until every option was actually shown enough times.
        $hasEnoughExposures = $exposureCounts !== null
            && $maxVarRatio <= $this->settings->indifferentMaxVarianceRatio
            && $meanVarRatio <= $this->settings->indifferentMeanVarianceRatio
            && $minExposures >= $this->settings->indifferentMinExposures;

        $isIndifferent = ! $isSettled && ! $isZeroMeanNeutral && $hasEnoughExposures;

        $status = match (true) {
            $isSettled => AttributeStatus::Settled,
            $isZeroMeanNeutral || $isIndifferent => AttributeStatus::Neutral,
            default => AttributeStatus::Unclear,
        };

        return new AttributeAssessment(
            attributeKey: $attr->key,
            kind: $attr->kind,
            core: $attr->core,
            confidence: $confidence,
            status: $status,
            topOption: $best['option'],
            mean: $best['mean'],
            std: $best['std'],
            indifferent: $isIndifferent,
        );
    }

    /**
     * Exposure is exposure: every non-skip card the user was shown counts
     * toward the minimum-exposure rule regardless of selection role.
     * Records without a feature vector contribute zero exposures (never a
     * bypass), so the result is always a counts array, possibly all zero.
     *
     * @param  list<SwipeRecord>  $history
     * @return array<int, int>
     */
    private function computeExposureCounts(FeatureSpace $space, array $history): array
    {
        $counts = array_fill(0, $space->dimension(), 0);
        $threshold = $this->settings->choiceExposureFeatureThreshold;

        foreach ($history as $record) {
            if ($record->verdict === Verdict::Skip || $record->features === null) {
                continue;
            }

            if ($record->features->featureSpaceHash !== $space->hash()) {
                continue;
            }

            foreach ($record->features->values() as $idx => $val) {
                if ($val >= $threshold) {
                    $counts[$idx] = ($counts[$idx] ?? 0) + 1;
                }
            }
        }

        return $counts;
    }

    /**
     * @param  list<SwipeRecord>  $nonSkips
     */
    private function computeRollingAccuracy(array $nonSkips): float
    {
        if ($nonSkips === []) {
            return 0.0;
        }

        // Decision: learning-role cards do NOT count toward rolling accuracy
        // when any confirm/explore cards exist — they are deliberately
        // difficult boundary probes, so including them depresses accuracy
        // and falsely reads as mixed taste. Fall back to all non-learn
        // records (including legacy role-less records) only when no
        // confirm/explore cards have been recorded yet. Live, replay,
        // comment and simulation paths all pass the persisted role, so
        // this rule applies identically everywhere.
        $confirmExplore = [];
        $nonLearn = [];

        foreach ($nonSkips as $record) {
            if ($record->role === SelectionRole::Confirm || $record->role === SelectionRole::Explore) {
                $confirmExplore[] = $record;
            }

            if ($record->role !== SelectionRole::Learn) {
                $nonLearn[] = $record;
            }
        }

        $eligible = $confirmExplore !== [] ? $confirmExplore : $nonLearn;
        if ($eligible === []) {
            $eligible = $nonSkips;
        }

        $window = array_slice($eligible, -$this->settings->rollingAccuracyWindow);
        $correct = 0;

        foreach ($window as $record) {
            $predictedPositive = $record->predictedProbability >= 0.5;
            if ($predictedPositive === $record->verdict->isPositive()) {
                $correct++;
            }
        }

        return $correct / count($window);
    }

    private function computeRawMeter(
        bool $converged,
        int $nonSkipSwipes,
        float $coreSettledShare,
        float $rollingAccuracy,
        int $lowInfoRounds,
    ): float {
        if ($converged) {
            return 1.0;
        }

        if ($nonSkipSwipes === 0) {
            return 0.0;
        }

        $settledRatio = min(1.0, $coreSettledShare / max(1e-6, $this->settings->coreSettledShareThreshold));
        $accuracyRatio = min(1.0, $rollingAccuracy / max(1e-6, $this->settings->rollingAccuracyThreshold));
        $swipeProgress = min(1.0, $nonSkipSwipes / $this->settings->minSwipes);

        $weighted = $this->settings->meterSettledWeight * $settledRatio
            + $this->settings->meterAccuracyWeight * $accuracyRatio;

        $penalty = $lowInfoRounds * $this->settings->skipRoundMeterPenalty;
        $meter = ($weighted * (0.20 + 0.80 * $swipeProgress)) - $penalty;

        return Math::clamp($meter, 0.0, 0.99);
    }

    private function estimateRemaining(
        bool $converged,
        bool $capped,
        int $totalSwipes,
        int $nonSkipSwipes,
        float $meter,
    ): int {
        if ($converged || $capped) {
            return 0;
        }

        $remainingToCap = max(0, $this->settings->maxSwipes - $totalSwipes);
        $remainingToMin = max(0, $this->settings->minSwipes - $nonSkipSwipes);

        if ($nonSkipSwipes === 0 || $meter <= 0.05) {
            return min($remainingToCap, max($remainingToMin, (int) round($this->settings->minSwipes * 1.3)));
        }

        // Project from current meter velocity
        $projectedTotal = (int) ceil($nonSkipSwipes / max(0.15, $meter));
        $projectedRemaining = max($remainingToMin, $projectedTotal - $nonSkipSwipes);

        return min($remainingToCap, $projectedRemaining);
    }
}
