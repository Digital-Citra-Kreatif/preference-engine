<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Selection;

use TasteLab\PreferenceEngine\Contracts\Item;

final readonly class SelectedItem
{
    public function __construct(
        public Item $item,
        public SelectionRole $role,
        public float $score,
    ) {}
}
