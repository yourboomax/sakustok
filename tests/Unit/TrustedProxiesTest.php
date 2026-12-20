<?php

namespace Tests\Unit;

use App\Support\TrustedProxies;
use PHPUnit\Framework\TestCase;

class TrustedProxiesTest extends TestCase
{
    public function test_empty_and_wildcard_and_invalid_values_are_rejected(): void
    {
        $this->assertSame([], TrustedProxies::parse(''));
        $this->assertSame([], TrustedProxies::parse(null));
        $this->assertSame([], TrustedProxies::parse('*'));
        $this->assertSame([], TrustedProxies::parse('**, 10.0.*.*'));
        $this->assertSame([], TrustedProxies::parse('not-an-ip, 999.1.1.1, 10.0.0.0/33, 2001:db8::/129'));
    }

    public function test_valid_ipv4_ipv6_and_cidr_entries_are_parsed_and_deduplicated(): void
    {
        $this->assertSame(
            ['127.0.0.1', '10.0.0.0/8', '2001:db8::/32'],
            TrustedProxies::parse(' 127.0.0.1 , *, 10.0.0.0/8, 127.0.0.1, 2001:db8::/32, invalid '),
        );
    }
}
