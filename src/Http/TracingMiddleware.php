<?php declare(strict_types=1);

namespace Piccolo\OpenTelemetry\Http;

use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Trace\{SpanKind, StatusCode};
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\Context\Propagation\TextMapPropagatorInterface;
use OpenTelemetry\SemConv\Attributes\{ClientAttributes,
    ErrorAttributes,
    HttpAttributes,
    ServerAttributes,
    UrlAttributes,
    UserAgentAttributes};
use Piccolo\OpenTelemetry\Telemetry;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\{MiddlewareInterface, RequestHandlerInterface};
use Throwable;

/**
 * TracingMiddleware
 *
 * Traces each request (a server span) and measures its duration (`http.server.request.duration`), piped first so that
 * it covers the whole pipeline. The span continues the trace of the `traceparent` header sent by Caddy (with its
 * `tracing` directive) or by a client, and is named after the route once known (see RouteSpanMiddleware), e.g.
 * `GET /api/v1/posts/{id}`. A 5xx response marks it as an error, with the exception recorded by the ErrorListener.
 *
 * The span is the current one during the request, so that the spans of the procedures, of the HTTP calls and of the
 * application are its children; it is not the current one anymore after the request, even in a worker.
 *
 * The query string is not recorded: it can hold secrets (tokens, ...).
 */
final readonly class TracingMiddleware implements MiddlewareInterface
{

    private HistogramInterface $duration;

    private TextMapPropagatorInterface $propagator;

    public function __construct(
        private Telemetry $telemetry,
        ?TextMapPropagatorInterface $propagator = null
    ) {
        $this->propagator = $propagator ?? TraceContextPropagator::getInstance();
        $this->duration = $telemetry->meter()->createHistogram(
            'http.server.request.duration',
            's',
            'Duration of HTTP server requests.',
            ['ExplicitBucketBoundaries' => [0.005, 0.01, 0.025, 0.05, 0.075, 0.1, 0.25, 0.5, 0.75, 1, 2.5, 5, 7.5, 10]]
        );
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$this->telemetry->enabled()) {
            return $handler->handle($request);
        }

        $parent = $this->propagator->extract($request, new RequestHeaders());
        $method = $request->getMethod() ?: 'HTTP';
        $uri = $request->getUri();
        $client = $request->getServerParams()['REMOTE_ADDR'] ?? null;

        $span = $this->telemetry->tracer()->spanBuilder($method)
            ->setParent($parent)
            ->setSpanKind(SpanKind::KIND_SERVER)
            ->setAttribute(HttpAttributes::HTTP_REQUEST_METHOD, $method)
            ->setAttribute(UrlAttributes::URL_PATH, $uri->getPath())
            ->setAttribute(UrlAttributes::URL_SCHEME, $uri->getScheme() ?: 'http')
            ->setAttribute(ServerAttributes::SERVER_ADDRESS, $uri->getHost() ?: null)
            ->setAttribute(ServerAttributes::SERVER_PORT, $uri->getPort())
            ->setAttribute(UserAgentAttributes::USER_AGENT_ORIGINAL, $request->getHeaderLine('User-Agent') ?: null)
            ->setAttribute(ClientAttributes::CLIENT_ADDRESS, is_string($client) ? $client : null)
            ->startSpan();

        $scope = $span->storeInContext($parent)->activate();
        $telemetry = new RequestTelemetry();
        $start = hrtime(true);
        $status = null;

        try {
            $response = $handler->handle($request->withAttribute(RequestTelemetry::class, $telemetry));
            $status = $response->getStatusCode();

            return $response;
        } catch (Throwable $exception) {
            $span->recordException($exception);
            $telemetry->errorType ??= $exception::class;

            throw $exception;
        } finally {
            $scope->detach();

            $attributes = [
                HttpAttributes::HTTP_REQUEST_METHOD => $method,
                UrlAttributes::URL_SCHEME => $uri->getScheme() ?: 'http',
            ];

            if ($status !== null) {
                $attributes[HttpAttributes::HTTP_RESPONSE_STATUS_CODE] = $status;
            }
            if ($telemetry->route !== null) {
                $attributes[HttpAttributes::HTTP_ROUTE] = $telemetry->route;
                $span->updateName(sprintf('%s %s', $method, $telemetry->route));
            }
            if ($status === null || $status >= 500) {
                $attributes[ErrorAttributes::ERROR_TYPE] = $telemetry->errorType ?? (string)$status;
                $span->setStatus(StatusCode::STATUS_ERROR);
            }

            $span->setAttributes($attributes)->end();
            $this->duration->record((hrtime(true) - $start) / 1e9, $attributes);
        }
    }
}
