<?php declare(strict_types=1);

namespace Piccolo\OpenTelemetry\Http;

use OpenTelemetry\API\Trace\Span;
use Psr\Http\Message\{RequestInterface, ResponseInterface, ServerRequestInterface};
use Throwable;

/**
 * Records the errors caught by the ErrorHandler and the ProblemDetailsMiddleware on the span of the request (attached
 * to both by the service provider): the exception event, and its class as `error.type` of a 5xx response.
 */
final readonly class ErrorListener
{

    public function __invoke(Throwable $error, RequestInterface $request, ResponseInterface $response): void
    {
        $span = Span::getCurrent();
        if (!$span->isRecording()) {
            return;
        }

        $span->recordException($error);

        $telemetry = $request instanceof ServerRequestInterface ? $request->getAttribute(RequestTelemetry::class) : null;
        if ($telemetry instanceof RequestTelemetry) {
            $telemetry->errorType = $error::class;
        }
    }
}
