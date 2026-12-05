<?php declare(strict_types=1);

namespace TaxApiMouser\WordPress;

use Taxmod\Core\Http\CallLimit;
use Taxmod\Core\Http\HttpTransport;
use Taxmod\WordPress\Http\WpHttpTransport;
use TaxApiMouser\Core\MouserApiError;

/**
 * The modeller's HTTP port with Mouser's limits (D-1409, D-1713): 30 calls a minute, 1000 a day.
 * Modules build no brake of their own.
 */
final class Transport
{
    public static function make(): HttpTransport
    {
        return WpHttpTransport::limited(
            static fn (string $reason): \Throwable => MouserApiError::unreachable($reason),
            new CallLimit('mouser', 2.0, 1000),
            static fn (string $why, CallLimit $limit): \Throwable => $why === 'day' ? MouserApiError::dayUsed($limit->perDay) : MouserApiError::busy(),
            timeout: 15,
        );
    }

    /** Whether the modeller has the limited port (D-1713); without it the module offers nothing rather than calling unbraked. */
    public static function available(): bool
    {
        return class_exists(WpHttpTransport::class) && method_exists(WpHttpTransport::class, 'limited');
    }
}
