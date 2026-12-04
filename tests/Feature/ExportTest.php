<?php declare(strict_types=1);

use Tests\Fixtures\MemoryTelemetry;

test('exports nothing during the requests of a worker, then every N requests after the response', function () {
    $client = telemetryClient(new MemoryTelemetry(exportEveryRequests: 3));

    foreach ([1, 2] as $request) {
        $client->get('/posts/' . $request);
        $client->container()->reset(); // After each request of a worker
    }

    expect(memory()->exportedSpans())->toBe([]);

    $client->get('/posts/3');
    $client->container()->reset();

    expect(memory()->exportedSpans())->toHaveCount(3);
});

test('exports at the latest N seconds after the previous export, whatever the traffic', function () {
    $now = 0.0;
    $client = telemetryClient(new MemoryTelemetry(exportEveryRequests: 100, exportAfterSeconds: 10, clock: function () use (&$now): float {
        return $now;
    }));

    $client->get('/posts/1');
    $client->container()->reset();
    expect(memory()->exportedSpans())->toBe([]);

    $now += 11;
    $client->get('/posts/2');
    $client->container()->reset();

    expect(memory()->exportedSpans())->toHaveCount(2);
});

test('exports what is left when the process ends, then nothing more', function () {
    $client = telemetryClient();
    $client->get('/posts/1');

    memory()->telemetry->shutdown();
    $exported = count(memory()->exportedSpans());

    $client->get('/posts/2');
    memory()->telemetry->shutdown();
    memory()->telemetry->reset();

    expect($exported)->toBe(1)
        ->and(memory()->exportedSpans())->toHaveCount(1);
});

test('keeps only the ratio of traces given, the ones started by Caddy keeping their decision', function () {
    $client = telemetryClient(new MemoryTelemetry(samplerRatio: 0.0));

    $client->get('/posts/1');
    $client->get('/posts/2', ['traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01']);

    expect(memory()->spans())->toHaveCount(1)
        ->and(memory()->spans()[0]->getTraceId())->toBe('4bf92f3577b34da6a3ce929d0e0e4736');
});
