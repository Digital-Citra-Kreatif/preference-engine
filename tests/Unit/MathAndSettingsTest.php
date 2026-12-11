<?php

declare(strict_types=1);

use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Support\Math;

test('math erf and normalCdf match known reference values', function () {
    expect(Math::erf(0.0))->toBe(0.0)
        ->and(Math::erf(1.0))->toEqualWithDelta(0.8427007929497149, 1e-12)
        ->and(Math::erf(-1.0))->toEqualWithDelta(-0.8427007929497149, 1e-12)
        ->and(Math::erf(2.5))->toEqualWithDelta(0.999593047982555, 1e-12)
        ->and(Math::erf(3.0))->toEqualWithDelta(0.9999779095030014, 1e-12)
        ->and(Math::erf(4.0))->toEqualWithDelta(0.9999999845827421, 1e-12)
        ->and(Math::normalCdf(0.0))->toEqualWithDelta(0.5, 1e-12)
        ->and(Math::normalCdf(1.95996398454))->toEqualWithDelta(0.975, 1e-9)
        ->and(Math::normalCdf(-1.95996398454))->toEqualWithDelta(0.025, 1e-9);
});

test('math sigmoid, softplus, and cosine handle extremes safely', function () {
    expect(Math::sigmoid(0.0))->toBe(0.5)
        ->and(Math::sigmoid(50.0))->toBeGreaterThan(0.999999)
        ->and(Math::sigmoid(-50.0))->toBeLessThan(1e-10)
        ->and(Math::softplus(40.0))->toBe(40.0)
        ->and(Math::softplus(-40.0))->toEqualWithDelta(exp(-40.0), 1e-15)
        ->and(Math::cosineSimilarity([1.0, 0.0], [1.0, 0.0]))->toEqualWithDelta(1.0, 1e-12)
        ->and(Math::cosineSimilarity([1.0, 0.0], [0.0, 1.0]))->toEqualWithDelta(0.0, 1e-12)
        ->and(Math::cosineDistance([1.0, 0.0], [-1.0, 0.0]))->toEqualWithDelta(2.0, 1e-12)
        ->and(Math::cosineSimilarity([], []))->toBe(0.0);
});

test('math logistic moments and deterministic randomizer behave accurately', function () {
    $zeroVar = Math::logisticNormalMoments(0.0, 0.0);
    expect($zeroVar['probability'])->toBe(0.5)
        ->and($zeroVar['variance'])->toBe(0.0);

    $wideVar = Math::logisticNormalMoments(0.0, 2.0);
    expect($wideVar['probability'])->toEqualWithDelta(0.5, 1e-6)
        ->and($wideVar['variance'])->toBeGreaterThan(0.05);

    $rngA = Math::deterministicRandomizer('seed-123');
    $rngB = Math::deterministicRandomizer('seed-123');
    expect($rngA->getInt(1, 100000))->toBe($rngB->getInt(1, 100000))
        ->and($rngA->getFloat(0.0, 1.0))->toBe($rngB->getFloat(0.0, 1.0));
});

test('settings holds round 2 tuned defaults and round-trips through array', function () {
    $defaults = Settings::defaults();

    expect($defaults->priorVariance)->toBe(1.5)
        ->and($defaults->nonCorePriorVariance)->toBe(0.15)
        ->and($defaults->inheritVarianceFloor)->toBe(0.5)
        ->and($defaults->likeWeight)->toBe(1.5)
        ->and($defaults->superLikeWeight)->toBe(3.0)
        ->and($defaults->dislikeWeight)->toBe(1.5)
        ->and($defaults->chipWeight)->toBe(0.5)
        ->and($defaults->measuredScale)->toBe(0.25)
        ->and($defaults->coldStartSize)->toBe(12)
        ->and($defaults->coldStartMinPerOption)->toBe(1)
        ->and($defaults->coldStartQualityPercentile)->toBe(0.30)
        ->and($defaults->roundSize)->toBe(10)
        ->and($defaults->learnShare)->toBe(0.60)
        ->and($defaults->confirmShare)->toBe(0.25)
        ->and($defaults->exploreShare)->toBe(0.15)
        ->and($defaults->diversityCosineMax)->toBe(0.90)
        ->and($defaults->confirmMaxGap)->toBe(4)
        ->and($defaults->exploreClusterCount)->toBe(24)
        ->and($defaults->minSwipes)->toBe(30)
        ->and($defaults->maxSwipes)->toBe(80)
        ->and($defaults->settledConfidenceThreshold)->toBe(0.85)
        ->and($defaults->coreSettledShareThreshold)->toBe(0.80)
        ->and($defaults->rollingAccuracyWindow)->toBe(15)
        ->and($defaults->rollingAccuracyThreshold)->toBe(0.75)
        ->and($defaults->neutralMeanThreshold)->toBe(0.45)
        ->and($defaults->neutralStdThreshold)->toBe(0.68)
        ->and($defaults->choiceSettledConfidenceThreshold)->toBe(0.85)
        ->and($defaults->indifferentMinExposures)->toBe(5)
        ->and($defaults->indifferentMaxVarianceRatio)->toBe(0.38)
        ->and($defaults->indifferentMeanVarianceRatio)->toBe(0.30)
        ->and($defaults->choiceExposureFeatureThreshold)->toBe(0.40)
        ->and($defaults->overrideVariance)->toBe(0.05);

    $rebuilt = Settings::fromArray($defaults->toArray());
    expect($rebuilt->toArray())->toBe($defaults->toArray());
});

test('settings validates invalid bounds', function () {
    expect(fn () => new Settings(priorVariance: 0.0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new Settings(minSwipes: 50, maxSwipes: 30))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new Settings(diversityCosineMax: 1.5))->toThrow(InvalidArgumentException::class);
});
