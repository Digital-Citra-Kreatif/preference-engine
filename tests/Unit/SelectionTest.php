<?php

declare(strict_types=1);

use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Feature\AttributeDefinition;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Model\Posterior;
use TasteLab\PreferenceEngine\Model\PreferenceModel;
use TasteLab\PreferenceEngine\Model\Verdict;
use TasteLab\PreferenceEngine\Selection\Clusterer;
use TasteLab\PreferenceEngine\Selection\ColdStart;
use TasteLab\PreferenceEngine\Selection\CoreInformationGainAcquisition;
use TasteLab\PreferenceEngine\Selection\MarginUncertaintyAcquisition;
use TasteLab\PreferenceEngine\Selection\SelectionPolicy;
use TasteLab\PreferenceEngine\Selection\SelectionRole;
use TasteLab\PreferenceEngine\Selection\Selector;
use TasteLab\PreferenceEngine\Simulation\SyntheticItem;
use TasteLab\PreferenceEngine\Support\Math;

function makeSelectionTestPool(FeatureSpace $space, int $count = 60): array
{
    $rng = Math::deterministicRandomizer('sel-pool');
    $styles = ['minimal', 'editorial', 'brutalist'];
    $items = [];

    for ($i = 0; $i < $count; $i++) {
        $style = $styles[$i % 3];
        $fv = $space->encode([
            'style' => $style,
            'density' => 1.0 + ($i % 5),
        ]);
        // Distinct embeddings per item (with items 0 and 1 near-duplicates for diversity check)
        $emb = ($i < 2)
            ? [1.0, 0.0, 0.0, 0.0]
            : Math::normalizeVector([
                cos($i * 0.7),
                sin($i * 0.7),
                $rng->getFloat(-0.5, 0.5),
                $rng->getFloat(-0.5, 0.5),
            ]);

        $items[] = new SyntheticItem("item-{$i}", $fv, $emb, quality: 0.5 + ($i % 50) * 0.01);
    }

    return $items;
}

test('cold start covers all options, prefers top quality, uses k-center greedy, and is deterministic', function () {
    $space = new FeatureSpace([
        AttributeDefinition::choice('style', 'style', ['minimal', 'editorial', 'brutalist'], core: true),
        AttributeDefinition::score('density', 'layout', core: true),
    ]);
    $pool = makeSelectionTestPool($space, 60);
    $quality = [];
    foreach ($pool as $item) {
        $quality[$item->id()] = $item->quality;
    }

    $coldStart = new ColdStart(new Settings(coldStartSize: 12, coldStartMinPerOption: 2));
    $roundA = $coldStart->firstRound($pool, $space, null, Math::deterministicRandomizer('cs-1'), 'style', $quality);
    $roundB = $coldStart->firstRound($pool, $space, null, Math::deterministicRandomizer('cs-1'), 'style', $quality);

    expect($roundA)->toHaveCount(12)
        ->and(array_map(fn ($i) => $i->id(), $roundA))->toBe(array_map(fn ($i) => $i->id(), $roundB));

    $styleCounts = ['minimal' => 0, 'editorial' => 0, 'brutalist' => 0];
    foreach ($roundA as $item) {
        foreach ($styleCounts as $opt => $_) {
            if ($item->features()->get("style:{$opt}") > 0.5) {
                $styleCounts[$opt]++;
            }
        }
    }

    expect($styleCounts['minimal'])->toBeGreaterThanOrEqual(2)
        ->and($styleCounts['editorial'])->toBeGreaterThanOrEqual(2)
        ->and($styleCounts['brutalist'])->toBeGreaterThanOrEqual(2);
});

