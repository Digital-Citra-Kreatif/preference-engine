<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Convergence;

enum AttributeStatus: string
{
    case Settled = 'settled';
    case Neutral = 'neutral';
    case Unclear = 'unclear';

    public function isResolved(): bool
    {
        return $this === self::Settled || $this === self::Neutral;
    }
}
