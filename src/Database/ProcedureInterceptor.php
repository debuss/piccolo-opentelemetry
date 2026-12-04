<?php declare(strict_types=1);

namespace Piccolo\OpenTelemetry\Database;

use Closure;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Trace\{SpanKind, StatusCode};
use OpenTelemetry\SemConv\Attributes\{DbAttributes, ErrorAttributes};
use Piccolo\OpenTelemetry\Telemetry;
use StoredProcedures\Invocation;
use Throwable;

/**
 * Traces each call of a stored procedure (a client span `CALL sp_name`, child of the span of the request) and measures
 * its duration (`db.client.operation.duration`): an interceptor of debuss-a/stored-procedures, added to the
 * connections of debuss-a/piccolo-database by the service provider. The values of the parameters are never recorded.
 */
final readonly class ProcedureInterceptor
{

    private HistogramInterface $duration;

    public function __construct(
        private Telemetry $telemetry
    ) {
        $this->duration = $telemetry->meter()->createHistogram(
            'db.client.operation.duration',
            's',
            'Duration of database client operations.',
            ['ExplicitBucketBoundaries' => [0.001, 0.005, 0.01, 0.05, 0.1, 0.5, 1, 5, 10]]
        );
    }

    /**
     * @param Closure(): mixed $proceed
     */
    public function __invoke(Invocation $invocation, Closure $proceed): mixed
    {
        if (!$this->telemetry->enabled()) {
            return $proceed();
        }

        $attributes = [
            DbAttributes::DB_SYSTEM_NAME => match ($invocation->driver) {
                'pgsql' => 'postgresql',
                'mysql' => 'mysql',
                'sqlsrv', 'dblib' => 'microsoft.sql_server',
                default => 'other_sql',
            },
            DbAttributes::DB_OPERATION_NAME => 'CALL',
            DbAttributes::DB_STORED_PROCEDURE_NAME => $invocation->procedure,
        ];

        $span = $this->telemetry->tracer()->spanBuilder('CALL ' . $invocation->procedure)
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttributes($attributes)
            ->startSpan();

        $scope = $span->activate();
        $start = hrtime(true);

        try {
            return $proceed();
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
