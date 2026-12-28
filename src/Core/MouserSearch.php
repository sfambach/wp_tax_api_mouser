<?php declare(strict_types=1);

namespace TaxApiMouser\Core;

/**
 * Mouser's Search API: the request for a keyword or a Mouser number, and its answer read into offers (D-1027 E6).
 *
 * An offer is a plain array, the shape the purchasing page of Taxmod Stock reads through `taxmod_supplier_offers`, so
 * neither plugin needs the other's classes. The price is the one of the price break that the quantity reaches.
 *
 * ```mermaid
 * flowchart LR
 *   Q["Bezeichnung / Mouser-Nr."] --> R["POST search/keyword · search/partnumber"] --> A["Parts"] --> O["Angebote: Nr., Preis für Menge, Lager"]
 * ```
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/lager/einkauf.md EK6
 */
final class MouserSearch
{
    public const MERCHANT = 'Mouser';
    public const BASE     = 'https://api.mouser.com/api/v1';

    /** Parts read per search; Mouser answers at most 50. More than shown, so the sort below has the cheap ones in stock (Stefan 12.12.). */
    private const RECORDS = 50;

    /**
     * Offers shown per search. Stefan 12.12. «mich wundert, dass da keine anderen Teile auftauchen»: one part comes in several
     * packagings (cut tape, reel, ammo), each its own number — ten were often one part; Taxmod Stock folds them to one row.
     * Stefan 13.12. «nur die 500er sollten priorisiert werden»: all that were read, so Taxmod Stock can put the ones naming the
     * material's values first instead of losing them to 25 cheaper ones.
     */
    private const SHOWN = self::RECORDS;

    /**
     * The path and body of a search: a Mouser number (it has a dash after the maker prefix, e.g. 637-BC547C) is looked up
     * exactly, anything else by keyword — by default only parts in stock (Stefan 12.12.: the first hit was one at 15,83 € with
     * none in stock); `$inStock` false asks without that filter, for when it finds nothing.
     *
     * @return array{path: string, body: array<string, mixed>}
     */
    public static function request(string $query, bool $inStock = true): array
    {
        $query = trim($query);

        if ($query === '') {
            throw MouserApiError::emptyQuery();
        }

        if (preg_match('/^\d{2,4}-\S+$/', $query) === 1) {
            return ['path' => '/search/partnumber', 'body' => ['SearchByPartRequest' => ['mouserPartNumber' => $query, 'partSearchOptions' => 'Exact']]];
        }

        return ['path' => '/search/keyword', 'body' => ['SearchByKeywordRequest' => ['keyword' => $query, 'records' => self::RECORDS, 'startingRecord' => 0] + ($inStock ? ['searchOptions' => 'InStock'] : [])]];
    }

    /**
     * @param array<string, mixed> $answer the decoded JSON
     * @return list<array{merchant: string, number: string, maker: string, maker_number: string, description: string, stock: int, price: string|null, currency: string, min: int, mult: int, url: string}>
     */
    public static function offers(array $answer): array
    {
        $errors = is_array($answer['Errors'] ?? null) ? $answer['Errors'] : [];

        if ($errors !== []) {
            throw MouserApiError::refused(implode('; ', array_map(static fn ($e): string => is_array($e) ? (string) ($e['Message'] ?? $e['Code'] ?? '') : (string) $e, $errors)));
        }

        if (isset($answer['Message']) && ! isset($answer['SearchResults'])) {
            throw MouserApiError::refused((string) $answer['Message']);
        }

        $out = [];

        foreach ((array) ($answer['SearchResults']['Parts'] ?? []) as $part) {
            if (! is_array($part) || trim((string) ($part['MouserPartNumber'] ?? '')) === '' || ($part['MouserPartNumber'] ?? '') === 'N/A') {
                continue;
            }

            [$breaks, $currency] = self::breaks((array) ($part['PriceBreaks'] ?? []));
            $out[] = [
                'merchant'     => self::MERCHANT,
                'number'       => trim((string) $part['MouserPartNumber']),
                'maker'        => trim((string) ($part['Manufacturer'] ?? '')),
                'maker_number' => trim((string) ($part['ManufacturerPartNumber'] ?? '')),
                'description'  => trim((string) ($part['Description'] ?? '')),
                'stock'        => (int) ($part['AvailabilityInStock'] ?? 0),
                'breaks'       => $breaks,
                'currency'     => $currency,
                // Lager 28.12. (cost price with tax): the Search API quotes without VAT.
                'net'          => true,
                'min'          => max(1, (int) ($part['Min'] ?? 1)),
                'mult'         => max(1, (int) ($part['Mult'] ?? 1)),
                'url'          => (string) ($part['ProductDetailUrl'] ?? ''),
                // Plan 2.0 item 75: picture and datasheet for «Neues Material aus Teilenummer».
                'image'        => trim((string) ($part['ImagePath'] ?? '')),
                'datasheet'    => trim((string) ($part['DataSheetUrl'] ?? '')),
            ];
        }

        return self::cheapestFirst($out);
    }

    /**
     * The offers in stock first, then the cheapest for a single piece (the price of the smallest break), at most {@see SHOWN}.
     *
     * @template T of array{stock: int, breaks: list<array{0: int, 1: string}>}
     * @param list<T> $offers
     * @return list<T>
     */
    public static function cheapestFirst(array $offers): array
    {
        $unit = static fn (array $o): float => $o['breaks'] === [] ? PHP_FLOAT_MAX : (float) $o['breaks'][0][1];
        usort($offers, static fn (array $a, array $b): int => [$a['stock'] > 0 ? 0 : 1, $unit($a)] <=> [$b['stock'] > 0 ? 0 : 1, $unit($b)]);

        return array_slice($offers, 0, self::SHOWN);
    }

    /**
     * The price breaks as read, [from quantity, unit price] with a decimal point, and their currency; which break applies
     * Taxmod Stock decides for the quantity bought (Prüftor G8, 05.12.).
     *
     * @param array<mixed> $breaks
     * @return array{0: list<array{0: int, 1: string}>, 1: string}
     */
    public static function breaks(array $breaks): array
    {
        $out      = [];
        $currency = '';

        foreach ($breaks as $break) {
            $price = is_array($break) ? self::decimal((string) ($break['Price'] ?? '')) : null;

            if ($price !== null) {
                $out[]      = [max(1, (int) ($break['Quantity'] ?? 1)), $price];
                $currency   = $currency === '' ? (string) ($break['Currency'] ?? '') : $currency;
            }
        }

        return [$out, $currency];
    }

    /** «0,129 €», «1.234,50 €» or «$0.13» as «0.129», «1234.50», «0.13»: the last separator is the decimal point. */
    public static function decimal(string $price): ?string
    {
        $digits = (string) preg_replace('/[^\d,.]/', '', $price);

        if (preg_match('/\d/', $digits) !== 1) {
            return null;
        }

        $last = max(strrpos($digits, ',') === false ? -1 : (int) strrpos($digits, ','), strrpos($digits, '.') === false ? -1 : (int) strrpos($digits, '.'));

        if ($last < 0) {
            return $digits;
        }

        $whole = (string) preg_replace('/\D/', '', substr($digits, 0, $last));

        return ($whole === '' ? '0' : $whole) . '.' . preg_replace('/\D/', '', substr($digits, $last + 1));
    }
}
