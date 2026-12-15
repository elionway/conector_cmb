<?php

namespace App\Services;

use DomainException;

final class RaBillingSplitter
{
    private const PREFIX_FOUR_TYPES = ['1', '4']; // Medalha e suvenir.

    private const COINS = ['2', '3'];

    public static function split(array $products, float $shipping): array
    {
        $amounts = ['prefixFour' => 0.0, 'coin' => 0.0];
        $hasPrefixFour = false;
        $hasCoin = false;

        foreach ($products as $product) {
            $classification = (string)($product['cest'] ?? '');
            $amount = (float)($product['total'] ?? 0);

            if (in_array($classification, self::PREFIX_FOUR_TYPES, true)) {
                $hasPrefixFour = true;
                $amounts['prefixFour'] += $amount;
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

        if ($hasPrefixFour) {
            $bills[] = [
                'prefix' => '4',
                'amount' => $amounts['prefixFour'],
                'shipping_amount' => $shipping,
            ];
        }

        if ($hasCoin) {
            $bills[] = [
                'prefix' => '4BC',
                'amount' => $amounts['coin'],
                'shipping_amount' => $hasPrefixFour ? 0.0 : $shipping,
            ];
        }

        if ($bills === []) {
            throw new DomainException('Pedido sem produtos com valor para geração de RA.');
        }

        return $bills;
    }
}
