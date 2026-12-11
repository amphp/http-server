<?php declare(strict_types=1);

namespace Amp\Http\Server\Driver;

use League\Uri\Contracts\UriException;
use Psr\Http\Message\UriInterface as PsrUri;

/**
 * Creates the request URI from the request target and host received by an HTTP driver.
 *
 * Implementations must throw {@see InvalidRequestUriException} (or {@see UriException} for the default
 * {@see LeagueRequestUriFactory}) if the given values do not form a valid URI.
 *
 * The returned URI must normalize the values compared by the driver after construction, {@see PsrUri::getHost()},
 * {@see PsrUri::getPort()} and {@see PsrUri::getPath()}, identically to {@see \League\Uri\Http}, including
 * omitting the default port of the scheme and the case of the host. Otherwise, absolute-form request targets
 * may be judged differently than with the default factory.
 */
interface RequestUriFactory
{
    /**
     * Used for origin-form, asterisk-form, and authority-form request targets.
     *
     * @param string|null $scheme Null for authority-form request targets.
     * @param string|null $path Null for asterisk-form and authority-form request targets.
     * @param string|null $query Null if the request target has no query.
     *
     * @throws InvalidRequestUriException|UriException
     */
    public function createFromComponents(
        ?string $scheme,
        string $host,
        ?int $port,
        ?string $path = null,
        ?string $query = null,
    ): PsrUri;

    /**
     * Used for absolute-form request targets.
     *
     * @throws InvalidRequestUriException|UriException
     */
    public function createFromString(string $uri): PsrUri;
}
