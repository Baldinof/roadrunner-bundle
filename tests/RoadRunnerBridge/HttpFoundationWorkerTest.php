<?php

declare(strict_types=1);

namespace Tests\Baldinof\RoadRunnerBundle\RoadRunnerBridge;

use Baldinof\RoadRunnerBundle\RoadRunnerBridge\HttpFoundationWorker;
use org\bovigo\vfs\vfsStream;
use org\bovigo\vfs\vfsStreamDirectory;
use PHPUnit\Framework\TestCase;
use Spiral\RoadRunner\Http\HttpWorkerInterface;
use Spiral\RoadRunner\Http\Request as RoadRunnerRequest;
use Spiral\RoadRunner\WorkerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\EventStreamResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedJsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\HttpKernel\Kernel;

class HttpFoundationWorkerTest extends TestCase
{
    private const MULTIPART_BODY = "--XXX\r\n"
        ."Content-Disposition: form-data; name=\"a\"\r\n\r\n1\r\n"
        ."--XXX\r\n"
        ."Content-Disposition: form-data; name=\"b[c]\"\r\n\r\n2\r\n"
        ."--XXX\r\n"
        ."Content-Disposition: form-data; name=\"doc\"; filename=\"doc.txt\"\r\nContent-Type: text/plain\r\n\r\nDoc content\r\n"
        ."--XXX--\r\n";

    private static vfsStreamDirectory $vfs;

    public static function setUpBeforeClass(): void
    {
        self::$vfs = vfsStream::setup('uploads');
    }

    /**
     * @param \Closure(RoadRunnerRequest): void $rrRequestConfigurator
     * @param \Closure(SymfonyRequest): void    $expectations
     *
     * @dataProvider provideRequests
     */
    public function test_it_convert_roadrunner_request_to_symfony(\Closure $rrRequestConfigurator, \Closure $expectations)
    {
        $rrRequest = $rrRequestConfigurator();

        $innerWorker = new MockWorker();
        $innerWorker->nextRequest = $rrRequest;

        $worker = new HttpFoundationWorker($innerWorker, new HttpFoundationWorker\BufferedResponder());
        $symfonyRequest = $worker->waitRequest();

        $expectations($symfonyRequest);
    }

