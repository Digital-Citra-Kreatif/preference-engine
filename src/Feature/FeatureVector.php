<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Feature;

use InvalidArgumentException;

/**
 * Immutable numeric feature vector aligned to a FeatureSpace.
 */
final readonly class FeatureVector
{
    /**
     * @param  list<float>  $values
     * @param  list<string>  $names
     */
    public function __construct(
        private array $values,
        private array $names,
        public string $featureSpaceHash,
    ) {
        if ($this->values === [] || count($this->values) !== count($this->names)) {
            throw new InvalidArgumentException('FeatureVector values and names must be non-empty and equal length.');
        }
    }

    /**
     * @param  array<string, float|int>  $byName
     */
    public static function fromNamed(FeatureSpace $space, array $byName): self
    {
        $values = [];
        $names = [];

        foreach ($space->features() as $feature) {
            $names[] = $feature->name;

            if ($feature->isBias) {
                $values[] = (float) ($byName[$feature->name] ?? 1.0);
            } else {
                $values[] = (float) ($byName[$feature->name] ?? 0.0);
            }
        }

        return new self($values, $names, $space->hash());
    }

    /**
     * @return list<float>
     */
    public function values(): array
    {
        return $this->values;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return $this->names;
    }

    public function dimension(): int
    {
        return count($this->values);
    }

    public function get(string $name): float
    {
        $index = array_search($name, $this->names, true);

        if ($index === false) {
            throw new InvalidArgumentException("Unknown feature '{$name}'.");
        }

        return $this->values[$index];
    }

    /**
     * @param  list<float>  $weights
     */
    public function dot(array $weights): float
    {
        if (count($weights) !== count($this->values)) {
            throw new InvalidArgumentException('Vector dimension mismatch.');
        }

        $sum = 0.0;

        foreach ($this->values as $i => $x) {
            $sum += $x * $weights[$i];
        }

        return $sum;
    }

    /**
     * Return a copy keeping only indices present in $allowedIndices (setting others to 0.0).
     *
     * @param  list<int>  $allowedIndices
     */
    public function masked(array $allowedIndices): self
    {
        $allowed = array_flip($allowedIndices);
        $masked = [];

        foreach ($this->values as $i => $value) {
            $masked[] = isset($allowed[$i]) ? $value : 0.0;
        }

        return new self($masked, $this->names, $this->featureSpaceHash);
    }

    /**
     * @return array<string, float>
     */
    public function toNamedArray(): array
    {
        $result = [];

        foreach ($this->names as $i => $name) {
            $result[$name] = $this->values[$i];
        }

        return $result;
    }
}
