<?php

declare(strict_types=1);

use TasteLab\PreferenceEngine\Feature\AttributeDefinition;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Feature\FeatureVector;

test('feature space encodes all feature kinds and excludes non-model attributes', function () {
    $space = new FeatureSpace([
        AttributeDefinition::choice('style', 'style', ['minimal', 'editorial', 'brutalist'], core: true),
        AttributeDefinition::score('density', 'layout', core: true),
        AttributeDefinition::tag('tag_grid', 'detail'),
        AttributeDefinition::measured('m_ratio', 'measured', mean: 2.0, std: 0.5),
        AttributeDefinition::choice('industry', 'context', ['tech', 'fashion'], core: false, inModel: false),
    ]);

    expect($space->dimension())->toBe(7) // 3 choices + 1 score + 1 tag + 1 measured + 1 bias
        ->and($space->indexOf('industry:tech'))->toBeNull()
        ->and(count($space->coreAttributes()))->toBe(2);

    $vec = $space->encode([
        'style' => ['minimal' => 0.8, 'editorial' => 0.2],
        'density' => 5.0,
        'tag_grid' => 0.9,
        'm_ratio' => 4.0, // z = (4 - 2) / 0.5 = 4 -> clipped to 3 -> * 0.5 = 1.5
        'industry' => 'tech',
    ]);

    expect($vec->get('style:minimal'))->toBe(0.8)
        ->and($vec->get('style:editorial'))->toBe(0.2)
        ->and($vec->get('style:brutalist'))->toBe(0.0)
        ->and($vec->get('density'))->toBe(1.0)
        ->and($vec->get('tag_grid'))->toEqualWithDelta(0.4, 1e-12)
        ->and($vec->get('m_ratio'))->toBe(0.75) // z=3.0 * measuredScale=0.25
        ->and($vec->get(FeatureSpace::BIAS_FEATURE))->toBe(1.0);
});

test('feature space encodes score level distributions and tag booleans', function () {
    $space = new FeatureSpace([
        AttributeDefinition::score('density', 'layout'),
        AttributeDefinition::tag('tag_a', 'detail'),
    ]);

    $vec = $space->encode([
        'density' => [1 => 0.5, 5 => 0.5], // expected = 3.0 -> 0.0
        'tag_a' => false,
    ]);

    expect($vec->get('density'))->toEqualWithDelta(0.0, 1e-12)
        ->and($vec->get('tag_a'))->toBe(-0.5);
});

test('feature space focusMask resolves attribute keys, category groups, and feature names', function () {
    $space = new FeatureSpace([
        AttributeDefinition::choice('type_primary', 'typography', ['serif', 'sans']),
        AttributeDefinition::score('type_scale', 'typography'),
        AttributeDefinition::score('density', 'layout'),
    ]);

    $groupMask = $space->focusMask(['typography']);
    expect($groupMask)->toBe([0, 1, 2]);

    $attrMask = $space->focusMask(['density']);
    expect($attrMask)->toBe([3]);

    $vec = $space->encode([
        'type_primary' => 'serif',
        'type_scale' => 5.0,
        'density' => 1.0,
    ]);

    $masked = $vec->masked($groupMask);
    expect($masked->get('type_primary:serif'))->toBe(1.0)
        ->and($masked->get('type_scale'))->toBe(1.0)
        ->and($masked->get('density'))->toBe(0.0)
        ->and($masked->get(FeatureSpace::BIAS_FEATURE))->toBe(0.0);
});

test('feature space hash is deterministic and round-trips through array', function () {
    $attrs = [
        AttributeDefinition::choice('style', 'style', ['a', 'b'], core: true),
        AttributeDefinition::score('density', 'layout'),
    ];

    $space1 = new FeatureSpace($attrs);
    $space2 = FeatureSpace::fromArray($space1->toArray());
    $space3 = new FeatureSpace([
        AttributeDefinition::choice('style', 'style', ['a', 'b', 'c'], core: true),
        AttributeDefinition::score('density', 'layout'),
    ]);

    expect($space2->hash())->toBe($space1->hash())
        ->and($space3->hash())->not->toBe($space1->hash());

    $namedVec = FeatureVector::fromNamed($space1, ['style:a' => 1.0, 'density' => -0.5]);
    expect($namedVec->get('style:a'))->toBe(1.0)
        ->and($namedVec->get(FeatureSpace::BIAS_FEATURE))->toBe(1.0)
        ->and($namedVec->toNamedArray())->toHaveKey(FeatureSpace::BIAS_FEATURE)
        ->and($space1->attribute('style')?->key)->toBe('style')
        ->and($space1->attributeIndices('style'))->toBe([0, 1])
        ->and($space1->groupIndices('layout'))->toBe([2]);

    expect(fn () => $namedVec->get('missing'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $namedVec->dot([1.0]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => AttributeDefinition::choice('bad', 'g', []))->toThrow(InvalidArgumentException::class)
        ->and(fn () => AttributeDefinition::score('bad', 'g', scaleMin: 5.0, scaleMax: 1.0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => AttributeDefinition::measured('bad', 'g', std: 0.0))->toThrow(InvalidArgumentException::class);
});
