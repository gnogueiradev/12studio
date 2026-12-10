<?php

namespace Tests\Unit;

use App\Support\ClientIp;
use PHPUnit\Framework\TestCase;

/**
 * A chave de cliente dos limites de pedidos (reverificacao de 2026-11-28):
 * um IPv4 e ele proprio; um IPv6 conta pela /64, a rede que um ISP da a uma
 * casa ou um alojamento da a um servidor.
 */
class ClientIpTest extends TestCase
{
    public function test_an_ipv4_address_is_its_own_key(): void
    {
        $this->assertSame('203.0.113.7', ClientIp::keyFor('203.0.113.7'));
    }

    public function test_an_ipv6_address_counts_by_its_64_network(): void
    {
        $this->assertSame('2001:db8:1:1::/64', ClientIp::keyFor('2001:db8:1:1::5'));
        $this->assertSame('2001:db8:1:1::/64', ClientIp::keyFor('2001:0db8:0001:0001:ffff:ffff:ffff:ffff'));
        $this->assertNotSame(ClientIp::keyFor('2001:db8:1:1::5'), ClientIp::keyFor('2001:db8:1:2::5'));
    }

    public function test_an_ipv4_mapped_address_is_the_ipv4(): void
    {
        $this->assertSame('203.0.113.7', ClientIp::keyFor('::ffff:203.0.113.7'));
    }

    public function test_no_address_is_an_empty_key(): void
    {
        $this->assertSame('', ClientIp::keyFor(null));
        $this->assertSame('', ClientIp::keyFor('nao-e-um-ip'));
    }

    public function test_an_ipv6_address_also_counts_by_its_48_network(): void
    {
        // Revisao de seguranca de 2026-12-10: uma /48 sao 65 536 /64.
        $this->assertSame('2001:db8:aa::/48', ClientIp::wideKeyFor('2001:db8:aa:1::1'));
        $this->assertSame(ClientIp::wideKeyFor('2001:db8:aa:1::1'), ClientIp::wideKeyFor('2001:db8:aa:ffff::9'));
        $this->assertNotSame(ClientIp::wideKeyFor('2001:db8:aa:1::1'), ClientIp::wideKeyFor('2001:db8:ab:1::1'));
    }

    public function test_ipv4_has_no_wide_key(): void
    {
        $this->assertNull(ClientIp::wideKeyFor('203.0.113.7'));
        $this->assertNull(ClientIp::wideKeyFor('::ffff:203.0.113.7'));
        $this->assertNull(ClientIp::wideKeyFor(null));
    }
}
