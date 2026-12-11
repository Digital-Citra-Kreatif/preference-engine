<?php

declare(strict_types=1);

use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Simulation\SimulationRunner;

test('fixed-seed simulation stays deterministic and exceeds regression floors', function () {
    $runner = new SimulationRunner(Settings::defaults());

    $reportA = $runner->run(
        userCount: 10,
        librarySize: 400,
        seed: 'regression-seed-v2',
        temperature: 0.35,
        flipRate: 0.05,
        skipRate: 0.05,
        comparePolicies: true,
    );

    $reportB = $runner->run(
        userCount: 10,
        librarySize: 400,
        seed: 'regression-seed-v2',
        temperature: 0.35,
        flipRate: 0.05,
        skipRate: 0.05,
        comparePolicies: false,
    );

    expect($reportA->medianSwipes)->toBe($reportB->medianSwipes)
        ->and($reportA->meanTop5Precision)->toBe($reportB->meanTop5Precision)
        ->and($reportA->meanRollingAccuracy)->toBe($reportB->meanRollingAccuracy);

    // Regression thresholds with MAP + Laplace refit, Confirm/Explore accuracy, and choice indifference
    expect($reportA->meanRollingAccuracy)->toBeGreaterThanOrEqual(0.82)
        ->and($reportA->meanTop5Precision)->toBeGreaterThanOrEqual(0.58)
        ->and($reportA->convergenceRate)->toBeGreaterThanOrEqual(0.50);

    // Active learning must beat greedy confirm on top-5 recovery
    $active = $reportA->policyComparison['active_learning (60/25/15)'];
    $greedy = $reportA->policyComparison['greedy_confirm (0/100/0)'];
    expect($active['mean_top5_precision'])->toBeGreaterThanOrEqual($greedy['mean_top5_precision']);
});
