<?php declare(strict_types=1);

namespace TaxApiMouser\WordPress;

use Taxmod\Core\Http\HttpRequest;
use Taxmod\Core\Http\HttpTransport;
use TaxApiMouser\Core\MouserApiError;
use TaxApiMouser\Core\MouserSearch;

/**
 * The calls to Mouser over the modeller's limited port (D-1713). A search is kept for an hour per query and quantity, so the purchasing page
 * does not ask Mouser again on every reload.
 */
final class MouserClient
{
    private const CACHE = 3600;

    public function __construct(private readonly StoredKey $key = new StoredKey(), private readonly ?HttpTransport $transport = null)
    {
    }

    /**
     * @return list<array<string, mixed>> offers, see {@see MouserSearch::offers()}
     */
    public function search(string $query, int $quantity): array
    {
        $key = $this->key->key() ?? throw MouserApiError::noKey();
        $request = MouserSearch::request($query);
        $cache   = 'taxmouser_s_' . md5($request['path'] . wp_json_encode($request['body']));
        $answer  = get_transient($cache);

        if (! is_array($answer)) {
            $response = ($this->transport ?? Transport::make())->send(new HttpRequest('POST', MouserSearch::BASE . $request['path'] . '?apiKey=' . rawurlencode($key),
                ['Content-Type' => 'application/json', 'Accept' => 'application/json'], (string) wp_json_encode($request['body'])));
            $answer   = $response->json();

            if ($answer === []) {
                throw MouserApiError::unreachable('HTTP ' . $response->status);
            }

            $offers = MouserSearch::offers($answer, max(1, $quantity));
            set_transient($cache, $answer, self::CACHE);

            return $offers;
        }

        return MouserSearch::offers($answer, max(1, $quantity));
    }
}
