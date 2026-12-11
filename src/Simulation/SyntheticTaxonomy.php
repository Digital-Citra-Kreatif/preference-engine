<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Simulation;

use TasteLab\PreferenceEngine\Feature\AttributeDefinition;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;

/**
 * Synthetic feature space shaped like SPEC 6.3 (kept in Simulation so core stays domain-agnostic).
 */
final class SyntheticTaxonomy
{
    public const array VISUAL_STYLES = [
        'minimal',
        'editorial',
        'swiss/grid',
        'brutalist',
        'corporate-clean',
        'luxury',
        'playful',
        'techno/futuristic',
        'organic/natural',
        'retro/vintage',
        'maximalist',
        'illustrative',
    ];

    public const array LAYOUTS = [
        'classic-grid',
        'asymmetric-grid',
        'single-column-narrative',
        'split-screen',
        'bento-cards',
        'full-bleed-media',
    ];

    public const array COLOR_MODES = ['light', 'dark', 'mixed'];

    public const array TYPE_PRIMARY = ['serif', 'sans', 'mono', 'display', 'mixed'];

    public const array IMAGERY = [
        'photography',
        'illustration',
        '3d-render',
        'type-only',
        'product-shots',
        'video-motion',
    ];

    public const array ORNAMENTS = [
        'ornament_gradients',
        'ornament_drop_shadows',
        'ornament_grain_noise',
        'ornament_visible_borders',
        'ornament_icons_in_circles',
        'ornament_pill_buttons',
        'ornament_equal_card_grids',
        'ornament_stat_boxes',
        'ornament_overlapping_elements',
        'ornament_oversized_numbers',
    ];

    public const array MOODS = [
        'mood_calm',
        'mood_bold',
        'mood_playful',
        'mood_serious',
        'mood_warm',
        'mood_premium',
        'mood_raw',
        'mood_technical',
        'mood_friendly',
        'mood_experimental',
    ];

    public const array MEASURED = [
        'm_palette_size',
        'm_lightness',
        'm_saturation',
        'm_contrast_ratio',
        'm_font_count',
        'm_serif_share',
        'm_type_ratio',
        'm_page_length',
        'm_section_count',
        'm_image_share',
        'm_motion_libs',
    ];

    public static function create(): FeatureSpace
    {
        $attributes = [
            AttributeDefinition::choice('visual_style', 'style', self::VISUAL_STYLES, core: true),
            AttributeDefinition::choice('layout', 'layout', self::LAYOUTS, core: true),
            AttributeDefinition::score('density', 'layout', core: true),
            AttributeDefinition::score('whitespace', 'layout', core: false),
            AttributeDefinition::choice('color_mode', 'colour', self::COLOR_MODES, core: true),
            AttributeDefinition::score('color_temperature', 'colour', core: true),
            AttributeDefinition::score('saturation', 'colour', core: false),
            AttributeDefinition::score('contrast', 'colour', core: false),
            AttributeDefinition::choice('type_primary', 'typography', self::TYPE_PRIMARY, core: true),
            AttributeDefinition::score('type_scale', 'typography', core: true),
            AttributeDefinition::choice('imagery', 'imagery', self::IMAGERY, core: true),
            AttributeDefinition::score('corners', 'shape', core: false),
        ];

        foreach (self::ORNAMENTS as $ornament) {
            $attributes[] = AttributeDefinition::tag($ornament, 'detail', core: false);
        }

        foreach (self::MOODS as $mood) {
            $attributes[] = AttributeDefinition::tag($mood, 'mood', core: false);
        }

        // Excluded context attribute (SPEC 6.3)
        $attributes[] = AttributeDefinition::choice(
            'industry',
            'context',
            ['tech', 'fashion', 'finance', 'culture', 'food', 'health', 'agency', 'ecommerce'],
            core: false,
            inModel: false,
        );

        foreach (self::MEASURED as $measured) {
            $attributes[] = AttributeDefinition::measured($measured, 'measured', mean: 0.0, std: 1.0, core: false);
        }

        return new FeatureSpace($attributes);
    }
}
