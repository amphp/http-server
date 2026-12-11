<?php declare(strict_types=1);

namespace Amp\Http\Server\Driver;

use League\Uri;
use Psr\Http\Message\UriInterface as PsrUri;

/**
 * Default {@see RequestUriFactory} creating instances of {@see Uri\Http}. Exceptions thrown by league/uri are
 * not caught or wrapped.
 */
final class LeagueRequestUriFactory implements RequestUriFactory
{
    #[\Override]
    public function createFromComponents(
        ?string $scheme,
        string $host,
        ?int $port,
        ?string $path = null,
        ?string $query = null,
    ): PsrUri {
        $components = [];

        if ($scheme !== null) {
            $components["scheme"] = $scheme;
        }

        $components["host"] = $host;
        $components["port"] = $port;

        if ($path !== null) {
            $components["path"] = $path;
            $components["query"] = $query;
        } elseif ($query !== null) {
            $components["query"] = $query;
        }

        return Uri\Http::fromComponents($components);
    }

    #[\Override]
    public function createFromString(string $uri): PsrUri
    {
        return Uri\Http::new($uri);
    }
}
