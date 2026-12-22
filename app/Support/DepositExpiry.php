<?php

namespace App\Support;

final class DepositExpiry
{
    public static function minutes(mixed $value): int
    {
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }

        return is_int($value) && $value >= 10 && $value <= 1440 ? $value : 60;
    }
}
