<?php

declare(strict_types=1);

use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Selection\CoreInformationGainAcquisition;
use TasteLab\PreferenceEngine\Simulation\SimulationRunner;
use TasteLab\PreferenceEngine\Simulation\SyntheticTaxonomy;

test('fixed-seed simulation stays deterministic and exceeds regression floors', function () {
    $settings = new Settings(
        priorVariance: 1.5,
        nonCorePriorVariance: 0.15,
        likeWeight: 2.0,
        superLikeWeight: 4.0,
        dislikeWeight: 2.0,
        measuredScale: 0.25,
        learnShare: 0.50,
        confirmShare: 0.35,
        exploreShare: 0.15,
        neutralMeanThreshold: 0.45,
        neutralStdThreshold: 0.68,
    );

    $runner = new SimulationRunner($settings);
    $acq = new CoreInformationGainAcquisition(SyntheticTaxonomy::create());

    $reportA = $runner->run(
        userCount: 10,
        librarySize: 400,
        seed: 'regression-seed-v1',
        temperature: 0.35,
        flipRate: 0.05,
        skipRate: 0.05,
        comparePolicies: true,
        acquisition: $acq,
        focusUnclearCore: true,
    );

    $reportB = $runner->run(
        userCount: 10,
        librarySize: 400,
        seed: 'regression-seed-v1',
        temperature: 0.35,
        flipRate: 0.05,
        skipRate: 0.05,
        comparePolicies: false,
        acquisition: $acq,
        focusUnclearCore: true,
    );

    expect($reportA->medianSwipes)->toBe($reportB->medianSwipes)
        ->and($reportA->meanTop5Precision)->toBe($reportB->meanTop5Precision)
        ->and($reportA->meanRollingAccuracy)->toBe($reportB->meanRollingAccuracy);

    // Regression thresholds (fail CI if model or selector regresses)
    expect($reportA->meanRollingAccuracy)->toBeGreaterThanOrEqual(0.68)
        ->and($reportA->meanTop5Precision)->toBeGreaterThanOrEqual(0.50);

    // Active / uncertainty learning must outperform greedy confirm on top-5 recovery
    $uncertainty = $reportA->policyComparison['pure_uncertainty (100/0/0)'];
    $greedy = $reportA->policyComparison['greedy_confirm (0/100/0)'];
    expect($uncertainty['mean_top5_precision'])->toBeGreaterThanOrEqual($greedy['mean_top5_precision']);
});
