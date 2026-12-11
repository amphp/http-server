<?php declare(strict_types=1);

namespace Amp\Http\Server\Test\Driver;

use Amp\ByteStream\ReadableBuffer;
use Amp\ByteStream\ReadableIterableStream;
use Amp\ByteStream\WritableBuffer;
use Amp\Future;
use Amp\Http\Client\Connection\Connection;
use Amp\Http\Client\Connection\Internal\Http1Parser;
use Amp\Http\Client\Connection\Stream;
use Amp\Http\Client\Request as ClientRequest;
use Amp\Http\Http2\Http2Parser;
use Amp\Http\HttpMessage;
use Amp\Http\HttpStatus;
use Amp\Http\Server\ClientException;
use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Driver\Http1Driver;
use Amp\Http\Server\Driver\Http2Driver;
use Amp\Http\Server\Driver\HttpDriver;
use Amp\Http\Server\Driver\RequestUriFactory;
use Amp\Http\Server\Driver\UpgradedSocket;
use Amp\Http\Server\ErrorHandler;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\Trailers;
use Amp\NullCancellation;
use Amp\Pipeline\Queue;
use League\Uri;
use Psr\Log\NullLogger;
use function Amp\async;
use function Amp\delay;
use function Amp\Http\Client\events;

class Http1DriverTest extends HttpDriverTest
{
    /**
     * @dataProvider provideUnparsableRequests
     */
    public function testBadRequestBufferedParse(
        string $unparsable,
        int $errCode,
        string $errMsg,
    ): void {
        $driver = new Http1Driver(
            new ClosureRequestHandler($this->createCallback(0)),
            new DefaultErrorHandler(), // Using concrete instance to generate error response.
            new NullLogger,
        );

        $client = $this->createClientMock();
        $input = new ReadableBuffer($unparsable);
        $output = new WritableBuffer();

        $driver->handleClient($client, $input, $output);

        self::assertStringStartsWith(\sprintf("HTTP/1.0 %d %s", $errCode, $errMsg), $output->buffer());
    }

    /**
     * @dataProvider provideUnparsableRequests
     */
    public function testBadRequestIncrementalParse(
        string $unparsable,
        int $errCode,
        string $errMsg,
    ): void {
        $driver = new Http1Driver(
            new ClosureRequestHandler($this->createCallback(0)),
            new DefaultErrorHandler(), // Using concrete instance to generate error response.
            new NullLogger,
        );

        $client = $this->createClientMock();
        $input = new ReadableIterableStream((static function () use ($unparsable) {
            for ($i = 0, $c = \strlen($unparsable); $i < $c; $i++) {
                yield $unparsable[$i];
            }
        })());

        $output = new WritableBuffer();

        $driver->handleClient($client, $input, $output);

        self::assertStringStartsWith(\sprintf("HTTP/1.0 %d %s", $errCode, $errMsg), $output->buffer());
    }

    /**
     * @dataProvider provideParsableRequests
     */
    public function testBufferedRequestParse(string $msg, array $expectations): void
    {
        $requestHandler = new ClosureRequestHandler(function (Request $req) use (&$request) {
            $request = $req;
        });

        $driver = new Http1Driver(
            $requestHandler,
            $this->createErrorHandlerMock(1),
            new NullLogger,
        );

        $input = new ReadableBuffer($msg);
        $output = new WritableBuffer();

        async(fn () => $driver->handleClient(
            $this->createClientMock(),
            $input,
            $output,
        ));

        delay(0.1); // Allow parser generator to continue.

        self::assertInstanceOf(Request::class, $request);

        $body = $request->getBody()->buffer();

        self::assertSame($expectations["protocol"], $request->getProtocolVersion(), "protocol mismatch");
        self::assertSame($expectations["method"], $request->getMethod(), "method mismatch");
        self::assertSame($expectations["uri"], $request->getUri()->getPath(), "uri mismatch");
        self::assertSame($expectations["headers"], $request->getHeaders(), "headers mismatch");
        self::assertSame($expectations["raw-headers"], $request->getHeaderPairs(), "raw headers mismatch");
        self::assertSame($expectations["body"], $body, "body mismatch");
    }

    /**
     * @dataProvider provideParsableRequests
     */
    public function testIncrementalRequestParse(string $msg, array $expectations): void
    {
        $requestHandler = new ClosureRequestHandler(function (Request $req) use (&$request) {
            $request = $req;
        });

        $driver = new Http1Driver(
            $requestHandler,
            $this->createErrorHandlerMock(1),
            new NullLogger,
        );

        $input = new ReadableIterableStream((static function () use ($msg) {
            for ($i = 0, $c = \strlen($msg); $i < $c; $i++) {
                yield $msg[$i];
            }
        })());

        $output = new WritableBuffer();

        async(fn () => $driver->handleClient(
            $this->createClientMock(),
            $input,
            $output,
        ));

        delay(0.1); // Allow parser generator to continue.

        self::assertInstanceOf(Request::class, $request);

        $body = $request->getBody()->buffer();

        $defaultPort = $request->getUri()->getScheme() === "https" ? 443 : 80;
        self::assertSame($expectations["protocol"], $request->getProtocolVersion(), "protocol mismatch");
        self::assertSame($expectations["method"], $request->getMethod(), "method mismatch");
        self::assertSame($expectations["uri"], $request->getUri()->getPath(), "uri mismatch");
        self::assertSame($expectations["headers"], $request->getHeaders(), "headers mismatch");
        self::assertSame($expectations["body"], $body, "body mismatch");
        self::assertSame(80, $request->getUri()->getPort() ?: $defaultPort);
    }

    public function testOptionsAsteriskRequest(): void
    {
        $msg = "OPTIONS * HTTP/1.1\r\nHost: localhost\r\n\r\n";
        $driver = new Http1Driver(
            new ClosureRequestHandler(function (Request $request): Response {
                self::assertSame("OPTIONS", $request->getMethod());
                self::assertSame("", $request->getUri()->getPath());

                return new Response(HttpStatus::NO_CONTENT);
            }),
            $this->createMock(ErrorHandler::class),
            new NullLogger,
        );

        $driver->handleClient(
            $this->createClientMock(),
            new ReadableBuffer($msg),
            $output = new WritableBuffer,
        );

        $output->close();
    }

