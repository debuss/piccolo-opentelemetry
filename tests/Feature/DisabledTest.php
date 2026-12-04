<?php declare(strict_types=1);

use OpenTelemetry\API\Trace\Span;
use Piccolo\OpenTelemetry\Log\OpenTelemetryHandler;
use Piccolo\OpenTelemetry\Telemetry;
use Piccolo\Testing\TestClient;

test('does nothing without collector: no span, no log handler, the requests answered as usual', function () {
    $client = new TestClient(__DIR__ . '/../Fixtures/app');
    $telemetry = $client->container()->get(Telemetry::class);

    $client->get('/hello')->assertOk()->assertBodyContains('Hello Alice');
    $client->get('/boom')->assertStatus(500);
    $client->container()->reset();

    $handlers = array_map(static fn ($handler) => $handler::class, $client->container()->get(Monolog\Logger::class)->getHandlers());

    expect($telemetry->enabled())->toBeFalse()
        ->and(Span::getCurrent()->getContext()->isValid())->toBeFalse()
        ->and($handlers)->not->toContain(OpenTelemetryHandler::class);
});

test('is disabled by the configuration without endpoint, or with OTEL_SDK_DISABLED', function (array $config) {
    expect(Telemetry::create(Piccolo\OpenTelemetry\TelemetryConfig::fromConfig(new Borsch\Config\Config($config)))->enabled())->toBeFalse();
})->with([
    'no endpoint' => [[]],
    'disabled' => [['OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://collector:4318', 'OTEL_SDK_DISABLED' => 'true']],
]);
