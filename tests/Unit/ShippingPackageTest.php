<?php

use App\Services\ShippingPackage;
use PHPUnit\Framework\TestCase;

final class ShippingPackageTest extends TestCase
{
    /** @dataProvider packages */
    public function testDimensionsAndGrossWeight(int $count, array $expected, float $tare): void
    {
        $order = ['products' => [
            ['quantity' => 1, 'weight' => 0.020],
            ['quantity' => $count - 1, 'weight' => 0.010],
        ]];
        $box = ShippingPackage::packageType($order);
        $this->assertSame($expected, [$box['length'], $box['width'], $box['height']]);
        $this->assertSame($tare, $box['weight']);
        $this->assertEqualsWithDelta($tare + 0.020 + ($count - 1) * 0.010, ShippingPackage::totalWeight($order, $box['weight']), 0.000001);
    }

    public static function packages(): array
    {
        return [[2, [28, 1, 20], 0.022], [3, [18, 14, 9], 0.086], [5, [18, 14, 9], 0.086], [6, [27, 18, 9], 0.142]];
    }
}