    public function testIdentityBodyParseEmit(): void
    {
        $originalBody = "12345";
        $length = \strlen($originalBody);
        $msg =
            "POST /post-endpoint HTTP/1.0\r\n" .
            "Host: localhost\r\n" .
            "Cookie: cookie1=value1\r\n" .
            "Cookie: cookie2=value2\r\n" .
            "Content-Length: {$length}\r\n" .
            "\r\n" .
            $originalBody;

        $requestHandler = new ClosureRequestHandler(function (Request $req) use (&$request) {
            $request = $req;
        });

        $driver = new Http1Driver(
            $requestHandler,
            $this->createMock(ErrorHandler::class),
            new NullLogger,
        );

        $input = new ReadableIterableStream((static function () use ($msg) {
            for ($i = 0, $c = \strlen($msg); $i < $c; $i++) {
                yield $msg[$i];
            }
        })());

        $output = new WritableBuffer();

        async(fn () => $driver->handleClient(
            $this->createClientMock(),
            $input,
            $output,
        ));

        delay(0.1); // Allow parser generator to continue.

        self::assertInstanceOf(Request::class, $request);

        $body = $request->getBody()->buffer();

        self::assertSame($originalBody, $body);
    }

    /**
     * provide multiple chunk-sizes to test with.
     */
    public function chunkSizeProvider(): \Generator
    {
        for ($i = 1; $i < 11; $i++) {
            yield [$i];
        }
    }

    /**
     * @dataProvider chunkSizeProvider
     */
    public function testChunkedBodyParseEmit(int $chunkSize): void
    {
        $msg =
            "POST https://test.local:1337/post-endpoint HTTP/1.0\r\n" .
            "Host: test.local:1337\r\n" .
            "Transfer-Encoding: chunked\r\n" .
            "Cookie: cookie1=value1\r\n" .
            "Cookie: cookie2=value2\r\n" .
            "\r\n" .
            "5\r\n" .
            "woot!\r\n" .
            "4\r\n" .
            "test\r\n" .
            "0\r\n\r\n";

        $expectedBody = "woot!test";

        $requestHandler = new ClosureRequestHandler(function (Request $req) use (&$request) {
            $request = $req;
        });

        $driver = new Http1Driver(
            $requestHandler,
            $this->createMock(ErrorHandler::class),
            new NullLogger,
        );

        $input = new ReadableIterableStream((static function () use ($msg, $chunkSize) {
            foreach (\str_split($msg, $chunkSize) as $chunk) {
                yield $chunk;
            }
        })());

        $output = new WritableBuffer();

        async(fn () => $driver->handleClient(
            $this->createClientMock(),
            $input,
            $output,
        ));

        delay(0.1); // Allow parser generator to continue.

        self::assertInstanceOf(Request::class, $request);

        $body = $request->getBody()->buffer();

        self::assertSame($expectedBody, $body);
    }

    public function provideParsableRequests(): array
    {
        $return = [];

        // 0 --- basic request -------------------------------------------------------------------->

        $msg =
            "GET / HTTP/1.1" . "\r\n" .
            "Host: localhost" . "\r\n" .
            "\r\n";
        $trace = \substr($msg, 0, -2);
        $expectations = [
            "trace" => $trace,
            "protocol" => "1.1",
            "method" => "GET",
            "uri" => "/",
            "headers" => ["host" => ["localhost"]],
            "raw-headers" => [["Host", "localhost"]],
            "body" => "",
        ];

        $return[] = [$msg, $expectations];

        // 1 --- multi-headers -------------------------------------------------------------------->

        $msg =
            "POST /post-endpoint HTTP/1.0\r\n" .
            "Host: localhost:80\r\n" .
            "Cookie: cookie1\r\n" .
            "Cookie: cookie2\r\n" .
            "Content-Length: 3\r\n" .
            "\r\n" .
            "123";
        $trace = \explode("\r\n", $msg);
        \array_pop($trace);
        $trace = \implode("\r\n", $trace);

        $headers = [
            "host" => ["localhost:80"],
            "cookie" => ["cookie1", "cookie2"],
            "content-length" => ["3"],
        ];

        $rawHeaders = [
            ["Host", "localhost:80"],
            ["Cookie", "cookie1"],
            ["Cookie", "cookie2"],
            ["Content-Length", "3"],
        ];

        $expectations = [
            "trace" => $trace,
            "protocol" => "1.0",
            "method" => "POST",
            "uri" => "/post-endpoint",
            "headers" => $headers,
            "raw-headers" => $rawHeaders,
            "body" => "123",
        ];

        $return[] = [$msg, $expectations];

        // 2 --- OPTIONS request ------------------------------------------------------------------>

        $msg = "OPTIONS / HTTP/1.1\r\nHost: localhost\r\n\r\n";
        $trace = \substr($msg, 0, -2);

        $expectations = [
            "trace" => $trace,
            "protocol" => "1.1",
            "method" => "OPTIONS",
            "uri" => "/",
            "headers" => ["host" => ["localhost"]],
            "raw-headers" => [["Host", "localhost"]],
            "body" => "",
        ];

        $return[] = [$msg, $expectations];

        // 3 --- real world headers --------------------------------------------------------------->

        $trace =
            "GET /test HTTP/1.1\r\n" .
            "Host: localhost\r\n" .
            "Connection: keep-alive\r\n" .
            "User-Agent: Mozilla/5.0 (Windows NT 6.1; WOW64) AppleWebKit/537.11 (KHTML, like Gecko) Chrome/23.0.1271.97 Safari/537.11\r\n" .
            "Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8\r\n" .
            "Accept-Encoding: gzip,deflate,sdch\r\n" .
            "Accept-Language: en-US,en;q=0.8\r\n" .
            "Accept-Charset: ISO-8859-1,utf-8;q=0.7,*;q=0.3\r\n" .
            "Content-Length: 5\r\n";

        $msg = "{$trace}\r\n12345";

        $headers = [
            "host" => ["localhost"],
            "connection" => ["keep-alive"],
            "user-agent" => ["Mozilla/5.0 (Windows NT 6.1; WOW64) AppleWebKit/537.11 (KHTML, like Gecko) Chrome/23.0.1271.97 Safari/537.11"],
            "accept" => ["text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8"],
            "accept-encoding" => ["gzip,deflate,sdch"],
            "accept-language" => ["en-US,en;q=0.8"],
            "accept-charset" => ["ISO-8859-1,utf-8;q=0.7,*;q=0.3"],
            "content-length" => ["5"],
        ];

        $rawHeaders = [
            ["Host", "localhost"],
            ["Connection", "keep-alive"],
            [
                "User-Agent",
                "Mozilla/5.0 (Windows NT 6.1; WOW64) AppleWebKit/537.11 (KHTML, like Gecko) Chrome/23.0.1271.97 Safari/537.11",
            ],
            ["Accept", "text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8"],
            ["Accept-Encoding", "gzip,deflate,sdch"],
            ["Accept-Language", "en-US,en;q=0.8"],
            ["Accept-Charset", "ISO-8859-1,utf-8;q=0.7,*;q=0.3"],
            ["Content-Length", "5"],
        ];

        $expectations = [
            "trace" => $trace,
            "protocol" => "1.1",
            "method" => "GET",
            "uri" => "/test",
            "headers" => $headers,
            "raw-headers" => $rawHeaders,
            "body" => "12345",
        ];

        $return[] = [$msg, $expectations];

        // 4 --- chunked entity body -------------------------------------------------------------->

        $trace =
            "GET /test HTTP/1.1\r\n" .
            "Host: localhost\r\n" .
            "Transfer-Encoding: chunked\r\n";
        $msg = $trace .
            "\r\n" .
            "5\r\n" .
            "woot!\r\n" .
            "4\r\n" .
            "test\r\n" .
            "0\r\n\r\n";

        $headers = [
            "host" => ["localhost"],
            "transfer-encoding" => ["chunked"],
        ];

        $rawHeaders = [
            ["Host", "localhost"],
            ["Transfer-Encoding", "chunked"],
        ];

        $expectations = [
            "trace" => $trace,
            "protocol" => "1.1",
            "method" => "GET",
            "uri" => "/test",
            "headers" => $headers,
            "raw-headers" => $rawHeaders,
            "body" => "woot!test",
        ];

        $return[] = [$msg, $expectations];

        // 5 --- chunked entity body with trailer headers ----------------------------------------->

        $trace =
            "GET /test HTTP/1.1\r\n" .
            "Host: localhost\r\n" .
            "Transfer-Encoding: chunked\r\n";
        $msg = $trace .
            "\r\n" .
            "5\r\n" .
            "woot!\r\n" .
            "4\r\n" .
            "test\r\n" .
            "0\r\n" .
            "My-Trailer: 42\r\n" .
            "\r\n";

        $headers = [
            "host" => ["localhost"],
            "transfer-encoding" => ["chunked"],
        ];

        $rawHeaders = [
            ["Host", "localhost"],
            ["Transfer-Encoding", "chunked"],
        ];

        $expectations = [
            "trace" => $trace,
            "protocol" => "1.1",
            "method" => "GET",
            "uri" => "/test",
            "headers" => $headers,
            "raw-headers" => $rawHeaders,
            "body" => "woot!test",
        ];

        $return[] = [$msg, $expectations];

        // x -------------------------------------------------------------------------------------->

        return $return;
    }

