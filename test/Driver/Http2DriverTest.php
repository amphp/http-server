<?php declare(strict_types=1);

namespace Amp\Http\Server\Test\Driver;

use Amp\ByteStream\BufferedReader;
use Amp\ByteStream\Pipe;
use Amp\ByteStream\ReadableBuffer;
use Amp\ByteStream\ReadableIterableStream;
use Amp\ByteStream\ReadableStream;
use Amp\ByteStream\ReadableStreamChain;
use Amp\ByteStream\WritableStream;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Future;
use Amp\Http\HPack;
use Amp\Http\Http2\Http2Parser;
use Amp\Http\HttpStatus;
use Amp\Http\Internal\HPackNghttp2;
use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Driver\Http2Driver;
use Amp\Http\Server\Driver\HttpDriver;
use Amp\Http\Server\ErrorHandler;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\Trailers;
use Amp\Pipeline\ConcurrentIterator;
use Amp\Pipeline\Pipeline;
use Amp\Pipeline\Queue;
use Amp\TimeoutCancellation;
use League\Uri;
use Psr\Log\NullLogger;
use Revolt\EventLoop;
use function Amp\async;
use function Amp\ByteStream\buffer;
use function Amp\delay;
use function Amp\Http\formatDateHeader;
use function Amp\Http\Server\streamChunks;

class Http2DriverTest extends HttpDriverTest
{
    public static function packFrame(string $data, int $type, int $flags, int $stream = 0): string
    {
        return Http2Parser::compileFrame($data, $type, $flags, $stream);
    }

    public static function packHeader(
        array $headers,
        bool  $continue = false,
        int   $stream = 1,
        int   $split = \PHP_INT_MAX
    ): string {
        $input = [];

        foreach ($headers as $field => $values) {
            foreach ((array) $values as $value) {
                $input[] = [$field, $value];
            }
        }

        $data = "";
        $hpack = new HPack;
        $headers = $hpack->encode($input);
        $all = \str_split($headers, $split);
        if ($split !== PHP_INT_MAX) {
            $flag = Http2Parser::PADDED;
            $len = 1;
            $all[0] = \chr($len) . $all[0] . \str_repeat("\0", $len);
        } else {
            $flag = Http2Parser::NO_FLAG;
        }

        $end = \array_pop($all);
        $type = Http2Parser::HEADERS;

        foreach ($all as $frame) {
            $data .= self::packFrame($frame, $type, $flag, $stream);
            $type = Http2Parser::CONTINUATION;
            $flag = Http2Parser::NO_FLAG;
        }

        $flags = ($continue ? $flag : Http2Parser::END_STREAM | $flag) | Http2Parser::END_HEADERS;

        return $data . self::packFrame($end, $type, $flags, $stream);
    }

    private static function incrementPing(string $ping): string
    {
        return \PHP_VERSION_ID >= 80300 ? \str_increment($ping) : ++$ping;
    }

    private Http2Driver $driver;
    private ReadableStream $input;
    private Pipe $output;
    private BufferedReader $outputReader;
    private ?EventLoop\Suspension $requestSuspension = null;
    private \SplQueue $responses;
    private array $requests = [];
    private array $pushes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->initDriver();
        $this->input = new ReadableBuffer('');

