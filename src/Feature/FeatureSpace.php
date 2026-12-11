<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Feature;

use InvalidArgumentException;
use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Support\Math;

/**
 * Defines model features, attribute definitions, core flags, groups, and encoding rules.
 */
final class FeatureSpace
{
    public const string BIAS_FEATURE = '_bias';

    /** @var list<AttributeDefinition> */
    private array $attributes = [];

    /** @var array<string, AttributeDefinition> */
    private array $attributesByKey = [];

    /** @var list<FeatureDefinition> */
    private array $features = [];

    /** @var array<string, int> */
    private array $featureIndexByName = [];

    /** @var array<string, list<int>> */
    private array $featureIndicesByAttribute = [];

    /** @var array<string, list<int>> */
    private array $featureIndicesByGroup = [];

    private string $hash;

    /**
     * @param  list<AttributeDefinition>  $attributes
     */
    public function __construct(array $attributes, bool $includeBias = true)
    {
        $index = 0;

        foreach ($attributes as $attr) {
            if (isset($this->attributesByKey[$attr->key])) {
                throw new InvalidArgumentException("Duplicate attribute key '{$attr->key}'.");
            }

            $this->attributes[] = $attr;
            $this->attributesByKey[$attr->key] = $attr;

            if (! $attr->inModel) {
                continue;
            }

            if ($attr->kind === FeatureKind::Choice) {
                foreach ($attr->options as $option) {
                    $name = self::choiceFeatureName($attr->key, $option);
                    $this->registerFeature(new FeatureDefinition(
                        index: $index,
                        name: $name,
                        attributeKey: $attr->key,
                        group: $attr->group,
                        kind: $attr->kind,
                        option: $option,
                        core: $attr->core,
                        isBias: false,
                    ));
                    $index++;
                }
            } else {
                $this->registerFeature(new FeatureDefinition(
                    index: $index,
                    name: $attr->key,
                    attributeKey: $attr->key,
                    group: $attr->group,
                    kind: $attr->kind,
                    option: null,
                    core: $attr->core,
                    isBias: false,
                ));
                $index++;
            }
        }

        if ($includeBias) {
            $this->registerFeature(new FeatureDefinition(
                index: $index,
                name: self::BIAS_FEATURE,
                attributeKey: self::BIAS_FEATURE,
                group: 'bias',
                kind: null,
                option: null,
                core: false,
                isBias: true,
            ));
        }

        if ($this->features === []) {
            throw new InvalidArgumentException('FeatureSpace must contain at least one model feature.');
        }

        $this->hash = $this->computeHash();
    }

    public static function choiceFeatureName(string $attributeKey, string $option): string
    {
        return "{$attributeKey}:{$option}";
    }

    /**
     * @return list<AttributeDefinition>
     */
    public function attributes(): array
    {
        return $this->attributes;
    }

    /**
     * @return list<AttributeDefinition>
     */
    public function modelAttributes(): array
    {
        return array_values(array_filter(
            $this->attributes,
            static fn (AttributeDefinition $a): bool => $a->inModel,
        ));
    }

    /**
     * @return list<AttributeDefinition>
     */
    public function coreAttributes(): array
    {
        return array_values(array_filter(
            $this->attributes,
            static fn (AttributeDefinition $a): bool => $a->inModel && $a->core,
        ));
    }

    public function attribute(string $key): ?AttributeDefinition
    {
        return $this->attributesByKey[$key] ?? null;
    }

    /**
     * @return list<FeatureDefinition>
     */
    public function features(): array
    {
        return $this->features;
    }

    /**
     * @return list<string>
     */
    public function featureNames(): array
    {
        return array_map(
            static fn (FeatureDefinition $f): string => $f->name,
            $this->features,
        );
    }

    public function dimension(): int
    {
        return count($this->features);
    }

    public function indexOf(string $featureName): ?int
    {
        return $this->featureIndexByName[$featureName] ?? null;
    }

    /**
     * @return list<int>
     */
    public function attributeIndices(string $attributeKey): array
    {
        return $this->featureIndicesByAttribute[$attributeKey] ?? [];
    }

    /**
     * @return list<int>
     */
    public function groupIndices(string $group): array
    {
        return $this->featureIndicesByGroup[$group] ?? [];
    }

    /**
     * Resolve attribute keys, category groups, or explicit feature names to unique feature indices.
     *
     * @param  list<string>  $targets
     * @return list<int>
     */
    public function focusMask(array $targets): array
    {
        $indices = [];

        foreach ($targets as $target) {
            if (isset($this->featureIndicesByAttribute[$target])) {
                foreach ($this->featureIndicesByAttribute[$target] as $idx) {
                    $indices[$idx] = true;
                }
            }

            if (isset($this->featureIndicesByGroup[$target])) {
                foreach ($this->featureIndicesByGroup[$target] as $idx) {
                    $indices[$idx] = true;
                }
            }

            if (isset($this->featureIndexByName[$target])) {
                $indices[$this->featureIndexByName[$target]] = true;
            }
        }

        $result = array_keys($indices);
        sort($result);

        return $result;
    }

