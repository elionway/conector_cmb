<?php

namespace App\Services;

final class ShippingPackage
{
    public static function totalWeight(array $order, $packageWeight)
    {
        $weight = $packageWeight;

        foreach ($order['products'] as $product) {
            $weight += $product['quantity'] * $product['weight'];
        }

        return $weight;
    }

    public static function packageType(array $order)
    {
        $count = 0;

        foreach ($order['products'] as $product) {
            $count += $product['quantity'];
        }

        if ($count <= 2) {
            return [
                'type' => 'ENVELOPE',
                'height' => 20,
                'width' => 1,
                'length' => 28,
                'weight' => 0.022,
            ];
        } elseif ($count <= 5) {
            return [
                'type' => 'CAIXA',
                'height' => 9,
                'width' => 14,
                'length' => 18,
                'weight' => 0.086,
            ];
        } else {
            return [
                'type' => 'CAIXA',
                'height' => 9,
                'width' => 18,
                'length' => 27,
                'weight' => 0.142,
            ];
        }

    }
}
