<?php

namespace App\Services;

use UnexpectedValueException;

final class ShippingRecipient
{
    public static function fromOrder(array $order): array
    {
        $shipping = $order['shipping'] ?? [];
        if (!isset($order['customer_group_id']) || !Erp::customerIsPf($order)) {
            return self::fromShipping($shipping);
        }

        $fields = array_change_key_case((array)($order['custom_fields'] ?? []), CASE_LOWER);
        $value = '';
        foreach ((array)config('connector.custom_fields.cpf') as $key) {
            $value = $fields[strtolower((string)$key)] ?? '';
            if (is_string($value) && trim($value) !== '') {
                break;
            }
        }
        return self::recipient($shipping, $value, 'no cadastro da pessoa física');
    }

    public static function fromShipping(array $shipping): array
    {
        $fields = array_change_key_case((array)($shipping['custom_field'] ?? []), CASE_LOWER);
        $key = strtolower(trim((string)config('connector.shipping_recipient_cpf_field', 'cpf')));
        return self::recipient($shipping, $fields[$key] ?? $shipping['cpf'] ?? '', 'no frete');
    }

    private static function recipient(array $shipping, $value, string $source): array
    {
        $name = trim(trim((string)($shipping['firstname'] ?? '')) . ' ' . trim((string)($shipping['lastname'] ?? '')));
        if ($name === '') {
            throw new UnexpectedValueException('Nome do destinatário ausente no frete.');
        }

        $cpf = is_string($value) ? preg_replace('/[.\s-]+/', '', $value) : '';
        if (!preg_match('/^[0-9]{11}$/D', $cpf)) {
            throw new UnexpectedValueException("CPF do destinatário ausente ou inválido $source.");
        }

        return ['cpf' => $cpf, 'nome' => $name];
    }
}
