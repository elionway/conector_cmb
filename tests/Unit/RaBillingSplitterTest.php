<?php

use App\Services\RaBillingSplitter;
use PHPUnit\Framework\TestCase;

final class RaBillingSplitterTest extends TestCase
{
    public function testMedalsGenerateOnlyPrefixFourWithAllShipping(): void
    {
        $this->assertSame([
            ['prefix' => '4', 'amount' => 150.0, 'shipping_amount' => 18.5],
        ], RaBillingSplitter::split([
            ['product_id' => 10, 'cest' => '1', 'total' => 100],
            ['product_id' => 11, 'cest' => 1, 'total' => 50],
        ], 18.5));
    }

    public function testCoinsGenerateOnlyPrefixFourBcWithAllShipping(): void
    {
        $this->assertSame([
            ['prefix' => '4BC', 'amount' => 90.0, 'shipping_amount' => 12.0],
        ], RaBillingSplitter::split([
            ['product_id' => 20, 'cest' => '2', 'total' => 40],
            ['product_id' => 21, 'cest' => '3', 'total' => 50],
        ], 12));
    }

    public function testMixedOrderSeparatesAmountsAndAssignsShippingToMedals(): void
    {
        $this->assertSame([
            ['prefix' => '4', 'amount' => 125.0, 'shipping_amount' => 25.0],
            ['prefix' => '4BC', 'amount' => 75.0, 'shipping_amount' => 0.0],
        ], RaBillingSplitter::split([
            ['product_id' => 30, 'cest' => '1', 'total' => 125],
            ['product_id' => 31, 'cest' => '2', 'total' => 25],
            ['product_id' => 32, 'cest' => '3', 'total' => 50],
        ], 25));
    }

    public function testMedalAndSouvenirGenerateOneTitleWithAllShipping(): void
    {
        $this->assertSame([
            ['prefix' => '4', 'amount' => 850.0, 'shipping_amount' => 98.98],
        ], RaBillingSplitter::split([
            ['product_id' => 176, 'cest' => '1', 'total' => 400],
            ['product_id' => 222, 'cest' => '4', 'total' => 450],
        ], 98.98));
    }

    public function testUnsupportedClassificationStopsRaGeneration(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Produto 40 sem classificação válida para RA (cest=9).');

        RaBillingSplitter::split([
            ['product_id' => 40, 'cest' => '9', 'total' => 10],
        ], 5);
    }
}
