<?php declare(strict_types=1);

namespace Piccolo\OpenTelemetry;

use Closure;
use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Logs\LoggerInterface;
use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Contrib\Otlp\{ContentTypes, LogsExporter, MetricExporter, OtlpHttpTransportFactory, SpanExporter};
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Logs\{LogRecordExporterInterface, LoggerProvider, LoggerProviderInterface, NoopLoggerProvider};
use OpenTelemetry\SDK\Logs\Processor\BatchLogRecordProcessor;
use OpenTelemetry\SDK\Metrics\{MeterProvider, MeterProviderInterface, MetricExporterInterface, NoopMeterProvider};
use OpenTelemetry\SDK\Metrics\Data\Temporality;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
use OpenTelemetry\SDK\Resource\{ResourceInfo, ResourceInfoFactory};
use OpenTelemetry\SDK\Trace\{NoopTracerProvider, SpanExporterInterface, TracerProvider, TracerProviderInterface};
use OpenTelemetry\SDK\Trace\Sampler\{AlwaysOnSampler, ParentBased, TraceIdRatioBasedSampler};
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SemConv\Attributes\{DeploymentAttributes, ServiceAttributes};
use Piccolo\Container\Resettable;

/**
 * The telemetry of the application: its tracer, meter and logger, exported by batch over OTLP.
 *
 * Nothing is exported during a request: the spans, metrics and logs are kept until the export, so that it never delays
 * a response. In a worker, the export happens after a response (see reset(), called after each request), every N
 * requests or at the latest N seconds after the previous one; and when the worker stops. In a classic PHP request, it
 * happens at the end of the request (see shutdown()).
 *
 * The metrics are exported with the delta temporality: each worker exports what changed since its previous export,
 * whatever the number of workers.
 */
final class Telemetry implements Resettable
{

    /** The instrumentation scope of the spans, metrics and logs of Piccolo. */
    public const string SCOPE = 'piccolo';

    private const int MAX_QUEUE_SIZE = 65536;

    private const int MAX_EXPORT_BATCH_SIZE = 2048;

    private int $requests = 0;

    private float $exportedAt;

    private bool $shutdown = false;

    private ?TracerInterface $tracer = null;

    private ?MeterInterface $meter = null;

    private ?LoggerInterface $logger = null;

    private readonly Closure $clock;

    /**
     * @param positive-int $exportEveryRequests
     * @param int<0, max> $exportAfterSeconds 0 to only export every N requests.
     * @param (Closure(): float)|null $clock The current time in seconds, microtime(true) by default.
     */
    public function __construct(
        private readonly TracerProviderInterface $tracerProvider,
        private readonly MeterProviderInterface $meterProvider,
        private readonly LoggerProviderInterface $loggerProvider,
        private readonly bool $enabled = true,
        private readonly int $exportEveryRequests = 10,
        private readonly int $exportAfterSeconds = 10,
        ?Closure $clock = null
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
        $this->exportedAt = ($this->clock)();
    }

    /**
     * The telemetry exported to the OTLP collector of the configuration, or disabled without collector. Exported a last
     * time when the process ends.
     */
    public static function create(TelemetryConfig $config): self
    {
        if (!$config->enabled) {
            return self::disabled();
        }

        $transports = new OtlpHttpTransportFactory();
        $contentType = $config->protocol === 'http/json' ? ContentTypes::JSON : ContentTypes::PROTOBUF;
        $transport = static fn (string $signal) => $transports->create(
            $config->endpoint . '/v1/' . $signal,
            $contentType,
            $config->headers
        );

        $telemetry = self::fromExporters(
            new SpanExporter($transport('traces')),
            new MetricExporter($transport('metrics'), Temporality::DELTA),
            new LogsExporter($transport('logs')),
            $config
        );

        register_shutdown_function($telemetry->shutdown(...));

        return $telemetry;
    }

