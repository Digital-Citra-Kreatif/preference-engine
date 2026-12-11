<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Selection;

use Random\Randomizer;
use TasteLab\PreferenceEngine\Contracts\Item;
use TasteLab\PreferenceEngine\Support\Math;

/**
 * Deterministic spherical k-means++ clusterer over item embeddings.
 */
final class Clusterer
{
    /**
     * @param  list<Item>  $items
     * @return array{assignments: array<string, int>, centroids: list<list<float>>}
     */
    public static function cluster(
        array $items,
        int $k,
        Randomizer $rng,
        int $maxIterations = 20,
    ): array {
        $vectors = [];
        $ids = [];

        foreach ($items as $item) {
            $vec = $item->embedding() ?? $item->features()->values();
            if ($vec === []) {
                continue;
            }
            $ids[] = $item->id();
            $vectors[] = Math::normalizeVector($vec);
        }

        $n = count($vectors);

        if ($n === 0 || $k <= 0) {
            return ['assignments' => [], 'centroids' => []];
        }

        $k = min($k, $n);
        $dim = count($vectors[0]);

        // k-means++ initialization
        $centroids = [];
        $firstIdx = $rng->getInt(0, $n - 1);
        $centroids[] = $vectors[$firstIdx];
        $minDistSq = array_fill(0, $n, INF);

        for ($c = 1; $c < $k; $c++) {
            $lastCentroid = $centroids[$c - 1];
            $totalDist = 0.0;

            for ($i = 0; $i < $n; $i++) {
                $d = max(0.0, 1.0 - self::dot($vectors[$i], $lastCentroid));
                if ($d < $minDistSq[$i]) {
                    $minDistSq[$i] = $d;
                }
                $totalDist += $minDistSq[$i];
            }

            if ($totalDist <= 1e-12) {
                $centroids[] = $vectors[$rng->getInt(0, $n - 1)];

                continue;
            }

            $target = $rng->getFloat(0.0, $totalDist);
            $cumulative = 0.0;
            $chosen = $n - 1;

            for ($i = 0; $i < $n; $i++) {
                $cumulative += $minDistSq[$i];
                if ($cumulative >= $target) {
                    $chosen = $i;

                    break;
                }
            }

            $centroids[] = $vectors[$chosen];
        }

        $assignments = array_fill(0, $n, 0);

        for ($iter = 0; $iter < $maxIterations; $iter++) {
            $changed = false;

            for ($i = 0; $i < $n; $i++) {
                $bestCluster = 0;
                $bestSim = -INF;

                foreach ($centroids as $cIdx => $centroid) {
                    $sim = self::dot($vectors[$i], $centroid);
                    if ($sim > $bestSim) {
                        $bestSim = $sim;
                        $bestCluster = $cIdx;
                    }
                }

                if ($assignments[$i] !== $bestCluster) {
                    $assignments[$i] = $bestCluster;
                    $changed = true;
                }
            }

            if (! $changed && $iter > 0) {
                break;
            }

            $sums = array_fill(0, $k, array_fill(0, $dim, 0.0));
            $counts = array_fill(0, $k, 0);

            for ($i = 0; $i < $n; $i++) {
                $cIdx = $assignments[$i];
                $counts[$cIdx]++;
                $vec = $vectors[$i];
                for ($d = 0; $d < $dim; $d++) {
                    $sums[$cIdx][$d] += $vec[$d];
                }
            }

            for ($cIdx = 0; $cIdx < $k; $cIdx++) {
                if ($counts[$cIdx] > 0) {
                    $centroids[$cIdx] = Math::normalizeVector(array_values($sums[$cIdx]));
                }
            }
        }

        $resultAssignments = [];
        foreach ($ids as $i => $id) {
            $resultAssignments[$id] = $assignments[$i];
        }

        return [
            'assignments' => $resultAssignments,
            'centroids' => $centroids,
        ];
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    private static function dot(array $a, array $b): float
    {
        $sum = 0.0;
        $count = min(count($a), count($b));

        for ($i = 0; $i < $count; $i++) {
            $sum += $a[$i] * $b[$i];
        }

        return $sum;
    }
}
