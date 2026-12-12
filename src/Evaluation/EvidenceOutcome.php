<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Evaluation;

use TasteLab\PreferenceEngine\Convergence\ConvergenceReport;
use TasteLab\PreferenceEngine\Convergence\StopReason;
use TasteLab\PreferenceEngine\Model\Posterior;

/**
 * Result of applying one evidence batch through EvidenceEngine: the
 * (possibly refitted) posterior, the convergence assessment computed
 * from that posterior, and the explicit stop reason when stopping.
 */
final readonly class EvidenceOutcome
{
    public function __construct(
        public Posterior $posterior,
        public ConvergenceReport $report,
        public ?StopReason $stopReason,
    ) {}

    public function shouldStop(): bool
    {
        return $this->stopReason !== null && $this->stopReason->isTerminal();
    }
}
