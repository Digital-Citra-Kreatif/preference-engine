<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Feature;

enum FeatureKind: string
{
    case Choice = 'choice';
    case Score = 'score';
    case Tag = 'tag';
    case Measured = 'measured';
}
