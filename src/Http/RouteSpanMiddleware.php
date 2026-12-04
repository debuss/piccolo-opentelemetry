<?php declare(strict_types=1);

namespace Piccolo\OpenTelemetry\Http;

use Mezzio\Router\RouteResult;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\{MiddlewareInterface, RequestHandlerInterface};

/**
 * RouteSpanMiddleware
 *
 * Gives the route matched by the RouteMiddleware to the span and the metrics of the request (`http.route`), piped right
 * after the RouteMiddleware: the span of `/api/v1/posts/42` is named `GET /api/v1/posts[/{id:\d+}]`, so that the
 * requests of a route are grouped whatever their parameters.
 */
final readonly class RouteSpanMiddleware implements MiddlewareInterface
{

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $result = $request->getAttribute(RouteResult::class);
        $telemetry = $request->getAttribute(RequestTelemetry::class);

        if ($result instanceof RouteResult && $telemetry instanceof RequestTelemetry) {
            $route = $result->getMatchedRoute();

            if ($route !== false) {
                $telemetry->route = $route->getPath();
            }
        }

        return $handler->handle($request);
    }
}