    public function provideUnparsableRequests(): array
    {
        $return = [];

        // 0 -------------------------------------------------------------------------------------->

        $msg = "dajfalkjf jslfhalsdjf\r\n\r\n";
        $errCode = 400;
        $errMsg = "Bad Request: invalid request line";
        $return[] = [$msg, $errCode, $errMsg];

        // 1 -------------------------------------------------------------------------------------->

        $msg = "test   \r\n\r\n";
        $errCode = 400;
        $errMsg = "Bad Request: invalid request line";
        $return[] = [$msg, $errCode, $errMsg];

        // 2 -------------------------------------------------------------------------------------->

        $msg =
            "GET /someurl.html HTTP/1.0\r\n" .
            "Host: localhost\r\n" .
            "X-My-Header: " . \str_repeat("x", 65536) . "r\n" .
            "\r\n";
        $errCode = 431;
        $errMsg = "Bad Request: header size violation";
        $return[] = [$msg, $errCode, $errMsg];

        // 3 -------------------------------------------------------------------------------------->

        $msg =
            "GET /someurl.html HTTP/1.1\r\n" .
            "Host: \r\n" .
            " localhost\r\n" .
            "X-My-Header: 42\r\n" .
            "\r\n";
        $errCode = 400;
        $errMsg = "Bad Request: Invalid header syntax: Obsolete line folding";
        $return[] = [$msg, $errCode, $errMsg];

        // 4 -------------------------------------------------------------------------------------->

        $msg =
            "GET /someurl.html HTTP/1.1\r\n" .
            "Host: \r\n\tlocalhost\r\n" .
            "X-My-Header: 42\r\n" .
            "\r\n";
        $errCode = 400;
        $errMsg = "Bad Request: Invalid header syntax: Obsolete line folding";
        $return[] = [$msg, $errCode, $errMsg];

        // 5 -------------------------------------------------------------------------------------->

        $msg =
            "GET /someurl.html HTTP/1.0\r\n" .
            "Host: localhost\r\n" .
            "X-My-Header: \x01\x02\x03 42\r\n" .
            "\r\n";
        $errCode = 400;
        $errMsg = "Bad Request: Invalid header syntax";
        $return[] = [$msg, $errCode, $errMsg];

        // 6 -------------------------------------------------------------------------------------->

        $msg =
            "GET  HTTP/1.1\r\n" .
            "Host: localhost\r\n" .
            "\r\n";
        $errCode = 400;
        $errMsg = "Bad Request: invalid request line";
        $return[] = [$msg, $errCode, $errMsg];

        // 7 -------------------------------------------------------------------------------------->

        $msg =
            "GET http://localhost/ HTTP/1.1\r\n" .
            "Host: mis-matched.host\r\n" .
            "\r\n";
        $errCode = 400;
        $errMsg = "Bad Request: target host mis-matched to host header";
        $return[] = [$msg, $errCode, $errMsg];

        // 8 -------------------------------------------------------------------------------------->

        $msg =
            "CONNECT localhost/path HTTP/1.1\r\n" .
            "Host: localhost\r\n" .
            "\r\n";
        $errCode = 400;
        $errMsg = "Bad Request: invalid connect target";
        $return[] = [$msg, $errCode, $errMsg];

        // 9 -------------------------------------------------------------------------------------->

        $msg =
            "GET localhost:1337 HTTP/1.1\r\n" .
            "Host: localhost:1337\r\n" .
            "\r\n";
        $errCode = 400;
        $errMsg = "Bad Request: authority-form only valid for CONNECT requests";
        $return[] = [$msg, $errCode, $errMsg];

        // 10 ------------------------------------------------------------------------------------->

        $msg =
            "GET / HTTP/1.1\r\n" .
            "Host: http://localhost:1337\r\n" .
            "\r\n";
        $errCode = 400;
        $errMsg = "Bad Request: invalid host header";
        $return[] = [$msg, $errCode, $errMsg];

        // 11 --- HTTP/1.0 with header folding ----------------------------------------------------->

        $trace =
            "GET /someurl.html HTTP/1.0\r\n" .
            "Host: \r\n" .
            " localhost\r\n" .
            "X-My-Header: 42\r\n" .
            "\r\n";
        $msg = $trace . "\r\n";
        $errCode = 400;
        $errMsg = "Bad Request: Invalid header syntax: Obsolete line folding";

        $return[] = [$msg, $errCode, $errMsg];

        // x -------------------------------------------------------------------------------------->

        return $return;
    }

