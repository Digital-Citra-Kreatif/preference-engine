<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Feature;

use InvalidArgumentException;

/**
 * Definition of one attribute in a generic feature space.
 */
final readonly class AttributeDefinition
{
    /**
     * @param  list<string>  $options
     */
    public function __construct(
        public string $key,
        public FeatureKind $kind,
        public string $group,
        public bool $core = false,
        public array $options = [],
        public float $scaleMin = 1.0,
        public float $scaleMax = 5.0,
        public float $mean = 0.0,
        public float $std = 1.0,
        public bool $inModel = true,
    ) {
        if ($this->key === '') {
            throw new InvalidArgumentException('Attribute key cannot be empty.');
        }

        if ($this->group === '') {
            throw new InvalidArgumentException('Attribute group cannot be empty.');
        }

        if ($this->kind === FeatureKind::Choice && $this->options === []) {
            throw new InvalidArgumentException("Choice attribute '{$this->key}' must define at least one option.");
        }

        if ($this->kind === FeatureKind::Score && $this->scaleMax <= $this->scaleMin) {
            throw new InvalidArgumentException("Score attribute '{$this->key}' scaleMax must exceed scaleMin.");
        }

        if ($this->kind === FeatureKind::Measured && $this->std <= 0.0) {
            throw new InvalidArgumentException("Measured attribute '{$this->key}' std must be positive.");
        }
    }

    /**
     * @param  list<string>  $options
     */
    public static function choice(string $key, string $group, array $options, bool $core = false, bool $inModel = true): self
    {
        return new self(
            key: $key,
            kind: FeatureKind::Choice,
            group: $group,
            core: $core,
            options: array_values($options),
            inModel: $inModel,
        );
    }

    public static function score(
        string $key,
        string $group,
        bool $core = false,
        float $scaleMin = 1.0,
        float $scaleMax = 5.0,
        bool $inModel = true,
    ): self {
        return new self(
            key: $key,
            kind: FeatureKind::Score,
            group: $group,
            core: $core,
            scaleMin: $scaleMin,
            scaleMax: $scaleMax,
            inModel: $inModel,
        );
    }

    public static function tag(string $key, string $group, bool $core = false, bool $inModel = true): self
    {
        return new self(
            key: $key,
            kind: FeatureKind::Tag,
            group: $group,
            core: $core,
            inModel: $inModel,
        );
    }

    public static function measured(
        string $key,
        string $group,
        float $mean = 0.0,
        float $std = 1.0,
        bool $core = false,
        bool $inModel = true,
    ): self {
        return new self(
            key: $key,
            kind: FeatureKind::Measured,
            group: $group,
            core: $core,
            mean: $mean,
            std: $std,
            inModel: $inModel,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'kind' => $this->kind->value,
            'group' => $this->group,
            'core' => $this->core,
            'options' => $this->options,
            'scaleMin' => $this->scaleMin,
            'scaleMax' => $this->scaleMax,
            'mean' => $this->mean,
            'std' => $this->std,
            'inModel' => $this->inModel,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $options = [];
        if (isset($data['options']) && is_array($data['options'])) {
            foreach ($data['options'] as $opt) {
                $options[] = is_scalar($opt) ? (string) $opt : '';
            }
        }

        $key = isset($data['key']) && is_string($data['key']) ? $data['key'] : '';
        $kindStr = isset($data['kind']) && is_string($data['kind']) ? $data['kind'] : '';
        $group = isset($data['group']) && is_string($data['group']) ? $data['group'] : '';
        $scaleMin = isset($data['scaleMin']) && (is_int($data['scaleMin']) || is_float($data['scaleMin'])) ? (float) $data['scaleMin'] : 1.0;
        $scaleMax = isset($data['scaleMax']) && (is_int($data['scaleMax']) || is_float($data['scaleMax'])) ? (float) $data['scaleMax'] : 5.0;
        $mean = isset($data['mean']) && (is_int($data['mean']) || is_float($data['mean'])) ? (float) $data['mean'] : 0.0;
        $std = isset($data['std']) && (is_int($data['std']) || is_float($data['std'])) ? (float) $data['std'] : 1.0;

        return new self(
            key: $key,
            kind: FeatureKind::from($kindStr),
            group: $group,
            core: (bool) ($data['core'] ?? false),
            options: $options,
            scaleMin: $scaleMin,
            scaleMax: $scaleMax,
            mean: $mean,
            std: $std,
            inModel: (bool) ($data['inModel'] ?? true),
        );
    }
}
