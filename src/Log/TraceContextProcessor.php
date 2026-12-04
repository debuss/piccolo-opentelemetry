<?php declare(strict_types=1);

namespace Piccolo\OpenTelemetry\Log;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use OpenTelemetry\API\Trace\Span;

/**
 * Adds the `trace_id` and the `span_id` of the current span to the extra of every log record written during a traced
 * request, so that the JSON logs of the application (stderr, files, ...) can be related to their trace.
 */
final class TraceContextProcessor implements ProcessorInterface
{

    public function __invoke(LogRecord $record): LogRecord
    {
        $context = Span::getCurrent()->getContext();

        if (!$context->isValid()) {
            return $record;
        }

        return $record->with(extra: [
            ...$record->extra,
            'trace_id' => $context->getTraceId(),
            'span_id' => $context->getSpanId(),
        ]);
    }
}
