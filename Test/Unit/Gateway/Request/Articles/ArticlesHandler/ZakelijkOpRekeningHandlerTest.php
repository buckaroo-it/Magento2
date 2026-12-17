<?php
/**
 * Buckaroo Magento 2 payment module (https://www.buckaroo.eu/)
 *
 * Copyright (c) Buckaroo B.V.
 * See LICENSE for license details.
 *
 * Support: support@buckaroo.nl
 *
 * @copyright Copyright (c) Buckaroo B.V.
 * @license   MIT
 */
declare(strict_types=1);

namespace Buckaroo\Magento2\Test\Unit\Gateway\Request\Articles\ArticlesHandler;

use Buckaroo\Magento2\Gateway\Request\Articles\ArticlesHandler\ZakelijkOpRekeningHandler;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Zakelijk op rekening sends unit prices rounded down to the cent, and the VAT included in the
 * whole line (unit price x quantity), rounded to the cent. In3 checks that VAT against the VAT
 * rate times the line's net amount.
 */
class ZakelijkOpRekeningHandlerTest extends \Buckaroo\Magento2\Test\BaseTest
{
    protected $instanceClass = ZakelijkOpRekeningHandler::class;

    /**
     * @param mixed $quantity
     * @param mixed $unitPrice
     * @param mixed $vat
     * @param array $expected
     */
    #[DataProvider('lineProvider')]
    public function testTheArticleLineCarriesTheVatOfTheWholeLine(
        $quantity,
        $unitPrice,
        $vat,
        array $expected
    ): void {
        $line = $this->getInstance()->getArticleArrayLine('Product', 7, $quantity, $unitPrice, $vat);

        $this->assertSame(
            ['identifier' => '7', 'description' => 'Product'] + $expected,
            $line
        );
    }

    public static function lineProvider(): array
    {
        return [
            'many units at 9%: VAT of the whole line' => [
                15, 30.58, 9,
                ['quantity' => 15, 'price' => 30.58, 'vatPercentage' => 9.0, 'vatAmount' => 37.87],
            ],
            'two units at 21%: VAT of both units' => [
                2, 181.50, 21,
                ['quantity' => 2, 'price' => 181.5, 'vatPercentage' => 21.0, 'vatAmount' => 63.0],
            ],
            'one unit at 21%' => [
                1, 14.95, 21,
                ['quantity' => 1, 'price' => 14.95, 'vatPercentage' => 21.0, 'vatAmount' => 2.59],
            ],
            'VAT is rounded to the nearest cent, not down' => [
                1, 10.00, 9,
                ['quantity' => 1, 'price' => 10.0, 'vatPercentage' => 9.0, 'vatAmount' => 0.83],
            ],
            'sub-cent price rounded down before the VAT is taken' => [
                3, 12.349, 21,
                ['quantity' => 3, 'price' => 12.34, 'vatPercentage' => 21.0, 'vatAmount' => 6.42],
            ],
            'a whole cent price is not lowered by floating point error' => [
                4, 19.99, 21,
                ['quantity' => 4, 'price' => 19.99, 'vatPercentage' => 21.0, 'vatAmount' => 13.88],
            ],
            'numeric strings are sent as numbers' => [
                '2', '24.20', '21',
                ['quantity' => 2, 'price' => 24.2, 'vatPercentage' => 21.0, 'vatAmount' => 8.4],
            ],
            'a fractional quantity is truncated' => [
                2.7, 5.00, 0,
                ['quantity' => 2, 'price' => 5.0, 'vatPercentage' => 0.0, 'vatAmount' => 0.0],
            ],
            'no VAT given' => [
                1, 5.00, '',
                ['quantity' => 1, 'price' => 5.0, 'vatPercentage' => 0.0, 'vatAmount' => 0.0],
            ],
            'a non-numeric VAT is sent as zero' => [
                1, 5.00, 'high',
                ['quantity' => 1, 'price' => 5.0, 'vatPercentage' => 0.0, 'vatAmount' => 0.0],
            ],
            'a negative line rounds down and carries no VAT amount' => [
                1, -5.555, 21,
                ['quantity' => 1, 'price' => -5.56, 'vatPercentage' => 21.0, 'vatAmount' => 0.0],
            ],
            'a free line carries no VAT amount' => [
                1, 0.0, 21,
                ['quantity' => 1, 'price' => 0.0, 'vatPercentage' => 21.0, 'vatAmount' => 0.0],
            ],
            'a line without units carries no VAT amount' => [
                0, 10.00, 21,
                ['quantity' => 0, 'price' => 10.0, 'vatPercentage' => 21.0, 'vatAmount' => 0.0],
            ],
        ];
    }

    /**
     * In3: "Line item tax amount differs from tax rate * net amount". The line VAT must match the
     * rate applied to the line's net amount to within a cent, whatever the quantity.
     *
     * @param int $quantity
     * @param float $unitPrice
     * @param float $vat
     */
    #[DataProvider('in3LineCheckProvider')]
    public function testTheLineVatMatchesTheRateTimesTheLineNetAmount(int $quantity, float $unitPrice, float $vat): void
    {
        $line = $this->getInstance()->getArticleArrayLine('Product', 'sku', $quantity, $unitPrice, $vat);

        $lineTotal = round($line['price'] * $line['quantity'], 2);
        $expectedVat = ($lineTotal - $line['vatAmount']) * $vat / 100;

        $this->assertEqualsWithDelta($expectedVat, $line['vatAmount'], 0.01);
    }

    public static function in3LineCheckProvider(): array
    {
        $cases = [];
        foreach ([1, 2, 7, 15, 40] as $quantity) {
            foreach ([0.99, 14.95, 30.58, 181.50, 1249.99] as $unitPrice) {
                foreach ([9.0, 21.0] as $vat) {
                    $cases[sprintf('%d x %.2f at %d%%', $quantity, $unitPrice, $vat)] = [$quantity, $unitPrice, $vat];
                }
            }
        }

        return $cases;
    }

    /**
     * The order lines In3 rejected when VatAmount was sent per unit.
     */
    public function testTheOrderLinesIn3RejectedNowCarryTheLineVat(): void
    {
        $instance = $this->getInstance();

        $plants = $instance->getArticleArrayLine('Hortensia', 'PLANT', 15, 30.58, 9);
        $shipping = $instance->getArticleArrayLine('Verzendkosten', 2, 1, 14.95, 21);

        $this->assertSame(37.87, $plants['vatAmount']);
        $this->assertSame(2.59, $shipping['vatAmount']);
        $this->assertSame(473.65, round($plants['price'] * $plants['quantity'] + $shipping['price'], 2));
    }
}
