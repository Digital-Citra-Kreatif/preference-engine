<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Selection;

use InvalidArgumentException;
use TasteLab\PreferenceEngine\Config\Settings;

/**
 * Policy parameters controlling round size, learn/confirm/explore mix, and optional group focus.
 */
final readonly class SelectionPolicy
{
    /**
     * @param  list<string>  $focus  Attribute keys, groups, or feature names to emphasize during learning.
     */
    public function __construct(
        public int $roundSize,
        public float $learnShare,
        public float $confirmShare,
        public float $exploreShare,
        public array $focus = [],
    ) {
        if ($this->roundSize < 1) {
            throw new InvalidArgumentException('SelectionPolicy roundSize must be >= 1.');
        }

        $sum = $this->learnShare + $this->confirmShare + $this->exploreShare;

        if ($this->learnShare < 0.0 || $this->confirmShare < 0.0 || $this->exploreShare < 0.0 || $sum <= 0.0) {
            throw new InvalidArgumentException('SelectionPolicy shares must be non-negative and sum to > 0.');
        }
    }

    /**
     * @param  list<string>  $focus
     */
    public static function fromSettings(Settings $settings, array $focus = []): self
    {
        return new self(
            roundSize: $settings->roundSize,
            learnShare: $settings->learnShare,
            confirmShare: $settings->confirmShare,
            exploreShare: $settings->exploreShare,
            focus: $focus,
        );
    }

    /**
     * @param  list<string>  $focus
     */
    public function withFocus(array $focus): self
    {
        return new self(
            roundSize: $this->roundSize,
            learnShare: $this->learnShare,
            confirmShare: $this->confirmShare,
            exploreShare: $this->exploreShare,
            focus: $focus,
        );
    }

    /**
     * Compute integer bucket counts summing to $roundSize via Hamilton (largest remainder) apportionment.
     *
     * @return array{learn: int, confirm: int, explore: int}
     */
    public function allocateCounts(): array
    {
        $total = $this->learnShare + $this->confirmShare + $this->exploreShare;
        $exact = [
            'learn' => ($this->learnShare / $total) * $this->roundSize,
            'confirm' => ($this->confirmShare / $total) * $this->roundSize,
            'explore' => ($this->exploreShare / $total) * $this->roundSize,
        ];

        $counts = [
            'learn' => (int) floor($exact['learn']),
            'confirm' => (int) floor($exact['confirm']),
            'explore' => (int) floor($exact['explore']),
        ];

        $remaining = $this->roundSize - array_sum($counts);

        $remainders = [
            'learn' => $exact['learn'] - $counts['learn'],
            'confirm' => $exact['confirm'] - $counts['confirm'],
            'explore' => $exact['explore'] - $counts['explore'],
        ];

        // Sort keys by descending remainder (tie-break order: confirm, explore, learn)
        $order = ['confirm', 'explore', 'learn'];
        usort($order, static function (string $a, string $b) use ($remainders): int {
            $cmp = $remainders[$b] <=> $remainders[$a];

            return $cmp !== 0 ? $cmp : 0;
        });

        for ($i = 0; $i < $remaining; $i++) {
            $key = $order[$i % 3];
            $counts[$key]++;
        }

        return $counts;
    }

    public static function randomOnly(int $roundSize = 10): self
    {
        return new self($roundSize, 0.0, 0.0, 1.0);
    }
}
