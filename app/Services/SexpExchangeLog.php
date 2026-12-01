<?php

namespace App\Services;

use RuntimeException;

final class SexpExchangeLog
{
    public static function protect(string $text): string
    {
        // Preserve business errors, document numbers and nested carrier JSON.
        // Unstructured messages can embed credentials in XML, JSON or plain text.
        if (preg_match('~password|passwd|senha|secret|token|authorization|credential|credencial|api[-_]?key|bearer\s|-----BEGIN [^-]*PRIVATE KEY|https?://[^/\s<>]+:[^/\s<>]+@~i', $text)) {
            return '[conteúdo protegido: possível credencial]';
        }
        return $text;
    }

    public static function append(string $dir, string $key, array $event): void
    {
        if (!preg_match('/^ECMB([0-9]{9})$/D', $key, $match)) {
            throw new RuntimeException('Chave de pedido inválida para o log SOAP.');
        }
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Pasta de logs SOAP indisponível.');
        }
        $path = $dir . '/' . (int)$match[1] . '.log';
        $line = json_encode(['utc' => gmdate('c')] + $event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL;
        $handle = fopen($path, 'ab');
        if (!$handle) {
            throw new RuntimeException('Arquivo de log SOAP indisponível.');
        }
        try {
            if (!chmod($path, 0600) || !flock($handle, LOCK_EX) || fwrite($handle, $line) !== strlen($line) || !fflush($handle)) {
                throw new RuntimeException('Falha de gravação do log SOAP.');
            }
        } finally {
            fclose($handle);
        }
    }
}