        $this->output = new Pipe(\PHP_INT_MAX);
        $this->outputReader = new BufferedReader($this->output->getSource());
        $this->responses = new \SplQueue;
    }

    /**
     * @param array<non-empty-string, mixed> $options Map of {@see Http2Driver} constructor parameters.
     */
    private function initDriver(array $options = []): void
    {
        $this->driver = new Http2Driver(
            new ClosureRequestHandler(function (Request $req): Response {
                $this->requests[] = $req;

                // Ensure microtasks are running between individual requests
                delay(0);

                if ($this->requestSuspension) {
                    $this->requestSuspension->resume($req);
                    $this->requestSuspension = null;
                }

                if ($this->responses->isEmpty()) {
                    $response = new Response;
                } else {
                    $response = $this->responses->pop();
                }

                foreach ($this->pushes as $push) {
                    $response->push($push);
                }
                $this->pushes = [];

                return $response;
            }),
            $this->createMock(ErrorHandler::class),
            new NullLogger,
            ...$options,
        );
    }

    protected function givenInput(ReadableStream $input): void
    {
        $this->input = $input;
    }

    protected function whenRequestIsReceived(): Request
    {
        async(fn () => $this->driver->handleClient(
            $this->createClientMock(),
            $this->input,
            $this->output->getSink(),
        ))->ignore();

        $this->requestSuspension = EventLoop::getSuspension();

        return $this->requestSuspension->suspend();
    }

    protected function whenClientIsHandled(?Client $client = null): void
    {
        $this->driver->handleClient(
            $client ?? $this->createClientMock(),
            $this->input,
            $this->output->getSink(),
        );
    }

    /**
     * @dataProvider provideSimpleCases
     */
    public function testSimpleCases(ReadableStream $input, array $expectations): void
    {
        $this->givenInput($input);

        $request = $this->whenRequestIsReceived();

        $body = $request->getBody()->buffer();
        $trailers = $request->getTrailers()?->await();

        $headers = $request->getHeaders();
        foreach ($headers as $header => $value) {
            if ($header[0] === ":") {
                unset($headers[$header]);
            }
        }

        $defaultPort = $request->getUri()->getScheme() === "https" ? 443 : 80;
        self::assertSame($expectations["protocol"], $request->getProtocolVersion());
        self::assertSame($expectations["method"], $request->getMethod());
        self::assertSame($expectations["uri"], $request->getUri()->getPath());
        self::assertSame($expectations["headers"], $headers);
        self::assertSame($expectations["port"] ?? 80, $request->getUri()->getPort() ?: $defaultPort);
        self::assertSame($expectations["host"], $request->getUri()->getHost());
        self::assertSame($expectations["body"], $body);
        self::assertSame($expectations["trailers"] ?? [], $trailers ? $trailers->getHeaders() : []);
    }

    public function provideSimpleCases(): iterable
    {
        // 0 --- basic request -------------------------------------------------------------------->
        $headers = [
            ":authority" => ["localhost:8888"],
            ":path" => ["/foo"],
            ":scheme" => ["http"],
            ":method" => ["GET"],
            "test" => ["successful"],
        ];

        $input = Http2Parser::PREFACE;
        $input .= self::packFrame(\pack("N", 100), Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG);
        $input .= self::packHeader($headers);

        $expectations = [
            "protocol" => "2",
            "method" => "GET",
            "uri" => "/foo",
            "host" => "localhost",
            "port" => 8888,
            "headers" => ["test" => ["successful"]],
            "body" => "",
        ];

        yield "basic, buffered" => [new ReadableBuffer($input), $expectations];
        yield "basic, streamed" => [streamChunks($input), $expectations];

        // 1 --- request with partial (continuation) frames --------------------------------------->
        $headers[":authority"] = "localhost";

        $input = Http2Parser::PREFACE;
        $input .= self::packFrame(\pack("N", 100), Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG);
        $input .= self::packHeader($headers, true, 1, 1);
        $input .= self::packFrame("a", Http2Parser::DATA, Http2Parser::NO_FLAG, 1);
        $input .= self::packFrame("", Http2Parser::DATA, Http2Parser::NO_FLAG, 1);
        $input .= self::packFrame("b", Http2Parser::DATA, Http2Parser::END_STREAM, 1);

        $expectations = [
            "protocol" => "2",
            "method" => "GET",
            "uri" => "/foo",
            "host" => "localhost",
            "headers" => ["test" => ["successful"]],
            "body" => "ab",
        ];

        yield "partial / continuation, buffered" => [new ReadableBuffer($input), $expectations];
        yield "partial / continuation, streamed" => [streamChunks($input), $expectations];

        // 2 --- request trailing headers --------------------------------------------------------->
        $headers = [
            ":authority" => ["localhost"],
            ":path" => ["/foo"],
            ":scheme" => ["http"],
            ":method" => ["GET"],
            "te" => ["trailers"],
            "trailer" => ["expires"],
        ];

        $input = Http2Parser::PREFACE;
        $input .= self::packFrame(\pack("N", 100), Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG);
        $input .= self::packHeader($headers, true, 1, 1);
        $input .= self::packFrame("a", Http2Parser::DATA, Http2Parser::NO_FLAG, 1);
        $input .= self::packFrame("", Http2Parser::DATA, Http2Parser::NO_FLAG, 1);
        $input .= self::packFrame("b", Http2Parser::DATA, Http2Parser::NO_FLAG, 1);
        $input .= self::packHeader(["expires" => ["date"]], false, 1);

        $expectations = [
            "protocol" => "2",
            "method" => "GET",
            "uri" => "/foo",
            "host" => "localhost",
            "headers" => ["te" => ["trailers"], "trailer" => ["expires"]],
            "body" => "ab",
            "trailers" => ["expires" => ["date"]],
        ];

        yield "trailers, buffered" => [new ReadableBuffer($input), $expectations];
        yield "trailers, streamed" => [streamChunks($input), $expectations];
    }

    public function testWrite(): void
    {
        $headers = [
            ":authority" => ["localhost:8888"],
            ":path" => ["/foo"],
            ":scheme" => ["http"],
            ":method" => ["GET"],
            "test" => ["successful"],
        ];

        $input = Http2Parser::PREFACE;
        $input .= self::packFrame(\pack("N", 100), Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG);
        $input .= self::packHeader($headers);

        $this->givenInput(new ReadableBuffer($input));

        $body = "foo";
        $trailers = new Trailers(Future::complete(["expires" => "date"]), ["expires"]);

        $queue = new Queue();
        $response = new Response(
            HttpStatus::OK,
            ["content-length" => (string) \strlen($body)],
            new ReadableIterableStream($queue->pipe()),
            $trailers,
        );

        EventLoop::delay(0.05, static function () use ($queue, $body) {
            $queue->pushAsync($body);
            $queue->complete();
        });

        $request = async(fn () => $this->whenRequestIsReceived());
        $this->givenNextResponse($response);

        $frames = $this->whenReceivingFrames();

        self::assertTrue($frames->continue());
        self::assertSame([
            'length' => 24,
            'type' => Http2Parser::SETTINGS,
            'flags' => Http2Parser::NO_FLAG,
            'stream' => 0,
            'buffer' => \pack(
                "nNnNnNnN",
                Http2Parser::INITIAL_WINDOW_SIZE,
                Http2Driver::DEFAULT_WINDOW_SIZE,
                Http2Parser::MAX_CONCURRENT_STREAMS,
                Http2Driver::DEFAULT_CONCURRENT_STREAM_LIMIT,
                Http2Parser::MAX_HEADER_LIST_SIZE,
                HttpDriver::DEFAULT_HEADER_SIZE_LIMIT,
                Http2Parser::MAX_FRAME_SIZE,
                Http2Driver::DEFAULT_MAX_FRAME_SIZE
            ),
        ], $frames->getValue());

        self::assertTrue($frames->continue());
        self::assertSame([
            'length' => 8,
            'type' => Http2Parser::GOAWAY,
            'flags' => Http2Parser::NO_FLAG,
            'stream' => 0,
            'buffer' => "\x00\x00\x00\x01\x00\x00\x00\x00",
        ], $frames->getValue());

        $hpack = new HPack;

        self::assertTrue($frames->continue());
        $hpackBuffer = $hpack->encode([
            [":status", (string) HttpStatus::OK],
            ["content-length", (string) \strlen($body)],
            ["date", formatDateHeader()],
            ["trailer", "expires"],
        ]);
        self::assertSame([
            'length' => \strlen($hpackBuffer),
            'type' => Http2Parser::HEADERS,
            'flags' => Http2Parser::END_HEADERS,
            'stream' => 1,
            'buffer' => $hpackBuffer,
        ], $frames->getValue());

        self::assertTrue($frames->continue());
        self::assertSame([
            'length' => 3,
            'type' => Http2Parser::DATA,
            'flags' => Http2Parser::NO_FLAG,
            'stream' => 1,
            'buffer' => 'foo',
        ], $frames->getValue());

        self::assertTrue($frames->continue());
        $hpackBuffer = $hpack->encode([
            ["expires", "date"],
        ]);
        self::assertSame([
            'length' => \strlen($hpackBuffer),
            'type' => Http2Parser::HEADERS,
            'flags' => Http2Parser::END_HEADERS | Http2Parser::END_STREAM,
            'stream' => 1,
            'buffer' => $hpackBuffer,
        ], $frames->getValue());

        $request->await();
    }

    public function testWriterAbortAfterHeaders(): void
    {
        $headers = [
            ":authority" => ["localhost:8888"],
            ":path" => ["/foo"],
            ":scheme" => ["http"],
            ":method" => ["GET"],
            "test" => ["successful"],
        ];

        $input = Http2Parser::PREFACE;
        $input .= self::packFrame(\pack("N", 100), Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG);
        $input .= self::packHeader($headers);

        $this->givenInput(new ReadableBuffer($input));

        $body = "foo";
        $trailers = new Trailers(Future::complete(["expires" => "date"]), ["expires"]);

        $queue = new Queue();
        $response = new Response(
            HttpStatus::OK,
            ["content-length" => (string) \strlen($body)],
            new ReadableIterableStream($queue->pipe()),
            $trailers,
        );

        EventLoop::delay(0.05, static function () use ($queue, $body) {
            $queue->pushAsync($body);
            $queue->error(new \Exception());
        });

        $request = async(fn () => $this->whenRequestIsReceived());
        $this->givenNextResponse($response);

        $frames = $this->whenReceivingFrames();

        self::assertTrue($frames->continue());
        self::assertSame([
            'length' => 24,
            'type' => Http2Parser::SETTINGS,
            'flags' => Http2Parser::NO_FLAG,
            'stream' => 0,
            'buffer' => \pack(
                "nNnNnNnN",
                Http2Parser::INITIAL_WINDOW_SIZE,
                Http2Driver::DEFAULT_WINDOW_SIZE,
                Http2Parser::MAX_CONCURRENT_STREAMS,
                Http2Driver::DEFAULT_CONCURRENT_STREAM_LIMIT,
                Http2Parser::MAX_HEADER_LIST_SIZE,
                HttpDriver::DEFAULT_HEADER_SIZE_LIMIT,
                Http2Parser::MAX_FRAME_SIZE,
                Http2Driver::DEFAULT_MAX_FRAME_SIZE
            ),
        ], $frames->getValue());

        self::assertTrue($frames->continue());
        self::assertSame([
            'length' => 8,
            'type' => Http2Parser::GOAWAY,
            'flags' => Http2Parser::NO_FLAG,
            'stream' => 0,
            'buffer' => "\x00\x00\x00\x01\x00\x00\x00\x00",
        ], $frames->getValue());

        $hpack = new HPack;

        self::assertTrue($frames->continue());
        $hpackBuffer = $hpack->encode([
            [":status", (string) HttpStatus::OK],
            ["content-length", (string) \strlen($body)],
            ["date", formatDateHeader()],
            ["trailer", "expires"],
        ]);
        self::assertSame([
            'length' => \strlen($hpackBuffer),
            'type' => Http2Parser::HEADERS,
            'flags' => Http2Parser::END_HEADERS,
            'stream' => 1,
            'buffer' => $hpackBuffer,
        ], $frames->getValue());

        self::assertTrue($frames->continue());
        self::assertSame([
            'length' => 3,
            'type' => Http2Parser::DATA,
            'flags' => Http2Parser::NO_FLAG,
            'stream' => 1,
            'buffer' => 'foo',
        ], $frames->getValue());

        self::assertTrue($frames->continue());
        self::assertSame([
            'length' => 4,
            'type' => Http2Parser::RST_STREAM,
            'flags' => Http2Parser::NO_FLAG,
            'stream' => 1,
            'buffer' => \pack("N", Http2Parser::INTERNAL_ERROR),
        ], $frames->getValue());

        $request->await();
    }

    public function testPingPong(): void
    {
        $queue = new Queue;
        $this->givenInput(new ReadableStreamChain(
            new ReadableBuffer(
                Http2Parser::PREFACE . self::packFrame("blahbleh", Http2Parser::PING, Http2Parser::NO_FLAG)
            ),
            // Keep stream open, so pings can still be sent
            new ReadableIterableStream($queue->iterate())
        ));

        $ping = null;

        foreach ($this->whenReceivingFrames() as $frame) {
            // ignore settings and window updates...
            if ($frame['type'] === Http2Parser::PING) {
                $ping = $frame;
                break;
            }
        }

        self::assertEquals([
            'length' => 8,
            'type' => Http2Parser::PING,
            'flags' => Http2Parser::ACK,
            'stream' => 0,
            'buffer' => "blahbleh",
        ], $ping);
    }

    public function testFlowControl(): void
    {
        /** @noinspection PhpInternalEntityUsedInspection */
        if (HPackNghttp2::isSupported()) {
            self::markTestSkipped('Not supported with nghttp2, disable ffi for this test.');
        }

        $request = async(fn () => $this->whenRequestIsReceived());

        $input = new Queue;
        $this->givenInput(new ReadableIterableStream($input->pipe()));
        $frames = $this->whenReceivingFrames();

        $input->push(Http2Parser::PREFACE);

        self::assertTrue($frames->continue());
        $frame = $frames->getValue();
        self::assertSame($frame["type"], Http2Parser::SETTINGS);
        self::assertSame($frame["stream"], 0);

        $input->push(self::packFrame(
            \pack("nN", Http2Parser::INITIAL_WINDOW_SIZE, 66000),
            Http2Parser::SETTINGS,
            Http2Parser::NO_FLAG
        ));
        self::assertTrue($frames->continue());
        self::assertSame([
            'length' => 0,
            'type' => Http2Parser::SETTINGS,
            'flags' => Http2Parser::ACK,
            'stream' => 0,
            'buffer' => "",
        ], $frames->getValue());

        $headers = [
            ":authority" => "localhost",
            ":path" => "/",
            ":scheme" => "http",
            ":method" => "GET",
            "test" => "successful",
        ];
        $input->push(self::packHeader($headers));

        // $onMessage callback should be invoked.
        $queue = new Queue();
        $this->givenNextResponse(new Response(
            HttpStatus::OK,
            ["content-type" => "text/html; charset=utf-8"],
            new ReadableIterableStream($queue->pipe())
        ));
        $request->await();

        $hpack = new HPack;
        $hpackBuffer = $hpack->encode([
            [":status", (string) HttpStatus::OK],
            ["content-type", "text/html; charset=utf-8"],
            ["date", formatDateHeader()],
        ]);
        self::assertTrue($frames->continue());
        self::assertSame([
            'length' => \strlen($hpackBuffer),
            'type' => Http2Parser::HEADERS,
            'flags' => Http2Parser::END_HEADERS,
            'stream' => 1,
            'buffer' => $hpackBuffer,
        ], $frames->getValue());

        $queue->pushAsync(\str_repeat("_", 66002))->ignore();
        $queue->complete();

        $recv = "";
        while (\strlen($recv) < Http2Driver::DEFAULT_WINDOW_SIZE) {
            self::assertTrue($frames->continue());
            $frame = $frames->getValue();
            $recv .= $frame["buffer"];
            self::assertEquals(Http2Parser::DATA, $frame["type"]);
            self::assertEquals(Http2Parser::NO_FLAG, $frame["flags"]);
            self::assertEquals(1, $frame["stream"]);
        }

        self::assertEquals(Http2Driver::DEFAULT_WINDOW_SIZE, \strlen($recv)); // global window!!

        $chunkSize = 66000 - Http2Driver::DEFAULT_WINDOW_SIZE;
        $input->push(self::packFrame(\pack("N", $chunkSize), Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG));

        self::assertTrue($frames->continue());
        self::assertSame([
            'length' => $chunkSize,
            'type' => Http2Parser::DATA,
            'flags' => Http2Parser::NO_FLAG,
            'stream' => 1,
            'buffer' => \str_repeat("_", $chunkSize),
        ], $frames->getValue());

        $input->push(self::packFrame(\pack("N", 4), Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG));
        $wasEmpty = false;
        try {
            $frames->continue(new TimeoutCancellation(0));
        } catch (CancelledException) {
            $wasEmpty = true;
        }
        $this->assertTrue($wasEmpty); // global window update alone must not trigger send

        $input->push(self::packFrame(\pack("N", 1), Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG, 1));

        self::assertTrue($frames->continue());
        self::assertSame([
            'length' => 1,
            'type' => Http2Parser::DATA,
            'flags' => Http2Parser::NO_FLAG,
            'stream' => 1,
            'buffer' => "_",
        ], $frames->getValue());

        $input->push(self::packFrame(\pack("N", 1), Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG, 1));

        self::assertTrue($frames->continue());
        self::assertSame([
            'length' => 1,
            'type' => Http2Parser::DATA,
            'flags' => Http2Parser::NO_FLAG,
            'stream' => 1,
            'buffer' => "_",
        ], $frames->getValue());

        self::assertTrue($frames->continue());
        self::assertSame([
            'length' => 0,
            'type' => Http2Parser::DATA,
            'flags' => Http2Parser::END_STREAM,
            'stream' => 1,
            'buffer' => "",
        ], $frames->getValue());

        $input->push(self::packHeader($headers, false, 3));

        $queue = new Queue();
        $this->givenNextResponse(new Response(
            HttpStatus::OK,
            ["content-type" => "text/html; charset=utf-8"],
            new ReadableIterableStream($queue->pipe())
        ));
        $this->whenRequestIsReceived();
        // $onMessage callback should be invoked.

        $hpackBuffer = $hpack->encode([
            [":status", (string) HttpStatus::OK],
            ["content-type", "text/html; charset=utf-8"],
            ["date", formatDateHeader()],
        ]);
        self::assertTrue($frames->continue());
        self::assertSame([
            'length' => \strlen($hpackBuffer),
            'type' => Http2Parser::HEADERS,
            'flags' => Http2Parser::END_HEADERS,
            'stream' => 3,
            'buffer' => $hpackBuffer,
        ], $frames->getValue());

        $queue->push("**");

        self::assertTrue($frames->continue());
        self::assertSame([
            'length' => 2,
            'type' => Http2Parser::DATA,
            'flags' => Http2Parser::NO_FLAG,
            'stream' => 3,
            'buffer' => "**",
        ], $frames->getValue());

        $queue->push("*");
        $wasEmpty = false;
        try {
            EventLoop::defer(fn () => null); // TimeoutCancellation is unreferenced...
            $frames->continue(new TimeoutCancellation(0));
        } catch (CancelledException) {
            $wasEmpty = true;
        }
        $this->assertTrue($wasEmpty); // global window too small

        $input->push(self::packFrame(\pack("N", 1), Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG));

        self::assertTrue($frames->continue());
        self::assertSame([
            'length' => 1,
            'type' => Http2Parser::DATA,
            'flags' => Http2Parser::NO_FLAG,
            'stream' => 3,
            'buffer' => "*",
        ], $frames->getValue());

        $queue->complete();

        self::assertTrue($frames->continue());
        self::assertSame([
            'length' => 0,
            'type' => Http2Parser::DATA,
            'flags' => Http2Parser::END_STREAM,
            'stream' => 3,
            'buffer' => "",
        ], $frames->getValue());
    }

    public function testRequestStreamWindowIsReplenishedWhenClientAdvertisesLargerInitialWindow(): void
    {
        $request = async(fn () => $this->whenRequestIsReceived());

        $input = new Queue;
        $this->givenInput(new ReadableIterableStream($input->pipe()));
        $frames = $this->whenReceivingFrames();

        $input->push(Http2Parser::PREFACE);

        self::assertTrue($frames->continue());
        self::assertSame(Http2Parser::SETTINGS, $frames->getValue()['type']);

        // The client lets the server send far more than the server lets the client send,
        // as Envoy does with its default 256 MiB stream window.
        $settings = \pack("nN", Http2Parser::INITIAL_WINDOW_SIZE, 1 << 28);
        $settingsFrame = self::packFrame($settings, Http2Parser::SETTINGS, Http2Parser::NO_FLAG);
        $input->push($settingsFrame);

        self::assertTrue($frames->continue());
        self::assertSame(Http2Parser::ACK, $frames->getValue()['flags']);

        // Keep the response open so the stream stays alive while the request body is uploaded.
        $responseBody = new Queue;
        $responseStream = new ReadableIterableStream($responseBody->pipe());
        $response = new Response(HttpStatus::OK, [], $responseStream);
        $this->givenNextResponse($response);

        $headers = [
            ":authority" => "localhost",
            ":path" => "/",
            ":scheme" => "http",
            ":method" => "POST",
        ];
        $headersFrame = self::packHeader($headers, continue: true);
        $input->push($headersFrame);

        /** @var Request $request */
        $request = $request->await();

        // The client spends exactly the stream window the server advertised in its own SETTINGS.
        $unsent = Http2Driver::DEFAULT_WINDOW_SIZE;
        while ($unsent > 0) {
            $length = \min($unsent, Http2Driver::DEFAULT_MAX_FRAME_SIZE);
            $data = \str_repeat("_", $length);
            $dataFrame = self::packFrame($data, Http2Parser::DATA, Http2Parser::NO_FLAG, 1);
            $input->push($dataFrame);
            $unsent -= $length;
        }

        $body = $request->getBody();
        $received = 0;
        while ($received < Http2Driver::DEFAULT_WINDOW_SIZE) {
            $chunk = $body->read();
            self::assertNotNull($chunk);
            $received += \strlen($chunk);
        }

        // With the bug the server never answers. A referenced timer bounds the wait: TimeoutCancellation
        // is unreferenced, so the event loop would stop first and turn the failure into an error.
        $deadline = new DeferredCancellation;
        $expire = static fn () => $deadline->cancel();
        $deadlineWatcher = EventLoop::delay(1, $expire);

        $streamWindowUpdate = null;
        try {
            while ($frames->continue($deadline->getCancellation())) {
                $frame = $frames->getValue();
                if ($frame['type'] === Http2Parser::WINDOW_UPDATE && $frame['stream'] === 1) {
                    $streamWindowUpdate = $frame;
                    break;
                }
            }
        } catch (CancelledException) {
            // The server went silent: the client is left with an exhausted stream window.
        }
        EventLoop::cancel($deadlineWatcher);

        self::assertNotNull(
            $streamWindowUpdate,
            "The server did not replenish the stream window the client has used up",
        );
    }

    public function testStreamIsResetWhenClientExceedsStreamWindow(): void
    {
        $request = async(fn () => $this->whenRequestIsReceived());

        $input = new Queue;
        $this->givenInput(new ReadableIterableStream($input->pipe()));
        $frames = $this->whenReceivingFrames();

        $input->push(Http2Parser::PREFACE);

        self::assertTrue($frames->continue());
        self::assertSame(Http2Parser::SETTINGS, $frames->getValue()['type']);

        // Keep the response open so the stream stays alive while the request body is uploaded.
        $responseBody = new Queue;
        $responseStream = new ReadableIterableStream($responseBody->pipe());
        $this->givenNextResponse(new Response(HttpStatus::OK, [], $responseStream));

        $headers = [
            ":authority" => "localhost",
            ":path" => "/",
            ":scheme" => "http",
            ":method" => "POST",
        ];
        $input->push(self::packHeader($headers, continue: true));

        $request->await();

        // The request body is never read, so the server never replenishes the stream window. Four full frames are
        // one byte more than the advertised window, yet still well below the default body size limit.
        $data = \str_repeat("_", Http2Driver::DEFAULT_MAX_FRAME_SIZE);
        for ($i = 0; $i < 4; $i++) {
            $input->push(self::packFrame($data, Http2Parser::DATA, Http2Parser::NO_FLAG, 1));
        }

        self::assertGreaterThan(Http2Driver::DEFAULT_WINDOW_SIZE, 4 * Http2Driver::DEFAULT_MAX_FRAME_SIZE);
        self::assertLessThan(HttpDriver::DEFAULT_BODY_SIZE_LIMIT, 4 * Http2Driver::DEFAULT_MAX_FRAME_SIZE);

        // A referenced timer bounds the wait, as TimeoutCancellation would let the event loop stop first.
        $deadline = new DeferredCancellation;
        $expire = static fn () => $deadline->cancel();
        $deadlineWatcher = EventLoop::delay(1, $expire);

        $resetCode = null;
        try {
            while ($frames->continue($deadline->getCancellation())) {
                $frame = $frames->getValue();
                if ($frame['type'] === Http2Parser::RST_STREAM && $frame['stream'] === 1) {
                    $resetCode = \unpack("N", $frame['buffer'])[1];
                    break;
                }
            }
        } catch (CancelledException) {
            // The server accepted the excess data without complaint.
        }
        EventLoop::cancel($deadlineWatcher);

        self::assertSame(
            Http2Parser::FLOW_CONTROL_ERROR,
            $resetCode,
            "The server did not reset a stream that exceeded its flow-control window",
        );

        $responseBody->complete();
        $input->complete();
    }

    public function testConcurrentWindowUpdatesWithSuspendedWrites(): void
    {
        $body = \random_bytes(100_000);

        $this->givenNextResponse(new Response(
            HttpStatus::OK,
            body: new ReadableBuffer($body),
            trailers: new Trailers(Future::complete(['x-trailer' => 'done']), ['x-trailer']),
        ));

        // Every write suspends, as a socket write does when the kernel buffer is full.
        $output = new class($this->output->getSink()) implements WritableStream {
            public function __construct(private readonly WritableStream $sink)
            {
            }

            public function write(string $bytes): void
            {
                $this->sink->write($bytes);
                delay(0);
            }

            public function end(): void
            {
                $this->sink->end();
            }

            public function isWritable(): bool
            {
                return $this->sink->isWritable();
            }

            public function close(): void
            {
                $this->sink->close();
            }

            public function isClosed(): bool
            {
                return $this->sink->isClosed();
            }

            public function onClose(\Closure $onClose): void
            {
                $this->sink->onClose($onClose);
            }
        };

        $input = new Queue;
        $this->givenInput(new ReadableIterableStream($input->pipe()));
        $frames = $this->whenReceivingFrames($output);

        $input->push(Http2Parser::PREFACE);

        self::assertTrue($frames->continue());
        self::assertSame(Http2Parser::SETTINGS, $frames->getValue()['type']);

        $input->push(self::packHeader([
            ":authority" => "localhost",
            ":path" => "/",
            ":scheme" => "http",
            ":method" => "GET",
        ]));

        self::assertTrue($frames->continue());
        self::assertSame(Http2Parser::HEADERS, $frames->getValue()['type']);

        $recv = "";
        while (\strlen($recv) < Http2Driver::DEFAULT_WINDOW_SIZE) {
            self::assertTrue($frames->continue());
            self::assertSame(Http2Parser::DATA, $frames->getValue()['type']);
            $recv .= $frames->getValue()['buffer'];
        }

        // Both updates are handled at once, so the deferred sends of buffered data run concurrently.
        $input->push(
            self::packFrame(\pack("N", Http2Driver::DEFAULT_WINDOW_SIZE), Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG)
            . self::packFrame(\pack("N", Http2Driver::DEFAULT_WINDOW_SIZE), Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG, 1)
        );

        do {
            self::assertTrue($frames->continue(new TimeoutCancellation(1)));
            $frame = $frames->getValue();

            if ($frame['type'] === Http2Parser::DATA) {
                $recv .= $frame['buffer'];
            }
        } while (!($frame['flags'] & Http2Parser::END_STREAM));

        self::assertSame(Http2Parser::HEADERS, $frame['type']);
        self::assertSame(\strlen($body), \strlen($recv));
        self::assertSame($body, $recv);
    }

    public function testPush(): void
    {
        /** @noinspection PhpInternalEntityUsedInspection */
        if (HPackNghttp2::isSupported()) {
            self::markTestSkipped('Not supported with nghttp2, disable ffi for this test.');
        }

        $requests = [];

        $headers = [
            ":authority" => "localhost",
            ":path" => "/base",
            ":scheme" => "http",
            ":method" => "GET",
        ];

        $this->givenInput(new ReadableBuffer(Http2Parser::PREFACE . self::packHeader($headers)));
        $this->givenPush("/absolute/path");
        $this->givenPush("relative/path");
        $this->givenPush("path/with/query?key=value");

        $paths = ["/base", "/absolute/path", "/base/relative/path", "/base/path/with/query"];
        foreach ($paths as $path) {
            $requests[] = $this->whenRequestIsReceived();
        }

        foreach ($requests as $id => $requested) {
            self::assertSame($paths[$id], $requested->getUri()->getPath());
        }

        $request = $requests[\count($requests) - 1];
        self::assertSame("key=value", $request->getUri()->getQuery());
    }

    public function testPingFlood(): void
    {
        $client = $this->createClientMock();
        $client->expects(self::atLeastOnce())
            ->method('close');

        $buffer = Http2Parser::PREFACE;
        $ping = "aaaaaaaa";
        for ($i = 0; $i < 1024; ++$i) {
            $buffer .= self::packFrame($ping, Http2Parser::PING, Http2Parser::NO_FLAG);
            $ping = self::incrementPing($ping);
        }

        $this->givenInput(new ReadableBuffer($buffer));

        $this->whenClientIsHandled($client);

        self::assertTrue($this->output->getSink()->isClosed());
        self::assertStringEndsWith(
            \bin2hex(self::packFrame(
                \pack("NN", 0, Http2Parser::ENHANCE_YOUR_CALM) . 'Too many pings',
                Http2Parser::GOAWAY,
                Http2Parser::NO_FLAG
            )),
            \bin2hex(buffer($this->output->getSource()))
        );
    }

    public function testIncomingDataResetsPingFloodProtection(): void
    {
        $buffer = Http2Parser::PREFACE;
        $buffer .= self::packHeader([
            ':authority' => 'localhost',
            ':path' => '/',
            ':scheme' => 'http',
            ':method' => 'POST',
        ], true);

        $ping = "aaaaaaaa";
        for ($i = 0; $i < 10; ++$i) {
            $buffer .= self::packFrame($ping, Http2Parser::PING, Http2Parser::NO_FLAG);
            $buffer .= self::packFrame('a', Http2Parser::DATA, Http2Parser::NO_FLAG, 1);
            $ping = self::incrementPing($ping);
        }

        $buffer .= self::packFrame('', Http2Parser::DATA, Http2Parser::END_STREAM, 1);

        $this->givenInput(new ReadableBuffer($buffer));

        $this->whenClientIsHandled();

        $output = \bin2hex(buffer($this->output->getSource()));

        self::assertStringNotContainsString(
            \bin2hex(\pack("NN", 0, Http2Parser::ENHANCE_YOUR_CALM) . 'Too many pings'),
            $output
        );
        self::assertStringContainsString(
            \bin2hex(self::packFrame('aaaaaaaa', Http2Parser::PING, Http2Parser::ACK)),
            $output
        );
    }

    public function testSendingResponseBeforeRequestCompletes(): void
    {
        $headers = [
            ":authority" => ["localhost:8888"],
            ":path" => ["/foo"],
            ":scheme" => ["http"],
            ":method" => ["POST"],
        ];

        $input = Http2Parser::PREFACE;
        $input .= self::packFrame(\pack("N", 100), Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG);
        $input .= self::packHeader($headers, true);

        $queue = new Queue;

        $this->givenInput(new ReadableStreamChain(
            new ReadableBuffer($input),
            new ReadableIterableStream($queue->iterate())
        ));

        $request = $this->whenRequestIsReceived();

        $queue->pushAsync(self::packFrame("body-data", Http2Parser::DATA, Http2Parser::END_STREAM, 1));

        $buffer = $request->getBody()->buffer();
        self::assertSame('body-data', $buffer);
    }

    public function testStreamClosesWhileAwaitingResponseRead(): void
    {
        $headers = [
            ":authority" => ["localhost:8888"],
            ":path" => ["/"],
            ":scheme" => ["https"],
            ":method" => ["GET"],
        ];

        $requestQueue = new Queue;
        $requestQueue->pushAsync(Http2Parser::PREFACE);
        $requestQueue->pushAsync(self::packHeader($headers));

        $this->givenInput(new ReadableIterableStream($requestQueue->iterate()));

        $responseQueue = new Queue();
        $response = new Response(body: new ReadableIterableStream($responseQueue->iterate()));
        $invoked = false;
        $response->onDispose(static function () use (&$invoked): void {
            $invoked = true;
        });
        $this->givenNextResponse($response);

        unset($response);

        $request = $this->whenRequestIsReceived();
        self::assertEmpty($request->getBody()->buffer());

        $responseQueue->pushAsync('event-1');

        $requestQueue->push(self::packFrame(\pack("N", 0), Http2Parser::RST_STREAM, Http2Parser::NO_FLAG, 1));

        delay(0.1); // Invoke onDispose handler.

        self::assertTrue($invoked);
    }

    public function testSendingLargeHeaders(): void
    {
        $header = 'x-long-header';
        $value = \str_repeat('.', 10000);

        $headers = [
            ":authority" => ["localhost:8888"],
            ":path" => ["/foo"],
            ":scheme" => ["http"],
            ":method" => ["POST"],
            $header => $value,
        ];

        $input = Http2Parser::PREFACE;
        $input .= self::packFrame(\pack("N", 100), Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG);
        $input .= self::packHeader($headers, true);

        $this->givenInput(new ReadableBuffer($input));

        $request = $this->whenRequestIsReceived();

        self::assertSame($value, $request->getHeader($header));
    }

    public function testAcceptsHeadersUpToTheDefaultHeaderSizeLimit(): void
    {
        $header = 'x-long-header';
        $value = self::incompressibleString(20000);

        $headers = [
            ":authority" => ["localhost:8888"],
            ":path" => ["/foo"],
            ":scheme" => ["http"],
            ":method" => ["GET"],
            $header => $value,
        ];

        $input = Http2Parser::PREFACE;
        $input .= self::packHeader($headers);

        $this->givenInput(new ReadableBuffer($input));

        $request = $this->whenRequestIsReceived();

        self::assertSame($value, $request->getHeader($header));
    }

    public function testEnforcesTheConfiguredHeaderSizeLimit(): void
    {
        $this->initDriver(['headerSizeLimit' => 4096]);

        $headers = [
            ":authority" => ["localhost:8888"],
            ":path" => ["/foo"],
            ":scheme" => ["http"],
            ":method" => ["GET"],
            'x-long-header' => self::incompressibleString(8000),
        ];

        $input = Http2Parser::PREFACE;
        $input .= self::packHeader($headers);

        $this->givenInput(new ReadableBuffer($input));

        $this->whenClientIsHandled();

        $frames = self::unpackFrames(buffer($this->output->getSource()));

        $settings = \array_values(\array_filter(
            $frames,
            fn (array $frame) => $frame['type'] === Http2Parser::SETTINGS && !($frame['flags'] & Http2Parser::ACK),
        ));
        self::assertNotEmpty($settings);

        $advertised = null;
        foreach (\str_split($settings[0]['payload'], 6) as $entry) {
            ['id' => $id, 'value' => $value] = \unpack('nid/Nvalue', $entry);
            if ($id === Http2Parser::MAX_HEADER_LIST_SIZE) {
                $advertised = $value;
            }
        }
        self::assertSame(4096, $advertised);

        $goAway = \array_values(\array_filter(
            $frames,
            fn (array $frame) => $frame['type'] === Http2Parser::GOAWAY,
        ));
        self::assertCount(1, $goAway);
        self::assertSame(Http2Parser::COMPRESSION_ERROR, \unpack('N', $goAway[0]['payload'], 4)[1]);
        self::assertSame([], $this->requests);
    }

    private static function incompressibleString(int $length): string
    {
        $string = '';
        for ($i = 0; \strlen($string) < $length; ++$i) {
            $string .= \hash('sha512', (string) $i);
        }

        return \substr($string, 0, $length);
    }

    /**
     * @return list<array{type: int, flags: int, stream: int, payload: string}>
     */
    private static function unpackFrames(string $buffer): array
    {
        $frames = [];
        $offset = 0;

        while (\strlen($buffer) - $offset >= 9) {
            ['length' => $length, 'type' => $type, 'flags' => $flags, 'stream' => $stream]
                = \unpack('Nlength/Ctype/Cflags/Nstream', "\0" . \substr($buffer, $offset, 9));
            $frames[] = [
                'type' => $type,
                'flags' => $flags,
                'stream' => $stream & 0x7fffffff,
                'payload' => \substr($buffer, $offset + 9, $length),
            ];
            $offset += 9 + $length;
        }

        return $frames;
    }

    public function testTimeoutSuspendedDuringRequestHandler(): void
    {
        $requestHandler = new ClosureRequestHandler(function (): Response {
            delay(2);
            return new Response(HttpStatus::ACCEPTED, body: 'Hello World!');
        });

        $this->driver = new Http2Driver(
            $requestHandler,
            $this->createMock(ErrorHandler::class),
            new NullLogger,
            streamTimeout: 1,
            connectionTimeout: 1,
        );

        $headers = [
            ":authority" => ["localhost:8888"],
            ":path" => ["/"],
            ":scheme" => ["https"],
            ":method" => ["GET"],
        ];

        $input = new Queue();
        $this->givenInput(new ReadableIterableStream($input->iterate()));
        $frames = $this->whenReceivingFrames();

        $input->push(Http2Parser::PREFACE);
        $input->push(self::packHeader($headers));

        $frames->continue(); // Skip settings frame.

        self::assertTrue($frames->continue());
        $frame = $frames->getValue();
        self::assertSame(Http2Parser::HEADERS, $frame['type']);
        self::assertSame(Http2Parser::END_HEADERS, $frame['flags']);
        self::assertSame(1, $frame['stream']);

        $input->complete();
    }

    /**
     * DATA frame on a stream that was never opened must result in a connection error.
     */
    public function testDataOnUnopenedStreamIsConnectionError(): void
    {
        $this->initDriver(['streamTimeout' => 1]);

        $client = $this->createClientMock();
        $client->expects(self::atLeastOnce())
            ->method('close');

        $buffer = Http2Parser::PREFACE;
        $buffer .= self::packFrame('', Http2Parser::DATA, Http2Parser::NO_FLAG, 1);

        $this->givenInput(new ReadableBuffer($buffer));

        $this->whenClientIsHandled($client);

        self::assertStringEndsWith(
            \bin2hex(self::packFrame(
                \pack("NN", 0, Http2Parser::PROTOCOL_ERROR) . 'Invalid stream ID',
                Http2Parser::GOAWAY,
                Http2Parser::NO_FLAG
            )),
            \bin2hex(buffer($this->output->getSource()))
        );

        delay(2.5); // Allow the stream timeout to elapse and the timeout queue to tick.
    }

    /**
     * DATA frame on a stream that has already been released must result in a stream error.
     */
    public function testDataOnReleasedStreamIsStreamError(): void
    {
        $this->initDriver(['streamTimeout' => 1]);

        $headers = [
            ":authority" => ["localhost:8888"],
            ":path" => ["/"],
            ":scheme" => ["https"],
            ":method" => ["GET"],
        ];

        $input = new Queue();
        $this->givenInput(new ReadableIterableStream($input->iterate()));

        $future = async(fn () => $this->driver->handleClient(
            $this->createClientMock(),
            $this->input,
            $this->output->getSink(),
        ));

        $frames = Pipeline::fromIterable($this->receiveFrames())->getIterator();

        $input->push(Http2Parser::PREFACE);
        $input->push(self::packHeader($headers));

        // Read frames until the response on stream 1 has ended.
        while ($frames->continue()) {
            $frame = $frames->getValue();
            if ($frame['stream'] === 1 && $frame['flags'] & Http2Parser::END_STREAM) {
                break;
            }
        }

        delay(0.1); // Allow the stream to be released.

        $input->push(self::packFrame('', Http2Parser::DATA, Http2Parser::NO_FLAG, 1));

        self::assertTrue($frames->continue());
        $frame = $frames->getValue();
        self::assertSame(Http2Parser::RST_STREAM, $frame['type']);
        self::assertSame(1, $frame['stream']);
        self::assertSame(\pack("N", Http2Parser::STREAM_CLOSED), $frame['buffer']);

        delay(2.5); // Allow the stream timeout to elapse and the timeout queue to tick.

        $input->complete();
        $future->await();
    }

    public function provideResetStreamFrames(): iterable
    {
        yield 'rapid-reset' => [
            'data' => \pack("N", Http2Parser::INTERNAL_ERROR),
            'type' => Http2Parser::RST_STREAM,
        ];

        yield 'made-you-reset' => [
            'data' => \pack("N", 0),
            'type' => Http2Parser::WINDOW_UPDATE,
        ];
    }

    /**
     * @dataProvider provideResetStreamFrames
     */
    public function testResetStreamBehavior(string $data, int $type, int $flags = Http2Parser::NO_FLAG): void
    {
        $requestHandler = new ClosureRequestHandler(function (): Response {
            return new Response(HttpStatus::OK, body: 'Hello World!');
        });

        $this->driver = new Http2Driver(
            $requestHandler,
            $this->createMock(ErrorHandler::class),
            new NullLogger,
            streamTimeout: 1,
            connectionTimeout: 1,
        );

        $input = new Queue();
        $this->givenInput(new ReadableIterableStream($input->iterate()));
        $frames = $this->whenReceivingFrames();

        $input->push(Http2Parser::PREFACE);

        async(static function () use ($input, $data, $type, $flags): void {
            $headers = [
                ":authority" => ["localhost:8888"],
                ":path" => ["/"],
                ":scheme" => ["https"],
                ":method" => ["GET"],
            ];

            $streamId = -1;

            while (true) {
                $streamId += 2;
                $input->push(self::packHeader($headers, stream: $streamId));
                $input->push(self::packFrame($data, $type, $flags, $streamId));
            }
        })->ignore(); // Iterator will be disposed of.

        $resetCount = 0;

        foreach ($frames as $frame) {
            switch ($frame['type']) {
                case Http2Parser::SETTINGS:
                    break;

                case Http2Parser::RST_STREAM:
                    if (++$resetCount > 10) {
                        self::fail('Too many resets');
                    }

                    break;

                case Http2Parser::GOAWAY:
                    ['last' => $lastId, 'error' => $error] = \unpack("Nlast/Nerror", $frame['buffer']);
                    self::assertSame(Http2Parser::ENHANCE_YOUR_CALM, $error);

                    break 2;

                default:
                    self::fail('Unexpected frame: ' . $frame['type']);
            }
        }

        $input->complete();
    }

    protected function givenPush(string $uri): void
    {
        $this->pushes[] = $uri;
    }

    private function givenNextResponse(Response $response)
    {
        $this->responses->push($response);
    }

    /**
     * @return ConcurrentIterator<array{
     *     length: int,
     *     type: string,
     *     flags: int,
     *     id: int,
     *     buffer: string,
     * }>
     */
    private function whenReceivingFrames(?WritableStream $output = null): ConcurrentIterator
    {
        async(fn () => $this->driver->handleClient(
            $this->createClientMock(),
            $this->input,
            $output ?? $this->output->getSink(),
        ))->ignore();

        return Pipeline::fromIterable($this->receiveFrames())->getIterator();
    }

    private function receiveFrames(): iterable
    {
        while (true) {
            $frameHeader = $this->outputReader->readLength(9);

            [
                'length' => $frameLength,
                'type' => $frameType,
                'flags' => $frameFlags,
                'id' => $streamId,
            ] = \unpack('Nlength/ctype/cflags/Nid', "\0" . $frameHeader);

            $streamId &= 0x7fffffff;

            $frameBuffer = $frameLength === 0 ? '' : $this->outputReader->readLength($frameLength);

            yield [
                'length' => $frameLength,
                'type' => $frameType,
                'flags' => $frameFlags,
                'stream' => $streamId,
                'buffer' => $frameBuffer,
            ];
        }
    }

    private static function packRequest(string $authority, string $path, string $method = "GET"): string
    {
        $input = Http2Parser::PREFACE;
        $input .= self::packFrame(\pack("N", 100), Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG);
        $input .= self::packHeader([
            ":authority" => [$authority],
            ":path" => [$path],
            ":scheme" => ["http"],
            ":method" => [$method],
        ]);

        return $input;
    }

    private function assertInvalidRequestUriConnectionError(): void
    {
        $frames = self::unpackFrames(buffer($this->output->getSource()));

        $goAway = \array_values(\array_filter(
            $frames,
            fn (array $frame) => $frame['type'] === Http2Parser::GOAWAY,
        ));

        self::assertCount(1, $goAway);
        self::assertSame(Http2Parser::PROTOCOL_ERROR, \unpack('N', $goAway[0]['payload'], 4)[1]);
        self::assertSame("Invalid request URI", \substr($goAway[0]['payload'], 8));
        self::assertSame([], $this->requests);
    }

    public function testDefaultRequestUriFactoryWithIpv6Authority(): void
    {
        $this->givenInput(new ReadableBuffer(self::packRequest("[::1]:8080", "/foo?bar")));

        $request = $this->whenRequestIsReceived();

        self::assertInstanceOf(Uri\Http::class, $request->getUri());
        self::assertSame("http://[::1]:8080/foo?bar", (string) $request->getUri());
    }

    public function testDefaultRequestUriFactoryWithInvalidIpv6Authority(): void
    {
        $this->givenInput(new ReadableBuffer(self::packRequest("[1::2::3]", "/foo")));

        $this->whenClientIsHandled();

        $this->assertInvalidRequestUriConnectionError();
    }

    public function provideRequestUriFactoryCalls(): iterable
    {
        yield 'origin-form' => [
            "GET",
            "/foo?bar#baz",
            ["http", "localhost", 8888, "/foo", "bar"],
            "http://localhost:8888/foo?bar",
        ];

        yield 'asterisk-form' => [
            "OPTIONS",
            "*",
            ["http", "localhost", 8888, null, null],
            "http://localhost:8888",
        ];
    }

    /**
     * @dataProvider provideRequestUriFactoryCalls
     */
    public function testRequestUriFactoryIsUsed(
        string $method,
        string $path,
        array $expectedArguments,
        string $expectedUri,
    ): void {
        $requestUriFactory = new SpyRequestUriFactory();
        $this->initDriver(['requestUriFactory' => $requestUriFactory]);

        $this->givenInput(new ReadableBuffer(self::packRequest("localhost:8888", $path, $method)));

        $request = $this->whenRequestIsReceived();

        self::assertSame([['createFromComponents', $expectedArguments]], $requestUriFactory->calls);
        self::assertSame($expectedUri, (string) $request->getUri());
    }

    public function testRequestUriFactoryInvalidRequestUriException(): void
    {
        $requestUriFactory = new SpyRequestUriFactory(throw: true);
        $this->initDriver(['requestUriFactory' => $requestUriFactory]);

        $this->givenInput(new ReadableBuffer(self::packRequest("localhost:8888", "/foo")));

        $this->whenClientIsHandled();

        self::assertCount(1, $requestUriFactory->thrown);
        $this->assertInvalidRequestUriConnectionError();
    }
}
