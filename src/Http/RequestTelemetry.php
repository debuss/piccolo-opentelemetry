<?php declare(strict_types=1);

namespace Piccolo\OpenTelemetry\Http;

/**
 * What the middlewares learn about a request for its span and its metrics, given to them in the attribute of the
 * request set by the TracingMiddleware: the route (RouteSpanMiddleware) and the type of its error (ErrorListener).
 *
 * @internal
 */
final class RequestTelemetry
{

    public ?string $route = null;

    public ?string $errorType = null;
}