    /**
     * The telemetry exported by the given exporters, e.g. the in-memory ones of the SDK in the tests.
     *
     * @param (Closure(): float)|null $clock
     */
    public static function fromExporters(
        SpanExporterInterface $spanExporter,
        MetricExporterInterface $metricExporter,
        LogRecordExporterInterface $logExporter,
        TelemetryConfig $config,
        ?Closure $clock = null
    ): self {
        $resource = self::resource($config);
        $sdkClock = Clock::getDefault();

        // autoFlush disabled: the processors never export on their own, only on forceFlush() (see export())
        $tracerProvider = new TracerProvider(
            [new BatchSpanProcessor($spanExporter, $sdkClock, self::MAX_QUEUE_SIZE, maxExportBatchSize: self::MAX_EXPORT_BATCH_SIZE, autoFlush: false)],
            new ParentBased($config->samplerRatio >= 1.0 ? new AlwaysOnSampler() : new TraceIdRatioBasedSampler($config->samplerRatio)),
            $resource
        );

        $meterProvider = MeterProvider::builder()
            ->setResource($resource)
            ->addReader(new ExportingReader($metricExporter))
            ->build();

        $loggerProvider = LoggerProvider::builder()
            ->setResource($resource)
            ->addLogRecordProcessor(new BatchLogRecordProcessor($logExporter, $sdkClock, self::MAX_QUEUE_SIZE, maxExportBatchSize: self::MAX_EXPORT_BATCH_SIZE, autoFlush: false))
            ->build();

        return new self(
            $tracerProvider,
            $meterProvider,
            $loggerProvider,
            true,
            $config->exportEveryRequests,
            $config->exportAfterSeconds,
            $clock
        );
    }

    public static function disabled(): self
    {
        return new self(new NoopTracerProvider(), new NoopMeterProvider(), new NoopLoggerProvider(), false);
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function tracer(): TracerInterface
    {
        return $this->tracer ??= $this->tracerProvider->getTracer(self::SCOPE);
    }

    public function meter(): MeterInterface
    {
        return $this->meter ??= $this->meterProvider->getMeter(self::SCOPE);
    }

    public function logger(): LoggerInterface
    {
        return $this->logger ??= $this->loggerProvider->getLogger(self::SCOPE);
    }

    /**
     * After each request of a worker, once its response is sent: exports every N requests, or when the previous export
     * is older than N seconds.
     */
    public function reset(): void
    {
        if (!$this->enabled || $this->shutdown) {
            return;
        }

        $this->requests++;

        $now = ($this->clock)();
        if ($this->requests >= $this->exportEveryRequests
            || ($this->exportAfterSeconds > 0 && $now - $this->exportedAt >= $this->exportAfterSeconds)) {
            $this->export();
        }
    }

    /**
     * Exports the spans, metrics and logs kept so far.
     */
    public function export(): void
    {
        if (!$this->enabled || $this->shutdown) {
            return;
        }

        $this->tracerProvider->forceFlush();
        $this->meterProvider->forceFlush();
        $this->loggerProvider->forceFlush();

        $this->requests = 0;
        $this->exportedAt = ($this->clock)();
    }

    /**
     * Exports what is left and stops the telemetry, when the process ends (registered by create()).
     */
    public function shutdown(): void
    {
        if (!$this->enabled || $this->shutdown) {
            return;
        }

        $this->export();
        $this->shutdown = true;

        $this->tracerProvider->shutdown();
        $this->meterProvider->shutdown();
        $this->loggerProvider->shutdown();
    }

    private static function resource(TelemetryConfig $config): ResourceInfo
    {
        $attributes = [...$config->resourceAttributes, ServiceAttributes::SERVICE_NAME => $config->serviceName];

        if ($config->serviceVersion !== '') {
            $attributes[ServiceAttributes::SERVICE_VERSION] = $config->serviceVersion;
        }
        if ($config->environment !== '') {
            $attributes[DeploymentAttributes::DEPLOYMENT_ENVIRONMENT_NAME] = $config->environment;
        }

        return ResourceInfoFactory::defaultResource()->merge(ResourceInfo::create(Attributes::create($attributes)));
    }
}
