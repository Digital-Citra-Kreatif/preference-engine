<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Convergence;

/**
 * Explicit reason an evaluation stopped. Recorded at final assessment so
 * reports never have to guess whether a non-converged session capped,
 * ran out of pool, was finished manually, or never reached the minimum.
 */
enum StopReason: string
{
    case Converged = 'converged';
    case Cap = 'cap';
    case PoolExhausted = 'pool_exhausted';
    case Manual = 'manual';
    case Insufficient = 'insufficient';

    public function isTerminal(): bool
    {
        return $this !== self::Insufficient;
    }
}