    /**
     * @dataProvider provideUpgradeBodySizeData
     */
    public function testUpgradeBodySizeContentLength(string $data, string $payload): void
    {
        $requestHandler = new ClosureRequestHandler(function (Request $req) use (&$request, &$body, $payload) {
            $request = $req;

            $body = $req->getBody();
            $body->increaseSizeLimit(\strlen($payload));

            $body = $request->getBody()->buffer();
        });

        $driver = new Http1Driver(
            $requestHandler,
            $this->createMock(ErrorHandler::class),
            new NullLogger,
            bodySizeLimit: 4,
        );

        async(fn () => $driver->handleClient(
            $this->createClientMock(),
            new ReadableBuffer($data),
            new WritableBuffer(),
        ));

        delay(0.1); // Allow parser generator to continue.

        self::assertInstanceOf(Request::class, $request);
        self::assertSame($payload, $body);
    }

    public function provideUpgradeBodySizeData()
    {
        $body = "abcdefghijklmnopqrstuvwxyz";

        $payload = $body;
        $data = "POST / HTTP/1.1\r\nHost:localhost\r\nConnection: keep-alive\r\nContent-Length: 26\r\n\r\n$payload";
        $return[] = [$data, $body];

        $payload = "2\r\nab\r\n3\r\ncde\r\n5\r\nfghij\r\n10\r\nklmnopqrstuvwxyz\r\n0\r\n\r\n";
        $data = "POST / HTTP/1.1\r\nHost:localhost\r\nConnection: keep-alive\r\nTransfer-Encoding: chunked\r\n\r\n$payload";
        $return[] = [$data, $body];

        return $return;
    }

    public function testClientDisconnectsDuringBufferingWithSizeLimit(): void
    {
        $requestHandler = new ClosureRequestHandler(function (Request $req) use (&$request, &$exception) {
            $request = $req;

            $body = $req->getBody();
            $body->increaseSizeLimit(3);

            try {
                $request->getBody()->buffer();
            } catch (ClientException $exception) {
            }
        });

        $driver = new Http1Driver(
            $requestHandler,
            $this->createMock(ErrorHandler::class),
            new NullLogger,
            bodySizeLimit: 1,
        );

        async(fn () => $driver->handleClient(
            $this->createClientMock(),
            new ReadableBuffer("POST / HTTP/1.1\r\nHost:localhost\r\nConnection: keep-alive\r\nContent-Length: 3\r\n\r\nab"),
            new WritableBuffer(),
        ));

        delay(0.1); // Allow parser generator to continue.

        self::assertInstanceOf(Request::class, $request);
        self::assertInstanceOf(ClientException::class, $exception);
    }

    public function testPipelinedRequests(): void
    {
        [$payloads, $results] = \array_map(null, ...$this->provideUpgradeBodySizeData());

        $responses = 0;

        $requestHandler = new ClosureRequestHandler(function (Request $req) use (&$request, &$responses) {
            $request = $req;
            $responses++;
        });

        $driver = new Http1Driver(
            $requestHandler,
            $this->createMock(ErrorHandler::class),
            new NullLogger,
        );

        async(fn () => $driver->handleClient(
            $this->createClientMock(),
            new ReadableBuffer($payloads[0] . $payloads[1] . $payloads[0]),
            new WritableBuffer(),
        ));

        delay(0.01); // Allow parser generator to continue.

        self::assertInstanceOf(Request::class, $request);

        self::assertSame($results[0], $request->getBody()->buffer());

        delay(0.01); // Allow parser generator to continue.

        self::assertInstanceOf(Request::class, $request);

        self::assertSame($results[1], $request->getBody()->buffer());

        $request = new Request($this->createClientMock(), "GET", Uri\Http::new("/"));

        delay(0.01); // Allow parser generator to continue.

        self::assertInstanceOf(Request::class, $request);

        self::assertSame($results[0], $request->getBody()->buffer());

        $request = new Request($this->createClientMock(), "POST", Uri\Http::new("/"));

        self::assertSame(3, $responses);
    }

    public function verifyWrite(string $input, int $status, array $headers, string $data): void
    {
        $actualBody = "";
        $stream = $this->createMock(Stream::class);
        $request = $this->createMockClientRequest($stream, "/");
        $parser = new Http1Parser(
            $request,
            $stream,
            static function (string $chunk) use (&$actualBody): Future {
                $actualBody .= $chunk;
                return Future::complete();
            },
            new NullCancellation(),
            $this->createCallback(0),
        );

        $response = $parser->parse($input);
        while (!$parser->isComplete()) {
            $parser->parse($input);
        }

        $responseHeaders = $response->getHeaders();
        unset($responseHeaders['date']);

        self::assertEquals($status, $response->getStatus());
        self::assertEquals($headers, $responseHeaders);
        self::assertEquals($data, $actualBody);
    }

    private function createMockClientRequest(Stream $stream, string $uri): ClientRequest
    {
        $request = new ClientRequest($uri);

        $eventListener = events();
        $eventListener->requestStart($request);
        $eventListener->connectionAcquired($request, $this->createMock(Connection::class), 1);
        $eventListener->requestHeaderStart($request, $stream);
        $eventListener->requestHeaderEnd($request, $stream);
        $eventListener->requestBodyStart($request, $stream);
        $eventListener->requestBodyEnd($request, $stream);

        return $request;
    }

    public function testWrite(): void
    {
        $requestHandler = new ClosureRequestHandler(function (Request $req) use (&$request) {
            $request = $req;

            $queue = new Queue;

            $response = new Response(
                HttpStatus::OK,
                ["test" => ["successful"]],
                new ReadableIterableStream($queue->pipe())
            );
            $response->push("/foo");

            foreach (\str_split("foobar") as $c) {
                $queue->pushAsync($c)->ignore();
            }
            $queue->complete();

            return $response;
        });

        $driver = new Http1Driver(
            $requestHandler,
            $this->createMock(ErrorHandler::class),
            new NullLogger,
            connectionTimeout: 60,
        );

        $output = new WritableBuffer;

        async(fn () => $driver->handleClient(
            $this->createClientMock(),
            new ReadableBuffer("GET / HTTP/1.1\r\nHost: test.local\r\n\r\n"),
            $output,
        ));

        delay(0.1);

        self::assertTrue($output->isWritable());
        self::assertFalse($output->isClosed());

        $output->close();

        $this->verifyWrite($output->buffer(), 200, [
            "test" => ["successful"],
            "link" => ["</foo>; rel=preload"],
            "connection" => ["keep-alive"],
            "keep-alive" => ["timeout=60"],
            "transfer-encoding" => ["chunked"],
        ], "foobar");
    }

