<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Selection;

use TasteLab\PreferenceEngine\Contracts\Item;
use TasteLab\PreferenceEngine\Model\Posterior;

interface AcquisitionStrategy
{
    /**
     * Score an item for learning informativeness under the current posterior.
     *
     * @param  list<int>|null  $focusMask  Optional feature indices to restrict uncertainty evaluation to.
     */
    public function score(Posterior $posterior, Item $item, ?array $focusMask = null): float;
}
