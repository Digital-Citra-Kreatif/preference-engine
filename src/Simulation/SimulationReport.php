<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Simulation;

final readonly class SimulationReport
{
    /**
     * @param  list<array{name: string, converged: bool, capped: bool, stop_reason?: string, swipes: int, top5_precision: float, rolling_accuracy: float, core_settled_share: float, indifferent_core_count: int}>  $userResults
     * @param  array<string, array{bucket: string, count: int, mean_meter: float, mean_accuracy: float, mean_settled: float, mean_top5_precision: float}>  $meterCalibration
     * @param  array<string, array{policy: string, median_swipes: float, mean_swipes: float, convergence_rate: float, mean_top5_precision: float}>  $policyComparison
     */
    public function __construct(
        public int $userCount,
        public int $librarySize,
        public float $medianSwipes,
        public float $p25Swipes,
        public float $p75Swipes,
        public float $meanSwipes,
        public float $convergenceRate,
        public float $meanTop5Precision,
        public float $medianTop5Precision,
        public float $meanRollingAccuracy,
        public array $userResults,
        public array $meterCalibration,
        public array $policyComparison = [],
        public ?float $oracleConfirmExploreAccuracy = null,
        public ?float $oracleZeroNoiseTop5Precision = null,
    ) {}

    public function toMarkdown(): string
    {
        $early = array_values(array_filter($this->userResults, static fn (array $r): bool => $r['swipes'] <= 60));
        $late = array_values(array_filter($this->userResults, static fn (array $r): bool => $r['swipes'] > 60));
        $convUsers = array_values(array_filter($this->userResults, static fn (array $r): bool => ($r['stop_reason'] ?? null) === 'converged' || ($r['stop_reason'] ?? null) === null && $r['converged']));
        $stopReasonCounts = [];
        foreach ($this->userResults as $row) {
            $reason = $row['stop_reason'] ?? ($row['converged'] ? 'converged' : 'cap');
            $stopReasonCounts[$reason] = ($stopReasonCounts[$reason] ?? 0) + 1;
        }
        ksort($stopReasonCounts);
        $meanPrec = static fn (array $rows): float => $rows === []
            ? 0.0
            : array_sum(array_map(static fn (array $r): float => $r['top5_precision'], $rows)) / count($rows);
        $totalIndiff = array_sum(array_map(static fn (array $r): int => $r['indifferent_core_count'], $this->userResults));

        $lines = [
            '# Preference Engine Simulation Report',
            '',
            '- **Library size**: '.$this->librarySize.' synthetic items (clustered 32-dim embeddings, 71 in-model features)',
            '- **Users simulated**: '.$this->userCount.' (5 named personas + '.max(0, $this->userCount - 5).' random users)',
            '- **Convergence rate**: '.sprintf('%.1f%%', $this->convergenceRate * 100.0).' ('.$totalIndiff.' core choice attributes resolved via indifference across sessions)',
            '- **Swipes to convergence**: median **'.sprintf('%.1f', $this->medianSwipes).'** (IQR '.sprintf('%.1f', $this->p25Swipes).'–'.sprintf('%.1f', $this->p75Swipes).', mean '.sprintf('%.1f', $this->meanSwipes).')',
            '- **Top-5 liked feature precision**: mean **'.sprintf('%.1f%%', $this->meanTop5Precision * 100.0).'** (median '.sprintf('%.1f%%', $this->medianTop5Precision * 100.0).')',
            sprintf('- **Early vs late precision**: `<= 60` swipes (n=%d) = **%.1f%%** | `> 60` swipes (n=%d) = **%.1f%%**', count($early), $meanPrec($early) * 100.0, count($late), $meanPrec($late) * 100.0),
            sprintf('- **Converged precision**: converged (n=%d) = **%.1f%%**', count($convUsers), $meanPrec($convUsers) * 100.0),
            '- **Stop reasons**: '.implode(', ', array_map(static fn (string $reason, int $n): string => "{$reason}={$n}", array_keys($stopReasonCounts), array_values($stopReasonCounts))),
            '- **Final rolling predictive accuracy (confirm + explore)**: '.sprintf('%.1f%%', $this->meanRollingAccuracy * 100.0),
        ];

        if ($this->oracleConfirmExploreAccuracy !== null) {
            $relAcc = $this->oracleConfirmExploreAccuracy > 0.0
                ? ($this->meanRollingAccuracy / $this->oracleConfirmExploreAccuracy) * 100.0
                : 0.0;
            $lines[] = sprintf(
                '- **Oracle predictive accuracy ceiling (confirm + explore)**: %.1f%% (model achieves %.1f%% of oracle)',
                $this->oracleConfirmExploreAccuracy * 100.0,
                $relAcc,
            );
        }

        if ($this->oracleZeroNoiseTop5Precision !== null) {
            $relTop5 = $this->oracleZeroNoiseTop5Precision > 0.0
                ? ($this->meanTop5Precision / $this->oracleZeroNoiseTop5Precision) * 100.0
                : 0.0;
            $lines[] = sprintf(
                '- **Oracle zero-noise top-5 precision ceiling (0%% flips/skips)**: %.1f%% (5%%-noise model achieves %.1f%% of noise-free ceiling)',
                $this->oracleZeroNoiseTop5Precision * 100.0,
                $relTop5,
            );
        }

        $lines[] = '';
        $lines[] = '## Meter Calibration';
        $lines[] = '';
        $lines[] = '| Meter Bucket | Samples | Mean Meter | Rolling Accuracy | Core Settled Share | Top-5 Precision |';
        $lines[] = '|---|---:|---:|---:|---:|---:|';

        foreach ($this->meterCalibration as $row) {
            $lines[] = sprintf(
                '| %s | %d | %.1f%% | %.1f%% | %.1f%% | %.1f%% |',
                $row['bucket'],
                $row['count'],
                $row['mean_meter'] * 100.0,
                $row['mean_accuracy'] * 100.0,
                $row['mean_settled'] * 100.0,
                $row['mean_top5_precision'] * 100.0,
            );
        }

        if ($this->policyComparison !== []) {
            $lines[] = '';
            $lines[] = '## Policy Comparison';
            $lines[] = '';
            $lines[] = '| Policy | Convergence Rate | Median Swipes | Mean Swipes | Mean Top-5 Precision |';
            $lines[] = '|---|---:|---:|---:|---:|';

            foreach ($this->policyComparison as $row) {
                $lines[] = sprintf(
                    '| %s | %.1f%% | %.1f | %.1f | %.1f%% |',
                    $row['policy'],
                    $row['convergence_rate'] * 100.0,
                    $row['median_swipes'],
                    $row['mean_swipes'],
                    $row['mean_top5_precision'] * 100.0,
                );
            }
        }

        $lines[] = '';
        $lines[] = '## Named Persona Sample';
        $lines[] = '';
        $lines[] = '| User | Converged | Swipes | Top-5 Precision | Rolling Accuracy | Core Settled |';
        $lines[] = '|---|---|---:|---:|---:|---:|';

        foreach (array_slice($this->userResults, 0, 10) as $row) {
            $lines[] = sprintf(
                '| %s | %s | %d | %.1f%% | %.1f%% | %.1f%% |',
                $row['name'],
                $row['converged'] ? 'yes' : 'no ('.($row['stop_reason'] ?? 'cap').')',
                $row['swipes'],
                $row['top5_precision'] * 100.0,
                $row['rolling_accuracy'] * 100.0,
                $row['core_settled_share'] * 100.0,
            );
        }

        return implode("\n", $lines)."\n";
    }
}
