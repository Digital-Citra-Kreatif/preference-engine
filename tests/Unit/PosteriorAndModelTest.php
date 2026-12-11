<?php

declare(strict_types=1);

use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Feature\AttributeDefinition;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Model\FeatureOverride;
use TasteLab\PreferenceEngine\Model\Posterior;
use TasteLab\PreferenceEngine\Model\PreferenceModel;
use TasteLab\PreferenceEngine\Model\SwipeObservation;
use TasteLab\PreferenceEngine\Model\Verdict;

test('posterior initializes, serializes to json, inherits, and aligns across schema changes', function () {
    $settings = new Settings(priorVariance: 1.0, nonCorePriorVariance: 0.25, inheritVarianceFloor: 0.5);
    $space1 = new FeatureSpace([
        AttributeDefinition::choice('style', 'style', ['minimal', 'editorial'], core: true),
        AttributeDefinition::score('corners', 'shape', core: false),
    ]);

    $initial = Posterior::initial($space1, $settings);
    expect($initial->meanOf('style:minimal'))->toBe(0.0)
        ->and($initial->varianceOf('style:minimal'))->toBe(1.0)
        ->and($initial->varianceOf('corners'))->toBe(0.25);

    $rehydrated = Posterior::fromJson($initial->toJson());
    expect($rehydrated->toArray())->toBe($initial->toArray());

    $tight = new Posterior([1.2, -0.5, 0.4, 0.1], [0.1, 0.8, 0.2, 0.3], $initial->featureNames, $initial->featureSpaceHash);
    $inherited = $tight->inherit($settings);
    expect($inherited->meanOf('style:minimal'))->toBe(1.2)
        ->and($inherited->varianceOf('style:minimal'))->toBe(0.5)
        ->and($inherited->varianceOf('style:editorial'))->toBe(0.8);

    // Schema adds new option 'brutalist' and removes 'corners'
    $space2 = new FeatureSpace([
        AttributeDefinition::choice('style', 'style', ['minimal', 'editorial', 'brutalist'], core: true),
    ]);
    $aligned = $tight->alignTo($space2, $settings);
    expect($aligned->featureSpaceHash)->toBe($space2->hash())
        ->and($aligned->meanOf('style:minimal'))->toBe(1.2)
        ->and($aligned->meanOf('style:brutalist'))->toBe(0.0)
        ->and($aligned->varianceOf('style:brutalist'))->toBe(1.0)
        ->and($aligned->indexOf('corners'))->toBeNull();
});

test('preference model updates deterministically, handles super like and skip, and supports undo', function () {
    $space = new FeatureSpace([
        AttributeDefinition::choice('style', 'style', ['minimal', 'brutalist'], core: true),
        AttributeDefinition::score('density', 'layout', core: true),
    ]);
    $model = new PreferenceModel;
    $p0 = Posterior::initial($space);

    $itemA = $space->encode(['style' => 'minimal', 'density' => 1.0]);
    $itemB = $space->encode(['style' => 'brutalist', 'density' => 5.0]);

    // Skip leaves posterior unchanged
    expect($model->update($p0, $itemA, Verdict::Skip)->toArray())->toBe($p0->toArray());

    // Like increases preferred feature mean and decreases variance
    $p1 = $model->update($p0, $itemA, Verdict::Like);
    expect($p1->meanOf('style:minimal'))->toBeGreaterThan(0.0)
        ->and($p1->meanOf('density'))->toBeLessThan(0.0)
        ->and($p1->varianceOf('style:minimal'))->toBeLessThan($p0->varianceOf('style:minimal'));

    // SuperLike produces stronger update than Like
    $p1Super = $model->update($p0, $itemA, Verdict::SuperLike);
    expect($p1Super->meanOf('style:minimal'))->toBeGreaterThan($p1->meanOf('style:minimal'));

    // Undo via stored posterior_before restores exact previous state
    $storedBefore = Posterior::fromJson($p1->toJson());
    $p2 = $model->update($p1, $itemB, Verdict::Dislike);
    expect($p2->meanOf('style:brutalist'))->toBeLessThan(0.0);

    // Restoring $storedBefore and applying Like instead gives deterministic alternative
    $p2Alt = $model->update($storedBefore, $itemB, Verdict::Like);
    expect($p2Alt->meanOf('style:brutalist'))->toBeGreaterThan(0.0);

    // Same verdict sequence yields bit-identical posterior
    $seqA = $model->update($model->update($p0, $itemA, Verdict::Like), $itemB, Verdict::Dislike);
    $seqB = $model->update($model->update($p0, $itemA, Verdict::Like), $itemB, Verdict::Dislike);
    expect($seqA->toArray())->toBe($seqB->toArray());
});

