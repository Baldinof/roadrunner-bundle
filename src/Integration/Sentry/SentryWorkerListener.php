<?php

declare(strict_types=1);

namespace Baldinof\RoadRunnerBundle\Integration\Sentry;

use Baldinof\RoadRunnerBundle\Event\WorkerExceptionEvent;
use Baldinof\RoadRunnerBundle\Event\WorkerStopEvent;
use Sentry\SentrySdk;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Flush Sentry when the worker stops and report worker exceptions, for sentry-symfony >= 6 (no hubs).
 */
final class SentryWorkerListener implements EventSubscriberInterface
{
    public function onWorkerStop(WorkerStopEvent $event): void
    {
        SentrySdk::flush();
    }

    public function onWorkerException(WorkerExceptionEvent $event): void
    {
        \Sentry\captureException($event->getException());
    }

    public static function getSubscribedEvents(): array
    {
        return [
            WorkerStopEvent::class => 'onWorkerStop',
            WorkerExceptionEvent::class => 'onWorkerException',
        ];
    }
}
