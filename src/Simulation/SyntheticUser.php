<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Simulation;

use Random\Randomizer;
use TasteLab\PreferenceEngine\Contracts\Item;
use TasteLab\PreferenceEngine\Feature\FeatureKind;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Model\Verdict;
use TasteLab\PreferenceEngine\Support\Math;

/**
 * Synthetic user with ground-truth feature weights and noisy swipe behavior (SPEC 8.9).
 */
final readonly class SyntheticUser
{
    /**
     * @param  list<float>  $trueWeights
     * @param  list<float>|null  $secondaryWeights  Optional second taste pole for mixed-taste users.
     */
    public function __construct(
        public string $name,
        public array $trueWeights,
        public float $temperature = 0.5,
        public float $flipRate = 0.05,
        public float $skipRate = 0.05,
        public bool $isMixedTaste = false,
        private ?array $secondaryWeights = null,
    ) {}

    public function swipe(Item $item, Randomizer $rng): Verdict
    {
        if ($this->skipRate > 0.0 && $rng->getFloat(0.0, 1.0) < $this->skipRate) {
            return Verdict::Skip;
        }

        $weights = $this->trueWeights;
        if ($this->secondaryWeights !== null && $rng->getFloat(0.0, 1.0) < 0.5) {
            $weights = $this->secondaryWeights;
        }

        $logit = $item->features()->dot($weights) / max(0.05, $this->temperature);
        $p = Math::sigmoid($logit);

        $positive = $rng->getFloat(0.0, 1.0) < $p;
        $flipped = $this->flipRate > 0.0 && $rng->getFloat(0.0, 1.0) < $this->flipRate;

        if ($flipped) {
            $positive = ! $positive;
        }

        if (! $positive) {
            return Verdict::Dislike;
        }

        if (! $flipped && $p > 0.93 && $rng->getFloat(0.0, 1.0) < 0.20) {
            return Verdict::SuperLike;
        }

        return Verdict::Like;
    }

    /**
     * @return list<string>
     */
    public function topLikedFeatures(FeatureSpace $space, int $k = 5): array
    {
        $entries = [];

        foreach ($space->features() as $feature) {
            if ($feature->isBias) {
                continue;
            }
            $w = $this->trueWeights[$feature->index] ?? 0.0;
            if ($w > 0.0) {
                $entries[] = ['name' => $feature->name, 'weight' => $w];
            }
        }

        usort($entries, static fn (array $a, array $b): int => $b['weight'] <=> $a['weight']);

        return array_map(
            static fn (array $e): string => $e['name'],
            array_slice($entries, 0, $k),
        );
    }

    /**
     * @param  list<Item>  $calibrationItems
     */
    public static function random(
        string $name,
        FeatureSpace $space,
        int|string $seed,
        array $calibrationItems = [],
        float $temperature = 0.35,
        float $flipRate = 0.05,
        float $skipRate = 0.05,
    ): self {
        $rng = Math::deterministicRandomizer($seed);
        $weights = array_fill(0, $space->dimension(), 0.0);

        foreach ($space->modelAttributes() as $attr) {
            if ($attr->kind === FeatureKind::Choice) {
                /** @var list<string> $shuffledOpts */
                $shuffledOpts = $rng->shuffleArray($attr->options);
                $likeCount = 1;
                $dislikeCount = $attr->core ? 1 : 0;

                for ($i = 0; $i < $likeCount && $i < count($shuffledOpts); $i++) {
                    $idx = $space->indexOf(FeatureSpace::choiceFeatureName($attr->key, $shuffledOpts[$i]));
                    if ($idx !== null) {
                        $weights[$idx] = $rng->getFloat($attr->core ? 2.0 : 1.0, $attr->core ? 3.0 : 1.6);
                    }
                }

                for ($i = 0; $i < $dislikeCount && ($likeCount + $i) < count($shuffledOpts); $i++) {
                    $idx = $space->indexOf(FeatureSpace::choiceFeatureName($attr->key, $shuffledOpts[$likeCount + $i]));
                    if ($idx !== null) {
                        $weights[$idx] = -$rng->getFloat(1.4, 2.2);
                    }
                }
            } elseif ($attr->kind === FeatureKind::Score) {
                if ($attr->core && $rng->getFloat(0.0, 1.0) < 0.65) {
                    $idx = $space->indexOf($attr->key);
                    if ($idx !== null) {
                        $sign = $rng->getInt(0, 1) === 1 ? 1.0 : -1.0;
                        $weights[$idx] = $sign * $rng->getFloat(1.4, 2.2);
                    }
                }
            } elseif ($attr->kind === FeatureKind::Tag) {
                if ($rng->getFloat(0.0, 1.0) < 0.12) {
                    $idx = $space->indexOf($attr->key);
                    if ($idx !== null) {
                        $sign = $rng->getInt(0, 1) === 1 ? 1.0 : -1.0;
                        $weights[$idx] = $sign * $rng->getFloat(0.8, 1.4);
                    }
                }
            }
        }

        $weights = self::calibrateBias($space, array_values($weights), $calibrationItems, targetLikeShare: 0.42);

        return new self(
            name: $name,
            trueWeights: $weights,
            temperature: $temperature,
            flipRate: $flipRate,
            skipRate: $skipRate,
        );
    }

    /**
     * @param  list<Item>  $calibrationItems
     * @return list<self>
     */
    public static function namedPersonas(
        FeatureSpace $space,
        array $calibrationItems = [],
        float $temperature = 0.35,
        float $flipRate = 0.05,
        float $skipRate = 0.05,
    ): array {
        $personas = [
            'editorial_serif_lover' => [
                'visual_style:editorial' => 2.5,
                'visual_style:minimal' => 1.4,
                'visual_style:brutalist' => -2.2,
                'visual_style:techno/futuristic' => -2.0,
                'layout:single-column-narrative' => 2.0,
                'layout:asymmetric-grid' => 1.5,
                'color_mode:light' => 1.8,
                'color_mode:dark' => -1.4,
                'color_temperature' => 2.0,
                'type_primary:serif' => 2.6,
                'type_primary:mono' => -1.5,
                'type_scale' => 1.8,
                'density' => -1.6,
                'whitespace' => 1.9,
                'imagery:photography' => 2.0,
                'imagery:3d-render' => -1.4,
                'ornament_stat_boxes' => -1.5,
                'mood_calm' => 1.3,
            ],
            'dark_techno' => [
                'visual_style:techno/futuristic' => 2.6,
                'visual_style:brutalist' => 1.4,
                'visual_style:retro/vintage' => -2.0,
                'visual_style:organic/natural' => -2.2,
                'layout:bento-cards' => 1.8,
                'layout:full-bleed-media' => 1.4,
                'color_mode:dark' => 2.5,
                'color_mode:light' => -2.0,
                'color_temperature' => -2.0,
                'type_primary:mono' => 2.4,
                'type_primary:serif' => -1.8,
                'type_scale' => 1.6,
                'density' => 1.5,
                'imagery:3d-render' => 2.2,
                'imagery:illustration' => -1.3,
                'mood_technical' => 1.5,
                'mood_experimental' => 1.4,
            ],
            'warm_minimal' => [
                'visual_style:minimal' => 2.6,
                'visual_style:organic/natural' => 1.5,
                'visual_style:maximalist' => -2.5,
                'layout:classic-grid' => 1.8,
                'color_mode:light' => 2.2,
                'color_mode:dark' => -1.8,
                'color_temperature' => 2.1,
                'saturation' => -1.5,
                'density' => -2.2,
                'whitespace' => 2.0,
                'type_primary:sans' => 2.1,
                'type_scale' => -1.4,
                'imagery:product-shots' => 1.9,
                'ornament_drop_shadows' => -1.6,
                'mood_calm' => 1.5,
            ],
            'swiss_brutalist' => [
                'visual_style:swiss/grid' => 2.5,
                'visual_style:brutalist' => 2.2,
                'visual_style:playful' => -2.2,
                'visual_style:illustrative' => -2.0,
                'layout:asymmetric-grid' => 2.1,
                'color_mode:mixed' => 1.8,
                'color_temperature' => -1.4,
                'contrast' => 1.9,
                'corners' => -1.8,
                'type_primary:mono' => 2.1,
                'type_primary:sans' => 1.5,
                'type_scale' => 2.2,
                'density' => 1.6,
                'imagery:type-only' => 2.0,
                'ornament_visible_borders' => 1.7,
                'ornament_pill_buttons' => -1.6,
            ],
            'playful_illustrative' => [
                'visual_style:playful' => 2.5,
                'visual_style:illustrative' => 2.3,
                'visual_style:corporate-clean' => -2.2,
                'layout:bento-cards' => 2.0,
                'color_mode:light' => 1.7,
                'color_temperature' => 1.8,
                'saturation' => 1.8,
                'corners' => 1.8,
                'type_primary:display' => 2.3,
                'type_scale' => 1.5,
                'density' => -1.2,
                'imagery:illustration' => 2.4,
                'mood_playful' => 1.6,
                'mood_friendly' => 1.4,
            ],
        ];

        $result = [];
        foreach ($personas as $personaName => $map) {
            $weights = array_fill(0, $space->dimension(), 0.0);
            foreach ($map as $featureName => $weight) {
                $idx = $space->indexOf($featureName);
                if ($idx !== null) {
                    $weights[$idx] = $weight;
                }
            }

            $weights = self::calibrateBias($space, array_values($weights), $calibrationItems, targetLikeShare: 0.42);
            $result[] = new self($personaName, $weights, $temperature, $flipRate, $skipRate);
        }

        return $result;
    }

    public static function mixedTastePersona(
        FeatureSpace $space,
        float $temperature = 0.5,
        float $flipRate = 0.05,
        float $skipRate = 0.05,
    ): self {
        $poleA = array_fill(0, $space->dimension(), 0.0);
        $poleB = array_fill(0, $space->dimension(), 0.0);

        $mapA = [
            'visual_style:minimal' => 2.6,
            'color_mode:light' => 2.4,
            'type_primary:serif' => 2.2,
            'density' => -2.0,
        ];
        $mapB = [
            'visual_style:brutalist' => 2.6,
            'color_mode:dark' => 2.4,
            'type_primary:mono' => 2.2,
            'density' => 2.0,
        ];

        foreach ($mapA as $f => $w) {
            $idx = $space->indexOf($f);
            if ($idx !== null) {
                $poleA[$idx] = $w;
            }
        }
        foreach ($mapB as $f => $w) {
            $idx = $space->indexOf($f);
            if ($idx !== null) {
                $poleB[$idx] = $w;
            }
        }

        return new self(
            name: 'mixed_taste_bimodal',
            trueWeights: array_values($poleA),
            temperature: $temperature,
            flipRate: $flipRate,
            skipRate: $skipRate,
            isMixedTaste: true,
            secondaryWeights: array_values($poleB),
        );
    }

    /**
     * Shift the bias weight so the user likes roughly $targetLikeShare of the library.
     *
     * @param  list<float>  $weights
     * @param  list<Item>  $items
     * @return list<float>
     */
    private static function calibrateBias(FeatureSpace $space, array $weights, array $items, float $targetLikeShare): array
    {
        $biasIdx = $space->indexOf(FeatureSpace::BIAS_FEATURE);
        if ($biasIdx === null || $items === []) {
            return $weights;
        }

        $sample = array_slice($items, 0, min(200, count($items)));
        $scores = [];
        $weights[$biasIdx] = 0.0;
        $weights = array_values($weights);

        foreach ($sample as $item) {
            $scores[] = $item->features()->dot($weights);
        }

        sort($scores);
        $quantileIdx = (int) floor((1.0 - $targetLikeShare) * (count($scores) - 1));
        $weights[$biasIdx] = -$scores[$quantileIdx];

        return array_values($weights);
    }
}
