<?php

namespace App\Services;

class AdminEntry
{
    public static function segment(): string
    {
        $key = config('app.key');
        if (! is_string($key) || trim($key) === '') {
            throw new \RuntimeException('APP_KEY belum tersedia.');
        }

        return hash_hmac('sha256', 'sakustok:admin-entry:v1:'.config('auth.entry_rotation'), $key);
    }
}