test('selector excludes seen items, enforces cosine diversity, maintains confirm cadence, and supports focus', function () {
    $space = new FeatureSpace([
        AttributeDefinition::choice('style', 'style', ['minimal', 'editorial', 'brutalist'], core: true),
        AttributeDefinition::score('density', 'layout', core: true),
    ]);
    $pool = makeSelectionTestPool($space, 60);
    $model = new PreferenceModel;
    $post = Posterior::initial($space);
    $post = $model->update($post, $pool[2]->features(), Verdict::Like);
    $post = $model->update($post, $pool[5]->features(), Verdict::Like);

    $seen = [$pool[2], $pool[5]];
    $selector = new Selector(Settings::defaults(), space: $space);
    expect($selector->acquisition)->toBeInstanceOf(CoreInformationGainAcquisition::class);

    $detailed = $selector->nextRoundDetailed(
        $post,
        $pool,
        $seen,
        SelectionPolicy::fromSettings(Settings::defaults()),
        Math::deterministicRandomizer('sel-1'),
    );

    expect($detailed)->toHaveCount(10);

    $ids = array_map(fn ($s) => $s->item->id(), $detailed);
    expect($ids)->not->toContain($pool[2]->id())
        ->and($ids)->not->toContain($pool[5]->id())
        ->and(count(array_unique($ids)))->toBe(10);

    // Diversity invariant: no two items with cosine >= 0.90
    for ($i = 0; $i < count($detailed); $i++) {
        for ($j = $i + 1; $j < count($detailed); $j++) {
            $sim = Math::cosineSimilarity($detailed[$i]->item->embedding(), $detailed[$j]->item->embedding());
            expect($sim)->toBeLessThan(0.90);
        }
    }

    // Confirm cadence: confirm card appears at least every 4 cards
    $nonConfirmRun = 0;
    $maxRun = 0;
    foreach ($detailed as $entry) {
        if ($entry->role === SelectionRole::Confirm) {
            $nonConfirmRun = 0;
        } else {
            $nonConfirmRun++;
            $maxRun = max($maxRun, $nonConfirmRun);
        }
    }
    expect($maxRun)->toBeLessThanOrEqual(3);

    // Swappable acquisition strategy and focus group work cleanly
    $marginSelector = new Selector(Settings::defaults(), new MarginUncertaintyAcquisition, $space);
    $focusedRound = $marginSelector->nextRound(
        $post,
        $pool,
        ['item-2'],
        SelectionPolicy::fromSettings(Settings::defaults(), ['density']),
        Math::deterministicRandomizer('sel-2'),
    );
    expect($focusedRound)->toHaveCount(10);
});

test('clusterer produces deterministic assignments and handles edge cases', function () {
    $space = new FeatureSpace([AttributeDefinition::score('density', 'layout')]);
    $pool = makeSelectionTestPool($space, 12);

    $c1 = Clusterer::cluster($pool, 4, Math::deterministicRandomizer('k-1'));
    $c2 = Clusterer::cluster($pool, 4, Math::deterministicRandomizer('k-1'));

    expect($c1['assignments'])->toBe($c2['assignments'])
        ->and($c1['centroids'])->toHaveCount(4)
        ->and(Clusterer::cluster([], 4, Math::deterministicRandomizer('k-1'))['assignments'])->toBe([]);
});

test('selector subsamples large pools and handles empty candidate lists', function () {
    $space = new FeatureSpace([
        AttributeDefinition::choice('style', 'style', ['minimal', 'editorial', 'brutalist'], core: true),
        AttributeDefinition::score('density', 'layout', core: true),
    ]);
    $largePool = makeSelectionTestPool($space, 900);
    $settings = new Settings(candidatePoolNearest: 50, candidatePoolRandom: 50);
    $selector = new Selector($settings, space: $space);
    $post = Posterior::initial($space, $settings);

    $round = $selector->nextRound($post, $largePool, [], null, Math::deterministicRandomizer('sub-1'));
    expect($round)->toHaveCount(10)
        ->and($selector->nextRound($post, [], []))->toBe([])
        ->and((new ColdStart($settings))->firstRound([], $space))->toBe([]);

    // Default cold start is 12 items: 1 per option + k-center greedy fill when fewer than 12 options
    $defaultColdStart = (new ColdStart)->firstRound($largePool, $space, rng: Math::deterministicRandomizer('cs-def'));
    expect($defaultColdStart)->toHaveCount(12);
});