    /** @dataProvider provideWriteResponses */
    public function testResponseWrite(
        string $statusLine,
        Response $response,
        string $expectedRegexp,
        bool $expectedClosed
    ): void {
        $driver = new Http1Driver(
            new ClosureRequestHandler(function () use ($response) {
                return $response;
            }),
            $this->createMock(ErrorHandler::class),
            new NullLogger,
            connectionTimeout: 60,
        );

        $output = new WritableBuffer;

        async(fn () => $driver->handleClient(
            $this->createClientMock(),
            new ReadableBuffer("$statusLine\r\nHost: test.local\r\n\r\n"),
            $output,
        ));

        delay(0.1);

        self::assertSame($output->isClosed(), $expectedClosed);

        if (!$output->isClosed()) {
            $output->end();
        }

        self::assertMatchesRegularExpression('#' . $expectedRegexp . '#i', $output->buffer());
    }

    public function provideWriteResponses(): array
    {
        $data = [
            [
                "HEAD / HTTP/1.1",
                new Response(HttpStatus::OK, [], new ReadableBuffer),
                "HTTP/1.1 200 OK\r\nconnection: keep-alive\r\nkeep-alive: timeout=\d{2}\r\ndate: .* GMT\r\ntransfer-encoding: chunked\r\n\r\n",
                false,
            ],
            [
                "GET / HTTP/1.1",
                new Response(
                    HttpStatus::OK,
                    [],
                    new ReadableBuffer,
                    new Trailers(Future::complete(['test' => 'value']), ['test'])
                ),
                "HTTP/1.1 200 OK\r\nconnection: keep-alive\r\nkeep-alive: timeout=60\r\ndate: .* GMT\r\ntrailer: test\r\ntransfer-encoding: chunked\r\n\r\n0\r\ntest: value\r\n\r\n",
                false,
            ],
            [
                "GET / HTTP/1.1",
                new Response(HttpStatus::OK, ["content-length" => "0"], new ReadableBuffer),
                "HTTP/1.1 200 OK\r\ncontent-length: 0\r\nconnection: keep-alive\r\nkeep-alive: timeout=60\r\ndate: .* GMT\r\n\r\n",
                false,
            ],
            [
                "GET / HTTP/1.0",
                new Response(HttpStatus::OK, [], new ReadableBuffer),
                "HTTP/1.0 200 OK\r\nconnection: close\r\ndate: .* GMT\r\n\r\n",
                true,
            ],
            [
                "GET / HTTP/1.1",
                new Response(HttpStatus::NO_CONTENT, ["x-custom" => "1"], new ReadableBuffer),
                "^HTTP/1.1 204 No Content\r\nx-custom: 1\r\nconnection: keep-alive\r\nkeep-alive: timeout=60\r\ndate: .* GMT\r\n\r\n$",
                false,
            ],
            [
                "GET / HTTP/1.1",
                new Response(HttpStatus::NOT_MODIFIED, ["etag" => "\"abc\""], new ReadableBuffer("ignored")),
                "^HTTP/1.1 304 Not Modified\r\netag: \"abc\"\r\nconnection: keep-alive\r\nkeep-alive: timeout=60\r\ndate: .* GMT\r\n\r\n$",
                false,
            ],
        ];

        delay(0.1); // Tick event loop to complete the Trailers future.

        return $data;
    }

    public function testBodylessResponseDoesNotDesyncConnection(): void
    {
        $driver = new Http1Driver(
            new ClosureRequestHandler(function (Request $request): Response {
                if ($request->getUri()->getPath() === "/first") {
                    return new Response(HttpStatus::NO_CONTENT, ["x-custom" => "1"]);
                }

                return new Response(HttpStatus::OK, [], "second");
            }),
            $this->createMock(ErrorHandler::class),
            new NullLogger,
            connectionTimeout: 60,
        );

        $output = new WritableBuffer;

        async(fn () => $driver->handleClient(
            $this->createClientMock(),
            new ReadableBuffer(
                "GET /first HTTP/1.1\r\nHost: test.local\r\n\r\n" .
                "GET /second HTTP/1.1\r\nHost: test.local\r\n\r\n"
            ),
            $output,
        ));

        delay(0.1);

        $output->close();

        // The next response must start right after the header section of the bodyless one;
        // a stray chunk terminator in between desyncs clients which stop reading at the headers.
        self::assertMatchesRegularExpression(
            "#^HTTP/1.1 204 No Content\r\n(?:[^\r]+\r\n)+\r\nHTTP/1.1 200 OK\r\n#",
            $output->buffer(),
        );
    }

    public function testMalformedChunk(): void
    {
        $driver = new Http1Driver(
            new ClosureRequestHandler(function (Request $request) use (&$exception): Response {
                $body = $request->getBody()->buffer();
                return new Response(body: $body);
            }),
            $this->createMock(ErrorHandler::class),
            new NullLogger,
        );

        $output = new WritableBuffer;

        async(fn () => $driver->handleClient(
            $this->createClientMock(),
            new ReadableBuffer(
                "POST /first HTTP/1.1\r\n" .
                "Host: 127.0.0.1\r\n" .
                "Connection: keep-alive\r\n" .
                "Transfer-Encoding: chunked\r\n" .
                "\r\n" .
                "3\r\n" .   // chunk size = 3
                "abc" .     // 3 bytes of chunk data
                "AB" .      // malformed delimiter (0x41 0x42) instead of CRLF (0x0D 0x0A)
                "0\r\n" .   // terminal chunk
                "\r\n" .
                "GET /admin HTTP/1.1\r\n" .
                "Host: 127.0.0.1\r\n" .
                "Connection: close\r\n" .
                "\r\n"
            ),
            $output,
        ));

        delay(0.1);

        $output->close();

        self::assertStringStartsWith("HTTP/1.0 400 Bad Request\r\n", $output->buffer());
    }

    public function testWriteAbortAfterHeaders(): void
    {
        $driver = new Http1Driver(
            new ClosureRequestHandler(fn () => new Response()),
            $this->createMock(ErrorHandler::class),
            new NullLogger,
        );

        $output = new WritableBuffer();

        async(fn () => $driver->handleClient(
            $this->createClientMock(),
            new ReadableBuffer("GET / HTTP/1.0\r\nHost: localhost\r\nConnection: close\r\n\r\n"),
            $output,
        ));

        delay(0.1);

        self::assertFalse($output->isWritable());
        self::assertStringStartsWith("HTTP/1.0 200 OK\r\n", $output->buffer());
    }

