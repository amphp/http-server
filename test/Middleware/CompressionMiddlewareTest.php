<?php declare(strict_types=1);

namespace Amp\Http\Server\Test\Middleware;

use Amp\Http\HttpStatus;
use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Middleware\CompressionMiddleware;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\PHPUnit\AsyncTestCase;
use League\Uri;
use function Amp\ByteStream\buffer;

class CompressionMiddlewareTest extends AsyncTestCase
{
    private function handle(Response $response): Response
    {
        $request = new Request(
            $this->createMock(Client::class),
            "GET",
            Uri\Http::new("http://localhost/"),
            ["accept-encoding" => "gzip"],
        );

        return (new CompressionMiddleware)->handleRequest(
            $request,
            new ClosureRequestHandler(fn () => $response),
        );
    }

    public function testCompleteResponseIsCompressed(): void
    {
        $body = \str_repeat("a", 2000);
        $response = $this->handle(new Response(HttpStatus::OK, ["content-type" => "text/plain"], $body));

        self::assertSame("gzip", $response->getHeader("content-encoding"));
        self::assertSame($body, \gzdecode(buffer($response->getBody())));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public function providePartialContentHeaders(): iterable
    {
        yield 'single range' => [["content-type" => "text/plain", "content-range" => "bytes 0-1999/9999"]];
        yield 'other content type' => [["content-type" => "application/json", "content-range" => "bytes 0-1999/*"]];
    }

    /**
     * @dataProvider providePartialContentHeaders
     */
    public function testPartialContentIsNotCompressed(array $headers): void
    {
        $body = \str_repeat("a", 2000);
        $response = $this->handle(new Response(HttpStatus::PARTIAL_CONTENT, $headers, $body));

        self::assertNull($response->getHeader("content-encoding"));
        self::assertSame($headers["content-range"], $response->getHeader("content-range"));
        self::assertSame($body, buffer($response->getBody()));
    }
}
