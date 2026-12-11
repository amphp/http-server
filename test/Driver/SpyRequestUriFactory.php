<?php declare(strict_types=1);

namespace Amp\Http\Server\Test\Driver;

use Amp\Http\Server\Driver\InvalidRequestUriException;
use Amp\Http\Server\Driver\LeagueRequestUriFactory;
use Amp\Http\Server\Driver\RequestUriFactory;
use Psr\Http\Message\UriInterface as PsrUri;

/**
 * Records all calls and delegates to {@see LeagueRequestUriFactory}, or throws {@see InvalidRequestUriException}
 * if constructed with $throw set to true.
 */
final class SpyRequestUriFactory implements RequestUriFactory
{
    /** @var list<array{string, list<mixed>}> */
    public array $calls = [];

    /** @var list<InvalidRequestUriException> */
    public array $thrown = [];

    private readonly LeagueRequestUriFactory $delegate;

    public function __construct(private readonly bool $throw = false)
    {
        $this->delegate = new LeagueRequestUriFactory();
    }

    public function createFromComponents(
        ?string $scheme,
        string $host,
        ?int $port,
        ?string $path = null,
        ?string $query = null,
    ): PsrUri {
        $this->calls[] = ['createFromComponents', [$scheme, $host, $port, $path, $query]];

        $this->throwIfRequested();

        return $this->delegate->createFromComponents($scheme, $host, $port, $path, $query);
    }

    public function createFromString(string $uri): PsrUri
    {
        $this->calls[] = ['createFromString', [$uri]];

        $this->throwIfRequested();

        return $this->delegate->createFromString($uri);
    }

    private function throwIfRequested(): void
    {
        if ($this->throw) {
            $exception = new InvalidRequestUriException('Rejected by test factory');
            $this->thrown[] = $exception;

            throw $exception;
        }
    }
}
