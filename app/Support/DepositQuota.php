<?php

namespace App\Support;

final class DepositQuota
{
    private const DEFAULT_LIMIT = 3;

    /** Hanya angka nol yang disengaja boleh menghapus batas. */
    public static function limit(mixed $value): int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if ($value === '0') {
            return 0;
        }
        if (! is_string($value) || ! ctype_digit($value)) {
            return self::DEFAULT_LIMIT;
        }

        $number = filter_var(ltrim($value, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $number === false ? self::DEFAULT_LIMIT : $number;
    }
}
