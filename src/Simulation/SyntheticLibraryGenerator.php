<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Simulation;

use Random\Randomizer;
use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Support\Math;

/**
 * Generates a realistic ~2,000-item synthetic library with clustered embeddings and correlated measured features.
 */
final class SyntheticLibraryGenerator
{
    private const int EMBEDDING_DIM = 32;

    /**
     * @return list<SyntheticItem>
     */
    public static function generate(
        FeatureSpace $space,
        int $count = 2000,
        int|string $seed = 'library-v1',
        ?Settings $settings = null,
    ): array {
        $settings ??= Settings::defaults();
        $rng = Math::deterministicRandomizer($seed);

        $centroids = [];
        for ($c = 0; $c < 24; $c++) {
            $centroid = [];
            for ($d = 0; $d < self::EMBEDDING_DIM; $d++) {
                $centroid[] = self::gaussian($rng);
            }
            $centroids[] = Math::normalizeVector($centroid);
        }

        $items = [];
        $numStyles = count(SyntheticTaxonomy::VISUAL_STYLES);

        for ($i = 0; $i < $count; $i++) {
            $clusterId = $i % 24;
            $style = SyntheticTaxonomy::VISUAL_STYLES[$i % $numStyles];
            $layout = SyntheticTaxonomy::LAYOUTS[$rng->getInt(0, count(SyntheticTaxonomy::LAYOUTS) - 1)];
            $colorMode = SyntheticTaxonomy::COLOR_MODES[$rng->getInt(0, count(SyntheticTaxonomy::COLOR_MODES) - 1)];
            $typePrimary = SyntheticTaxonomy::TYPE_PRIMARY[$rng->getInt(0, count(SyntheticTaxonomy::TYPE_PRIMARY) - 1)];
            $imagery = SyntheticTaxonomy::IMAGERY[$rng->getInt(0, count(SyntheticTaxonomy::IMAGERY) - 1)];

            $visualStyleDist = self::softChoice(SyntheticTaxonomy::VISUAL_STYLES, $style, $rng, $rng->getFloat(0.74, 0.94));
            $layoutDist = self::softChoice(SyntheticTaxonomy::LAYOUTS, $layout, $rng, $rng->getFloat(0.72, 0.94));
            $colorModeDist = self::softChoice(SyntheticTaxonomy::COLOR_MODES, $colorMode, $rng, $rng->getFloat(0.74, 0.95));
            $typeDist = self::softChoice(SyntheticTaxonomy::TYPE_PRIMARY, $typePrimary, $rng, $rng->getFloat(0.72, 0.94));
            $imageryDist = self::softChoice(SyntheticTaxonomy::IMAGERY, $imagery, $rng, $rng->getFloat(0.72, 0.94));

            $density = Math::clamp(3.0 + self::gaussian($rng) * 1.1, 1.0, 5.0);
            $whitespace = Math::clamp(6.0 - $density + self::gaussian($rng) * 0.6, 1.0, 5.0);
            $colorTemp = Math::clamp(3.0 + self::gaussian($rng) * 1.1, 1.0, 5.0);
            $saturation = Math::clamp(3.0 + self::gaussian($rng) * 1.1, 1.0, 5.0);
            $contrast = Math::clamp(3.0 + self::gaussian($rng) * 1.1, 1.0, 5.0);
            $typeScale = Math::clamp(3.0 + self::gaussian($rng) * 1.1, 1.0, 5.0);
            $corners = Math::clamp(3.0 + self::gaussian($rng) * 1.1, 1.0, 5.0);

            $raw = [
                'visual_style' => $visualStyleDist,
                'layout' => $layoutDist,
                'color_mode' => $colorModeDist,
                'type_primary' => $typeDist,
                'imagery' => $imageryDist,
                'density' => $density,
                'whitespace' => $whitespace,
                'color_temperature' => $colorTemp,
                'saturation' => $saturation,
                'contrast' => $contrast,
                'type_scale' => $typeScale,
                'corners' => $corners,
            ];

            foreach (SyntheticTaxonomy::ORNAMENTS as $ornament) {
                $raw[$ornament] = $rng->getFloat(0.0, 1.0) < 0.22
                    ? $rng->getFloat(0.65, 0.95)
                    : $rng->getFloat(0.02, 0.22);
            }

            foreach (SyntheticTaxonomy::MOODS as $mood) {
                $raw[$mood] = $rng->getFloat(0.0, 1.0) < 0.25
                    ? $rng->getFloat(0.65, 0.95)
                    : $rng->getFloat(0.05, 0.25);
            }

            // Measured features correlate realistically with style/color/type/density
            $raw['m_lightness'] = ($colorModeDist['light'] - $colorModeDist['dark']) * 1.2 + self::gaussian($rng) * 0.3;
            $raw['m_serif_share'] = $typeDist['serif'] * 1.5 + self::gaussian($rng) * 0.3;
            $raw['m_type_ratio'] = ($typeScale - 3.0) * 0.6 + self::gaussian($rng) * 0.3;
            $raw['m_section_count'] = ($density - 3.0) * 0.6 + self::gaussian($rng) * 0.3;
            $raw['m_saturation'] = ($saturation - 3.0) * 0.6 + self::gaussian($rng) * 0.3;
            $raw['m_contrast_ratio'] = ($contrast - 3.0) * 0.6 + self::gaussian($rng) * 0.3;

            foreach (SyntheticTaxonomy::MEASURED as $measured) {
                if (! isset($raw[$measured])) {
                    $raw[$measured] = self::gaussian($rng) * 0.4;
                }
            }

            $features = $space->encode($raw, $settings);

            // Embedding = cluster centroid + noise (occasional tight twins for diversity testing)
            $noiseScale = ($i % 40 === 0) ? 0.08 : 0.32;
            $emb = [];
            foreach ($centroids[$clusterId] as $cVal) {
                $emb[] = $cVal + self::gaussian($rng) * $noiseScale;
            }
            $embedding = Math::normalizeVector($emb);
            $quality = Math::clamp(0.75 + self::gaussian($rng) * 0.12, 0.45, 0.99);

            $items[] = new SyntheticItem(
                id: sprintf('item-%04d', $i + 1),
                features: $features,
                embedding: $embedding,
                quality: $quality,
                clusterId: $clusterId,
            );
        }

        return $items;
    }

    /**
     * @param  list<string>  $options
     * @return array<string, float>
     */
    private static function softChoice(array $options, string $primary, Randomizer $rng, float $primaryProb): array
    {
        $remaining = 1.0 - $primaryProb;
        $otherWeights = [];
        $sum = 0.0;

        foreach ($options as $opt) {
            if ($opt === $primary) {
                continue;
            }
            $w = $rng->getFloat(0.01, 1.0);
            $otherWeights[$opt] = $w;
            $sum += $w;
        }

        $dist = [];
        foreach ($options as $opt) {
            if ($opt === $primary) {
                $dist[$opt] = $primaryProb;
            } else {
                $dist[$opt] = $sum > 0.0 ? ($otherWeights[$opt] / $sum) * $remaining : 0.0;
            }
        }

        return $dist;
    }

    private static function gaussian(Randomizer $rng): float
    {
        $u1 = max(1e-12, $rng->getFloat(0.0, 1.0));
        $u2 = $rng->getFloat(0.0, 1.0);

        return sqrt(-2.0 * log($u1)) * cos(2.0 * M_PI * $u2);
    }
}
