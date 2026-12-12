<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Simulation;

use Random\Randomizer;
use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Contracts\Item;
use TasteLab\PreferenceEngine\Convergence\Convergence;
use TasteLab\PreferenceEngine\Convergence\StopReason;
use TasteLab\PreferenceEngine\Convergence\SwipeRecord;
use TasteLab\PreferenceEngine\Evaluation\EvidenceEngine;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Model\Posterior;
use TasteLab\PreferenceEngine\Model\PreferenceModel;
use TasteLab\PreferenceEngine\Model\SwipeObservation;
use TasteLab\PreferenceEngine\Selection\AcquisitionStrategy;
use TasteLab\PreferenceEngine\Selection\Clusterer;
use TasteLab\PreferenceEngine\Selection\ColdStart;
use TasteLab\PreferenceEngine\Selection\CoreInformationGainAcquisition;
use TasteLab\PreferenceEngine\Selection\SelectedItem;
use TasteLab\PreferenceEngine\Selection\SelectionPolicy;
use TasteLab\PreferenceEngine\Selection\SelectionRole;
use TasteLab\PreferenceEngine\Selection\Selector;
use TasteLab\PreferenceEngine\Support\Math;

final readonly class SimulationRunner
{
    public Settings $settings;

    public function __construct(?Settings $settings = null)
    {
        $this->settings = $settings ?? Settings::defaults();
    }

    public function run(
        int $userCount = 50,
        int $librarySize = 2000,
        int|string $seed = 'sim-v1',
        float $temperature = 0.35,
        float $flipRate = 0.05,
        float $skipRate = 0.05,
        bool $comparePolicies = false,
        ?AcquisitionStrategy $acquisition = null,
        bool $focusUnclearCore = true,
        bool $refitPerRound = true,
        bool $measureOracle = false,
    ): SimulationReport {
        $space = SyntheticTaxonomy::create();
        $library = SyntheticLibraryGenerator::generate($space, $librarySize, "{$seed}-lib", $this->settings);

        $qualityScores = [];
        foreach ($library as $item) {
            $qualityScores[$item->id()] = $item->quality;
        }

        // Precompute library embedding clusters once (SPEC 8.5.2)
        $clusterRng = Math::deterministicRandomizer("{$seed}-clusters");
        $clustering = Clusterer::cluster(
            $library,
            $this->settings->exploreClusterCount,
            $clusterRng,
            $this->settings->exploreClusterMaxIterations,
        );
        $clusterAssignments = $clustering['assignments'];

        $users = $this->buildUsers($space, $library, $userCount, $seed, $temperature, $flipRate, $skipRate);
        $defaultPolicy = SelectionPolicy::fromSettings($this->settings);
        $acq = $acquisition ?? new CoreInformationGainAcquisition($space);

        $mainRun = $this->simulatePolicy(
            $users,
            $library,
            $qualityScores,
            $clusterAssignments,
            $space,
            $defaultPolicy,
            $acq,
            $focusUnclearCore,
            $refitPerRound,
            $seed,
        );

        $policyComparison = [];
        if ($comparePolicies) {
            $defaultLabel = sprintf(
                'active_learning (%.0f/%.0f/%.0f)',
                $this->settings->learnShare * 100.0,
                $this->settings->confirmShare * 100.0,
                $this->settings->exploreShare * 100.0,
            );

            $policies = [
                $defaultLabel => $defaultPolicy,
                'pure_uncertainty (100/0/0)' => new SelectionPolicy($this->settings->roundSize, 1.0, 0.0, 0.0),
                'greedy_confirm (0/100/0)' => new SelectionPolicy($this->settings->roundSize, 0.0, 1.0, 0.0),
                'random' => SelectionPolicy::randomOnly($this->settings->roundSize),
            ];

            foreach ($policies as $label => $policy) {
                $res = $label === $defaultLabel
                    ? $mainRun
                    : $this->simulatePolicy(
                        $users,
                        $library,
                        $qualityScores,
                        $clusterAssignments,
                        $space,
                        $policy,
                        $acq,
                        $focusUnclearCore,
                        $refitPerRound,
                        $seed,
                        randomBaseline: $label === 'random',
                    );

                $swipesList = array_map(static fn (array $r): int => $r['swipes'], $res['userResults']);
                $precList = array_map(static fn (array $r): float => $r['top5_precision'], $res['userResults']);
                $convCount = count(array_filter($res['userResults'], static fn (array $r): bool => $r['converged']));

                $policyComparison[$label] = [
                    'policy' => $label,
                    'median_swipes' => self::quantile($swipesList, 0.50),
                    'mean_swipes' => array_sum($swipesList) / max(1, count($swipesList)),
                    'convergence_rate' => $convCount / max(1, count($res['userResults'])),
                    'mean_top5_precision' => array_sum($precList) / max(1, count($precList)),
                ];
            }
        }

        $oracleZeroNoiseTop5 = null;
        if ($measureOracle) {
            $zeroNoiseUsers = $this->buildUsers($space, $library, $userCount, $seed, $temperature, 0.0, 0.0);
            $oracleRun = $this->simulatePolicy(
                $zeroNoiseUsers,
                $library,
                $qualityScores,
                $clusterAssignments,
                $space,
                $defaultPolicy,
                $acq,
                $focusUnclearCore,
                $refitPerRound,
                $seed,
            );
            $oraclePrecs = array_map(static fn (array $r): float => $r['top5_precision'], $oracleRun['userResults']);
            $oracleZeroNoiseTop5 = array_sum($oraclePrecs) / max(1, count($oraclePrecs));
        }

        $swipesList = array_map(static fn (array $r): int => $r['swipes'], $mainRun['userResults']);
        $precList = array_map(static fn (array $r): float => $r['top5_precision'], $mainRun['userResults']);
        $accList = array_map(static fn (array $r): float => $r['rolling_accuracy'], $mainRun['userResults']);
        $convCount = count(array_filter($mainRun['userResults'], static fn (array $r): bool => $r['converged']));

        return new SimulationReport(
            userCount: count($users),
            librarySize: count($library),
            medianSwipes: self::quantile($swipesList, 0.50),
            p25Swipes: self::quantile($swipesList, 0.25),
            p75Swipes: self::quantile($swipesList, 0.75),
            meanSwipes: array_sum($swipesList) / max(1, count($swipesList)),
            convergenceRate: $convCount / max(1, count($mainRun['userResults'])),
            meanTop5Precision: array_sum($precList) / max(1, count($precList)),
            medianTop5Precision: self::quantile($precList, 0.50),
            meanRollingAccuracy: array_sum($accList) / max(1, count($accList)),
            userResults: $mainRun['userResults'],
            meterCalibration: $mainRun['meterCalibration'],
            policyComparison: $policyComparison,
            oracleConfirmExploreAccuracy: $mainRun['oracleConfirmExploreAccuracy'],
            oracleZeroNoiseTop5Precision: $oracleZeroNoiseTop5,
        );
    }

    /**
     * @param  list<SyntheticUser>  $users
     * @param  list<SyntheticItem>  $library
     * @param  array<string, float>  $qualityScores
     * @param  array<string, int>  $clusterAssignments
     * @return array{
     *     userResults: list<array{name: string, converged: bool, capped: bool, stop_reason: string, swipes: int, top5_precision: float, rolling_accuracy: float, core_settled_share: float, indifferent_core_count: int}>,
     *     meterCalibration: array<string, array{bucket: string, count: int, mean_meter: float, mean_accuracy: float, mean_settled: float, mean_top5_precision: float}>,
     *     oracleConfirmExploreAccuracy: float
     * }
     */
    private function simulatePolicy(
        array $users,
        array $library,
        array $qualityScores,
        array $clusterAssignments,
        FeatureSpace $space,
        SelectionPolicy $policy,
        AcquisitionStrategy $acquisition,
        bool $focusUnclearCore,
        bool $refitPerRound,
        int|string $seed,
        bool $randomBaseline = false,
    ): array {
        $model = new PreferenceModel($this->settings);
        $coldStart = new ColdStart($this->settings);
        $selector = new Selector($this->settings, $acquisition, $space);
        $convergence = new Convergence($this->settings);
        $engine = new EvidenceEngine($this->settings);

        $userResults = [];
        $calibrationBuckets = [
            '0-25%' => ['count' => 0, 'meter' => 0.0, 'acc' => 0.0, 'settled' => 0.0, 'prec' => 0.0],
            '25-50%' => ['count' => 0, 'meter' => 0.0, 'acc' => 0.0, 'settled' => 0.0, 'prec' => 0.0],
            '50-75%' => ['count' => 0, 'meter' => 0.0, 'acc' => 0.0, 'settled' => 0.0, 'prec' => 0.0],
            '75-100%' => ['count' => 0, 'meter' => 0.0, 'acc' => 0.0, 'settled' => 0.0, 'prec' => 0.0],
        ];
        $oracleHits = 0;
        $oracleTotal = 0;

        foreach ($users as $uIdx => $user) {
            $rng = Math::deterministicRandomizer("{$seed}-user-{$uIdx}");
            $prior = Posterior::initial($space, $this->settings);
            $posterior = $prior;
            $observations = [];
            $history = [];
            $seen = [];
            $previousMeter = null;
            $roundNumber = 0;

            $initialItems = $randomBaseline
                ? $this->randomSample($library, $seen, $this->settings->coldStartSize, $rng)
                : $coldStart->firstRound($library, $space, null, $rng, 'visual_style', $qualityScores);

            $queue = array_map(
                static fn (Item $it): SelectedItem => new SelectedItem($it, SelectionRole::Explore, 0.0),
                $initialItems,
            );
            // Tag cold start with null role so Round 1+ Confirm/Explore rolling accuracy excludes Round 0 prior guesses
            $isColdStartQueue = true;

            $report = $convergence->assess($posterior, $space, $history, $previousMeter);
            $poolExhausted = false;

            while (! $report->shouldConclude()) {
                if ($queue === []) {
                    if ($refitPerRound && $observations !== []) {
                        $outcome = $engine->apply($prior, $posterior, $space, $observations, $history, $previousMeter, refit: true);
                        $posterior = $outcome->posterior;
                        $report = $outcome->report;
                        $previousMeter = $report->meter;
                        if ($report->shouldConclude()) {
                            break;
                        }
                    }

                    $roundNumber++;
                    $isColdStartQueue = false;
                    $roundPolicy = $focusUnclearCore
                        ? $policy->withFocus($report->unclearCoreAttributes())
                        : $policy;

                    /** @var list<Item> $seen */
                    $queue = $randomBaseline
                        ? array_map(
                            static fn (SyntheticItem $it): SelectedItem => new SelectedItem($it, SelectionRole::Explore, 0.0),
                            $this->randomSample($library, $seen, $policy->roundSize, $rng),
                        )
                        : $selector->nextRoundDetailed($posterior, $library, $seen, $roundPolicy, $rng, $clusterAssignments);

                    if ($queue === []) {
                        $poolExhausted = true;

                        break;
                    }
                }

                $entry = array_shift($queue);
                $item = $entry->item;
                $seen[] = $item;

                $pred = $model->predict($posterior, $item->features());
                $verdict = $user->swipe($item, $rng);
                $posterior = $model->update($posterior, $item->features(), $verdict);
                $recordRole = $isColdStartQueue ? null : $entry->role;
                $observations[] = new SwipeObservation($item->features(), $verdict, role: $recordRole, round: $roundNumber, predictedProbability: $pred->probability, sequence: count($history));
                $history[] = new SwipeRecord($verdict, $pred->probability, $roundNumber, $recordRole, $item->features());

                if (! $verdict->isSkip() && ($recordRole === SelectionRole::Confirm || $recordRole === SelectionRole::Explore)) {
                    $oracleP = Math::sigmoid($item->features()->dot($user->trueWeights) / max(0.05, $user->temperature));
                    if (($oracleP >= 0.5) === $verdict->isPositive()) {
                        $oracleHits++;
                    }
                    $oracleTotal++;
                }

                $report = $convergence->assess($posterior, $space, $history, $previousMeter);
                $previousMeter = $report->meter;

                if (count($history) % 5 === 0 || $report->shouldConclude()) {
                    $prec = self::topKPrecision($user, $posterior, $space, 5);
                    $bucketKey = match (true) {
                        $report->meter < 0.25 => '0-25%',
                        $report->meter < 0.50 => '25-50%',
                        $report->meter < 0.75 => '50-75%',
                        default => '75-100%',
                    };
                    $calibrationBuckets[$bucketKey]['count']++;
                    $calibrationBuckets[$bucketKey]['meter'] += $report->meter;
                    $calibrationBuckets[$bucketKey]['acc'] += $report->rollingAccuracy;
                    $calibrationBuckets[$bucketKey]['settled'] += $report->coreSettledShare;
                    $calibrationBuckets[$bucketKey]['prec'] += $prec;
                }
            }

            // Final assessment through the same engine the app uses: refit
            // first, then derive the real stop reason from the refitted
            // posterior (never label every non-converged user "capped").
            $outcome = $engine->finalAssess(
                $prior,
                $posterior,
                $space,
                $refitPerRound ? $observations : [],
                $history,
                $previousMeter,
                trigger: $poolExhausted ? StopReason::PoolExhausted : null,
            );
            $posterior = $outcome->posterior;
            $report = $outcome->report;
            $stopReason = $outcome->stopReason ?? StopReason::Manual;

            $indiffCount = count(array_filter(
                $report->attributes,
                static fn ($a): bool => $a->core && $a->indifferent,
            ));

            $userResults[] = [
                'name' => $user->name,
                'converged' => $stopReason === StopReason::Converged,
                'capped' => $stopReason === StopReason::Cap,
                'stop_reason' => $stopReason->value,
                'swipes' => $report->totalSwipes,
                'top5_precision' => self::topKPrecision($user, $posterior, $space, 5),
                'rolling_accuracy' => $report->rollingAccuracy,
                'core_settled_share' => $report->coreSettledShare,
                'indifferent_core_count' => $indiffCount,
            ];
        }

        $meterCalibration = [];
        foreach ($calibrationBuckets as $label => $b) {
            $c = max(1, $b['count']);
            $meterCalibration[$label] = [
                'bucket' => $label,
                'count' => $b['count'],
                'mean_meter' => $b['count'] > 0 ? $b['meter'] / $c : 0.0,
                'mean_accuracy' => $b['count'] > 0 ? $b['acc'] / $c : 0.0,
                'mean_settled' => $b['count'] > 0 ? $b['settled'] / $c : 0.0,
                'mean_top5_precision' => $b['count'] > 0 ? $b['prec'] / $c : 0.0,
            ];
        }

        return [
            'userResults' => $userResults,
            'meterCalibration' => $meterCalibration,
            'oracleConfirmExploreAccuracy' => $oracleTotal > 0 ? $oracleHits / $oracleTotal : 0.0,
        ];
    }

    /**
     * @param  list<SyntheticItem>  $library
     * @return list<SyntheticUser>
     */
    private function buildUsers(
        FeatureSpace $space,
        array $library,
        int $userCount,
        int|string $seed,
        float $temperature,
        float $flipRate,
        float $skipRate,
    ): array {
        $named = SyntheticUser::namedPersonas($space, $library, $temperature, $flipRate, $skipRate);
        $users = array_slice($named, 0, $userCount);

        for ($i = count($users); $i < $userCount; $i++) {
            $users[] = SyntheticUser::random(
                sprintf('random_user_%02d', $i + 1),
                $space,
                "{$seed}-rand-{$i}",
                $library,
                $temperature,
                $flipRate,
                $skipRate,
            );
        }

        return $users;
    }

    /**
     * @param  list<SyntheticItem>  $library
     * @param  list<Item>  $seen
     * @return list<SyntheticItem>
     */
    private function randomSample(array $library, array $seen, int $count, Randomizer $rng): array
    {
        $seenIds = [];
        foreach ($seen as $item) {
            $seenIds[$item->id()] = true;
        }

        $unseen = array_values(array_filter(
            $library,
            static fn (SyntheticItem $item): bool => ! isset($seenIds[$item->id()]),
        ));

        /** @var list<SyntheticItem> $shuffled */
        $shuffled = $rng->shuffleArray($unseen);

        return array_slice($shuffled, 0, $count);
    }

    private static function topKPrecision(SyntheticUser $user, Posterior $posterior, FeatureSpace $space, int $k): float
    {
        $trueTop = $user->topLikedFeatures($space, $k);
        if ($trueTop === []) {
            return 1.0;
        }

        $scored = [];
        foreach ($space->features() as $feature) {
            if ($feature->isBias) {
                continue;
            }
            $scored[] = [
                'name' => $feature->name,
                'mean' => $posterior->means[$feature->index],
            ];
        }

        usort($scored, static fn (array $a, array $b): int => $b['mean'] <=> $a['mean']);
        $predTop = array_map(
            static fn (array $entry): string => $entry['name'],
            array_slice($scored, 0, $k),
        );

        $hits = count(array_intersect($trueTop, $predTop));

        return $hits / count($trueTop);
    }

    /**
     * @param  list<int|float>  $values
     */
    private static function quantile(array $values, float $q): float
    {
        if ($values === []) {
            return 0.0;
        }

        $sorted = array_map(static fn (int|float $v): float => (float) $v, $values);
        sort($sorted);
        $pos = $q * (count($sorted) - 1);
        $low = (int) floor($pos);
        $high = (int) ceil($pos);
        $frac = $pos - $low;

        return $sorted[$low] * (1.0 - $frac) + $sorted[$high] * $frac;
    }
}
