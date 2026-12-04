<?php declare(strict_types=1);

use Piccolo\Container\ContainerBuilder;
use Piccolo\OpenTelemetry\Http\TracingHttpClient;
use Piccolo\OpenTelemetry\ServiceProvider\OpenTelemetryServiceProvider;
use Piccolo\OpenTelemetry\Telemetry;
use Psr\Http\Client\ClientInterface;
use Tests\Fixtures\{MemoryTelemetry, RecordingHttpClient};

return static function (ContainerBuilder $builder): void {
    $builder->addProvider(new OpenTelemetryServiceProvider());

    // The telemetry of the test, exported in memory
    $builder->singleton(Telemetry::class, static fn () => MemoryTelemetry::$current?->telemetry ?? Telemetry::disabled());

    $builder->singleton(RecordingHttpClient::class);
    $builder->singleton(
        ClientInterface::class,
        static fn (RecordingHttpClient $client, Telemetry $telemetry) => new TracingHttpClient($client, $telemetry)
    );
};
