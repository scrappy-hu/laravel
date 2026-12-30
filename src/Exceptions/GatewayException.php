<?php

declare(strict_types=1);

namespace Scrappy\Exceptions;

/**
 * Something in front of the Scrappy API answered instead of it (502, 503,
 * 504, Cloudflare's 520–524), usually for a few seconds while Scrappy
 * restarts. Transient like a NetworkException, and one of them, so an
 * existing `catch (NetworkException)` handles it too.
 * errorCode(): `gateway_error`; statusCode() and getCode(): the HTTP status.
 */
class GatewayException extends NetworkException
{
    public static function matches(int $status): bool
    {
        return ($status >= 502 && $status <= 504) || ($status >= 520 && $status <= 524);
    }
}