    /** @noinspection PhpImmutablePropertyIsWrittenInspection */
    public function provideRequests()
    {
        yield 'full request' => [
            fn () => new RoadRunnerRequest(
                method: 'GET',
                uri: 'https://les-tilleuls.coop/about/kevin?page=1',
                protocol: 'HTTP/1.1',
                headers: [
                    'X-Dunglas-API-Platform' => ['1.0'],
                    'X-data' => ['a', 'b'],
                ],
                query: ['page' => '1'],
                body: json_encode(['country' => 'France']),
                parsed: true,
                cookies: ['city' => 'Lille'],
                uploads: [
                    'doc1' => $this->createUploadedFile('Doc 1', \UPLOAD_ERR_OK, 'doc1.txt', 'text/plain'),
                    'nested' => [
                        'docs' => [
                            $this->createUploadedFile('Doc 2', \UPLOAD_ERR_OK, 'doc2.txt', 'text/plain'),
                            $this->createUploadedFile('Doc 3', \UPLOAD_ERR_OK, 'doc3.txt', 'text/plain'),
                        ],
                    ],
                ],
                attributes: ['custom' => new \stdClass()],
            ),
            function (SymfonyRequest $symfonyRequest) {
                $files = $symfonyRequest->files->all();

                $this->assertEquals('https://les-tilleuls.coop/about/kevin?page=1', $symfonyRequest->getUri());
                $this->assertEquals(443, $symfonyRequest->getPort());
                $this->assertEquals('1', $symfonyRequest->query->get('page'));
                $this->assertEquals('doc1.txt', $files['doc1']->getClientOriginalName());
                $this->assertEquals('doc2.txt', $files['nested']['docs'][0]->getClientOriginalName());
                $this->assertEquals('doc3.txt', $files['nested']['docs'][1]->getClientOriginalName());
                $this->assertEquals('France', $symfonyRequest->request->get('country'));
                $this->assertEquals(new \stdClass(), $symfonyRequest->attributes->get('custom'));
                $this->assertEquals('Lille', $symfonyRequest->cookies->get('city'));
                $this->assertEquals('{"country":"France"}', $symfonyRequest->getContent());
                $this->assertEquals('1.0', $symfonyRequest->headers->get('X-Dunglas-API-Platform'));
                $this->assertEquals(['a', 'b'], $symfonyRequest->headers->all('X-data'));
                $this->assertEquals('HTTP/1.1', $symfonyRequest->getProtocolVersion());
            },
        ];

        yield 'non default port' => [
            fn () => new RoadRunnerRequest(uri: 'https://les-tilleuls.coop:8443/about/kevin'),
            fn (SymfonyRequest $r) => $this->assertSame(8443, $r->getPort()),
        ];

        yield 'https detection' => [
            fn () => new RoadRunnerRequest(uri: 'https://les-tilleuls.coop:8443/about/kevin'),
            fn (SymfonyRequest $r) => $this->assertTrue($r->isSecure()),
        ];

        yield 'POST body not parsed' => [
            fn () => new RoadRunnerRequest(body: 'the body'),
            function (SymfonyRequest $r) {
                $this->assertSame('the body', $r->getContent());
                $this->assertEmpty($r->request->all());
            },
        ];

        yield 'raw body: url encoded POST is parsed' => [
            fn () => new RoadRunnerRequest(
                method: 'POST',
                headers: ['Content-Type' => ['application/x-www-form-urlencoded; charset=UTF-8']],
                body: 'a=1&b[]=x&b[]=y',
                parsed: false,
            ),
            function (SymfonyRequest $r) {
                $this->assertSame(['a' => '1', 'b' => ['x', 'y']], $r->request->all());
                $this->assertSame('a=1&b[]=x&b[]=y', $r->getContent());
            },
        ];

        yield 'raw body: url encoded PUT is parsed' => [
            fn () => new RoadRunnerRequest(
                method: 'PUT',
                headers: ['content-type' => ['application/x-www-form-urlencoded']],
                body: 'a=1',
                parsed: false,
            ),
            fn (SymfonyRequest $r) => $this->assertSame(['a' => '1'], $r->request->all()),
        ];

        yield 'raw body: url encoded QUERY is parsed' => [
            fn () => new RoadRunnerRequest(
                method: 'QUERY',
                headers: ['Content-Type' => ['application/x-www-form-urlencoded']],
                body: 'a=1',
                parsed: false,
            ),
            fn (SymfonyRequest $r) => $this->assertSame(['a' => '1'], $r->request->all()),
        ];

        yield 'raw body: url encoded custom verb is parsed' => [
            fn () => new RoadRunnerRequest(
                method: 'PURGE',
                headers: ['Content-Type' => ['application/x-www-form-urlencoded']],
                body: 'a=1',
                parsed: false,
            ),
            fn (SymfonyRequest $r) => $this->assertSame(['a' => '1'], $r->request->all()),
        ];

        yield 'raw body: url encoded OPTIONS is not parsed' => [
            fn () => new RoadRunnerRequest(
                method: 'OPTIONS',
                headers: ['Content-Type' => ['application/x-www-form-urlencoded']],
                body: 'a=1',
                parsed: false,
            ),
            fn (SymfonyRequest $r) => $this->assertEmpty($r->request->all()),
        ];

        yield 'raw body: JSON is not parsed' => [
            fn () => new RoadRunnerRequest(
                method: 'POST',
                headers: ['Content-Type' => ['application/json']],
                body: '{"a":1}',
                parsed: false,
            ),
            function (SymfonyRequest $r) {
                $this->assertEmpty($r->request->all());
                $this->assertSame('{"a":1}', $r->getContent());
            },
        ];

        yield 'raw body: multipart is parsed' => [
            fn () => new RoadRunnerRequest(
                method: 'POST',
                headers: ['Content-Type' => ['multipart/form-data; boundary=XXX']],
                body: self::MULTIPART_BODY,
                parsed: false,
            ),
            function (SymfonyRequest $r) {
                $this->assertSame(['a' => '1', 'b' => ['c' => '2']], $r->request->all());

                $doc = $r->files->get('doc');
                $this->assertInstanceOf(UploadedFile::class, $doc);
                $this->assertTrue($doc->isValid());
                $this->assertSame('doc.txt', $doc->getClientOriginalName());
                $this->assertSame('text/plain', $doc->getClientMimeType());
                $this->assertSame('Doc content', $doc->getContent());

                $this->assertSame(self::MULTIPART_BODY, $r->getContent());
            },
        ];

        yield 'content-type & length added to $_SERVER' => [
            fn () => new RoadRunnerRequest(headers: [
                'content-type' => ['application/json'],
                'content-length' => ['42'],
            ]),
            function (SymfonyRequest $r) {
                $this->assertSame('application/json', $r->server->get('CONTENT_TYPE'));
                $this->assertSame('42', $r->server->get('CONTENT_LENGTH'));
            },
        ];

        yield 'numeric header name' => [
            // PHP turns the numeric string key "123" into an int key
            fn () => new RoadRunnerRequest(headers: [
                '123' => ['numeric'],
            ]),
            fn (SymfonyRequest $r) => $this->assertSame('numeric', $r->headers->get('123')),
        ];

        yield 'basic authorization' => [
            fn () => new RoadRunnerRequest(headers: [
                'Authorization' => ['Basic '.base64_encode('user:pass')],
            ]),
            function (SymfonyRequest $r) {
                $this->assertSame('user', $r->getUser());
                $this->assertSame('pass', $r->getPassword());
            },
        ];

        yield 'upload error' => [
            fn () => new RoadRunnerRequest(uploads: [
                'error' => $this->createUploadedFile('', \UPLOAD_ERR_CANT_WRITE, 'error.txt', 'plain/text'),
            ]),
            fn (SymfonyRequest $request) => $this->assertSame(\UPLOAD_ERR_CANT_WRITE, $request->files->get('error')->getError()),
        ];

        yield 'valid upload' => [
            fn () => new RoadRunnerRequest(uploads: [
                'doc1' => $this->createUploadedFile('Doc 1', \UPLOAD_ERR_OK, 'doc1.txt', 'text/plain'),
            ]),
            fn (SymfonyRequest $request) => $this->assertTrue($request->files->get('doc1')->isValid()),
        ];
    }

