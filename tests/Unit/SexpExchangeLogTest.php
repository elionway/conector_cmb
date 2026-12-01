<?php

use App\Services\SexpExchangeLog;
use PHPUnit\Framework\TestCase;

final class SexpExchangeLogTest extends TestCase
{
    public function testPrivatePerOrderLogPreservesWholeExchange(): void
    {
        $dir = sys_get_temp_dir() . '/sexp-exchange-' . bin2hex(random_bytes(8));
        $path = $dir . '/123.log';
        $xml = '<remessa><comprimento>28.000</comprimento></remessa>';
        $fault = 'PPN-046: ' . str_repeat('1234567890', 40) . ' comprimento=0';
        try {
            SexpExchangeLog::append($dir, 'ECMB000000123', ['tentativa'=>'1', 'xml'=>SexpExchangeLog::protect($xml)]);
            SexpExchangeLog::append($dir, 'ECMB000000123', ['tentativa'=>'1', 'http'=>500, 'corpo'=>SexpExchangeLog::protect($fault)]);
            $rows = array_map(fn ($line) => json_decode($line, true, 512, JSON_THROW_ON_ERROR), file($path));
            $this->assertCount(2, $rows);
            $this->assertSame($xml, $rows[0]['xml']);
            $this->assertSame($fault, $rows[1]['corpo']);
            $this->assertSame(0600, fileperms($path) & 0777);
        } finally {
            if (is_file($path)) unlink($path);
            if (is_dir($dir)) rmdir($dir);
        }
    }
}
