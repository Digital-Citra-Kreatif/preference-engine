<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Model;

enum Verdict: string
{
    case Like = 'like';
    case SuperLike = 'super_like';
    case Dislike = 'dislike';
    case Skip = 'skip';

    public function isSkip(): bool
    {
        return $this === self::Skip;
    }

    public function isPositive(): bool
    {
        return $this === self::Like || $this === self::SuperLike;
    }
}
