<?php declare(strict_types=1);

namespace Amp\Http\Server\Test\Driver;

use Amp\ByteStream\ReadableBuffer;
use Amp\ByteStream\WritableBuffer;
use Amp\Http\Http2\Http2Parser;
use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Driver\DefaultHttpDriverFactory;
use Amp\Http\Server\Driver\Http1Driver;
use Amp\Http\Server\Driver\Http2Driver;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Socket\TlsInfo;
use Psr\Log\NullLogger;

class DefaultHttpDriverFactoryTest extends HttpDriverTest
{
    public function testRequestUriFactoryIsPassedToHttp1Driver(): void
    {
        $requestUriFactory = new SpyRequestUriFactory();
        $factory = new DefaultHttpDriverFactory(new NullLogger, requestUriFactory: $requestUriFactory);

        $client = $this->createClientMock();

        $driver = $factory->createHttpDriver(
            new ClosureRequestHandler(fn () => new Response),
            new DefaultErrorHandler(),
            $client,
        );

        self::assertInstanceOf(Http1Driver::class, $driver);

        $driver->handleClient(
            $client,
            new ReadableBuffer("GET /foo HTTP/1.1\r\nHost: localhost\r\n\r\n"),
            new WritableBuffer,
        );

        self::assertSame([
            ['createFromComponents', ["http", "localhost", 80, "/foo", null]],
        ], $requestUriFactory->calls);
    }

    public function testRequestUriFactoryIsPassedToHttp2Driver(): void
    {
        $requestUriFactory = new SpyRequestUriFactory();
        $factory = new DefaultHttpDriverFactory(new NullLogger, requestUriFactory: $requestUriFactory);

        $client = $this->createClientMock();
        $client->method('getTlsInfo')
            ->willReturn(TlsInfo::fromMetaData([
                'protocol' => 'TLSv1.3',
                'cipher_name' => 'TLS_AES_256_GCM_SHA384',
                'cipher_bits' => 256,
                'cipher_version' => 'TLSv1.3',
                'alpn_protocol' => 'h2',
            ], []));

        $driver = $factory->createHttpDriver(
            new ClosureRequestHandler(fn () => new Response),
            new DefaultErrorHandler(),
            $client,
        );

        self::assertInstanceOf(Http2Driver::class, $driver);

        $driver->handleClient(
            $client,
            new ReadableBuffer(Http2Parser::PREFACE . Http2DriverTest::packHeader([
                ":authority" => ["localhost"],
                ":path" => ["/foo"],
                ":scheme" => ["https"],
                ":method" => ["GET"],
            ])),
            new WritableBuffer,
        );

        self::assertSame([
            ['createFromComponents', ["https", "localhost", 80, "/foo", null]],
        ], $requestUriFactory->calls);
    }
}
