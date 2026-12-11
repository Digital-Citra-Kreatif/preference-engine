<?php

declare(strict_types=1);

use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Convergence\AttributeStatus;
use TasteLab\PreferenceEngine\Convergence\Convergence;
use TasteLab\PreferenceEngine\Convergence\SwipeRecord;
use TasteLab\PreferenceEngine\Export\ProfileExporter;
use TasteLab\PreferenceEngine\Feature\AttributeDefinition;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Model\FeatureOverride;
use TasteLab\PreferenceEngine\Model\Posterior;
use TasteLab\PreferenceEngine\Model\Verdict;
use TasteLab\PreferenceEngine\Selection\SelectionRole;

test('convergence assesses settled, neutral, unclear, accuracy, cap, mixed taste, skip penalty, and meter smoothing', function () {
    $space = new FeatureSpace([
        AttributeDefinition::choice('style', 'style', ['minimal', 'brutalist'], core: true),
        AttributeDefinition::score('density', 'layout', core: true),
        AttributeDefinition::score('type_scale', 'typography', core: true),
    ]);

    $settings = new Settings(
        minSwipes: 30,
        maxSwipes: 80,
        settledConfidenceThreshold: 0.85,
        coreSettledShareThreshold: 0.80,
        rollingAccuracyWindow: 15,
        rollingAccuracyThreshold: 0.75,
        neutralMeanThreshold: 0.25,
        neutralStdThreshold: 0.60,
    );

    $convergence = new Convergence($settings);

    // style: minimal (+1.5, var 0.2) vs brutalist (-0.5, var 0.2) => high choice confidence (Settled)
    // density: mean 0.05, var 0.25 (std 0.5 <= 0.60) => Neutral (also counts as resolved!)
    // type_scale: mean +1.2, var 0.25 => Settled
    $posterior = new Posterior(
        [1.5, -0.5, 0.05, 1.2, 0.0],
        [0.2, 0.2, 0.25, 0.25, 1.0],
        $space->featureNames(),
        $space->hash(),
    );

    $history = [];
    for ($i = 0; $i < 30; $i++) {
        $history[] = new SwipeRecord(
            verdict: $i % 2 === 0 ? Verdict::Like : Verdict::Dislike,
            predictedProbability: $i % 2 === 0 ? 0.85 : 0.15,
            round: (int) ($i / 10),
        );
    }

    $report = $convergence->assess($posterior, $space, $history);
    expect($report->converged)->toBeTrue()
        ->and($report->capped)->toBeFalse()
        ->and($report->mixedTaste)->toBeFalse()
        ->and($report->coreSettledShare)->toBe(1.0)
        ->and($report->rollingAccuracy)->toBe(1.0)
        ->and($report->meter)->toBe(1.0)
        ->and($report->estimatedRemainingSwipes)->toBe(0);

    $byKey = [];
    foreach ($report->attributes as $attr) {
        $byKey[$attr->attributeKey] = $attr;
    }
    expect($byKey['style']->status)->toBe(AttributeStatus::Settled)
        ->and($byKey['style']->topOption)->toBe('minimal')
        ->and($byKey['density']->status)->toBe(AttributeStatus::Neutral)
        ->and($byKey['type_scale']->status)->toBe(AttributeStatus::Settled);

    // Mixed taste + cap at 80 swipes + skip penalty round
    $badHistory = [];
    for ($i = 0; $i < 80; $i++) {
        if ($i >= 70 && $i < 74) {
            $badHistory[] = new SwipeRecord(Verdict::Skip, 0.5, 7);
        } else {
            // Wrong predictions
            $badHistory[] = new SwipeRecord(Verdict::Like, 0.2, (int) ($i / 10));
        }
    }

    $unclearPosterior = Posterior::initial($space, $settings);
    $badReport = $convergence->assess($unclearPosterior, $space, $badHistory, previousMeter: 0.50);

    expect($badReport->converged)->toBeFalse()
        ->and($badReport->capped)->toBeTrue()
        ->and($badReport->mixedTaste)->toBeTrue()
        ->and($badReport->lowInformativenessRounds)->toBe(1)
        ->and($badReport->meter)->toBeGreaterThanOrEqual(0.50 - $settings->meterMaxDrop)
        ->and($badReport->unclearCoreAttributes())->toBe(['style', 'density', 'type_scale']);
});

test('convergence rolling accuracy evaluates confirm and explore cards and excludes learn cards', function () {
    $space = new FeatureSpace([
        AttributeDefinition::score('density', 'layout', core: true),
    ]);
    $convergence = new Convergence;
    $posterior = Posterior::initial($space);

    $history = [];
    // 10 learn cards that are ALL mispredicted (0% accuracy)
    for ($i = 0; $i < 10; $i++) {
        $history[] = new SwipeRecord(Verdict::Like, 0.2, 1, SelectionRole::Learn);
    }
    // 10 confirm/explore cards that are ALL correctly predicted (100% accuracy)
    for ($i = 0; $i < 6; $i++) {
        $history[] = new SwipeRecord(Verdict::Like, 0.85, 1, SelectionRole::Confirm);
    }
    for ($i = 0; $i < 4; $i++) {
        $history[] = new SwipeRecord(Verdict::Dislike, 0.20, 1, SelectionRole::Explore);
    }

    $report = $convergence->assess($posterior, $space, $history);
    expect($report->rollingAccuracy)->toBe(1.0);
});

