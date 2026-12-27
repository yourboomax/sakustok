<?php

namespace App\Services\Games;

interface RegionLookup
{
    public function available(): bool;

    /** @return array{nickname: string, region: string, country_code: string} */
    public function lookup(string $player, string $zone): array;
}
