<?php declare(strict_types=1);

namespace TaxApiMouser\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxApiMouser\Core\MouserApiError;
use TaxApiMouser\Core\MouserCart;

final class MouserCartTest extends TestCase
{
    #[Test]
    public function a_purchase_list_becomes_one_new_cart_in_whole_pieces_with_its_mark(): void
    {
        $request = MouserCart::request([
            ['number' => ' 595-SN74LVC245ANSR ', 'quantity' => '3', 'ref' => 'M-131530'],
            ['number' => '512-BAT54S', 'quantity' => '2,5', 'ref' => 'M-131536*über einundzwanzig Zeichen'],
            ['number' => '', 'quantity' => 4],
            ['number' => '511-X', 'quantity' => 0],
        ]);

        self::assertSame('/cart/items/insert', $request['path']);
        self::assertSame('', $request['body']['CartKey']);
        self::assertSame([
            ['MouserPartNumber' => '595-SN74LVC245ANSR', 'Quantity' => 3, 'CustomerPartNumber' => 'M-131530'],
            ['MouserPartNumber' => '512-BAT54S', 'Quantity' => 3, 'CustomerPartNumber' => 'M-131536über einundzw'],
        ], $request['body']['CartItems']);
    }

    #[Test]
    public function nothing_to_put_in_is_refused(): void
    {
        $this->expectException(MouserApiError::class);
        MouserCart::request([['number' => '', 'quantity' => 1]]);
    }

    #[Test]
    public function the_answer_gives_the_key_the_prices_and_each_refusal(): void
    {
        $cart = MouserCart::result([
            'Errors' => [], 'CartKey' => 'abc-123', 'CurrencyCode' => 'EUR', 'MerchandiseTotal' => 4.2,
            'CartItems' => [
                ['MouserPartNumber' => '595-SN74LVC245ANSR', 'Quantity' => 3, 'UnitPrice' => 0.81, 'Errors' => []],
                ['MouserPartNumber' => 'XYZ', 'Quantity' => 1, 'UnitPrice' => 0, 'Errors' => [['Message' => 'Invalid part number']]],
            ],
        ]);

        self::assertSame('abc-123', $cart['cart_key']);
        self::assertSame(4.2, $cart['total']);
        self::assertSame(0.81, $cart['items'][0]['price']);
        self::assertSame('Invalid part number', $cart['items'][1]['error']);
    }

    #[Test]
    public function an_answer_without_a_cart_is_a_refusal(): void
    {
        $this->expectException(MouserApiError::class);
        MouserCart::result(['Errors' => [['Code' => 'Invalid', 'Message' => 'Invalid unique identifier.']], 'CartKey' => null]);
    }
}
