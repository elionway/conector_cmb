<?php

namespace App\Services;

use DomainException;

final class RaBillingSplitter
{
    private const MEDAL = '1';

    private const COINS = ['2', '3'];

    public static function split(array $products, float $shipping): array
    {
        $amounts = ['medal' => 0.0, 'coin' => 0.0];
        $hasMedal = false;
        $hasCoin = false;

        foreach ($products as $product) {
            $classification = (string)($product['cest'] ?? '');
            $amount = (float)($product['total'] ?? 0);

            if ($classification === self::MEDAL) {
                $hasMedal = true;
                $amounts['medal'] += $amount;
                continue;
            }

            if (in_array($classification, self::COINS, true)) {
                $hasCoin = true;
                $amounts['coin'] += $amount;
                continue;
            }

            throw new DomainException(sprintf(
                'Produto %s sem classificação válida para RA (cest=%s).',
                $product['product_id'] ?? $product['sku'] ?? 'desconhecido',
                $classification === '' ? 'ausente' : $classification
            ));
        }

        $bills = [];

        if ($hasMedal) {
            $bills[] = [
                'prefix' => '4',
                'amount' => $amounts['medal'],
                'shipping_amount' => $shipping,
            ];
        }

        if ($hasCoin) {
            $bills[] = [
                'prefix' => '4BC',
                'amount' => $amounts['coin'],
                'shipping_amount' => $hasMedal ? 0.0 : $shipping,
            ];
        }

        if ($bills === []) {
            throw new DomainException('Pedido sem produtos com valor para geração de RA.');
        }

        return $bills;
    }
}
