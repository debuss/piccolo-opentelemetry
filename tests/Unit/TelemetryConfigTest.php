<?php declare(strict_types=1);

use Borsch\Config\Config;
use Piccolo\OpenTelemetry\TelemetryConfig;

test('reads the OTEL_* variables', function () {
    $config = TelemetryConfig::fromConfig(new Config([
        'OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://collector:4318/',
        'OTEL_EXPORTER_OTLP_PROTOCOL' => 'http/json',
        'OTEL_EXPORTER_OTLP_HEADERS' => 'authorization=Bearer%20secret, x-team = api',
        'OTEL_SERVICE_NAME' => 'my-service',
        'OTEL_SERVICE_VERSION' => '2.0.0',
        'OTEL_RESOURCE_ATTRIBUTES' => 'region=eu,team=api',
        'OTEL_TRACES_SAMPLER_ARG' => '0.25',
        'OTEL_EXPORT_EVERY_REQUESTS' => '50',
        'OTEL_EXPORT_AFTER_SECONDS' => '0',
    ]), 'production');

    expect($config)->toEqual(new TelemetryConfig(
        enabled: true,
        endpoint: 'http://collector:4318',
        protocol: 'http/json',
        headers: ['authorization' => 'Bearer secret', 'x-team' => 'api'],
        serviceName: 'my-service',
        serviceVersion: '2.0.0',
        environment: 'production',
        resourceAttributes: ['region' => 'eu', 'team' => 'api'],
        samplerRatio: 0.25,
        exportEveryRequests: 50,
        exportAfterSeconds: 0
    ));
});

test('has defaults for the variables not set', function () {
    $config = TelemetryConfig::fromConfig(new Config(['OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://collector:4318']), 'production');

    expect($config->protocol)->toBe('http/protobuf')
        ->and($config->serviceName)->toBe('app')
        ->and($config->samplerRatio)->toBe(1.0)
        ->and($config->exportEveryRequests)->toBe(10)
        ->and($config->exportAfterSeconds)->toBe(10)
        ->and($config->headers)->toBe([]);
});

test('exports every request outside production, unless OTEL_EXPORT_EVERY_REQUESTS is set', function (string $environment, array $config, int $every) {
    $config = TelemetryConfig::fromConfig(new Config(['OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://collector:4318', ...$config]), $environment);

    expect($config->exportEveryRequests)->toBe($every);
})->with([
    'development' => ['development', [], 1],
    'no environment' => ['', [], 1],
    'production' => ['production', [], 10],
    'set in development' => ['development', ['OTEL_EXPORT_EVERY_REQUESTS' => '5'], 5],
    'set in production' => ['production', ['OTEL_EXPORT_EVERY_REQUESTS' => '50'], 50],
]);

test('fails clearly on an invalid value', function (string $id, string $value, string $message) {
    TelemetryConfig::fromConfig(new Config(['OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://collector:4318', $id => $value]));
})->with([
    ['OTEL_EXPORTER_OTLP_PROTOCOL', 'grpc', 'OTEL_EXPORTER_OTLP_PROTOCOL must be http/protobuf or http/json, "grpc" given'],
    ['OTEL_TRACES_SAMPLER_ARG', '2', 'OTEL_TRACES_SAMPLER_ARG must be a ratio from 0 to 1'],
    ['OTEL_EXPORT_EVERY_REQUESTS', 'often', 'OTEL_EXPORT_EVERY_REQUESTS must be a positive integer, "often" given'],
])->throws(InvalidArgumentException::class);
