<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Selection;

use Random\Randomizer;
use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Contracts\Item;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Model\Posterior;
use TasteLab\PreferenceEngine\Model\PreferenceModel;
use TasteLab\PreferenceEngine\Support\Math;

/**
 * Active-learning round selector (SPEC 8.5.2):
 * - Subsamples large candidate pools (400 nearest + 400 random)
 * - Allocates round across learn / confirm / explore buckets
 * - Enforces embedding diversity (cosine < diversityCosineMax)
 * - Places confirm cards at least every confirmMaxGap positions
 */
final readonly class Selector
{
    public Settings $settings;

    public AcquisitionStrategy $acquisition;

    private PreferenceModel $model;

    public function __construct(
        ?Settings $settings = null,
        ?AcquisitionStrategy $acquisition = null,
        private ?FeatureSpace $space = null,
    ) {
        $this->settings = $settings ?? Settings::defaults();
        $this->acquisition = $acquisition ?? new CoreInformationGainAcquisition($this->space);
        $this->model = new PreferenceModel($this->settings);
    }

    /**
     * @param  list<Item>  $candidates
     * @param  list<string|Item>  $seen
     * @param  array<string, int>  $clusterAssignments  Optional precomputed item ID => cluster ID map for explore.
     * @return list<Item>
     */
    public function nextRound(
        Posterior $posterior,
        array $candidates,
        array $seen = [],
        ?SelectionPolicy $policy = null,
        ?Randomizer $rng = null,
        array $clusterAssignments = [],
    ): array {
        return array_map(
            static fn (SelectedItem $s): Item => $s->item,
            $this->nextRoundDetailed($posterior, $candidates, $seen, $policy, $rng, $clusterAssignments),
        );
    }

    /**
     * @param  list<Item>  $candidates
     * @param  list<string|Item>  $seen
     * @param  array<string, int>  $clusterAssignments  Optional precomputed item ID => cluster ID map for explore.
     * @return list<SelectedItem>
     */
    public function nextRoundDetailed(
        Posterior $posterior,
        array $candidates,
        array $seen = [],
        ?SelectionPolicy $policy = null,
        ?Randomizer $rng = null,
        array $clusterAssignments = [],
    ): array {
        $policy ??= SelectionPolicy::fromSettings($this->settings);
        $rng ??= Math::deterministicRandomizer('selector-default');

        $seenIds = [];
        $seenItemsById = [];

        foreach ($seen as $entry) {
            if ($entry instanceof Item) {
                $seenIds[$entry->id()] = true;
                $seenItemsById[$entry->id()] = $entry;
            } else {
                $seenIds[$entry] = true;
            }
        }

        $unseen = [];
        foreach ($candidates as $candidate) {
            if (isset($seenIds[$candidate->id()])) {
                $seenItemsById[$candidate->id()] ??= $candidate;

                continue;
            }
            $unseen[] = $candidate;
        }

        if ($unseen === []) {
            return [];
        }

        $pool = $this->subsamplePool($posterior, $unseen, $rng);
        $targetSize = min($policy->roundSize, count($pool));
        $bucketCounts = $policy->allocateCounts();
        $focusMask = $this->resolveFocusMask($posterior, $policy->focus);

        // Score predictions once for confirm / ordering
        $predictions = [];
        foreach ($pool as $item) {
            $predictions[$item->id()] = $this->model->predict($posterior, $item->features())->probability;
        }

        $selected = [];
        $selectedIds = [];

        // 1. Explore bucket: from embedding clusters least seen so far
        if ($bucketCounts['explore'] > 0) {
            $exploreCandidates = $this->rankExploreCandidates(
                array_merge(array_values($seenItemsById), $pool),
                $pool,
                $seenIds,
                $rng,
                $clusterAssignments,
            );

            foreach ($exploreCandidates as $item) {
                if (count($selected) >= $bucketCounts['explore'] || count($selected) >= $targetSize) {
                    break;
                }

                if (isset($selectedIds[$item->id()]) || ! $this->isDiverse($item, $selected)) {
                    continue;
                }

                $selected[] = new SelectedItem($item, SelectionRole::Explore, $predictions[$item->id()]);
                $selectedIds[$item->id()] = true;
            }
        }

        // 2. Confirm bucket: highest predicted like probability
        $confirmTarget = count($selected) + $bucketCounts['confirm'];
        if ($bucketCounts['confirm'] > 0 && count($selected) < $targetSize) {
            $confirmCandidates = $pool;
            usort($confirmCandidates, static function (Item $a, Item $b) use ($predictions): int {
                $cmp = $predictions[$b->id()] <=> $predictions[$a->id()];

                return $cmp !== 0 ? $cmp : ($a->id() <=> $b->id());
            });

            foreach ($confirmCandidates as $item) {
                if (count($selected) >= $confirmTarget || count($selected) >= $targetSize) {
                    break;
                }

                if (isset($selectedIds[$item->id()]) || ! $this->isDiverse($item, $selected)) {
                    continue;
                }

                $selected[] = new SelectedItem($item, SelectionRole::Confirm, $predictions[$item->id()]);
                $selectedIds[$item->id()] = true;
            }
        }

        // 3. Learn bucket: highest acquisition score (fills remaining slots up to targetSize)
        if (count($selected) < $targetSize) {
            $acqScores = [];
            foreach ($pool as $item) {
                if (isset($selectedIds[$item->id()])) {
                    continue;
                }
                $acqScores[$item->id()] = $this->acquisition->score($posterior, $item, $focusMask);
            }

            $learnCandidates = array_values(array_filter(
                $pool,
                static fn (Item $item): bool => ! isset($selectedIds[$item->id()]),
            ));

            usort($learnCandidates, static function (Item $a, Item $b) use ($acqScores): int {
                $cmp = $acqScores[$b->id()] <=> $acqScores[$a->id()];

                return $cmp !== 0 ? $cmp : ($a->id() <=> $b->id());
            });

            foreach ($learnCandidates as $item) {
                if (count($selected) >= $targetSize) {
                    break;
                }

                if (! $this->isDiverse($item, $selected)) {
                    continue;
                }

                $selected[] = new SelectedItem($item, SelectionRole::Learn, $acqScores[$item->id()]);
                $selectedIds[$item->id()] = true;
            }
        }

        return $this->orderWithConfirmCadence($selected, $rng);
    }

    /**
     * @param  list<Item>  $unseen
     * @return list<Item>
     */
    private function subsamplePool(Posterior $posterior, array $unseen, Randomizer $rng): array
    {
        $nearestCap = max(0, $this->settings->candidatePoolNearest);
        $randomCap = max(0, $this->settings->candidatePoolRandom);
        $limit = $nearestCap + $randomCap;

        if ($limit === 0 || count($unseen) <= $limit) {
            return $unseen;
        }

        $scored = [];
        foreach ($unseen as $item) {
            $scored[] = [
                'item' => $item,
                'score' => $item->features()->dot($posterior->means),
            ];
        }

        usort($scored, static function (array $a, array $b): int {
            $cmp = $b['score'] <=> $a['score'];

            return $cmp !== 0 ? $cmp : ($a['item']->id() <=> $b['item']->id());
        });

        $nearest = [];
        for ($i = 0; $i < $nearestCap && $i < count($scored); $i++) {
            $nearest[] = $scored[$i]['item'];
        }

        $rest = [];
        for ($i = $nearestCap; $i < count($scored); $i++) {
            $rest[] = $scored[$i]['item'];
        }

        if ($rest !== [] && $randomCap > 0) {
            /** @var list<Item> $shuffledRest */
            $shuffledRest = $rng->shuffleArray($rest);
            $randomSlice = array_slice($shuffledRest, 0, $randomCap);

            return array_merge($nearest, $randomSlice);
        }

        return $nearest;
    }

    /**
     * @param  list<Item>  $clusterSpaceItems
     * @param  list<Item>  $pool
     * @param  array<string, true>  $seenIds
     * @param  array<string, int>  $precomputedAssignments
     * @return list<Item>
     */
    private function rankExploreCandidates(
        array $clusterSpaceItems,
        array $pool,
        array $seenIds,
        Randomizer $rng,
        array $precomputedAssignments = [],
    ): array {
        if ($precomputedAssignments !== []) {
            $assignments = $precomputedAssignments;
        } else {
            $clustering = Clusterer::cluster(
                $clusterSpaceItems,
                $this->settings->exploreClusterCount,
                $rng,
                $this->settings->exploreClusterMaxIterations,
            );

            $assignments = $clustering['assignments'];
        }

        if ($assignments === []) {
            /** @var list<Item> $shuffled */
            $shuffled = $rng->shuffleArray($pool);

            return $shuffled;
        }

        $clusterSeenCounts = [];
        foreach ($assignments as $clusterId) {
            $clusterSeenCounts[$clusterId] = 0;
        }

        foreach ($seenIds as $seenId => $_) {
            if (isset($assignments[$seenId])) {
                $clusterSeenCounts[$assignments[$seenId]]++;
            }
        }

        $poolWithNoise = [];
        foreach ($pool as $item) {
            $clusterId = $assignments[$item->id()] ?? 0;
            $poolWithNoise[] = [
                'item' => $item,
                'seenCount' => $clusterSeenCounts[$clusterId] ?? 0,
                'tie' => $rng->getFloat(0.0, 1.0),
            ];
        }

        usort($poolWithNoise, static function (array $a, array $b): int {
            $cmp = $a['seenCount'] <=> $b['seenCount'];

            return $cmp !== 0 ? $cmp : ($a['tie'] <=> $b['tie']);
        });

        return array_map(
            static fn (array $entry): Item => $entry['item'],
            $poolWithNoise,
        );
    }

    /**
     * @param  list<SelectedItem>  $selected
     */
    private function isDiverse(Item $candidate, array $selected): bool
    {
        $candEmb = $candidate->embedding();
        if ($candEmb === null) {
            return true;
        }

        foreach ($selected as $existing) {
            $otherEmb = $existing->item->embedding();
            if ($otherEmb === null) {
                continue;
            }

            if (Math::cosineSimilarity($candEmb, $otherEmb) >= $this->settings->diversityCosineMax) {
                return false;
            }
        }

        return true;
    }

    /**
     * Place confirm items evenly so a confirm card appears at least every confirmMaxGap positions.
     *
     * @param  list<SelectedItem>  $selected
     * @return list<SelectedItem>
     */
    private function orderWithConfirmCadence(array $selected, Randomizer $rng): array
    {
        $total = count($selected);
        if ($total <= 1) {
            return $selected;
        }

        $confirms = [];
        $others = [];

        foreach ($selected as $entry) {
            if ($entry->role === SelectionRole::Confirm) {
                $confirms[] = $entry;
            } else {
                $others[] = $entry;
            }
        }

        if ($confirms === [] || $others === []) {
            return $selected;
        }

        /** @var list<SelectedItem> $shuffledOthers */
        $shuffledOthers = $rng->shuffleArray($others);

        $slots = array_fill(0, $total, null);
        $confirmCount = count($confirms);

        for ($i = 0; $i < $confirmCount; $i++) {
            $pos = (int) floor((($i + 1) * $total) / ($confirmCount + 1));
            while ($slots[$pos] !== null && $pos < $total - 1) {
                $pos++;
            }
            $slots[$pos] = $confirms[$i];
        }

        $otherIdx = 0;
        for ($i = 0; $i < $total; $i++) {
            if ($slots[$i] === null) {
                $slots[$i] = $shuffledOthers[$otherIdx];
                $otherIdx++;
            }
        }

        /** @var list<SelectedItem> $ordered */
        $ordered = array_values($slots);

        return $ordered;
    }

    /**
     * @param  list<string>  $focus
     * @return list<int>|null
     */
    private function resolveFocusMask(Posterior $posterior, array $focus): ?array
    {
        if ($focus === []) {
            return null;
        }

        if ($this->space !== null) {
            $mask = $this->space->focusMask($focus);

            return $mask !== [] ? $mask : null;
        }

        $indices = [];
        foreach ($posterior->featureNames as $idx => $name) {
            foreach ($focus as $target) {
                if ($name === $target || str_starts_with($name, $target.':')) {
                    $indices[$idx] = true;
                }
            }
        }

        if ($indices === []) {
            return null;
        }

        $result = array_keys($indices);
        sort($result);

        return $result;
    }
}
