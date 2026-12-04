<?php declare(strict_types=1);

use OpenTelemetry\API\Trace\{Span, SpanKind, StatusCode};
use Tests\Fixtures\RecordingHttpClient;

test('traces a request with a server span named after its route, and its attributes', function () {
    telemetryClient()->get('/posts/42', ['User-Agent' => 'pest'])->assertOk();

    $span = memory()->span('GET /posts/{id:\d+}');

    expect($span->getKind())->toBe(SpanKind::KIND_SERVER)
        ->and($span->getStatus()->getCode())->toBe(StatusCode::STATUS_UNSET)
        ->and($span->getAttributes()->toArray())->toMatchArray([
            'http.request.method' => 'GET',
            'url.path' => '/posts/42',
            'url.scheme' => 'http',
            'http.route' => '/posts/{id:\d+}',
            'http.response.status_code' => 200,
            'user_agent.original' => 'pest',
            'client.address' => '127.0.0.1',
        ])
        ->and($span->getResource()->getAttributes()->toArray())->toMatchArray([
            'service.name' => 'fixture',
            'service.version' => '1.2.3',
            'deployment.environment.name' => 'test',
        ]);
});

test('continues the trace of the traceparent header sent by Caddy or a client', function () {
    telemetryClient()->get('/posts/1', ['traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'])->assertOk();

    $span = memory()->span('GET /posts/{id:\d+}');

    expect($span->getTraceId())->toBe('4bf92f3577b34da6a3ce929d0e0e4736')
        ->and($span->getParentSpanId())->toBe('00f067aa0ba902b7');
});

test('relates the spans of the application, of the HTTP calls and the logs to the span of the request', function () {
    $client = telemetryClient();
    $client->get('/hello')->assertOk();

    $server = memory()->span('GET /hello');
    $greeting = memory()->span('greeting.build');
    $call = memory()->span('GET');
    $logs = memory()->logs();

    expect($greeting->getParentSpanId())->toBe($server->getSpanId())
        ->and($greeting->getAttributes()->get('greeting.language'))->toBe('en')
        ->and($call->getKind())->toBe(SpanKind::KIND_CLIENT)
        ->and($call->getParentSpanId())->toBe($server->getSpanId())
        // Neither the credentials nor the query string
        ->and($call->getAttributes()->toArray())->toMatchArray([
            'url.full' => 'https://api.example.com:8443/notify',
            'server.address' => 'api.example.com',
            'server.port' => 8443,
            'http.response.status_code' => 200,
        ])
        // The service called gets the trace context of the client span
        ->and($client->container()->get(RecordingHttpClient::class)->requests[0]->getHeaderLine('traceparent'))
        ->toStartWith(sprintf('00-%s-%s-', $call->getTraceId(), $call->getSpanId()))
        ->and($logs)->toHaveCount(1)
        ->and($logs[0]->getBody())->toBe('Saying hello to Alice')
        ->and($logs[0]->getSeverityText())->toBe('INFO')
        ->and($logs[0]->getSpanContext()?->getSpanId())->toBe($server->getSpanId())
        ->and($logs[0]->getAttributes()->toArray())->toMatchArray(['tags' => ['a', 'b'], 'logger.name' => 'app']);
});

test('marks a 5xx response as an error, with the exception caught by the error handler', function () {
    telemetryClient()->get('/boom')->assertStatus(500);

    $span = memory()->span('GET /boom');

    expect($span->getStatus()->getCode())->toBe(StatusCode::STATUS_ERROR)
        ->and($span->getAttributes()->get('error.type'))->toBe(RuntimeException::class)
        ->and($span->getEvents()[0]->getName())->toBe('exception')
        ->and($span->getEvents()[0]->getAttributes()->get('exception.message'))->toBe('Boom');
});

test('records the exception of a 4xx response without marking it as an error', function () {
    telemetryClient()->get('/api/missing', ['Accept' => 'application/json'])->assertStatus(404);

    $span = memory()->span('GET /api/missing');

    expect($span->getStatus()->getCode())->toBe(StatusCode::STATUS_UNSET)
        ->and($span->getAttributes()->get('http.response.status_code'))->toBe(404)
        ->and($span->getAttributes()->get('error.type'))->toBeNull()
        ->and($span->getEvents()[0]->getAttributes()->get('exception.message'))->toBe('No such thing');
});

test('names the span of a request matching no route after its method', function () {
    telemetryClient()->get('/unknown')->assertStatus(404);

    expect(memory()->span('GET')->getAttributes()->get('http.route'))->toBeNull();
});

test('leaves no current span after the request, for the next one of a worker', function () {
    $client = telemetryClient();
    $client->get('/hello');
    $client->get('/hello');

    $servers = array_values(array_filter(memory()->spans(), fn ($span) => $span->getName() === 'GET /hello'));

    expect(Span::getCurrent()->getContext()->isValid())->toBeFalse()
        ->and($servers)->toHaveCount(2)
        ->and($servers[0]->getTraceId())->not->toBe($servers[1]->getTraceId())
        ->and($servers[1]->getParentSpanId())->toBe('0000000000000000');
});

test('measures the duration of the requests, by route and status', function () {
    $client = telemetryClient();
    $client->get('/posts/1');
    $client->get('/posts/2');
    $client->get('/boom');

    $points = memory()->histogram('http.server.request.duration');
    $byRoute = [];
    foreach ($points as $point) {
        $byRoute[$point->attributes->get('http.route') . ' ' . $point->attributes->get('http.response.status_code')] = $point->count;
    }

    expect($byRoute)->toBe(['/posts/{id:\d+} 200' => 2, '/boom 500' => 1]);
});

test('adds the trace and span identifiers to the log records', function () {
    $client = telemetryClient();
    $handler = new Monolog\Handler\TestHandler();
    $client->container()->get(Monolog\Logger::class)->pushHandler($handler);

    $client->get('/hello');

    $server = memory()->span('GET /hello');

    expect($handler->getRecords()[0]->extra)->toMatchArray([
        'trace_id' => $server->getTraceId(),
        'span_id' => $server->getSpanId(),
    ]);
});
