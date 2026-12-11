<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Export;

use TasteLab\PreferenceEngine\Model\Posterior;

final readonly class ProfileData
{
    /**
     * @param  list<ProfileTrait>  $likes
     * @param  list<ProfileTrait>  $dislikes
     * @param  list<NeutralAttribute>  $neutral
     * @param  list<UnclearAttribute>  $unclear
     */
    public function __construct(
        public array $likes,
        public array $dislikes,
        public array $neutral,
        public array $unclear,
        public Posterior $effectivePosterior,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'likes' => array_map(static fn (ProfileTrait $t): array => $t->toArray(), $this->likes),
            'dislikes' => array_map(static fn (ProfileTrait $t): array => $t->toArray(), $this->dislikes),
            'neutral' => array_map(static fn (NeutralAttribute $n): array => $n->toArray(), $this->neutral),
            'unclear' => array_map(static fn (UnclearAttribute $u): array => $u->toArray(), $this->unclear),
            'effective_posterior' => $this->effectivePosterior->toArray(),
        ];
    }
}
