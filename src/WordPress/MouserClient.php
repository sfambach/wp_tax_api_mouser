<?php declare(strict_types=1);

namespace TaxApiMouser\WordPress;

use Taxmod\Core\Http\HttpRequest;
use Taxmod\Core\Http\HttpTransport;
use Taxmod\WordPress\Import\StoredSecrets;
use TaxApiMouser\Core\MouserApiError;
use TaxApiMouser\Core\MouserCart;
use TaxApiMouser\Core\MouserSearch;

/**
 * The calls to Mouser over the modeller's limited port (D-1713). A search is kept for an hour per query, so the purchasing page
 * does not ask Mouser again on every reload.
 */
final class MouserClient
{
    private const CACHE = 3600;

    public function __construct(private readonly StoredSecrets $keys, private readonly ?HttpTransport $transport = null)
    {
    }

    /**
     * @return list<array<string, mixed>> offers, see {@see MouserSearch::offers()}
     */
    public function search(string $query): array
    {
        $key    = ($this->keys->values()[0] ?? null) ?? throw MouserApiError::noKey();
        $offers = $this->ask($key, MouserSearch::request($query));

        // Stefan 12.12.: in stock first; where nothing is in stock, all parts, so the search never comes back empty for that.
        return $offers === [] && MouserSearch::request($query)['path'] === '/search/keyword' ? $this->ask($key, MouserSearch::request($query, false)) : $offers;
    }

    /**
     * Stefan 12.12.: the rows into a new Mouser cart with the order key (`$this->keys` holds it). Never cached, never an order.
     *
     * @param list<array{number: string, quantity: float|int|string, ref?: string}> $rows
     * @return array<string, mixed> see {@see MouserCart::result()}
     */
    public function cart(array $rows): array
    {
        $key      = ($this->keys->values()[0] ?? null) ?? throw MouserApiError::noKey();
        $request  = MouserCart::request($rows);
        $response = ($this->transport ?? Transport::make())->send(new HttpRequest('POST', MouserSearch::BASE . $request['path'] . '?apiKey=' . rawurlencode($key),
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'], (string) wp_json_encode($request['body'])));
        $answer   = $response->json();

        if ($answer === []) {
            throw MouserApiError::unreachable('HTTP ' . $response->status);
        }

        return MouserCart::result($answer);
    }

    /**
     * @param array{path: string, body: array<string, mixed>} $request
     * @return list<array<string, mixed>>
     */
    private function ask(string $key, array $request): array
    {
        $cache   = 'taxmouser_s_' . md5($request['path'] . wp_json_encode($request['body']));
        $answer  = get_transient($cache);

        if (! is_array($answer)) {
            $response = ($this->transport ?? Transport::make())->send(new HttpRequest('POST', MouserSearch::BASE . $request['path'] . '?apiKey=' . rawurlencode($key),
                ['Content-Type' => 'application/json', 'Accept' => 'application/json'], (string) wp_json_encode($request['body'])));
            $answer   = $response->json();

            if ($answer === []) {
                throw MouserApiError::unreachable('HTTP ' . $response->status);
            }

            $offers = MouserSearch::offers($answer);
            set_transient($cache, $answer, self::CACHE);

            return $offers;
        }

        return MouserSearch::offers($answer);
    }
}