    /**
     * @dataProvider provideResponses
     *
     * @param Response|(\Closure(): Response)    $sfResponse
     * @param \Closure(RoadRunnerResponse): void $expectations
     */
    public function test_it_convert_symfony_response_to_roadrunner($sfResponse, \Closure $expectations)
    {
        $sfResponse = $sfResponse instanceof Response ? $sfResponse : $sfResponse();

        $innerWorker = new MockWorker();

        $innerResponders = [
            new HttpFoundationWorker\ChunkedResponder([StreamedResponse::class], 1024 * 16),
            new HttpFoundationWorker\ChunkedResponder([BinaryFileResponse::class], 1),
        ];

        if (class_exists(StreamedJsonResponse::class)) {
            $innerResponders[] = new HttpFoundationWorker\ChunkedResponder([StreamedJsonResponse::class], 1024 * 16);
        }

        if (class_exists(EventStreamResponse::class)) {
            $innerResponders[] = new HttpFoundationWorker\ChunkedResponder([EventStreamResponse::class], 1);
        }

        $innerResponders[] = new HttpFoundationWorker\BufferedResponder();

        $responder = new HttpFoundationWorker\ChainResponder($innerResponders);
        $worker = new HttpFoundationWorker($innerWorker, $responder);

        $worker->respond($sfResponse);

        $this->assertNotNull($innerWorker->responded);
        $expectations($innerWorker->responded);
        $this->assertTrue($innerWorker->responded->endOfStream);
    }

    public function provideResponses()
    {
        yield 'simple response' => [
            new Response(),
            function (RoadRunnerResponse $roadRunnerResponse) {
                $this->assertSame(200, $roadRunnerResponse->status);
                $this->assertSame('', $roadRunnerResponse->content);
                $this->assertCount(1, $roadRunnerResponse->chunks);
            },
        ];

        yield 'response with content' => [
            new Response('Hello world'),
            function (RoadRunnerResponse $response) {
                $this->assertSame('Hello world', $response->content);
                $this->assertCount(1, $response->chunks);
            },
        ];

        yield 'non 200 status code' => [
            new Response('', 404),
            fn (RoadRunnerResponse $response) => $this->assertSame(404, $response->status),
        ];

        yield 'binary file response' => [
            fn () => (new BinaryFileResponse($this->createFile('binary-response.txt', 'hello')))
                ->setChunkSize(2),
            function (RoadRunnerResponse $roadRunnerResponse) {
                $this->assertSame(200, $roadRunnerResponse->status);
                $this->assertSame('hello', $roadRunnerResponse->content);
                $this->assertCount(4, $roadRunnerResponse->chunks);
                $this->assertSame(['he', 'll', 'o', ''], $roadRunnerResponse->chunks);
            },
        ];

        yield 'binary file response with content disposition' => [
            fn () => (new BinaryFileResponse($this->createFile('binary-response.txt', 'hello')))
                ->setContentDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'file.txt'),
            function (RoadRunnerResponse $response) {
                $this->assertSame(200, $response->status);
                $this->assertSame('hello', $response->content);
                $this->assertArrayHasKey('content-disposition', $response->headers);
                $this->assertEquals(['attachment; filename=file.txt'], $response->headers['content-disposition']);
            },
        ];

