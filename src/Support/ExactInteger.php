<?php

namespace LedgerKit\Support;

use OverflowException;

/**
 * Turns database sums into PHP ints without silent loss. SUM over a bigint
 * column comes back as an arbitrary precision numeric string on both engines,
 * and PHP's own int arithmetic overflows into a float, so neither may be
 * trusted to stay exact on its own.
 *
 * @internal
 */
final class ExactInteger
{
    /**
     * @throws OverflowException
     */
    public static function fromSum(int|string|null $sum, string $what): int
    {
        if ($sum === null) {
            return 0;
        }

        if (is_int($sum)) {
            return $sum;
        }

        $value = filter_var($sum, FILTER_VALIDATE_INT);

        if ($value === false) {
            throw self::overflow($what, $sum);
        }

        return $value;
    }

    /**
     * @throws OverflowException
     */
    public static function add(int $a, int $b, string $what): int
    {
        $sum = $a + $b;

        // int + int only leaves the int type when it overflows.
        if (! is_int($sum)) {
            throw self::overflow($what, sprintf('%d + %d', $a, $b));
        }

        return $sum;
    }

    private static function overflow(string $what, string $value): OverflowException
    {
        return new OverflowException("The {$what} [{$value}] does not fit a signed 64 bit integer.");
    }
}
