<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Evaluation;

use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Convergence\Convergence;
use TasteLab\PreferenceEngine\Convergence\ConvergenceReport;
use TasteLab\PreferenceEngine\Convergence\StopReason;
use TasteLab\PreferenceEngine\Convergence\SwipeRecord;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Model\Posterior;
use TasteLab\PreferenceEngine\Model\PreferenceModel;
use TasteLab\PreferenceEngine\Model\SwipeObservation;

/**
 * The one deterministic evidence path shared by live swiping, replay,
 * delayed comment parsing and simulation: apply observations (online
 * ADF already applied by the caller, plus an optional batch refit from
 * the immutable prior), assess convergence on the *resulting* posterior,
 * and return an explicit stop reason.
 *
 * Rolling-accuracy policy (see Convergence): learning-role cards are
 * deliberately difficult probes, so they are excluded from rolling
 * accuracy whenever any confirm/explore cards exist; legacy records
 * without a role count until then. Both live and simulation paths pass
 * the persisted selection role, so the decision is identical everywhere.
 */
final readonly class EvidenceEngine
{
    public Settings $settings;

    public function __construct(?Settings $settings = null)
    {
        $this->settings = $settings ?? Settings::defaults();
    }

    /**
     * @param  list<SwipeObservation>  $observations  Full evidence history (verdict, chip, comment and — in the app — generation observations).
     * @param  list<SwipeRecord>  $records  One record per swipe verdict (roles/features included), for convergence/accuracy/exposure.
     */
    public function apply(
        Posterior $prior,
        Posterior $posterior,
        FeatureSpace $space,
        array $observations,
        array $records,
        ?float $previousMeter = null,
        bool $refit = false,
        ?Posterior $initialGuess = null,
        ?StopReason $trigger = null,
        bool $final = false,
    ): EvidenceOutcome {
        $model = new PreferenceModel($this->settings);

        if ($refit && $observations !== []) {
            $posterior = $model->refit($prior, $observations, $initialGuess ?? $posterior);
        }

        $report = (new Convergence($this->settings))->assess($posterior, $space, $records, $previousMeter);
        $stopReason = self::stopReasonFor($report, $this->settings, $trigger, $final);

        return new EvidenceOutcome($posterior, $report, $stopReason);
    }

    /**
     * Final assessment used by every finish path: refit from the immutable
     * prior first, then assess, so a conclusion can never contradict the
     * fit it ships. Always returns an explicit stop reason; `insufficient`
     * means the non-skip minimum was not reached and the caller must not
     * treat the session as successfully concluded.
     *
     * @param  list<SwipeObservation>  $observations
     * @param  list<SwipeRecord>  $records
     */
    public function finalAssess(
        Posterior $prior,
        Posterior $posterior,
        FeatureSpace $space,
        array $observations,
        array $records,
        ?float $previousMeter = null,
        ?StopReason $trigger = null,
        ?Posterior $initialGuess = null,
    ): EvidenceOutcome {
        return $this->apply(
            prior: $prior,
            posterior: $posterior,
            space: $space,
            observations: $observations,
            records: $records,
            previousMeter: $previousMeter,
            refit: true,
            initialGuess: $initialGuess,
            trigger: $trigger,
            final: true,
        );
    }

    /**
     * @param  list<SwipeObservation>  $observations
     * @return list<SwipeRecord>
     */
    public static function recordsFromObservations(array $observations, float $defaultPredictedProbability = 0.5): array
    {
        $records = [];

        foreach ($observations as $observation) {
            $records[] = new SwipeRecord(
                $observation->verdict,
                $observation->predictedProbability ?? $defaultPredictedProbability,
                $observation->round,
                $observation->role,
                $observation->features,
            );
        }

        return $records;
    }

    public static function stopReasonFor(
        ConvergenceReport $report,
        Settings $settings,
        ?StopReason $trigger = null,
        bool $final = false,
    ): ?StopReason {
        if ($report->converged) {
            return StopReason::Converged;
        }

        if ($report->capped) {
            return StopReason::Cap;
        }

        if ($trigger === StopReason::PoolExhausted) {
            return StopReason::PoolExhausted;
        }

        if ($trigger === StopReason::Manual && $report->nonSkipSwipes >= $settings->minSwipes) {
            return StopReason::Manual;
        }

        if ($final) {
            return $report->nonSkipSwipes < $settings->minSwipes
                ? StopReason::Insufficient
                : StopReason::Manual;
        }

        return null;
    }
}