        yield 'streamed response' => [
            new StreamedResponse(function () {
                echo 'hello';
                echo ' ';
                echo 'world';
            }),
            function (RoadRunnerResponse $response) {
                $this->assertSame(200, $response->status);
                $this->assertSame('hello world', $response->content);
                $this->assertCount(1, $response->chunks);
                $this->assertSame(['hello world'], $response->chunks);
            },
        ];

        yield 'cookies' => [
            function () {
                $response = new Response();

                $response->headers->setCookie(Cookie::create('hello', 'world'));

                return $response;
            },
            function (RoadRunnerResponse $response) {
                $this->assertSame(200, $response->status);
                $this->assertArrayHasKey('set-cookie', $response->headers);
                $this->assertEquals(['hello=world; path=/; httponly; samesite=lax'], $response->headers['set-cookie']);
            },
        ];

        yield 'non string headers' => [
            new Response('', 200, [
                'Foo' => 1234,
                'Bar' => new class {
                    public function __toString(): string
                    {
                        return 'bar';
                    }
                },
            ]),
            function (RoadRunnerResponse $response) {
                $this->assertSame(200, $response->status);
                $this->assertArrayHasKey('foo', $response->headers);
                $this->assertArrayHasKey('bar', $response->headers);
                $this->assertEquals(['bar'], $response->headers['bar']);
                $this->assertEquals(['1234'], $response->headers['foo']);
            },
        ];
    }

    /**
     * @dataProvider provideStreamedResponses
     *
     * @param StreamedResponse|(\Closure(): StreamedResponse) $sfResponse
     * @param non-negative-int                                $chunkSize
     * @param \Closure(RoadRunnerResponse): void              $expectations
     */
    public function test_it_convert_symfony_streamed_response_to_roadrunner(
        StreamedResponse|\Closure $sfResponse,
        int $chunkSize,
        \Closure $expectations,
    ): void {
        $sfResponse = $sfResponse instanceof StreamedResponse ? $sfResponse : $sfResponse();

        $innerWorker = new MockWorker();
        $responder = new HttpFoundationWorker\ChunkedResponder([StreamedResponse::class, StreamedJsonResponse::class], $chunkSize);
        $worker = new HttpFoundationWorker($innerWorker, $responder);
        $worker->respond($sfResponse);

        $this->assertNotNull($innerWorker->responded);
        $expectations($innerWorker->responded);
        $this->assertTrue($innerWorker->responded->endOfStream);
    }

    public function provideStreamedResponses(): iterable
    {
        yield 'streamed response from callback' => [
            new StreamedResponse(function () {
                echo 'foo';
                echo ' ';
                echo 'bar baz';
                echo ' ';
                echo 'qux';
            }),
            2,
            function (RoadRunnerResponse $response): void {
                $this->assertSame(200, $response->status);
                $this->assertSame('foo bar baz qux', $response->content);
                $this->assertCount(4, $response->chunks);
                $this->assertSame(['foo', ' bar baz', ' qux', ''], $response->chunks);
            },
        ];

        yield 'streamed response from callback 2' => [
            new StreamedResponse(function () {
                echo 'foo';
                echo ' ';
                echo 'bar baz';
                echo ' ';
                echo 'qux';
            }),
            4,
            function (RoadRunnerResponse $response): void {
                $this->assertSame(200, $response->status);
                $this->assertSame('foo bar baz qux', $response->content);
                $this->assertCount(4, $response->chunks);
                $this->assertSame(['foo ', 'bar baz', ' qux', ''], $response->chunks);
            },
        ];

        yield 'streamed response from callback 3' => [
            new StreamedResponse(function () {
                echo 'foo';
                echo ' ';
                echo 'bar baz';
                echo ' ';
                echo 'qux';
            }),
            1024 * 16,
            function (RoadRunnerResponse $response): void {
                $this->assertSame(200, $response->status);
                $this->assertSame('foo bar baz qux', $response->content);
                $this->assertCount(1, $response->chunks);
                $this->assertSame(['foo bar baz qux'], $response->chunks);
            },
        ];

        // In symfony >= 7.3.0 StreamedResponse supports iterable<string> in argument $callbackOrChunks (prev $callback)
        if (Kernel::VERSION_ID > 70300) {
            yield 'streamed response from chunks' => [
                new StreamedResponse([
                    'foo',
                    ' ',
                    'bar baz',
                    ' ',
                    'qux',
                ]),
                2,
                function (RoadRunnerResponse $response): void {
                    $this->assertSame(200, $response->status);
                    $this->assertSame('foo bar baz qux', $response->content);
                    $this->assertCount(4, $response->chunks);
                    $this->assertSame(['foo', ' bar baz', ' qux', ''], $response->chunks);
                },
            ];

            yield 'streamed response from chunks 2' => [
                new StreamedResponse([
                    'foo',
                    ' ',
                    'bar baz',
                    ' ',
                    'qux',
                ]),
                4,
                function (RoadRunnerResponse $response): void {
                    $this->assertSame(200, $response->status);
                    $this->assertSame('foo bar baz qux', $response->content);
                    $this->assertCount(4, $response->chunks);
                    $this->assertSame(['foo ', 'bar baz', ' qux', ''], $response->chunks);
                },
            ];

            yield 'streamed response from chunks 3' => [
                new StreamedResponse([
                    'foo',
                    ' ',
                    'bar baz',
                    ' ',
                    'qux',
                ]),
                1024 * 16,
                function (RoadRunnerResponse $response): void {
                    $this->assertSame(200, $response->status);
                    $this->assertSame('foo bar baz qux', $response->content);
                    $this->assertCount(1, $response->chunks);
                    $this->assertSame(['foo bar baz qux'], $response->chunks);
                },
            ];
        }

        // In symfony >= 6.3.0 supports StreamedJsonResponse
        if (Kernel::VERSION_ID > 60300) {
            yield 'streamed json response array' => [
                function () {
                    $data = [];

                    for ($i = 0; $i < 3; ++$i) {
                        $data[] = ['id' => $i, 'data' => 'Some data value'];
                    }

                    return new StreamedJsonResponse($data);
                },
                10,
                function (RoadRunnerResponse $response): void {
                    $this->assertSame(200, $response->status);
                    $this->assertSame(
                        '[{"id":0,"data":"Some data value"},{"id":1,"data":"Some data value"},{"id":2,"data":"Some data value"}]',
                        $response->content,
                    );
                    $this->assertCount(2, $response->chunks);
                    $this->assertSame(
                        [
                            '[{"id":0,"data":"Some data value"},{"id":1,"data":"Some data value"},{"id":2,"data":"Some data value"}]',
                            '',
                        ],
                        $response->chunks,
                    );
                },
            ];

            yield 'streamed json response iterable' => [
                function () {
                    $data = [];

                    for ($i = 0; $i < 3; ++$i) {
                        $data[] = ['id' => $i, 'data' => 'Some data value'];
                    }

                    return new StreamedJsonResponse(new \ArrayObject($data));
                },
                10,
                function (RoadRunnerResponse $response): void {
                    $this->assertSame(200, $response->status);
                    $this->assertSame(
                        '[{"id":0,"data":"Some data value"},{"id":1,"data":"Some data value"},{"id":2,"data":"Some data value"}]',
                        $response->content,
                    );
                    $this->assertCount(4, $response->chunks);
                    $this->assertSame(
                        [
                            '[{"id":0,"data":"Some data value"}',
                            ',{"id":1,"data":"Some data value"}',
                            ',{"id":2,"data":"Some data value"}',
                            ']',
                        ],
                        $response->chunks,
                    );
                },
            ];
        }
    }

    public function test_multipart_uploads_are_removed_on_next_request()
    {
        $innerWorker = new MockWorker();
        $worker = new HttpFoundationWorker($innerWorker, new HttpFoundationWorker\BufferedResponder());

        $innerWorker->nextRequest = new RoadRunnerRequest(
            method: 'POST',
            headers: ['Content-Type' => ['multipart/form-data; boundary=XXX']],
            body: self::MULTIPART_BODY,
            parsed: false,
        );
        $tmpFile = $worker->waitRequest()->files->get('doc')->getPathname();

        $this->assertFileExists($tmpFile);

        $innerWorker->nextRequest = new RoadRunnerRequest();
        $worker->waitRequest();

        $this->assertFileDoesNotExist($tmpFile);
    }

    public function test_it_overrides_SERVER_global()
    {
        $rrRequest = new RoadRunnerRequest(
            remoteAddr: '10.0.0.2',
            uri: 'https://localhost/foo/bar?hello=world',
            headers: [
                'Hello-World-Header' => ['World'],
            ]
        );

        $innerWorker = new MockWorker();
        $innerWorker->nextRequest = $rrRequest;

        $worker = new HttpFoundationWorker($innerWorker, new HttpFoundationWorker\BufferedResponder());
        $symfonyRequest = $worker->waitRequest();

        $this->assertSame('10.0.0.2', $symfonyRequest->server->get('REMOTE_ADDR'));
        $this->assertSame('10.0.0.2', $_SERVER['REMOTE_ADDR']);

        $this->assertSame('/foo/bar?hello=world', $symfonyRequest->server->get('REQUEST_URI'));
        $this->assertSame('/foo/bar?hello=world', $_SERVER['REQUEST_URI']);

        $this->assertSame('World', $_SERVER['HTTP_HELLO_WORLD_HEADER']);

        $rrRequest = new RoadRunnerRequest();
        $innerWorker->nextRequest = $rrRequest;
        $newSymfonyRequest = $worker->waitRequest();

        $this->assertArrayNotHasKey('HTTP_HELLO_WORLD_HEADER', $_SERVER);
    }

    public function test_it_removes_underscores_from_headers()
    {
        $originalServer = $_SERVER;
        unset($_SERVER['CONTENT_TYPE'], $_SERVER['CONTENT_LENGTH'], $_SERVER['HTTP_ONLY_UNDERSCORE'], $_SERVER['HTTP_HELLO_WORLD_HEADER']);

        try {
            $rrRequest = new RoadRunnerRequest(
                headers: [
                    'Hello-World-Header' => ['World'],
                    'Hello_World_Header' => ['Fake'],
                    'Only_Underscore' => ['Ignored'],
                    'Content_Type' => ['text/evil'],
                    'Content_Length' => ['999'],
                ],
                query: ['hello' => 'world'],
            );

            $innerWorker = new MockWorker();
            $innerWorker->nextRequest = $rrRequest;

            $worker = new HttpFoundationWorker($innerWorker, new HttpFoundationWorker\BufferedResponder());
            $symfonyRequest = $worker->waitRequest();

            $this->assertEquals('World', $symfonyRequest->headers->get('Hello-World-Header'));
            $this->assertEquals('World', $_SERVER['HTTP_HELLO_WORLD_HEADER']);
            $this->assertFalse($symfonyRequest->headers->has('Only-Underscore'));
            $this->assertFalse($symfonyRequest->headers->has('Only_Underscore'));
            $this->assertArrayNotHasKey('HTTP_ONLY_UNDERSCORE', $_SERVER);
            $this->assertFalse($symfonyRequest->headers->has('Content-Type'));
            $this->assertArrayNotHasKey('CONTENT_TYPE', $_SERVER);
            $this->assertFalse($symfonyRequest->headers->has('Content-Length'));
            $this->assertArrayNotHasKey('CONTENT_LENGTH', $_SERVER);
        } finally {
            $_SERVER = $originalServer;
        }
    }

    public function test_it_prevents_spoofing_trusted_forwarded_headers_with_underscores()
    {
        $originalServer = $_SERVER;
        unset($_SERVER['HTTPS']);

        SymfonyRequest::setTrustedProxies(
            ['10.0.0.1'],
            SymfonyRequest::HEADER_X_FORWARDED_FOR
            | SymfonyRequest::HEADER_X_FORWARDED_HOST
            | SymfonyRequest::HEADER_X_FORWARDED_PROTO
            | SymfonyRequest::HEADER_X_FORWARDED_PORT
        );

        try {
            $innerWorker = new MockWorker();
            $worker = new HttpFoundationWorker($innerWorker, new HttpFoundationWorker\BufferedResponder());

            // Underscore headers alone cannot stand in for trusted X-Forwarded-* headers
            $innerWorker->nextRequest = new RoadRunnerRequest(
                remoteAddr: '10.0.0.1',
                uri: 'http://app.example/',
                headers: [
                    'Host' => ['app.example'],
                    'X_Forwarded_Host' => ['evil.example'],
                    'X_Forwarded_For' => ['127.0.0.1'],
                    'X_Forwarded_Proto' => ['https'],
                    'X_Forwarded_Port' => ['8443'],
                ],
            );

            $symfonyRequest = $worker->waitRequest();

            $this->assertSame('app.example', $symfonyRequest->getHost());
            $this->assertSame('10.0.0.1', $symfonyRequest->getClientIp());
            $this->assertSame('http', $symfonyRequest->getScheme());
            $this->assertSame(80, $symfonyRequest->getPort());

            // Underscore headers cannot override real X-Forwarded-* headers set by the proxy
            $innerWorker->nextRequest = new RoadRunnerRequest(
                remoteAddr: '10.0.0.1',
                uri: 'http://app.example/',
                headers: [
                    'Host' => ['app.example'],
                    'X-Forwarded-Host' => ['trusted.example'],
                    'X_Forwarded_Host' => ['evil.example'],
                    'X-Forwarded-For' => ['203.0.113.9'],
                    'X_Forwarded_For' => ['127.0.0.1'],
                ],
            );

            $symfonyRequest = $worker->waitRequest();

            $this->assertSame('trusted.example', $symfonyRequest->getHost());
            $this->assertSame('203.0.113.9', $symfonyRequest->getClientIp());

            // Mixed underscore and hyphen header names are also ignored
            $innerWorker->nextRequest = new RoadRunnerRequest(
                remoteAddr: '10.0.0.1',
                uri: 'http://app.example/',
                headers: [
                    'Host' => ['app.example'],
                    'X-Forwarded-For' => ['203.0.113.9'],
                    'x_forwarded-for' => ['127.0.0.1'],
                ],
            );

            $symfonyRequest = $worker->waitRequest();

            $this->assertSame(['203.0.113.9'], $symfonyRequest->headers->all('X-Forwarded-For'));
            $this->assertSame('203.0.113.9', $symfonyRequest->getClientIp());

            // Pre-existing HTTP_* server params matching underscore headers are also cleared
            $_SERVER['HTTP_X_FORWARDED_FOR'] = '127.0.0.1';
            $workerWithServerHeader = new HttpFoundationWorker($innerWorker, new HttpFoundationWorker\BufferedResponder());

            $innerWorker->nextRequest = new RoadRunnerRequest(
                remoteAddr: '10.0.0.1',
                uri: 'http://app.example/',
                headers: [
                    'Host' => ['app.example'],
                    'X_Forwarded_For' => ['127.0.0.1'],
                ],
            );

            $symfonyRequest = $workerWithServerHeader->waitRequest();

            $this->assertSame([], $symfonyRequest->headers->all('X-Forwarded-For'));
            $this->assertSame('10.0.0.1', $symfonyRequest->getClientIp());

            $innerWorker->nextRequest = new RoadRunnerRequest(
                remoteAddr: '10.0.0.1',
                uri: 'http://app.example/',
                headers: [
                    'Host' => ['app.example'],
                    'X-Forwarded-For' => ['203.0.113.9'],
                    'X_Forwarded_For' => ['127.0.0.1'],
                ],
            );

            $symfonyRequest = $workerWithServerHeader->waitRequest();

            $this->assertSame(['203.0.113.9'], $symfonyRequest->headers->all('X-Forwarded-For'));
            $this->assertSame('203.0.113.9', $symfonyRequest->getClientIp());
        } finally {
            SymfonyRequest::setTrustedProxies([], -1);
            $_SERVER = $originalServer;
        }
    }

    /**
     * @dataProvider provideQueryStringSyncCases
     */
    public function test_it_keeps_query_string_in_sync_with_query_bag(string $uri, string $rawQuery, array $expectedQuery, string $expectedQueryString)
    {
        parse_str($rawQuery, $query);

        $innerWorker = new MockWorker();
        $innerWorker->nextRequest = new RoadRunnerRequest(
            uri: $uri,
            query: $query,
        );

        $worker = new HttpFoundationWorker($innerWorker, new HttpFoundationWorker\BufferedResponder());
        $symfonyRequest = $worker->waitRequest();

        $this->assertSame($expectedQuery, $symfonyRequest->query->all());
        $this->assertSame($expectedQueryString, $symfonyRequest->server->get('QUERY_STRING'));
        $this->assertSame((parse_url($uri, \PHP_URL_PATH) ?? '').'?'.$expectedQueryString, $symfonyRequest->getRequestUri());
        parse_str((string) $symfonyRequest->server->get('QUERY_STRING'), $parsedServerQuery);
        $this->assertSame($symfonyRequest->query->all(), $parsedServerQuery);
    }

    public function provideQueryStringSyncCases(): iterable
    {
        yield 'duplicate parameter after fragment' => [
            'http://app.example/article?id=1#&id=2',
            'id=1#&id=2',
            ['id' => '2'],
            'id=2',
        ];

        yield 'extra parameter after ampersand and fragment' => [
            'http://app.example/article?id=1&#&admin=1',
            'id=1&#&admin=1',
            ['id' => '1', '#' => '', 'admin' => '1'],
            'id=1&%23=&admin=1',
        ];

        yield 'nested array parameter overridden after fragment' => [
            'http://app.example/download?user[id]=1#&user[id]=2',
            'user[id]=1#&user[id]=2',
            ['user' => ['id' => '2']],
            'user%5Bid%5D=2',
        ];

        yield 'empty query before fragment' => [
            'http://app.example/article?#&id=2',
            '#&id=2',
            ['#' => '', 'id' => '2'],
            '%23=&id=2',
        ];
    }

    public function test_it_preserves_query_string_when_in_sync_with_query_bag()
    {
        $innerWorker = new MockWorker();
        $innerWorker->nextRequest = new RoadRunnerRequest(
            uri: 'http://app.example/path?b=1&a=%41&c%5B%5D=x+y',
            query: ['b' => '1', 'a' => 'A', 'c' => ['x y']],
        );

        $worker = new HttpFoundationWorker($innerWorker, new HttpFoundationWorker\BufferedResponder());
        $symfonyRequest = $worker->waitRequest();

        $this->assertSame('b=1&a=%41&c%5B%5D=x+y', $symfonyRequest->server->get('QUERY_STRING'));
        $this->assertSame('/path?b=1&a=%41&c%5B%5D=x+y', $symfonyRequest->getRequestUri());
    }

    public function test_it_keeps_uri_query_string_when_query_bag_is_empty()
    {
        $innerWorker = new MockWorker();
        $innerWorker->nextRequest = new RoadRunnerRequest(
            uri: 'http://app.example/path?a=1',
            query: [],
        );

        $worker = new HttpFoundationWorker($innerWorker, new HttpFoundationWorker\BufferedResponder());
        $symfonyRequest = $worker->waitRequest();

        $this->assertSame('a=1', $symfonyRequest->server->get('QUERY_STRING'));
        $this->assertSame('/path?a=1', $symfonyRequest->getRequestUri());
    }

    /**
     * @dataProvider provideSignedUriTamperingCases
     */
    public function test_it_rejects_tampered_signed_uris_with_fragment(string $baseUri, string $suffix)
    {
        if (!class_exists(UriSigner::class)) {
            $this->markTestSkipped('Symfony\Component\HttpFoundation\UriSigner is not available.');
        }

        $signer = new UriSigner('secret');
        $signed = $signer->sign($baseUri);
        $corrupted = $signed.$suffix;
        $rawQuery = (string) substr($corrupted, (int) strpos($corrupted, '?') + 1);
        parse_str($rawQuery, $query);

        $innerWorker = new MockWorker();
        $innerWorker->nextRequest = new RoadRunnerRequest(
            uri: $corrupted,
            query: $query,
        );

        $worker = new HttpFoundationWorker($innerWorker, new HttpFoundationWorker\BufferedResponder());
        $symfonyRequest = $worker->waitRequest();

        $this->assertFalse($signer->checkRequest($symfonyRequest));
    }

    public function provideSignedUriTamperingCases(): iterable
    {
        yield 'duplicate parameter after #' => [
            'http://app.example/download?user_id=1',
            '#&user_id=2',
        ];

        yield 'extra parameter after &# ' => [
            'http://app.example/download?user_id=1',
            '&#&admin=1',
        ];

        yield 'nested array parameter after #' => [
            'http://app.example/download?user[id]=1',
            '#&user[id]=2',
        ];
    }

    private function createUploadedFile(string $content, int $error, string $clientFileName, string $clientMediaType)
    {
        $tmpPath = $this->createFile($clientFileName, $content);

        return [
            'name' => $clientFileName,
            'error' => $error,
            'tmpName' => $tmpPath,
            'size' => filesize($tmpPath),
            'mime' => $clientFileName,
        ];
    }

    private function createFile(string $path, string $content): string
    {
        $tmpPath = self::$vfs->url().'/'.$path;

        file_put_contents($tmpPath, $content);

        return $tmpPath;
    }
}

