<?php

namespace Modules\Network\Tests\Unit;

use Modules\Network\Support\PortNames;
use PHPUnit\Framework\TestCase;

class PortNamesTest extends TestCase
{
    public function test_match_key_ignores_case_spaces_and_leading_zeros(): void
    {
        $this->assertSame(PortNames::matchKey('1.4/G.05'), PortNames::matchKey(' 1.4 / g.5 '));
        $this->assertTrue(PortNames::same('Port 01', 'port1'));
        $this->assertFalse(PortNames::same('Port 1', 'Port 10'));
    }

    public function test_single_port_becomes_double_outlet(): void
    {
        $this->assertSame(
            ['outlet_caption' => '1.4/G.15-16', 'recorded_port' => '1.4/G.16', 'ports' => ['1.4/G.15', '1.4/G.16']],
            PortNames::normalizeOutlet('', '1.4/G.16'),
        );
        $this->assertSame(['1.4/G.15', '1.4/G.16'], PortNames::normalizeOutlet('1.4/G.15', '')['ports']);
    }

    public function test_range_caption_is_expanded_and_recorded_port_defaults_to_first(): void
    {
        $result = PortNames::normalizeOutlet('2.1/A.07-09', '');
        $this->assertSame(['2.1/A.07', '2.1/A.08', '2.1/A.09'], $result['ports']);
        $this->assertSame('2.1/A.07', $result['recorded_port']);
        $this->assertSame('2.1/A.07-09', $result['outlet_caption']);
    }

    public function test_explicit_ports_are_kept(): void
    {
        $result = PortNames::normalizeOutlet('Dose 3', 'B', ['A', 'B', 'b']);
        $this->assertSame(['A', 'B'], $result['ports']);
        $this->assertSame('Dose3', $result['outlet_caption'], 'Leerzeichen werden wie in DEV entfernt');
    }

    public function test_port_groups_generate_names(): void
    {
        $ports = PortNames::generate([['count' => 3, 'prefix' => 'GE0/0/', 'start' => 1], ['count' => 2, 'prefix' => 'XGE0/0/', 'type' => 'sfp']]);
        $this->assertSame(['GE0/0/1', 'GE0/0/2', 'GE0/0/3', 'XGE0/0/1', 'XGE0/0/2'], array_column($ports, 'name'));
        $this->assertSame('sfp', $ports[4]['type']);
        $this->assertSame(['01', '02'], array_column(PortNames::generate([['count' => 2, 'pad' => 2]]), 'name'));
    }
}
