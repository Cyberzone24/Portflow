<?php

namespace Tests\Unit;

use App\Support\Mac;
use PHPUnit\Framework\TestCase;

class MacTest extends TestCase
{
    public function test_normalizes_common_notations(): void
    {
        foreach (['aa:bb:cc:dd:ee:ff', 'AA-BB-CC-DD-EE-FF', 'aabb.ccdd.eeff', 'aabbccddeeff', ' Aa:Bb:cC:dd:EE:ff '] as $input) {
            $this->assertSame('AA:BB:CC:DD:EE:FF', Mac::normalize($input), $input);
        }
    }

    public function test_rejects_invalid_values(): void
    {
        foreach ([null, '', 'aa:bb:cc', 'zz:bb:cc:dd:ee:ff', 'aabbccddeeff00'] as $input) {
            $this->assertNull(Mac::normalize($input));
        }
    }
}
