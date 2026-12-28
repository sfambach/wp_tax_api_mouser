<?php declare(strict_types=1);

namespace TaxApiMouser\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxApiMouser\Core\MouserApiError;
use TaxApiMouser\Core\MouserSearch;

/** The fixture is a real answer of the Search API (2026-10-31, keyword BC547C), cut to the fields the module reads. */
final class MouserSearchTest extends TestCase
{
    public function testAMouserNumberIsLookedUpExactlyAndAnythingElseByKeyword(): void
    {
        self::assertSame('/search/partnumber', MouserSearch::request('637-BC547C')['path']);
        self::assertSame('/search/keyword', MouserSearch::request('BC547C')['path']);
        self::assertSame('LM317 TO-220', MouserSearch::request('  LM317 TO-220 ')['body']['SearchByKeywordRequest']['keyword']);

        $this->expectException(MouserApiError::class);
        MouserSearch::request(' ');
    }

    public function testTheAnswerBecomesOffersWithTheirPriceBreaksAsRead(): void
    {
        $answer = json_decode((string) file_get_contents(__DIR__ . '/fixtures/search-bc547c.json'), true);
        $offers = MouserSearch::offers($answer);

        self::assertSame('637-BC547C', $offers[0]['number']);
        self::assertSame(['Mouser', 'BC547C', 20280, '0.081', 'EUR'], [$offers[0]['merchant'], $offers[0]['maker_number'], $offers[0]['stock'], $offers[0]['breaks'][1][1], $offers[0]['currency']]);
        // Lager 28.12.: the price comes without VAT, the comparison puts it on.
        self::assertTrue($offers[0]['net']);
        self::assertSame([[1, '0.129'], [10, '0.081']], array_slice($offers[0]['breaks'], 0, 2));
        // Plan 2.0 item 75: picture and datasheet travel with the offer.
        self::assertSame(['https://www.mouser.com/images/diotec/images/to-92_t.jpg', 'https://www.mouser.com/datasheet/2/115/BC546-1918734.pdf'], [$offers[0]['image'], $offers[0]['datasheet']]);
    }

    public function testAKeywordAsksForPartsInStockUnlessToldNot(): void
    {
        self::assertSame('InStock', MouserSearch::request('BC547')['body']['SearchByKeywordRequest']['searchOptions']);
        self::assertArrayNotHasKey('searchOptions', MouserSearch::request('BC547', false)['body']['SearchByKeywordRequest']);
    }

    public function testOffersInStockComeFirstThenTheCheapest(): void
    {
        $o = static fn (string $n, int $stock, string $price): array => ['number' => $n, 'stock' => $stock, 'breaks' => [[1, $price]]];
        $sorted = MouserSearch::cheapestFirst([$o('a', 0, '0.05'), $o('b', 10, '15.83'), $o('c', 5, '0.12'), ['number' => 'd', 'stock' => 3, 'breaks' => []]]);

        self::assertSame(['c', 'b', 'd', 'a'], array_column($sorted, 'number'));
    }

    public function testPricesInEveryNotation(): void
    {
        self::assertSame('0.129', MouserSearch::decimal('0,129 €'));
        self::assertSame('1234.50', MouserSearch::decimal('1.234,50 €'));
        self::assertSame('0.13', MouserSearch::decimal('$0.13'));
        self::assertSame('5', MouserSearch::decimal('5 €'));
        self::assertNull(MouserSearch::decimal('—'));
    }

    public function testErrorsAndARefusedKeyAreRefusals(): void
    {
        try {
            MouserSearch::offers(['Errors' => [['Code' => 'Invalid', 'Message' => 'Invalid unique identifier.']]]);
            self::fail('errors are no offers');
        } catch (MouserApiError $e) {
            self::assertSame('refused', $e->reason);
        }

        $this->expectException(MouserApiError::class);
        MouserSearch::offers(['Message' => 'Authorization has been denied for this request.']);
    }
}
