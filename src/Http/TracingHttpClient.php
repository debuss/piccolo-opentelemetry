<?php declare(strict_types=1);

namespace Piccolo\OpenTelemetry\Http;

use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Trace\{SpanKind, StatusCode};
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\Context\Propagation\TextMapPropagatorInterface;
use OpenTelemetry\SemConv\Attributes\{ErrorAttributes, HttpAttributes, ServerAttributes, UrlAttributes};
use Piccolo\OpenTelemetry\Telemetry;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\{RequestInterface, ResponseInterface};
use Throwable;

/**
 * A PSR-18 client tracing its requests (a client span, child of the span of the current request) and measuring their
 * duration (`http.client.request.duration`). The trace context is sent in the `traceparent` header, so that a service
 * called, if traced too, continues the trace. A 4xx or 5xx response marks the span as an error.
 *
 *  $builder->singleton(ClientInterface::class, static fn (Telemetry $telemetry) =>
 *      new TracingHttpClient(new Http\Client\Curl\Client(), $telemetry)
 *  );
 *
 * The query string and the credentials of the URI are not recorded.
 */
final readonly class TracingHttpClient implements ClientInterface
{

    private HistogramInterface $duration;

    private TextMapPropagatorInterface $propagator;

    public function __construct(
        private ClientInterface $client,
        private Telemetry $telemetry,
        ?TextMapPropagatorInterface $propagator = null
    ) {
        $this->propagator = $propagator ?? TraceContextPropagator::getInstance();
        $this->duration = $telemetry->meter()->createHistogram(
            'http.client.request.duration',
            's',
            'Duration of HTTP client requests.',
            ['ExplicitBucketBoundaries' => [0.005, 0.01, 0.025, 0.05, 0.075, 0.1, 0.25, 0.5, 0.75, 1, 2.5, 5, 7.5, 10]]
        );
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        if (!$this->telemetry->enabled()) {
            return $this->client->sendRequest($request);
        }

        $method = $request->getMethod() ?: 'HTTP';
        $uri = $request->getUri();
        $attributes = [
            HttpAttributes::HTTP_REQUEST_METHOD => $method,
            ServerAttributes::SERVER_ADDRESS => $uri->getHost(),
            ServerAttributes::SERVER_PORT => $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80),
        ];

        $span = $this->telemetry->tracer()->spanBuilder($method)
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttributes($attributes)
            ->setAttribute(UrlAttributes::URL_FULL, (string)$uri->withUserInfo('')->withQuery('')->withFragment(''))
            ->startSpan();

        $scope = $span->activate();
        $start = hrtime(true);

        try {
            // The traceparent (and tracestate) of the client span, for the service called
            $carrier = $request;
            $this->propagator->inject($carrier, new RequestHeaders());

            $response = $this->client->sendRequest($carrier instanceof RequestInterface ? $carrier : $request);
            $status = $response->getStatusCode();

            $attributes[HttpAttributes::HTTP_RESPONSE_STATUS_CODE] = $status;
            if ($status >= 400) {
                $attributes[ErrorAttributes::ERROR_TYPE] = (string)$status;
                $span->setStatus(StatusCode::STATUS_ERROR);
            }

            return $response;
        } catch (Throwable $exception) {
            $attributes[ErrorAttributes::ERROR_TYPE] = $exception::class;
            $span->recordException($exception)->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());

            throw $exception;
        } finally {
            $scope->detach();
            $span->setAttributes($attributes)->end();
            $this->duration->record((hrtime(true) - $start) / 1e9, $attributes);
        }
    }
}
