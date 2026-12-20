<?php

namespace App\Support;

final class TrustedProxies
{
    /**
     * Parsing daftar IP/CIDR dari TRUSTED_PROXIES (dipisah koma).
     * Default kosong: tidak mempercayai proxy mana pun.
     * Wildcard (*) selalu ditolak untuk mencegah spoofing X-Forwarded-*.
     *
     * @return list<string>
     */
    public static function parse(mixed $raw): array
    {
        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }
        $trusted = [];
        foreach (explode(',', $raw) as $entry) {
            $item = trim($entry);
            if ($item === '' || str_contains($item, '*')) {
                continue;
            }
            if (self::isValidIpOrCidr($item)) {
                $trusted[] = $item;
            }
        }

        return array_values(array_unique($trusted));
    }

    public static function isValidIpOrCidr(string $value): bool
    {
        if (! str_contains($value, '/')) {
            return filter_var($value, FILTER_VALIDATE_IP) !== false;
        }
        $parts = explode('/', $value);
        if (count($parts) !== 2) {
            return false;
        }
        [$ip, $prefix] = $parts;
        if (! ctype_digit($prefix)) {
            return false;
        }
        $bits = (int) $prefix;
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $bits >= 0 && $bits <= 32;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return $bits >= 0 && $bits <= 128;
        }

        return false;
    }
}
