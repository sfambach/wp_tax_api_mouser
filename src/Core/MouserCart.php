<?php declare(strict_types=1);

namespace TaxApiMouser\Core;

/**
 * Stefan 12.12. «Order API Key … dann könnte man das auch nutzen»: a supplier's draft («Einkaufsliste») into a new cart at
 * Mouser over its Cart API (POST cart/items/insert with the order key). Only the cart: the order itself he places at Mouser,
 * nothing is bought from here.
 *
 * ```mermaid
 * flowchart LR
 *   E["Einkaufsliste Mouser"] -->|"Nr., Menge, M-Nr."| R["POST cart/items/insert"] --> K["CartKey + Zeilen mit Preis/Fehler"]
 * ```
 */
final class MouserCart
{
    /** Mouser: «CustomerPartNumber» at most 21 characters, no «*». */
    private const REF_LENGTH = 21;

    /**
     * @param list<array{number: string, quantity: float|int|string, ref?: string}> $rows
     * @return array{path: string, body: array<string, mixed>}
     */
    public static function request(array $rows): array
    {
        $items = [];

        foreach ($rows as $row) {
            $number   = trim((string) $row['number']);
            $quantity = (int) ceil((float) \Taxmod\Core\Renderer\DecimalText::typed((string) $row['quantity']));

            if ($number === '' || $quantity < 1) {
                continue;
            }

            $ref     = mb_substr(str_replace('*', '', trim((string) ($row['ref'] ?? ''))), 0, self::REF_LENGTH);
            $items[] = ['MouserPartNumber' => $number, 'Quantity' => $quantity] + ($ref === '' ? [] : ['CustomerPartNumber' => $ref]);
        }

        if ($items === []) {
            throw MouserApiError::emptyQuery();
        }

        return ['path' => '/cart/items/insert', 'body' => ['CartKey' => '', 'CartItems' => $items]];
    }

    /**
     * The answer read: the new cart's key, its lines with Mouser's price and any refusal per line, the total.
     *
     * @param array<string, mixed> $answer
     * @return array{cart_key: string, currency: string, total: float, items: list<array{number: string, quantity: int, price: ?float, error: string}>, errors: list<string>}
     */
    public static function result(array $answer): array
    {
        $errors = self::messages((array) ($answer['Errors'] ?? []));
        $key    = trim((string) ($answer['CartKey'] ?? ''));

        if ($key === '') {
            throw MouserApiError::refused($errors === [] ? (string) ($answer['Message'] ?? 'no CartKey') : implode('; ', $errors));
        }

        $items = [];

        foreach ((array) ($answer['CartItems'] ?? []) as $line) {
            if (is_array($line)) {
                $items[] = [
                    'number'   => trim((string) ($line['MouserPartNumber'] ?? '')),
                    'quantity' => (int) ($line['Quantity'] ?? 0),
                    'price'    => is_numeric($line['UnitPrice'] ?? null) ? (float) $line['UnitPrice'] : null,
                    'error'    => implode('; ', self::messages((array) ($line['Errors'] ?? []))),
                ];
            }
        }

        return [
            'cart_key' => $key,
            'currency' => trim((string) ($answer['CurrencyCode'] ?? '')),
            'total'    => (float) ($answer['MerchandiseTotal'] ?? 0),
            'items'    => $items,
            'errors'   => $errors,
        ];
    }

    /**
     * @param array<mixed> $errors
     * @return list<string>
     */
    private static function messages(array $errors): array
    {
        return array_values(array_filter(array_map(static fn (mixed $e): string => trim(is_array($e) ? (string) ($e['Message'] ?? $e['Code'] ?? '') : (string) $e), $errors)));
    }
}
