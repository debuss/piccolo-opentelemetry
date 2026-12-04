<?php declare(strict_types=1);

use Monolog\{Level, LogRecord};
use Nyholm\Psr7\Request;
use OpenTelemetry\API\Trace\{SpanInterface, SpanKind, StatusCode};
use Piccolo\Container\ContainerBuilder;
use Piccolo\OpenTelemetry\Database\ProcedureInterceptor;
use Piccolo\OpenTelemetry\Http\TracingHttpClient;
use Piccolo\OpenTelemetry\Log\OpenTelemetryHandler;
use Piccolo\OpenTelemetry\ServiceProvider\OpenTelemetryServiceProvider;
use Piccolo\OpenTelemetry\Tracing;
use StoredProcedures\{Invocation, SqlConnection};
use Tests\Fixtures\{MemoryTelemetry, RecordingHttpClient};

test('traces the calls of the stored procedures, without their values', function () {
    $memory = new MemoryTelemetry();
    $interceptor = new ProcedureInterceptor($memory->telemetry);

    $result = $interceptor(new Invocation('sp_fetch_country_by_iso', ['p_iso'], 'pgsql'), fn () => 'row');

    $span = $memory->span('CALL sp_fetch_country_by_iso');

    expect($result)->toBe('row')
        ->and($span->getKind())->toBe(SpanKind::KIND_CLIENT)
        ->and($span->getAttributes()->toArray())->toBe([
            'db.system.name' => 'postgresql',
            'db.operation.name' => 'CALL',
            'db.stored_procedure.name' => 'sp_fetch_country_by_iso',
        ])
        ->and($memory->histogram('db.client.operation.duration')[0]->count)->toBe(1);
});

test('marks a failed call of a procedure as an error', function () {
    $memory = new MemoryTelemetry();
    $interceptor = new ProcedureInterceptor($memory->telemetry);

    expect(fn () => $interceptor(new Invocation('sp_insert_country', [], 'sqlsrv'), fn () => throw new RuntimeException('Duplicate')))
        ->toThrow(RuntimeException::class, 'Duplicate');

    $span = $memory->span('CALL sp_insert_country');

    expect($span->getStatus()->getCode())->toBe(StatusCode::STATUS_ERROR)
        ->and($span->getAttributes()->get('db.system.name'))->toBe('microsoft.sql_server')
        ->and($span->getAttributes()->get('error.type'))->toBe(RuntimeException::class);
});

test('adds the interceptor to the connections of piccolo-database', function () {
    $container = new ContainerBuilder()->addProvider(new OpenTelemetryServiceProvider())->build();

    expect($container->inflectedTypes())->toContain(SqlConnection::class);
});

test('marks an HTTP call answered with an error, or failing, as an error', function (int $status, string $errorType) {
    $memory = new MemoryTelemetry();
    $client = new TracingHttpClient(new RecordingHttpClient($status), $memory->telemetry);

    try {
        $client->sendRequest(new Request('POST', 'http://api.example.com/posts'));
    } catch (RuntimeException) {
    }

    $span = $memory->span('POST');

    expect($span->getStatus()->getCode())->toBe(StatusCode::STATUS_ERROR)
        ->and($span->getAttributes()->get('error.type'))->toBe($errorType)
        ->and($span->getAttributes()->get('server.port'))->toBe(80);
})->with([
    'a 503' => [503, '503'],
    'a connection error' => [0, RuntimeException::class],
]);

test('traces the work of the application, its exceptions included', function () {
    $memory = new MemoryTelemetry();
    $tracing = new Tracing($memory->telemetry);

    $inner = null;
    $result = $tracing->span('outer', function () use ($tracing, &$inner) {
        return $tracing->span('inner', function (SpanInterface $span) use (&$inner) {
            $inner = $span->getContext()->getSpanId();

            return 42;
        });
    });

    expect(fn () => $tracing->span('failing', fn () => throw new LogicException('Nope')))->toThrow(LogicException::class);

    expect($result)->toBe(42)
        ->and($memory->span('inner')->getParentSpanId())->toBe($memory->span('outer')->getSpanId())
        ->and($memory->span('inner')->getSpanId())->toBe($inner)
        ->and($memory->span('failing')->getStatus()->getCode())->toBe(StatusCode::STATUS_ERROR);
});

test('sends the logs with their exception as attributes', function () {
    $memory = new MemoryTelemetry();
    $handler = new OpenTelemetryHandler($memory->telemetry, Level::Warning);
    $exception = new RuntimeException('Disk full');

    $handler->handle(new LogRecord(new DateTimeImmutable(), 'app', Level::Error, 'Cannot write', ['exception' => $exception, 'user' => new stdClass()]));
    $handler->handle(new LogRecord(new DateTimeImmutable(), 'app', Level::Info, 'Below the level'));

    $logs = $memory->logs();

    expect($logs)->toHaveCount(1)
        ->and($logs[0]->getSeverityText())->toBe('ERROR')
        ->and($logs[0]->getAttributes()->toArray())->toMatchArray([
            'exception.type' => RuntimeException::class,
            'exception.message' => 'Disk full',
            'user' => 'stdClass',
        ]);
});
