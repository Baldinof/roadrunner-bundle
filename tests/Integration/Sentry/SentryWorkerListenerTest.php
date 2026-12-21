<?php

declare(strict_types=1);

namespace Tests\Baldinof\RoadRunnerBundle\Integration\Sentry;

use Baldinof\RoadRunnerBundle\Event\WorkerExceptionEvent;
use Baldinof\RoadRunnerBundle\Event\WorkerStopEvent;
use Baldinof\RoadRunnerBundle\Integration\Sentry\SentryWorkerListener;
use PHPUnit\Framework\TestCase;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

final class SentryWorkerListenerTest extends TestCase
{
    /** @var list<Event> */
    public static array $events = [];

    public static int $closed = 0;

    public function setUp(): void
    {
        if (!class_exists(\Sentry\State\IsolationScope::class)) {
            $this->markTestSkipped('Requires sentry/sentry >= 5.');
        }

        self::$events = [];
        self::$closed = 0;

        $builder = ClientBuilder::create(['default_integrations' => false]);
        $builder->setTransport(new class implements TransportInterface {
            public function send(Event $event): Result
            {
                SentryWorkerListenerTest::$events[] = $event;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                ++SentryWorkerListenerTest::$closed;

                return new Result(ResultStatus::success());
            }
        });

        SentrySdk::init($builder->getClient());
    }

    public function test_it_reports_worker_exceptions(): void
    {
        (new SentryWorkerListener())->onWorkerException(new WorkerExceptionEvent(new \RuntimeException('Worker failure')));

        $this->assertCount(1, self::$events);
        $this->assertSame('Worker failure', self::$events[0]->getExceptions()[0]->getValue());
    }

    public function test_it_flushes_the_client_when_the_worker_stops(): void
    {
        (new SentryWorkerListener())->onWorkerStop(new WorkerStopEvent());

        $this->assertGreaterThan(0, self::$closed);
    }
}
