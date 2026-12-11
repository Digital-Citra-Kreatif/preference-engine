<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Export;

final readonly class ProfileTrait
{
    public function __construct(
        public string $attribute,
        public string $value,
        public float $strength,
        public float $confidence,
        public float $mean,
        public float $variance,
        public bool $settled,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'attribute' => $this->attribute,
            'value' => $this->value,
            'strength' => $this->strength,
            'confidence' => $this->confidence,
            'mean' => $this->mean,
            'variance' => $this->variance,
            'settled' => $this->settled,
        ];
    }
}