    public function testHttp2Upgrade(): void
    {
        $settings = \strtr(\base64_encode(\pack("nN", 1, 1)), "+/", "-_");
        $payload = "GET /path HTTP/1.1\r\n" .
            "Host: foo.bar\r\n" .
            "Connection: upgrade\r\n" .
            "Upgrade: h2c\r\n" .
            "http2-settings: $settings\r\n" .
            "\r\n";

        $requestHandler = new ClosureRequestHandler(function (Request $req) use (&$request) {
            $request = $req;
            delay(0.1); // Add delay so response is not yet written to output buffer when checking for equality.
            return new Response;
        });

        $driver = new Http1Driver(
            $requestHandler,
            $this->createMock(ErrorHandler::class),
            new NullLogger,
            allowHttp2Upgrade: true,
        );

        $driver->handleClient(
            $this->createClientMock(),
            new ReadableBuffer($payload),
            $buffer = new WritableBuffer(),
        );

        $expected = [
            "HTTP/1.1 101 Switching Protocols",
            "connection: upgrade",
            "upgrade: h2c",
            "",
            Http2DriverTest::packFrame(\pack(
                "nNnNnNnN",
                Http2Parser::INITIAL_WINDOW_SIZE,
                Http2Driver::DEFAULT_WINDOW_SIZE,
                Http2Parser::MAX_CONCURRENT_STREAMS,
                Http2Driver::DEFAULT_CONCURRENT_STREAM_LIMIT,
                Http2Parser::MAX_HEADER_LIST_SIZE,
                HttpDriver::DEFAULT_HEADER_SIZE_LIMIT,
                Http2Parser::MAX_FRAME_SIZE,
                Http2Driver::DEFAULT_MAX_FRAME_SIZE
            ), Http2Parser::SETTINGS, Http2Parser::NO_FLAG)
            . Http2DriverTest::packFrame("", Http2Parser::SETTINGS, Http2Parser::ACK)
            . Http2DriverTest::packFrame(\pack("NN", 1, 0), Http2Parser::GOAWAY, Http2Parser::NO_FLAG)
        ];

        $expectedStr = \implode("\r\n", $expected);
        self::assertSame($expectedStr, $buffer->buffer());
        self::assertSame("foo.bar", $request->getUri()->getHost());
        self::assertSame("/path", $request->getUri()->getPath());
        self::assertSame("2", $request->getProtocolVersion());
    }

    public function testNativeHttp2(): void
    {
        $requestHandler = new ClosureRequestHandler(function (Request $req) use (&$request) {
            $request = $req;
        });

        $driver = new Http1Driver(
            $requestHandler,
            $this->createMock(ErrorHandler::class),
            new NullLogger,
            allowHttp2Upgrade: true,
        );

        $output = new WritableBuffer;

        $driver->handleClient(
            $this->createClientMock(),
            new ReadableBuffer("PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n"),
            $output,
        );

        $expected = Http2DriverTest::packFrame(\pack(
            "nNnNnNnN",
            Http2Parser::INITIAL_WINDOW_SIZE,
            Http2Driver::DEFAULT_WINDOW_SIZE,
            Http2Parser::MAX_CONCURRENT_STREAMS,
            Http2Driver::DEFAULT_CONCURRENT_STREAM_LIMIT,
            Http2Parser::MAX_HEADER_LIST_SIZE,
            HttpDriver::DEFAULT_HEADER_SIZE_LIMIT,
            Http2Parser::MAX_FRAME_SIZE,
            Http2Driver::DEFAULT_MAX_FRAME_SIZE
        ), Http2Parser::SETTINGS, Http2Parser::NO_FLAG)
        . Http2DriverTest::packFrame(\pack("NN", 0, 0), Http2Parser::GOAWAY, Http2Parser::NO_FLAG);

        $this->assertSame($expected, $output->buffer());
    }

    public function testExpect100Continue(): void
    {
        $requestHandler = new ClosureRequestHandler(function (Request $req) use (&$request) {
            $request = $req;

            return new Response();
        });

        $driver = new Http1Driver(
            $requestHandler,
            $this->createMock(ErrorHandler::class),
            new NullLogger,
        );

        $message = "POST / HTTP/1.1\r\n" .
            "Host: localhost\r\n" .
            "Content-Length: 10\r\n" .
            "Expect: 100-continue\r\n" .
            "\r\n";

        $output = new WritableBuffer();

        async(fn () => $driver->handleClient(
            $this->createClientMock(),
            new ReadableBuffer($message),
            $output,
        ));

        delay(0.1);

        $output->close();

        /** @var Request $request */
        self::assertInstanceOf(Request::class, $request);
        self::assertSame("POST", $request->getMethod());
        self::assertSame("100-continue", $request->getHeader("expect"));

        self::assertStringStartsWith("HTTP/1.1 100 Continue\r\n\r\nHTTP/1.1 200 OK\r\n", $output->buffer());
    }

    public function testTrailerHeaders(): void
    {
        $requestHandler = new ClosureRequestHandler(function (Request $req) use (&$request) {
            $request = $req;
        });

        $driver = new Http1Driver(
            $requestHandler,
            $this->createMock(ErrorHandler::class),
            new NullLogger,
        );

        $message =
            "GET /test HTTP/1.1\r\n" .
            "Host: localhost\r\n" .
            "Transfer-Encoding: chunked\r\n" .
            "Trailer: My-Trailer\r\n" . // Note that Trailer is optional (RFC7230, section 4.4).
            "\r\n" .
            "c\r\n" .
            "Body Content\r\n" .
            "0\r\n" .
            "My-Trailer: 42\r\n" .
            "\r\n";

        async(fn () => $driver->handleClient(
            $this->createClientMock(),
            new ReadableBuffer($message),
            new WritableBuffer(),
        ));

        delay(0.1); // Allow parser generator to continue.

        self::assertInstanceOf(Request::class, $request);

        $body = $request->getBody()->buffer();

        self::assertSame("Body Content", $body);

        $trailers = $request->getTrailers()->await();

        self::assertInstanceOf(HttpMessage::class, $trailers);
        self::assertSame("42", $trailers->getHeader("My-Trailer"));
    }

