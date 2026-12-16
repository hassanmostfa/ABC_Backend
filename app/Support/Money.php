<?php

namespace App\Support;

class Money
{
    /**
     * Format a money amount with exactly 3 decimal digits (e.g. "26.000").
     */
    public static function format($value): string
    {
        return number_format((float) $value, 3, '.', '');
    }

    /**
     * Format a money amount with exactly 3 decimal digits, preserving null.
     */
    public static function formatOrNull($value): ?string
    {
        return $value === null ? null : self::format($value);
    }
}
