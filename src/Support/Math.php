<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Support;

use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * Pure numerical and deterministic RNG utilities.
 */
final class Math
{
    private const float INV_SQRT_2 = 0.7071067811865475;

    private const float SQRT_2 = 1.4142135623730951;

    private const float TWO_OVER_SQRT_PI = 1.1283791670955126;

    /**
     * 25-point Gauss-Hermite nodes t_k and normalized weights w_k / sqrt(pi)
     * for integrating E_{z ~ N(m, v)}[f(z)] = sum_k w_k * f(m + sqrt(2 * v) * t_k).
     *
     * @var list<array{0: float, 1: float}>
     */
    public const array GAUSS_HERMITE_25 = [
        [-6.1642724340524548, 1.5300389979986449e-17],
        [-5.4136363552800315, 7.1021030370040591e-14],
        [-4.7853203673522247, 3.7911500004771871e-11],
        [-4.2186094443865603, 5.7380238688993432e-09],
        [-3.6902828769983551, 3.5301525602455222e-07],
        [-3.1882949244251049, 1.0672194905202519e-05],
        [-2.7053202371730256, 0.0001777669069265272],
        [-2.2364201302672817, 0.0017578504052637952],
        [-1.7780011243371481, 0.010856755991462267],
        [-1.3272807020730837, 0.043379970167644971],
        [-0.88198275621382149, 0.11488092430395155],
        [-0.4401472986453086, 0.20485102565034013],
        [0.0, 0.24816935117648575],
        [0.44014729864530816, 0.2048510256503408],
        [0.88198275621382161, 0.11488092430395133],
        [1.3272807020730837, 0.04337997016764502],
        [1.7780011243371472, 0.010856755991462319],
        [2.2364201302672813, 0.0017578504052637894],
        [2.7053202371730256, 0.00017776690692652608],
        [3.1882949244251049, 1.0672194905202548e-05],
        [3.690282876998356, 3.5301525602454968e-07],
        [4.218609444386562, 5.7380238688993267e-09],
        [4.7853203673522238, 3.791150000477242e-11],
        [5.4136363552800377, 7.1021030370037574e-14],
        [6.1642724340524531, 1.5300389979986785e-17],
    ];

    public static function sigmoid(float $z): float
    {
        if ($z >= 0.0) {
            return 1.0 / (1.0 + exp(-$z));
        }

        $ez = exp($z);

        return $ez / (1.0 + $ez);
    }

    /**
     * Numerically stable log(1 + exp(z)).
     */
    public static function softplus(float $z): float
    {
        if ($z > 30.0) {
            return $z;
        }

        if ($z < -30.0) {
            return exp($z);
        }

        return log1p(exp($z));
    }

    /**
     * Standard normal CDF Phi(z) accurate to ~1e-14.
     */
    public static function normalCdf(float $z): float
    {
        return 0.5 * (1.0 + self::erf($z * self::INV_SQRT_2));
    }

    /**
     * Error function erf(x) computed via power series (small |x|)
     * and Lentz continued fraction for erfc(x) (large |x|).
     */
    public static function erf(float $x): float
    {
        if ($x === 0.0) {
            return 0.0;
        }

        $sign = $x < 0.0 ? -1.0 : 1.0;
        $ax = abs($x);

        if ($ax > 6.5) {
            return $sign;
        }

        if ($ax < 2.2) {
            $term = $ax;
            $sum = $term;
            $x2 = $ax * $ax;

            for ($k = 1; $k <= 60; $k++) {
                $term *= (2.0 * $x2) / (2 * $k + 1);
                $sum += $term;

                if (abs($term) <= 1e-16 * abs($sum)) {
                    break;
                }
            }

            return $sign * self::TWO_OVER_SQRT_PI * exp(-$x2) * $sum;
        }

        // Continued fraction for erfc(ax): e^{-ax^2} / sqrt(pi) * 1 / (ax + 0.5 / (ax + 1.0 / (ax + ...)))
        $tiny = 1e-30;
        $b = $ax + 0.5;
        $c = 1.0 / $tiny;
        $d = 1.0 / $b;
        $h = $d;

        for ($i = 1; $i <= 60; $i++) {
            $a = -$i * ($i - 0.5);
            $b += 2.0;
            $d = $a * $d + $b;
            if (abs($d) < $tiny) {
                $d = $tiny;
            }
            $c = $b + $a / $c;
            if (abs($c) < $tiny) {
                $c = $tiny;
            }
            $d = 1.0 / $d;
            $delta = $d * $c;
            $h *= $delta;

            if (abs($delta - 1.0) < 1e-15) {
                break;
            }
        }

        $erfc = exp(-$ax * $ax) * self::TWO_OVER_SQRT_PI * 0.5 * $h;

        return $sign * (1.0 - $erfc);
    }

