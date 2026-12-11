<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Contracts;

use TasteLab\PreferenceEngine\Feature\FeatureVector;

interface Item
{
    public function id(): string;

    public function features(): FeatureVector;

    /**
     * @return list<float>|null
     */
    public function embedding(): ?array;
}
