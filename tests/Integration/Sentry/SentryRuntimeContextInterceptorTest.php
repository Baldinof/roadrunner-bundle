<?php

declare(strict_types=1);

namespace Tests\Baldinof\RoadRunnerBundle\Integration\Sentry;

use Baldinof\RoadRunnerBundle\Integration\Sentry\SentryRuntimeContextInterceptor;
use Baldinof\RoadRunnerBundle\RoadRunnerBridge\GrpcRequest;
use Baldinof\RoadRunnerBundle\RoadRunnerBridge\GrpcRequestInvokerInterface;
use PHPUnit\Framework\TestCase;
use Sentry\Breadcrumb;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Spiral\RoadRunner\GRPC\Context;
use Spiral\RoadRunner\GRPC\Method;
use Tests\Baldinof\RoadRunnerBundle\Grpc\FakeGrpcService;

use function Baldinof\RoadRunnerBundle\consumes;

final class SentryRuntimeContextInterceptorTest extends TestCase
{
    /** @var list<Event> */
    public static array $events = [];

    public function setUp(): void
    {
        if (!class_exists(SentrySdk::class) || !method_exists(SentrySdk::class, 'startContext') || !class_exists(\Sentry\State\IsolationScope::class)) {
            $this->markTestSkipped('Requires sentry/sentry >= 5.');
        }

        self::$events = [];

        $builder = ClientBuilder::create(['default_integrations' => false]);
        $builder->setTransport(new class implements TransportInterface {
            public function send(Event $event): Result
            {
                SentryRuntimeContextInterceptorTest::$events[] = $event;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        });

        SentrySdk::init($builder->getClient());
    }

    public function tearDown(): void
    {
        SentrySdk::endContext();
    }

    public function test_it_isolates_the_scope_of_each_invocation(): void
    {
        $interceptor = new SentryRuntimeContextInterceptor();

        consumes($interceptor->intercept($this->request(), $this->invoker(static function (): void {
            \Sentry\addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'category', 'Contamination from previous invocations'));
            \Sentry\captureMessage('first');
        })));

        consumes($interceptor->intercept($this->request(), $this->invoker(static function (): void {
            \Sentry\captureMessage('second');
        })));

        $this->assertCount(2, self::$events);
        $this->assertCount(1, self::$events[0]->getBreadcrumbs());
        $this->assertSame([], self::$events[1]->getBreadcrumbs());
    }

    public function test_it_ends_the_context_even_if_the_invocation_fails(): void
    {
        $interceptor = new SentryRuntimeContextInterceptor();

        try {
            consumes($interceptor->intercept($this->request(), $this->invoker(static function (): void {
                \Sentry\addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'category', 'Contamination from a failed invocation'));

                throw new \RuntimeException('Oops');
            })));
            $this->fail('The exception should be rethrown.');
        } catch (\RuntimeException) {
        }

        consumes($interceptor->intercept($this->request(), $this->invoker(static function (): void {
            \Sentry\captureMessage('next');
        })));

        $this->assertCount(1, self::$events);
        $this->assertSame([], self::$events[0]->getBreadcrumbs());
    }

    private function request(): GrpcRequest
    {
        return new GrpcRequest(
            new FakeGrpcService(),
            Method::parse((new \ReflectionClass(FakeGrpcService::class))->getMethod('fake')),
            new Context([]),
            ''
        );
    }

    private function invoker(\Closure $onInvoke): GrpcRequestInvokerInterface
    {
        return new class($onInvoke) implements GrpcRequestInvokerInterface {
            public function __construct(private \Closure $onInvoke)
            {
            }

            public function invoke(GrpcRequest $request): string
            {
                ($this->onInvoke)();

                return '';
            }
        };
    }
}
