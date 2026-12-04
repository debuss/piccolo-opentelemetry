<?php declare(strict_types=1);

namespace Tests\Fixtures;

use ArrayObject;
use Closure;
use OpenTelemetry\SDK\Logs\Exporter\InMemoryExporter as LogExporter;
use OpenTelemetry\SDK\Logs\ReadableLogRecord;
use OpenTelemetry\SDK\Metrics\Data\{Histogram, HistogramDataPoint, Metric};
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter as MetricExporter;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter as SpanExporter;
use Piccolo\OpenTelemetry\{Telemetry, TelemetryConfig};

/**
 * A telemetry exported to the in-memory exporters of the SDK, used by the fixture application instead of the OTLP one.
 */
final class MemoryTelemetry
{

    public static ?self $current = null;

    public readonly SpanExporter $spanExporter;

    public readonly MetricExporter $metricExporter;

    public readonly LogExporter $logExporter;

    public readonly Telemetry $telemetry;

    /**
     * @param (Closure(): float)|null $clock
     */
    public function __construct(int $exportEveryRequests = 1000, int $exportAfterSeconds = 0, ?Closure $clock = null, float $samplerRatio = 1.0)
    {
        $this->spanExporter = new SpanExporter();
        $this->metricExporter = new MetricExporter();
        $this->logExporter = new LogExporter();

        $this->telemetry = Telemetry::fromExporters(
            $this->spanExporter,
            $this->metricExporter,
            $this->logExporter,
            new TelemetryConfig(
                true,
                serviceName: 'fixture',
                serviceVersion: '1.2.3',
                environment: 'test',
                samplerRatio: $samplerRatio,
                exportEveryRequests: max(1, $exportEveryRequests),
                exportAfterSeconds: max(0, $exportAfterSeconds)
            ),
            $clock
        );
    }

    /**
     * The spans exported so far, without exporting the ones kept.
     *
     * @return list<ImmutableSpan>
     */
    public function exportedSpans(): array
    {
        /** @var list<ImmutableSpan> */
        return array_values($this->spanExporter->getSpans());
    }

    /**
     * The spans, once the ones kept are exported.
     *
     * @return list<ImmutableSpan>
     */
    public function spans(): array
    {
        $this->telemetry->export();

        return $this->exportedSpans();
    }

    public function span(string $name): ImmutableSpan
    {
        foreach ($this->spans() as $span) {
            if ($span->getName() === $name) {
                return $span;
            }
        }

        throw new \LogicException(sprintf('No span named "%s": %s', $name, implode(', ', array_map(fn (ImmutableSpan $s) => $s->getName(), $this->exportedSpans()))));
    }

    /**
     * The data points of a histogram, once the metrics are exported.
     *
     * @return list<HistogramDataPoint>
     */
    public function histogram(string $name): array
    {
        $this->telemetry->export();

        $points = [];
        foreach ($this->metricExporter->collect() as $metric) {
            if ($metric instanceof Metric && $metric->name === $name && $metric->data instanceof Histogram) {
                array_push($points, ...$metric->data->dataPoints);
            }
        }

        return $points;
    }

    /**
     * @return list<ReadableLogRecord>
     */
    public function logs(): array
    {
        $this->telemetry->export();

        /** @var ArrayObject<int, ReadableLogRecord> $storage */
        $storage = $this->logExporter->getStorage();

        return array_values($storage->getArrayCopy());
    }
}