    /**
     * Expected value and variance of sigmoid(z) when z ~ N(mean, variance).
     *
     * @return array{probability: float, variance: float}
     */
    public static function logisticNormalMoments(float $mean, float $variance): array
    {
        if ($variance <= 1e-12) {
            return [
                'probability' => self::sigmoid($mean),
                'variance' => 0.0,
            ];
        }

        $scale = sqrt(2.0 * $variance);
        $expected = 0.0;
        $secondMoment = 0.0;

        foreach (self::GAUSS_HERMITE_25 as [$node, $weight]) {
            $p = self::sigmoid($mean + $scale * $node);
            $expected += $weight * $p;
            $secondMoment += $weight * $p * $p;
        }

        $var = max(0.0, $secondMoment - $expected * $expected);

        return [
            'probability' => $expected,
            'variance' => $var,
        ];
    }

    /**
     * Posterior moments of z ~ N(mean, variance) updated with weighted logistic likelihood sigma(sign * z)^weight.
     *
     * @return array{mean: float, variance: float}
     */
    public static function logisticAdpMoments(float $mean, float $variance, float $sign, float $weight): array
    {
        $scale = sqrt(2.0 * $variance);
        $logProbs = [];
        $zs = [];
        $maxLog = -INF;

        foreach (self::GAUSS_HERMITE_25 as $idx => [$node, $qWeight]) {
            $z = $mean + $scale * $node;
            $zs[$idx] = $z;
            // log(sigma(sign * z)^weight) = -weight * softplus(-sign * z)
            $logLik = -$weight * self::softplus(-$sign * $z);
            $logP = log($qWeight) + $logLik;
            $logProbs[$idx] = $logP;

            if ($logP > $maxLog) {
                $maxLog = $logP;
            }
        }

        $weights = [];
        $sumW = 0.0;

        foreach ($logProbs as $idx => $logP) {
            $w = exp($logP - $maxLog);
            $weights[$idx] = $w;
            $sumW += $w;
        }

        if ($sumW <= 0.0) {
            return ['mean' => $mean, 'variance' => $variance];
        }

        $postMean = 0.0;

        foreach ($weights as $idx => $w) {
            $postMean += ($w / $sumW) * ($zs[$idx] ?? $mean);
        }

        $postVar = 0.0;

        foreach ($weights as $idx => $w) {
            $diff = ($zs[$idx] ?? $mean) - $postMean;
            $postVar += ($w / $sumW) * $diff * $diff;
        }

        return [
            'mean' => $postMean,
            'variance' => $postVar,
        ];
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    public static function cosineSimilarity(array $a, array $b): float
    {
        $count = count($a);

        if ($count === 0 || $count !== count($b)) {
            return 0.0;
        }

        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;

        for ($i = 0; $i < $count; $i++) {
            $av = $a[$i];
            $bv = $b[$i];
            $dot += $av * $bv;
            $normA += $av * $av;
            $normB += $bv * $bv;
        }

        $denom = sqrt($normA) * sqrt($normB);

        if ($denom <= 1e-12) {
            return 0.0;
        }

        return max(-1.0, min(1.0, $dot / $denom));
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    public static function cosineDistance(array $a, array $b): float
    {
        return 1.0 - self::cosineSimilarity($a, $b);
    }

    /**
     * @param  list<float>  $v
     * @return list<float>
     */
    public static function normalizeVector(array $v): array
    {
        $normSq = 0.0;

        foreach ($v as $x) {
            $normSq += $x * $x;
        }

        $norm = sqrt($normSq);

        if ($norm <= 1e-12) {
            return $v;
        }

        $result = [];

        foreach ($v as $x) {
            $result[] = $x / $norm;
        }

        return $result;
    }

    public static function clamp(float $value, float $min, float $max): float
    {
        return max($min, min($max, $value));
    }

    public static function deterministicRandomizer(int|string $seed): Randomizer
    {
        $bytes = hash('sha256', (string) $seed, true);

        return new Randomizer(new Xoshiro256StarStar($bytes));
    }

    public static function sqrt2(): float
    {
        return self::SQRT_2;
    }
}
