<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Selection;

use Random\Randomizer;
use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Contracts\Item;
use TasteLab\PreferenceEngine\Feature\AttributeDefinition;
use TasteLab\PreferenceEngine\Feature\FeatureKind;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Support\Math;

/**
 * Cold-start round builder (SPEC 8.5.1):
 * - At least N items per option of the stratification choice attribute (preferring top quality percentile)
 * - Fill remainder by k-center greedy on embeddings
 * - Shuffle with seeded RNG
 */
final readonly class ColdStart
{
    public Settings $settings;

    public function __construct(?Settings $settings = null)
    {
        $this->settings = $settings ?? Settings::defaults();
    }

    /**
     * @param  list<Item>  $candidates
     * @param  array<string, float>  $qualityScores  Optional map of item id => quality score in [0, 1].
     * @return list<Item>
     */
    public function firstRound(
        array $candidates,
        FeatureSpace $space,
        ?int $size = null,
        ?Randomizer $rng = null,
        ?string $stratifyAttribute = null,
        array $qualityScores = [],
    ): array {
        if ($candidates === []) {
            return [];
        }

        $targetSize = min($size ?? $this->settings->coldStartSize, count($candidates));
        $rng ??= Math::deterministicRandomizer('cold-start');

        $chosen = [];
        $chosenIds = [];

        $attr = $this->resolveStratifyAttribute($space, $stratifyAttribute);

        if ($attr !== null) {
            $qualityCutoff = $this->qualityThreshold($candidates, $qualityScores);
            $byOption = $this->groupByTopOption($candidates, $attr);

            $minPerOption = max(1, $this->settings->coldStartMinPerOption);

            for ($round = 0; $round < $minPerOption; $round++) {
                foreach ($attr->options as $option) {
                    if (count($chosen) >= $targetSize) {
                        break 2;
                    }

                    $pool = $byOption[$option] ?? [];
                    $picked = $this->pickBestForOption($pool, $chosen, $chosenIds, $qualityScores, $qualityCutoff, $rng);

                    if ($picked !== null) {
                        $chosen[] = $picked;
                        $chosenIds[$picked->id()] = true;
                    }
                }
            }
        }

        // Fill remaining slots with k-center greedy on embeddings (fallback to feature vectors)
        $remaining = [];
        foreach ($candidates as $candidate) {
            if (! isset($chosenIds[$candidate->id()])) {
                $remaining[] = $candidate;
            }
        }

        if ($chosen === [] && $remaining !== []) {
            $firstIdx = $rng->getInt(0, count($remaining) - 1);
            $first = $remaining[$firstIdx];
            $chosen[] = $first;
            $chosenIds[$first->id()] = true;
            array_splice($remaining, $firstIdx, 1);
        }

        if (count($chosen) < $targetSize && $remaining !== []) {
            $minDist = [];
            foreach ($remaining as $idx => $item) {
                $minDist[$idx] = $this->minDistanceToSet($item, $chosen);
            }

            while (count($chosen) < $targetSize && $remaining !== []) {
                $bestIdx = 0;
                $bestDist = -INF;

                foreach ($remaining as $idx => $item) {
                    if ($minDist[$idx] > $bestDist) {
                        $bestDist = $minDist[$idx];
                        $bestIdx = $idx;
                    }
                }

                $picked = $remaining[$bestIdx];
                $chosen[] = $picked;
                $chosenIds[$picked->id()] = true;
                array_splice($remaining, $bestIdx, 1);
                array_splice($minDist, $bestIdx, 1);

                foreach ($remaining as $idx => $item) {
                    $d = $this->distance($item, $picked);
                    if ($d < $minDist[$idx]) {
                        $minDist[$idx] = $d;
                    }
                }
            }
        }

        /** @var list<Item> $shuffled */
        $shuffled = $rng->shuffleArray($chosen);

        return $shuffled;
    }

    private function resolveStratifyAttribute(FeatureSpace $space, ?string $explicit): ?AttributeDefinition
    {
        $target = $explicit ?? $this->settings->coldStartStratifyAttribute;

        if ($target !== null) {
            $attr = $space->attribute($target);
            if ($attr !== null && $attr->kind === FeatureKind::Choice && $attr->inModel) {
                return $attr;
            }
        }

        foreach ($space->coreAttributes() as $attr) {
            if ($attr->kind === FeatureKind::Choice) {
                return $attr;
            }
        }

        foreach ($space->modelAttributes() as $attr) {
            if ($attr->kind === FeatureKind::Choice) {
                return $attr;
            }
        }

        return null;
    }

    /**
     * @param  list<Item>  $candidates
     * @param  array<string, float>  $qualityScores
     */
    private function qualityThreshold(array $candidates, array $qualityScores): ?float
    {
        if ($qualityScores === []) {
            return null;
        }

        $scores = [];
        foreach ($candidates as $candidate) {
            if (isset($qualityScores[$candidate->id()])) {
                $scores[] = $qualityScores[$candidate->id()];
            }
        }

        if ($scores === []) {
            return null;
        }

        rsort($scores);
        $topIndex = max(0, (int) floor(count($scores) * $this->settings->coldStartQualityPercentile) - 1);

        return $scores[$topIndex];
    }

    /**
     * @param  list<Item>  $candidates
     * @return array<string, list<Item>>
     */
    private function groupByTopOption(array $candidates, AttributeDefinition $attr): array
    {
        $grouped = [];
        foreach ($attr->options as $option) {
            $grouped[$option] = [];
        }

        foreach ($candidates as $candidate) {
            $bestOption = null;
            $bestValue = 0.0;
            $features = $candidate->features();

            foreach ($attr->options as $option) {
                $featureName = FeatureSpace::choiceFeatureName($attr->key, $option);
                $val = $features->get($featureName);
                if ($val > $bestValue) {
                    $bestValue = $val;
                    $bestOption = $option;
                }
            }

            if ($bestOption !== null) {
                $grouped[$bestOption][] = $candidate;
            }
        }

        return $grouped;
    }

    /**
     * @param  list<Item>  $pool
     * @param  list<Item>  $chosen
     * @param  array<string, true>  $chosenIds
     * @param  array<string, float>  $qualityScores
     */
    private function pickBestForOption(
        array $pool,
        array $chosen,
        array $chosenIds,
        array $qualityScores,
        ?float $qualityCutoff,
        Randomizer $rng,
    ): ?Item {
        $unpicked = array_values(array_filter(
            $pool,
            static fn (Item $item): bool => ! isset($chosenIds[$item->id()]),
        ));

        if ($unpicked === []) {
            return null;
        }

        if ($qualityCutoff !== null) {
            $topQuality = array_values(array_filter(
                $unpicked,
                static fn (Item $item): bool => ($qualityScores[$item->id()] ?? -INF) >= $qualityCutoff,
            ));

            if ($topQuality !== []) {
                $unpicked = $topQuality;
            } else {
                // Fall back to highest quality candidates in this option
                usort(
                    $unpicked,
                    static fn (Item $a, Item $b): int => ($qualityScores[$b->id()] ?? 0.0) <=> ($qualityScores[$a->id()] ?? 0.0),
                );
                $unpicked = array_slice($unpicked, 0, max(1, min(3, count($unpicked))));
            }
        }

        if ($chosen === []) {
            return $unpicked[$rng->getInt(0, count($unpicked) - 1)];
        }

        // Pick farthest from already-chosen set for diversity within cold start
        $bestItem = $unpicked[0];
        $bestDist = -INF;

        foreach ($unpicked as $item) {
            $d = $this->minDistanceToSet($item, $chosen);
            if ($d > $bestDist) {
                $bestDist = $d;
                $bestItem = $item;
            }
        }

        return $bestItem;
    }

    /**
     * @param  list<Item>  $set
     */
    private function minDistanceToSet(Item $item, array $set): float
    {
        $min = INF;

        foreach ($set as $other) {
            $d = $this->distance($item, $other);
            if ($d < $min) {
                $min = $d;
            }
        }

        return $min;
    }

    private function distance(Item $a, Item $b): float
    {
        $ea = $a->embedding();
        $eb = $b->embedding();

        if ($ea !== null && $eb !== null) {
            return Math::cosineDistance($ea, $eb);
        }

        return Math::cosineDistance($a->features()->values(), $b->features()->values());
    }
}
