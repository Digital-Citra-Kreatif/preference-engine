<?php

declare(strict_types=1);

use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Convergence\AttributeStatus;
use TasteLab\PreferenceEngine\Convergence\Convergence;
use TasteLab\PreferenceEngine\Convergence\StopReason;
use TasteLab\PreferenceEngine\Convergence\SwipeRecord;
use TasteLab\PreferenceEngine\Evaluation\EvidenceEngine;
use TasteLab\PreferenceEngine\Feature\AttributeDefinition;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Model\Posterior;
use TasteLab\PreferenceEngine\Model\SwipeObservation;
use TasteLab\PreferenceEngine\Model\Verdict;
use TasteLab\PreferenceEngine\Selection\SelectionRole;

test('indifference is never granted without minimum exposures in the recorded history features', function () {
    $space = new FeatureSpace([
        AttributeDefinition::choice('layout', 'layout', ['grid', 'split', 'bento'], core: true),
    ]);
    $settings = new Settings(
        priorVariance: 1.5,
        indifferentMinExposures: 5,
        indifferentMaxVarianceRatio: 0.38,
        indifferentMeanVarianceRatio: 0.30,
    );

    // Variances shrunk, means close: would be "indifferent" if the exposure
    // check were bypassed for records that carry no feature vectors
    // (the legacy live-app shape).
    $posterior = new Posterior(
        [0.55, 0.48, -0.30, 0.0],
        [0.36, 0.36, 0.36, 0.5],
        $space->featureNames(),
        $space->hash(),
    );

    $featurelessHistory = [];
    for ($i = 0; $i < 30; $i++) {
        $featurelessHistory[] = new SwipeRecord(Verdict::Like, 0.6, 1);
    }

    $report = (new Convergence($settings))->assess($posterior, $space, $featurelessHistory);

    expect($report->attributes[0]->indifferent)->toBeFalse()
        ->and($report->attributes[0]->status)->toBe(AttributeStatus::Unclear);
});

test('evidence engine refits before assessing and returns an explicit stop reason', function () {
    $space = new FeatureSpace([
        AttributeDefinition::score('density', 'layout', core: true),
    ]);
    $settings = new Settings(minSwipes: 2, maxSwipes: 80);
    $engine = new EvidenceEngine($settings);
    $prior = Posterior::initial($space, $settings);

    $features = $space->encode(['density' => 5]);
    $observations = [
        new SwipeObservation($features, Verdict::Like, role: SelectionRole::Confirm, round: 0),
        new SwipeObservation($features, Verdict::Like, role: SelectionRole::Confirm, round: 0),
    ];
    $records = EvidenceEngine::recordsFromObservations($observations);

    // Manual final assessment at/after the minimum: explicit manual reason.
    $manual = $engine->finalAssess($prior, $prior, $space, $observations, $records, trigger: StopReason::Manual);
    expect($manual->stopReason)->toBe(StopReason::Manual)
        ->and($manual->shouldStop())->toBeTrue()
        ->and($manual->posterior->means)->not->toBe($prior->means);

    // Final assessment below the minimum: insufficient, never terminal.
    $fewObservations = [$observations[0]];
    $insufficient = $engine->finalAssess(
        $prior,
        $prior,
        $space,
        $fewObservations,
        EvidenceEngine::recordsFromObservations($fewObservations),
        trigger: StopReason::Manual,
    );
    expect($insufficient->stopReason)->toBe(StopReason::Insufficient)
        ->and($insufficient->shouldStop())->toBeFalse();

    // Pool exhaustion is reported distinctly from cap/manual.
    $pool = $engine->finalAssess($prior, $prior, $space, $observations, $records, trigger: StopReason::PoolExhausted);
    expect($pool->stopReason)->toBe(StopReason::PoolExhausted);

    // Non-final assessment mid-session has no stop reason while still running.
    $running = $engine->apply($prior, $prior, $space, $fewObservations, EvidenceEngine::recordsFromObservations($fewObservations));
    expect($running->stopReason)->toBeNull()
        ->and($running->shouldStop())->toBeFalse();
});

test('rolling accuracy excludes learn cards consistently when confirm or explore cards exist', function () {
    $space = new FeatureSpace([
        AttributeDefinition::score('density', 'layout', core: true),
    ]);
    $posterior = Posterior::initial($space);

    $history = [];
    for ($i = 0; $i < 10; $i++) {
        // Learn cards all mispredicted; confirm cards all correct.
        $history[] = new SwipeRecord(Verdict::Like, 0.2, 1, SelectionRole::Learn);
        $history[] = new SwipeRecord(Verdict::Like, 0.85, 1, SelectionRole::Confirm);
    }

    $report = (new Convergence)->assess($posterior, $space, $history);

    expect($report->rollingAccuracy)->toBe(1.0);
});