test('choice group settles when top beats runner-up regardless of unordered disliked options', function () {
    $space = new FeatureSpace([
        AttributeDefinition::choice('style', 'style', ['editorial', 'minimal', 'brutalist', 'retro', 'playful'], core: true),
    ]);
    $convergence = new Convergence;

    // editorial (+2.0, var 0.25) beats minimal (+0.3, var 0.25); disliked options tied at -1.0 with high var 1.4
    $posterior = new Posterior(
        [2.0, 0.3, -1.0, -1.0, -1.0, 0.0],
        [0.25, 0.25, 1.4, 1.4, 1.4, 1.0],
        $space->featureNames(),
        $space->hash(),
    );

    $report = $convergence->assess($posterior, $space, []);
    $attr = $report->attributes[0];

    expect($attr->status)->toBe(AttributeStatus::Settled)
        ->and($attr->topOption)->toBe('editorial')
        ->and($attr->indifferent)->toBeFalse()
        ->and($attr->confidence)->toBeGreaterThanOrEqual(0.95);
});

test('choice group becomes indifferent after sufficient exposures with no separation and exposes flag in export', function () {
    $space = new FeatureSpace([
        AttributeDefinition::choice('layout', 'layout', ['grid', 'split', 'bento'], core: true),
    ]);
    $settings = new Settings(
        priorVariance: 1.5,
        indifferentMinExposures: 5,
        indifferentMaxVarianceRatio: 0.38,
        indifferentMeanVarianceRatio: 0.30,
    );
    $convergence = new Convergence($settings);
    $exporter = new ProfileExporter($settings);

    // Variances shrunk well below 0.38 * 1.5 = 0.57 (e.g. 0.36 => ratio 0.24),
    // but means remain close (+0.55, +0.48, -0.30) with low P(top > 2nd)
    $posterior = new Posterior(
        [0.55, 0.48, -0.30, 0.0],
        [0.36, 0.36, 0.36, 0.5],
        $space->featureNames(),
        $space->hash(),
    );

    // Fewer than 5 exposures per option -> stays Unclear
    $fewHistory = [];
    foreach (['grid', 'split', 'bento'] as $opt) {
        $fv = $space->encode(['layout' => $opt]);
        for ($i = 0; $i < 3; $i++) {
            $fewHistory[] = new SwipeRecord(Verdict::Like, 0.6, 1, SelectionRole::Confirm, $fv);
        }
    }
    $reportFew = $convergence->assess($posterior, $space, $fewHistory);
    expect($reportFew->attributes[0]->status)->toBe(AttributeStatus::Unclear)
        ->and($reportFew->attributes[0]->indifferent)->toBeFalse();

    // >= 5 exposures per option -> marked Neutral + indifferent
    $enoughHistory = $fewHistory;
    foreach (['grid', 'split', 'bento'] as $opt) {
        $fv = $space->encode(['layout' => $opt]);
        for ($i = 0; $i < 2; $i++) {
            $enoughHistory[] = new SwipeRecord(Verdict::Dislike, 0.4, 2, SelectionRole::Explore, $fv);
        }
    }
    $reportEnough = $convergence->assess($posterior, $space, $enoughHistory);
    expect($reportEnough->attributes[0]->status)->toBe(AttributeStatus::Neutral)
        ->and($reportEnough->attributes[0]->indifferent)->toBeTrue();

    $profile = $exporter->export($posterior, $space, [], $reportEnough);
    expect($profile->unclear)->toBe([])
        ->and($profile->neutral)->toHaveCount(1)
        ->and($profile->neutral[0]->attribute)->toBe('layout')
        ->and($profile->neutral[0]->indifferent)->toBeTrue()
        ->and($profile->neutral[0]->toArray()['indifferent'])->toBeTrue();
});

test('profile exporter separates likes, dislikes, neutral, and unclear and applies overrides', function () {
    $space = new FeatureSpace([
        AttributeDefinition::choice('style', 'style', ['minimal', 'editorial', 'brutalist'], core: true),
        AttributeDefinition::score('density', 'layout', core: true),
        AttributeDefinition::tag('ornament_gradients', 'detail'),
        AttributeDefinition::score('corners', 'shape'),
    ]);

    $posterior = new Posterior(
        // style: minimal (+1.8), editorial (-0.1), brutalist (-1.4)
        // density: +0.05 (std 0.45 -> neutral)
        // ornament_gradients: +0.1 (std 1.0 -> unclear)
        // corners: -1.1 (std 0.4 -> dislike)
        [1.8, -0.1, -1.4, 0.05, 0.1, -1.1, 0.0],
        [0.25, 0.30, 0.25, 0.20, 1.0, 0.16, 1.0],
        $space->featureNames(),
        $space->hash(),
    );

    $exporter = new ProfileExporter(new Settings(neutralMeanThreshold: 0.20, neutralStdThreshold: 0.60));
    $profile = $exporter->export($posterior, $space, [
        FeatureOverride::like('ornament_gradients', 1.4),
        FeatureOverride::neutral('corners'),
    ]);

    $likeAttrs = array_map(fn ($t) => "{$t->attribute}:{$t->value}", $profile->likes);
    $dislikeAttrs = array_map(fn ($t) => "{$t->attribute}:{$t->value}", $profile->dislikes);
    $neutralAttrs = array_map(fn ($n) => $n->attribute, $profile->neutral);

    expect($likeAttrs)->toContain('style:minimal')
        ->and($likeAttrs)->toContain('ornament_gradients:yes')
        ->and($dislikeAttrs)->toContain('style:brutalist')
        ->and($neutralAttrs)->toContain('density')
        ->and($neutralAttrs)->toContain('corners')
        ->and($profile->unclear)->toBe([])
        ->and($profile->effectivePosterior->meanOf('ornament_gradients'))->toBe(1.4)
        ->and($profile->effectivePosterior->varianceOf('ornament_gradients'))->toBe(0.05)
        ->and($profile->toArray())->toHaveKeys(['likes', 'dislikes', 'neutral', 'unclear', 'effective_posterior']);
});
