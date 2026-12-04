<?php declare(strict_types=1);

namespace Piccolo\OpenTelemetry;

use Borsch\Config\Config;
use InvalidArgumentException;

/**
 * The configuration of the telemetry, from the standard OTEL_* variables (.env, environment variables or
 * config/configuration.php):
 *
 * - OTEL_EXPORTER_OTLP_ENDPOINT: the OTLP collector, e.g. `http://collector:4318`; the telemetry is disabled without it;
 * - OTEL_EXPORTER_OTLP_PROTOCOL: `http/protobuf` (default) or `http/json` (gRPC is not supported);
 * - OTEL_EXPORTER_OTLP_HEADERS: the headers of the export requests, e.g. `authorization=Bearer%20key` (comma-separated,
 *   URL-encoded values);
 * - OTEL_SERVICE_NAME: the name of the application, `app` by default;
 * - OTEL_SERVICE_VERSION: its version;
 * - OTEL_RESOURCE_ATTRIBUTES: other attributes of the application, e.g. `team=api,region=eu` (same format);
 * - OTEL_TRACES_SAMPLER_ARG: the ratio of the traces kept when they start here, from 0 to 1, 1 by default (the traces
 *   started by Caddy or a client keep their decision);
 * - OTEL_SDK_DISABLED: `true` to disable the telemetry.
 *
 * And for a worker, when the telemetry is exported (after the response, see Telemetry::reset()):
 * - OTEL_EXPORT_EVERY_REQUESTS: every N requests, 10 by default in production, 1 otherwise;
 * - OTEL_EXPORT_AFTER_SECONDS: at the latest N seconds after the previous export, 10 by default.
 *
 * A worker without request keeps what it did not export yet until its next request or until it stops: it cannot run
 * anything between two requests. Outside production, where the requests are few and spread over the workers, each
 * request is exported once its response is sent, so that the telemetry is seen right away.
 */
final readonly class TelemetryConfig
{

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $resourceAttributes
     * @param positive-int $exportEveryRequests
     * @param int<0, max> $exportAfterSeconds
     */
    public function __construct(
        public bool $enabled,
        public string $endpoint = '',
        public string $protocol = 'http/protobuf',
        public array $headers = [],
        public string $serviceName = 'app',
        public string $serviceVersion = '',
        public string $environment = '',
        public array $resourceAttributes = [],
        public float $samplerRatio = 1.0,
        public int $exportEveryRequests = 10,
        public int $exportAfterSeconds = 10
    ) {}

    /**
     * @throws InvalidArgumentException When a value is invalid.
     */
    public static function fromConfig(Config $config, string $environment = ''): self
    {
        $endpoint = rtrim(self::string($config, 'OTEL_EXPORTER_OTLP_ENDPOINT'), '/');
        $disabled = filter_var(self::string($config, 'OTEL_SDK_DISABLED'), FILTER_VALIDATE_BOOL);

        $protocol = self::string($config, 'OTEL_EXPORTER_OTLP_PROTOCOL') ?: 'http/protobuf';
        if (!in_array($protocol, ['http/protobuf', 'http/json'], true)) {
            throw new InvalidArgumentException(sprintf(
                'OTEL_EXPORTER_OTLP_PROTOCOL must be http/protobuf or http/json, "%s" given (gRPC is not supported)',
                $protocol
            ));
        }

        $ratio = self::string($config, 'OTEL_TRACES_SAMPLER_ARG');
        $ratio = $ratio === '' ? 1.0 : filter_var($ratio, FILTER_VALIDATE_FLOAT);
        if (!is_float($ratio) || $ratio < 0 || $ratio > 1) {
            throw new InvalidArgumentException('OTEL_TRACES_SAMPLER_ARG must be a ratio from 0 to 1');
        }

        return new self(
            enabled: $endpoint !== '' && !$disabled,
            endpoint: $endpoint,
            protocol: $protocol,
            headers: self::list(self::string($config, 'OTEL_EXPORTER_OTLP_HEADERS')),
            serviceName: self::string($config, 'OTEL_SERVICE_NAME') ?: 'app',
            serviceVersion: self::string($config, 'OTEL_SERVICE_VERSION'),
            environment: $environment,
            resourceAttributes: self::list(self::string($config, 'OTEL_RESOURCE_ATTRIBUTES')),
            samplerRatio: $ratio,
            exportEveryRequests: max(1, self::integer($config, 'OTEL_EXPORT_EVERY_REQUESTS', $environment === 'production' ? 10 : 1)),
            exportAfterSeconds: self::integer($config, 'OTEL_EXPORT_AFTER_SECONDS', 10)
        );
    }

    private static function string(Config $config, string $id): string
    {
        $value = $config->getOrDefault($id, '');

        return is_scalar($value) ? trim((string)$value) : '';
    }

    /**
     * @return int<0, max>
     */
    private static function integer(Config $config, string $id, int $default): int
    {
        $value = self::string($config, $id);
        if ($value === '') {
            return max(0, $default);
        }

        $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return is_int($integer) ? $integer : throw new InvalidArgumentException(
            sprintf('%s must be a positive integer, "%s" given', $id, $value)
        );
    }

    /**
     * The `key=value,key=value` lists of OpenTelemetry, with URL-encoded values.
     *
     * @return array<string, string>
     */
    private static function list(string $value): array
    {
        $list = [];

        foreach (explode(',', $value) as $item) {
            [$key, $itemValue] = array_pad(explode('=', $item, 2), 2, '');
            $key = trim($key);

            if ($key !== '') {
                $list[$key] = rawurldecode(trim($itemValue));
            }
        }

        return $list;
    }
}