/**
 * @internal
 */
final class RoadRunnerResponse
{
    public int $status;
    public string $content;
    public array $headers;
    public bool $endOfStream;
    /** @var list<string> */
    public array $chunks;

    public function __construct(int $status, string $content, array $headers, bool $endOfStream)
    {
        $this->status = $status;
        $this->content = $content;
        $this->headers = $headers;
        $this->endOfStream = $endOfStream;
        $this->chunks[] = $content;
    }

    public function withChunk(string $chunk, bool $endOfStream): self
    {
        $response = new self(
            status: $this->status,
            content: $this->content.$chunk,
            headers: $this->headers,
            endOfStream: $endOfStream,
        );
        $response->chunks = array_merge($this->chunks, [$chunk]);

        return $response;
    }
}

class MockWorker implements HttpWorkerInterface
{
    public ?RoadRunnerResponse $responded = null;
    public ?RoadRunnerRequest $nextRequest = null;

    public function waitRequest(): ?RoadRunnerRequest
    {
        $req = $this->nextRequest;
        $this->nextRequest = null;

        return $req;
    }

    public function respond(int $status, string|\Generator $body, array $headers = [], bool $endOfStream = true): void
    {
        if ($body instanceof \Generator) {
            throw new \LogicException('Generator body not supported.');
        }

        if (null === $this->responded || true === $this->responded->endOfStream) {
            $this->responded = new RoadRunnerResponse($status, $body, $headers, $endOfStream);
        } else {
            $this->responded = $this->responded->withChunk($body, $endOfStream);
        }
    }

    public function getWorker(): WorkerInterface
    {
        throw new \LogicException('Not implemented');
    }
}
