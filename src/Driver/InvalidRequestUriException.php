<?php declare(strict_types=1);

namespace Amp\Http\Server\Driver;

/**
 * Thrown by a {@see RequestUriFactory} if the request target or host do not form a valid URI.
 */
final class InvalidRequestUriException extends \Exception
{
}
