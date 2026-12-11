<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Model;

enum OverrideDirection: string
{
    case Like = 'like';
    case Dislike = 'dislike';
    case Neutral = 'neutral';
}
