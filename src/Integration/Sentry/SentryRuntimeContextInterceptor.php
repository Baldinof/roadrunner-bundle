<?php

declare(strict_types=1);

namespace Baldinof\RoadRunnerBundle\Integration\Sentry;

use Baldinof\RoadRunnerBundle\Grpc\InterceptorInterface;
use Baldinof\RoadRunnerBundle\RoadRunnerBridge\GrpcRequest;
use Baldinof\RoadRunnerBundle\RoadRunnerBridge\GrpcRequestInvokerInterface;
use Sentry\SentrySdk;

/**
 * Isolate and flush Sentry data per gRPC invocation, for sentry-symfony >= 6.
 *
 * HTTP requests are handled by the `RuntimeContextListener` of sentry-symfony, but gRPC invocations do not go through the HTTP kernel.
 */
final class SentryRuntimeContextInterceptor implements InterceptorInterface
{
    public function intercept(GrpcRequest $invocation, GrpcRequestInvokerInterface $next): \Iterator
    {
        SentrySdk::startContext();

        try {
            yield $next->invoke($invocation);
        } finally {
            SentrySdk::endContext();
        }
    }
}
