<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Export;

final readonly class UnclearAttribute
{
    public function __construct(
        public string $attribute,
        public float $confidence,
        public string $note = 'Insufficient or mixed signal.',
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'attribute' => $this->attribute,
            'confidence' => $this->confidence,
            'note' => $this->note,
        ];
    }
}
