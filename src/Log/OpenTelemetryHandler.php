<?php declare(strict_types=1);

namespace Piccolo\OpenTelemetry\Log;

use JsonSerializable;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\{Level, LogRecord};
use OpenTelemetry\API\Logs\{LogRecord as OpenTelemetryLogRecord, Severity};
use OpenTelemetry\SemConv\Attributes\ExceptionAttributes;
use Piccolo\OpenTelemetry\Telemetry;
use Stringable;
use Throwable;

/**
 * A Monolog handler sending the logs to the OTLP collector, pushed onto the logger of the framework by the service
 * provider. A log written during a request is related to its trace (the trace and span of the current span), and its
 * exception is recorded as `exception.*` attributes.
 */
final class OpenTelemetryHandler extends AbstractProcessingHandler
{

    public function __construct(
        private readonly Telemetry $telemetry,
        int|string|Level $level = Level::Debug
    ) {
        parent::__construct($level);
    }

    protected function write(LogRecord $record): void
    {
        $attributes = ['logger.name' => $record->channel];

        foreach ([...$record->context, ...$record->extra] as $key => $value) {
            if ($value instanceof Throwable) {
                $attributes[ExceptionAttributes::EXCEPTION_TYPE] = $value::class;
                $attributes[ExceptionAttributes::EXCEPTION_MESSAGE] = $value->getMessage();
                $attributes[ExceptionAttributes::EXCEPTION_STACKTRACE] = (string)$value;
            } else {
                $attributes[(string)$key] = self::value($value);
            }
        }

        $this->telemetry->logger()->emit(
            new OpenTelemetryLogRecord($record->message)
                ->setTimestamp((int)$record->datetime->format('Uu') * 1000)
                ->setSeverityNumber(Severity::fromPsr3($record->level->toPsrLogLevel()))
                ->setSeverityText($record->level->getName())
                ->setAttributes($attributes)
        );
    }

    /**
     * A scalar, or a list of scalars, as attribute value; the other values as JSON.
     */
    private static function value(mixed $value): mixed
    {
        return match (true) {
            $value === null, is_scalar($value) => $value,
            is_array($value) && array_is_list($value) && array_filter($value, is_scalar(...)) === $value => $value,
            $value instanceof Stringable => (string)$value,
            is_array($value), $value instanceof JsonSerializable => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            default => get_debug_type($value),
        };
    }
}
