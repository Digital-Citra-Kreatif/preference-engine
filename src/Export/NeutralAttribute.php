<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Export;

final readonly class NeutralAttribute
{
    public function __construct(
        public string $attribute,
        public float $confidence,
        public string $note = 'No strong preference detected.',
        public bool $indifferent = false,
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
            'indifferent' => $this->indifferent,
        ];
    }
}
