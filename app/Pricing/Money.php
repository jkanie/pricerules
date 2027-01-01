<?php

namespace App\Pricing;

/**
 * Integer-cent arithmetic. Every rounding step rounds half up to the nearest
 * cent, and every amount here is 0 or more.
 *
 * A product such as $cents * $part * $bp can pass PHP_INT_MAX even when the
 * answer is small. PHP then makes it a float, and intdiv() throws a TypeError,
 * which the API answered with 500. mulDiv() works such products out exactly
 * without forming them.
 */
final class Money
{
    /** The most cents that 1 price, cost or rule amount may hold: $1,000,000,000.00. */
    public const MAX_CENTS = 100_000_000_000;

    /** $bp basis points (10,000 = 100%) of $cents, rounded half up. */
    public static function percentOf(int $cents, int $bp): int
    {
        return self::mulDiv($cents, $bp, 10000, 5000);
    }

    /** $bp basis points of the share $part / $whole of $cents, rounded half up. */
    public static function share(int $cents, int $part, int $whole, int $bp): int
    {
        return self::mulDiv($cents, $part * $bp, $whole * 10000, $whole * 5000);
    }

    /**
     * floor(($a * $b + $add) / $c) for $a, $b, $add of 0 or more and $c from 1
     * to 2^62, exact, with no product formed. The bits of $b are taken from the
     * top, keeping $a * (the bits so far) as $q * $c + $r with $r below $c, so
     * no step passes 2 * $c. The answer itself must fit in an int.
     */
    public static function mulDiv(int $a, int $b, int $c, int $add = 0): int
    {
        return self::mulDivRem($a, $b, $c, $add)[0];
    }

    /**
     * The quotient and the remainder of ($a * $b + $add) / $c, as mulDiv() works them out.
     *
     * @return array{int, int}
     */
    public static function mulDivRem(int $a, int $b, int $c, int $add = 0): array
    {
        $q = intdiv($add, $c);
        $r = $add % $c;
        $aq = intdiv($a, $c);
        $ar = $a % $c;
        // $a * $b = $b * $aq * $c + $b * $ar. The 1st part goes straight into the quotient.
        $q += $b * $aq;
        $hq = 0;
        $hr = 0;
        for ($bit = 62; $bit >= 0; $bit--) {
            $hq *= 2;
            $hr *= 2;
            if ($hr >= $c) {
                $hr -= $c;
                $hq++;
            }
            if (($b >> $bit) & 1) {
                $hr += $ar;
                if ($hr >= $c) {
                    $hr -= $c;
                    $hq++;
                }
            }
        }
        $q += $hq;
        $r += $hr;
        if ($r >= $c) {
            $r -= $c;
            $q++;
        }

        return [$q, $r];
    }

    /**
     * Splits $total across the keys of $weights in proportion to the weights.
     *
     * Each key first gets the whole cents of its share. The cents left over go
     * 1 each to the keys with the largest remainders, ties to the earlier key.
     * The parts always add up to $total exactly, unless every weight is 0.
     *
     * @param  array<int, int>  $weights
     * @return array<int, int>
     */
    public static function allocate(int $total, array $weights): array
    {
        $sum = array_sum($weights);
        if ($sum === 0) {
            return array_map(fn () => 0, $weights);
        }
        $out = [];
        $rest = [];
        $given = 0;
        foreach ($weights as $k => $w) {
            [$out[$k], $rest[$k]] = self::mulDivRem($total, $w, $sum);
            $given += $out[$k];
        }
        $keys = array_keys($weights);
        $order = array_keys($keys);
        usort($order, fn ($a, $b) => [$rest[$keys[$b]], $a] <=> [$rest[$keys[$a]], $b]);
        for ($n = 0; $n < $total - $given; $n++) {
            $out[$keys[$order[$n]]]++;
        }

        return $out;
    }

    public static function format(int $cents): string
    {
        return sprintf('$%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