test('preference model focused update masks out non-target features', function () {
    $space = new FeatureSpace([
        AttributeDefinition::choice('type_primary', 'typography', ['serif', 'sans'], core: true),
        AttributeDefinition::score('density', 'layout', core: true),
    ]);
    $model = new PreferenceModel;
    $p0 = Posterior::initial($space);

    $item = $space->encode(['type_primary' => 'serif', 'density' => 5.0]);
    $pFocused = $model->updateFocused($p0, $item, $space, Verdict::Like, ['typography']);

    // Focused update leaves density and bias untouched
    expect($pFocused->meanOf('type_primary:serif'))->toBeGreaterThan(0.0)
        ->and($pFocused->varianceOf('type_primary:serif'))->toBeLessThan(1.5)
        ->and($pFocused->meanOf('density'))->toBe(0.0)
        ->and($pFocused->varianceOf('density'))->toBe(1.5)
        ->and($pFocused->meanOf(FeatureSpace::BIAS_FEATURE))->toBe(0.0)
        ->and($pFocused->varianceOf(FeatureSpace::BIAS_FEATURE))->toBe(1.0);
});

test('preference model predicts calibrated probabilities and applies overrides', function () {
    $space = new FeatureSpace([
        AttributeDefinition::choice('style', 'style', ['minimal', 'brutalist'], core: true),
        AttributeDefinition::score('density', 'layout', core: true),
    ]);
    $model = new PreferenceModel;
    $p0 = Posterior::initial($space);
    $itemMin = $space->encode(['style' => 'minimal', 'density' => 1.0]);

    $pred0 = $model->predict($p0, $itemMin);
    expect($pred0->probability)->toEqualWithDelta(0.5, 1e-6)
        ->and($pred0->variance)->toBeGreaterThan(0.0);

    $p1 = $model->update($model->update($p0, $itemMin, Verdict::Like), $itemMin, Verdict::Like);
    $pred1 = $model->predict($p1, $itemMin);
    expect($pred1->probability)->toBeGreaterThan($pred0->probability)
        ->and($pred1->logitVariance)->toBeLessThan($pred0->logitVariance);

    $overridden = $model->applyOverrides($p1, [
        FeatureOverride::dislike('style:minimal', 1.2),
        FeatureOverride::neutral('density'),
    ]);
    expect($overridden->meanOf('style:minimal'))->toBe(-1.2)
        ->and($overridden->varianceOf('style:minimal'))->toBe(0.05)
        ->and($overridden->meanOf('density'))->toBe(0.0)
        ->and($overridden->varianceOf('density'))->toBe(0.05);
});

test('preference model refit computes order-invariant MAP and diagonal Laplace variances', function () {
    $space = new FeatureSpace([
        AttributeDefinition::choice('style', 'style', ['minimal', 'editorial', 'brutalist'], core: true),
        AttributeDefinition::score('density', 'layout', core: true),
    ]);
    $model = new PreferenceModel;
    $prior = Posterior::initial($space);

    expect($model->refit($prior, [])->toArray())->toBe($prior->toArray());

    $obs = [
        new SwipeObservation($space->encode(['style' => 'editorial', 'density' => 1.0]), Verdict::SuperLike),
        new SwipeObservation($space->encode(['style' => 'editorial', 'density' => 2.0]), Verdict::Like),
        new SwipeObservation($space->encode(['style' => 'brutalist', 'density' => 5.0]), Verdict::Dislike),
        new SwipeObservation($space->encode(['style' => 'minimal', 'density' => 4.0]), Verdict::Dislike),
        new SwipeObservation($space->encode(['style' => 'minimal', 'density' => 3.0]), Verdict::Skip),
    ];

    // Online ADF update as warm start
    $adf = $prior;
    foreach ($obs as $o) {
        $adf = $model->update($adf, $o->features, $o->verdict, $o->weight);
    }

    $refitCold = $model->refit($prior, $obs);
    $refitWarm = $model->refit($prior, $obs, $adf);
    $refitReversed = $model->refit($prior, array_reverse($obs));

    expect($refitCold->meanOf('style:editorial'))->toBeGreaterThan($refitCold->meanOf('style:brutalist'))
        ->and($refitCold->meanOf('density'))->toBeLessThan(0.0)
        ->and($refitCold->varianceOf('style:editorial'))->toBeLessThan($prior->varianceOf('style:editorial'))
        ->and($refitCold->meanOf('style:editorial'))->toEqualWithDelta($refitReversed->meanOf('style:editorial'), 1e-5)
        ->and($refitCold->varianceOf('style:editorial'))->toEqualWithDelta($refitReversed->varianceOf('style:editorial'), 1e-5)
        ->and($refitWarm->meanOf('style:editorial'))->toEqualWithDelta($refitCold->meanOf('style:editorial'), 1e-4)
        ->and($refitWarm->varianceOf('style:editorial'))->toEqualWithDelta($refitCold->varianceOf('style:editorial'), 1e-4);
});
