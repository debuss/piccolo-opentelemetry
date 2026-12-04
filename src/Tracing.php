<?php declare(strict_types=1);

namespace Piccolo\OpenTelemetry;

use Closure;
use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Trace\{SpanInterface, SpanKind, StatusCode, TracerInterface};
use Throwable;

/**
 * Traces the work of the application, injected where it is needed:
 *
 *  $posts = $this->tracing->span('posts.sort', fn (SpanInterface $span) => $this->sort($posts), ['posts.count' => count($posts)]);
 *
 * The span is a child of the current one (the request, a procedure, ...), ended and no longer current once the callback
 * returns or throws (its exception being recorded): nothing is left for the next request of a worker.
 */
final readonly class Tracing
{

    public function __construct(
        private Telemetry $telemetry
    ) {}

    /**
     * @template T
     * @param non-empty-string $name
     * @param Closure(SpanInterface): T $callback
     * @param iterable<non-empty-string, bool|int|float|string|array<bool|int|float|string>|null> $attributes
     * @param SpanKind::KIND_* $kind
     * @return T
     */
    public function span(string $name, Closure $callback, iterable $attributes = [], int $kind = SpanKind::KIND_INTERNAL): mixed
    {
        $span = $this->telemetry->tracer()->spanBuilder($name)
            ->setSpanKind($kind)
            ->setAttributes($attributes)
            ->startSpan();

        $scope = $span->activate();

        try {
            return $callback($span);
        } catch (Throwable $exception) {
            $span->recordException($exception)->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());

            throw $exception;
        } finally {
            $scope->detach();
            $span->end();
        }
    }

    /**
     * The tracer, for the spans that cannot be wrapped in a callback.
     */
    public function tracer(): TracerInterface
    {
        return $this->telemetry->tracer();
    }

    /**
     * The meter, for the metrics of the application (counters, histograms, ...).
     */
    public function meter(): MeterInterface
    {
        return $this->telemetry->meter();
    }
}