    public function testSwitchingProtocolsUpgrade(): void
    {
        $requestHandler = new ClosureRequestHandler(function (Request $req) use (&$request): Response {
            $request = $req;
            $response = new Response();
            $response->upgrade($this->createCallback(1, expectArgs: [self::isInstanceOf(UpgradedSocket::class)]));
            return $response;
        });

        $driver = new Http1Driver(
            $requestHandler,
            $this->createMock(ErrorHandler::class),
            new NullLogger,
        );

        $message = "GET / HTTP/1.1\r\n" .
            "Host: localhost\r\n" .
            "Connection: upgrade\r\n" .
            "Upgrade: test\r\n" .
            "\r\n";

        $output = new WritableBuffer();

        async(fn () => $driver->handleClient(
            $this->createClientMock(),
            new ReadableBuffer($message),
            $output,
        ));

        delay(0.1); // Allow parser generator to continue.

        $output->close();

        /** @var Request $request */
        self::assertInstanceOf(Request::class, $request);
        self::assertSame("GET", $request->getMethod());
        self::assertSame("upgrade", $request->getHeader("connection"));
        self::assertSame("test", $request->getHeader("upgrade"));

        self::assertStringStartsWith("HTTP/1.1 101 Switching Protocols\r\n", $output->buffer());
    }

    public function testClientClosedWhenConnectionEnds(): void
    {
        $driver = new Http1Driver(
            new ClosureRequestHandler(fn () => new Response(HttpStatus::OK, body: 'Hello World!')),
            $this->createMock(ErrorHandler::class),
            new NullLogger,
        );

        $client = $this->createClientMock();
        $client->expects(self::once())
            ->method('close');

        $output = new WritableBuffer();

        $driver->handleClient(
            $client,
            new ReadableBuffer("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n"),
            $output,
        );

        delay(0.1); // Allow the driver to clean up after the connection ends.

        $output->close();

        self::assertStringStartsWith("HTTP/1.1 200 OK\r\n", $output->buffer());
    }

    public function testUpgradedClientNotClosed(): void
    {
        $requestHandler = new ClosureRequestHandler(function (): Response {
            $response = new Response(HttpStatus::SWITCHING_PROTOCOLS);
            $response->upgrade($this->createCallback(1));
            return $response;
        });

        $driver = new Http1Driver(
            $requestHandler,
            $this->createMock(ErrorHandler::class),
            new NullLogger,
        );

        $client = $this->createClientMock();
        $client->expects(self::never())
            ->method('close');

        $message = "GET / HTTP/1.1\r\n" .
            "Host: localhost\r\n" .
            "Connection: upgrade\r\n" .
            "Upgrade: test\r\n" .
            "\r\n";

        $output = new WritableBuffer();

        $driver->handleClient($client, new ReadableBuffer($message), $output);

        delay(0.1); // Allow the driver to clean up after handing the socket to the upgrade handler.

        $output->close();

        self::assertStringStartsWith("HTTP/1.1 101 Switching Protocols\r\n", $output->buffer());
    }

    public function testTimeoutSuspendedDuringRequestHandler(): void
    {
        $handled = false;
        $requestHandler = new ClosureRequestHandler(function () use (&$handled): Response {
            delay(2);
            $handled = true;
            return new Response(HttpStatus::ACCEPTED, body: 'Hello World!');
        });

        $driver = new Http1Driver(
            $requestHandler,
            $this->createMock(ErrorHandler::class),
            new NullLogger,
            connectionTimeout: 1,
        );

        $client = $this->createClientMock();
        $client->expects(self::once())
            ->method('close')
            ->willReturnCallback(function () use (&$handled): void {
                self::assertTrue($handled, 'Client closed while the request handler was running');
            });

        $output = new WritableBuffer();

        $driver->handleClient(
            $client,
            new ReadableBuffer("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n"),
            $output,
        );

        delay(0.1); // Allow the driver to clean up after the connection ends.

        $output->close();

        self::assertStringStartsWith('HTTP/1.1 202', $output->buffer());
    }

    public function testShutdownDuringRequestRead(): void
    {
        $driver = new Http1Driver(
            new ClosureRequestHandler(fn () => self::fail('Request handler not expected to be called')),
            $this->createMock(ErrorHandler::class),
            new NullLogger,
        );

        $input = new Queue();
        $input->pushAsync(
            // Insufficient request headers
            "POST /post HTTP/1.1\r\n" .
            "Host: localhost\r\n" .
            "Content-Length: 100\r\n"
        );

        $output = new WritableBuffer();

        async(fn () => $driver->handleClient(
            $this->createClientMock(),
            new ReadableIterableStream($input->iterate()),
            $output,
        ));

        delay(0.1); // Allow parser generator to run.

        $driver->stop();

        delay(0.1); // Give time for cancellation to be processed.

        $input->complete();
        $output->close();

        self::assertStringStartsWith('HTTP/1.0 503', $output->buffer());
    }

    /**
     * @return array{Request|null, string} The request received by the request handler and the written output.
     */
    private function handleRequestWithUriFactory(
        string $msg,
        ?RequestUriFactory $requestUriFactory = null,
        bool $allowHttp2Upgrade = false,
    ): array {
        $request = null;

        $driver = new Http1Driver(
            new ClosureRequestHandler(function (Request $req) use (&$request): Response {
                $request = $req;

                return new Response(HttpStatus::NO_CONTENT);
            }),
            new DefaultErrorHandler(), // Using concrete instance to generate error response.
            new NullLogger,
            allowHttp2Upgrade: $allowHttp2Upgrade,
            requestUriFactory: $requestUriFactory,
        );

        $driver->handleClient(
            $this->createClientMock(),
            new ReadableBuffer($msg),
            $output = new WritableBuffer,
        );

        if (!$output->isClosed()) {
            $output->close();
        }

        return [$request, $output->buffer()];
    }

    public function provideDefaultRequestUriCases(): iterable
    {
        yield 'malformed target with space' => [
            "GET /a b HTTP/1.1\r\nHost: localhost\r\n\r\n",
            null,
            "Bad Request: invalid request line",
        ];

        yield 'host with space' => [
            "GET / HTTP/1.1\r\nHost: exa mple\r\n\r\n",
            null,
            "Bad Request: invalid host header",
        ];

        yield 'unterminated IPv6 host' => [
            "GET / HTTP/1.1\r\nHost: [::1\r\n\r\n",
            null,
            "Bad Request: invalid host header",
        ];

        yield 'non-ASCII host' => [
            "GET / HTTP/1.1\r\nHost: bücher.example\r\n\r\n",
            null,
            "Bad Request: invalid host header",
        ];

        yield 'invalid IPv6 host rejected by league/uri' => [
            "GET / HTTP/1.1\r\nHost: [1::2::3]\r\n\r\n",
            null,
            "Bad Request: invalid target",
        ];

        yield 'IPv6 host with port' => [
            "GET /foo?bar HTTP/1.1\r\nHost: [::1]:8080\r\n\r\n",
            "http://[::1]:8080/foo?bar",
            null,
        ];

        yield 'absolute-form matching host' => [
            "GET http://localhost:8080/foo?bar HTTP/1.1\r\nHost: localhost:8080\r\n\r\n",
            "http://localhost:8080/foo?bar",
            null,
        ];

        // league/uri omits the default port, so it never matches the port of the local address.
        yield 'absolute-form with default port' => [
            "GET http://localhost/foo HTTP/1.1\r\nHost: localhost\r\n\r\n",
            null,
            "Bad Request: target host mis-matched to host header",
        ];

        yield 'absolute-form mismatching host' => [
            "GET http://example.com:8080/foo HTTP/1.1\r\nHost: localhost:8080\r\n\r\n",
            null,
            "Bad Request: target host mis-matched to host header",
        ];

        yield 'absolute-form without path' => [
            "GET http://localhost:8080 HTTP/1.1\r\nHost: localhost:8080\r\n\r\n",
            null,
            "Bad Request: no request path provided in target",
        ];

        yield 'asterisk-form' => [
            "OPTIONS * HTTP/1.1\r\nHost: localhost\r\n\r\n",
            "http://localhost",
            null,
        ];

        yield 'authority-form' => [
            "CONNECT example.com:443 HTTP/1.1\r\nHost: example.com:443\r\n\r\n",
            "//example.com:443",
            null,
        ];
    }