    public function hash(): string
    {
        return $this->hash;
    }

    /**
     * Encode raw attribute values into a normalized FeatureVector per SPEC 8.2.
     *
     * @param  array<string, mixed>  $rawValues
     */
    public function encode(array $rawValues, ?Settings $settings = null): FeatureVector
    {
        $settings ??= Settings::defaults();
        $values = array_fill(0, count($this->features), 0.0);

        foreach ($this->features as $feature) {
            if ($feature->isBias) {
                $values[$feature->index] = 1.0;

                continue;
            }

            $attr = $this->attributesByKey[$feature->attributeKey];
            $raw = $rawValues[$attr->key] ?? null;

            if ($raw === null) {
                continue;
            }

            $values[$feature->index] = match ($attr->kind) {
                FeatureKind::Choice => $this->encodeChoiceOption($raw, (string) $feature->option),
                FeatureKind::Score => $this->encodeScore($raw, $attr),
                FeatureKind::Tag => $this->encodeTag($raw),
                FeatureKind::Measured => $this->encodeMeasured($raw, $attr, $settings),
            };
        }

        return new FeatureVector(array_values($values), $this->featureNames(), $this->hash);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $biasIncluded = isset($this->featureIndexByName[self::BIAS_FEATURE]);

        return [
            'includeBias' => $biasIncluded,
            'hash' => $this->hash,
            'attributes' => array_map(
                static fn (AttributeDefinition $a): array => $a->toArray(),
                $this->attributes,
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $attributes = [];
        $rawAttributes = $data['attributes'] ?? [];

        if (is_array($rawAttributes)) {
            foreach ($rawAttributes as $rawAttr) {
                if (is_array($rawAttr)) {
                    /** @var array<string, mixed> $rawAttr */
                    $attributes[] = AttributeDefinition::fromArray($rawAttr);
                }
            }
        }

        return new self($attributes, (bool) ($data['includeBias'] ?? true));
    }

    private function registerFeature(FeatureDefinition $feature): void
    {
        $this->features[] = $feature;
        $this->featureIndexByName[$feature->name] = $feature->index;

        if (! $feature->isBias) {
            $this->featureIndicesByAttribute[$feature->attributeKey][] = $feature->index;
            $this->featureIndicesByGroup[$feature->group][] = $feature->index;
        }
    }

    private function encodeChoiceOption(mixed $raw, string $option): float
    {
        if (is_string($raw)) {
            return $raw === $option ? 1.0 : 0.0;
        }

        if (is_array($raw)) {
            $val = $raw[$option] ?? 0.0;

            return is_int($val) || is_float($val) ? Math::clamp((float) $val, 0.0, 1.0) : 0.0;
        }

        return 0.0;
    }

    private function encodeScore(mixed $raw, AttributeDefinition $attr): float
    {
        $expected = null;

        if (is_int($raw) || is_float($raw)) {
            $expected = (float) $raw;
        } elseif (is_array($raw)) {
            $weightedSum = 0.0;
            $totalProb = 0.0;

            foreach ($raw as $level => $prob) {
                if (is_numeric($level) && (is_int($prob) || is_float($prob))) {
                    $p = max(0.0, (float) $prob);
                    $weightedSum += ((float) $level) * $p;
                    $totalProb += $p;
                }
            }

            if ($totalProb > 0.0) {
                $expected = $weightedSum / $totalProb;
            }
        }

        if ($expected === null) {
            return 0.0;
        }

        $span = $attr->scaleMax - $attr->scaleMin;
        $normalized = (2.0 * ($expected - $attr->scaleMin) / $span) - 1.0;

        return Math::clamp($normalized, -1.0, 1.0);
    }

    private function encodeTag(mixed $raw): float
    {
        if (is_bool($raw)) {
            return $raw ? 0.5 : -0.5;
        }

        if (is_int($raw) || is_float($raw)) {
            return Math::clamp((float) $raw, 0.0, 1.0) - 0.5;
        }

        return 0.0;
    }

    private function encodeMeasured(mixed $raw, AttributeDefinition $attr, Settings $settings): float
    {
        if (! is_int($raw) && ! is_float($raw)) {
            return 0.0;
        }

        $z = ((float) $raw - $attr->mean) / $attr->std;

        return Math::clamp($z, -$settings->measuredClip, $settings->measuredClip) * $settings->measuredScale;
    }

    private function computeHash(): string
    {
        $payload = array_map(
            static fn (FeatureDefinition $f): array => [
                'name' => $f->name,
                'kind' => $f->kind?->value,
                'group' => $f->group,
                'core' => $f->core,
                'bias' => $f->isBias,
            ],
            $this->features,
        );

        return hash('sha256', (string) json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
