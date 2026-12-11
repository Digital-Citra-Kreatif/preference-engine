<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Model;

use InvalidArgumentException;
use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;

/**
 * Diagonal Gaussian belief over preference weights, serializable to array/JSON.
 */
final readonly class Posterior
{
    /** @var array<string, int> */
    private array $indexByName;

    /**
     * @param  list<float>  $means
     * @param  list<float>  $variances
     * @param  list<string>  $featureNames
     */
    public function __construct(
        public array $means,
        public array $variances,
        public array $featureNames,
        public string $featureSpaceHash,
    ) {
        $dim = count($this->means);

        if ($dim === 0 || $dim !== count($this->variances) || $dim !== count($this->featureNames)) {
            throw new InvalidArgumentException('Posterior means, variances, and featureNames must be non-empty and equal length.');
        }

        $map = [];

        foreach ($this->featureNames as $i => $name) {
            if ($this->variances[$i] <= 0.0) {
                throw new InvalidArgumentException("Posterior variance at '{$name}' must be positive.");
            }
            $map[$name] = $i;
        }

        $this->indexByName = $map;
    }

    public static function initial(FeatureSpace $space, ?Settings $settings = null): self
    {
        $settings ??= Settings::defaults();
        $means = [];
        $variances = [];
        $names = [];

        $nonCoreVar = $settings->nonCorePriorVariance ?? $settings->priorVariance;

        foreach ($space->features() as $feature) {
            $names[] = $feature->name;
            $means[] = 0.0;
            $variances[] = match (true) {
                $feature->isBias => $settings->biasPriorVariance,
                $feature->core => $settings->priorVariance,
                default => $nonCoreVar,
            };
        }

        return new self($means, $variances, $names, $space->hash());
    }

    /**
     * Inherit a previous project's effective posterior with variance floored so new swipes can move it.
     */
    public function inherit(?Settings $settings = null): self
    {
        $settings ??= Settings::defaults();
        $variances = array_map(
            static fn (float $v): float => max($v, $settings->inheritVarianceFloor),
            $this->variances,
        );

        return new self($this->means, $variances, $this->featureNames, $this->featureSpaceHash);
    }

    /**
     * Align this posterior to a modified FeatureSpace (new features start at prior).
     */
    public function alignTo(FeatureSpace $space, ?Settings $settings = null): self
    {
        if ($this->featureSpaceHash === $space->hash()) {
            return $this;
        }

        $settings ??= Settings::defaults();
        $means = [];
        $variances = [];
        $names = [];

        foreach ($space->features() as $feature) {
            $names[] = $feature->name;
            $idx = $this->indexByName[$feature->name] ?? null;

            if ($idx !== null) {
                $means[] = $this->means[$idx];
                $variances[] = $this->variances[$idx];
            } else {
                $means[] = 0.0;
                $variances[] = $feature->isBias
                    ? $settings->biasPriorVariance
                    : $settings->priorVariance;
            }
        }

        return new self($means, $variances, $names, $space->hash());
    }

    public function dimension(): int
    {
        return count($this->means);
    }

    public function meanOf(string $featureName): float
    {
        $idx = $this->indexByName[$featureName] ?? null;

        if ($idx === null) {
            throw new InvalidArgumentException("Unknown feature '{$featureName}'.");
        }

        return $this->means[$idx];
    }

    public function varianceOf(string $featureName): float
    {
        $idx = $this->indexByName[$featureName] ?? null;

        if ($idx === null) {
            throw new InvalidArgumentException("Unknown feature '{$featureName}'.");
        }

        return $this->variances[$idx];
    }

    public function stdOf(string $featureName): float
    {
        return sqrt($this->varianceOf($featureName));
    }

    public function indexOf(string $featureName): ?int
    {
        return $this->indexByName[$featureName] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'feature_space_hash' => $this->featureSpaceHash,
            'feature_names' => $this->featureNames,
            'means' => $this->means,
            'variances' => $this->variances,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $hash = $data['feature_space_hash'] ?? null;
        $names = $data['feature_names'] ?? null;
        $means = $data['means'] ?? null;
        $variances = $data['variances'] ?? null;

        if (! is_string($hash) || ! is_array($names) || ! is_array($means) || ! is_array($variances)) {
            throw new InvalidArgumentException('Invalid serialized posterior structure.');
        }

        $cleanNames = [];
        foreach ($names as $name) {
            if (! is_string($name)) {
                throw new InvalidArgumentException('Posterior feature names must be strings.');
            }
            $cleanNames[] = $name;
        }

        $cleanMeans = [];
        foreach ($means as $mean) {
            if (! is_int($mean) && ! is_float($mean)) {
                throw new InvalidArgumentException('Posterior means must be numeric.');
            }
            $cleanMeans[] = (float) $mean;
        }

        $cleanVariances = [];
        foreach ($variances as $variance) {
            if (! is_int($variance) && ! is_float($variance)) {
                throw new InvalidArgumentException('Posterior variances must be numeric.');
            }
            $cleanVariances[] = (float) $variance;
        }

        return new self($cleanMeans, $cleanVariances, $cleanNames, $hash);
    }

    public function toJson(): string
    {
        return (string) json_encode($this->toArray(), JSON_THROW_ON_ERROR);
    }

    public static function fromJson(string $json): self
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            throw new InvalidArgumentException('Invalid posterior JSON.');
        }

        /** @var array<string, mixed> $decoded */
        return self::fromArray($decoded);
    }
}