    /**
     * @dataProvider provideDefaultRequestUriCases
     */
    public function testDefaultRequestUriFactory(string $msg, ?string $expectedUri, ?string $expectedError): void
    {
        [$request, $output] = $this->handleRequestWithUriFactory($msg);

        if ($expectedError !== null) {
            self::assertNull($request);
            self::assertStringStartsWith("HTTP/1.0 400 $expectedError", $output);
            return;
        }

        self::assertInstanceOf(Request::class, $request);
        self::assertInstanceOf(Uri\Http::class, $request->getUri());
        self::assertSame($expectedUri, (string) $request->getUri());
    }

    public function testDefaultRequestUriFactoryInvalidPercentEncoding(): void
    {
        // Whether league/uri rejects or re-encodes "%zz" depends on its version, so compare to league/uri directly.
        try {
            $expectedUri = (string) Uri\Http::fromComponents([
                "scheme" => "http",
                "host" => "localhost",
                "port" => 80,
                "path" => "/%zz",
                "query" => null,
            ]);
        } catch (Uri\Contracts\UriException) {
            $expectedUri = null;
        }

        [$request, $output] = $this->handleRequestWithUriFactory("GET /%zz HTTP/1.1\r\nHost: localhost\r\n\r\n");

        if ($expectedUri === null) {
            self::assertNull($request);
            self::assertStringStartsWith("HTTP/1.0 400 Bad Request: invalid target", $output);
            return;
        }

        self::assertInstanceOf(Request::class, $request);
        self::assertSame($expectedUri, (string) $request->getUri());
    }

    public function provideRequestUriFactoryCalls(): iterable
    {
        yield 'origin-form' => [
            "GET /foo?bar#baz HTTP/1.1\r\nHost: localhost\r\n\r\n",
            ['createFromComponents', ["http", "localhost", 80, "/foo", "bar"]],
            "http://localhost/foo?bar",
        ];

        yield 'asterisk-form' => [
            "OPTIONS * HTTP/1.1\r\nHost: localhost:8080\r\n\r\n",
            ['createFromComponents', ["http", "localhost", 8080, null, null]],
            "http://localhost:8080",
        ];

        yield 'absolute-form' => [
            "GET http://localhost:8080/foo HTTP/1.1\r\nHost: localhost:8080\r\n\r\n",
            ['createFromString', ["http://localhost:8080/foo"]],
            "http://localhost:8080/foo",
        ];

        yield 'authority-form' => [
            "CONNECT example.com:443 HTTP/1.1\r\nHost: example.com:443\r\n\r\n",
            ['createFromComponents', [null, "example.com", 443, null, null]],
            "//example.com:443",
        ];
    }

    /**
     * @dataProvider provideRequestUriFactoryCalls
     */
    public function testRequestUriFactoryIsUsed(string $msg, array $expectedCall, string $expectedUri): void
    {
        $requestUriFactory = new SpyRequestUriFactory();

        [$request] = $this->handleRequestWithUriFactory($msg, $requestUriFactory);

        self::assertSame([$expectedCall], $requestUriFactory->calls);
        self::assertInstanceOf(Request::class, $request);
        self::assertSame($expectedUri, (string) $request->getUri());
    }

    public function testRequestUriFactoryInvalidRequestUriException(): void
    {
        $requestUriFactory = new SpyRequestUriFactory(throw: true);

        [$request, $output] = $this->handleRequestWithUriFactory(
            "GET /foo HTTP/1.1\r\nHost: localhost\r\n\r\n",
            $requestUriFactory,
        );

        self::assertNull($request);
        self::assertCount(1, $requestUriFactory->thrown);
        self::assertStringStartsWith("HTTP/1.0 400 Bad Request: invalid target", $output);
    }

    public function testRequestUriFactoryIsUsedAfterHttp2Upgrade(): void
    {
        $requestUriFactory = new SpyRequestUriFactory();

        $settings = \strtr(\base64_encode(\pack("nN", 1, 1)), "+/", "-_");
        $payload = "GET /path HTTP/1.1\r\n" .
            "Host: foo.bar\r\n" .
            "Connection: upgrade\r\n" .
            "Upgrade: h2c\r\n" .
            "http2-settings: $settings\r\n" .
            "\r\n" .
            Http2DriverTest::packHeader([
                ":authority" => ["foo.bar"],
                ":path" => ["/h2"],
                ":scheme" => ["http"],
                ":method" => ["GET"],
            ], stream: 3);

        $this->handleRequestWithUriFactory($payload, $requestUriFactory, allowHttp2Upgrade: true);

        self::assertSame([
            ['createFromComponents', ["http", "foo.bar", 80, "/path", null]], // HTTP/1.1 upgrade request
            ['createFromComponents', ["http", "foo.bar", 80, "/h2", null]], // HTTP/2 request on stream 3
        ], $requestUriFactory->calls);
    }

    public function testRequestUriFactoryIsUsedWithNativeHttp2(): void
    {
        $requestUriFactory = new SpyRequestUriFactory();

        $payload = Http2Parser::PREFACE . Http2DriverTest::packHeader([
            ":authority" => ["localhost"],
            ":path" => ["/h2"],
            ":scheme" => ["http"],
            ":method" => ["GET"],
        ]);

        $this->handleRequestWithUriFactory($payload, $requestUriFactory, allowHttp2Upgrade: true);

        self::assertSame([
            ['createFromComponents', ["http", "localhost", 80, "/h2", null]],
        ], $requestUriFactory->calls);
    }
}
